<?php

namespace App\Console\Commands;

use App\Services\Verification\InstagramPostMonitor;
use Illuminate\Console\Command;

/**
 * Every 6 hours (IG_MONITOR_EVERY_HOURS): re-read each Instagram task post
 * still inside its task duration, and notify the contributor, the business
 * and Admin / Super Admin when it was edited, deleted or restored.
 */
class MonitorInstagramPosts extends Command
{
    protected $signature = 'instagram:monitor-posts {--limit=500 : Most posts to check in one run}';

    protected $description = 'Re-check Instagram task posts during the task duration and notify on edits / deletions.';

    public function handle(InstagramPostMonitor $monitor): int
    {
        $stats = $monitor->run(max(1, (int) $this->option('limit')));

        $this->info(sprintf(
            'Checked %d post(s): %d live, %d edited, %d deleted, %d restored, %d unreachable.',
            $stats['checked'], $stats['live'], $stats['edited'], $stats['deleted'], $stats['restored'], $stats['unreachable']
        ));

        return self::SUCCESS;
    }
}
