<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['website_id', 'user_id', 'role', 'permissions', 'can_create_websites', 'is_primary'])]
class WebsiteTeamMember extends Model
{
    protected $casts = [
        'permissions' => 'array',
        'can_create_websites' => 'boolean',
        'is_primary' => 'boolean',
    ];

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeForWebsite($query, int $websiteId)
    {
        return $query->where('website_id', $websiteId);
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function hasPermission(string $permission): bool
    {
        $permissions = $this->permissions ?? [];

        return in_array($permission, $permissions, true) || in_array('*', $permissions, true);
    }
}
