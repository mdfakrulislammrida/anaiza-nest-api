<?php

namespace App\Support\GiftCard;

use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * The Anaiza Nest gift-note card as a PDF: A6 portrait, the owner's background (resources/gift-card/background-a6.png, used as supplied) and the
 * customer's message centred in the empty body area between the gold pin and the "Anaiza Nest / Gifted, beautifully." sign-off.
 *
 * Why mPDF and not dompdf (which makes the invoice): dompdf does not join Bangla letters, so conjuncts (ক্ষ, স্ত্র, reph, vowel signs) come out
 * broken. mPDF shapes them with the font's own rules. English is set in Fraunces (the storefront's heading face), Bangla in Hind Siliguri (the
 * storefront's Bangla face; the serif Bangla faces stop mPDF with an unsupported font feature), emoji in Noto Emoji (the monochrome one: colour emoji
 * fonts cannot be drawn by mPDF), so a heart prints as a navy line drawing like the words. All three are SIL Open Font License, in resources/fonts.
 * The script is chosen letter by letter, so a line mixing English and Bangla uses the right font for each word.
 *
 * Auto-fit: the message starts at 14 pt and shrinks in 0.5 pt steps down to 9.5 pt. If it still does not fit, the card prints as much as fits,
 * ending in "…", and the layout says so (GiftCardLayout::warning()) so the admin is told. Characters no card font has are left out
 * and listed in the same warning. Nothing is written to the database; a card is made from the stored message each time.
 *
 * The message is customer text: every piece is escaped before it reaches mPDF's HTML parser.
 */
final class GiftCardRenderer
{
    /** Page and body area, from the owner's Word template: 5953 x 8391 twips, margins 880 left/right, 1450 top, 1900 bottom (1 twip = 1/1440 in). */
    public const PAGE_MM = [105, 148];

    public const MARGIN_SIDE_MM = 15.5;

    public const MARGIN_TOP_MM = 25.6;

    public const MARGIN_BOTTOM_MM = 33.5;

    /** Taken from the "Anaiza Nest" sign-off on the background. */
    public const INK = '#1b2a41';

    public const MAX_SIZE = 14.0;

    public const MIN_SIZE = 9.5;

    public const STEP = 0.5;

    public const LINE_HEIGHT = 1.5;

    private const LATIN = 'fraunces';

    private const BANGLA = 'hindsiliguri';

    private const EMOJI = 'notoemoji';

    /** @var array<string, string>|null font key => mPDF character-width table, for "can this font print this letter" */
    private ?array $coverage = null;

    public static function background(): string
    {
        return resource_path('gift-card/background-a6.png');
    }

    public static function filename(string $orderNumber): string
    {
        return 'gift-note-'.(preg_replace('/[^A-Za-z0-9_-]/', '', $orderNumber) ?: 'order').'.pdf';
    }

    public static function bulkFilename(?\DateTimeInterface $when = null): string
    {
        return 'gift-notes-'.($when ?? now('Asia/Dhaka'))->format('Y-m-d').'.pdf';
    }

    /** How the card will look, without making the PDF. */
    public function layout(GiftCard $card): GiftCardLayout
    {
        return $this->fit($card)['layout'];
    }

