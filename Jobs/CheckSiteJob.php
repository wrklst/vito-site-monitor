<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Jobs;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Checker;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Slots;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class CheckSiteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Waiting for a free place puts the job back in the queue; that is not a failed attempt. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 120;

    public function __construct(public readonly int $monitorId, public readonly bool $manual = false)
    {
        $this->onQueue(Settings::queue());
    }

    public function handle(Checker $checker, Slots $slots): void
    {
        app(SchemaManager::class)->ensureInstalled();

        $slot = $slots->take();

        if ($slot === null) {
            $this->release(3);

            return;
        }

        try {
            // Where the site is being checked already, this check is not needed: the other one answers the question.
            $checker->check($this->monitorId, $this->manual);
        } finally {
            $slot->release();
        }
    }

    /**
     * A check that could not start within one interval is dropped: the next round asks again, and a queue that
     * is behind must not fill up with checks of the past.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(Settings::intervalSeconds());
    }

    public function failed(): void
    {
        Monitor::query()->whereKey($this->monitorId)->update(['queued_at' => null, 'check_requested_at' => null]);
    }
}
