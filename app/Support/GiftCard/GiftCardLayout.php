<?php

namespace App\Support\GiftCard;

/**
 * How one card was laid out: the font size it got, and whether anything could not be printed. Worked out each time a card is made; never stored.
 */
final class GiftCardLayout
{
    /**
     * @param  list<string>  $leftOut  characters no card font can print, each listed once
     * @param  list<string>  $emoji  the emoji the card draws (Noto Emoji), in message order
     */
    public function __construct(
        public readonly float $fontSize,
        public readonly bool $tooLong,
        public readonly string $printedText,
        public readonly array $leftOut = [],
        public readonly array $emoji = [],
    ) {}

    /** A plain sentence for the admin, or null when the card is exactly the customer's message. */
    public function warning(): ?string
    {
        $parts = [];

        if ($this->tooLong) {
            $parts[] = 'This message is too long for one card: the card shows as much as fits, ending in "…". Write the rest by hand or shorten it in the Gift message field.';
        }

        if ($this->leftOut !== []) {
            $parts[] = 'Left out because the card fonts cannot print them: '.implode(' ', $this->leftOut).'.';
        }

        return $parts === [] ? null : implode(' ', $parts);
    }
}