    /**
     * One PDF, one card per page, in the order given. Empty cards are skipped by the caller (GiftCard::forOrder returns null for them).
     *
     * @param  list<GiftCard>  $cards
     * @return array{pdf: string, layouts: list<GiftCardLayout>}
     */
    public function render(array $cards): array
    {
        if ($cards === []) {
            throw new \InvalidArgumentException('There is no gift message to put on a card.');
        }

        $mpdf = $this->mpdf(withBackground: true);
        $layouts = [];

        foreach (array_values($cards) as $index => $card) {
            $fit = $this->fit($card);
            $layouts[] = $fit['layout'];

            if ($index > 0) {
                $mpdf->AddPage();
            }

            $mpdf->WriteHTML($fit['html'], HTMLParserMode::HTML_BODY);
        }

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'layouts' => $layouts];
    }

    /** @return array{layout: GiftCardLayout, html: string} */
    private function fit(GiftCard $card): array
    {
        [$message, $leftOut, $emoji] = $this->printable(GiftCard::clean($card->message));
        $to = $card->to !== null ? $this->printable(trim($card->to))[0] : null;
        $from = $card->from !== null ? $this->printable(trim($card->from))[0] : null;

        for ($size = self::MAX_SIZE; $size >= self::MIN_SIZE; $size -= self::STEP) {
            $height = $this->measure($this->body($message, $to, $from, $size, 0));

            if ($height !== null) {
                return $this->fitted($message, $to, $from, $size, $height, false, $leftOut, $emoji);
            }
        }

        // Still too long at the smallest readable size: keep as many whole letters as fit (cut at a space when there is one) and end with "…".
        $graphemes = preg_split('/(\X)/u', $message, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $low = 0;
        $high = count($graphemes);
        $best = ['', 0.0];

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $text = $this->shorten($graphemes, $mid);
            $height = $this->measure($this->body($text, $to, $from, self::MIN_SIZE, 0));

            if ($height !== null) {
                $best = [$text, $height];
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $this->fitted($best[0], $to, $from, self::MIN_SIZE, $best[1], true, $leftOut, $emoji);
    }

    /**
     * @param  list<string>  $leftOut
     * @param  list<string>  $emoji
     */
    private function fitted(string $text, ?string $to, ?string $from, float $size, float $height, bool $tooLong, array $leftOut, array $emoji): array
    {
        $area = self::PAGE_MM[1] - self::MARGIN_TOP_MM - self::MARGIN_BOTTOM_MM;
        $offset = max(0.0, round(($area - $height) / 2, 2));

        return [
            'layout' => new GiftCardLayout($size, $tooLong, $text, $leftOut, $emoji),
            'html' => $this->body($text, $to, $from, $size, $offset),
        ];
    }

    /** @param list<string> $graphemes */
    private function shorten(array $graphemes, int $count): string
    {
        $text = rtrim(implode('', array_slice($graphemes, 0, $count)));

        if ($count < count($graphemes)) {
            $space = max(mb_strrpos($text, ' ') ?: 0, mb_strrpos($text, "\n") ?: 0);
            if ($space > mb_strlen($text) / 2) {
                $text = rtrim(mb_substr($text, 0, $space));
            }
            $text .= '…';
        }

        return $text;
    }

    /** The height in mm the body takes, or null when it does not fit in the body area. */
    private function measure(string $html): ?float
    {
        $mpdf = $this->mpdf(withBackground: false);
        $mpdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        if (count($mpdf->pages) > 1) {
            return null;
        }

        return max(0.0, $mpdf->y - self::MARGIN_TOP_MM);
    }

    private function body(string $message, ?string $to, ?string $from, float $size, float $offset): string
    {
        $lineHeight = self::LINE_HEIGHT;
        $small = round($size * 0.85, 1);
        $html = '<div style="padding-top: '.$offset.'mm; text-align: center; color: '.self::INK.'; font-size: '.$size.'pt; line-height: '.$lineHeight.';">';

        if ($to !== null && $to !== '') {
            $html .= '<div style="font-size: '.$small.'pt; margin-bottom: 3mm;">'.$this->runs('To: '.$to).'</div>';
        }

        // A message that is only emoji (a lone 🎁) is drawn twice as big, so it does not look lost above the From line. Auto-fit measures it as drawn.
        $lineStyle = $this->onlyEmoji($message) ? ' style="font-size: '.($size * 2).'pt;"' : '';

        foreach (explode("\n", $message) as $line) {
            $html .= '<div'.$lineStyle.'>'.(trim($line) === '' ? '&nbsp;' : $this->runs($line)).'</div>';
        }

        // "From Name": centred under the message like the rest of the card, a little smaller. Part of the body, so auto-fit counts it.
        if ($from !== null && $from !== '') {
            $html .= '<div style="font-size: '.$small.'pt; margin-top: 4mm;">'.$this->runs('From '.$from).'</div>';
        }

        return $html.'</div>';
    }

    /** One line, cut into runs of the same font; every run escaped. Spaces keep the font of the letter before them, so a Bangla phrase stays one run. */
    private function runs(string $line): string
    {
        $html = '';
        $font = null;
        $buffer = '';

        foreach (preg_split('/(\X)/u', $line, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE) ?: [] as $grapheme) {
            $wanted = match (true) {
                // A space keeps the font before it (a Bangla phrase stays one run), except after an emoji: the emoji font's space is a full em wide.
                trim($grapheme) === '' => $font === null || $font === self::EMOJI ? self::LATIN : $font,
                // Punctuation after Bangla ("জন্মদিন!", "আম্মু,") stays in the Bangla font, so its weight matches the word.
                $font === self::BANGLA && preg_match('/^[\p{P}\p{S}]$/u', $grapheme) === 1 && $this->covers(self::BANGLA, $grapheme) => self::BANGLA,
                default => $this->fontFor($grapheme),
            };

            if ($wanted !== $font && $buffer !== '') {
                $html .= $this->span($font, $buffer);
                $buffer = '';
            }

            $font = $wanted;
            $buffer .= $grapheme;
        }

        return $buffer === '' ? $html : $html.$this->span($font, $buffer);
    }

    private function span(?string $font, string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return match ($font) {
            self::BANGLA => '<span lang="bn" style="font-family: '.self::BANGLA.';">'.$escaped.'</span>',
            self::EMOJI => '<span style="font-family: '.self::EMOJI.';">'.$escaped.'</span>',
            default => '<span style="font-family: '.self::LATIN.';">'.$escaped.'</span>',
        };
    }

    private function onlyEmoji(string $message): bool
    {
        $seen = false;

        foreach (preg_split('/(\X)/u', $message, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE) ?: [] as $grapheme) {
            if (trim($grapheme) === '') {
                continue;
            }
            if ($this->fontFor($grapheme) !== self::EMOJI) {
                return false;
            }
            $seen = true;
        }

        return $seen;
    }

    private function fontFor(string $grapheme): string
    {
        if (preg_match('/[\x{0980}-\x{09FF}\x{0964}\x{0965}]/u', $grapheme)) {
            return self::BANGLA;
        }

        return match (true) {
            $this->covers(self::LATIN, $grapheme) => self::LATIN,
            $this->covers(self::EMOJI, $grapheme) => self::EMOJI,
            default => self::BANGLA,
        };
    }

    /**
     * The message with anything no card font can print taken out, the list of what was taken out, and the emoji that are drawn (from Noto Emoji).
     * Variation selectors (the invisible "draw as emoji" marks) and skin-tone marks are dropped: the card draws every emoji in one navy line style,
     * so 👍🏽 prints as 👍. mPDF cannot join emoji sequences with this font (it has no shaping tables), so a joined emoji such as 👨‍👩‍👧 prints as its
     * parts (👨 👩 👧), and a flag (two letter-symbols that only a joining font turns into a flag) cannot be drawn: it is left out and named.
     *
     * @return array{0: string, 1: list<string>, 2: list<string>}
     */
    private function printable(string $text): array
    {
        $text = preg_replace('/[\x{FE0E}\x{FE0F}]/u', '', $text) ?? $text;
        $kept = '';
        $leftOut = [];
        $emoji = [];

        foreach (preg_split('/(\X)/u', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE) ?: [] as $grapheme) {
            if ($grapheme === "\n" || trim($grapheme) === '' || $this->covers(self::LATIN, $grapheme) || $this->covers(self::BANGLA, $grapheme)) {
                $kept .= $grapheme;

                continue;
            }

            // Flags and subdivision flags need a joining font.
            if (preg_match('/[\x{1F1E6}-\x{1F1FF}\x{E0020}-\x{E007F}]/u', $grapheme) === 1) {
                $leftOut[$grapheme] = true;

                continue;
            }

            $grapheme = preg_replace('/[\x{1F3FB}-\x{1F3FF}]/u', '', $grapheme) ?? $grapheme;

            if ($grapheme !== '' && $this->covers(self::EMOJI, $grapheme)) {
                $kept .= $grapheme;
                $emoji[] = $grapheme;

                continue;
            }

            $leftOut[$grapheme] = true;
        }

        // A space left doubled where an emoji was taken out is tidied; line breaks stay.
        $kept = preg_replace('/[ \t]{2,}/u', ' ', $kept) ?? $kept;
        $kept = preg_replace('/[ \t]+$/mu', '', $kept) ?? $kept;

        return [trim($kept), array_map('strval', array_keys($leftOut)), $emoji];
    }

    /** True when the font has every letter of the grapheme (joiners, which only steer shaping, are not counted). */
    private function covers(string $font, string $grapheme): bool
    {
        $widths = $this->coverage()[$font];

        foreach (mb_str_split($grapheme) as $char) {
            $code = mb_ord($char);
            if (in_array($code, [0x200C, 0x200D, 0xFE0E, 0xFE0F], true)) {
                continue;
            }
            if (! isset($widths[$code * 2 + 1]) || ((ord($widths[$code * 2]) << 8) + ord($widths[$code * 2 + 1])) === 0) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> */
    private function coverage(): array
    {
        if ($this->coverage === null) {
            $mpdf = $this->mpdf(withBackground: false);
            $this->coverage = [];

            foreach ([self::LATIN, self::BANGLA, self::EMOJI] as $font) {
                $mpdf->AddFont($font);
                $this->coverage[$font] = (string) ($mpdf->fonts[$font]['cw'] ?? '');
            }
        }

        return $this->coverage;
    }

    private function mpdf(bool $withBackground): Mpdf
    {
        $temp = storage_path('framework/cache/mpdf');
        if (! is_dir($temp)) {
            @mkdir($temp, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => self::PAGE_MM,
            'orientation' => 'P',
            'margin_left' => self::MARGIN_SIDE_MM,
            'margin_right' => self::MARGIN_SIDE_MM,
            'margin_top' => self::MARGIN_TOP_MM,
            'margin_bottom' => self::MARGIN_BOTTOM_MM,
            'margin_header' => 0,
            'margin_footer' => 0,
            'tempDir' => $temp,
            // Only the card fonts: mPDF's own font folder is not needed and is left out of the upload.
            'fontDir' => [resource_path('fonts')],
            'fontdata' => [
                self::LATIN => ['R' => 'Fraunces9pt-Regular.ttf'],
                self::BANGLA => ['R' => 'HindSiliguri-Regular.ttf', 'useOTL' => 0xFF],
                self::EMOJI => ['R' => 'NotoEmoji-Variable.ttf'],
            ],
            'default_font' => self::LATIN,
            'useSubstitutions' => false,
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'autoPageBreak' => true,
            'enableImports' => false,
        ]);

        $mpdf->SetTitle('Gift note');
        $mpdf->SetCreator('Anaiza Nest');

        if ($withBackground) {
            $mpdf->imageVars['giftcard_background'] = (string) file_get_contents(self::background());
            $mpdf->WriteHTML('@page { background: url("var:giftcard_background") no-repeat 0 0; background-image-resize: 6; }', HTMLParserMode::HEADER_CSS);
        }

        return $mpdf;
    }
}
