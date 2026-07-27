<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Models\Concerns\SanitizesHtml;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExistingShopifyBlog extends Model
{
    use BelongsToAccount;
    use SanitizesHtml;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'payload' => 'array',
            'published_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    protected function body(): Attribute
    {
        return $this->sanitizedHtmlAttribute();
    }

    protected function excerpt(): Attribute
    {
        return $this->sanitizedHtmlAttribute();
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(ShopifyStore::class, 'shopify_store_id');
    }
}
