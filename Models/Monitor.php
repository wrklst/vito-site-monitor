<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models;

use App\Models\Server;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\StatusCodes;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A site of Vito as the monitor sees it: the owner's settings for it and what the last checks found.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property string $domain
 * @property bool $paused
 * @property string $scheme
 * @property string $path
 * @property ?string $accepted_statuses
 * @property ?string $body_text
 * @property bool $origin_check
 * @property string $status
 * @property int $consecutive_failures
 * @property ?Carbon $failing_since
 * @property ?Carbon $confirmed_at
 * @property ?Carbon $recovered_at
 * @property ?int $last_down_seconds
 * @property ?Carbon $last_checked_at
 * @property ?bool $last_ok
 * @property ?int $last_status_code
 * @property ?int $last_ttfb_ms
 * @property ?int $last_total_ms
 * @property ?string $last_reason
 * @property ?string $last_error
 * @property ?string $last_final_url
 * @property ?string $last_origin
 * @property ?int $last_origin_status_code
 * @property ?string $last_origin_error
 * @property ?Carbon $certificate_expires_at
 * @property ?int $certificate_warned_days
 * @property ?Carbon $certificate_warned_for
 * @property ?Carbon $next_check_at
 * @property ?Carbon $queued_at
 * @property ?Carbon $check_requested_at
 * @property ?Carbon $alerted_at
 * @property ?Carbon $reminded_at
 * @property ?Site $site
 * @property ?Server $server
 */
class Monitor extends Model
{
    public const string UNKNOWN = 'unknown';

    public const string UP = 'up';

    public const string DOWN = 'down';

    protected $table = SchemaManager::MONITORS;

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'server_id' => 'integer',
        'paused' => 'boolean',
        'origin_check' => 'boolean',
        'consecutive_failures' => 'integer',
        'failing_since' => 'datetime',
        'confirmed_at' => 'datetime',
        'recovered_at' => 'datetime',
        'last_down_seconds' => 'integer',
        'last_checked_at' => 'datetime',
        'last_ok' => 'boolean',
        'last_status_code' => 'integer',
        'last_ttfb_ms' => 'integer',
        'last_total_ms' => 'integer',
        'last_origin_status_code' => 'integer',
        'certificate_expires_at' => 'datetime',
        'certificate_warned_days' => 'integer',
        'certificate_warned_for' => 'datetime',
        'next_check_at' => 'datetime',
        'queued_at' => 'datetime',
        'check_requested_at' => 'datetime',
        'alerted_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Site, covariant $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<Server, covariant $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * What the page shows: paused, never checked, up, failing (a check failed, the outage is not confirmed yet)
     * or down.
     */
    public function state(): string
    {
        return match (true) {
            $this->paused => 'paused',
            $this->status === self::DOWN => 'down',
            $this->last_checked_at === null => 'never',
            $this->consecutive_failures > 0 => 'failing',
            default => 'up',
        };
    }

    public function statuses(): StatusCodes
    {
        return StatusCodes::parse($this->accepted_statuses ?? Settings::acceptedStatuses()) ?? StatusCodes::standard();
    }

    public function url(): string
    {
        return $this->scheme.'://'.$this->domain.$this->path;
    }

    public function certificateDaysLeft(): ?int
    {
        return $this->certificate_expires_at === null ? null : (int) floor(now()->diffInSeconds($this->certificate_expires_at, false) / 86400);
    }

    /**
     * The next regular check. Every site has its own second within the interval, worked out from its ID, so the
     * sites are spread over the interval and stay spread whatever happens to single checks.
     */
    public function nextRegularCheck(?Carbon $after = null): Carbon
    {
        $interval = Settings::intervalSeconds();
        $after = ($after ?? now())->getTimestamp();
        // 7919 is a prime: neighbouring IDs end up far from each other.
        $phase = ($this->site_id * 7919) % $interval;
        $next = intdiv($after, $interval) * $interval + $phase;

        // In the timezone of the application, as every other time that is stored.
        return now()->setTimestamp($next > $after ? $next : $next + $interval);
    }
}
