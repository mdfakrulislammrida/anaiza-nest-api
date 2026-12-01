<?php

namespace App\Support\GiftCard;

use App\Models\Order;

/**
 * What goes on one gift-note card: the customer's message, exactly as stored, and optional "To" / "From" names.
 * Orders have no recipient or sender field today, so for an order both are null and no To/From line is printed.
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

        return $message === '' ? null : new self($message);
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
