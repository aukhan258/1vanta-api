<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['admin_id', 'name', 'domain', 'primary_domain', 'pending_domain', 'validated_domain', 'domain_validated_at', 'domain_connection_method', 'cloudflare_zone_id', 'cloudflare_nameservers', 'dns_verification_status', 'connection_status', 'ssl_status', 'url', 'category', 'description', 'logo', 'favicon', 'status', 'language', 'timezone', 'settings', 'creation_status', 'creation_started_at', 'creation_ends_at', 'google_analytics_property_id'])]
class Website extends Model
{
    protected $casts = [
        'settings' => 'array',
        'cloudflare_nameservers' => 'array',
        'domain_validated_at' => 'datetime',
        'creation_started_at' => 'datetime',
        'creation_ends_at' => 'datetime',
    ];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function pages(): HasMany
    {
        return $this->hasMany(WebsitePage::class);
    }

    public function posts(): HasMany
    {
        return $this->hasMany(WebsitePost::class);
    }

    public function postTerms(): HasMany
    {
        return $this->hasMany(WebsitePostTerm::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(WebsiteMedia::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(WebsiteDomain::class);
    }

    public function primaryDomainRecord(): HasOne
    {
        return $this->hasOne(WebsiteDomain::class)->where('is_primary', true);
    }

    public function teamMembers(): HasMany
    {
        return $this->hasMany(WebsiteTeamMember::class);
    }

    public function searchConsoleConnection(): HasOne
    {
        return $this->hasOne(WebsiteSearchConsoleConnection::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'website_team_members')
            ->withPivot('role', 'permissions', 'can_create_websites', 'is_primary')
            ->withTimestamps();
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeByDomain($query, string $domain)
    {
        $rootDomain = str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;

        return $query->where(function ($query) use ($domain, $rootDomain) {
            $query->where('domain', $domain)
                ->orWhere('domain', $rootDomain)
                ->orWhere('domain', 'www.'.$rootDomain)
                ->orWhere('url', 'like', "%{$domain}%");
        });
    }
}
