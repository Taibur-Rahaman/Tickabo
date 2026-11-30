<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Support\PublicCode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Portal QA #10: GET /api/orders/{code}/tickets.pdf/signed — the order owner's PDF entry pass
 * behind a short-lived signed URL, so the plain anchor on /account actually downloads.
 *
 * The bearer-token download (GET /api/orders/{code}/tickets.pdf, Task 19) cannot work from a plain
 * <a> link: the browser sends no Authorization header and the token lives in memory only. The fix
 * mirrors the guest PDF (Task 28, OD-035): the signed link is handed out only inside the owner's own
 * authenticated order list (GET /api/orders) and server-rendered /account page, it is signed with
 * APP_KEY over the path and the expiry, and it cannot be built, extended or pointed at another order
 * by anyone else. Account orders only: a guest order answers 404 here whatever the signature says,
 * so the guest signed route stays the only way to a guest's pass.
 */
final class AccountOrderPdfController
{
    public function __construct(private readonly EntryPassBuilder $passes, private readonly EntryPassPdfRenderer $renderer) {}

    public function __invoke(Request $request, string $code): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            return response()->json(['message' => 'This download link is not valid any more. Open your orders again to get a new one.'], 403);
        }
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->whereNotNull('user_id')->firstOrFail();

        $pass = $this->passes->forOrder($order);
        if ($pass === null) {
            return response()->json(['message' => 'This order has no valid tickets to download.'], 422);
        }

        return response($this->renderer->render($pass), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.\App\Modules\Tickets\EntryPass\EntryPass::filename($order->public_code).'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
