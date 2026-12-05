<?php

namespace App\Jobs;

use App\Models\Website;
use App\Services\WebsiteDomainsService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyWebsiteDomains implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 90;

    public function __construct(public int $websiteId) {}

    public function uniqueId(): string
    {
        return 'domains-'.$this->websiteId;
    }

    public function handle(WebsiteDomainsService $domains): void
    {
        $website = Website::query()->find($this->websiteId);
        if ($website) {
            $domains->checkBackgroundStatus($website);
        }
    }
}
