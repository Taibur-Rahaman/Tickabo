<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\TicketPdfFiles;
use App\Support\PublicCode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brief J: the ticket files behind the signed links that TicketFileLinks hands out.
 *
 *  GET /api/ticket-files/tickets/{code}/pdf   one ticket's own PDF (A4, one page). ?inline=1 (signed too) opens
 *                                             it in the browser instead of downloading it ("View").
 *  GET /api/ticket-files/orders/{code}/zip    every usable ticket of the order, one PDF each, in one ZIP.
 *
 * Nothing but a valid signature opens these: no account, no email, no code entry. The signature covers the
 * path, the query and the expiry, so a link cannot be pointed at another ticket or order or kept alive.
 * The links are only issued after the caller proved the right to the order (see TicketFileLinks).
 */
final class TicketFileController
{
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(private readonly TicketPdfFiles $files) {}

    public function ticket(Request $request, string $code): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            return $this->expired();
        }
        abort_unless(PublicCode::isValid('TK', 10, $code), 404);
        $ticket = Ticket::query()->where('public_code', $code)->firstOrFail();
        $pdf = $this->files->forTicket($ticket);
        if ($pdf === null) {
            return response()->json(['message' => 'This ticket can no longer be downloaded.'], 422);
        }
        $name = TicketPdfFiles::filename($ticket->public_code);
        $disposition = $request->query('inline') === '1' ? 'inline' : 'attachment';

        return response($pdf, 200, self::HEADERS + [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$name.'"',
        ]);
    }

    public function orderZip(Request $request, string $code): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            return $this->expired();
        }
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        $zip = $this->files->zip($this->files->forOrder($order));
        if ($zip === null) {
            return response()->json(['message' => 'This order has no tickets to download.'], 422);
        }

        return response($zip, 200, self::HEADERS + [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.TicketPdfFiles::zipFilename($order->public_code).'"',
        ]);
    }

    private function expired(): Response
    {
        return response()->json(['message' => 'This download link has expired. Open the page again to get a new one.'], 403);
    }
}
