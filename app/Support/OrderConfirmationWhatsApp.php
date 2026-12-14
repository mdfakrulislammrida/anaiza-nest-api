<?php

namespace App\Support;

use App\Models\Order;

/**
 * The message the shop's team sends a customer to confirm a new order on WhatsApp (the "Confirm with the customer on WhatsApp" link in the
 * new-order email). The words are the owner's; only the name, the order number and the total come from the order. The products are not listed,
 * and nothing about a gift (the gift note is private) and no order note goes into it.
 */
final class OrderConfirmationWhatsApp
{
    /** The wa.me link with the message ready, or null when there is no usable number (the same number rule as everywhere else). */
    public static function link(Order $order): ?string
    {
        return WhatsApp::link($order->recipient()['phone'] ?? null, self::message($order));
    }

    public static function message(Order $order): string
    {
        $name = self::plain((string) ($order->recipient()['name'] ?? ''));
        $total = '৳'.number_format((int) $order->total);

        return implode("\n", [
            '*Hello'.($name !== '' ? " {$name}" : '').', this is Anaiza Nest.*',
            '',
            "We have received your order #{$order->id} ({$total}).",
            '',
            '*May we confirm this order for you?*',
            '',
            '*Note:* We kindly ask you to check the product with the delivery person present. Once it has been received, we will not be able to accept any complaint.',
            '',
            'Thank you for your understanding, and for trusting us.',
        ]);
    }

    /** Text that cannot break WhatsApp's formatting: without * _ ~ and backticks, and on one line. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[*_~`]/u', '', $text)));
    }
}
