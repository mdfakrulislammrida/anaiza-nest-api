<?php

namespace App\Support\Dashboard\Sources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Signs in to Google as the dashboard's own service account, which may only read. The key file is signed with here and never leaves the server; Google gives a
 * token for an hour in return, which is kept encrypted for 50 minutes.
 */
final class GoogleAccount
{
    public const ANALYTICS = 'https://www.googleapis.com/auth/analytics.readonly';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public static function configured(): bool
    {
        return filled(config('dashboard.google_key_file'));
    }

    public static function token(string $scope = self::ANALYTICS): string
    {
        $key = self::key();
        $name = self::cacheName($key, $scope);

        try {
            if (is_string($kept = Cache::get($name))) {
                return Crypt::decryptString($kept);
            }
        } catch (Throwable) {
            // Not readable any more (a new APP_KEY): ask for a new one.
        }

        $answer = Outside::answer('Google sign-in', rescue(
            fn () => Outside::request()->asForm()->post(self::TOKEN_URL, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => self::signed($key, $scope)]),
            fn (Throwable $error) => $error, report: false,
        ), [400 => 'Google sign-in did not accept the key file']);

        if (! is_string($answer['access_token'] ?? null) || $answer['access_token'] === '') {
            throw new SourceFailed('Google sign-in sent no token');
        }

        rescue(fn () => Cache::put($name, Crypt::encryptString($answer['access_token']), now()->addMinutes(50)), report: false);

        return $answer['access_token'];
    }

    /** After Google refuses a token, so the next try signs in again. */
    public static function forget(string $scope = self::ANALYTICS): void
    {
        rescue(fn () => Cache::forget(self::cacheName(self::key(), $scope)), report: false);
    }

    /** @return array{client_email: string, private_key: string, private_key_id: string} */
    public static function key(): array
    {
        $file = (string) config('dashboard.google_key_file');

        if (! is_file($file) || ! is_readable($file)) {
            throw new SourceFailed('The Google key file was not found or cannot be read', 'Check the path in GOOGLE_DASHBOARD_KEY_FILE.');
        }

        $key = json_decode((string) file_get_contents($file), true);

        if (! is_array($key) || ! is_string($key['client_email'] ?? null) || ! is_string($key['private_key'] ?? null)) {
            throw new SourceFailed('The Google key file is not a service account key', 'It should be the JSON file Google Cloud gave when the key was made.');
        }

        return ['client_email' => $key['client_email'], 'private_key' => $key['private_key'], 'private_key_id' => (string) ($key['private_key_id'] ?? '')];
    }

    /** @param  array{client_email: string, private_key: string, private_key_id: string}  $key */
    private static function signed(array $key, string $scope): string
    {
        $now = now()->timestamp;
        $part = fn (array $value): string => self::base64((string) json_encode($value, JSON_UNESCAPED_SLASHES));
        $text = $part(array_filter(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $key['private_key_id']]))
            .'.'.$part(['iss' => $key['client_email'], 'scope' => $scope, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600]);
        $signature = '';

        // Quietly: a warning from openssl would become an error page's worth of detail about the key.
        if (! @openssl_sign($text, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new SourceFailed('The Google key file holds a key that cannot be used');
        }

        return $text.'.'.self::base64($signature);
    }

    private static function base64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** @param  array{client_email: string, private_key: string, private_key_id: string}  $key */
    private static function cacheName(array $key, string $scope): string
    {
        return 'dashboard:google:'.substr(hash('sha256', $key['client_email'].'|'.$key['private_key_id'].'|'.$scope), 0, 24);
    }
}
