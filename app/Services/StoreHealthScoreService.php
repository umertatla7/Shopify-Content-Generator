<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ShopifyCollection;
use App\Models\ShopifyStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class StoreHealthScoreService
{
    /**
     * Calculate a current content-health score from live local catalog data.
     * The overall score is the unweighted average of the available pillars.
     *
     * @return array<string, mixed>
     */
    public function calculate(ShopifyStore $store, mixed $homepageScore = null): array
    {
        $store->loadMissing(['products', 'collections', 'blogs']);

        $components = [
            'homepage' => $this->numericScore($homepageScore),
            'products' => $this->average($store->products->map(fn (Product $product): int => $this->productScore($product))),
            'collections' => $this->average($store->collections->map(fn (ShopifyCollection $collection): int => $this->collectionScore($collection))),
            'blogs' => $this->average($store->blogs->pluck('seo_score')->filter(fn (mixed $score): bool => is_numeric($score))),
        ];

        $available = collect($components)->filter(fn (mixed $score): bool => is_numeric($score));

        return [
            'score' => $available->isNotEmpty() ? (int) round($available->average()) : null,
            'components' => $components,
            'available_components' => $available->keys()->values()->all(),
            'counts' => [
                'products' => $store->products->count(),
                'collections' => $store->collections->count(),
                'blogs' => $store->blogs->count(),
                'scored_blogs' => $store->blogs->pluck('seo_score')->filter(fn (mixed $score): bool => is_numeric($score))->count(),
            ],
            'methodology' => 'Current score = average of available homepage, product, collection, and blog quality pillars. Product and collection pillars use per-item SEO completeness; blog quality uses the saved SEO score for each scored article.',
            'calculated_at' => now()->toIso8601String(),
        ];
    }

    public function productScore(Product $product): int
    {
        $title = trim((string) ($product->generated_title ?: $product->title));
        $description = $this->plainText($product->generated_description ?: $product->description);
        $seoTitle = trim((string) ($product->generated_seo_title ?: $product->seo_title));
        $seoDescription = trim((string) ($product->generated_seo_description ?: $product->seo_description));
        $handle = trim((string) $product->handle);
        $tags = collect($product->tags ?? [])->filter();
        $keyword = $this->productKeyword($product);

        $content = ($title !== '' ? 35 : 0)
            + (mb_strlen($description) >= 120 ? 65 : (mb_strlen($description) >= 60 ? 38 : ($description !== '' ? 18 : 0)));
        $metadata = (mb_strlen($seoTitle) >= 30 && mb_strlen($seoTitle) <= 60 ? 50 : ($seoTitle !== '' ? 25 : 0))
            + (mb_strlen($seoDescription) >= 120 && mb_strlen($seoDescription) <= 160 ? 50 : ($seoDescription !== '' ? 25 : 0));
        $discovery = ($handle !== '' ? 30 : 0)
            + ($tags->count() >= 3 ? 25 : ($tags->isNotEmpty() ? 12 : 0))
            + ($this->contains($title, $keyword) ? 25 : 0)
            + ($this->contains($description, $keyword) ? 20 : 0);
        $media = filled($product->image_url) ? 100 : 0;

        return $this->numericScore(($content * 0.4) + ($metadata * 0.25) + ($discovery * 0.25) + ($media * 0.1)) ?? 0;
    }

    public function collectionScore(ShopifyCollection $collection): int
    {
        $title = trim((string) $collection->title);
        $description = $this->plainText($collection->generated_description ?: $collection->description);
        $seoTitle = trim((string) ($collection->generated_meta_title ?: $collection->seo_title));
        $seoDescription = trim((string) ($collection->generated_meta_description ?: $collection->seo_description));

        $score = ($title !== '' ? 15 : 0)
            + (mb_strlen($description) >= 100 ? 35 : (mb_strlen($description) >= 40 ? 20 : ($description !== '' ? 10 : 0)))
            + (mb_strlen($seoTitle) >= 30 && mb_strlen($seoTitle) <= 60 ? 15 : ($seoTitle !== '' ? 8 : 0))
            + (mb_strlen($seoDescription) >= 120 && mb_strlen($seoDescription) <= 160 ? 15 : ($seoDescription !== '' ? 8 : 0))
            + (filled($collection->handle) ? 10 : 0)
            + (filled($collection->image_url) ? 10 : 0);

        return $this->numericScore($score) ?? 0;
    }

    private function productKeyword(Product $product): string
    {
        if (filled($product->product_type)) {
            return Str::lower(trim((string) $product->product_type));
        }

        return collect(preg_split('/\s+/', Str::lower(preg_replace('/[^a-z0-9\s-]/i', '', (string) $product->title))) ?: [])
            ->filter(fn (string $word): bool => mb_strlen($word) > 2)
            ->take(4)
            ->implode(' ');
    }

    private function contains(string $value, string $keyword): bool
    {
        return $keyword !== '' && Str::contains(Str::lower($value), Str::lower($keyword));
    }

    private function plainText(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $value)));
    }

    private function average(Collection $scores): ?int
    {
        $scores = $scores->filter(fn (mixed $score): bool => is_numeric($score));

        return $scores->isNotEmpty() ? $this->numericScore($scores->average()) : null;
    }

    private function numericScore(mixed $score): ?int
    {
        return is_numeric($score) ? max(0, min(100, (int) round((float) $score))) : null;
    }
}
