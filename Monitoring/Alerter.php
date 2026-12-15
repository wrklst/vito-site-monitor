<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use App\Enums\SiteStatus;
use App\Facades\Notifier;
use App\Models\NotificationChannel;
use App\Models\Project;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Checker;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Result;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Notifications\SiteAlert;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Tells the project of a server what happened to its sites, through Vito's notification channels.
 *
 * It runs once a minute, apart from the checks, and looks at all sites of a server together. That is what lets it
 * say one thing about a server whose sites all fail, and say it once: a site is reported when it is confirmed
 * down, again every few hours while it stays down, and once more when it is back.
 */
class Alerter
{
    /** Longer lists end with "and N more": a message is read on a phone. */
    private const int LISTED = 15;

    /**
     * @return int how many messages were sent
     */
    public function run(): int
    {
        $sent = 0;

        $monitors = Monitor::query()->where('paused', false)->with('site')->orderBy('domain')->get()
            ->filter(fn (Monitor $monitor): bool => $monitor->site !== null && $monitor->site->status === SiteStatus::READY);

        foreach ($monitors->groupBy('server_id') as $serverId => $sites) {
            $server = Server::query()->with('project')->find($serverId);

            if ($server === null) {
                continue;
            }

            $sent += $this->recovered($server, $sites) + $this->down($server, $sites) + $this->stillDown($server, $sites) + $this->certificates($server, $sites);
        }

        return $sent;
    }

    /**
     * Whether anybody would get a message about the servers of a project: the same question Vito's Notifier asks.
     */
    public static function reaches(Project $project): bool
    {
        return NotificationChannel::query()
            ->whereIn('user_id', $project->users()->whereNotNull('user_id')->select('user_id'))
            ->where(fn ($query) => $query->where('project_id', $project->id)->orWhereNull('project_id'))
            ->exists();
    }

    /**
     * @param  Collection<int, Monitor>  $sites
     */
    private function down(Server $server, Collection $sites): int
    {
        $pending = $sites->filter(fn (Monitor $monitor): bool => $monitor->status === Monitor::DOWN && $monitor->alerted_at === null)->values();

        if ($pending->isEmpty()) {
            return 0;
        }

        // Is it this site, or the server? The other sites of the server tell, once each of them was looked at
        // after the trouble began: it is either fine then, or down itself.
        $since = $pending->min('failing_since');
        $unsettled = $sites->filter(fn (Monitor $monitor): bool => $monitor->status !== Monitor::DOWN
            && ($monitor->consecutive_failures > 0 || $monitor->last_checked_at === null || ($since !== null && $monitor->last_checked_at->lt($since))));
        $confirmed = $pending->min('confirmed_at');

        if ($unsettled->isNotEmpty() && $confirmed !== null && $confirmed->gt(now()->subSeconds(Settings::groupWaitSeconds()))) {
            foreach ($unsettled as $monitor) {
                // Looked at now, not when its turn comes. One that failed once already has its next look coming.
                if ($monitor->consecutive_failures === 0 && $monitor->queued_at === null && ($monitor->next_check_at === null || $monitor->next_check_at->isFuture())) {
                    $monitor->update(['next_check_at' => now()]);
                }
            }

            return 0;
        }

        $down = $sites->filter(fn (Monitor $monitor): bool => $monitor->status === Monitor::DOWN)->values();
        $already = $down->filter(fn (Monitor $monitor): bool => $monitor->alerted_at !== null)->values();
        $name = $server->name;

        if ($down->count() >= 2 && $down->count() * 2 > $sites->count()) {
            // Most of what is on the server fails. Where the server answers for every one of them when asked
            // directly, the trouble is in front of it.
            $inFront = $down->every(fn (Monitor $monitor): bool => $monitor->last_origin === Checker::ORIGIN_OK);
            $subject = $inFront
                ? "{$down->count()} of {$sites->count()} sites on {$name} are down, the server itself answers"
                : "Server {$name} looks affected: {$down->count()} of {$sites->count()} sites are down";
            $lines = [
                "{$down->count()} of the {$sites->count()} monitored sites on server [{$name}] are down since about ".self::time($down->min('failing_since')).'.',
                $inFront
                    ? 'Asked directly, the server answers for every one of them: the problem is in front of it (CDN, proxy or DNS).'
                    : 'With that many at once, the server itself looks affected.',
                ...self::listed($down, fn (Monitor $monitor): string => "- {$monitor->domain}: ".self::reason($monitor)),
            ];
        } elseif ($pending->count() === 1) {
            $monitor = $pending->first();
            $subject = "Down: {$monitor->domain} on {$name}";
            $lines = array_values(array_filter([
                "{$monitor->domain} on server [{$name}] is down since ".self::time($monitor->failing_since)." ({$monitor->consecutive_failures} failed checks in a row).",
                'Reason: '.self::reason($monitor),
                self::origin($monitor),
                $already->isEmpty() ? null : 'Still down on this server: '.$already->pluck('domain')->implode(', ').'.',
            ]));
        } else {
            $subject = "Down: {$pending->count()} sites on {$name}";
            $lines = array_values(array_filter([
                "{$pending->count()} sites on server [{$name}] are down since about ".self::time($since).'. The other '.($sites->count() - $down->count()).' monitored sites on it answer.',
                ...self::listed($pending, fn (Monitor $monitor): string => trim("- {$monitor->domain}: ".self::reason($monitor).' '.self::origin($monitor))),
                $already->isEmpty() ? null : 'Still down on this server: '.$already->pluck('domain')->implode(', ').'.',
            ]));
        }

        Notifier::send($server, new SiteAlert(SiteAlert::DOWN, $subject, $lines, $pending->pluck('site_id')->all()));
        Monitor::query()->whereIn('id', $pending->pluck('id')->all())->update(['alerted_at' => now(), 'reminded_at' => now()]);

        return 1;
    }

