<?php

namespace App\Services\Shopify;

use App\Models\Account;
use App\Models\Plan;
use App\Models\ShopifyStore;
use App\Models\Subscription;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ShopifyBillingService
{
    public function __construct(
        private readonly ShopifyService $shopify,
    ) {}

    public function createSubscription(ShopifyStore $store, Plan $plan, string $returnUrl, int $trialDays = 0, ?bool $test = null): array
    {
        if ((float) $plan->monthly_price <= 0) {
            throw new RuntimeException('Free plans do not require a Shopify subscription.');
        }

        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
mutation CreateSubscription(
  $name: String!,
  $lineItems: [AppSubscriptionLineItemInput!]!,
  $returnUrl: URL!,
  $replacementBehavior: AppSubscriptionReplacementBehavior,
  $test: Boolean,
  $trialDays: Int
) {
  appSubscriptionCreate(
    name: $name,
    lineItems: $lineItems,
    returnUrl: $returnUrl,
    replacementBehavior: $replacementBehavior,
    test: $test,
    trialDays: $trialDays
  ) {
    appSubscription {
      id
      name
      status
      test
      trialDays
      returnUrl
      createdAt
      currentPeriodEnd
      lineItems {
        id
      }
    }
    confirmationUrl
    userErrors {
      field
      message
    }
  }
}
GRAPHQL, [
            'name' => $plan->name,
            'lineItems' => [[
                'plan' => [
                    'appRecurringPricingDetails' => [
                        'price' => [
                            'amount' => (float) $plan->monthly_price,
                            'currencyCode' => 'USD',
                        ],
                        'interval' => 'EVERY_30_DAYS',
                    ],
                ],
            ]],
            'returnUrl' => $returnUrl,
            'replacementBehavior' => 'STANDARD',
            'test' => $test ?? (bool) config('services.shopify.billing_test_mode', false),
            'trialDays' => max(0, $trialDays),
        ]);

        $payload = Arr::get($data, 'appSubscriptionCreate', []);
        $this->throwUserErrors(Arr::get($payload, 'userErrors', []));

        return $payload;
    }

    public function cancelSubscription(ShopifyStore $store, string $subscriptionId, bool $prorate = false): array
    {
        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
mutation CancelSubscription($id: ID!, $prorate: Boolean) {
  appSubscriptionCancel(id: $id, prorate: $prorate) {
    appSubscription {
      id
      name
      status
      currentPeriodEnd
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL, [
            'id' => $subscriptionId,
            'prorate' => $prorate,
        ]);

        $payload = Arr::get($data, 'appSubscriptionCancel', []);
        $this->throwUserErrors(Arr::get($payload, 'userErrors', []));

        return $payload;
    }

    public function currentSubscription(ShopifyStore $store): ?array
    {
        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
{
  currentAppInstallation {
    activeSubscriptions {
      id
      name
      status
      test
      trialDays
      createdAt
      currentPeriodEnd
      returnUrl
      lineItems {
        id
        plan {
          pricingDetails {
            ... on AppRecurringPricing {
              price {
                amount
                currencyCode
              }
            }
          }
        }
      }
    }
  }
}
GRAPHQL);

        return Arr::first(Arr::get($data, 'currentAppInstallation.activeSubscriptions', []));
    }

    public function syncAccountSubscription(Account $account, ShopifyStore $store): ?Subscription
    {
        if ((int) $store->account_id !== (int) $account->id) {
            throw new RuntimeException('The Shopify billing store does not belong to this account.');
        }

        $remote = $this->currentSubscription($store);

        if (! $remote) {
            $this->markAccountAsFree($account);
            $this->markLocalSubscriptionsInactive($account);

            return null;
        }

        return DB::transaction(function () use ($account, $store, $remote): Subscription {
            $local = $this->resolveBoundSubscription($account, $store, $remote);
            $plan = $local?->plan;

            if (! $plan) {
                throw new RuntimeException('Shopify returned a subscription that is not bound to this store billing request. Start the plan change again.');
            }

            $currentPeriodEnd = filled($remote['currentPeriodEnd'] ?? null) ? Carbon::parse($remote['currentPeriodEnd']) : null;
            $createdAt = filled($remote['createdAt'] ?? null) ? Carbon::parse($remote['createdAt']) : now();
            $trialDays = (int) ($remote['trialDays'] ?? 0);

            $status = $this->normalizeStatus($remote['status'] ?? 'ACTIVE', $createdAt, $trialDays);

            if (! in_array($status, [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING], true)) {
                $local->update([
                    'status' => $status,
                    'cancelled_at' => in_array($status, [Subscription::STATUS_CANCELLED, Subscription::STATUS_EXPIRED], true) ? now() : null,
                    'metadata' => [
                        ...($local->metadata ?? []),
                        'remote' => $remote,
                        'verified_at' => now()->toIso8601String(),
                    ],
                ]);
                $this->markAccountAsFree($account);

                return $local->fresh(['plan', 'store']);
            }

            $remoteAmount = Arr::get($remote, 'lineItems.0.plan.pricingDetails.price.amount');
            $remoteCurrency = Arr::get($remote, 'lineItems.0.plan.pricingDetails.price.currencyCode');

            $subscription = Subscription::query()->updateOrCreate(
                [
                    'account_id' => $account->id,
                    'shopify_store_id' => $store->id,
                    'external_id' => $remote['id'],
                ],
                [
                    'plan_id' => $plan->id,
                    'provider' => 'shopify',
                    'provider_plan_handle' => $plan->shopify_billing_plan_handle ?: $plan->key,
                    'provider_line_item_id' => Arr::get($remote, 'lineItems.0.id'),
                    'status' => $status,
                    'amount' => $remoteAmount ?? $plan->monthly_price,
                    'currency' => strtoupper((string) ($remoteCurrency ?? 'USD')),
                    'is_test' => (bool) ($remote['test'] ?? false),
                    'confirmation_url' => null,
                    'return_url' => $remote['returnUrl'] ?? null,
                    'trial_days' => $trialDays,
                    'trial_ends_at' => $trialDays > 0 ? $createdAt->copy()->addDays($trialDays) : null,
                    'current_period_starts_at' => $createdAt,
                    'current_period_ends_at' => $currentPeriodEnd,
                    'cancelled_at' => null,
                    'metadata' => [
                        'remote' => $remote,
                        'verified_at' => now()->toIso8601String(),
                    ],
                ]
            );

            Subscription::query()
                ->where('account_id', $account->id)
                ->where('id', '!=', $subscription->id)
                ->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING, Subscription::STATUS_PENDING])
                ->update([
                    'status' => Subscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ]);

            $account->forceFill([
                'plan_key' => $plan->key,
                'settings' => $this->withoutAdminPlanOverride($account),
                'monthly_credit_allowance' => (int) ($plan->monthly_credit_allowance ?? $account->monthly_credit_allowance),
                'credit_balance' => max((int) $account->credit_balance, (int) ($plan->monthly_credit_allowance ?? 0)),
                'credits_reset_at' => now(),
                'credits_expire_at' => $plan->credit_expires_after_days ? now()->addDays((int) $plan->credit_expires_after_days) : null,
            ])->save();

            return $subscription->fresh(['plan', 'store']);
        });
    }

    public function activateFreePlan(Account $account): void
    {
        $plan = Plan::query()->where('key', 'free')->first();

        if (! $plan) {
            throw new RuntimeException('The free plan is not configured.');
        }

        DB::transaction(function () use ($account, $plan): void {
            $this->markLocalSubscriptionsInactive($account);
            $account->forceFill(['settings' => $this->withoutAdminPlanOverride($account)])->save();
            $this->markAccountAsFree($account, $plan);
        });
    }

    private function resolveBoundSubscription(Account $account, ShopifyStore $store, array $remote): ?Subscription
    {
        $remoteId = (string) ($remote['id'] ?? '');
        $remoteLineItemId = (string) Arr::get($remote, 'lineItems.0.id', '');

        if ($remoteId === '' || $remoteLineItemId === '') {
            return null;
        }

        $local = Subscription::query()
            ->where('account_id', $account->id)
            ->where('shopify_store_id', $store->id)
            ->where('provider', 'shopify')
            ->where('external_id', $remoteId)
            ->where('provider_line_item_id', $remoteLineItemId)
            ->with('plan')
            ->latest('id')
            ->first();

        if (! $local?->plan || ! $this->remoteMatchesPlan($remote, $local->plan)) {
            return null;
        }

        if ($local->status === Subscription::STATUS_PENDING) {
            if ($local->created_at?->lt(now()->subMinutes(15))) {
                return null;
            }

            $latestPendingId = Subscription::query()
                ->where('account_id', $account->id)
                ->where('shopify_store_id', $store->id)
                ->where('provider', 'shopify')
                ->where('status', Subscription::STATUS_PENDING)
                ->latest('id')
                ->value('id');

            if ((int) $latestPendingId !== (int) $local->id) {
                return null;
            }
        }

        $collision = Subscription::query()
            ->where('provider', 'shopify')
            ->where(function ($query) use ($remoteId, $remoteLineItemId): void {
                $query->where('external_id', $remoteId)
                    ->orWhere('provider_line_item_id', $remoteLineItemId);
            })
            ->where(function ($query) use ($account, $store): void {
                $query->where('account_id', '!=', $account->id)
                    ->orWhere('shopify_store_id', '!=', $store->id);
            })
            ->exists();

        if ($collision) {
            return null;
        }

        return $local;
    }

    public function applySubscriptionUpdate(ShopifyStore $store, array $payload): ?Subscription
    {
        $remoteId = (string) ($payload['admin_graphql_api_id'] ?? '');
        $status = $this->normalizeWebhookStatus((string) ($payload['status'] ?? ''));

        if ($remoteId === '' || $status === null) {
            throw new RuntimeException('Shopify sent an incomplete subscription update.');
        }

        $subscription = Subscription::query()
            ->where('account_id', $store->account_id)
            ->where('shopify_store_id', $store->id)
            ->where('provider', 'shopify')
            ->where('external_id', $remoteId)
            ->with('plan')
            ->first();

        if (! $subscription) {
            throw new RuntimeException('The Shopify subscription update did not match this store.');
        }

        if (in_array($status, [Subscription::STATUS_CANCELLED, Subscription::STATUS_EXPIRED], true)) {
            DB::transaction(function () use ($store, $subscription, $status, $payload): void {
                $subscription->update([
                    'status' => $status,
                    'cancelled_at' => now(),
                    'metadata' => [
                        ...($subscription->metadata ?? []),
                        'webhook' => $payload,
                        'verified_at' => now()->toIso8601String(),
                    ],
                ]);
                $this->markAccountAsFree($store->account);
            });

            return $subscription->fresh(['plan', 'store']);
        }

        return $this->syncAccountSubscription($store->account, $store);
    }

    public function revokeStoreEntitlement(ShopifyStore $store): void
    {
        DB::transaction(function () use ($store): void {
            Subscription::query()
                ->where('account_id', $store->account_id)
                ->where('shopify_store_id', $store->id)
                ->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING, Subscription::STATUS_PENDING])
                ->update([
                    'status' => Subscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ]);

            $this->markAccountAsFree($store->account);
        });
    }

    private function normalizeWebhookStatus(string $status): ?string
    {
        return match (strtolower($status)) {
            'active' => Subscription::STATUS_ACTIVE,
            'cancelled', 'canceled', 'declined', 'frozen' => Subscription::STATUS_CANCELLED,
            'expired' => Subscription::STATUS_EXPIRED,
            'pending' => Subscription::STATUS_PENDING,
            default => null,
        };
    }

    public function hasVerifiedEntitlement(Account $account, Plan $plan): bool
    {
        if ((float) $plan->monthly_price <= 0 || blank($plan->shopify_billing_plan_handle)) {
            return true;
        }

        $subscription = Subscription::query()
            ->where('account_id', $account->id)
            ->where('plan_id', $plan->id)
            ->where('provider', 'shopify')
            ->where(function ($query): void {
                $query->where('status', Subscription::STATUS_ACTIVE)
                    ->orWhere(function ($query): void {
                        $query->where('status', Subscription::STATUS_TRIALING)
                            ->where('trial_ends_at', '>', now());
                    });
            })
            ->latest('id')
            ->first();

        $verifiedAt = data_get($subscription?->metadata, 'verified_at');
        $verificationFailedAt = data_get($subscription?->metadata, 'verification_failed_at');

        if (blank($verifiedAt)) {
            return false;
        }

        $verifiedAt = Carbon::parse($verifiedAt);

        if (filled($verificationFailedAt) && Carbon::parse($verificationFailedAt)->greaterThanOrEqualTo($verifiedAt)) {
            return false;
        }

        return $verifiedAt->greaterThanOrEqualTo(now()->subDay());
    }

    public function markEntitlementVerificationFailed(Account $account, ShopifyStore $store): void
    {
        if ((int) $store->account_id !== (int) $account->id) {
            return;
        }

        Subscription::query()
            ->where('account_id', $account->id)
            ->where('shopify_store_id', $store->id)
            ->where('provider', 'shopify')
            ->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING])
            ->get()
            ->each(function (Subscription $subscription): void {
                $subscription->update([
                    'metadata' => [
                        ...($subscription->metadata ?? []),
                        'verification_failed_at' => now()->toIso8601String(),
                    ],
                ]);
            });
    }

    private function remoteMatchesPlan(array $remote, Plan $plan): bool
    {
        $remoteName = $this->normalizePlanName((string) ($remote['name'] ?? ''));
        $knownNames = array_filter([
            $this->normalizePlanName((string) $plan->name),
            $this->normalizePlanName((string) $plan->key),
            $this->normalizePlanName((string) $plan->shopify_billing_plan_handle),
        ]);

        if ($remoteName === '' || ! in_array($remoteName, $knownNames, true)) {
            return false;
        }

        $remoteAmount = Arr::get($remote, 'lineItems.0.plan.pricingDetails.price.amount');

        if ($remoteAmount === null || round((float) $remoteAmount, 2) !== round((float) $plan->monthly_price, 2)) {
            return false;
        }

        $remoteCurrency = Arr::get($remote, 'lineItems.0.plan.pricingDetails.price.currencyCode');

        if ($remoteCurrency === null || strtoupper((string) $remoteCurrency) !== 'USD') {
            return false;
        }

        return true;
    }

    private function normalizePlanName(string $value): string
    {
        return str($value)
            ->lower()
            ->replace(['_', '-'], ' ')
            ->squish()
            ->toString();
    }

    private function normalizeStatus(string $status, Carbon $createdAt, int $trialDays): string
    {
        $normalized = strtolower($status);

        if ($normalized === 'active' && $trialDays > 0 && $createdAt->copy()->addDays($trialDays)->isFuture()) {
            return Subscription::STATUS_TRIALING;
        }

        return match ($normalized) {
            'active' => Subscription::STATUS_ACTIVE,
            'cancelled', 'canceled' => Subscription::STATUS_CANCELLED,
            'expired' => Subscription::STATUS_EXPIRED,
            default => $normalized,
        };
    }

    private function markLocalSubscriptionsInactive(Account $account): void
    {
        Subscription::query()
            ->where('account_id', $account->id)
            ->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING, Subscription::STATUS_PENDING])
            ->update([
                'status' => Subscription::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);
    }

    private function markAccountAsFree(Account $account, ?Plan $freePlan = null): void
    {
        if (filled(data_get($account->settings, 'admin_plan_override.plan_key'))
            && data_get($account->settings, 'admin_plan_override.plan_key') === $account->plan_key) {
            return;
        }

        $freePlan ??= Plan::query()->where('key', 'free')->first();

        if (! $freePlan) {
            return;
        }

        $account->forceFill([
            'plan_key' => $freePlan->key,
            'monthly_credit_allowance' => (int) ($freePlan->monthly_credit_allowance ?? $account->monthly_credit_allowance),
            'credit_balance' => max((int) $account->credit_balance, (int) ($freePlan->monthly_credit_allowance ?? 0)),
            'credits_reset_at' => now(),
            'credits_expire_at' => $freePlan->credit_expires_after_days ? now()->addDays((int) $freePlan->credit_expires_after_days) : null,
        ])->save();
    }

    private function withoutAdminPlanOverride(Account $account): ?array
    {
        $settings = $account->settings ?? [];
        unset($settings['admin_plan_override']);

        return $settings ?: null;
    }

    private function throwUserErrors(array $errors): void
    {
        $message = Arr::first(array_filter(array_map(
            fn (array $error) => $error['message'] ?? null,
            $errors
        )));

        if ($message) {
            throw new RuntimeException($message);
        }
    }
}
