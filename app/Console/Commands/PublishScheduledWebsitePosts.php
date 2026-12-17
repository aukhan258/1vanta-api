<?php

namespace App\Console\Commands;

use App\Models\WebsitePost;
use Illuminate\Console\Command;

class PublishScheduledWebsitePosts extends Command
{
    protected $signature = 'posts:publish-scheduled';

    protected $description = 'Publish website posts whose scheduled time has arrived.';

    public function handle(): int
    {
        $postIds = WebsitePost::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->orderBy('id')
            ->pluck('id');

        foreach ($postIds as $postId) {
            WebsitePost::query()
                ->whereKey($postId)
                ->where('status', 'scheduled')
                ->where('scheduled_at', '<=', now())
                ->update([
                    'status' => 'published',
                    'published_at' => now(),
                    'scheduled_at' => null,
                    'updated_at' => now(),
                ]);
        }

        $this->info("Published {$postIds->count()} scheduled post(s).");

        return self::SUCCESS;
    }
}
