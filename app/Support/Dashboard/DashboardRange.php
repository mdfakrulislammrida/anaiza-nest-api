<?php

namespace App\Support\Dashboard;

use App\Support\Dhaka;
use Illuminate\Support\Carbon;

/**
 * The days the dashboard is looking at, as Dhaka calendar days, and the same number of days just before them to compare with.
 *
 * When the last day is today the period stops at this moment, and so does the one it is compared with: "Today" at 11 am is set against yesterday up to 11 am,
 * never against the whole of yesterday.
 */
final class DashboardRange
{
    public const DEFAULT = '30d';

    public const OPTIONS = ['today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'custom' => 'Custom'];

    public const MAX_DAYS = 366;

    private function __construct(
        public readonly string $key,
        /** First and last Dhaka day, "2026-12-28". */
        public readonly string $from,
        public readonly string $to,
        /** The same as moments in UTC, for the database. */
        public readonly Carbon $start,
        public readonly Carbon $end,
    ) {}

    /** Whatever the address bar holds becomes a usable range; anything that makes no sense is the last 30 days. */
    public static function make(?string $key, ?string $from = null, ?string $to = null): self
    {
        $today = Dhaka::day();

        return match ($key) {
            'today' => self::days('today', $today, $today),
            '7d' => self::days('7d', self::shift($today, -6), $today),
            'custom' => self::custom($from, $to, $today) ?? self::make(self::DEFAULT),
            default => self::days('30d', self::shift($today, -29), $today),
        };
    }

    /** The last $days days, today included. */
    public static function last(int $days): self
    {
        $today = Dhaka::day();

        return self::days('last', self::shift($today, 1 - $days), $today);
    }

    public function length(): int
    {
        return self::daysBetween($this->from, $this->to);
    }

    public function endsToday(): bool
    {
        return $this->to === Dhaka::day();
    }

    public function previous(): self
    {
        $days = $this->length();
        $start = $this->start->copy()->subDays($days);
        $end = $this->end->copy()->subDays($days);

        return new self('previous', self::shift($this->from, -$days), self::shift($this->to, -$days), $start, $end);
    }

    /** "29 Nov – 28 Dec 2026" */
    public function label(): string
    {
        $from = Carbon::parse($this->from);
        $to = Carbon::parse($this->to);

        if ($this->from === $this->to) {
            return $to->format('j M Y');
        }

        return $from->format($from->year === $to->year ? 'j M' : 'j M Y').' – '.$to->format('j M Y');
    }

    /** What a change is measured against, in words. */
    public function comparedWith(): string
    {
        return $this->key === 'today' ? 'yesterday by this time' : 'the '.$this->length().' '.($this->length() === 1 ? 'day' : 'days').' before';
    }

    private static function custom(?string $from, ?string $to, string $today): ?self
    {
        if (! self::isDay($from) || ! self::isDay($to)) {
            return null;
        }

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $to = min($to, $today);
        $from = max(min($from, $to), self::shift($to, 1 - self::MAX_DAYS));

        return self::days('custom', $from, $to);
    }

    private static function days(string $key, string $from, string $to): self
    {
        return new self($key, $from, $to, Dhaka::dayStart($from), Dhaka::dayEnd($to)->min(now()));
    }

    private static function isDay(?string $day): bool
    {
        return $day !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Both ends counted. */
    public static function daysBetween(string $from, string $to): int
    {
        return (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
    }

    public static function shift(string $day, int $days): string
    {
        return Carbon::parse($day)->addDays($days)->toDateString();
    }
}
