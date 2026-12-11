<?php

namespace App\Http\Controllers;

use App\Jobs\SyncShopifyCatalogResourceJob;
use App\Models\ActivityLog;
use App\Models\ShopifyStore;
use App\Models\ShopifyWebhookDelivery;
use App\Models\User;
use App\Services\Shopify\ShopifyBillingService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ShopifyWebhookController extends Controller
{
    public function handle(Request $request, ShopifyBillingService $billing): JsonResponse
    {
        $topic = strtolower(trim((string) $request->header('X-Shopify-Topic')));
        $shop = strtolower(trim((string) $request->header('X-Shopify-Shop-Domain')));
        $webhookId = trim((string) $request->header('X-Shopify-Webhook-Id'));

        abort_unless(in_array($topic, $this->supportedTopics(), true), 404);

        if (! Str::isUuid($webhookId)) {
            abort(400, 'Missing Shopify webhook ID.');
        }

        try {
            $delivery = ShopifyWebhookDelivery::query()->firstOrCreate([
                'webhook_id' => $webhookId,
            ], [
                'topic' => $topic,
                'shop_domain' => $shop,
                'payload_hash' => hash('sha256', $request->getContent()),
                'status' => 'processing',
            ]);
        } catch (QueryException $exception) {
            if ($this->isDuplicateDelivery($exception)) {
                return response()->json(['status' => 'already_processed']);
            }

            throw $exception;
        }

        if (! $delivery->wasRecentlyCreated) {
            if ($delivery->topic !== $topic || $delivery->shop_domain !== $shop || ! hash_equals($delivery->payload_hash, hash('sha256', $request->getContent()))) {
                abort(409, 'Webhook delivery identity does not match its original payload.');
            }

            if ($delivery->status === 'processed') {
                return response()->json(['status' => 'already_processed']);
            }

            if ($delivery->status === 'processing' && $delivery->updated_at?->greaterThan(now()->subMinutes(5))) {
                return response()->json(['status' => 'processing']);
            }

            $delivery->update([
                'status' => 'processing',
                'error_message' => null,
                'processed_at' => null,
            ]);
        }

        try {
            $payload = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $this->process($topic, $shop, is_array($payload) ? $payload : [], $billing);
            $delivery->update([
                'status' => 'processed',
                'processed_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $delivery->update([
                'status' => 'failed',
                'error_message' => Str::limit('Webhook processing failed ('.class_basename($exception).').', 2000),
                'processed_at' => null,
            ]);

            throw $exception;
        }

        return response()->json(['status' => 'processed']);
    }

    private function process(string $topic, string $shop, array $payload, ShopifyBillingService $billing): void
    {
        if (in_array($topic, ['customers/data_request', 'customers/redact'], true)) {
            // This app does not request or persist Shopify customer records.
            return;
        }

        $store = ShopifyStore::query()->where('shop_domain', $shop)->first();

        if (! $store) {
            return;
        }

        $payloadShop = strtolower(trim((string) ($payload['shop_domain'] ?? '')));

        if ($payloadShop !== '' && $payloadShop !== $shop) {
            abort(409, 'Webhook shop does not match its signed delivery context.');
        }

        if ($topic === 'app/uninstalled') {
            DB::transaction(function () use ($store, $billing): void {
                $billing->revokeStoreEntitlement($store);
                $store->credential()->delete();
                $store->update([
                    'status' => 'disconnected',
                    'validation_error' => 'Shopify app uninstalled.',
                    'metadata' => [
                        ...($store->metadata ?? []),
                        'uninstalled_at' => now()->toIso8601String(),
                    ],
                ]);
            });

            return;
        }

        if ($topic === 'app_subscriptions/update') {
            $subscription = $payload['app_subscription'] ?? null;

            if (! is_array($subscription)) {
                throw new \RuntimeException('Shopify sent an invalid subscription update payload.');
            }

            $billing->applySubscriptionUpdate($store, $subscription);

            return;
        }

        if (str_starts_with($topic, 'products/')) {
            SyncShopifyCatalogResourceJob::dispatch($store->id, 'products')->afterCommit();

            return;
        }

        if (str_starts_with($topic, 'collections/')) {
            SyncShopifyCatalogResourceJob::dispatch($store->id, 'collections')->afterCommit();

            return;
        }

        if ($topic === 'shop/redact') {
            DB::transaction(function () use ($store): void {
                $account = $store->account()->with('users:id')->first();
                $userIds = collect($account?->users->pluck('id')->all() ?? [])
                    ->push($account?->owner_id)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $store->delete();

                if ($account && ! $account->stores()->exists()) {
                    ActivityLog::query()->where('account_id', $account->id)->delete();
                    $account->delete();

                    User::query()
                        ->whereKey($userIds)
                        ->where('global_role', 'user')
                        ->whereDoesntHave('accounts')
                        ->delete();
                }
            });
        }
    }

    private function supportedTopics(): array
    {
        return [
            'app/uninstalled',
            'customers/data_request',
            'customers/redact',
            'shop/redact',
            'app_subscriptions/update',
            'products/create',
            'products/update',
            'products/delete',
            'collections/create',
            'collections/update',
            'collections/delete',
        ];
    }

    private function isDuplicateDelivery(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? ''), ['23000', '23505'], true);
    }
}
