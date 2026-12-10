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
}
