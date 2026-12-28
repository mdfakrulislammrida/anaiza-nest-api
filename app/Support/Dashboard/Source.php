<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\Snapshot;
use App\Support\Dhaka;
use Illuminate\Support\Carbon;

/** What a panel says about where its figures come from: when they were read, whether that is too long ago, and why. */
final class Source
{
    private function __construct(
        public readonly string $name,
        public readonly ?string $updated,
        public readonly bool $stale,
        public readonly ?string $problem,
    ) {}

    public static function of(string $name, Snapshot $snapshot, int $freshFor): self
    {
        return new self($name, self::time($snapshot->fetchedAt), $snapshot->fetchedAt !== null && $snapshot->olderThan($freshFor), $snapshot->error);
    }

    private static function time(?Carbon $time): ?string
    {
        return $time === null ? null : Dhaka::at($time)->format(Dhaka::day($time) === Dhaka::day() ? 'g:i a' : 'j M, g:i a');
    }
}
