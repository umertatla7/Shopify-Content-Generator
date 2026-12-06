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
            'tasks' => [['result' => [['items' => [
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
}
