<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One check of one site.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property Carbon $checked_at
 * @property bool $ok
 * @property ?int $status_code
 * @property ?int $ttfb_ms
 * @property ?int $total_ms
 * @property ?string $reason
 * @property ?string $error
 * @property ?string $final_url
 * @property ?string $origin
 * @property ?int $origin_status_code
 * @property bool $manual
 */
class Check extends Model
{
    public $timestamps = false;

    protected $table = SchemaManager::CHECKS;

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'server_id' => 'integer',
        'checked_at' => 'datetime',
        'ok' => 'boolean',
        'status_code' => 'integer',
        'ttfb_ms' => 'integer',
        'total_ms' => 'integer',
        'origin_status_code' => 'integer',
        'manual' => 'boolean',
    ];
}
