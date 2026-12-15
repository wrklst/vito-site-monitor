<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Console;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use Illuminate\Console\Command;

class TickCommand extends Command
{
    protected $signature = 'site-monitor:tick';

    protected $description = 'Look after the checks of the sites: tell what went down or came back, and queue the checks that are due';

    public function handle(Scheduler $scheduler, Alerter $alerter): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $scheduler->sync();
        // Before the checks are queued: where a site went down, the other sites of its server are made due now.
        $sent = $alerter->run();
        $queued = $scheduler->dispatchDue();

        $this->line("Queued {$queued} checks, sent {$sent} messages.");

        return self::SUCCESS;
    }
}
