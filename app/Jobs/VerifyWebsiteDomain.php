<?php

namespace App\Jobs;

use App\Models\Website;
use App\Services\WebsiteDomainService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyWebsiteDomain implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 90;

    public function __construct(public int $websiteId) {}

    public function uniqueId(): string
    {
        return (string) $this->websiteId;
    }

    public function handle(WebsiteDomainService $domains): void
    {
        $website = Website::query()->find($this->websiteId);
        if ($website) {
            $domains->checkBackgroundStatus($website);
        }
    }
}
