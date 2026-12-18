<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\AIGeneration;
use App\Models\Blog;
use App\Models\BlogTopic;
use App\Models\ContentKeywordCluster;
use App\Models\ContentPlanPage;
use App\Models\ContentResearchProject;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\BlogGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BlogTopicControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_topics_page_provides_a_shopify_context_preserving_generation_url(): void
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme',
            'plan_key' => 'free',
            'settings' => ['onboarding_v2' => ['completed_at' => now()->toIso8601String()]],
        ]);
        $role = Role::query()->create(['name' => 'customer_admin', 'label' => 'Customer Admin']);

        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => ['topics.manage'],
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
        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/789',
            'title' => 'Synced product',
            'status' => 'active',
        ]);

        $oldGeneration = AIGeneration::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'type' => 'topic_generation',
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'completed_at' => now()->subMinute(),
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        $latestGeneration = AIGeneration::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'type' => 'topic_generation',
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'ai_generation_id' => $oldGeneration->id,
            'title' => 'Old mixed topic',
            'status' => 'generated',
        ]);
        BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'ai_generation_id' => $latestGeneration->id,
            'title' => 'Current focused topic',
            'status' => 'generated',
        ]);

        $host = base64_encode('admin.shopify.com/store/acme');
        $response = $this->withSession(['shopify_context' => [
            'shop' => 'acme.myshopify.com',
            'host' => $host,
            'embedded' => '1',
        ]])->actingAs($user)->get('/topics');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Topics/Index')
            ->has('activeTopics', 1)
            ->where('activeTopics.0.title', 'Current focused topic')
            ->where('stores.0.topic_generation_url', fn (string $url): bool => str_contains($url, "/stores/{$store->id}/topics")
                && str_contains($url, 'shop=acme.myshopify.com')
                && str_contains($url, 'host=')
                && str_contains($url, 'embedded=1')));
    }

    public function test_topics_page_resumes_the_latest_prepared_blog_brief(): void
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme-resume',
            'plan_key' => 'free',
            'settings' => ['onboarding_v2' => ['completed_at' => now()->toIso8601String()]],
        ]);
        $role = Role::query()->create(['name' => 'customer_admin', 'label' => 'Customer Admin']);
        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => ['topics.manage'],
        ]);
        $user->forceFill(['current_account_id' => $account->id])->save();
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Acme Store',
            'shop_domain' => 'resume.myshopify.com',
            'shop_url' => 'https://resume.myshopify.com',
            'status' => 'connected',
        ]);
        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/resume',
            'title' => 'Aftermarket wheel',
            'status' => 'active',
        ]);
        $project = ContentResearchProject::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'created_by' => $user->id,
            'seed_keyword' => 'aftermarket wheels',
            'status' => 'completed',
            'completed_at' => now(),
        ]);
        $cluster = ContentKeywordCluster::query()->create([
            'account_id' => $account->id,
            'content_research_project_id' => $project->id,
            'name' => 'Wheel buying guides',
        ]);
        $topic = BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'How to choose aftermarket wheels',
            'primary_keyword' => 'aftermarket wheels',
            'status' => 'generated',
        ]);
        ContentPlanPage::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'content_research_project_id' => $project->id,
            'content_keyword_cluster_id' => $cluster->id,
            'blog_topic_id' => $topic->id,
            'name' => 'Aftermarket wheels guide',
            'primary_keyword' => 'aftermarket wheels',
            'status' => 'brief_ready',
            'serp_analyzed_at' => now(),
        ]);

        $otherStore = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Other Store',
            'shop_domain' => 'other.myshopify.com',
            'shop_url' => 'https://other.myshopify.com',
            'status' => 'connected',
        ]);
        $otherProject = ContentResearchProject::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $otherStore->id,
            'created_by' => $user->id,
            'seed_keyword' => 'newer unrelated keyword',
            'status' => 'completed',
            'completed_at' => now(),
        ]);
        $otherCluster = ContentKeywordCluster::query()->create([
            'account_id' => $account->id,
            'content_research_project_id' => $otherProject->id,
            'name' => 'Unrelated project',
        ]);
        $otherTopic = BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $otherStore->id,
            'title' => 'Wrong store topic',
            'primary_keyword' => 'wrong store keyword',
            'status' => 'generated',
        ]);
        ContentPlanPage::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $otherStore->id,
            'content_research_project_id' => $otherProject->id,
            'content_keyword_cluster_id' => $otherCluster->id,
            'blog_topic_id' => $otherTopic->id,
            'name' => 'Wrong store page',
            'primary_keyword' => 'wrong store keyword',
            'status' => 'brief_ready',
            'serp_analyzed_at' => now()->addMinute(),
        ]);

        $response = $this->actingAs($user)->get('/topics?shop=resume.myshopify.com');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Topics/Index')
            ->where('resumeTopic.id', $topic->id)
            ->where('resumeTopic.title', 'How to choose aftermarket wheels'));
    }

    public function test_generate_blog_creates_draft_immediately_for_an_approved_topic_flow(): void
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme',
            'plan_key' => 'free',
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
            'permissions' => ['topics.manage'],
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

        $topic = BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Best engagement ring styles for first-time buyers',
            'status' => 'waiting',
            'response' => [
                'research' => [
                    'sources' => [
                        ['title' => 'Reference one', 'url' => 'https://example.com/one'],
                        ['title' => 'Reference two', 'url' => 'https://example.com/two'],
                    ],
                ],
            ],
        ]);

        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/123',
            'title' => 'Synced product',
            'status' => 'active',
        ]);

        $blog = null;

        $this->mock(BlogGenerationService::class, function ($mock) use ($topic, $user, $account, $store, &$blog): void {
            $mock->shouldReceive('generateFromTopic')
                ->once()
                ->withArgs(fn (BlogTopic $passedTopic, User $passedUser): bool => $passedTopic->is($topic) && $passedUser->is($user))
                ->andReturnUsing(function () use ($topic, $user, $account, $store, &$blog) {
                    $blog = Blog::query()->create([
                        'account_id' => $account->id,
                        'shopify_store_id' => $store->id,
                        'blog_topic_id' => $topic->id,
                        'generated_by' => $user->id,
                        'title' => $topic->title,
                        'status' => Blog::STATUS_DRAFT,
                        'generation_status' => 'completed',
                    ]);

                    return $blog;
                });
        });

        $response = $this->actingAs($user)->post("/topics/{$topic->id}/generate-blog", [
            'title' => 'Updated article title',
            'suggested_outline' => ['Introduction', 'Buying guide', 'FAQ'],
            'selected_source_urls' => ['https://example.com/two', 'https://untrusted.example/ignored'],
        ]);

        $response->assertRedirect("/blogs/{$blog->id}/edit");
        $response->assertSessionHas('status', 'Blog draft generated. Continue with the blog body next.');

        $topic->refresh();

        $this->assertSame('approved', $topic->status);
        $this->assertSame($user->id, $topic->approved_by);
        $this->assertNotNull($topic->approved_at);
        $this->assertSame('Updated article title', $topic->title);
        $this->assertSame([
            ['heading' => 'Introduction', 'word_count' => 120, 'bullet_points' => []],
            ['heading' => 'Buying guide', 'word_count' => 120, 'bullet_points' => []],
            ['heading' => 'FAQ', 'word_count' => 120, 'bullet_points' => []],
        ], $topic->suggested_outline);
        $this->assertSame([
            ['title' => 'Reference two', 'url' => 'https://example.com/two'],
        ], data_get($topic->response, 'selected_sources'));
        $this->assertDatabaseHas('blogs', [
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'blog_topic_id' => $topic->id,
            'status' => Blog::STATUS_DRAFT,
        ]);
    }

    public function test_generate_blog_json_writes_the_full_body_and_returns_quality_checks(): void
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme',
            'plan_key' => 'free',
            'settings' => ['onboarding_v2' => ['completed_at' => now()->toIso8601String()]],
        ]);
        $role = Role::query()->create(['name' => 'customer_admin', 'label' => 'Customer Admin']);
        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => ['topics.manage'],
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
        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/999',
            'title' => 'Synced product',
            'status' => 'active',
        ]);
        $topic = BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Snowboard care guide',
            'primary_keyword' => 'snowboard care',
            'status' => 'waiting',
            'response' => ['research' => ['sources' => []]],
        ]);

        $this->mock(BlogGenerationService::class, function ($mock) use ($topic, $user, $account, $store): void {
            $mock->shouldReceive('generateFromTopic')
                ->once()
                ->withArgs(fn (BlogTopic $passedTopic, User $passedUser): bool => $passedTopic->is($topic) && $passedUser->is($user))
                ->andReturnUsing(fn () => Blog::query()->create([
                    'account_id' => $account->id,
                    'shopify_store_id' => $store->id,
                    'blog_topic_id' => $topic->id,
                    'generated_by' => $user->id,
                    'title' => $topic->fresh()->title,
                    'meta_title' => data_get($topic->fresh()->response, 'draft_metadata.meta_title'),
                    'meta_description' => data_get($topic->fresh()->response, 'draft_metadata.meta_description'),
                    'slug' => data_get($topic->fresh()->response, 'draft_metadata.slug'),
                    'primary_keyword' => $topic->primary_keyword,
                    'status' => Blog::STATUS_DRAFT,
                    'generation_status' => 'completed',
                ]));
            $mock->shouldReceive('generateBody')
                ->once()
                ->andReturnUsing(function (Blog $blog): Blog {
                    $blog->update([
                        'body' => '<h1>Snowboard Care Guide</h1><h2>Clean your board</h2><p>'.str_repeat('Useful care guidance. ', 100).'</p>',
                        'faq' => [['question' => 'How often?', 'answer' => 'After use.']],
                        'internal_links' => [['url' => '/collections/snowboards']],
                        'seo_score' => 86,
                        'readability_score' => 78,
                        'status' => Blog::STATUS_NEEDS_REVIEW,
                        'generation_status' => 'completed',
                    ]);

                    return $blog->refresh();
                });
        });

        $response = $this->actingAs($user)->postJson("/topics/{$topic->id}/generate-blog", [
            'title' => 'Snowboard Care Guide',
            'suggested_outline' => [[
                'heading' => 'Clean your board',
                'bullet_points' => ['Remove dirt after each trip', 'Dry the edges before storage'],
            ]],
            'meta_title' => 'Snowboard Care Guide for Better Board Life',
            'meta_description' => 'Learn how to clean, dry, wax, and store your snowboard so it lasts longer and stays ready for every winter trip.',
            'slug' => 'snowboard-care-guide',
            'selected_source_urls' => [],
            'generate_full_body' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('article.title', 'Snowboard Care Guide')
            ->assertJsonPath('article.slug', 'snowboard-care-guide')
            ->assertJsonPath('article.seo_score', 86)
            ->assertJsonPath('article.readability_score', 78)
            ->assertJsonPath('article.page_overview.total', 6)
            ->assertJsonPath('article.technical.total', 5)
            ->assertJsonPath('article.ai_coverage.total', 6);
        $this->assertSame([
            ['heading' => 'Clean your board', 'word_count' => 120, 'bullet_points' => ['Remove dirt after each trip', 'Dry the edges before storage']],
        ], $topic->fresh()->suggested_outline);
    }

    public function test_generate_blog_reopens_existing_blog_for_topic_instead_of_creating_duplicate(): void
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme',
            'plan_key' => 'free',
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
            'permissions' => ['topics.manage'],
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

        $topic = BlogTopic::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Best engagement ring styles for first-time buyers',
            'status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/456',
            'title' => 'Synced product',
            'status' => 'active',
        ]);

        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'blog_topic_id' => $topic->id,
            'generated_by' => $user->id,
            'title' => $topic->title,
            'status' => Blog::STATUS_DRAFT,
            'generation_status' => 'completed',
        ]);

        $this->mock(BlogGenerationService::class, function ($mock): void {
            $mock->shouldNotReceive('generateFromTopic');
        });

        $response = $this->actingAs($user)->post("/topics/{$topic->id}/generate-blog");

        $response->assertRedirect("/blogs/{$blog->id}/edit");
        $response->assertSessionHas('status', 'A blog draft already exists for this topic. We opened it for you.');
        $this->assertSame(1, Blog::query()->count());
    }
}
