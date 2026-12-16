<?php

namespace Tests\Feature\Api;

use App\Filament\Pages\ManageMarketingSettings;
use App\Filament\Resources\HomepageSectionResource\Pages\CreateHomepageSection;
use App\Filament\Resources\HomepageSectionResource\Pages\EditHomepageSection;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Product;
use App\Models\Testimonial;
use App\Models\User;
use App\Support\SectionPictures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** HP2: the newer homepage sections (settings), their pictures, the shop-the-table dots, and two wording fixes. */
class HomepageSettingsSectionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function upload(int $width, int $height, string $name = 'photo'): string
    {
        return UploadedFile::fake()->image("{$name}.jpg", $width, $height)->storeAs(SectionPictures::UPLOAD_DIRECTORY, "{$name}-{$width}x{$height}.jpg", 'public');
    }

    /** @return list<array<string, mixed>> */
    private function served(): array
    {
        return $this->getJson('/api/homepage-sections')->assertOk()->json('data');
    }

    private function servedType(string $type): ?array
    {
        return collect($this->served())->firstWhere('type', $type);
    }

    private function product(string $name, bool $active = true): Product
    {
        $category = Category::firstOrCreate(['slug' => 'tea-sets'], ['name' => 'Tea Sets']);

        return Product::create(['category_id' => $category->id, 'name' => $name, 'slug' => str($name)->slug(), 'price' => 2400, 'sale_price' => 1900, 'stock_quantity' => 3, 'sku' => 'S-'.str($name)->slug(), 'is_active' => $active]);
    }

    public function test_the_migration_goes_up_down_and_up_again(): void
    {
        $migration = require database_path('migrations/2026_12_15_100000_add_settings_to_homepage_sections.php');

        $this->assertTrue(Schema::hasColumn('homepage_sections', 'settings'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('homepage_sections', 'settings'));
        $this->assertTrue(Schema::hasColumn('homepage_sections', 'tiles'), 'the other columns stay');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('homepage_sections', 'settings'));
    }

    public function test_every_new_type_starts_switched_off_and_is_not_served_until_switched_on(): void
    {
        foreach (HomepageSection::SETTINGS_TYPES as $i => $type) {
            $section = HomepageSection::create(['type' => $type, 'position' => 10 + $i, 'settings' => ['title' => "Title {$type}"]]);

            $this->assertFalse($section->fresh()->is_enabled, $type);
            $this->assertNull($this->servedType($type), $type);

            $section->update(['is_enabled' => true]);
            $served = $this->servedType($type);
            $this->assertSame("Title {$type}", $served['settings']['title'], $type);
            $this->assertArrayHasKey('eyebrow', $served['settings']);
        }

        // An older type is still switched on by default and carries no settings.
        HomepageSection::create(['type' => 'why_us', 'position' => 30, 'reasons' => [['title' => null, 'line' => 'A line']]]);
        $why = $this->servedType('why_us');
        $this->assertNull($why['settings']);
        $this->assertSame([['title' => null, 'line' => 'A line']], $why['reasons']);
        // Switched on explicitly, a new type is on.
        $this->assertTrue(HomepageSection::create(['type' => 'gift_finder', 'position' => 40, 'is_enabled' => true])->fresh()->is_enabled);
    }

    public function test_the_older_sections_are_served_exactly_as_before(): void
    {
        foreach (HomepageSection::DEFAULT_ORDER as $type) {
            $section = collect($this->served())->firstWhere('type', $type);
            $this->assertSame(['id', 'type', 'position', 'custom_title', 'custom_subtitle', 'custom_html', 'deal_ends_at', 'tiles', 'reasons', 'settings'], array_keys($section));
            $this->assertNull($section['settings']);
        }
    }

    public function test_a_picture_gets_its_webp_copies_and_a_focal_point_and_is_served_in_the_homepage_pictures_shape(): void
    {
        $section = HomepageSection::create(['type' => 'corporate', 'position' => 9, 'is_enabled' => true, 'settings' => [
            'title' => 'Gifts for your team',
            'picture' => ['image' => $upload = $this->upload(3000, 1500), 'alt' => null, 'focal_x' => 30, 'focal_y' => 140],
        ]]);

        $picture = $section->fresh()->settings['picture'];
        $this->assertSame([640, 1000, 1600, 2400], array_column($picture['renditions'], 'width'));
        $this->assertSame([320, 500, 800, 1200], array_column($picture['renditions'], 'height'));
        $this->assertStringStartsWith(SectionPictures::GENERATED_DIRECTORY.'/', $picture['image']);
        $this->assertStringEndsWith('-2400.webp', $picture['image']);
        Storage::disk('public')->assertMissing($upload);
        // A focal point outside 0-100 is kept inside it.
        $this->assertSame([30, 100], [$picture['focal_x'], $picture['focal_y']]);

        $served = $this->servedType('corporate')['settings']['image'];
        $this->assertSame(['src', 'srcset', 'width', 'height', 'alt', 'focal'], array_keys($served));
        $this->assertStringStartsWith('http', $served['src']);
        $this->assertSame(4, preg_match_all('/ \d+w(,|$)/', $served['srcset']));
        $this->assertStringContainsString(' 640w, ', $served['srcset']);
        $this->assertSame([2400, 1200], [$served['width'], $served['height']]);
        // No alt: the title.
        $this->assertSame('Gifts for your team', $served['alt']);
        $this->assertSame(['x' => 30, 'y' => 100], $served['focal']);
    }

    public function test_a_picture_is_never_made_larger_than_it_is_and_the_focal_point_defaults_to_the_middle(): void
    {
        $section = HomepageSection::create(['type' => 'corporate', 'position' => 9, 'settings' => ['picture' => ['image' => $this->upload(1300, 900)]]]);
        $picture = $section->fresh()->settings['picture'];

        $this->assertSame([640, 1000, 1300], array_column($picture['renditions'], 'width'));
        $this->assertSame([50, 50], [$picture['focal_x'], $picture['focal_y']]);

        $small = HomepageSection::create(['type' => 'corporate', 'position' => 10, 'settings' => ['picture' => ['image' => $this->upload(500, 400, 'small')]]]);
        $this->assertSame([500], array_column($small->fresh()->settings['picture']['renditions'], 'width'));
    }

    public function test_replacing_a_picture_deletes_its_old_copies_and_a_save_without_a_change_keeps_them(): void
    {
        $section = HomepageSection::create(['type' => 'unboxing', 'position' => 9, 'settings' => [
            'closed' => ['image' => $this->upload(1600, 1200, 'closed')],
            'opened' => ['image' => $this->upload(1600, 1200, 'opened')],
        ]]);
        $old = array_column($section->fresh()->settings['closed']['renditions'], 'path');
        $opened = array_column($section->fresh()->settings['opened']['renditions'], 'path');

        // Saved again as a form sends it back: the paths only, no copies list. Nothing is converted or lost.
        $settings = $section->fresh()->settings;
        unset($settings['closed']['renditions'], $settings['opened']['renditions']);
        $section->fresh()->update(['settings' => $settings + ['title' => 'Opened slowly']]);
        $this->assertSame($old, array_column($section->fresh()->settings['closed']['renditions'], 'path'));
        $this->assertCount(6, Storage::disk('public')->allFiles(SectionPictures::GENERATED_DIRECTORY));

        $settings = $section->fresh()->settings;
        $settings['closed']['image'] = $this->upload(1600, 1200, 'closed-again');
        $section->fresh()->update(['settings' => $settings]);

        foreach ($old as $path) {
            Storage::disk('public')->assertMissing($path);
        }
        foreach ($opened as $path) {
            Storage::disk('public')->assertExists($path);
        }

        // A deleted section takes its copies with it.
        $section->fresh()->delete();
        $this->assertSame([], Storage::disk('public')->allFiles(SectionPictures::GENERATED_DIRECTORY));
    }

    public function test_a_file_that_is_not_a_picture_or_is_too_big_is_refused_and_not_kept(): void
    {
        $disk = Storage::disk('public');
        $disk->put(SectionPictures::UPLOAD_DIRECTORY.'/fake.jpg', 'this is not a picture');

        $section = HomepageSection::create(['type' => 'corporate', 'position' => 9, 'settings' => ['picture' => ['image' => SectionPictures::UPLOAD_DIRECTORY.'/fake.jpg']]]);

        $this->assertNull($section->fresh()->settings['picture']['image']);
        $disk->assertMissing(SectionPictures::UPLOAD_DIRECTORY.'/fake.jpg');
        $this->assertSame(8 * 1024 * 1024, SectionPictures::MAX_BYTES);
    }

    public function test_rituals_are_served_with_their_cards_links_and_pictures(): void
    {
        Category::create(['name' => 'Tea Sets', 'slug' => 'tea-sets']);
        $card = fn (string $title, array $link, ?string $image = null) => ['title' => $title, 'line' => "{$title}, slowly.", 'picture' => ['image' => $image, 'alt' => null]] + $link;

        HomepageSection::create(['type' => 'rituals', 'position' => 9, 'is_enabled' => true, 'settings' => [
            'eyebrow' => 'Small rituals',
            'title' => 'Gifting rituals',
            'link_text' => 'See every ritual',
            'link_type' => 'custom',
            'custom_url' => '/shop',
            'cards' => [
                $card('Morning tea', ['link_type' => 'category', 'link_category' => 'tea-sets'], $this->upload(1200, 1500, 'morning')),
                $card('Eid visit', ['link_type' => 'gift_finder']),
                $card('No link', ['link_type' => 'custom', 'custom_url' => 'javascript:alert(1)']),
                $card('Housewarming', ['link_type' => 'custom', 'custom_url' => '/category/tea-sets']),
            ],
        ]]);

        $settings = $this->servedType('rituals')['settings'];

        $this->assertSame(['eyebrow', 'title', 'link', 'cards'], array_keys($settings));
        $this->assertSame(['text' => 'See every ritual', 'href' => '/shop', 'kind' => 'custom', 'slug' => null, 'path' => '/shop'], $settings['link']);
        $this->assertSame(['Morning tea', 'Eid visit', 'Housewarming'], array_column($settings['cards'], 'title'));
        $this->assertSame(['title', 'line', 'image', 'href', 'kind', 'slug', 'path'], array_keys($settings['cards'][0]));
        $this->assertSame('/category/tea-sets', $settings['cards'][0]['href']);
        $this->assertSame('Morning tea', $settings['cards'][0]['image']['alt']);
        $this->assertSame(['x' => 50, 'y' => 50], $settings['cards'][0]['image']['focal']);
        $this->assertNull($settings['cards'][1]['image']);
        $this->assertSame('/gift-finder', $settings['cards'][1]['href']);
    }

    public function test_shop_the_table_serves_at_most_five_dots_and_drops_a_switched_off_product(): void
    {
        $products = collect(range(1, 6))->map(fn (int $i) => $this->product("Cup {$i}"));
        $off = $this->product('Hidden cup', active: false);
        $products->first()->images()->create(['url' => 'products/cup.jpg', 'url_400' => 'products/cup-400.jpg', 'sort_order' => 0]);

        $dots = [['product_id' => $off->id, 'x' => 10, 'y' => 10], ['product_id' => 99999, 'x' => 5, 'y' => 5]];
        foreach ($products as $i => $product) {
            $dots[] = ['product_id' => $product->id, 'x' => 10 + $i * 10, 'y' => 40, 'mobile_x' => $i === 0 ? 22.5 : null, 'mobile_y' => null];
        }

        HomepageSection::create(['type' => 'shop_table', 'position' => 9, 'is_enabled' => true, 'settings' => ['title' => 'Shop the table', 'dots' => $dots]]);

        $settings = $this->servedType('shop_table')['settings'];

        $this->assertSame(['eyebrow', 'title', 'desktop', 'mobile', 'dots'], array_keys($settings));
        $this->assertCount(5, $settings['dots']);
        $this->assertNotContains($off->id, array_column(array_column($settings['dots'], 'product'), 'id'));
        $this->assertSame(['Cup 1', 'Cup 2', 'Cup 3', 'Cup 4', 'Cup 5'], array_column(array_column($settings['dots'], 'product'), 'name'));

        $first = $settings['dots'][0];
        $this->assertSame(['x' => 10, 'y' => 40, 'mobile_x' => 22.5, 'mobile_y' => null], array_intersect_key($first, array_flip(['x', 'y', 'mobile_x', 'mobile_y'])));
        $this->assertSame(['id', 'slug', 'name', 'price', 'sale_price', 'effective_price', 'image', 'in_stock', 'has_variants'], array_keys($first['product']));
        $this->assertSame([2400, 1900, 1900, true, false], [$first['product']['price'], $first['product']['sale_price'], $first['product']['effective_price'], $first['product']['in_stock'], $first['product']['has_variants']]);
        $this->assertStringEndsWith('products/cup-400.jpg', $first['product']['image']);
        $this->assertNull($settings['dots'][1]['product']['image']);
    }

    public function test_customer_reviews_serve_the_newest_featured_ones_up_to_the_count(): void
    {
        foreach (range(1, 4) as $i) {
            Testimonial::create(['customer_name' => "Customer {$i}", 'quote' => "Quote {$i}", 'rating' => 5, 'is_featured' => $i !== 2]);
        }

        HomepageSection::create(['type' => 'testimonials', 'position' => 9, 'is_enabled' => true, 'settings' => ['title' => 'Kind words', 'count' => 2]]);

        $settings = $this->servedType('testimonials')['settings'];
        $this->assertSame(2, $settings['count']);
        $this->assertSame(['Customer 4', 'Customer 3'], array_column($settings['items'], 'customer_name'));
        $this->assertSame(['id', 'customer_name', 'photo_url', 'quote', 'rating'], array_keys($settings['items'][0]));
    }

    public function test_the_text_sections_serve_their_wording(): void
    {
        HomepageSection::create(['type' => 'gift_finder', 'position' => 9, 'is_enabled' => true, 'settings' => ['eyebrow' => ' Not sure? ', 'title' => 'Find a gift', 'text' => 'Three questions.', 'button_text' => 'Start']]);

        $this->assertSame(['eyebrow' => 'Not sure?', 'title' => 'Find a gift', 'text' => 'Three questions.', 'button_text' => 'Start'], $this->servedType('gift_finder')['settings']);
    }

    public function test_the_admin_heads_up_for_a_narrow_picture_and_an_unboxing_pair_of_different_shapes(): void
    {
        $narrow = UploadedFile::fake()->image('n.jpg', 1000, 750);
        $this->assertNotSame([], array_filter(SectionPictures::problems([$narrow]), fn ($p) => str_contains($p, 'narrower than 1200')));

        $wide = UploadedFile::fake()->image('w.jpg', 2400, 1200);
        $this->assertSame([], SectionPictures::problems([$wide], 2.0));
        $this->assertNotSame([], SectionPictures::problems([$wide], 0.8));

        $closed = $this->upload(1600, 1200, 'pair');
        $this->assertSame([], SectionPictures::problems([UploadedFile::fake()->image('a.jpg', 1600, 1200)], null, $closed));
        $this->assertNotSame([], SectionPictures::problems([UploadedFile::fake()->image('b.jpg', 1600, 1100)], null, $closed));
    }

    public function test_the_admin_form_starts_a_new_type_switched_off_and_saves_an_unboxing_with_its_pictures(): void
    {
        $this->actingAs(User::factory()->create(['role_id' => null]));

        Livewire::test(CreateHomepageSection::class)
            ->fillForm(['type' => 'unboxing'])
            ->assertFormSet(['is_enabled' => false])
            ->fillForm(['type' => 'why_us'])
            ->assertFormSet(['is_enabled' => true]);

        $section = HomepageSection::create(['type' => 'unboxing', 'position' => 9]);

        Livewire::test(EditHomepageSection::class, ['record' => $section->getRouteKey()])
            ->assertFormFieldIsVisible('settings.closed.image')
            ->assertFormFieldIsHidden('settings.cards')
            ->assertFormFieldIsHidden('tiles')
            ->fillForm(['settings.title' => 'Opened slowly', 'settings.text' => 'The ribbon, the paper, then the piece.', 'settings.closed.focal_x' => 40])
            ->set('data.settings.closed.image', [UploadedFile::fake()->image('closed.jpg', 1600, 1200)])
            ->set('data.settings.opened.image', [UploadedFile::fake()->image('opened.jpg', 1600, 1200)])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = $section->fresh()->settings;
        $this->assertSame('Opened slowly', $settings['title']);
        $this->assertSame([640, 1000, 1600], array_column($settings['closed']['renditions'], 'width'));
        $this->assertSame(40, $settings['closed']['focal_x']);
        $this->assertNotNull($settings['opened']['renditions']);
    }

    public function test_the_kit_lines_carry_no_group_or_year_claim(): void
    {
        $this->assertTrue(HomepageSection::insertKitLines());

        $lines = implode(' ', array_column(HomepageSection::where('type', 'why_us')->sole()->reasons, 'line'));
        $this->assertDoesNotMatchRegularExpression(BrandCopyTest::CLAIM, $lines.' '.implode(' ', HomepageSection::KIT_REASONS));
    }

    public function test_the_openai_settings_say_what_the_switches_now_do(): void
    {
        $this->actingAs(User::factory()->create(['role_id' => null]));

        Livewire::test(ManageMarketingSettings::class)
            ->assertSee('Sends each Purchase to OpenAI Ads from the server: cash on delivery when the order is placed, wallet orders when the payment is verified.')
            ->assertSee('When on, each confirmed order is sent to OpenAI Ads.')
            ->assertSee('When on, OpenAI only checks the event and does not count it. Turn off to count real purchases.')
            ->assertDontSee('Not working yet')
            ->assertDontSee('does not send anything to OpenAI yet');
    }
}
