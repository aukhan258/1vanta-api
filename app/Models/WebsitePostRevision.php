<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['post_id', 'user_id', 'snapshot'])]
class WebsitePostRevision extends Model
{
    protected function casts(): array
    {
        return ['snapshot' => 'array'];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(WebsitePost::class, 'post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