    /**
     * @param  Collection<int, Monitor>  $sites
     */
    private function stillDown(Server $server, Collection $sites): int
    {
        $down = $sites->filter(fn (Monitor $monitor): bool => $monitor->status === Monitor::DOWN && $monitor->alerted_at !== null)->values();
        $every = Settings::reminderSeconds();

        if ($every === 0 || ! $down->contains(fn (Monitor $monitor): bool => ($monitor->reminded_at ?? $monitor->alerted_at)->lte(now()->subSeconds($every)))) {
            return 0;
        }

        // One reminder for everything that is down on the server, also what went down later: from here on they
        // are reminded of together.
        $subject = $down->count() === 1 ? "Still down: {$down->first()->domain} on {$server->name}" : "Still down: {$down->count()} sites on {$server->name}";
        $lines = self::listed($down, fn (Monitor $monitor): string => "- {$monitor->domain}: down for ".self::duration($monitor->failing_since === null ? 0 : (int) $monitor->failing_since->diffInSeconds(now()))
            .', since '.self::time($monitor->failing_since).'. '.self::reason($monitor));

        Notifier::send($server, new SiteAlert(SiteAlert::REMINDER, $subject, ["On server [{$server->name}]:", ...$lines], $down->pluck('site_id')->all()));
        Monitor::query()->whereIn('id', $down->pluck('id')->all())->update(['reminded_at' => now()]);

        return 1;
    }

    /**
     * @param  Collection<int, Monitor>  $sites
     */
    private function recovered(Server $server, Collection $sites): int
    {
        // Only what was reported as down is reported as back.
        $back = $sites->filter(fn (Monitor $monitor): bool => $monitor->status === Monitor::UP && $monitor->alerted_at !== null)->values();

        if ($back->isEmpty()) {
            return 0;
        }

        // A server that is back brings all of its sites back, each noticed when its turn comes. The ones that are
        // still down are looked at now, and the message waits for them a little: one message, not one per site.
        $first = $back->min('recovered_at');
        $unsettled = $sites->filter(fn (Monitor $monitor): bool => $monitor->status === Monitor::DOWN && $monitor->alerted_at !== null
            && $first !== null && ($monitor->last_checked_at === null || $monitor->last_checked_at->lt($first)));

        if ($unsettled->isNotEmpty() && $first->gt(now()->subSeconds(Settings::groupWaitSeconds()))) {
            foreach ($unsettled as $monitor) {
                if ($monitor->queued_at === null && ($monitor->next_check_at === null || $monitor->next_check_at->isFuture())) {
                    $monitor->update(['next_check_at' => now()]);
                }
            }

            return 0;
        }

        $subject = $back->count() === 1 ? "Back: {$back->first()->domain} on {$server->name}" : "Back: {$back->count()} sites on {$server->name}";
        $lines = $back->map(function (Monitor $monitor) use ($back, $server): string {
            $seconds = (int) ($monitor->last_down_seconds ?? 0);
            $since = ($monitor->recovered_at ?? now())->copy()->subSeconds($seconds);

            return ($back->count() === 1 ? "{$monitor->domain} on server [{$server->name}] is back" : "- {$monitor->domain} is back")
                .' after '.self::duration($seconds).' (down since '.self::time($since).'). It answers HTTP '.$monitor->last_status_code
                .($monitor->last_total_ms === null ? '' : " in {$monitor->last_total_ms} ms").'.';
        })->all();

        Notifier::send($server, new SiteAlert(SiteAlert::RECOVERED, $subject, array_values($lines), $back->pluck('site_id')->all()));
        Monitor::query()->whereIn('id', $back->pluck('id')->all())->update(['alerted_at' => null, 'reminded_at' => null]);

        return 1;
    }

