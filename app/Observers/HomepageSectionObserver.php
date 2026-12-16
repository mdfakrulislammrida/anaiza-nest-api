<?php

namespace App\Observers;

use App\Models\HomepageSection;
use App\Support\SectionPictures;
use App\Support\WebpImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Runs an "occasion" tile's uploaded picture through the WebP pipeline: decoded, capped at 600px wide
 * (a tile is never shown larger than a phone column) and stored as WebP, so the homepage never
 * carries a heavy original. Pictures that are already converted, or are external URLs, are left alone.
 * A conversion failure keeps the original upload and is logged; it never blocks saving the section.
 */
class HomepageSectionObserver
{
    private const TILE_MAX_WIDTH = 600;

    private const DIRECTORY = 'occasions/generated';

    public function saving(HomepageSection $section): void
    {
        // The newer sections' pictures (settings): their own WebP copies, see SectionPictures.
        SectionPictures::process($section);

        $tiles = $section->tiles;

        if (! is_array($tiles) || $tiles === []) {
            return;
        }

        $disk = Storage::disk('public');

        foreach ($tiles as $index => $tile) {
            $path = $tile['image'] ?? null;

            if (! is_string($path) || $path === '' || Str::startsWith($path, ['http://', 'https://']) || Str::startsWith($path, self::DIRECTORY.'/')) {
                continue;
            }

            try {
                if (! $disk->exists($path)) {
                    // The file is gone (an upload converted and removed by an earlier save, still held by a form that was not refilled).
                    // A path to nothing is cleared, so the tile is plainly empty and the admin can add the picture again.
                    Log::warning('An occasion tile pointed at a picture that no longer exists; it was cleared.', ['section_id' => $section->id, 'path' => $path]);
                    $tiles[$index]['image'] = null;

                    continue;
                }

                $image = WebpImage::decode($disk->path($path));
                if ($image->width() > self::TILE_MAX_WIDTH) {
                    $image->scaleDown(width: self::TILE_MAX_WIDTH);
                }

                $disk->makeDirectory(self::DIRECTORY);
                $converted = self::DIRECTORY.'/'.Str::uuid().'-tile.webp';
                $disk->put($converted, WebpImage::encode($image));

                $tiles[$index]['image'] = $converted;
                $disk->delete($path);
            } catch (\Throwable $e) {
                Log::error('Occasion tile image conversion failed.', ['section_id' => $section->id, 'error' => $e->getMessage()]);
            }
        }

        $section->tiles = $tiles;
    }

    /** A deleted section's settings pictures are deleted with it (the occasion tiles' pictures are left as before). */
    public function deleted(HomepageSection $section): void
    {
        SectionPictures::deleteAll($section);
    }
}
