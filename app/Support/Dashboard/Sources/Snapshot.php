<?php

namespace App\Support\Dashboard\Sources;

use Illuminate\Support\Carbon;

final class Snapshot
{
    /** @param  array<mixed>|null  $data  null when the service has never answered */
    public function __construct(
        public readonly ?array $data,
        public readonly ?Carbon $fetchedAt,
        public readonly ?Carbon $triedAt,
        public readonly ?string $error,
    ) {}

    public function olderThan(int $seconds): bool
    {
        return $this->fetchedAt === null || $this->fetchedAt->lessThan(now()->subSeconds($seconds));
    }

    public function triedWithin(int $seconds): bool
    {
        return $this->triedAt !== null && $this->triedAt->greaterThan(now()->subSeconds($seconds));
    }
}
