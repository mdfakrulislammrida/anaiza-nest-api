<?php

namespace App\Support\Dashboard\Sources;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** How the dashboard talks to an outside service: short timeouts, no redirects (a token must not follow one), and every failure in plain words. */
final class Outside
{
    public const CONNECT_TIMEOUT = 3;

    public const TIMEOUT = 8;

    public static function request(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::createPendingRequest())->acceptJson()->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)->withoutRedirecting();
    }

    /**
     * The answer as an array, or a SourceFailed that says why there is none.
     *
     * @param  array<int, string>  $reasons  plain words for a status this service uses in its own way
     * @return array<mixed>
     */
    public static function answer(string $service, mixed $response, array $reasons = []): array
    {
        if (! $response instanceof Response) {
            throw self::unreachable($service, $response instanceof Throwable ? $response : null);
        }

        if (! $response->successful()) {
            $status = $response->status();
            $said = $response->json('error.message') ?? $response->json('error_description') ?? $response->json('message') ?? '';

            throw new SourceFailed(($reasons[$status] ?? match (true) {
                $status === 401, $status === 403 => "{$service} refused the key",
                $status === 429 => "{$service} says there were too many requests",
                $status >= 500 => "{$service} has a problem on its side",
                default => "{$service} did not accept the request",
            })." ({$status})", self::short($said));
        }

        $answer = $response->json();

        if (! is_array($answer)) {
            throw new SourceFailed("{$service} sent an answer that could not be read");
        }

        return $answer;
    }

    public static function unreachable(string $service, ?Throwable $error): SourceFailed
    {
        // The kind of error only: its message can repeat the request.
        return new SourceFailed("{$service} could not be reached", $error === null ? '' : class_basename($error));
    }

    private static function short(mixed $text): string
    {
        if (! is_string($text)) {
            return '';
        }

        // Meta repeats a token it cannot read. Anything that long and unbroken is not a word.
        $text = (string) preg_replace('/[A-Za-z0-9_|.-]{32,}/', '…', $text);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 300);
    }
}
