<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Audit\Services\ActivityQuery;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Audit\Services\HistoryPresenter;
use App\Modules\Audit\Services\OrganizerHistory;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Task 17: the organizer's readable history, over the OD-027 activity log. Read-only: nothing here writes,
 * updates or deletes an audit row, and there is no route that could.
 *
 *  GET /organizer/history                       page shell (public, no data in it; like /scanner)
 *  GET /api/organizer/history                   plain-language entries, filtered + paginated, newest first
 *  GET /api/organizer/history/scan-summary      per-event tickets sold / validated / unused
 *  GET /organizer/history.csv                   the filtered history as CSV (bearer token, same columns as the page)
 *
 * Scope is the caller's own organizers (permission activity.view), as on GET /api/organizer/activity.
 * Super Admin (or a platform-wide activity.view grant) sees the whole platform.
 */
final class HistoryController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    private const CSV_CHUNK = 500;

    public function __construct(
        private readonly OrganizerHistory $history,
        private readonly HistoryPresenter $presenter,
        private readonly ActivityQuery $activity,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly PanelNavigation $nav,
    ) {}

    public function page(Request $request): Response
    {
        // Phase 3.6 (OD-037): the shell stays public and data-free. A request that carries a signed-in
        // organizer's bearer token (the page script sends one after sign-in) also gets the organizer nav.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ORGANIZER]);

        return response()->view('organizer-history', [
            'apiBase' => rtrim(url('/api'), '/'),
            'csvUrl' => url('/organizer/history.csv'),
            'columns' => HistoryPresenter::COLUMNS,
            'navArea' => $navArea,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => $navArea === null ? 'no-cache' : 'no-store, private',
            'Vary' => 'Authorization',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $scope = $this->scope($request->user(), 'history.list');
        if ($scope instanceof JsonResponse) {
            return $scope;
        }
        if ($scope === []) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $filters['per_page'], 'total' => 0]]);
        }

        $page = $this->activity->paginate($this->history->query($scope, $filters), $filters['per_page']);

        return response()->json([
            'data' => array_map(fn ($e) => array_diff_key($e, ['columns' => 1]), $this->presenter->present($page['data'])),
            'meta' => $page['meta'],
        ]);
    }

    public function scanSummary(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $scope = $this->scope($request->user(), 'history.scan_summary');
        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        return response()->json(['data' => $this->history->scanSummary($scope, $filters['event_id'] ?? null)]);
    }

    public function csv(Request $request): StreamedResponse|JsonResponse
    {
        $filters = $this->filters($request);
        $scope = $this->scope($request->user(), 'history.export');
        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        // Fix the upper bound now so rows written during the export cannot shift the chunks.
        $until = now()->format('Y-m-d H:i:s');
        $query = fn () => $this->history->query($scope, $filters)->where('a.created_at', '<=', $until);
        $total = $query()->count();
        $rows = min($total, OrganizerHistory::CSV_MAX_ROWS);

        $stream = function () use ($query, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Bangla names correctly
            fputcsv($out, array_values(HistoryPresenter::COLUMNS), escape: '');
            for ($offset = 0; $offset < $rows; $offset += self::CSV_CHUNK) {
                $slice = $this->activity->slice($query(), $offset, min(self::CSV_CHUNK, $rows - $offset));
                foreach ($this->presenter->present($slice) as $entry) {
                    fputcsv($out, HistoryPresenter::csvRow($entry), escape: '');
                }
            }
            fclose($out);
        };

        return response()->stream($stream, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="tickabo-history-'.now()->format('Ymd-Hi').'.csv"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Tickabo-Total-Rows' => (string) $total,
            'X-Tickabo-Truncated' => $total > OrganizerHistory::CSV_MAX_ROWS ? '1' : '0',
        ]);
    }

    /**
     * Same rule as ActivityController::organizer(): null = platform-wide, [] = an organizer account with no organizer
     * in scope (empty history), otherwise the organizer ids. Anyone else (customer, staff, admin without a grant) gets 403.
     *
     * @return list<string>|null|JsonResponse
     */
    private function scope(User $user, string $action): array|null|JsonResponse
    {
        $scope = $this->access->organizerScope($user, 'activity.view');
        if ($scope === [] && ! $this->access->hasRole($user, Role::ORGANIZER)) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null, ['action' => $action]);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $scope;
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'event_id' => ['nullable', 'uuid'],
            'group' => ['nullable', Rule::in(OrganizerHistory::GROUPS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $data['per_page'] = (int) ($data['per_page'] ?? 25);

        return $data;
    }
}
