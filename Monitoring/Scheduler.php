<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Jobs\CheckSiteJob;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;

/**
 * Keeps the list of monitored sites the same as Vito's list of sites, and puts the checks that are due in the queue.
 */
class Scheduler
{
    /**
     * Every site of Vito is monitored without anybody setting it up; a site Vito no longer has is forgotten.
     */
    public function sync(): void
    {
        $sites = Site::query()->toBase()->get(['id', 'server_id', 'domain'])->keyBy('id');
        $monitors = Monitor::query()->get()->keyBy('site_id');

        foreach ($sites as $id => $site) {
            $monitor = $monitors->get($id);

            if ($monitor === null) {
                $monitor = new Monitor(['site_id' => (int) $id, 'server_id' => (int) $site->server_id, 'domain' => (string) $site->domain]);
                $monitor->next_check_at = $monitor->nextRegularCheck();
                $monitor->save();
            } elseif ($monitor->domain !== $site->domain || $monitor->server_id !== (int) $site->server_id) {
                // A site that moved or was renamed is another thing to ask for: what was known of it is not known
                // of this.
                $monitor->update([
                    'domain' => (string) $site->domain, 'server_id' => (int) $site->server_id, 'status' => Monitor::UNKNOWN, 'consecutive_failures' => 0,
                    'failing_since' => null, 'alerted_at' => null, 'reminded_at' => null, 'certificate_expires_at' => null, 'next_check_at' => now(),
                ]);
            }
        }

        $gone = $monitors->keys()->diff($sites->keys());

        if ($gone->isNotEmpty()) {
            Monitor::query()->whereIn('site_id', $gone->all())->delete();
        }
    }

    /**
     * Put the checks in the queue that are due within the next minute, each at its own second.
     *
     * @return int how many
     */
    public function dispatchDue(): int
    {
        $now = now();
        // A check that was queued and never ran (the queue was emptied, a worker died) is queued again after a while.
        $lost = $now->copy()->subSeconds(max(600, 2 * Settings::intervalSeconds()));
        $count = 0;

        $due = Monitor::query()
            ->where('paused', false)
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<', $now->copy()->addSeconds(60)))
            ->where(fn ($query) => $query->whereNull('queued_at')->orWhere('queued_at', '<', $lost))
            ->whereIn('site_id', Site::query()->where('status', SiteStatus::READY)->select('id'))
            ->orderBy('next_check_at')
            ->get();

        foreach ($due as $monitor) {
            $delay = $monitor->next_check_at === null ? 0 : max(0, (int) ceil($now->diffInSeconds($monitor->next_check_at, false)));
            // Written before the job is queued: with a queue that works at once the job is done before this line ends.
            $monitor->update(['queued_at' => $now]);
            CheckSiteJob::dispatch($monitor->id)->delay($delay);
            $count++;
        }

        return $count;
    }

    /**
     * "Check now".
     */
    public function checkNow(Monitor $monitor): void
    {
        if ($monitor->paused) {
            throw new Refused("{$monitor->domain} is paused. Resume it to have it checked.");
        }

        $monitor->update(['check_requested_at' => now()]);
        CheckSiteJob::dispatch($monitor->id, true);
    }
}
