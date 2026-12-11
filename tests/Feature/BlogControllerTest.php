<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\AeoGeoVisibilityReport;
use App\Models\Blog;
use App\Models\Keyword;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShopifyStore;
use App\Models\StoreAnalysis;
use App\Models\User;
use App\Services\Shopify\ShopifySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class BlogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_optimization_lists_both_draft_and_published_blogs(): void
    {
        [$user, $account, $store] = $this->makeCustomerAccount(['monthly_blog_generation'], ['blogs.edit', 'blogs.review']);

        foreach ([Blog::STATUS_DRAFT, Blog::STATUS_PUBLISHED] as $index => $status) {
            Blog::query()->create([
                'account_id' => $account->id,
                'shopify_store_id' => $store->id,
                'title' => ucfirst($status).' article',
                'body' => '<p>Article body.</p>',
                'primary_keyword' => $index === 0 ? 'snowboard guide' : 'snowboard care',
                'status' => $status,
            ]);
        }

        Keyword::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'phrase' => 'snowboard guide',
            'difficulty' => 37,
        ]);

        $this->actingAs($user)->get('/blogs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Blogs/Index')
                ->has('blogs.data', 2)
                ->where('blogs.data', fn ($blogs) => collect($blogs)->pluck('status')->sort()->values()->all() === [Blog::STATUS_DRAFT, Blog::STATUS_PUBLISHED])
                ->where('blogs.data', fn ($blogs) => collect($blogs)->firstWhere('primary_keyword', 'snowboard guide')['keyword_difficulty'] === 37));
    }

    public function test_blog_update_can_store_target_word_count_in_payload(): void
    {
        [$user, $account, $store] = $this->makeCustomerAccount(['monthly_blog_generation'], ['blogs.edit', 'blogs.review']);

        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Sizing Guide',
            'body' => '<p>Existing body content.</p>',
            'status' => Blog::STATUS_DRAFT,
        ]);

        $response = $this->actingAs($user)->patch("/blogs/{$blog->id}", [
            'title' => 'Sizing Guide',
            'meta_title' => 'Sizing Guide',
            'meta_description' => 'Helpful sizing guide',
            'slug' => 'sizing-guide',
            'excerpt' => 'Helpful sizing guide',
            'body' => '<p>Existing body content.</p>',
            'featured_image_idea' => '',
            'primary_keyword' => 'ring sizing',
            'secondary_keywords' => [],
            'faq' => [],
            'internal_links' => [],
            'product_links' => [],
            'target_word_count' => 1500,
            'status' => Blog::STATUS_DRAFT,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('status', 'Blog updated.');

        $blog->refresh();

        $this->assertSame(1500, $blog->payload['target_word_count'] ?? null);
    }

    public function test_blog_update_respects_plan_blog_word_cap(): void
    {
        [$user, $account, $store] = $this->makeCustomerAccount(['monthly_blog_generation'], ['blogs.edit', 'blogs.review'], [
            'max_blog_word_count' => 1200,
        ]);

        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Sizing Guide',
            'body' => '<p>Existing body content.</p>',
            'status' => Blog::STATUS_DRAFT,
        ]);

        $response = $this->from("/blogs/{$blog->id}/edit")->actingAs($user)->patch("/blogs/{$blog->id}", [
            'title' => 'Sizing Guide',
            'meta_title' => 'Sizing Guide',
            'meta_description' => 'Helpful sizing guide',
            'slug' => 'sizing-guide',
            'excerpt' => 'Helpful sizing guide',
            'body' => '<p>Existing body content.</p>',
            'featured_image_idea' => '',
            'primary_keyword' => 'ring sizing',
            'secondary_keywords' => [],
            'faq' => [],
            'internal_links' => [],
            'product_links' => [],
            'target_word_count' => 1500,
            'status' => Blog::STATUS_DRAFT,
        ]);

        $response->assertRedirect("/blogs/{$blog->id}/edit");
        $response->assertSessionHasErrors('target_word_count');
    }

    public function test_blog_catalog_sync_can_run_for_selected_store(): void
    {
        [$user, , $store] = $this->makeCustomerAccount(['monthly_blog_generation'], ['blogs.review']);

        $mock = Mockery::mock(ShopifySyncService::class);
        $mock->shouldReceive('syncPortalBlogs')
            ->once()
            ->andReturn([
                'shopify_articles' => 5,
                'matched' => 4,
                'missing' => 1,
            ]);

        $this->app->instance(ShopifySyncService::class, $mock);

        $response = $this->actingAs($user)->post('/blogs/sync-shopify', [
            'store_id' => $store->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('status', 'Shopify blog sync checked 1 store(s), found 5 Shopify article(s), matched 4 portal blog(s), and reset 1 missing blog(s).');
    }

    public function test_dashboard_exposes_measured_store_speed_ai_and_blog_scores(): void
    {
        [$user, $account, $store] = $this->makeCustomerAccount(
            ['store_audit', 'ai_visibility', 'monthly_blog_generation'],
            ['stores.view', 'blogs.edit']
        );

        StoreAnalysis::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'generated_by' => $user->id,
            'status' => 'completed',
            'completed_at' => now(),
            'response' => [
                'homepage_report' => ['score' => 80],
                'product_page_report' => ['score' => 70],
                'collection_report' => ['score' => 60],
                'blog_report' => ['score' => 90],
                'performance_report' => [
                    'mobile' => ['score' => 58, 'source_label' => 'PageSpeed Insights'],
                    'desktop' => ['score' => 84],
                ],
            ],
        ]);

        AeoGeoVisibilityReport::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'generated_by' => $user->id,
            'status' => 'completed',
            'overall_score' => 67,
            'aeo_score' => 63,
            'geo_score' => 69,
            'llm_readiness_score' => 72,
            'completed_at' => now(),
        ]);

        Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Measured snowboard guide',
            'body' => '<p>Measured content.</p>',
            'primary_keyword' => 'snowboard guide',
            'seo_score' => 91,
            'status' => Blog::STATUS_DRAFT,
        ]);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('scores.store_health.score', 64)
                ->where('scores.store_health.available', true)
                ->where('scores.store_health.blog_score', 91)
                ->where('scores.store_health.counts.scored_blogs', 1)
                ->where('scores.speed.score', 58)
                ->where('scores.speed.desktop_score', 84)
                ->where('scores.ai_visibility.score', 67)
                ->where('scores.ai_visibility.llm_readiness_score', 72)
                ->where('blogs.0.seo_score', 91));
    }

    private function makeCustomerAccount(array $features, array $permissions, array $planOverrides = []): array
    {
        $user = User::factory()->create();

        Plan::query()->create([
            'key' => 'blog-test',
            'name' => 'Blog Test',
            'features' => $features,
            'is_active' => true,
            ...$planOverrides,
        ]);

        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme',
            'plan_key' => 'blog-test',
            'settings' => ['onboarding_v2' => ['completed_at' => now()->toIso8601String()]],
        ]);

        $role = Role::query()->create([
            'name' => 'customer_admin',
            'label' => 'Customer Admin',
        ]);

        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => $permissions,
        ]);

        $user->forceFill(['current_account_id' => $account->id])->save();

        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Acme Store',
            'shop_domain' => 'acme.myshopify.com',
            'shop_url' => 'https://acme.myshopify.com',
            'status' => 'connected',
        ]);

        $store->credential()->create([
            'account_id' => $account->id,
            'admin_api_access_token' => 'shpat_test_token',
        ]);

        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/1',
            'title' => 'Synced product',
            'status' => 'active',
        ]);

        return [$user, $account, $store];
    }
}
