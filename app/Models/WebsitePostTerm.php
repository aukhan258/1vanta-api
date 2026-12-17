<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['website_id', 'kind', 'name', 'slug'])]
class WebsitePostTerm extends Model
{
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(WebsitePost::class, 'website_post_term', 'term_id', 'post_id');
    }
}
