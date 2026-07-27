<?php

namespace App\Jobs;

use App\Jobs\Concerns\HasAiQueueDefaults;
use App\Models\BlogTopic;
use App\Models\User;
use App\Services\BlogGenerationService;
use App\Services\CommercialAccessService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class GenerateBlogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use HasAiQueueDefaults;

    public function __construct(public int $topicId, public ?int $userId = null)
    {
        $this->onQueue('ai');
    }

    public function handle(BlogGenerationService $blogs, CommercialAccessService $access): void
    {
        $topic = BlogTopic::query()->findOrFail($this->topicId);
        $user = $this->userId ? User::query()->findOrFail($this->userId) : null;

        if ($user) {
            $access->authorize($user, $topic, 'blogs.edit', 'blogs', true);
        }

        $blog = $blogs->generateFromTopic(
            $topic,
            $user,
        );

        if ($blog->generation_status === 'failed') {
            throw new \RuntimeException($blog->failure_message ?: 'Blog generation failed.');
        }
    }
}
