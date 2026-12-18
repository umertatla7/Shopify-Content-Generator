<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ContentKeywordCluster;
use App\Models\ContentPlanPage;
use App\Models\ContentResearchProject;
use App\Models\Product;
use App\Models\ShopifyCollection;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\AI\AIProviderInterface;
use App\Services\AI\StubAIProviderService;
use App\Services\ContentPlannerService;
use App\Services\DataForSeoService;
use App\Services\SearchResearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContentPlannerServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(AIProviderInterface::class, fn () => new StubAIProviderService);
    }

    public function test_research_builds_persistent_clusters_and_planned_pages_from_measured_keywords(): void
    {
        [$user, $store] = $this->workspace();
        $candidates = collect(range(1, 24))->map(fn (int $index): array => [
            'keyword' => $index === 24 ? 'aftermarket rims for sale' : "aftermarket wheels option {$index}",
            'search_volume' => 1000 - ($index * 10),
            'keyword_difficulty' => $index === 24 ? null : 20 + $index,
            'cpc' => 1.25,
            'competition' => .54,
            'competition_level' => 'MEDIUM',
            'monthly_searches' => [],
            'search_volume_trend' => ['monthly' => 5],
            'main_intent' => $index % 2 ? 'informational' : 'commercial',
            'foreign_intent' => [],
            'serp_item_types' => ['organic'],
            'serp_results_count' => 1000,
        ])->push([
            'keyword' => 'honda civic aftermarket parts',
            'search_volume' => 5000,
            'keyword_difficulty' => 40,
            'main_intent' => 'transactional',
        ])->push([
            'keyword' => 'aftermarket steering wheels',
            'search_volume' => 4400,
            'keyword_difficulty' => 3,
            'main_intent' => 'transactional',
        ])->all();

        $this->mock(DataForSeoService::class, function ($mock) use ($candidates): void {
            $mock->shouldReceive('keywordCandidates')->once()->andReturn($candidates);
            $mock->shouldReceive('keywordDifficulties')->once()->andReturn([
                'aftermarket rims for sale' => 67,
            ]);
        });

        $project = app(ContentPlannerService::class)->research($store, [
            'seed_keyword' => 'aftermarket wheels',
            'count' => 4,
            'target_country' => 'United States',
            'target_language' => 'en',
        ], $user);

        $this->assertSame('completed', $project->status);
        $this->assertSame(4, $project->clusters()->count());
        $this->assertGreaterThanOrEqual(16, $project->pages()->count());
        $this->assertDatabaseHas('content_plan_pages', [
            'shopify_store_id' => $store->id,
            'primary_keyword' => 'aftermarket wheels option 1',
        ]);
        $savedPages = $project->pages()->get();
        $this->assertTrue($savedPages->contains(fn (ContentPlanPage $page): bool => $page->primary_keyword === 'aftermarket rims for sale'
            || in_array('aftermarket rims for sale', $page->supporting_keywords ?? [], true)));
        $this->assertTrue($savedPages->contains(fn (ContentPlanPage $page): bool => $page->keyword_difficulty === 67
            || collect(data_get($page->metrics, 'supporting_keyword_metrics', []))->contains(fn (array $metric): bool => ($metric['keyword'] ?? null) === 'aftermarket rims for sale'
                && ($metric['keyword_difficulty'] ?? null) === 67)));
        $this->assertDatabaseMissing('content_plan_pages', [
            'shopify_store_id' => $store->id,
            'primary_keyword' => 'honda civic aftermarket parts',
        ]);
        $this->assertDatabaseMissing('content_plan_pages', [
            'shopify_store_id' => $store->id,
            'primary_keyword' => 'aftermarket steering wheels',
        ]);
    }

    public function test_create_blog_retries_us_serp_before_preparing_the_brief_for_a_sparse_local_market(): void
    {
        [$user, $store] = $this->workspace();
        $candidates = collect(range(1, 12))->map(fn (int $index): array => [
            'keyword' => "aftermarket wheels option {$index}",
            'search_volume' => 900 - ($index * 10),
            'keyword_difficulty' => 30,
            'cpc' => 1.1,
            'competition' => .4,
            'main_intent' => 'informational',
            'monthly_searches' => [],
            'search_volume_trend' => [],
            'foreign_intent' => [],
            'serp_item_types' => ['organic'],
            'serp_results_count' => 1000,
        ])->all();
        $this->mock(DataForSeoService::class, fn ($mock) => $mock->shouldReceive('keywordCandidates')->once()->andReturn($candidates));
        $sources = collect(range(1, 8))->map(fn (int $index): array => [
            'title' => "Ranking page {$index}",
            'url' => "https://example{$index}.com/guide",
            'domain' => "example{$index}.com",
            'site_name' => "Example {$index}",
            'word_count' => $index < 6 ? 1200 : 0,
            'headings' => $index < 6 ? ['Buying guide'] : [],
            'content_analyzed' => $index < 6,
            'search_summary' => 'Measured organic result.',
        ])->all();
        $this->mock(SearchResearchService::class, function ($mock) use ($sources): void {
            $mock->shouldReceive('research')->twice()->andReturn([
                'query' => 'aftermarket wheels option 1',
                'sources' => [$sources[0]],
                'search_result_count' => 1,
                'validated_source_count' => 1,
                'target_word_count' => 1200,
                'rule' => 'SERP evidence only.',
            ], [
                'query' => 'aftermarket wheels option 1',
                'sources' => $sources,
                'search_result_count' => 10,
                'validated_source_count' => 8,
                'target_word_count' => 1200,
                'rule' => 'SERP evidence only.',
            ]);
        });

        $planner = app(ContentPlannerService::class);
        $project = $planner->research($store, [
            'seed_keyword' => 'aftermarket wheels',
            'count' => 2,
            'target_country' => 'Pakistan',
            'target_language' => 'en',
        ], $user);
        /** @var ContentPlanPage $page */
        $page = $project->pages()->firstOrFail();
        $topic = $planner->prepareBlog($page, $user);

        $this->assertCount(8, data_get($topic->response, 'research.sources'));
        $this->assertSame('United States', data_get($topic->response, 'research.market_fallback'));
        $this->assertSame(2840, data_get($topic->response, 'research.used_location_code'));
        $this->assertNotEmpty($topic->suggested_outline);
        $this->assertSame('blog', data_get($topic->response, 'supporting_asset.type'));
        $this->assertSame('brief_ready', $page->fresh()->status);
        $this->assertSame($topic->id, $page->fresh()->blog_topic_id);
        $this->assertDatabaseHas('ai_generations', ['type' => 'serp_blog_brief', 'status' => 'completed']);
    }

    public function test_existing_project_backfills_missing_keyword_difficulty_with_us_fallback(): void
    {
        [$user, $store] = $this->workspace();
        $project = ContentResearchProject::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'created_by' => $user->id,
            'seed_keyword' => 'aftermarket wheels',
            'target_country' => 'Pakistan',
            'target_language' => 'en',
            'status' => 'completed',
            'options' => ['location_code' => 2586],
            'summary' => [],
        ]);
        $cluster = ContentKeywordCluster::query()->create([
            'account_id' => $store->account_id,
            'content_research_project_id' => $project->id,
            'name' => 'Aftermarket wheels',
        ]);
        $page = ContentPlanPage::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'content_research_project_id' => $project->id,
            'content_keyword_cluster_id' => $cluster->id,
            'name' => 'Aftermarket wheels',
            'primary_keyword' => 'aftermarket wheels',
        ]);

        $this->mock(DataForSeoService::class, function ($mock): void {
            $mock->shouldReceive('keywordDifficulties')->once()->with(['aftermarket wheels'], 2586, 'en')->andReturn([]);
            $mock->shouldReceive('keywordDifficulties')->once()->with(['aftermarket wheels'], 2840, 'en')->andReturn(['aftermarket wheels' => 83]);
        });

        app(ContentPlannerService::class)->backfillKeywordDifficulties($project);

        $this->assertSame(83, $page->fresh()->keyword_difficulty);
        $this->assertSame(1, data_get($project->fresh()->summary, 'kd_measured_page_count'));
        $this->assertNotNull(data_get($project->fresh()->summary, 'kd_last_attempted_at'));
    }

    public function test_page_keywords_are_semantically_related_unique_and_not_other_page_primaries(): void
    {
        $planner = app(ContentPlannerService::class);
        $method = new \ReflectionMethod($planner, 'validClusterPages');
        $candidates = collect([
            ['keyword' => 'aftermarket wheel repair', 'source' => 'keyword_suggestion', 'search_volume' => 200, 'main_intent' => 'informational'],
            ['keyword' => 'aftermarket rim repair cost', 'source' => 'keyword_suggestion', 'search_volume' => 150, 'main_intent' => 'informational'],
            ['keyword' => 'repairing aftermarket wheels', 'source' => 'keyword_idea', 'search_volume' => 90, 'keyword_difficulty' => 17, 'main_intent' => 'informational'],
            ['keyword' => 'aftermarket wheel offset', 'source' => 'keyword_idea', 'search_volume' => 80, 'keyword_difficulty' => 21, 'main_intent' => 'informational'],
        ])->keyBy(fn (array $candidate): string => $candidate['keyword']);
        $cluster = ['pages' => [
            [
                'name' => 'Aftermarket wheel repair guide',
                'primary_keyword' => 'aftermarket wheel repair',
                'supporting_keywords' => ['repairing aftermarket wheels', 'aftermarket wheel offset', 'aftermarket rim repair cost'],
            ],
            [
                'name' => 'Aftermarket rim repair cost',
                'primary_keyword' => 'aftermarket rim repair cost',
                'supporting_keywords' => ['repairing aftermarket wheels'],
            ],
        ]];
        $proposedPrimaries = collect(['aftermarket wheel repair', 'aftermarket rim repair cost'])->flip();
        $claimedPrimaries = [];
        $claimedSupporting = [];
        $arguments = [
            $cluster,
            $candidates,
            'aftermarket wheels',
            $proposedPrimaries,
            &$claimedPrimaries,
            &$claimedSupporting,
        ];

        $pages = $method->invokeArgs($planner, $arguments);

        $this->assertCount(2, $pages);
        $this->assertSame(['repairing aftermarket wheels'], $pages[0]['supporting_keywords']);
        $this->assertSame([], $pages[1]['supporting_keywords']);
        $this->assertSame(17, data_get($pages[0], 'supporting_keyword_metrics.0.keyword_difficulty'));
    }

    public function test_close_page_variants_are_consolidated_into_one_keyword_group(): void
    {
        $planner = app(ContentPlannerService::class);
        $method = new \ReflectionMethod($planner, 'consolidateSimilarPages');
        $candidates = collect([
            ['keyword' => 'aftermarket wheels', 'search_volume' => 22000, 'main_intent' => 'transactional'],
            ['keyword' => 'wheels aftermarket', 'search_volume' => 18100, 'main_intent' => 'transactional'],
            ['keyword' => 'cheap aftermarket wheels', 'search_volume' => 590, 'main_intent' => 'transactional'],
            ['keyword' => 'aftermarket truck wheels', 'search_volume' => 5400, 'main_intent' => 'transactional'],
        ])->keyBy(fn (array $candidate): string => $candidate['keyword']);

        $pages = $method->invoke($planner, [
            ['name' => 'Aftermarket wheels', 'primary_keyword' => 'aftermarket wheels', 'supporting_keywords' => [], 'search_intent' => 'transactional', 'recommended_content_type' => 'collection'],
            ['name' => 'Wheels aftermarket', 'primary_keyword' => 'wheels aftermarket', 'supporting_keywords' => [], 'search_intent' => 'transactional', 'recommended_content_type' => 'collection'],
            ['name' => 'Cheap aftermarket wheels', 'primary_keyword' => 'cheap aftermarket wheels', 'supporting_keywords' => [], 'search_intent' => 'transactional', 'recommended_content_type' => 'collection'],
            ['name' => 'Aftermarket truck wheels', 'primary_keyword' => 'aftermarket truck wheels', 'supporting_keywords' => [], 'search_intent' => 'transactional', 'recommended_content_type' => 'collection'],
        ], $candidates, 'aftermarket wheels');

        $this->assertCount(2, $pages);
        $this->assertSame('aftermarket wheels', $pages[0]['primary_keyword']);
        $this->assertEqualsCanonicalizing(['wheels aftermarket', 'cheap aftermarket wheels'], $pages[0]['supporting_keywords']);
        $this->assertSame('aftermarket truck wheels', $pages[1]['primary_keyword']);
    }

    public function test_brief_is_normalized_as_a_blog_with_short_exact_serp_counts(): void
    {
        $planner = app(ContentPlannerService::class);
        $method = new \ReflectionMethod($planner, 'normalizeBrief');
        $page = new ContentPlanPage([
            'name' => 'Aftermarket wheels',
            'primary_keyword' => 'aftermarket wheels',
            'search_intent' => 'transactional',
            'recommended_content_type' => 'collection',
        ]);
        $research = ['sources' => array_fill(0, 4, ['title' => 'Ranking page'])];

        $brief = $method->invoke($planner, $page, $research, [
            'title' => 'Aftermarket wheels',
            'meta_title' => 'Aftermarket wheels',
            'slug' => 'aftermarket-wheels',
            'recommended_content_type' => 'blog',
            'intent_explanation' => 'Collection pages dominate because searchers want to browse products, compare fitment options, review pricing, and shop available wheels immediately.',
            'serp_mix' => ['results_analyzed' => 10, 'blogs' => 1, 'collections' => 7, 'products' => 2],
        ]);

        $this->assertNotSame('Aftermarket wheels', $brief['title']);
        $this->assertNotSame('Aftermarket wheels', $brief['meta_title']);
        $this->assertNotSame('aftermarket-wheels', $brief['slug']);
        $this->assertSame(4, $brief['serp_mix']['results_analyzed']);
        $this->assertSame(1, $brief['serp_mix']['blogs']);
        $this->assertSame(3, $brief['serp_mix']['collections']);
        $this->assertSame(0, $brief['serp_mix']['products']);
        $this->assertSame('collection', $brief['recommended_content_type']);
        $this->assertSame('collection', $brief['supporting_asset']['type']);
        $this->assertSame('Aftermarket Wheels', $brief['supporting_asset']['title']);
        $this->assertFalse($brief['supporting_asset']['exists_in_store']);
        $this->assertSame('Aftermarket Wheels', $brief['supporting_asset']['internal_link_anchor']);
        $this->assertLessThanOrEqual(18, str_word_count($brief['intent_explanation']));
    }

    public function test_existing_collection_is_used_as_the_blog_internal_link_companion(): void
    {
        [, $store] = $this->workspace();
        $collection = ShopifyCollection::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'shopify_collection_id' => 'gid://shopify/Collection/9',
            'title' => 'Tesla Wheels',
            'handle' => 'tesla-wheels',
        ]);
        $planner = app(ContentPlannerService::class);
        $method = new \ReflectionMethod($planner, 'normalizeBrief');
        $page = new ContentPlanPage([
            'name' => 'Tesla aftermarket wheels guide',
            'primary_keyword' => 'tesla aftermarket wheels',
            'search_intent' => 'transactional',
            'recommended_content_type' => 'collection',
        ]);
        $page->setRelation('store', $store);

        $brief = $method->invoke($planner, $page, ['sources' => []], [
            'title' => 'How to Choose Aftermarket Wheels for Your Tesla',
            'recommended_content_type' => 'collection',
            'related_collections' => [['id' => 9, 'title' => 'Tesla Wheels', 'handle' => 'tesla-wheels']],
            'internal_link_suggestions' => ['Imaginary Tesla wheel category'],
            'supporting_asset' => [
                'type' => 'collection',
                'title' => 'Tesla Wheels',
                'exists_in_store' => true,
                'reason' => 'Readers can compare fitment guidance before browsing compatible Tesla wheel products.',
                'internal_link_anchor' => 'shop Tesla wheels',
            ],
        ]);

        $this->assertSame('collection', $brief['supporting_asset']['type']);
        $this->assertSame('Tesla Wheels', $brief['supporting_asset']['title']);
        $this->assertTrue($brief['supporting_asset']['exists_in_store']);
        $this->assertSame('shop Tesla wheels', $brief['supporting_asset']['internal_link_anchor']);
        $this->assertSame('/collections/tesla-wheels', $brief['supporting_asset']['url']);
        $this->assertSame([[
            'type' => 'collection',
            'id' => $collection->id,
            'title' => 'Tesla Wheels',
            'handle' => 'tesla-wheels',
            'url' => '/collections/tesla-wheels',
        ]], $brief['internal_link_suggestions']);
        $this->assertStringNotContainsString('Imaginary', json_encode($brief['internal_link_suggestions']));
    }

    private function workspace(): array
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Wheel Store',
            'slug' => 'wheel-store',
            'plan_key' => 'growth',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Wheel Store',
            'shop_domain' => 'wheels.myshopify.com',
            'shop_url' => 'https://wheels.myshopify.com',
            'country' => 'United States',
            'default_language' => 'en',
            'status' => 'connected',
        ]);
        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/1',
            'title' => 'Aftermarket Alloy Wheel',
            'product_type' => 'Wheels',
            'status' => 'active',
        ]);

        return [$user, $store];
    }
}
