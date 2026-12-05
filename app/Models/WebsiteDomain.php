<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'website_id',
    'domain',
    'method',
    'dns_verification_status',
    'connection_status',
    'ssl_status',
    'cloudflare_zone_id',
    'cloudflare_nameservers',
    'is_primary',
    'domain_validated_at',
])]
class WebsiteDomain extends Model
{
    protected $casts = [
        'cloudflare_nameservers' => 'array',
        'is_primary' => 'boolean',
        'domain_validated_at' => 'datetime',
    ];

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }
}
