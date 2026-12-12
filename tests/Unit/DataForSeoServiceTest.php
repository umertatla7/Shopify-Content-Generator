<?php

namespace Tests\Unit;

use App\Services\DataForSeoService;
use App\Services\SystemSettingService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataForSeoServiceTest extends TestCase
{
    public function test_it_returns_only_organic_search_results(): void
    {
        config(['services.dataforseo' => [
            'base_url' => 'https://api.dataforseo.test',
            'login' => 'login',
            'password' => 'password',
        ]]);
        Http::fake(['https://api.dataforseo.test/*' => Http::response([
            'status_code' => 20000,
            'tasks' => [['status_code' => 20000, 'status_message' => 'Ok.', 'result' => [['items' => [
                ['type' => 'paid', 'domain' => 'ad.example', 'url' => 'https://ad.example'],
                ['type' => 'organic', 'rank_group' => 1, 'domain' => 'shop.example', 'title' => 'Result', 'url' => 'https://shop.example/product', 'description' => 'Useful result'],
            ]]]]],
        ])]);

        $results = (new DataForSeoService(new SystemSettingService))->organicResults('diamond earrings');

        $this->assertCount(1, $results);
        $this->assertSame('shop.example', $results[0]['domain']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.dataforseo.test/v3/serp/google/organic/live/advanced'
            && $request[0]['keyword'] === 'diamond earrings');
    }

    public function test_it_does_not_run_without_credentials(): void
    {
        config(['services.dataforseo.login' => null, 'services.dataforseo.password' => null]);

        $this->expectExceptionMessage('Search research is not configured yet');
        (new DataForSeoService(new SystemSettingService))->organicResults('query');
    }

    public function test_it_surfaces_a_failed_serp_task_instead_of_returning_an_empty_list(): void
    {
        config(['services.dataforseo' => [
            'base_url' => 'https://api.dataforseo.test',
            'login' => 'login',
            'password' => 'password',
        ]]);
        Http::fake(['https://api.dataforseo.test/*' => Http::response([
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [[
                'status_code' => 40501,
                'status_message' => 'Invalid field: location_code',
                'result' => null,
            ]],
        ])]);

        $this->expectExceptionMessage('Invalid field: location_code');

        (new DataForSeoService(new SystemSettingService))->organicResults('query');
    }

    public function test_it_returns_bulk_keyword_difficulty_indexed_by_keyword(): void
    {
        config(['services.dataforseo' => [
            'base_url' => 'https://api.dataforseo.test',
            'login' => 'login',
            'password' => 'password',
        ]]);
        Http::fake(['https://api.dataforseo.test/*' => Http::response([
            'status_code' => 20000,
            'tasks' => [['status_code' => 20000, 'status_message' => 'Ok.', 'result' => [[
                'items' => [
                    ['keyword' => 'used snowboard', 'keyword_difficulty' => 47],
                    ['keyword' => 'snowboard guide', 'keyword_difficulty' => 61],
                ],
            ]]]],
        ])]);

        $results = (new DataForSeoService(new SystemSettingService))->keywordDifficulties([
            'Used Snowboard',
            'Snowboard Guide',
        ]);

        $this->assertSame(['used snowboard' => 47, 'snowboard guide' => 61], $results);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.dataforseo.test/v3/dataforseo_labs/google/bulk_keyword_difficulty/live'
            && $request[0]['keywords'] === ['used snowboard', 'snowboard guide']);
    }

    public function test_it_combines_and_normalizes_measured_keyword_candidates(): void
    {
        config()->set('services.dataforseo.login', 'login');
        config()->set('services.dataforseo.password', 'password');
        Http::fake([
            '*keyword_suggestions*' => Http::response($this->keywordPayload('aftermarket wheels', 1200, 42), 200),
            '*keyword_ideas*' => Http::response($this->keywordPayload('custom wheels', 9000, 36), 200),
        ]);

        $candidates = app(DataForSeoService::class)->keywordCandidates('aftermarket wheels', 20);

        $this->assertCount(2, $candidates);
        $this->assertSame('aftermarket wheels', $candidates[0]['keyword']);
        $this->assertSame(1200, $candidates[0]['search_volume']);
        $this->assertSame(42, $candidates[0]['keyword_difficulty']);
        $this->assertSame('commercial', $candidates[0]['main_intent']);
        $this->assertSame('keyword_suggestion', $candidates[0]['source']);
        $this->assertSame('custom wheels', $candidates[1]['keyword']);
    }

    private function keywordPayload(string $keyword, int $volume, int $difficulty): array
    {
        return [
            'status_code' => 20000,
            'tasks' => [[
                'status_code' => 20000,
                'result' => [[
                    'items' => [[
                        'keyword' => $keyword,
                        'keyword_info' => ['search_volume' => $volume, 'cpc' => 2.5, 'competition' => .7],
                        'keyword_properties' => ['keyword_difficulty' => $difficulty],
                        'search_intent_info' => ['main_intent' => 'commercial'],
                        'serp_info' => ['serp_item_types' => ['organic']],
                    ]],
                ]],
            ]],
        ];
    }
}
