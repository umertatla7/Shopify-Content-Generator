<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Plan;
use App\Models\ShopifyStore;
use App\Models\Subscription;
use App\Services\Shopify\ShopifyBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ShopifyBillingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopify_billing_subscription_creation_returns_confirmation_url(): void
    {
        $plan = Plan::query()->updateOrCreate([
            'key' => 'growth',
        ], [
            'name' => 'Growth',
            'monthly_price' => 29,
            'monthly_credit_allowance' => 1000,
            'store_limit' => 1,
            'is_active' => true,
        ]);

        $store = $this->storeWithCredential();

        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([
                'data' => [
                    'appSubscriptionCreate' => [
                        'appSubscription' => [
                            'id' => 'gid://shopify/AppSubscription/1',
                            'name' => 'Growth',
                            'status' => 'ACTIVE',
                            'test' => true,
                            'trialDays' => 7,
                            'returnUrl' => 'https://portal.test/billing/confirm?plan=growth',
                            'createdAt' => '2026-06-21T00:00:00Z',
                            'currentPeriodEnd' => '2026-07-21T00:00:00Z',
                            'lineItems' => [
                                ['id' => 'gid://shopify/AppSubscriptionLineItem/1'],
                            ],
                        ],
                        'confirmationUrl' => 'https://shopify.com/confirm/subscription',
                        'userErrors' => [],
                    ],
                ],
            ]),
        ]);

        $payload = app(ShopifyBillingService::class)->createSubscription(
            $store,
            $plan,
            'https://portal.test/billing/confirm?plan=growth',
            7
        );

        $this->assertSame('https://shopify.com/confirm/subscription', $payload['confirmationUrl']);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://acme.myshopify.com/admin/api/2026-04/graphql.json'
                && Str::contains($request->data()['query'] ?? '', 'appSubscriptionCreate')
                && ($request->data()['variables']['lineItems'][0]['plan']['appRecurringPricingDetails']['price']['amount'] ?? null) === 29.0
                && ($request->data()['variables']['test'] ?? null) === true;
        });
    }

    public function test_sync_account_subscription_updates_account_plan_and_local_record(): void
    {
        $freePlan = Plan::query()->updateOrCreate([
            'key' => 'free',
        ], [
            'name' => 'Free',
            'monthly_price' => 0,
            'monthly_credit_allowance' => 500,
            'store_limit' => 1,
            'is_active' => true,
        ]);

        $growthPlan = Plan::query()->updateOrCreate([
            'key' => 'growth',
        ], [
            'name' => 'Growth',
            'monthly_price' => 29,
            'monthly_credit_allowance' => 1000,
            'store_limit' => 1,
            'shopify_billing_plan_handle' => 'growth',
            'credit_expires_after_days' => 30,
            'is_active' => true,
        ]);

        $store = $this->storeWithCredential();
        $account = $store->account;
        $account->update([
            'plan_key' => $freePlan->key,
            'credit_balance' => 500,
            'monthly_credit_allowance' => 500,
        ]);

        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([
                'data' => [
                    'currentAppInstallation' => [
                        'activeSubscriptions' => [
                            [
                                'id' => 'gid://shopify/AppSubscription/1',
                                'name' => 'Growth',
                                'status' => 'ACTIVE',
                                'test' => false,
                                'trialDays' => 0,
                                'createdAt' => '2026-06-21T00:00:00Z',
                                'currentPeriodEnd' => '2026-07-21T00:00:00Z',
                                'returnUrl' => 'https://portal.test/billing/confirm?plan=growth',
                                'lineItems' => [
                                    [
                                        'id' => 'gid://shopify/AppSubscriptionLineItem/1',
                                        'plan' => ['pricingDetails' => ['price' => ['amount' => 29, 'currencyCode' => 'USD']]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        Subscription::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'plan_id' => $growthPlan->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/1',
            'provider_plan_handle' => 'growth',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/1',
            'status' => Subscription::STATUS_PENDING,
            'amount' => 29,
            'currency' => 'USD',
        ]);

        $subscription = app(ShopifyBillingService::class)->syncAccountSubscription($account, $store);

        $this->assertSame($growthPlan->id, $subscription->plan_id);
        $this->assertSame('active', $subscription->status);
        $this->assertSame('growth', $account->fresh()->plan_key);
        $this->assertSame(1000, $account->fresh()->monthly_credit_allowance);
        $this->assertSame(1000, $account->fresh()->credit_balance);
    }

    public function test_subscription_for_one_store_cannot_activate_another_account(): void
    {
        $firstStore = $this->storeWithCredential();
        $secondAccount = Account::query()->create([
            'name' => 'Other Account',
            'slug' => 'other-account',
            'plan_key' => 'free',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not belong to this account');

        app(ShopifyBillingService::class)->syncAccountSubscription($secondAccount, $firstStore);
    }

    public function test_expired_trial_does_not_grant_paid_entitlement(): void
    {
        $plan = Plan::query()->create([
            'key' => 'trial-plan',
            'name' => 'Trial Plan',
            'monthly_price' => 19,
            'shopify_billing_plan_handle' => 'trial-plan',
            'is_active' => true,
        ]);
        $store = $this->storeWithCredential();
        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $plan->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/expired-trial',
            'status' => Subscription::STATUS_TRIALING,
            'trial_ends_at' => now()->subMinute(),
            'metadata' => ['verified_at' => now()->toIso8601String()],
        ]);

        $this->assertFalse(app(ShopifyBillingService::class)->hasVerifiedEntitlement($store->account, $plan));
    }

    public function test_stale_pending_subscription_cannot_be_confirmed(): void
    {
        $plan = Plan::query()->create([
            'key' => 'stale-plan',
            'name' => 'Stale Plan',
            'monthly_price' => 19,
            'shopify_billing_plan_handle' => 'stale-plan',
            'is_active' => true,
        ]);
        $store = $this->storeWithCredential();
        $subscription = Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $plan->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/stale',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/stale',
            'status' => Subscription::STATUS_PENDING,
            'amount' => 19,
            'currency' => 'USD',
        ]);
        $subscription->forceFill([
            'created_at' => now()->subMinutes(16),
            'updated_at' => now()->subMinutes(16),
        ])->saveQuietly();

        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([
                'data' => ['currentAppInstallation' => ['activeSubscriptions' => [[
                    'id' => 'gid://shopify/AppSubscription/stale',
                    'name' => 'Stale Plan',
                    'status' => 'ACTIVE',
                    'trialDays' => 0,
                    'createdAt' => now()->subDay()->toIso8601String(),
                    'currentPeriodEnd' => now()->addMonth()->toIso8601String(),
                    'lineItems' => [[
                        'id' => 'gid://shopify/AppSubscriptionLineItem/stale',
                        'plan' => ['pricingDetails' => ['price' => ['amount' => 19, 'currencyCode' => 'USD']]],
                    ]],
                ]]]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not bound to this store billing request');

        app(ShopifyBillingService::class)->syncAccountSubscription($store->account, $store);
    }

    public function test_failed_remote_verification_locks_recent_paid_entitlement(): void
    {
        $plan = Plan::query()->create([
            'key' => 'verified-plan',
            'name' => 'Verified Plan',
            'monthly_price' => 19,
            'shopify_billing_plan_handle' => 'verified-plan',
            'is_active' => true,
        ]);
        $store = $this->storeWithCredential();
        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $plan->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/verified',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/verified',
            'status' => Subscription::STATUS_ACTIVE,
            'amount' => 19,
            'currency' => 'USD',
            'metadata' => ['verified_at' => now()->toIso8601String()],
        ]);
        $billing = app(ShopifyBillingService::class);

        $this->assertTrue($billing->hasVerifiedEntitlement($store->account, $plan));

        $billing->markEntitlementVerificationFailed($store->account, $store);

        $this->assertFalse($billing->hasVerifiedEntitlement($store->account, $plan));
        $this->assertSame(Subscription::STATUS_ACTIVE, Subscription::query()->firstOrFail()->status);
    }

    public function test_upgrade_reconciles_only_the_bound_account(): void
    {
        $starter = Plan::query()->updateOrCreate(['key' => 'starter'], [
            'name' => 'Starter', 'monthly_price' => 19,
            'shopify_billing_plan_handle' => 'starter', 'is_active' => true,
        ]);
        $growth = Plan::query()->updateOrCreate(['key' => 'growth-upgrade'], [
            'name' => 'Growth Upgrade', 'monthly_price' => 29,
            'shopify_billing_plan_handle' => 'growth-upgrade', 'is_active' => true,
        ]);
        $store = $this->storeWithCredential();
        $otherStore = $this->storeWithCredential('other');
        $store->account->update(['plan_key' => 'starter']);
        $otherStore->account->update(['plan_key' => 'starter']);

        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $starter->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/old',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/old',
            'status' => Subscription::STATUS_ACTIVE,
        ]);
        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $growth->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/upgrade',
            'provider_plan_handle' => 'growth-upgrade',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/upgrade',
            'status' => Subscription::STATUS_PENDING,
        ]);

        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([
                'data' => ['currentAppInstallation' => ['activeSubscriptions' => [[
                    'id' => 'gid://shopify/AppSubscription/upgrade',
                    'name' => 'Growth Upgrade',
                    'status' => 'ACTIVE',
                    'trialDays' => 0,
                    'createdAt' => now()->subDay()->toIso8601String(),
                    'currentPeriodEnd' => now()->addMonth()->toIso8601String(),
                    'lineItems' => [[
                        'id' => 'gid://shopify/AppSubscriptionLineItem/upgrade',
                        'plan' => ['pricingDetails' => ['price' => ['amount' => 29, 'currencyCode' => 'USD']]],
                    ]],
                ]]]],
            ]),
        ]);

        app(ShopifyBillingService::class)->syncAccountSubscription($store->account, $store);

        $this->assertSame('growth-upgrade', $store->account->fresh()->plan_key);
        $this->assertSame('starter', $otherStore->account->fresh()->plan_key);
        $this->assertDatabaseHas('subscriptions', [
            'external_id' => 'gid://shopify/AppSubscription/old',
            'status' => Subscription::STATUS_CANCELLED,
        ]);
    }

    public function test_downgrade_reconciles_only_the_bound_account(): void
    {
        $starter = Plan::query()->updateOrCreate(['key' => 'starter-downgrade'], [
            'name' => 'Starter Downgrade', 'monthly_price' => 19,
            'shopify_billing_plan_handle' => 'starter-downgrade', 'is_active' => true,
        ]);
        $growth = Plan::query()->updateOrCreate(['key' => 'growth-downgrade'], [
            'name' => 'Growth Downgrade', 'monthly_price' => 29,
            'shopify_billing_plan_handle' => 'growth-downgrade', 'is_active' => true,
        ]);
        $store = $this->storeWithCredential();
        $otherStore = $this->storeWithCredential('other-downgrade');
        $store->account->update(['plan_key' => $growth->key]);
        $otherStore->account->update(['plan_key' => $growth->key]);

        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $growth->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/growth-old',
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/growth-old',
            'status' => Subscription::STATUS_ACTIVE,
        ]);
        Subscription::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'plan_id' => $starter->id,
            'provider' => 'shopify',
            'external_id' => 'gid://shopify/AppSubscription/starter-new',
            'provider_plan_handle' => $starter->shopify_billing_plan_handle,
            'provider_line_item_id' => 'gid://shopify/AppSubscriptionLineItem/starter-new',
            'status' => Subscription::STATUS_PENDING,
        ]);

        Http::fake([
            'https://acme.myshopify.com/admin/api/2026-04/graphql.json' => Http::response([
                'data' => ['currentAppInstallation' => ['activeSubscriptions' => [[
                    'id' => 'gid://shopify/AppSubscription/starter-new',
                    'name' => 'Starter Downgrade',
                    'status' => 'ACTIVE',
                    'trialDays' => 0,
                    'createdAt' => now()->subDay()->toIso8601String(),
                    'currentPeriodEnd' => now()->addMonth()->toIso8601String(),
                    'lineItems' => [[
                        'id' => 'gid://shopify/AppSubscriptionLineItem/starter-new',
                        'plan' => ['pricingDetails' => ['price' => ['amount' => 19, 'currencyCode' => 'USD']]],
                    ]],
                ]]]],
            ]),
        ]);

        app(ShopifyBillingService::class)->syncAccountSubscription($store->account, $store);

        $this->assertSame($starter->key, $store->account->fresh()->plan_key);
        $this->assertSame($growth->key, $otherStore->account->fresh()->plan_key);
        $this->assertDatabaseHas('subscriptions', [
            'external_id' => 'gid://shopify/AppSubscription/growth-old',
            'status' => Subscription::STATUS_CANCELLED,
        ]);
    }

    private function storeWithCredential(string $slug = 'acme'): ShopifyStore
    {
        $account = Account::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
        ]);

        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'name' => ucfirst($slug).' Store',
            'shop_domain' => $slug.'.myshopify.com',
            'shop_url' => 'https://'.$slug.'.myshopify.com',
            'status' => 'connected',
            'metadata' => ['currencyCode' => 'USD'],
        ]);

        $store->credential()->create([
            'account_id' => $account->id,
            'admin_api_access_token' => 'shpat_test_token',
        ]);

        return $store->fresh('credential', 'account');
    }
}
