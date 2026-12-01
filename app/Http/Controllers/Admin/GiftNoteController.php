<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\GiftCard\GiftCard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * The old "Print gift note" address. It used to show a plain white page; the gift note now has one look only, the Anaiza Nest card, so this address
 * sends a signed-in admin who can manage orders to that card (gift-note-<order number>.pdf). Bookmarks and old links keep working.
 */
class GiftNoteController extends Controller
{
    public function __invoke(Order $order): RedirectResponse
    {
        $user = Auth::user();

        if ($user === null) {
            return redirect()->guest(route('filament.admin.auth.login'));
        }

        abort_unless($user->hasPermission('orders.manage'), 403);
        abort_if(GiftCard::forOrder($order) === null, 404, 'This order has no gift message.');

        return redirect()->route('orders.gift-card', $order);
    }
}
