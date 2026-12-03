<?php

namespace App\Providers;

use App\Models\Website;
use App\Models\WebsitePage;
use App\Models\WebsiteTeamMember;
use App\Policies\WebsitePagePolicy;
use App\Policies\WebsitePolicy;
use App\Policies\WebsiteTeamMemberPolicy;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register policies for tenant-isolated authorization
        \Gate::policy(Website::class, WebsitePolicy::class);
        \Gate::policy(WebsitePage::class, WebsitePagePolicy::class);
        \Gate::policy(WebsiteTeamMember::class, WebsiteTeamMemberPolicy::class);
    }
}
