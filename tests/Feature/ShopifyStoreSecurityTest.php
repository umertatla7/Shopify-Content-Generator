<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\ExistingShopifyBlog;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShopifyCollection;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\StoreAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyStoreSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_store_connection_is_disabled_by_default(): void
    {
        config()->set('services.shopify.manual_connection_mode', false);

        $response = $this->actingAs($this->storeManager())->post('/stores', $this->manualStorePayload(
            'acme.myshopify.com'
        ));

        $response->assertNotFound();
    }

    public function test_manual_store_connection_rejects_non_shopify_destinations_without_a_request(): void
    {
        config()->set('services.shopify.manual_connection_mode', true);
        Http::preventStrayRequests();

        $response = $this->actingAs($this->storeManager())->post('/stores', $this->manualStorePayload(
            'http://127.0.0.1:8080/internal'
        ));

        $response->assertSessionHasErrors('shop_url');
        Http::assertNothingSent();
    }

    public function test_temporary_shopify_failure_does_not_disconnect_a_new_manual_store(): void
    {
        config()->set('services.shopify.manual_connection_mode', true);
        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([], 503),
        ]);

        $user = $this->storeManager();

        $this->actingAs($user)->post('/stores', $this->manualStorePayload('acme.myshopify.com'))
            ->assertRedirect();

        $this->assertDatabaseHas('shopify_stores', [
            'account_id' => $user->current_account_id,
            'shop_domain' => 'acme.myshopify.com',
            'status' => 'pending',
        ]);
    }

    public function test_shopify_authentication_failure_marks_manual_store_reconnect_required(): void
    {
        config()->set('services.shopify.manual_connection_mode', true);
        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([], 401),
        ]);

        $user = $this->storeManager();

        $this->actingAs($user)->post('/stores', $this->manualStorePayload('acme.myshopify.com'))
            ->assertRedirect();

        $this->assertDatabaseHas('shopify_stores', [
            'account_id' => $user->current_account_id,
            'shop_domain' => 'acme.myshopify.com',
            'status' => 'reconnect_required',
        ]);
    }

    public function test_store_audit_uses_the_verified_shop_domain_instead_of_a_saved_arbitrary_url(): void
    {
        config()->set('services.ai.provider', 'stub');
        config()->set('services.pagespeed.enabled', false);

        Http::fake([
            'https://safe-store.myshopify.com' => Http::response(
                '<html><head><title>Safe Store</title></head><body><h1>Safe Store</h1></body></html>',
                200,
            ),
        ]);

        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Safe Store Account',
            'slug' => 'safe-store-account',
            'plan_key' => 'free',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Safe Store',
            'shop_domain' => 'safe-store.myshopify.com',
            'shop_url' => 'http://127.0.0.1/internal',
            'status' => 'connected',
        ]);

        $analysis = app(StoreAnalysisService::class)->analyze($store, $user);

        $this->assertSame('https://safe-store.myshopify.com', $analysis->response['homepage_report']['url']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://safe-store.myshopify.com');
        Http::assertSentCount(1);
    }

    public function test_store_audit_reports_full_missing_counts_and_limits_samples(): void
    {
        config()->set('services.ai.provider', 'stub');
        config()->set('services.pagespeed.enabled', false);

        Http::fake([
            'https://accuracy-store.myshopify.com' => Http::response(
                '<html><head><title>Accuracy Store</title><meta name="description" content="Store description"><link rel="canonical" href="https://accuracy-store.myshopify.com"></head><body><h1>Accuracy Store</h1></body></html>',
                200,
            ),
        ]);

        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Accuracy Account',
            'slug' => 'accuracy-account',
            'plan_key' => 'free',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Accuracy Store',
            'shop_domain' => 'accuracy-store.myshopify.com',
            'shop_url' => 'https://accuracy-store.myshopify.com',
            'status' => 'connected',
            'last_synced_at' => now(),
        ]);

        foreach (range(1, 12) as $index) {
            Product::query()->create([
                'account_id' => $account->id,
                'shopify_store_id' => $store->id,
                'shopify_product_id' => "gid://shopify/Product/{$index}",
                'title' => "Missing product {$index}",
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
            ]);
        }

        foreach (range(1, 11) as $index) {
            ShopifyCollection::query()->create([
                'account_id' => $account->id,
                'shopify_store_id' => $store->id,
                'shopify_collection_id' => "gid://shopify/Collection/{$index}",
                'title' => "Missing collection {$index}",
                'description' => null,
            ]);
        }

        ExistingShopifyBlog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_article_id' => 'gid://shopify/Article/1',
            'title' => 'Existing buying guide',
            'excerpt' => 'A synced Shopify article excerpt.',
            'url' => 'https://accuracy-store.myshopify.com/blogs/news/buying-guide',
        ]);

        $response = app(StoreAnalysisService::class)->analyze($store, $user)->response;

        $this->assertSame(12, $response['product_page_report']['missing_description_count']);
        $this->assertSame(12, $response['product_page_report']['missing_seo_count']);
        $this->assertCount(10, $response['product_page_report']['sample_products_missing_descriptions']);
        $this->assertSame(11, $response['collection_report']['missing_description_count']);
        $this->assertCount(10, $response['collection_report']['sample_collections_missing_descriptions']);
        $this->assertSame('store-audit-v4', $response['methodology']['version']);
        $this->assertSame('current', $response['methodology']['data_status']);
        $this->assertFalse($response['aeo_report']['official_platform_metric']);
        $this->assertSame(5, count($response['advanced_audit']['groups']));
        $this->assertGreaterThan(0, $response['advanced_audit']['summary']['measured_checks']);
        $this->assertGreaterThan(0, $response['advanced_audit']['summary']['planned_checks']);
        $this->assertSame(
            $response['advanced_audit']['summary']['total_checks'],
            $response['advanced_audit']['summary']['measured_checks'] + $response['advanced_audit']['summary']['planned_checks'],
        );

        $advancedChecks = collect($response['advanced_audit']['groups'])->flatMap(fn (array $group) => $group['checks'])->keyBy('id');
        $this->assertSame('failed', $advancedChecks['product_descriptions']['status']);
        $this->assertSame('failed', $advancedChecks['product_search_snippets']['status']);
        $this->assertSame('not_tested', $advancedChecks['robots_txt']['status']);
        $this->assertSame('Shopify catalog sync', $advancedChecks['product_descriptions']['source']);
    }

    public function test_store_audit_rejects_a_legacy_non_shopify_domain_without_a_request(): void
    {
        config()->set('services.ai.provider', 'stub');
        config()->set('services.pagespeed.enabled', false);
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Legacy Account',
            'slug' => 'legacy-account',
            'plan_key' => 'free',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Legacy Store',
            'shop_domain' => '127.0.0.1',
            'shop_url' => 'http://127.0.0.1/internal',
            'status' => 'connected',
        ]);

        $analysis = app(StoreAnalysisService::class)->analyze($store, $user);

        $this->assertNull($analysis->response['homepage_report']['url']);
        $this->assertSame('failed', $analysis->response['homepage_report']['status']);
        Http::assertNothingSent();
    }

    public function test_store_audit_reports_an_empty_storefront_response_without_throwing(): void
    {
        config()->set('services.ai.provider', 'stub');
        config()->set('services.pagespeed.enabled', false);

        Http::fake([
            'https://empty-store.myshopify.com' => Http::response('', 200),
        ]);

        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Empty Store Account',
            'slug' => 'empty-store-account',
            'plan_key' => 'free',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Empty Store',
            'shop_domain' => 'empty-store.myshopify.com',
            'shop_url' => 'https://empty-store.myshopify.com',
            'status' => 'connected',
        ]);

        $response = app(StoreAnalysisService::class)->analyze($store, $user)->response;

        $this->assertSame(200, $response['homepage_report']['status']);
        $this->assertSame('The storefront returned an empty HTML response.', $response['technical_audit']['error']);

        $checks = collect($response['advanced_audit']['groups'])->flatMap(fn (array $group) => $group['checks'])->keyBy('id');
        $this->assertSame('failed', $checks['homepage_reachable']['status']);
    }

    private function storeManager(): User
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme-'.$user->id,
            'plan_key' => 'free',
        ]);
        $role = Role::query()->firstOrCreate([
            'name' => 'customer_admin',
        ], [
            'label' => 'Customer Admin',
        ]);

        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => ['stores.view', 'stores.manage', 'stores.sync'],
        ]);

        $user->forceFill(['current_account_id' => $account->id])->save();

        return $user->fresh();
    }

    private function manualStorePayload(string $shopUrl): array
    {
        return [
            'name' => 'Acme Store',
            'shop_url' => $shopUrl,
            'admin_api_access_token' => 'shpat_test',
            'default_language' => 'en',
        ];
    }
}
