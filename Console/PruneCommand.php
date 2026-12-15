<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Console;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Pruner;
use Illuminate\Console\Command;

class PruneCommand extends Command
{
    protected $signature = 'site-monitor:prune';

    protected $description = 'Delete checks and state changes of sites that are older than they are kept';

    public function handle(Pruner $pruner): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $deleted = $pruner->run();

        $this->info("Deleted {$deleted['checks']} checks and {$deleted['events']} state changes.");

        return self::SUCCESS;
    }
}
