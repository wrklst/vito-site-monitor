<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Overview;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Refused;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Urls;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The page: every site of the servers a person may see, by server, with its state; and one site with its
 * settings and its history.
 */
class PageController extends Controller
{
    public function __construct(private readonly Scheduler $scheduler, private readonly SiteSettings $settings) {}

    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();
        // A site added a moment ago is on the page without waiting for the next round.
        $this->scheduler->sync();

        $servers = $this->servers($request);

        if ($request->filled('site')) {
            return $this->site($request, $this->monitor($request, $request->integer('site')));
        }

        $monitors = Overview::monitors($servers);
        $all = $monitors->flatten(1);
        $problems = $request->query('show') === 'problems';
        // While a check that was asked for is on its way the page looks again soon; otherwise once a minute.
        $working = $all->contains(fn (Monitor $monitor): bool => $monitor->check_requested_at !== null && $monitor->check_requested_at->gt(now()->subMinutes(2)));

        return $this->page($request, 'overview', 'Site Monitor', $working ? 4 : 60, [
            'servers' => $servers->filter(fn (Server $server): bool => $monitors->has($server->id))->values(),
            'serverCount' => $servers->count(),
            'monitors' => $monitors,
            'history' => Overview::history($all->pluck('site_id')->all()),
            'counts' => $all->countBy(fn (Monitor $monitor): string => $monitor->state()),
            'total' => $all->count(),
            'problems' => $problems,
            'manageable' => $servers->mapWithKeys(fn (Server $server): array => [$server->id => $this->canManage($request, $server)])->all(),
            // Projects whose servers have sites and nobody to tell.
            'silent' => $servers->filter(fn (Server $server): bool => $monitors->has($server->id))->pluck('project')->filter()->unique('id')
                ->reject(fn ($project): bool => Alerter::reaches($project))->pluck('name')->values()->all(),
            'working' => $working,
        ]);
    }

    private function site(Request $request, Monitor $monitor): View
    {
        return $this->page($request, 'site', "{$monitor->domain} · Site Monitor", $monitor->check_requested_at !== null && $monitor->check_requested_at->gt(now()->subMinutes(2)) ? 4 : 0, [
            'monitor' => $monitor,
            'server' => $monitor->server,
            'manageable' => $monitor->server !== null && $this->canManage($request, $monitor->server),
            'history' => Overview::history([$monitor->site_id])[$monitor->site_id],
            'events' => Event::query()->where('site_id', $monitor->site_id)->orderByDesc('id')->limit(30)->get(),
            'checks' => Check::query()->where('site_id', $monitor->site_id)->orderByDesc('id')->limit(40)->get(),
            'working' => false,
        ]);
    }

    public function settings(Request $request, int $site): RedirectResponse
    {
        $monitor = $this->manageable($request, $site);

        return $this->attempt($request, function () use ($request, $monitor): string {
            // The form sends every field; a program that posts here may send some.
            $this->settings->apply($monitor, $request->only(['paused', 'scheme', 'path', 'accepted_statuses', 'body_text', 'origin_check']));

            return "The settings of {$monitor->domain} were saved.".($monitor->paused ? ' It is paused.' : ' It is checked with them in the next round.');
        });
    }

    public function pause(Request $request, int $site): RedirectResponse
    {
        $monitor = $this->manageable($request, $site);
        $this->settings->apply($monitor, ['paused' => true]);

        return $this->back($request, "{$monitor->domain} is paused: it is not checked and nothing is reported about it.");
    }

    public function resume(Request $request, int $site): RedirectResponse
    {
        $monitor = $this->manageable($request, $site);
        $this->settings->apply($monitor, ['paused' => false]);

        return $this->back($request, "{$monitor->domain} is checked again, starting with the next round.");
    }

    public function check(Request $request, int $site): RedirectResponse
    {
        $monitor = $this->manageable($request, $site);

        return $this->attempt($request, function () use ($monitor): string {
            $this->scheduler->checkNow($monitor);

            return "{$monitor->domain} is being checked. This page refreshes until the answer is there.";
        });
    }

    /**
     * Check every site of a server now.
     */
    public function checkServer(Request $request, int $server): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $server = $this->servers($request)->firstWhere('id', $server);
        abort_if($server === null, 404);
        abort_unless($this->canManage($request, $server), 403);

        $monitors = Monitor::query()->where('server_id', $server->id)->where('paused', false)->get();
        $monitors->each(fn (Monitor $monitor) => $this->scheduler->checkNow($monitor));

        return $this->back($request, "{$monitors->count()} ".Str::plural('site', $monitors->count())." on {$server->name} ".($monitors->count() === 1 ? 'is' : 'are').' being checked.');
    }

    /**
     * The number for the entry in Vito's navigation: sites that are down.
     */
    public function summary(Request $request): JsonResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $monitors = Monitor::query()->whereIn('server_id', $this->servers($request)->pluck('id')->all())->where('paused', false);

        return response()->json(['sites' => (clone $monitors)->count(), 'down' => (clone $monitors)->where('status', Monitor::DOWN)->count()]);
    }

    public function asset(string $stamp, string $file): BinaryFileResponse
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.basename($file);

        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(Request $request, string $view, string $title, int $refresh, array $data): View
    {
        $views = dirname(__DIR__, 2).'/resources/views';
        $embed = $request->boolean('embed');

        return view()->file("{$views}/{$view}.blade.php", [
            ...$data,
            'embed' => $embed,
            // A compiled view does not know where it came from.
            'views' => $views,
            // What every address of the page carries on: the frame it runs in, and what is shown.
            'keep' => array_filter(['embed' => $embed ? 1 : null, 'show' => $request->query('show') === 'problems' ? 'problems' : null]),
            // The parts both views share are read from their files as well. Views are not looked up by the name of
            // the plugin: Vito only knows that name once it has started the plugin itself.
            'notices' => view()->file("{$views}/notices.blade.php", ['working' => (bool) $data['working']])->render(),
            'head' => view()->file("{$views}/head.blade.php", ['embed' => $embed, 'refresh' => $refresh, 'title' => $title])->render(),
        ]);
    }

    /**
     * Do what was asked and come back with what happened, or with the reason it was refused.
     *
     * @param  callable(): string  $do
     */
    private function attempt(Request $request, callable $do): RedirectResponse
    {
        try {
            return $this->back($request, $do());
        } catch (Refused $refused) {
            return $this->back($request, $refused->getMessage(), 'error');
        }
    }

    private function back(Request $request, string $message, string $kind = 'status'): RedirectResponse
    {
        return redirect()->to(Urls::index($request->only('embed', 'site', 'show')))->with("site-monitor.{$kind}", $message);
    }

    /**
     * Pausing a site or changing what counts as up decides whether an outage is noticed: it takes write access to
     * the project of the server, as changing the site in Vito does.
     */
    private function canManage(Request $request, Server $server): bool
    {
        return (bool) $request->user()?->can('update', $server);
    }

    private function monitor(Request $request, int $siteId): Monitor
    {
        $monitor = Monitor::query()->with('site', 'server.project')->where('site_id', $siteId)->first();

        // A site of a server the person cannot see does not exist for them.
        abort_if($monitor === null || $monitor->site === null || $this->servers($request)->firstWhere('id', $monitor->server_id) === null, 404);

        return $monitor;
    }

    private function manageable(Request $request, int $siteId): Monitor
    {
        app(SchemaManager::class)->ensureInstalled();
        $this->scheduler->sync();

        $monitor = $this->monitor($request, $siteId);
        abort_unless($monitor->server !== null && $this->canManage($request, $monitor->server), 403);

        return $monitor;
    }

    /**
     * The servers whose sites the person may see: those of their projects.
     *
     * @return Collection<int, Server>
     */
    private function servers(Request $request): Collection
    {
        // Kept with the request, not with the controller: where Vito runs as a long-lived process, the controller
        // outlives the request and would answer the next person with this one's servers.
        if (! $request->attributes->has('site-monitor.servers')) {
            $request->attributes->set('site-monitor.servers', $request->user()->allServers()->with('project')->orderBy('name')->get()
                ->filter(fn (Server $server): bool => (bool) $request->user()->can('view', $server))->values());
        }

        return $request->attributes->get('site-monitor.servers');
    }
}
