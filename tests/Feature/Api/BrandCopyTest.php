<?php

namespace Tests\Feature\Api;

use App\Models\HomepageSection;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Anaiza Nest speaks in its own name (started in 2026): no other company and no older trading history anywhere in what the shop says, in its defaults,
 * its seeds, its pages or its docs. The pattern is written so this file does not match itself.
 */
class BrandCopyTest extends TestCase
{
    use RefreshDatabase;

    /** Another company's name (any spelling and case; "Steadfast signs" is not it) or that older year. */
    public const CLAIM = '/\bfast[\s\-]?signs|since\s+20(?:03)|trading\s+(?:in\s+bangladesh\s+)?since|20(?:03)/i';

    public function test_the_defaults_the_api_falls_back_to_make_no_such_claim(): void
    {
        SiteSetting::create(['site_name' => 'Anaiza Nest']);
        $settings = $this->getJson('/api/site-settings')->assertOk()->json('data');

        $this->assertStringStartsWith('Anaiza Nest curates', SiteSetting::defaultBrandDescription());

        foreach ([
            SiteSetting::defaultBrandDescription(),
            SiteSetting::defaultFooterAbout(),
            SiteSetting::defaultCopyrightText(),
            $settings['brand_description'],
            $settings['footer_about'],
            $settings['footer_copyright_text'],
            implode(' ', HomepageSection::KIT_REASONS),
        ] as $text) {
            $this->assertDoesNotMatchRegularExpression(self::CLAIM, (string) $text);
        }
    }

    public function test_the_seeded_and_stored_texts_make_no_such_claim(): void
    {
        HomepageSection::insertKitLines();
        HomepageSection::addKitOccasions();

        // Every text column of every table after the migrations and the kit buttons, as a fresh shop would have it.
        foreach (\DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'") as $table) {
            foreach (\DB::table($table->name)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    if (is_string($value)) {
                        $this->assertDoesNotMatchRegularExpression(self::CLAIM, $value, "{$table->name}.{$column}");
                    }
                }
            }
        }
    }

    public function test_no_file_in_the_repository_makes_the_claim(): void
    {
        $roots = ['app', 'config', 'database/migrations', 'database/seeders', 'database/factories', 'resources', 'routes', 'docs', 'tests', 'public'];
        $checked = 0;

        foreach ($roots as $root) {
            if (! File::isDirectory(base_path($root))) {
                continue;
            }

            foreach (File::allFiles(base_path($root)) as $file) {
                $path = str_replace('\\', '/', $file->getRelativePathname());

                // public/storage is the link to uploaded files (the shop's media, not its code or copy).
                if ($root === 'public' && ($path === 'storage' || str_starts_with($path, 'storage/'))) {
                    continue;
                }

                // Pictures, fonts and the framework's own published, minified admin assets are not the shop's words.
                if (preg_match('/\.(png|jpe?g|webp|gif|ico|svg|woff2?|ttf|otf|pdf|zip|map)$/i', $path) || ($root === 'public' && preg_match('#^(js|css)/filament/#', $path))) {
                    continue;
                }

                $this->assertDoesNotMatchRegularExpression(self::CLAIM, $file->getContents(), "{$root}/{$path}");
                $checked++;
            }
        }

        foreach (['README.md', 'AGENTS.md', 'CLAUDE.md'] as $file) {
            if (File::exists(base_path($file))) {
                $this->assertDoesNotMatchRegularExpression(self::CLAIM, File::get(base_path($file)), $file);
                $checked++;
            }
        }

        $this->assertGreaterThan(100, $checked);
    }
}
