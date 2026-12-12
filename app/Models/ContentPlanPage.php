<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentPlanPage extends Model
{
    use BelongsToAccount;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'supporting_keywords' => 'array',
            'metrics' => 'array',
            'serp_analysis' => 'array',
            'serp_analyzed_at' => 'datetime',
            'cpc' => 'float',
            'competition' => 'float',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(ShopifyStore::class, 'shopify_store_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(ContentResearchProject::class, 'content_research_project_id');
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(ContentKeywordCluster::class, 'content_keyword_cluster_id');
    }

    public function blogTopic(): BelongsTo
    {
        return $this->belongsTo(BlogTopic::class);
    }
}
