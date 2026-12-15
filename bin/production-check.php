<?php

// Run inside a VitoDeploy checkout whose routes and configuration are cached, as on a production instance:
// php artisan tinker --execute 'require "app/Vito/Plugins/Wrklst/VitoSiteMonitor/bin/production-check.php";'
//
// Routes added by a plugin are not part of Vito's route cache and cannot be found by name there, and Vito switches
// a plugin off whose start throws. The tests run without caches and cannot see either.

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Plugin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (! app()->routesAreCached() || ! app()->configurationIsCached()) {
    throw new RuntimeException('Routes and configuration have to be cached for this check.');
}

(new Plugin)->boot();
(new Plugin)->boot(); // Starting twice must not fail either.

// Vito asks every action for its form on each page that lists servers.
foreach (config('server.features.site-monitor.actions') as $action) {
    (new $action['handler'](new Server))->form()?->toArray();
}

// The round that queues the checks is on the schedule.
$scheduled = array_map(fn ($event): string => (string) $event->command, app(Schedule::class)->events());

foreach (['site-monitor:tick', 'site-monitor:prune'] as $command) {
    if (array_filter($scheduled, fn (string $line): bool => str_contains($line, $command)) === []) {
        throw new RuntimeException("{$command} is not on the schedule.");
    }
}

// The sign-in page still renders, carries the navigation script, and the script is served.
$page = app(Kernel::class)->handle(Request::create('/login'));

if ($page->getStatusCode() !== 200 || ! str_contains((string) $page->getContent(), InjectNavigation::MARKER)) {
    throw new RuntimeException('The sign-in page answered '.$page->getStatusCode().' or lacks the navigation script.');
}

preg_match('/<script src="([^"]+site-monitor[^"]+navigation\.js)"/', (string) $page->getContent(), $match);

$script = app(Kernel::class)->handle(Request::create($match[1] ?? '/missing'));

if ($script->getStatusCode() !== 200) {
    throw new RuntimeException('The navigation script answered '.$script->getStatusCode().'.');
}

// Without a token the endpoints have to be there and refuse, not be missing.
foreach (['/api/projects/1/site-monitor', '/api/projects/1/site-monitor/sites/1', '/api/projects/1/servers/1/site-monitor'] as $path) {
    $request = Request::create($path);
    $request->headers->set('Accept', 'application/json');
    $answer = app(Kernel::class)->handle($request);

    if ($answer->getStatusCode() !== 401) {
        throw new RuntimeException("{$path} answered ".$answer->getStatusCode().' without a token, expected 401.');
    }
}

echo 'production-ok';
