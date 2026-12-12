<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DataForSeoService
{
    public function __construct(private readonly SystemSettingService $settings) {}

    public function configured(): bool
    {
        return filled($this->login()) && filled($this->password());
    }

    public function organicResults(string $keyword, int $limit = 10, int $locationCode = 2840, string $languageCode = 'en'): array
    {
        $payload = $this->post('/v3/serp/google/organic/live/advanced', [[
            'keyword' => $keyword,
            'language_code' => $languageCode,
            'location_code' => $locationCode,
            'depth' => min(20, max(10, $limit)),
        ]]);

        return collect(Arr::get($payload, 'tasks.0.result.0.items', []))
            ->where('type', 'organic')
            ->take($limit)
            ->map(fn (array $item): array => Arr::only($item, ['rank_group', 'domain', 'title', 'url', 'description']))
            ->values()
            ->all();
    }

    public function keywordCandidates(string $seedKeyword, int $limit = 150, int $locationCode = 2840, string $languageCode = 'en'): array
    {
        $perSource = max(25, min(500, (int) ceil($limit * 0.75)));
        $payloads = [
            $this->post('/v3/dataforseo_labs/google/keyword_suggestions/live', [[
                'keyword' => $seedKeyword,
                'language_code' => $languageCode,
                'location_code' => $locationCode,
                'include_seed_keyword' => true,
                'include_serp_info' => true,
                'ignore_synonyms' => false,
                'limit' => $perSource,
                'filters' => [['keyword_info.search_volume', '>', 0]],
                'order_by' => ['keyword_info.search_volume,desc'],
            ]]),
            $this->post('/v3/dataforseo_labs/google/keyword_ideas/live', [[
                'keywords' => [$seedKeyword],
                'language_code' => $languageCode,
                'location_code' => $locationCode,
                'include_serp_info' => true,
                'ignore_synonyms' => false,
                'limit' => $perSource,
                'filters' => [['keyword_info.search_volume', '>', 0]],
                'order_by' => ['relevance,desc'],
            ]]),
        ];

        return collect($payloads)
            ->flatMap(function (array $payload, int $sourceIndex): array {
                $result = Arr::get($payload, 'tasks.0.result.0', []);
                $items = Arr::get($result, 'items', []);
                $seed = Arr::get($result, 'seed_keyword_data');
                $source = $sourceIndex === 0 ? 'keyword_suggestion' : 'keyword_idea';

                return collect(is_array($seed) ? [$seed, ...$items] : $items)
                    ->map(fn (array $item): array => [...$item, '_candidate_source' => $source])
                    ->all();
            })
            ->map(fn (array $item): array => $this->normalizeKeywordItem($item))
            ->filter(fn (array $item): bool => filled($item['keyword']))
            ->unique(fn (array $item): string => mb_strtolower($item['keyword']))
            ->sort(function (array $left, array $right): int {
                $sourcePriority = ['keyword_suggestion' => 0, 'keyword_idea' => 1];
                $sourceComparison = ($sourcePriority[$left['source'] ?? ''] ?? 2) <=> ($sourcePriority[$right['source'] ?? ''] ?? 2);
                if ($sourceComparison !== 0) {
                    return $sourceComparison;
                }

                return ((int) ($right['search_volume'] ?? 0)) <=> ((int) ($left['search_volume'] ?? 0));
            })
            ->take($limit)
            ->values()
            ->all();
    }

    public function keywordOverview(array $keywords, int $locationCode = 2840, string $languageCode = 'en'): array
    {
        $keywords = collect($keywords)->filter()->map(fn ($keyword) => trim((string) $keyword))->unique()->take(700)->values();
        if ($keywords->isEmpty()) {
            return [];
        }

        $payload = $this->post('/v3/dataforseo_labs/google/keyword_overview/live', [[
            'keywords' => $keywords->all(),
            'language_code' => $languageCode,
            'location_code' => $locationCode,
            'include_serp_info' => true,
        ]]);

        return collect(Arr::get($payload, 'tasks.0.result.0.items', []))
            ->map(fn (array $item): array => $this->normalizeKeywordItem($item))
            ->filter(fn (array $item): bool => filled($item['keyword']))
            ->mapWithKeys(fn (array $item): array => [mb_strtolower($item['keyword']) => $item])
            ->all();
    }

    public function domainCompetitors(string $domain, int $limit = 5): array
    {
        $payload = $this->post('/v3/dataforseo_labs/google/competitors_domain/live', [[
            'target' => preg_replace('/^www\./', '', strtolower($domain)),
            'language_code' => 'en',
            'location_code' => 2840,
            'exclude_top_domains' => true,
            'limit' => min(10, max(3, $limit)),
        ]]);

        return collect(Arr::get($payload, 'tasks.0.result.0.items', []))
            ->take($limit)
            ->map(fn (array $item): array => [
                'domain' => $item['domain'] ?? null,
                'avg_position' => Arr::get($item, 'avg_position'),
                'intersections' => Arr::get($item, 'intersections'),
                'organic_count' => Arr::get($item, 'metrics.organic.count'),
                'organic_etv' => Arr::get($item, 'metrics.organic.etv'),
            ])
            ->filter(fn (array $item): bool => filled($item['domain']))
            ->values()
            ->all();
    }

    public function keywordDifficulties(array $keywords, int $locationCode = 2840, string $languageCode = 'en'): array
    {
        $keywords = collect($keywords)
            ->filter(fn ($keyword) => is_string($keyword) && mb_strlen(trim($keyword)) >= 3)
            ->map(fn (string $keyword): string => mb_strtolower(trim($keyword)))
            ->unique()
            ->take(1000)
            ->values();

        if ($keywords->isEmpty()) {
            return [];
        }

        $payload = $this->post('/v3/dataforseo_labs/google/bulk_keyword_difficulty/live', [[
            'keywords' => $keywords->all(),
            'language_code' => $languageCode,
            'location_code' => $locationCode,
        ]]);

        return collect(Arr::get($payload, 'tasks.0.result.0.items', []))
            ->filter(fn (array $item): bool => filled($item['keyword'] ?? null))
            ->mapWithKeys(fn (array $item): array => [
                mb_strtolower(trim((string) $item['keyword'])) => isset($item['keyword_difficulty'])
                    ? (int) $item['keyword_difficulty']
                    : null,
            ])
            ->all();
    }

    private function normalizeKeywordItem(array $item): array
    {
        $keywordInfo = Arr::get($item, 'keyword_info', Arr::get($item, 'keyword_data.keyword_info', []));
        $properties = Arr::get($item, 'keyword_properties', Arr::get($item, 'keyword_data.keyword_properties', []));
        $intent = Arr::get($item, 'search_intent_info', Arr::get($item, 'keyword_data.search_intent_info', []));
        $serp = Arr::get($item, 'serp_info', Arr::get($item, 'keyword_data.serp_info', []));
        $keyword = (string) ($item['keyword'] ?? Arr::get($item, 'keyword_data.keyword', ''));

        return [
            'keyword' => trim($keyword),
            'source' => $item['_candidate_source'] ?? null,
            'search_volume' => Arr::get($keywordInfo, 'search_volume'),
            'keyword_difficulty' => Arr::get($properties, 'keyword_difficulty'),
            'cpc' => Arr::get($keywordInfo, 'cpc'),
            'competition' => Arr::get($keywordInfo, 'competition'),
            'competition_level' => Arr::get($keywordInfo, 'competition_level'),
            'monthly_searches' => Arr::get($keywordInfo, 'monthly_searches', []),
            'search_volume_trend' => Arr::get($keywordInfo, 'search_volume_trend', []),
            'main_intent' => Arr::get($intent, 'main_intent'),
            'foreign_intent' => Arr::get($intent, 'foreign_intent', []),
            'serp_item_types' => Arr::get($serp, 'serp_item_types', []),
            'serp_results_count' => Arr::get($serp, 'se_results_count'),
        ];
    }

    private function post(string $path, array $payload): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Search research is not configured yet. Add DataForSEO credentials in Admin Settings.');
        }

        $response = Http::withBasicAuth($this->login(), $this->password())
            ->acceptJson()->asJson()->timeout(45)
            ->post(rtrim((string) config('services.dataforseo.base_url'), '/').$path, $payload);

        if (! $response->successful() || (int) $response->json('status_code') !== 20000) {
            throw new RuntimeException($response->json('status_message') ?: 'Search provider request failed.');
        }

        $taskStatus = (int) $response->json('tasks.0.status_code');

        if ($taskStatus !== 20000) {
            throw new RuntimeException($response->json('tasks.0.status_message') ?: 'The DataForSEO search task failed.');
        }

        return $response->json();
    }

    private function login(): string
    {
        return (string) $this->settings->get('dataforseo_login', config('services.dataforseo.login'));
    }

    private function password(): string
    {
        return (string) $this->settings->get('dataforseo_password', config('services.dataforseo.password'));
    }
}
