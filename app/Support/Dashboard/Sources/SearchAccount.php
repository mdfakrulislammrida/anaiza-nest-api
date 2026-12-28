<?php

namespace App\Support\Dashboard\Sources;

use App\Models\DashboardConnection;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * The connection to Google Search Console, made with a button (OAuth) because Search Console does not take the service account. The owner signs in at Google and allows
 * reading, nothing else. What Google gives for it (a refresh token) is kept encrypted in the database; the pass for an hour made from it is kept encrypted in the cache.
 */
final class SearchAccount
{
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    private const SIGN_IN_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    private const SERVICE = 'Google sign-in';

    /** What is remembered in the admin's session between the button and the way back, and for how long. */
    private const SESSION = 'dashboard.search_console';

    private const MINUTES = 15;

    private const WRONG_CLIENT = 'Google does not accept the client ID and secret';

    public static function configured(): bool
    {
        return filled(config('dashboard.search_client_id')) && filled(config('dashboard.search_client_secret')) && filled(config('dashboard.search_property'));
    }

    public static function connection(): ?DashboardConnection
    {
        return DashboardConnection::query()->firstWhere('service', DashboardConnection::SEARCH_CONSOLE);
    }

    /** Where Google sends the browser back to. Exactly this has to be in the OAuth client, so it is worked out from APP_URL and shown, never typed. */
    public static function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('dashboard.search-console.callback', [], false);
    }

    /** Google's page to send the admin to. */
    public static function begin(): string
    {
        $verifier = Str::random(96);
        $state = Str::random(40);
        session()->put(self::SESSION, ['state' => $state, 'verifier' => $verifier, 'user' => Auth::id(), 'until' => now()->addMinutes(self::MINUTES)->timestamp]);

        return self::SIGN_IN_URL.'?'.http_build_query([
            'client_id' => config('dashboard.search_client_id'),
            'redirect_uri' => self::callbackUrl(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            // Both are needed for a token that lasts; choosing the account avoids the wrong one by accident.
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Is this the way back of the sign-in this admin began here? Answers once: the same address opened again is refused. */
    public static function resume(string $state): ?string
    {
        $begun = session()->pull(self::SESSION);

        return is_array($begun) && $state !== '' && hash_equals((string) $begun['state'], $state) && $begun['user'] === Auth::id() && $begun['until'] >= now()->timestamp
            ? $begun['verifier']
            : null;
    }

    /** Google's code becomes the connection, once it is sure that it can read the shop's property. */
    public static function finish(string $code, string $verifier): void
    {
        $answer = self::ask(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::callbackUrl(), 'code_verifier' => $verifier]);
        $secret = $answer['refresh_token'] ?? null;

        try {
            if (! in_array(self::SCOPE, explode(' ', (string) ($answer['scope'] ?? '')), true)) {
                throw new SourceFailed('Reading Search Console was not allowed on Google\'s page', 'Connect again and allow it.');
            }

            if (! is_string($secret) || $secret === '') {
                throw new SourceFailed('Google gave no lasting permission', 'Connect again.');
            }

            SearchConsole::permission((string) $answer['access_token']);
        } catch (SourceFailed $why) {
            // Nothing is kept, so nothing should stay allowed. An earlier connection of the same account would end with it, so then it is left.
            if (is_string($secret) && self::connection() === null) {
                self::revoke($secret);
            }

            throw $why;
        }

        $lasts = $answer['refresh_token_expires_in'] ?? null;
        DashboardConnection::query()->updateOrCreate(['service' => DashboardConnection::SEARCH_CONSOLE], [
            'secret' => $secret, 'connected_by' => Auth::user()?->name, 'connected_at' => now(), 'expires_at' => is_numeric($lasts) ? now()->addSeconds((int) $lasts) : null, 'ended_at' => null,
        ]);
        // Another account or property may have been connected before.
        Snapshots::forget('gsc');
        self::forget();
    }

    public static function token(): string
    {
        $connection = self::connection() ?? throw new SourceFailed('Search Console is not connected', 'Admin > Dashboard > SEO > Connect Search Console.');

        if ($connection->ended_at !== null) {
            throw self::ended();
        }

        try {
            if (is_string($kept = Cache::get(self::cacheName()))) {
                return Crypt::decryptString($kept);
            }
        } catch (Throwable) {
            // Not readable any more: ask for a new one.
        }

        try {
            $secret = $connection->secret;
        } catch (DecryptException) {
            // The application key was changed since.
            $connection->update(['ended_at' => now()]);

            throw self::ended();
        }

        $answer = self::ask(['grant_type' => 'refresh_token', 'refresh_token' => $secret], $connection);
        rescue(fn () => Cache::put(self::cacheName(), Crypt::encryptString($answer['access_token']), now()->addMinutes(50)), report: false);

        return $answer['access_token'];
    }

    /** After Google refuses a pass, so the next try gets a new one. */
    public static function forget(): void
    {
        rescue(fn () => Cache::forget(self::cacheName()), report: false);
    }

    /** @return bool whether Google confirmed the end; here it is over either way */
    public static function disconnect(): bool
    {
        $connection = self::connection();

        if ($connection === null) {
            return true;
        }

        $secret = rescue(fn (): string => $connection->secret, null, false);
        $connection->delete();
        self::forget();
        Snapshots::forget('gsc');

        return $secret !== null && self::revoke($secret);
    }

    private static function revoke(string $secret): bool
    {
        $response = rescue(fn () => Outside::request()->asForm()->post(self::REVOKE_URL, ['token' => $secret]), null, false);

        // "invalid_token": it had already ended.
        return $response instanceof Response && ($response->successful() || $response->json('error') === 'invalid_token');
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private static function ask(array $form, ?DashboardConnection $connection = null): array
    {
        $response = rescue(
            fn () => Outside::request()->asForm()->post(self::TOKEN_URL, $form + ['client_id' => config('dashboard.search_client_id'), 'client_secret' => config('dashboard.search_client_secret')]),
            fn (Throwable $error) => $error, report: false,
        );

        if ($connection !== null && $response instanceof Response && $response->json('error') === 'invalid_grant') {
            $connection->update(['ended_at' => now()]);

            throw self::ended();
        }

        $answer = Outside::answer(self::SERVICE, $response, [400 => self::SERVICE.' did not accept the answer', 401 => self::WRONG_CLIENT]);

        if (! is_string($answer['access_token'] ?? null) || $answer['access_token'] === '') {
            throw new SourceFailed(self::SERVICE.' sent no token');
        }

        return $answer;
    }

    private static function ended(): SourceFailed
    {
        return new SourceFailed('The connection to Search Console has ended', 'Admin > Dashboard > SEO > Connect Search Console.');
    }

    private static function cacheName(): string
    {
        return 'dashboard:search-console';
    }
}
