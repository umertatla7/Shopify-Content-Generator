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

    public function organicResults(string $keyword, int $limit = 10): array
    {
        $payload = $this->post('/v3/serp/google/organic/live/advanced', [[
            'keyword' => $keyword,
            'language_code' => 'en',
            'location_code' => 2840,
            'depth' => min(20, max(10, $limit)),
        ]]);

        return collect(Arr::get($payload, 'tasks.0.result.0.items', []))
            ->where('type', 'organic')
            ->take($limit)
            ->map(fn (array $item): array => Arr::only($item, ['rank_group', 'domain', 'title', 'url', 'description']))
            ->values()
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

    public function keywordDifficulties(array $keywords): array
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
            'language_code' => 'en',
            'location_code' => 2840,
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
