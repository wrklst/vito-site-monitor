<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use Illuminate\Support\Facades\Cache;

/**
 * One check of one site: ask for it the way a visitor does, ask the server directly where that tells more, decide
 * whether the site is up, and write down what was found.
 */
class Checker
{
    public const string ORIGIN_SAME = 'same';

    public const string ORIGIN_OK = 'ok';

    public const string ORIGIN_ERROR = 'error';

    public const string ORIGIN_UNREACHABLE = 'unreachable';

    public const string ORIGIN_SKIPPED = 'skipped';

    public function __construct(private readonly Probe $probe, private readonly Judge $judge) {}

    /**
     * Null where nothing was checked: the site is gone, or it is being checked right now.
     */
    public function check(int $monitorId, bool $manual = false): ?Check
    {
        // Never two checks of one site at a time, whoever asked for them. The lock outlives the longest check, so
        // one that died does not keep the site unchecked for long.
        $lock = Cache::lock("site-monitor:site:{$monitorId}", 4 * Settings::timeout() + 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            $monitor = Monitor::query()->with('site.server')->find($monitorId);

            if ($monitor === null) {
                return null;
            }

            $site = $monitor->site;

            if ($site === null) {
                $monitor->delete();

                return null;
            }

            // Paused, or no longer ready in Vito, since the check was queued: nobody wants to know.
            if ($monitor->paused || $site->status !== SiteStatus::READY) {
                $monitor->update(['queued_at' => null, 'check_requested_at' => null]);

                return null;
            }

            return $this->record($monitor, $site, $manual, ...$this->ask($monitor, $site));
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{Result, bool, string, string, string, ?Result}
     */
    private function ask(Monitor $monitor, Site $site): array
    {
        $hosts = self::hosts($site);
        $public = $this->probe->get($monitor->url(), $hosts);

        [$ok, $reason, $message] = $public->answered
            ? $this->judge->judge($public->status, $public->body, $monitor->statuses(), $monitor->body_text)
            : [false, $public->reason, $public->message];

        if ($public->note !== null) {
            $message .= '. '.$public->note;
        }

        $address = $site->server->ip ?? null;
        $origin = self::ORIGIN_SKIPPED;
        $direct = null;

        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false && $public->reason !== Result::BLOCKED) {
            if ($public->address !== null && @inet_pton($public->address) === @inet_pton($address)) {
                // The name points straight at the server: what was asked is the server.
                $origin = self::ORIGIN_SAME;
            } elseif ($monitor->origin_check) {
                // Something is in front of the server, or the name does not resolve. Ask the server itself, with
                // the name of the site, as `curl --resolve` would. Encrypted where Vito has a certificate for the
                // site; a server behind a CDN that speaks to it unencrypted has nothing on port 443.
                $scheme = $monitor->scheme === 'https' && $site->ssl_enabled ? 'https' : 'http';
                $direct = $this->probe->get("{$scheme}://{$monitor->domain}{$monitor->path}", $hosts, $address);
                $origin = match (true) {
                    ! $direct->answered => self::ORIGIN_UNREACHABLE,
                    // A code the owner said is fine for this site is fine from the server too: a site that shows
                    // its own maintenance page with 503 on purpose shows it there as well.
                    ($direct->status >= 500 && ! $monitor->statuses()->accepts($direct->status)) || Judge::wordpressError($direct->body) !== null => self::ORIGIN_ERROR,
                    default => self::ORIGIN_OK,
                };

                // Visitors still get an answer, from a cache, while the server fails. That is an outage in waiting.
                // A server that cannot be reached directly is none: it may only let the CDN in.
                if ($ok && $origin === self::ORIGIN_ERROR) {
                    $wordpress = Judge::wordpressError($direct->body);
                    $ok = false;
                    $reason = Result::ORIGIN;
                    $message = "The site answers HTTP {$public->status} through what is in front of it, but the server itself answers HTTP {$direct->status}"
                        .($wordpress === null ? '' : " with the WordPress error page \"{$wordpress}\"");
                }
            }
        }

        return [$public, $ok, $reason, $message, $origin, $direct];
    }

    private function record(Monitor $monitor, Site $site, bool $manual, Result $public, bool $ok, string $reason, string $message, string $origin, ?Result $direct): Check
    {
        $now = now();

        $check = Check::query()->create([
            'site_id' => $monitor->site_id,
            'server_id' => $site->server_id,
            'checked_at' => $now,
            'ok' => $ok,
            'status_code' => $public->status ?: null,
            'ttfb_ms' => $public->answered ? $public->ttfbMs : null,
            'total_ms' => $public->totalMs,
            'reason' => $reason,
            'error' => $ok ? $public->note : $message,
            'final_url' => $public->finalUrl !== '' ? substr($public->finalUrl, 0, 2000) : null,
            'origin' => $origin,
            'origin_status_code' => $direct !== null && $direct->answered ? $direct->status : null,
            'manual' => $manual,
        ]);

        $monitor->fill([
            'server_id' => $site->server_id,
            'domain' => $site->domain,
            'last_checked_at' => $now,
            'last_ok' => $ok,
            'last_status_code' => $check->status_code,
            'last_ttfb_ms' => $check->ttfb_ms,
            'last_total_ms' => $check->total_ms,
            'last_reason' => $reason,
            'last_error' => $check->error,
            'last_final_url' => $check->final_url,
            'last_origin' => $origin,
            'last_origin_status_code' => $check->origin_status_code,
            'last_origin_error' => $direct !== null && ! $direct->answered ? $direct->message : null,
            'queued_at' => null,
            'check_requested_at' => null,
        ]);

        // Only an answer with a certificate tells when it expires; a failed check does not make it unknown.
        if ($public->certificateExpiresAt !== null) {
            $monitor->certificate_expires_at = now()->setTimestamp($public->certificateExpiresAt);
        }

        if ($ok) {
            if ($monitor->status === Monitor::DOWN) {
                $seconds = $monitor->failing_since === null ? null : max(0, (int) $monitor->failing_since->diffInSeconds($now));
                $monitor->recovered_at = $now;
                $monitor->last_down_seconds = $seconds;
                $this->event($monitor, $site, Event::UP, $message, $seconds);
            }

            $monitor->status = Monitor::UP;
            $monitor->consecutive_failures = 0;
            $monitor->failing_since = null;
            $monitor->next_check_at = $monitor->nextRegularCheck($now);
        } else {
            $monitor->consecutive_failures++;
            $monitor->failing_since ??= $now;

            // One failed check is no outage: a deployment, a restart, a lost packet. Only a run of them is.
            if ($monitor->status !== Monitor::DOWN && $monitor->consecutive_failures >= Settings::failuresBeforeAlert()) {
                $monitor->status = Monitor::DOWN;
                $monitor->confirmed_at = $now;
                $monitor->recovered_at = null;
                $this->event($monitor, $site, Event::DOWN, $message);
            }

            // Until the outage is confirmed the next look comes soon; after that the usual pace is enough.
            $monitor->next_check_at = $monitor->status === Monitor::DOWN ? $monitor->nextRegularCheck($now) : $now->copy()->addSeconds(Settings::retrySeconds());
        }

        $monitor->save();

        return $check;
    }

    private function event(Monitor $monitor, Site $site, string $type, string $detail, ?int $downSeconds = null): void
    {
        Event::query()->create([
            'site_id' => $monitor->site_id,
            'server_id' => $site->server_id,
            'project_id' => $site->server->project_id ?? null,
            'domain' => $site->domain,
            'type' => $type,
            'detail' => $detail,
            'down_seconds' => $downSeconds,
            'created_at' => now(),
        ]);
    }

    /**
     * The names of a site: its domain and its aliases.
     *
     * @return list<string>
     */
    public static function hosts(Site $site): array
    {
        // Vito's column of aliases can be empty.
        $names = [$site->domain, ...array_values((array) $site->aliases)];

        return array_values(array_unique(array_map(fn (mixed $host): string => strtolower(trim((string) $host)), array_filter($names, 'is_string'))));
    }
}
