<?php

namespace App\Support\Dashboard\Sources;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The saved answers of the outside services (table dashboard_snapshots), one row per source and name. */
final class Snapshots
{
    private const TABLE = 'dashboard_snapshots';

    public static function get(string $source, string $name): Snapshot
    {
        return self::read(self::row($source, $name)->first());
    }

    /**
     * May this request ask the service now? True for one caller per $seconds, however many pages and tasks ask at once: whoever moves tried_at goes.
     */
    public static function claim(string $source, string $name, int $seconds): bool
    {
        DB::table(self::TABLE)->insertOrIgnore(['source' => $source, 'name' => $name]);

        return self::row($source, $name)
            ->where(fn ($query) => $query->whereNull('tried_at')->orWhere('tried_at', '<=', now()->subSeconds($seconds)->toDateTimeString()))
            ->update(['tried_at' => now()->toDateTimeString()]) === 1;
    }

    /** @param  array<mixed>  $data */
    public static function save(string $source, string $name, array $data): void
    {
        $now = now()->toDateTimeString();

        DB::table(self::TABLE)->updateOrInsert(
            ['source' => $source, 'name' => $name],
            ['data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'fetched_at' => $now, 'tried_at' => $now, 'error' => null],
        );
    }

    /** The last good figures stay; only the reason is noted. The log gets a line when the reason is new, not at every try. */
    public static function fail(string $source, string $name, SourceFailed $why): void
    {
        $before = self::row($source, $name)->value('error');
        $error = mb_substr($why->getMessage(), 0, 300);
        self::row($source, $name)->update(['error' => $error]);

        if ($before !== $error) {
            Log::warning('Dashboard: '.$error, array_filter(['what' => $source.' '.$name, 'detail' => $why->detail]));
        }
    }

    /** @return array<string, Snapshot> name => snapshot, for names between two others ("2026-12-01" to "2026-12-28") */
    public static function between(string $source, string $first, string $last): array
    {
        return DB::table(self::TABLE)->where('source', $source)->whereBetween('name', [$first, $last])->orderBy('name')->get()
            ->mapWithKeys(fn (object $row): array => [$row->name => self::read($row)])->all();
    }

    public static function latestDay(string $source, string $upTo): ?string
    {
        return DB::table(self::TABLE)->where('source', $source)->whereBetween('name', ['2000-01-01', $upTo])->max('name');
    }

    /** Everything saved from a service: it was disconnected. */
    public static function forget(string $source): void
    {
        DB::table(self::TABLE)->where('source', $source)->delete();
    }

    /** Forget days too old for any range, and custom dates nobody has asked for in a week. */
    public static function prune(string $beforeDay): int
    {
        return DB::table(self::TABLE)->where('name', '>=', '2000-01-01')->where('name', '<', $beforeDay)->delete()
            + DB::table(self::TABLE)->where('name', 'like', 'custom:%')
                ->where(fn ($query) => $query->whereNull('tried_at')->orWhere('tried_at', '<', now()->subWeek()->toDateTimeString()))->delete();
    }

    private static function row(string $source, string $name): Builder
    {
        return DB::table(self::TABLE)->where('source', $source)->where('name', $name);
    }

    private static function read(?object $row): Snapshot
    {
        $time = fn (?string $value): ?Carbon => $value === null ? null : Carbon::parse($value, config('app.timezone'));
        $data = json_decode((string) $row?->data, true);

        return new Snapshot(is_array($data) ? $data : null, $time($row?->fetched_at), $time($row?->tried_at), $row?->error);
    }
}
