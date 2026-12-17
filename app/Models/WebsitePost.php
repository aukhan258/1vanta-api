<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['website_id', 'author_id', 'title', 'slug', 'excerpt', 'content', 'layout', 'status', 'scheduled_at', 'published_at', 'featured_image', 'allow_comments', 'seo_title', 'meta_description'])]
class WebsitePost extends Model
{
    protected function casts(): array
    {
        return [
            'content' => 'array',
            'layout' => 'array',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
            'allow_comments' => 'boolean',
        ];
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function terms(): BelongsToMany
    {
        return $this->belongsToMany(WebsitePostTerm::class, 'website_post_term', 'post_id', 'term_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(WebsitePostRevision::class, 'post_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(WebsitePostComment::class, 'post_id');
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published')
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }
}
