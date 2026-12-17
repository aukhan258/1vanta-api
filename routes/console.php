<?php

use App\Jobs\VerifyWebsiteDomain;
use App\Jobs\VerifyWebsiteDomains;
use App\Models\Website;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    Website::query()
        ->where(function ($query): void {
            $query->where(function ($query): void {
                $query->whereNotNull('pending_domain')
                    ->where('domain_connection_method', 'A_RECORD')
                    ->where('connection_status', 'pending_activation');
            })->orWhere(function ($query): void {
                $query->whereNotNull('domain')
                    ->whereIn('connection_status', ['active', 'connected'])
                    ->whereIn('ssl_status', ['ssl_pending', 'not_started']);
            });
        })
        ->pluck('id')
        ->each(static fn (int $websiteId) => VerifyWebsiteDomain::dispatch($websiteId));
})->name('verify-website-domains')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    Website::query()
        ->whereHas('domains', function ($query): void {
            $query->where(function ($query): void {
                $query->where('connection_status', 'pending_activation')
                    ->orWhere(function ($query): void {
                        $query->where('method', 'NAMESERVER')
                            ->where('connection_status', 'pending');
                    });
            })
                ->orWhere(function ($query): void {
                    $query->whereIn('connection_status', ['active', 'connected'])
                        ->whereIn('ssl_status', ['ssl_pending', 'not_started']);
                });
        })
        ->pluck('id')
        ->each(static fn (int $websiteId) => VerifyWebsiteDomains::dispatch($websiteId));
})->name('verify-website-domain-records')->everyMinute()->withoutOverlapping();

Schedule::command('posts:publish-scheduled')
    ->everyMinute()
    ->withoutOverlapping();
