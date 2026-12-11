<?php

namespace App\Jobs;

use App\Jobs\Concerns\HasShopifyQueueDefaults;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifySyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncShopifyCatalogResourceJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use HasShopifyQueueDefaults;

    public int $uniqueFor = 60;

    public function __construct(public int $storeId, public string $resource)
    {
        $this->onQueue('shopify');
    }

    public function handle(ShopifySyncService $sync): void
    {
        $store = ShopifyStore::query()->with('credential')->find($this->storeId);

        if (! $store || $store->status !== 'connected') {
            return;
        }

        match ($this->resource) {
            'products' => $sync->syncProducts($store),
            'collections' => $sync->syncCollections($store),
            default => null,
        };

        $store->forceFill(['last_synced_at' => now()])->save();
    }

    public function uniqueId(): string
    {
        return $this->storeId.':'.$this->resource;
    }
}
