<?php

namespace App\Support;

/**
 * The three things an order keeps for OpenAI Ads, cleaned before they are validated. Tracking data never fails an order: a value that is
 * not text, is empty or is too long becomes null (nothing is cut short, since half a click id is worthless).
 */
final class OpenAiAttribution
{
    public const OPPREF_MAX = 512;

    public const OBREF_MAX = 255;

    public const SOURCE_URL_MAX = 2048;

    /** The only address a source_url may come from. */
    public const SHOP = 'https://anaizanest.com';

    public static function oppref(mixed $value): ?string
    {
        return self::clean($value, self::OPPREF_MAX);
    }

    public static function obref(mixed $value): ?string
    {
        return self::clean($value, self::OBREF_MAX);
    }

    /** The query parameters that identify an ad click or a browser. They are not kept without marketing consent. */
    public const CLICK_PARAMS = ['oppref', 'obref', 'fbclid', 'gclid', 'ttclid', 'msclkid'];

    /**
     * The address with the click ids taken out of its query string, for a visitor who did not allow marketing. Everything else (the path,
     * the other parameters in their order and spelling, a #fragment) stays; an address with none of them comes back unchanged, and a query
     * left empty loses its "?" too.
     */
    public static function withoutClickIds(?string $url): ?string
    {
        if ($url === null || preg_match('~^([^?#]*)\?([^#]*)(#.*)?$~s', $url, $parts) !== 1) {
            return $url;
        }

        $pairs = explode('&', $parts[2]);
        $kept = array_values(array_filter(
            $pairs,
            // The name is compared as the browser would read it: decoded ("opp%72ef" is oppref) and in any case.
            fn (string $pair): bool => ! in_array(strtolower(urldecode(explode('=', $pair, 2)[0])), self::CLICK_PARAMS, true),
        ));

        if (count($kept) === count($pairs)) {
            return $url;
        }

        $query = implode('&', array_filter($kept, fn (string $pair): bool => $pair !== ''));

        return $parts[1].($query === '' ? '' : '?'.$query).($parts[3] ?? '');
    }

    /** The shop's own page, exactly as it arrived (its query string too), or null for any other address. */
    public static function sourceUrl(mixed $value): ?string
    {
        $url = self::clean($value, self::SOURCE_URL_MAX);

        // The shop's address followed by the end, a path, a query or a fragment: "https://anaizanest.com.example.net" is somebody else.
        return $url !== null && preg_match('~^'.preg_quote(self::SHOP, '~').'(?=$|[/?#])~i', $url) === 1 ? $url : null;
    }

    /** Control characters removed and the ends trimmed. */
    private static function clean(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $value));

        return $text === '' || mb_strlen($text) > $max ? null : $text;
    }
}
