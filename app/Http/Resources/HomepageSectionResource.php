<?php

namespace App\Http\Resources;

use App\Models\HomepageSection;
use App\Models\Product;
use App\Models\Testimonial;
use App\Support\MediaUrl;
use App\Support\SectionLinks;
use App\Support\SectionPictures;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class HomepageSectionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'position' => $this->position,
            // Title and subtitle the admin set for a built-in section; null means the storefront default.
            'custom_title' => $this->custom_title,
            'custom_subtitle' => $this->custom_subtitle,
            'custom_html' => $this->custom_html,
            // ISO 8601 with offset; only the Special prices section carries one.
            'deal_ends_at' => $this->type === 'hot_deals' ? $this->deal_ends_at?->toIso8601String() : null,
            // Shop by occasion: only tiles that are switched on and have somewhere to go.
            'tiles' => $this->type === 'occasions' ? $this->liveTiles() : null,
            // Why Anaiza Nest: lines with something in them, never more than five.
            'reasons' => $this->type === 'why_us' ? $this->liveReasons() : null,
            // The newer sections' wording, pictures, cards and dots (null for the older types, which have none).
            'settings' => in_array($this->type, HomepageSection::SETTINGS_TYPES, true) ? $this->liveSettings() : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function liveSettings(): array
    {
        $settings = is_array($this->settings) ? $this->settings : [];
        $text = fn (string $key): ?string => filled($settings[$key] ?? null) ? trim((string) $settings[$key]) : null;
        $title = $text('title');
        $base = ['eyebrow' => $text('eyebrow'), 'title' => $title];

        return match ($this->type) {
            'rituals' => $base + [
                'link' => self::link($text('link_text'), $settings),
                'cards' => collect($settings['cards'] ?? [])
                    ->filter(fn ($card) => is_array($card) && filled($card['title'] ?? null) && SectionLinks::href($card) !== null)
                    ->take(HomepageSection::MAX_CARDS)
                    ->map(fn (array $card) => [
                        'title' => trim((string) $card['title']),
                        'line' => filled($card['line'] ?? null) ? trim((string) $card['line']) : null,
                        'image' => SectionPictures::payload($card['picture'] ?? null, trim((string) $card['title'])),
                        'href' => SectionLinks::href($card),
                    ] + SectionLinks::describe($card))
                    ->values()
                    ->all(),
            ],
            'unboxing' => $base + [
                'text' => $text('text'),
                'closed' => SectionPictures::payload($settings['closed'] ?? null, $title),
                'opened' => SectionPictures::payload($settings['opened'] ?? null, $title),
            ],
            'shop_table' => $base + [
                'desktop' => SectionPictures::payload($settings['desktop'] ?? null, $title),
                'mobile' => SectionPictures::payload($settings['mobile'] ?? null, $title),
                'dots' => self::dots($settings['dots'] ?? []),
            ],
            'gift_finder' => $base + [
                'text' => $text('text'),
                'button_text' => $text('button_text'),
            ],
            'corporate' => $base + [
                'text' => $text('text'),
                'button_text' => $text('button_text'),
                'link' => self::link($text('button_text'), $settings),
                'image' => SectionPictures::payload($settings['picture'] ?? null, $title),
            ],
            'testimonials' => $base + [
                'count' => self::count($settings['count'] ?? null),
                'items' => Testimonial::query()
                    ->where('is_featured', true)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(self::count($settings['count'] ?? null))
                    ->get()
                    ->map(fn (Testimonial $testimonial) => [
                        'id' => $testimonial->id,
                        'customer_name' => $testimonial->customer_name,
                        'photo_url' => $testimonial->photo_url,
                        'quote' => $testimonial->quote,
                        'rating' => $testimonial->rating,
                    ])
                    ->all(),
            ],
            default => $base,
        };
    }

    /**
     * A section's own link (a category, a page, the gift finder or an address), or null when it has none.
     *
     * @param  array<string, mixed>  $settings
     * @return array{text: ?string, href: string, kind: string, slug: ?string, path: ?string}|null
     */
    private static function link(?string $label, array $settings): ?array
    {
        if (blank($settings['link_type'] ?? null)) {
            return null;
        }

        $href = SectionLinks::href($settings);

        return $href === null ? null : ['text' => $label, 'href' => $href] + SectionLinks::describe($settings);
    }

    private static function count(mixed $value): int
    {
        return is_numeric($value) ? max(1, min(HomepageSection::MAX_TESTIMONIALS, (int) $value)) : 3;
    }

    /**
     * The product dots of a Shop the table picture: at most five, each with its product as a card needs it. A dot whose product is switched off
     * or gone is left out.
     *
     * @return list<array<string, mixed>>
     */
    private static function dots(mixed $dots): array
    {
        $dots = collect(is_array($dots) ? $dots : [])->filter(fn ($dot) => is_array($dot) && is_numeric($dot['product_id'] ?? null))->values();

        $products = Product::query()
            ->whereIn('id', $dots->pluck('product_id')->map(fn ($id) => (int) $id)->all())
            ->where('is_active', true)
            ->with(['images' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
            ->withCount('variants')
            ->get()
            ->keyBy('id');

        $percent = fn ($value): float|int|null => is_numeric($value) ? (fn (float $n) => $n == (int) $n ? (int) $n : round($n, 2))(max(0, min(100, (float) $value))) : null;

        return $dots
            ->filter(fn (array $dot) => $products->has((int) $dot['product_id']))
            ->take(HomepageSection::MAX_DOTS)
            ->map(function (array $dot) use ($products, $percent): array {
                $product = $products->get((int) $dot['product_id']);
                $image = $product->images->first();

                return [
                    'x' => $percent($dot['x'] ?? null) ?? 50,
                    'y' => $percent($dot['y'] ?? null) ?? 50,
                    'mobile_x' => $percent($dot['mobile_x'] ?? null),
                    'mobile_y' => $percent($dot['mobile_y'] ?? null),
                    'product' => [
                        'id' => $product->id,
                        'slug' => $product->slug,
                        'name' => $product->name,
                        'price' => $product->price,
                        'sale_price' => $product->sale_price,
                        'effective_price' => $product->effective_price,
                        'image' => $image ? ($image->display_url_400 ?: $image->display_url) : null,
                        'in_stock' => (int) $product->stock_quantity > 0,
                        'has_variants' => $product->variants_count > 0,
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{label: string, image: ?string, href: string, kind: string, slug: ?string, path: ?string}>
     */
    private function liveTiles(): array
    {
        return collect($this->tiles ?? [])
            ->filter(fn ($tile) => ($tile['is_enabled'] ?? true) && filled($tile['label'] ?? null))
            ->map(fn ($tile) => [
                'label' => trim((string) $tile['label']),
                'image' => self::pictureUrl($tile['image'] ?? null),
                'href' => SectionLinks::href($tile),
            ] + SectionLinks::describe($tile))
            ->filter(fn ($tile) => $tile['href'] !== null)
            ->values()
            ->all();
    }

    /** A tile's picture, or null when it has none or its file is gone (an empty tile, never a broken picture). */
    private static function pictureUrl(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        if (! Str::startsWith($value, ['http://', 'https://']) && ! Storage::disk('public')->exists($value)) {
            return null;
        }

        return MediaUrl::resolve($value);
    }

    /**
     * @return list<array{title: ?string, line: string}>
     */
    private function liveReasons(): array
    {
        return collect($this->reasons ?? [])
            ->filter(fn ($row) => filled($row['line'] ?? null))
            ->map(fn ($row) => [
                'title' => filled($row['title'] ?? null) ? trim((string) $row['title']) : null,
                'line' => trim((string) $row['line']),
            ])
            ->take(HomepageSection::MAX_REASONS)
            ->values()
            ->all();
    }
}
