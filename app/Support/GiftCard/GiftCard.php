<?php

namespace App\Support\GiftCard;

use App\Models\Order;

/**
 * What goes on one gift-note card: the customer's message, exactly as stored, and optional "To" / "From" names.
 * For an order, "From" is the name typed in the checkout's "Full name" box (kept on the order as ship_name; the customer's account name for
 * older orders without one), the same name the old printed note showed. Checkout has no separate sender or recipient box, so there is no "To".
 */
final class GiftCard
{
    public function __construct(
        public readonly string $message,
        public readonly ?string $to = null,
        public readonly ?string $from = null,
    ) {}

    /** The card for an order: only when the customer ticked "This is a gift" and wrote a message. Order notes (gift_note) are never printed. */
    public static function forOrder(Order $order): ?self
    {
        if (! $order->is_gift) {
            return null;
        }

        $message = self::clean((string) $order->gift_message);

        if ($message === '') {
            return null;
        }

        $from = trim((string) ($order->recipient()['name'] ?? ''));

        return new self($message, null, $from === '' ? null : $from);
    }

    /** Same line breaks, no trailing spaces, at most two blank lines in a row; the text itself is never changed. */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/u', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    public function isEmpty(): bool
    {
        return trim($this->message) === '';
    }
}
