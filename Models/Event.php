<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A change of state of a site: it went down, it came back, its certificate is about to expire.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property ?int $project_id
 * @property string $domain
 * @property string $type
 * @property ?string $detail
 * @property ?int $down_seconds
 * @property ?Carbon $created_at
 */
class Event extends Model
{
    public const string DOWN = 'down';

    public const string UP = 'up';

    public const string CERTIFICATE = 'certificate';

    public $timestamps = false;

    protected $table = SchemaManager::EVENTS;

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'server_id' => 'integer',
        'project_id' => 'integer',
        'down_seconds' => 'integer',
        'created_at' => 'datetime',
    ];
}
