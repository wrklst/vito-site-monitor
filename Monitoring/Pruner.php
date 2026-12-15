<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;

/**
 * Deletes history that is older than it is kept. Single checks go after days; the changes of state, which are
 * few and tell the story of a site, stay longer.
 */
class Pruner
{
    /**
     * @return array{checks: int, events: int}
     */
    public function run(): array
    {
        return [
            'checks' => (int) Check::query()->where('checked_at', '<', now()->subDays(Settings::keepChecksDays()))->delete(),
            'events' => (int) Event::query()->where('created_at', '<', now()->subDays(Settings::keepEventsDays()))->delete(),
        ];
    }
}
