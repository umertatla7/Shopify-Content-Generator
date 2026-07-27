<?php

namespace App\Jobs;

use App\Jobs\Concerns\HasAiQueueDefaults;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\StoreAnalysisService;
use App\Services\CommercialAccessService;
use App\Services\PlanLimitService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AnalyzeStoreJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use HasAiQueueDefaults;

    public function __construct(public int $storeId, public ?int $userId = null)
    {
        $this->onQueue('ai');
    }

    public function handle(StoreAnalysisService $analysis, CommercialAccessService $access, PlanLimitService $limits): void
    {
        $store = ShopifyStore::query()->findOrFail($this->storeId);
        $user = $this->userId ? User::query()->findOrFail($this->userId) : null;

        if ($user) {
            $account = $access->authorize($user, $store, 'analysis.run', 'store_audit', true);
            $limits->ensureWithinLimit($account, 'seo_reports');
        }

        $analysis->analyze($store, $user);
    }
}
