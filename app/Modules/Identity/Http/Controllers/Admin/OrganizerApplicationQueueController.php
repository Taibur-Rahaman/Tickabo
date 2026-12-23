<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Identity\Services\RoleAssignmentService;
use App\Modules\Identity\Services\RoleChangeDenied;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 3.2 (OD-037): admin review queue for organizer applications. Super Admin, or Admin with
 * an `organizer.applications.review` grant. Approve creates the Organizer row and grants the
 * organizer role through RoleAssignmentService — the SAME path UserAdminController uses, never a
 * duplicate. That service keeps its own authorization: a Super Admin passes; an Admin also needs
 * `admin.roles.manage` for the new organizer, otherwise approve answers 403 (the queue still
 * lists and rejects for them). ID proof is served ONLY here, to admins — never a public URL.
 *
 *  GET  /admin/organizer-applications                          page shell (same pattern as /refund-requests)
 *  GET  /api/admin/organizer-applications                     pending first
 *  GET  /api/admin/organizer-applications/{id}/document       admin-only download of the ID file
 *  POST /api/admin/organizer-applications/{id}/approve        creates Organizer + grants organizer role
 *      (H-I3, OD-037: blocked with 422 "ID proof required before approval." while no ID proof
 *      is attached — document_type 'not_submitted' or no file — so an admin can only approve
 *      an application they have actually verified the proof for)
 *  POST /api/admin/organizer-applications/{id}/reject         requires a reason, no role granted
 */
