<?php

namespace App\Support;

use App\Models\HomepageSection;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The pictures of the newer homepage sections (Gifting rituals, Unboxing, Shop the table, Corporate band), kept in the section's `settings`.
 *
 * A picture is one small group in `settings`: `image` (the path of its largest copy, what the upload field shows), `alt`, `focal_x` and `focal_y`
 * (where the subject is, in % from the left and the top, 50/50 by default) and `renditions` (every copy with its size). An upload is checked (JPEG,
 * PNG or WebP, 8 MB, not absurdly large), converted to WebP copies 640, 1000, 1600 and 2400 px wide, never larger than the original (the original's
 * own width is the largest copy when it is narrower than 2400), and the original is deleted. A file that cannot be processed is not kept. Copies
 * that no picture uses any more are deleted. The copies are looked up by path from what was saved before, so a form that does not send them back
 * loses nothing.
 */
final class SectionPictures
{
    public const WIDTHS = [640, 1000, 1600, 2400];

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Beyond this many pixels a photo is refused (decoding it would need more memory than the host has). */
    public const MAX_PIXELS = 36_000_000;

    /** Narrower than this, a heads-up is shown in the admin (the picture is still accepted). */
    public const MIN_WIDTH = 1200;

    public const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public const UPLOAD_DIRECTORY = 'homepage/uploads';

    public const GENERATED_DIRECTORY = 'homepage/generated';

    /** The pictures a section's settings may hold directly (each type uses some of them). */
    public const SLOTS = ['closed', 'opened', 'desktop', 'mobile', 'picture'];

    /**
     * Runs on every save of a section whose settings changed.
     */
    public static function process(HomepageSection $section): void
    {
        if (! $section->isDirty('settings')) {
            return;
        }

        $settings = $section->settings;
        $before = self::decode($section->getRawOriginal('settings'));
        $disk = Storage::disk('public');

        // Every copy saved before, by the path of its largest copy.
        $known = [];
        foreach (self::pictures($before) as $picture) {
            if (is_string($picture['image'] ?? null) && is_array($picture['renditions'] ?? null)) {
                $known[$picture['image']] = $picture['renditions'];
            }
        }

        if (is_array($settings)) {
            foreach (self::SLOTS as $slot) {
                if (is_array($settings[$slot] ?? null)) {
                    $settings[$slot] = self::processOne($disk, $settings[$slot], $known);
                }
            }

            if (is_array($settings['cards'] ?? null)) {
                foreach ($settings['cards'] as $key => $card) {
                    if (is_array($card) && is_array($card['picture'] ?? null)) {
                        $settings['cards'][$key]['picture'] = self::processOne($disk, $card['picture'], $known);
                    }
                }
            }
        }

        // Copies no picture uses any more.
        $kept = [];
        foreach (self::pictures($settings) as $picture) {
            foreach ((array) ($picture['renditions'] ?? []) as $copy) {
                $kept[] = $copy['path'] ?? null;
            }
        }
        foreach ($known as $renditions) {
            foreach ($renditions as $copy) {
                $path = $copy['path'] ?? null;
                if (is_string($path) && ! in_array($path, $kept, true) && Str::startsWith($path, self::GENERATED_DIRECTORY.'/')) {
                    $disk->delete($path);
                }
            }
        }

        $section->settings = $settings;
    }

    /** A section that is deleted takes its copies with it. */
    public static function deleteAll(HomepageSection $section): void
    {
        $disk = Storage::disk('public');

        foreach (self::pictures($section->settings) as $picture) {
            foreach ((array) ($picture['renditions'] ?? []) as $copy) {
                if (is_string($copy['path'] ?? null) && Str::startsWith($copy['path'], self::GENERATED_DIRECTORY.'/')) {
                    $disk->delete($copy['path']);
                }
            }
        }
    }

