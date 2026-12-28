<?php

namespace App\Support\Dashboard\Sources;

/** A page's address as the dashboard writes it, so Google's and Clarity's names for one page are the same: no domain, no query (it can hold personal details), no last slash. */
final class PagePath
{
    public const UNKNOWN = 'Unknown';

    public static function of(string $address): string
    {
        $address = trim($address);

        if ($address === '' || $address === '(not set)') {
            return self::UNKNOWN;
        }

        $path = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '', $address);
        $slug = preg_match('#^/product/?\?(?:.*&)?slug=([a-z0-9-]+)#i', $path, $found) === 1 ? '/'.$found[1] : '';
        $path = rtrim((string) preg_replace('/[?#].*$/s', '', $path), '/').$slug;

        return $path === '' ? '/' : mb_substr(rawurldecode($path), 0, 200);
    }

    public static function label(string $path): string
    {
        return $path === '/' ? 'Home' : $path;
    }
}
