<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Overview;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Refused;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\SiteSettings;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * What the page does, for programs, with an API key of Vito.
 *
 * Reading takes what Vito asks for seeing the project; changing the settings of a site or having it checked takes
 * write access to the project and a key with the ability "write".
 */
class ApiController extends Controller
{
    public function __construct(private readonly Scheduler $scheduler, private readonly SiteSettings $settings) {}

    /**
     * The sites of all servers of the project with their states.
     */
    public function index(Project $project): JsonResponse
    {
        $this->prepare($project);

        return $this->states($project->servers()->orderBy('name')->get());
    }

    /**
     * The sites of one server.
     */
    public function server(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);

        return $this->states(collect([$server]));
    }

    /**
     * One site: its state, the last day hour by hour, its last checks and its changes of state.
     */
    public function site(Request $request, Project $project, int $site): JsonResponse
    {
        $this->prepare($project);
        $monitor = $this->monitor($project, $site);
        $limit = max(1, min(500, $request->integer('checks', 50)));

        return response()->json([
            ...Overview::data($monitor),
            'last_day' => array_map(fn (array $hour): array => ['from' => $hour['from']->toIso8601String(), 'ok' => $hour['ok'], 'failed' => $hour['failed']], Overview::history([$monitor->site_id])[$monitor->site_id]),
            'checks' => Check::query()->where('site_id', $monitor->site_id)->orderByDesc('id')->limit($limit)->get()->map(fn (Check $check): array => Overview::checkData($check))->all(),
            'events' => Event::query()->where('site_id', $monitor->site_id)->orderByDesc('id')->limit(100)->get()->map(fn (Event $event): array => Overview::eventData($event))->all(),
        ]);
    }

    /**
     * What went down, came back or is about to expire on the servers of the project, newest first.
     */
    public function events(Request $request, Project $project): JsonResponse
    {
        $this->prepare($project);

        return response()->json(['events' => Event::query()->where('project_id', $project->id)->orderByDesc('id')->limit(max(1, min(500, $request->integer('limit', 100))))->get()
            ->map(fn (Event $event): array => Overview::eventData($event))->all()]);
    }

    /**
     * Change settings of a site: paused, scheme, path, accepted_statuses, body_text, origin_check. What is not sent
     * stays as it is.
     */
    public function update(Request $request, Project $project, int $site): JsonResponse
    {
        $this->prepare($project);
        $monitor = $this->monitor($project, $site, write: true);

        try {
            $this->settings->apply($monitor, $request->only(['paused', 'scheme', 'path', 'accepted_statuses', 'body_text', 'origin_check']));
        } catch (Refused $refused) {
            throw new HttpResponseException(response()->json(['message' => $refused->getMessage()], 422));
        }

        return response()->json(Overview::data($monitor->refresh()->load('site')));
    }

    /**
     * Have a site checked now. Answers at once; `GET sites/{site}` has the result when `last_check.at` moved on.
     */
    public function check(Project $project, int $site): JsonResponse
    {
        $this->prepare($project);
        $monitor = $this->monitor($project, $site, write: true);

        try {
            $this->scheduler->checkNow($monitor);
        } catch (Refused $refused) {
            throw new HttpResponseException(response()->json(['message' => $refused->getMessage()], 409));
        }

        return response()->json(Overview::data($monitor->refresh()->load('site')), 202);
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function states(Collection $servers): JsonResponse
    {
        $monitors = Overview::monitors($servers);
        $all = $monitors->flatten(1);

        return response()->json([
            // How many sites are in which state. "failing": a check failed, the outage is not confirmed yet.
            'summary' => ['sites' => $all->count(), ...array_replace(['up' => 0, 'down' => 0, 'failing' => 0, 'paused' => 0, 'never' => 0], $all->countBy(fn (Monitor $monitor): string => $monitor->state())->all())],
            'servers' => $servers->map(fn (Server $server): array => [
                'id' => $server->id,
                'name' => $server->name,
                'sites' => ($monitors->get($server->id) ?? collect())->map(fn (Monitor $monitor): array => Overview::data($monitor))->values()->all(),
            ])->values()->all(),
        ]);
    }

    private function monitor(Project $project, int $siteId, bool $write = false): Monitor
    {
        $monitor = Monitor::query()->with('site', 'server')->where('site_id', $siteId)->first();

        // A site of another project does not exist here.
        abort_if($monitor === null || $monitor->site === null || $monitor->server === null || $monitor->server->project_id !== $project->id, 404, 'Site not found in project');

        if ($write) {
            $this->authorize('update', [$monitor->server]);
        }

        return $monitor;
    }

    private function prepare(Project $project, ?Server $server = null): void
    {
        abort_unless($server === null || $project->id === $server->project_id, 404, 'Server not found in project');

        app(SchemaManager::class)->ensureInstalled();

        $this->authorize('view', $project);
        // A site added a moment ago is there without waiting for the next round.
        $this->scheduler->sync();
    }
}
