<?php

namespace App\Support\Dashboard;

use App\Support\Dashboard\Sources\Snapshot;
use App\Support\Dashboard\Sources\Snapshots;
use App\Support\Dashboard\Sources\SourceFailed;
use Closure;

/**
 * What an outside service said about a range of dates, kept so the page only ever reads. `dashboard:sync` refreshes the usual ranges; custom dates, and a range with
 * nothing saved yet, are fetched by LoadVisits after the page is open.
 */
final class SavedRanges
{
    /** After a try, how long the page waits before it tries again by itself. */
    public const RETRY = 60;

    /**
     * @param  Closure(): bool  $configured
     * @param  Closure(DashboardRange): array<string, mixed>  $ask
     * @param  int  $customTtl  custom dates are asked for again after this many seconds, when someone looks
     * @param  bool  $ownDates  the answer says itself which days it is about, so last night's "7 days" may still be shown this morning
     */
    public function __construct(
        private readonly string $source,
        private readonly Closure $configured,
        private readonly Closure $ask,
        private readonly int $customTtl,
        private readonly bool $ownDates = false,
    ) {}

    /**
     * Ask the service for a range and keep the answer. At most once per $wait seconds for the same range, whoever asks.
     *
     * @return bool false when it was tried and failed
     */
    public function refresh(DashboardRange $range, int $wait = self::RETRY): bool
    {
        $name = self::name($range);

        if (! Snapshots::claim($this->source, $name, $wait)) {
            return true;
        }

        try {
            Snapshots::save($this->source, $name, ['from' => $range->from, 'to' => $range->to] + ($this->ask)($range));

            return true;
        } catch (SourceFailed $why) {
            Snapshots::fail($this->source, $name, $why);

            return false;
        }
    }

    /** Is there nothing for this range yet, or only something older than this? */
    public function due(DashboardRange $range, int $seconds): bool
    {
        return $this->saved($range)->olderThan($seconds);
    }

    /** Should the open page fetch this range itself? */
    public function wanted(DashboardRange $range): bool
    {
        if (! ($this->configured)()) {
            return false;
        }

        $saved = $this->saved($range);

        return ! $saved->triedWithin(self::RETRY) && ($saved->data === null || ($range->key === 'custom' && $saved->olderThan($this->customTtl)));
    }

    /** Tried a moment ago with no answer yet, good or bad: someone else's request is still on its way. */
    public function waiting(DashboardRange $range): bool
    {
        $saved = $this->saved($range);

        return $saved->data === null && $saved->error === null && $saved->triedWithin(self::RETRY);
    }

    public function loading(DashboardRange $range): bool
    {
        return $this->wanted($range) || $this->waiting($range);
    }

    /** Saved figures of other days (just after midnight, before the first refresh) are not this range's. */
    public function saved(DashboardRange $range): Snapshot
    {
        $saved = Snapshots::get($this->source, self::name($range));

        return $saved->data === null || $this->ownDates || [$saved->data['from'] ?? null, $saved->data['to'] ?? null] === [$range->from, $range->to]
            ? $saved
            : new Snapshot(null, null, $saved->error === null ? null : $saved->triedAt, $saved->error);
    }

    private static function name(DashboardRange $range): string
    {
        return $range->key === 'custom' ? "custom:{$range->from}:{$range->to}" : $range->key;
    }
}
