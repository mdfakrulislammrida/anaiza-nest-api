<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\GiftCard\GiftCard;
use App\Support\GiftCard\GiftCardRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * The gift-note card of one order as an A6 PDF, made from the stored gift message each time (nothing is saved). Signed-in admins who can manage
 * orders only, like the invoice; there is no public address for a card. ?download=1 saves it, otherwise the browser shows it (the order page preview).
 */
class GiftCardController extends Controller
{
    public function __invoke(Request $request, Order $order, GiftCardRenderer $renderer): Response|RedirectResponse
    {
        $user = Auth::user();

        if ($user === null) {
            return redirect()->guest(route('filament.admin.auth.login'));
        }

        abort_unless($user->hasPermission('orders.manage'), 403);

        $card = GiftCard::forOrder($order);
        abort_if($card === null, 404, 'This order has no gift message.');

        try {
            $pdf = $renderer->render([$card])['pdf'];
        } catch (\Throwable $e) {
            // The message itself is never written to the log, only which order and what kind of failure.
            Log::warning('Gift card could not be made.', ['order' => $order->number(), 'error' => $e::class]);
            abort(500, 'The gift card could not be made. Try again, or use "Print gift note".');
        }

        $name = GiftCardRenderer::filename($order->number());

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
