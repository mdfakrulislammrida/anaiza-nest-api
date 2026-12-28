<?php

namespace App\Support\Dashboard;

/** How the dashboard writes a number, a share and a change. A figure that cannot be worked out is a dash, never a 0. */
final class Show
{
    public const NONE = '—';

    public static function number(int|float|null $value, int $decimals = 0): string
    {
        return $value === null ? self::NONE : number_format($value, $decimals);
    }

    public static function taka(?int $value): string
    {
        return $value === null ? self::NONE : '৳'.number_format($value);
    }

    /** An amount in another currency: "$12.40", "EUR 12.40". */
    public static function money(float $value, string $currency): string
    {
        return ($currency === 'USD' ? '$' : $currency.' ').number_format($value, 2);
    }

    /** "4.2×" */
    public static function times(?float $value): string
    {
        return $value === null ? self::NONE : number_format($value, 1).'×';
    }

    /** A part of a whole as a percentage, or null when there is no whole. */
    public static function share(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? $part / $whole * 100 : null;
    }

    public static function percent(?float $value, int $decimals = 0): string
    {
        return $value === null ? self::NONE : number_format($value, $decimals).'%';
    }

    /** "2m 14s" */
    public static function time(int|float|null $seconds): string
    {
        $seconds = $seconds === null ? null : (int) round($seconds);

        return match (true) {
            $seconds === null => self::NONE,
            $seconds < 60 => $seconds.'s',
            default => intdiv($seconds, 60).'m '.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT).'s',
        };
    }

    public static function plural(int $count, string $one, ?string $many = null): string
    {
        return number_format($count).' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }

    /**
     * How a figure moved. For an amount the change is in percent; for something already in percent ($points) it is in points.
     *
     * @return array{text: string, tone: string}|null null when there is nothing to compare with
     */
    public static function change(int|float|null $now, int|float|null $before, bool $points = false): ?array
    {
        if ($now === null || $before === null || (! $points && $before == 0)) {
            return null;
        }

        $move = round($points ? $now - $before : ($now - $before) / $before * 100, $points ? 1 : 0);

        if ($move == 0) {
            return ['text' => 'No change', 'tone' => 'muted'];
        }

        $size = $points ? number_format(abs($move), 1).' pts' : number_format(abs($move)).'%';

        return ['text' => ($move > 0 ? '▲ ' : '▼ ').$size, 'tone' => $move > 0 ? 'good' : 'bad'];
    }
}
