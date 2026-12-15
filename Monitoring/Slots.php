<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * The limit on how many checks run at the same time, however many queue workers there are: a check needs one of
 * a fixed number of places.
 */
class Slots
{
    /**
     * A place, or null when all are taken. Release it when the check is done.
     */
    public function take(): ?Lock
    {
        for ($slot = 1; $slot <= Settings::parallelChecks(); $slot++) {
            // A place whose check died is free again after the longest time a check can take.
            $lock = Cache::lock("site-monitor:slot:{$slot}", 4 * Settings::timeout() + 30);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
