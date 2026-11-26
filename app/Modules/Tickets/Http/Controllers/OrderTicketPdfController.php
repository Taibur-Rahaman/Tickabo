<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Support\PublicCode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 19 (OD-004 / A2): GET /api/orders/{code}/tickets.pdf, the order owner's PDF entry pass.
 *
 * Scoped to orders.user_id = caller, so another customer's order is indistinguishable from one that does not
 * exist (404). The URL carries only the public order code; the QR credentials exist only inside the PDF's
 * images. Generated on demand, never stored. The response is the PDF itself (not the {"data": ...} envelope);
 * errors are JSON as everywhere else.
 */
final class OrderTicketPdfController
{
    public function __construct(private readonly EntryPassBuilder $passes, private readonly EntryPassPdfRenderer $renderer) {}

    public function __invoke(Request $request, string $code): Response
    {
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->where('user_id', $request->user()->id)->firstOrFail();

        $pass = $this->passes->forOrder($order);
        if ($pass === null) {
            return response()->json(['message' => 'This order has no valid tickets to download.'], 422);
        }

        return response($this->renderer->render($pass), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.EntryPass::filename($order->public_code).'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
