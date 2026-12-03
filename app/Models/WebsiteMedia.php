<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['website_id', 'uploaded_by_id', 'path', 'original_name', 'title', 'alt_text', 'description', 'mime_type', 'size'])]
class WebsiteMedia extends Model
{
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }
}