    /**
     * @param  Collection<int, Monitor>  $sites
     */
    private function certificates(Server $server, Collection $sites): int
    {
        $first = Settings::certificateWarningDays();

        if ($first === 0) {
            return 0;
        }

        // The first warning, and two more when it gets close.
        $stages = array_values(array_unique(array_filter([1, 3, $first], fn (int $days): bool => $days <= $first)));
        sort($stages);
        $due = [];

        foreach ($sites as $monitor) {
            $left = $monitor->certificateDaysLeft();

            // One that has expired makes the check itself fail; that is reported as the site being down.
            if ($left === null || $left < 0 || $left > $first) {
                continue;
            }

            $stage = collect($stages)->first(fn (int $days): bool => $left <= $days);
            $sameCertificate = $monitor->certificate_warned_for !== null && $monitor->certificate_warned_for->eq($monitor->certificate_expires_at);

            if ($stage !== null && (! $sameCertificate || $monitor->certificate_warned_days === null || $stage < $monitor->certificate_warned_days)) {
                $due[] = [$monitor, $left, $stage];
            }
        }

        if ($due === []) {
            return 0;
        }

        $lines = [];

        foreach ($due as [$monitor, $left, $stage]) {
            $text = 'expires in '.$left.' '.Str::plural('day', $left).', on '.$monitor->certificate_expires_at->format('Y-m-d').'.';
            $lines[] = count($due) === 1 ? "The certificate of {$monitor->domain} on server [{$server->name}] {$text}" : "- {$monitor->domain}: {$text}";
            $monitor->update(['certificate_warned_days' => $stage, 'certificate_warned_for' => $monitor->certificate_expires_at]);
            Event::query()->create([
                'site_id' => $monitor->site_id, 'server_id' => $server->id, 'project_id' => $server->project_id, 'domain' => $monitor->domain,
                'type' => Event::CERTIFICATE, 'detail' => "The certificate {$text}", 'created_at' => now(),
            ]);
        }

        $subject = count($due) === 1
            ? "Certificate of {$due[0][0]->domain} expires in {$due[0][1]} ".Str::plural('day', $due[0][1])
            : 'Certificates of '.count($due)." sites on {$server->name} expire soon";

        Notifier::send($server, new SiteAlert(SiteAlert::CERTIFICATE, $subject, [...$lines, 'It is renewed by whoever issued it: Vito for its own certificates, the CDN for the one it shows.'],
            array_map(fn (array $entry): int => $entry[0]->site_id, $due)));

        return 1;
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     * @param  callable(Monitor): string  $line
     * @return list<string>
     */
    private static function listed(Collection $monitors, callable $line): array
    {
        $lines = $monitors->take(self::LISTED)->map($line)->values()->all();

        if ($monitors->count() > self::LISTED) {
            $lines[] = '… and '.($monitors->count() - self::LISTED).' more.';
        }

        return $lines;
    }

    /**
     * Why the last check failed, as a sentence.
     */
    public static function reason(Monitor $monitor): string
    {
        return rtrim((string) ($monitor->last_error ?? (Result::LABELS[$monitor->last_reason ?? ''] ?? 'unknown')), '.').'.';
    }

    /**
     * What the server said when it was asked directly, in words.
     */
    public static function origin(Monitor $monitor): string
    {
        // The reason says it already.
        if ($monitor->last_reason === Result::ORIGIN) {
            return '';
        }

        return match ($monitor->last_origin) {
            Checker::ORIGIN_SAME => 'The domain points straight at the server, so it is the server that fails.',
            Checker::ORIGIN_OK => "Asked directly, the server answers (HTTP {$monitor->last_origin_status_code}): the problem is in front of it (CDN, proxy or DNS).",
            Checker::ORIGIN_ERROR => "Asked directly, the server fails too (HTTP {$monitor->last_origin_status_code}).",
            Checker::ORIGIN_UNREACHABLE => 'Asked directly, the server does not answer either: '.rtrim((string) $monitor->last_origin_error, '.').'.',
            default => '',
        };
    }

    public static function time(?CarbonInterface $time): string
    {
        return $time === null ? 'an unknown time' : $time->copy()->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i T');
    }

    public static function duration(int $seconds): string
    {
        return $seconds < 60 ? $seconds.' '.Str::plural('second', $seconds) : CarbonInterval::seconds($seconds - $seconds % 60)->cascade()->forHumans(['parts' => 2]);
    }
}
