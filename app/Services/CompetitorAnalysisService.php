<?php

namespace App\Services;

use App\Models\Competitor;
use App\Models\ShopifyStore;
use Illuminate\Support\Str;
use RuntimeException;

class CompetitorAnalysisService
{
    public function __construct(private readonly DataForSeoService $search) {}

    public function configured(): bool
    {
        return $this->search->configured();
    }

    public function discover(ShopifyStore $store, ?int $userId = null): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Automatic discovery needs DataForSEO credentials. You can add competitors manually now.');
        }

        $ownDomain = $this->domain($store->storefrontUrl());
        $results = str_ends_with($ownDomain, '.myshopify.com')
            ? $this->fromSearch($store, $ownDomain)
            : $this->search->domainCompetitors($ownDomain, 5);

        return collect($results)->take(5)->map(function (array $result, int $index) use ($store, $userId): Competitor {
            $domain = $this->domain((string) ($result['domain'] ?? $result['url'] ?? ''));
            $metrics = array_filter([
                'average_position' => $result['avg_position'] ?? null,
                'shared_keywords' => $result['intersections'] ?? null,
                'ranking_keywords' => $result['organic_count'] ?? null,
                'estimated_organic_traffic' => $result['organic_etv'] ?? null,
            ], fn ($value) => $value !== null);

            return Competitor::query()->updateOrCreate(
                ['shopify_store_id' => $store->id, 'domain' => $domain],
                [
                    'account_id' => $store->account_id,
                    'created_by' => $userId,
                    'name' => Str::headline(explode('.', $domain)[0]),
                    'url' => 'https://'.$domain,
                    'source' => 'system',
                    'status' => 'candidate',
                    'confidence' => max(55, 90 - ($index * 8)),
                    'reason' => filled($metrics['shared_keywords'] ?? null)
                        ? number_format((float) $metrics['shared_keywords']).' keywords overlap with your store.'
                        : 'Appears in search results for your main product category.',
                    'analysis' => ['search_metrics' => $metrics],
                    'analyzed_at' => now(),
                ]
            );
        })->all();
    }

    public function analyze(Competitor $competitor): Competitor
    {
        if (! $this->configured()) {
            throw new RuntimeException('Competitor metrics need DataForSEO credentials.');
        }

        $storeDomain = $this->domain($competitor->store->storefrontUrl());
        $match = collect($this->search->domainCompetitors($storeDomain, 10))->firstWhere('domain', $competitor->domain);

        $competitor->update([
            'analysis' => [
                'search_metrics' => [
                    'average_position' => $match['avg_position'] ?? null,
                    'shared_keywords' => $match['intersections'] ?? null,
                    'ranking_keywords' => $match['organic_count'] ?? null,
                    'estimated_organic_traffic' => $match['organic_etv'] ?? null,
                ],
                'interpretation' => $match
                    ? 'This domain competes for overlapping Google searches. Review shared categories and content gaps before choosing changes.'
                    : 'No reliable shared-keyword match was returned. Keep this competitor only if it sells to the same customer.',
                'source' => 'DataForSEO Google organic database',
            ],
            'analyzed_at' => now(),
        ]);

        return $competitor->refresh();
    }

    private function fromSearch(ShopifyStore $store, string $ownDomain): array
    {
        $categories = $store->products()->whereNotNull('product_type')->where('product_type', '!=', '')
            ->selectRaw('product_type, count(*) as total')->groupBy('product_type')->orderByDesc('total')->limit(3)->pluck('product_type');
        $query = $categories->isNotEmpty() ? $categories->join(' ').' online store' : $store->name.' products';

        return collect($this->search->organicResults($query, 20))
            ->map(fn (array $item): array => ['domain' => $this->domain((string) ($item['url'] ?? ''))])
            ->reject(fn (array $item): bool => blank($item['domain']) || $item['domain'] === $ownDomain || $this->excluded($item['domain']))
            ->unique('domain')->values()->all();
    }

    private function excluded(string $domain): bool
    {
        return collect(['amazon.', 'ebay.', 'etsy.', 'pinterest.', 'facebook.', 'instagram.', 'youtube.', 'wikipedia.'])
            ->contains(fn (string $value): bool => str_contains($domain, $value));
    }

    private function domain(string $url): string
    {
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);
        return preg_replace('/^www\./', '', strtolower((string) $host));
    }
}
