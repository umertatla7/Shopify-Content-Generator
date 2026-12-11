<?php

namespace App\Services\Shopify;

use App\Models\ShopifyStore;
use Illuminate\Support\Arr;
use RuntimeException;

class ShopifyWebhookRegistrar
{
    private const TOPICS = [
        'APP_UNINSTALLED',
        'APP_SUBSCRIPTIONS_UPDATE',
        'PRODUCTS_CREATE',
        'PRODUCTS_UPDATE',
        'PRODUCTS_DELETE',
        'COLLECTIONS_CREATE',
        'COLLECTIONS_UPDATE',
        'COLLECTIONS_DELETE',
    ];

    public function __construct(private readonly ShopifyService $shopify) {}

    public function register(ShopifyStore $store): void
    {
        $uri = $this->webhookUri();
        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
query GrowShopHighWebhookSubscriptions {
  webhookSubscriptions(first: 100) {
    nodes { id topic uri }
  }
}
GRAPHQL);

        $subscriptions = collect(Arr::get($data, 'webhookSubscriptions.nodes', []));

        foreach (self::TOPICS as $topic) {
            $topicSubscriptions = $subscriptions->where('topic', $topic);

            if ($topicSubscriptions->contains(fn (array $subscription): bool => ($subscription['uri'] ?? null) === $uri)) {
                continue;
            }

            $existing = $topicSubscriptions->first();

            if (is_array($existing) && filled($existing['id'] ?? null)) {
                $this->update($store, (string) $existing['id'], $uri, $topic);

                continue;
            }

            $this->create($store, $topic, $uri);
        }
    }

    private function create(ShopifyStore $store, string $topic, string $uri): void
    {
        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
mutation CreateGrowShopHighWebhook($topic: WebhookSubscriptionTopic!, $webhookSubscription: WebhookSubscriptionInput!) {
  webhookSubscriptionCreate(topic: $topic, webhookSubscription: $webhookSubscription) {
    webhookSubscription { id topic uri }
    userErrors { field message }
  }
}
GRAPHQL, [
            'topic' => $topic,
            'webhookSubscription' => ['uri' => $uri],
        ]);

        $this->assertSucceeded($data, 'webhookSubscriptionCreate', $topic);
    }

    private function update(ShopifyStore $store, string $id, string $uri, string $topic): void
    {
        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
mutation UpdateGrowShopHighWebhook($id: ID!, $webhookSubscription: WebhookSubscriptionInput!) {
  webhookSubscriptionUpdate(id: $id, webhookSubscription: $webhookSubscription) {
    webhookSubscription { id topic uri }
    userErrors { field message }
  }
}
GRAPHQL, [
            'id' => $id,
            'webhookSubscription' => ['uri' => $uri],
        ]);

        $this->assertSucceeded($data, 'webhookSubscriptionUpdate', $topic);
    }

    private function webhookUri(): string
    {
        $uri = rtrim((string) config('services.shopify.public_app_url'), '/').'/api/webhooks/shopify';

        if (! str_starts_with($uri, 'https://')) {
            throw new RuntimeException('Shopify webhook registration requires an HTTPS public app URL.');
        }

        return $uri;
    }

    private function assertSucceeded(array $data, string $mutation, string $topic): void
    {
        $errors = Arr::get($data, $mutation.'.userErrors', []);

        if ($errors !== []) {
            $message = collect($errors)->pluck('message')->filter()->implode('; ');

            throw new RuntimeException("Shopify could not register the {$topic} webhook: ".($message ?: 'unknown validation error'));
        }

        if (! filled(Arr::get($data, $mutation.'.webhookSubscription.id'))) {
            throw new RuntimeException("Shopify did not confirm the {$topic} webhook registration.");
        }
    }
}
