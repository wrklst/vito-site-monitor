<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use App\Enums\SiteStatus;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Result;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the page and the API show, read in a few queries however many sites there are.
 */
class Overview
{
    public const int HOURS = 24;

    /** @var array<string, int> */
    private const array RANK = ['down' => 0, 'failing' => 1, 'up' => 2, 'never' => 3, 'paused' => 4];

    /**
     * The monitored sites of servers, by server.
     *
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, Collection<int, Monitor>>
     */
    public static function monitors(Collection $servers): Collection
    {
        return Monitor::query()->whereIn('server_id', $servers->pluck('id')->all())->with('site')->orderBy('domain')->get()
            ->filter(fn (Monitor $monitor): bool => $monitor->site !== null)->toBase()->groupBy('server_id')
            // What needs a look comes first: with fifty sites the one that is down must not be at the end.
            ->map(fn (Collection $sites): Collection => $sites->sortBy(fn (Monitor $monitor): int => self::RANK[$monitor->state()] ?? 9, SORT_REGULAR)->values());
    }

    /**
     * The last day of each site, hour by hour: how many checks were fine and how many failed.
     *
     * @param  list<int>  $siteIds
     * @return array<int, list<array{from: Carbon, ok: int, failed: int}>>
     */
    public static function history(array $siteIds): array
    {
        $start = now()->startOfHour()->subHours(self::HOURS - 1);
        $empty = [];

        for ($hour = 0; $hour < self::HOURS; $hour++) {
            $empty[] = ['from' => $start->copy()->addHours($hour), 'ok' => 0, 'failed' => 0];
        }

        $history = array_fill_keys($siteIds, $empty);

        // Three small columns of a day's checks: with 50 sites that is some ten thousand short rows.
        $rows = DB::table(SchemaManager::CHECKS)->whereIn('site_id', $siteIds)->where('checked_at', '>=', $start)->get(['site_id', 'checked_at', 'ok']);

        foreach ($rows as $row) {
            $hour = intdiv(max(0, Carbon::parse($row->checked_at)->getTimestamp() - $start->getTimestamp()), 3600);

            if (isset($history[$row->site_id][$hour])) {
                $history[$row->site_id][$hour][$row->ok ? 'ok' : 'failed']++;
            }
        }

        return $history;
    }

    /**
     * A site for programs.
     *
     * @return array<string, mixed>
     */
    public static function data(Monitor $monitor): array
    {
        return [
            'site_id' => $monitor->site_id,
            'server_id' => $monitor->server_id,
            'domain' => $monitor->domain,
            'url' => $monitor->url(),
            // paused, never, up, failing (a check failed, not confirmed as down yet), down
            'state' => $monitor->state(),
            // Sites Vito is still installing or deleting are not checked.
            'checked' => ! $monitor->paused && $monitor->site?->status === SiteStatus::READY,
            'down_since' => $monitor->status === Monitor::DOWN ? $monitor->failing_since?->toIso8601String() : null,
            'failing_since' => $monitor->failing_since?->toIso8601String(),
            'consecutive_failures' => $monitor->consecutive_failures,
            'last_check' => $monitor->last_checked_at === null ? null : [
                'at' => $monitor->last_checked_at->toIso8601String(),
                'ok' => (bool) $monitor->last_ok,
                'status_code' => $monitor->last_status_code,
                'ttfb_ms' => $monitor->last_ttfb_ms,
                'total_ms' => $monitor->last_total_ms,
                'reason' => $monitor->last_reason,
                'message' => $monitor->last_error,
                'final_url' => $monitor->last_final_url,
                // same, ok, error, unreachable or skipped: what the server said when asked directly
                'origin' => $monitor->last_origin,
                'origin_status_code' => $monitor->last_origin_status_code,
                'origin_message' => $monitor->last_origin_error,
            ],
            'certificate' => [
                'expires_at' => $monitor->certificate_expires_at?->toIso8601String(),
                'days_left' => $monitor->certificateDaysLeft(),
            ],
            'next_check_at' => $monitor->paused ? null : $monitor->next_check_at?->toIso8601String(),
            'settings' => self::settings($monitor),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function settings(Monitor $monitor): array
    {
        return [
            'paused' => $monitor->paused,
            'scheme' => $monitor->scheme,
            'path' => $monitor->path,
            // Null: the default, which `accepted_statuses_in_effect` spells out.
            'accepted_statuses' => $monitor->accepted_statuses,
            'accepted_statuses_in_effect' => (string) $monitor->statuses(),
            'body_text' => $monitor->body_text,
            'origin_check' => $monitor->origin_check,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function checkData(Check $check): array
    {
        return [
            'at' => $check->checked_at->toIso8601String(),
            'ok' => $check->ok,
            'status_code' => $check->status_code,
            'ttfb_ms' => $check->ttfb_ms,
            'total_ms' => $check->total_ms,
            'reason' => $check->reason,
            'message' => $check->error,
            'final_url' => $check->final_url,
            'origin' => $check->origin,
            'origin_status_code' => $check->origin_status_code,
            'manual' => $check->manual,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function eventData(Event $event): array
    {
        return [
            'at' => $event->created_at?->toIso8601String(),
            'site_id' => $event->site_id,
            'server_id' => $event->server_id,
            'domain' => $event->domain,
            // down, up or certificate
            'type' => $event->type,
            'detail' => $event->detail,
            'down_seconds' => $event->down_seconds,
        ];
    }

    /**
     * One line on the last check, for the page.
     */
    public static function summary(Monitor $monitor): string
    {
        if ($monitor->last_checked_at === null) {
            return $monitor->site?->status === SiteStatus::READY ? 'Not checked yet; the first check comes within '.(Settings::intervalSeconds() / 60).' minutes.' : 'Not checked: Vito does not have the site ready.';
        }

        return implode(' · ', array_filter([
            $monitor->last_status_code === null ? (Result::LABELS[$monitor->last_reason ?? ''] ?? 'No answer') : "HTTP {$monitor->last_status_code}",
            $monitor->last_total_ms === null || $monitor->last_status_code === null ? null : "{$monitor->last_total_ms} ms",
            'checked '.$monitor->last_checked_at->diffForHumans(),
        ]));
    }
}
