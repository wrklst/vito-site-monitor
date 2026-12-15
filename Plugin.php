<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Console\PruneCommand;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Console\TickCommand;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Controllers\ApiController;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Controllers\PageController;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\ServerFeatures\OpenMonitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

class Plugin extends AbstractPlugin
{
    public const string VIEW_NAMESPACE = 'site-monitor';

    public const string FEATURE = 'site-monitor';

    protected string $name = 'Site Monitor';

    protected string $description = 'Checks every site every few minutes and tells the project when one stops answering, and when it is back.';

    public function boot(): void
    {
        config(['site-monitor' => array_replace(require __DIR__.'/config.php', config('site-monitor', []))]);

        RegisterViews::make(self::VIEW_NAMESPACE)->path(__DIR__.'/resources/views')->register();

        // Vito refuses nothing here, but a command listed twice is one too many where the plugin is started twice.
        foreach ([TickCommand::class, PruneCommand::class] as $command) {
            in_array($command, RegisterCommand::get(), true) || RegisterCommand::make($command)->register();
        }

        $this->registerRoutes();
        $this->registerFeatures();
        $this->registerSchedule();
    }

    public function install(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function enable(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function uninstall(): void
    {
        app(SchemaManager::class)->uninstall();
    }

    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'has-project'])->prefix(Urls::PREFIX)->group(function (): void {
            Route::get('/', [PageController::class, 'index']);
            Route::get('/summary', [PageController::class, 'summary']);
            Route::post('/sites/{site}/settings', [PageController::class, 'settings'])->whereNumber('site');
            Route::post('/sites/{site}/pause', [PageController::class, 'pause'])->whereNumber('site');
            Route::post('/sites/{site}/resume', [PageController::class, 'resume'])->whereNumber('site');
            Route::post('/sites/{site}/check', [PageController::class, 'check'])->whereNumber('site');
            Route::post('/servers/{server}/check', [PageController::class, 'checkServer'])->whereNumber('server');
        });

        // The same middleware and abilities as the endpoints of Vito's own API.
        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(Urls::API_PROJECT)->group(function (): void {
            Route::get('/', [ApiController::class, 'index'])->middleware('ability:read');
            Route::get('/events', [ApiController::class, 'events'])->middleware('ability:read');
            Route::get('/sites/{site}', [ApiController::class, 'site'])->middleware('ability:read')->whereNumber('site');
            Route::put('/sites/{site}', [ApiController::class, 'update'])->middleware('ability:write')->whereNumber('site');
            Route::post('/sites/{site}/check', [ApiController::class, 'check'])->middleware('ability:write')->whereNumber('site');
        });

        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(Urls::API_SERVER)->group(function (): void {
            Route::get('/', [ApiController::class, 'server'])->middleware('ability:read');
        });

        // The navigation script is also loaded on the sign-in page (see InjectNavigation), so it is served without
        // a session. It is the same file as in the public repository.
        Route::middleware(['web'])
            ->get(Urls::PREFIX.'/assets/{stamp}/{file}', [PageController::class, 'asset'])
            ->where(['stamp' => '[a-f0-9]{10}', 'file' => '[a-z-]+\.js']);

        app('router')->pushMiddlewareToGroup('web', InjectNavigation::class);

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /**
     * Vito refuses a feature that is registered twice, and it switches a plugin off whose start fails. The feature
     * is already there when the configuration was cached while the plugin was running, so it is added only where
     * it is missing.
     */
    private function registerFeatures(): void
    {
        if (config('server.features.'.self::FEATURE) !== null) {
            return;
        }

        RegisterServerFeature::make(self::FEATURE)
            ->label('Site Monitor')
            ->description('Whether the sites of the servers answer, and what is reported when one does not')
            ->register();

        RegisterServerFeatureAction::make(self::FEATURE, 'open')
            ->label('Open')
            ->handler(OpenMonitor::class)
            ->register();
    }

    private function registerSchedule(): void
    {
        $register = static function (Schedule $schedule): void {
            // Every minute: a round tells what changed and queues the checks that are due within that minute. The
            // checks themselves run in the queue.
            $schedule->command('site-monitor:tick')->everyMinute()->withoutOverlapping(5);
            // Every hour, off the full hour, when Vito starts its own jobs.
            $schedule->command('site-monitor:prune')->cron('37 * * * *')->withoutOverlapping();
        };

        app()->resolved(Schedule::class) ? $register(app(Schedule::class)) : app()->afterResolving(Schedule::class, $register);
    }
}