    /**
     * Every picture group in a settings array.
     *
     * @return list<array<string, mixed>>
     */
    public static function pictures(mixed $settings): array
    {
        if (! is_array($settings)) {
            return [];
        }

        $found = [];
        foreach (self::SLOTS as $slot) {
            if (is_array($settings[$slot] ?? null)) {
                $found[] = $settings[$slot];
            }
        }
        foreach ((array) ($settings['cards'] ?? []) as $card) {
            if (is_array($card) && is_array($card['picture'] ?? null)) {
                $found[] = $card['picture'];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $picture
     * @param  array<string, list<array{path: string, width: int, height: int}>>  $known
     * @return array<string, mixed>
     */
    private static function processOne(Filesystem $disk, array $picture, array $known): array
    {
        $image = $picture['image'] ?? null;
        // An upload field holds a list of one; a stored value is a string.
        if (is_array($image)) {
            $image = collect($image)->first(fn ($value) => is_string($value));
        }
        $image = is_string($image) && $image !== '' ? $image : null;

        $picture['focal_x'] = self::percent($picture['focal_x'] ?? null);
        $picture['focal_y'] = self::percent($picture['focal_y'] ?? null);
        $picture['alt'] = filled($picture['alt'] ?? null) ? trim((string) $picture['alt']) : null;

        if ($image === null || Str::startsWith($image, ['http://', 'https://'])) {
            // Only uploads are served (an address typed by hand has no copies and no size).
            return ['image' => null, 'renditions' => null] + $picture;
        }

        if (Str::startsWith($image, self::GENERATED_DIRECTORY.'/')) {
            $renditions = $known[$image] ?? (is_array($picture['renditions'] ?? null) ? $picture['renditions'] : null);

            return ['image' => $renditions === null ? null : $image, 'renditions' => $renditions] + $picture;
        }

        $copies = self::convert($disk, $image);

        return ['image' => $copies === null ? null : end($copies)['path'], 'renditions' => $copies] + $picture;
    }

    /**
     * Turns an upload into WebP copies, smallest first. Null when it is not an acceptable picture (the upload is deleted either way).
     *
     * @return list<array{path: string, width: int, height: int}>|null
     */
    private static function convert(Filesystem $disk, string $upload): ?array
    {
        $written = [];

        try {
            if (! $disk->exists($upload)) {
                return null;
            }

            $absolute = $disk->path($upload);
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($absolute);
            $size = @getimagesize($absolute);

            if (! in_array($mime, self::ALLOWED_TYPES, true) || $size === false || $disk->size($upload) > self::MAX_BYTES || $size[0] * $size[1] > self::MAX_PIXELS) {
                return null;
            }

            $source = WebpImage::decode($absolute);
            $source->orient();

            $disk->makeDirectory(self::GENERATED_DIRECTORY);
            $name = (string) Str::uuid();

            // Never made larger: only the widths the original reaches, plus its own width when it is narrower than the largest.
            $made = array_values(array_filter(self::WIDTHS, fn (int $width) => $width <= $source->width()));
            if (! in_array($source->width(), $made, true) && $source->width() < max(self::WIDTHS)) {
                $made[] = $source->width();
            }
            sort($made);

            $copies = [];
            foreach ($made as $width) {
                $copy = clone $source;
                if ($copy->width() > $width) {
                    $copy->scaleDown(width: $width);
                }

                $path = self::GENERATED_DIRECTORY."/{$name}-{$width}.webp";
                $disk->put($path, WebpImage::encode($copy));
                $written[] = $path;
                $copies[] = ['path' => $path, 'width' => $copy->width(), 'height' => $copy->height()];
            }

            return $copies === [] ? null : $copies;
        } catch (\Throwable $e) {
            Log::error('Homepage section picture conversion failed.', ['file' => $upload, 'error' => $e->getMessage()]);
            foreach ($written as $path) {
                $disk->delete($path);
            }

            return null;
        } finally {
            if ($disk->exists($upload) && ! Str::startsWith($upload, self::GENERATED_DIRECTORY.'/')) {
                $disk->delete($upload);
            }
        }
    }

    private static function percent(mixed $value): float|int
    {
        if (! is_numeric($value)) {
            return 50;
        }

        $number = max(0, min(100, (float) $value));

        return $number == (int) $number ? (int) $number : round($number, 2);
    }

    private static function decode(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }

        return is_string($raw) ? (json_decode($raw, true) ?: null) : null;
    }

    // ---- What the API says

    /**
     * One picture as the storefront needs it, in the same shape as the site settings' homepage pictures plus the focal point. Null when there is
     * no picture or its largest copy is gone. An empty alt falls back to the given title.
     *
     * @return array{src: string, srcset: string, width: int, height: int, alt: string, focal: array{x: float|int, y: float|int}}|null
     */
    public static function payload(mixed $picture, ?string $fallbackAlt = null): ?array
    {
        if (! is_array($picture) || ! is_array($picture['renditions'] ?? null) || $picture['renditions'] === []) {
            return null;
        }

        $urls = [];
        foreach ($picture['renditions'] as $copy) {
            if (! is_array($copy) || ! is_string($copy['path'] ?? null) || ! isset($copy['width'], $copy['height'])) {
                return null;
            }
            $url = (string) MediaUrl::resolve($copy['path']);
            $urls[] = ['url' => Str::startsWith($url, '/') ? url($url) : $url, 'width' => (int) $copy['width'], 'height' => (int) $copy['height'], 'path' => $copy['path']];
        }

        $largest = end($urls);

        if (! Storage::disk('public')->exists($largest['path'])) {
            return null;
        }

        $alt = filled($picture['alt'] ?? null) ? trim((string) $picture['alt']) : trim((string) $fallbackAlt);

        return [
            'src' => $largest['url'],
            'srcset' => implode(', ', array_map(fn (array $copy) => "{$copy['url']} {$copy['width']}w", $urls)),
            'width' => $largest['width'],
            'height' => $largest['height'],
            'alt' => $alt,
            'focal' => ['x' => self::percent($picture['focal_x'] ?? null), 'y' => self::percent($picture['focal_y'] ?? null)],
        ];
    }

    // ---- The admin's heads-up

    /**
     * Width and height of what an upload field holds: a fresh upload, or a picture already saved (read from its file).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function dimensions(mixed $state): ?array
    {
        $value = is_array($state) ? collect($state)->first() : $state;

        try {
            if ($value instanceof UploadedFile) {
                $size = @getimagesize($value->getRealPath());
            } elseif (is_string($value) && $value !== '' && Storage::disk('public')->exists($value)) {
                $size = @getimagesize(Storage::disk('public')->path($value));
            } else {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $size ? [(int) $size[0], (int) $size[1]] : null;
    }

    /**
     * The calm warnings for a fresh upload: narrower than 1200 px, a shape far from the one asked for (more than 5%), or, for a pair (the
     * Unboxing pictures), a shape more than 2% different from the other picture. Never a block: the picture is still uploaded.
     *
     * @return list<string>
     */
    public static function problems(mixed $state, ?float $ratio = null, mixed $pairState = null): array
    {
        $value = is_array($state) ? collect($state)->first() : $state;

        if (! $value instanceof UploadedFile || ($size = self::dimensions($value)) === null) {
            return [];
        }

        [$width, $height] = $size;
        $problems = [];

        if ($width < self::MIN_WIDTH) {
            $problems[] = 'narrower than '.self::MIN_WIDTH.' px, so it can look soft on a large screen';
        }

        $own = $width / max($height, 1);

        if ($ratio !== null && abs($own - $ratio) / $ratio > 0.05) {
            $problems[] = 'a different shape from the one this place needs';
        }

        if (($pair = self::dimensions($pairState)) !== null) {
            $other = $pair[0] / max($pair[1], 1);

            if (abs($own - $other) / $other > 0.02) {
                $problems[] = 'a different shape from the other Unboxing picture (both should be the same shape, so one can replace the other)';
            }
        }

        return $problems;
    }

    public static function warn(mixed $state, ?float $ratio = null, mixed $pairState = null): void
    {
        $problems = self::problems($state, $ratio, $pairState);

        if ($problems === []) {
            return;
        }

        $size = self::dimensions($state);

        Notification::make()
            ->warning()
            ->title('Picture heads-up')
            ->body('This picture is '.($size ? "{$size[0]} x {$size[1]} px" : 'uploaded').': '.implode('; ', $problems).'. It has still been uploaded; this is only a heads-up.')
            ->send();
    }
}
