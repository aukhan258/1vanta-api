<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['website_id', 'title', 'slug', 'path', 'content', 'status', 'sort_order', 'seo_title', 'meta_description', 'primary_keyword', 'secondary_keywords', 'featured_image'])]
class WebsitePage extends Model
{
    protected $casts = [
        'sort_order' => 'integer',
        'secondary_keywords' => 'array',
    ];

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function scopeByPath($query, string $path)
    {
        return $query->where('path', $path);
    }
}
