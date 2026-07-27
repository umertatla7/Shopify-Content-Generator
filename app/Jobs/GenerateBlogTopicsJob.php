<?php

namespace App\Jobs;

use App\Jobs\Concerns\HasAiQueueDefaults;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\BlogTopicService;
use App\Services\CommercialAccessService;
use App\Services\CreditService;
use App\Services\PlanLimitService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class GenerateBlogTopicsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use HasAiQueueDefaults;

    public function __construct(public int $storeId, public array $options = [], public ?int $userId = null)
    {
        $this->onQueue('ai');
    }

    public function handle(BlogTopicService $topics, CommercialAccessService $access, PlanLimitService $limits, CreditService $credits): void
    {
        $store = ShopifyStore::query()->findOrFail($this->storeId);
        $user = $this->userId ? User::query()->findOrFail($this->userId) : null;

        if ($user) {
            $account = $access->authorize($user, $store, 'topics.manage', 'topics', true);
            $count = max(1, min(25, (int) ($this->options['count'] ?? 5)));
            $limits->ensureWithinLimit($account, 'topics', $count);
            $credits->ensure($account, $credits->topicGenerationCost($count), 'topic generation');
        }

        $topics->generate($store, $this->options, $user);
    }
}
