<?php

namespace Tests\Feature;

use App\Jobs\SyncShopifyCatalogResourceJob;
use App\Models\Account;
use App\Models\Plan;
use App\Models\ShopifyCredential;
use App\Models\ShopifyStore;
use App\Models\ShopifyWebhookDelivery;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShopifyWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.shopify.public_app_client_secret', 'webhook-secret');
    }

    public function test_invalid_hmac_is_rejected(): void
    {
        $this->withHeaders($this->headers('app/uninstalled', '{}', hmac: 'invalid'))
            ->postJson('/api/webhooks/shopify', [])
            ->assertUnauthorized();

        $this->assertDatabaseCount('shopify_webhook_deliveries', 0);
    }

    public function test_missing_hmac_is_rejected(): void
    {
        $headers = $this->headers('app/uninstalled', '{}');
        unset($headers['X-Shopify-Hmac-Sha256']);

        $this->withHeaders($headers)
            ->postJson('/api/webhooks/shopify', [])
            ->assertUnauthorized();

        $this->assertDatabaseCount('shopify_webhook_deliveries', 0);
    }

    public function test_uninstall_webhook_revokes_credentials_and_is_idempotent(): void
    {
        $store = $this->store();
        $payload = json_encode(['id' => 123]);
        $webhookId = (string) Str::uuid();
        $headers = $this->headers('app/uninstalled', $payload, $webhookId);

        $this->call('POST', '/api/webhooks/shopify', [], [], [], $this->serverHeaders($headers), $payload)
            ->assertOk()
            ->assertJson(['status' => 'processed']);

        $this->assertDatabaseMissing('shopify_credentials', ['shopify_store_id' => $store->id]);
        $this->assertDatabaseHas('shopify_stores', ['id' => $store->id, 'status' => 'disconnected']);

        $this->call('POST', '/api/webhooks/shopify', [], [], [], $this->serverHeaders($headers), $payload)
            ->assertOk()
            ->assertJson(['status' => 'already_processed']);

        $this->assertDatabaseCount('shopify_webhook_deliveries', 1);
    }

    public function test_privacy_webhooks_are_accepted_without_persisting_customer_payload(): void
    {
        $payload = json_encode([
            'shop_id' => 1,
            'customer' => ['id' => 55, 'email' => 'private@example.com'],
        ]);

        $response = $this->call(
            'POST',
            '/api/webhooks/shopify',
            [],
            [],
            [],
            $this->serverHeaders($this->headers('customers/data_request', $payload)),
            $payload,
        );

        $response->assertOk();
        $delivery = ShopifyWebhookDelivery::query()->firstOrFail();
        $this->assertSame(hash('sha256', $payload), $delivery->payload_hash);
        $this->assertStringNotContainsString('private@example.com', json_encode($delivery->toArray()));
    }

    public function test_catalog_webhooks_queue_automatic_product_and_collection_syncs(): void
    {
        $store = $this->store();
        Bus::fake();

        foreach ([
            'products/create' => 'products',
            'products/update' => 'products',
            'products/delete' => 'products',
            'collections/create' => 'collections',
            'collections/update' => 'collections',
            'collections/delete' => 'collections',
        ] as $topic => $resource) {
            $payload = json_encode(['id' => fake()->randomNumber(), 'shop_domain' => $store->shop_domain]);

            $this->call(
                'POST',
                '/api/webhooks/shopify',
                [],
                [],
                [],
                $this->serverHeaders($this->headers($topic, $payload, shop: $store->shop_domain)),
                $payload,
            )->assertOk();

            Bus::assertDispatched(SyncShopifyCatalogResourceJob::class, fn (SyncShopifyCatalogResourceJob $job): bool => $job->storeId === $store->id && $job->resource === $resource);
        }
    }

    public function test_shop_redact_deletes_the_store_and_cascaded_shop_data(): void
    {
        $store = $this->store();
        $accountId = $store->account_id;
        $userId = $store->connected_by;
        $payload = json_encode(['shop_id' => 123, 'shop_domain' => $store->shop_domain]);

        $this->call(
            'POST',
            '/api/webhooks/shopify',
            [],
            [],
            [],
            $this->serverHeaders($this->headers('shop/redact', $payload)),
            $payload,
        )->assertOk();

        $this->assertDatabaseMissing('shopify_stores', ['id' => $store->id]);
        $this->assertDatabaseMissing('accounts', ['id' => $accountId]);
        $this->assertDatabaseMissing('users', ['id' => $userId]);
        $this->assertDatabaseHas('shopify_webhook_deliveries', ['topic' => 'shop/redact', 'status' => 'processed']);
    }

    public function test_shop_redact_cannot_remove_another_store(): void
    {
        $target = $this->store('target-store');
        $other = $this->store('other-store');
        $payload = json_encode(['shop_domain' => $target->shop_domain]);

        $this->call(
            'POST',
            '/api/webhooks/shopify',
            [],
            [],
            [],
            $this->serverHeaders($this->headers('shop/redact', $payload, shop: $target->shop_domain)),
            $payload,
        )->assertOk();

        $this->assertDatabaseMissing('shopify_stores', ['id' => $target->id]);
        $this->assertDatabaseHas('shopify_stores', ['id' => $other->id, 'status' => 'connected']);
        $this->assertDatabaseHas('accounts', ['id' => $other->account_id]);
    }

    public function test_cancelled_subscription_webhook_removes_paid_entitlement(): void
    {
        $store = $this->store();
        $otherStore = $this->store('other-subscription-store');
        $free = $this->plan('free', 0);
        $growth = $this->plan('growth', 29);
        $store->account->update(['plan_key' => 'growth']);
        $otherStore->account->update(['plan_key' => 'growth']);
        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $growth->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/cancelled',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/cancelled',
            'status' => Subscription::STATUS_ACTIVE,
            'amount' => 29,
            'currency' => 'USD',
        ]);
        Subscription::query()->create([
            'account_id' => $otherStore->account_id,
            'shopify_store_id' => $otherStore->id,
            'plan_id' => $growth->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/other-active',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/other-active',
            'status' => Subscription::STATUS_ACTIVE,
            'amount' => 29,
            'currency' => 'USD',
        ]);
        $payload = json_encode([
            'shop_domain' => $store->shop_domain,
            'app_subscription' => [
                'admin_graphql_api_id' => 'gid://shopify/AppSubscription/cancelled',
                'status' => 'CANCELLED',
            ],
        ]);

        $this->call(
            'POST',
            '/api/webhooks/shopify',
            [],
            [],
            [],
            $this->serverHeaders($this->headers('app_subscriptions/update', $payload)),
            $payload,
        )->assertOk();

        $this->assertSame($free->key, $store->account->fresh()->plan_key);
        $this->assertSame('growth', $otherStore->account->fresh()->plan_key);
        $this->assertDatabaseHas('subscriptions', [
            'external_id' => 'gid://shopify/AppSubscription/cancelled',
            'status' => Subscription::STATUS_CANCELLED,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'external_id' => 'gid://shopify/AppSubscription/other-active',
            'status' => Subscription::STATUS_ACTIVE,
        ]);
    }

    public function test_failed_subscription_webhook_can_be_retried_after_the_dependency_recovers(): void
    {
        $store = $this->store();
        $this->plan('free', 0);
        $growth = $this->plan('growth', 29);
        $payload = json_encode([
            'shop_domain' => $store->shop_domain,
            'app_subscription' => [
                'admin_graphql_api_id' => 'gid://shopify/AppSubscription/retry',
                'status' => 'ACTIVE',
            ],
        ]);
        $webhookId = (string) Str::uuid();
        $headers = $this->headers('app_subscriptions/update', $payload, $webhookId);

        $this->call('POST', '/api/webhooks/shopify', [], [], [], $this->serverHeaders($headers), $payload)
            ->assertServerError();
        $this->assertDatabaseHas('shopify_webhook_deliveries', [
            'webhook_id' => $webhookId,
            'status' => 'failed',
        ]);

        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $growth->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/retry',
            'provider_plan_handle' => 'growth',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/retry',
            'status' => Subscription::STATUS_PENDING,
            'amount' => 29,
            'currency' => 'USD',
        ]);
        Http::fake([
            'https://webhook-store.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([
                'data' => ['currentAppInstallation' => ['activeSubscriptions' => [[
                    'id' => 'gid://shopify/AppSubscription/retry',
                    'name' => 'Growth',
                    'status' => 'ACTIVE',
                    'test' => true,
                    'trialDays' => 0,
                    'createdAt' => now()->subDay()->toIso8601String(),
                    'currentPeriodEnd' => now()->addMonth()->toIso8601String(),
                    'lineItems' => [[
                        'id' => 'gid://shopify/AppSubscriptionLineItem/retry',
                        'plan' => ['pricingDetails' => ['price' => ['amount' => 29, 'currencyCode' => 'USD']]],
                    ]],
                ]]]],
            ]),
        ]);

        $this->call('POST', '/api/webhooks/shopify', [], [], [], $this->serverHeaders($headers), $payload)
            ->assertOk()
            ->assertJson(['status' => 'processed']);

        $this->assertDatabaseHas('shopify_webhook_deliveries', [
            'webhook_id' => $webhookId,
            'status' => 'processed',
        ]);
        $this->assertSame('growth', $store->account->fresh()->plan_key);
    }

    private function store(string $slug = 'webhook-store'): ShopifyStore
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'plan_key' => 'starter',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'shop_domain' => $slug.'.myshopify.com',
            'shop_url' => 'https://'.$slug.'.myshopify.com',
            'status' => 'connected',
        ]);
        ShopifyCredential::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'admin_api_access_token' => 'token',
        ]);

        return $store;
    }

    private function plan(string $key, float $price): Plan
    {
        return Plan::query()->updateOrCreate(['key' => $key], [
            'name' => ucfirst($key),
            'monthly_price' => $price,
            'monthly_credit_allowance' => $price > 0 ? 1000 : 0,
            'shopify_billing_plan_handle' => $key,
            'is_active' => true,
        ]);
    }

    private function headers(string $topic, string $payload, ?string $webhookId = null, ?string $hmac = null, string $shop = 'webhook-store.myshopify.com'): array
    {
        return [
            'X-Shopify-Topic' => $topic,
            'X-Shopify-Shop-Domain' => $shop,
            'X-Shopify-Webhook-Id' => $webhookId ?? (string) Str::uuid(),
            'X-Shopify-Hmac-Sha256' => $hmac ?? base64_encode(hash_hmac('sha256', $payload, 'webhook-secret', true)),
            'Content-Type' => 'application/json',
        ];
    }

    private function serverHeaders(array $headers): array
    {
        return collect($headers)->mapWithKeys(function (string $value, string $key): array {
            if (strtolower($key) === 'content-type') {
                return ['CONTENT_TYPE' => $value];
            }

            return ['HTTP_'.strtoupper(str_replace('-', '_', $key)) => $value];
        })->all();
    }
}