final class OrganizerApplicationQueueController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly AccessControl $access,
        private readonly RoleAssignmentService $roles,
        private readonly AuditLogger $audit,
        private readonly PanelNavigation $nav,
    ) {}

    public function page(Request $request): Response
    {
        // Brief N2 E: same admin console as payment-gateways/dashboard — sidebar +
        // topbar render only for a signed-in admin ($navArea), never for anyone else.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        return response()->view('organizer-application-queue', [
            'apiBase' => rtrim(url('/api'), '/'), 'navArea' => $navArea,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    // ------------------------------------------------------------------ list

    /** Admin list: Super Admin, or an Admin with an organizer.applications.review grant. Pending first. */
    public function adminIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->access->can($user, 'organizer.applications.review', null)) {
            $this->audit->record('admin.organizer_application', 'denied', $user->id, 'organizer_application', null,
                ['reason' => 'missing_permission', 'action' => 'organizer-applications.list']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate([
            'status' => ['nullable', Rule::in([OrganizerApplication::STATUS_PENDING, OrganizerApplication::STATUS_APPROVED, OrganizerApplication::STATUS_REJECTED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = OrganizerApplication::query()->with('user:id,name,email')
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderBy('id');
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        $page = $query->paginate((int) ($data['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (OrganizerApplication $a) => $this->row($a))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    // ------------------------------------------------------------------ decide

    public function approve(Request $request, string $application): JsonResponse
    {
        $app = $this->resolveAdmin($request->user(), $application, 'organizer-applications.approve');
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        try {
            $organizerId = DB::transaction(function () use ($app, $actor, $data) {
                $locked = OrganizerApplication::query()->lockForUpdate()->findOrFail($app->id);
                if ($locked->status !== OrganizerApplication::STATUS_PENDING) {
                    throw ValidationException::withMessages(['organizer_application' => 'This application has already been decided.']);
                }
                // H-I3 (OD-037): the admin verifies the ID proof and then approves. Approving
                // with no proof attached (signup-filed 'not_submitted', or a missing file) is
                // refused here, inside the transaction and on the locked row, so nothing is
                // created and the application stays pending for the proof to arrive.
                if (! $locked->hasIdProof()) {
                    throw ValidationException::withMessages(['organizer_application' => 'ID proof required before approval.']);
                }
                $applicant = User::query()->findOrFail($locked->user_id);
                $organizer = Organizer::create(['name' => $applicant->name, 'status' => 'active']);
                // Brief F point 10c: approving an application grants the organizer role as the
                // decision's consequence — even when the approving admin IS the applicant (the
                // no-self-change rule would otherwise refuse a Super Admin approving their own
                // application with "You are not allowed to make this role change.").
                $this->roles->change($actor, $applicant, 'assign', Role::ORGANIZER, $organizer->id, [], true);
                $locked->forceFill([
                    'status' => OrganizerApplication::STATUS_APPROVED,
                    'reviewed_by' => $actor->id,
                    'review_reason' => $data['reason'] ?? null,
                ])->save();

                return $organizer->id;
            }, attempts: 3);
        } catch (RoleChangeDenied $e) {
            $this->audit->record('admin.organizer_application', 'denied', $actor->id, 'organizer_application', $app->id, [
                'reason' => $e->reason, 'action' => 'organizer-applications.approve',
            ]);

            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 403);
        }

        // Literal action string (not a ternary): ActivityHistoryTest requires every APPROVAL_ACTIONS
        // entry to appear as record('action' in app/ source; these three are recorded the same way.
        $this->audit->record('organizer.application.approved', 'success', $actor->id, 'organizer_application', $app->id, [
            'organizer_id' => $organizerId,
            'reason' => $data['reason'] ?? null,
        ]);

        return response()->json(['data' => $this->row($app->fresh(), $organizerId)]);
    }

    public function reject(Request $request, string $application): JsonResponse
    {
        $app = $this->resolveAdmin($request->user(), $application, 'organizer-applications.reject');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        $decided = DB::transaction(function () use ($app, $actor, $data) {
            $locked = OrganizerApplication::query()->lockForUpdate()->findOrFail($app->id);
            if ($locked->status !== OrganizerApplication::STATUS_PENDING) {
                throw ValidationException::withMessages(['organizer_application' => 'This application has already been decided.']);
            }
            $locked->forceFill([
                'status' => OrganizerApplication::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'review_reason' => $data['reason'],
            ])->save();

            return $locked;
        }, attempts: 3);

        $this->audit->record('organizer.application.rejected', 'success', $actor->id, 'organizer_application', $app->id, [
            'reason' => $data['reason'],
        ]);

        return response()->json(['data' => $this->row($decided)]);
    }

    // ------------------------------------------------------------------ document

    /** Admin-only download of the ID file. The file lives on the local disk; no public URL reaches it. */
    public function document(Request $request, string $application): StreamedResponse|JsonResponse
    {
        $app = $this->resolveAdmin($request->user(), $application, 'organizer-applications.document');
        if (! Storage::disk('local')->exists($app->document_path)) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        $ext = pathinfo($app->document_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($app->document_path, 'id-proof'.($ext !== '' ? '.'.$ext : ''));
    }

    // ------------------------------------------------------------------ scope

    private function resolveAdmin(User $user, string $id, string $action): OrganizerApplication
    {
        abort_unless(Str::isUuid($id), 404);
        $app = OrganizerApplication::query()->findOrFail($id);
        if (! $this->access->can($user, 'organizer.applications.review', null)) {
            $this->audit->record('admin.organizer_application', 'denied', $user->id, 'organizer_application', $app->id,
                ['reason' => 'missing_permission', 'action' => $action]);

            abort(403, 'Forbidden.');
        }

        return $app;
    }

    /** @return array<string, mixed> */
    private function row(OrganizerApplication $app, ?string $organizerId = null): array
    {
        $applicant = $app->relationLoaded('user') ? $app->user : $app->user()->first(['id', 'name', 'email']);

        return [
            'id' => $app->id,
            'applicant' => $applicant ? ['id' => $applicant->id, 'name' => $applicant->name, 'email' => $applicant->email] : null,
            'document_type' => $app->document_type,
            'status' => $app->status,
            'review_reason' => $app->review_reason,
            'reviewed_by' => $app->reviewed_by,
            'organizer_id' => $organizerId,
            'submitted_at' => $app->created_at?->toIso8601String(),
            'updated_at' => $app->updated_at?->toIso8601String(),
        ];
    }
}
