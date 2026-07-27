<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Models\Concerns\SanitizesHtml;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BlogRevision extends Model
{
    use BelongsToAccount;
    use SanitizesHtml;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'faq' => 'array',
            'internal_links' => 'array',
            'product_links' => 'array',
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

    public function blog(): BelongsTo
    {
        return $this->belongsTo(Blog::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
