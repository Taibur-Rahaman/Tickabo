<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Events\Models\Event;
use App\Modules\Tickets\Services\CredentialService;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The ticket holder's own tickets. Every lookup is scoped to holder_user_id = caller, so another user's
 * ticket is indistinguishable from a ticket that does not exist (404). The raw QR credential appears
 * only in show() and rotate(), only for the holder, and only while the ticket is usable (status issued).
 */
final class CustomerTicketController
{
    public function __construct(private readonly CredentialService $credentials, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['nullable', 'string', 'max:20'], // public event code, e.g. EV-XXXXXX
            'status' => ['nullable', Rule::in([Ticket::STATUS_ISSUED, Ticket::STATUS_CONSUMED, Ticket::STATUS_REFUNDED, Ticket::STATUS_CANCELLED, Ticket::STATUS_REVOKED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->base()->where('t.holder_user_id', $request->user()->id)->orderByDesc('t.issued_at')->orderBy('t.id');
        if (! empty($data['event'])) {
            $query->where('e.public_code', $data['event']);
        }
        if (! empty($data['status'])) {
            $query->where('t.status', $data['status']);
        }
        $page = $query->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->row($r))->all(), // no QR in the list
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $ticket = $this->own($request, $code);

        return response()->json(['data' => $this->detail($ticket)]);
    }

    /**
     * OD-031 (Task 15): the holder's ticket as a themed, self-contained HTML page (the same rendering the
     * ticket email will use). Same holder-only lookup as show(); QR only while the ticket is usable.
     */
    public function view(Request $request, string $code, TicketRenderer $renderer): Response
    {
        return self::htmlResponse($renderer->render($this->own($request, $code)));
    }

    /** Rendered tickets carry no scripts and only embedded images; the policy says so. */
    public static function htmlResponse(string $html): Response
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** New QR for a lost/shared ticket. The old QR stops validating immediately (its hash is revoked). */
    public function rotate(Request $request, string $code): JsonResponse
    {
        $ticket = $this->own($request, $code);

        $raw = DB::transaction(function () use ($ticket) {
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            if ($locked->status !== Ticket::STATUS_ISSUED) {
                return null;
            }

            return $this->credentials->rotate($locked);
        });
        if ($raw === null) {
            return response()->json(['message' => 'Only an unused, valid ticket can get a new QR code.'], 422);
        }
        // Audit the ticket code and version only, never the credential.
        $this->audit->record('ticket.rotated', 'success', $request->user()->id, 'ticket', $ticket->id, [
            'ticket_code' => $ticket->public_code, 'version' => $this->credentials->activeVersion($ticket),
        ]);

        return response()->json(['data' => $this->detail($ticket->fresh())]);
    }

    private function own(Request $request, string $code): Ticket
    {
        abort_unless(PublicCode::isValid('TK', 10, $code), 404);

        return Ticket::query()->where('public_code', $code)->where('holder_user_id', $request->user()->id)->firstOrFail();
    }

    private function detail(Ticket $ticket): array
    {
        $row = $this->row($this->base()->where('t.id', $ticket->id)->first());
        $raw = $ticket->status === Ticket::STATUS_ISSUED ? $this->credentials->reveal($ticket) : null;

        return $row + [
            // OD-031: how this ticket should look (presentation only). Additive field.
            // Portal QA #6: the ticket's sale-time snapshot when it has one, else the live theme.
            'theme' => TicketThemes::forTicket($ticket->theme_snapshot, Event::query()->find($ticket->event_id), $row['ticket_type'] ?? null)['theme'],
            // Encode `value` in the QR image: it is exactly what the scanner's `credential` field accepts.
            'qr' => $raw === null ? null : [
                'value' => $raw,
                'ticket_code' => $ticket->public_code,
                'version' => $this->credentials->activeVersion($ticket),
            ],
        ];
    }

    private function base()
    {
        return DB::table('tickets as t')
            ->join('events as e', 'e.id', '=', 't.event_id')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->join('orders as o', 'o.id', '=', 't.order_id')
            ->select(['t.id', 't.public_code', 't.status', 't.issued_at', 't.consumed_at',
                'e.public_code as event_code', 'e.title as event_title', 'e.venue as event_venue', 'e.starts_at as event_starts_at', 'e.status as event_status',
                'tt.name as ticket_type', 'o.public_code as order_code']);
    }

    private function row(object $r): array
    {
        $iso = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601ZuluString() : null;

        return [
            'code' => $r->public_code,
            'status' => $r->status,
            'ticket_type' => $r->ticket_type,
            'order_code' => $r->order_code,
            'event' => ['code' => $r->event_code, 'title' => $r->event_title, 'venue' => $r->event_venue, 'starts_at' => $iso($r->event_starts_at), 'status' => $r->event_status],
            'issued_at' => $iso($r->issued_at),
            'consumed_at' => $iso($r->consumed_at),
        ];
    }
}
