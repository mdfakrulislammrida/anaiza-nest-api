<?php

namespace App\Http\Resources;

use App\Support\HtmlSanitizer;
use App\Support\MediaUrl;
use App\Support\Preorder;
use App\Support\Seo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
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
            'name' => $this->name,
            'slug' => $this->slug,
            // Downgraded here, once, server-side -- every consumer of this
            // API (today just the Next.js storefront) gets HTML that can
            // never introduce a second <h1>, regardless of what an admin
            // pastes into the rich editor.
            'description' => HtmlSanitizer::downgradeH1($this->description),
            'short_description' => $this->short_description,
            'summary' => $this->summary,
            // Only complete rows reach the storefront; a half-filled admin row is dropped.
            'specifications' => collect($this->specifications ?? [])
                ->filter(fn ($row) => filled($row['label'] ?? null) && filled($row['value'] ?? null))
                ->map(fn ($row) => ['label' => $row['label'], 'value' => $row['value']])
                ->values(),
            // What is in the box: plain lines, blanks dropped. Empty list means the section is hidden.
            'box_contents' => collect($this->box_contents ?? [])
                ->map(fn ($row) => trim((string) (is_array($row) ? ($row['line'] ?? '') : $row)))
                ->filter()
                ->values(),
            'care_instructions' => filled($this->care_instructions) ? trim($this->care_instructions) : null,
            'gift_box_included' => (bool) $this->gift_box_included,
            // From approved reviews only. The average is null until there is a review, so nothing shows a rating by default.
            'rating_count' => (int) ($this->rating_count ?? 0),
            'rating_average' => ($this->rating_count ?? 0) > 0 ? round((float) $this->rating_average, 1) : null,
            'gtin' => $this->gtin,
            'mpn' => $this->mpn,
            'price' => $this->price,
            'sale_price' => $this->sale_price,
            'effective_price' => $this->effective_price,
            'on_sale' => $this->on_sale,
            'discount_percent' => $this->discount_percent,
            'stock_quantity' => $this->stock_quantity,
            'sku' => $this->sku,
            'is_new' => $this->is_new,
            'is_featured' => $this->is_featured,
            'is_active' => $this->is_active,
            // Pre-order: on while the switch is on and there is no stock to sell. The date and the note are the shop's words for the customer; remaining is how
            // many more can be pre-ordered (null = no limit). A product that is not a pre-order says false and null for all of it.
            'is_preorder' => $preorder = Preorder::applies($this->resource),
            'preorder_expected_date' => $preorder && $this->preorder_expected_date ? $this->preorder_expected_date->toDateString() : null,
            'preorder_note' => $preorder ? $this->preorder_note : null,
            'preorder_remaining' => $preorder ? Preorder::remaining($this->resource, isset($this->resource->open_preorder_units) ? (int) $this->resource->open_preorder_units : null) : null,
            'video' => [
                'url' => $this->video_url,
                'file' => MediaUrl::resolve($this->video_file),
                'poster' => MediaUrl::resolve($this->video_poster),
            ],
            'seo' => [
                'meta_title' => $this->meta_title ?: $this->name,
                'meta_description' => $this->meta_description,
                'og_image' => MediaUrl::resolve($this->og_image),
            ] + Seo::block(
                $this->meta_title ?: $this->name,
                $this->meta_description,
                $this->og_image,
                // The main picture (first by position), then the category's own picture. Only from what is already loaded, so a long list costs no extra queries.
                $this->relationLoaded('images') ? $this->images->first()?->url : null,
                $this->relationLoaded('category') ? ($this->category?->seo_image ?: $this->category?->thumbnail ?: $this->category?->banner_desktop) : null,
            ),
            'category' => CategorySummaryResource::make($this->whenLoaded('category')),
            // Every category the product is listed in, the primary first (is_primary), then the others by position and name. `category` above stays the primary.
            'categories' => $this->whenLoaded('categories', fn () => $this->categories
                ->sortBy(fn ($category): array => [(int) $category->id === (int) $this->category_id ? 0 : 1, (int) ($category->pivot->sort_order ?? PHP_INT_MAX), mb_strtolower((string) $category->name)])
                ->values()
                ->map(fn ($category): array => [
                    'id' => $category->id,
                    'slug' => $category->slug,
                    'name' => $category->name,
                    'is_primary' => (int) $category->id === (int) $this->category_id,
                ])),
            'brand' => BrandResource::make($this->whenLoaded('brand')),
            'images' => $this->whenLoaded('images', fn () => $this->images->map(fn ($image) => [
                'id' => $image->id,
                'url' => $image->display_url,
                'url_400' => $image->display_url_400,
                'url_800' => $image->display_url_800,
                'width' => $image->width,
                'height' => $image->height,
                'alt_text' => $image->alt_text,
                'sort_order' => $image->sort_order,
            ])),
            'faqs' => $this->whenLoaded('faqs', fn () => $this->faqs->map(fn ($faq) => [
                'id' => $faq->id,
                'question' => $faq->question,
                'answer' => $faq->answer,
            ])),
            'variants' => $this->whenLoaded('variants', fn () => $this->variants->map(fn ($variant) => [
                'id' => $variant->id,
                'name' => $variant->name,
                'value' => $variant->value,
                'price' => $variant->price,
                'sale_price' => $variant->sale_price,
                'effective_price' => $variant->effective_price,
                'on_sale' => $variant->on_sale,
                'discount_percent' => $variant->discount_percent,
                'stock_quantity' => $variant->effective_stock,
                // This option can only be pre-ordered: the product is a pre-order and this option has no stock either.
                'is_preorder' => Preorder::applies($this->resource, $variant),
                'sku' => $variant->effective_sku,
                'image' => $variant->image ? [
                    'id' => $variant->image->id,
                    'url' => $variant->image->display_url,
                    'url_400' => $variant->image->display_url_400,
                    'url_800' => $variant->image->display_url_800,
                    'width' => $variant->image->width,
                    'height' => $variant->image->height,
                    'alt_text' => $variant->image->alt_text,
                ] : null,
            ])),
            'tags' => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($tag) => [
                'id' => $tag->id,
                'name' => $tag->name,
                'slug' => $tag->slug,
            ])),
            'labels' => $this->whenLoaded('labels', fn () => $this->labels->map(fn ($label) => [
                'id' => $label->id,
                'name' => $label->name,
                'badge_color' => $label->badge_color,
            ])),
            'attribute_values' => $this->whenLoaded('attributeValues', fn () => $this->attributeValues->map(fn ($value) => [
                'id' => $value->id,
                'attribute_name' => $value->attribute->name,
                'value' => $value->value,
            ])),
        ];
    }
}
