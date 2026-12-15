@php
    use App\Enums\SiteStatus;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Overview;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Urls;

    $warnDays = Settings::certificateWarningDays();
    $down = (int) ($counts['down'] ?? 0);
    $failing = (int) ($counts['failing'] ?? 0);
    $paused = (int) ($counts['paused'] ?? 0);
    // What "Problems" shows: down, failing, or a certificate that is about to expire.
    $isProblem = fn ($monitor) => in_array($monitor->state(), ['down', 'failing'], true)
        || (! $monitor->paused && $warnDays > 0 && $monitor->certificateDaysLeft() !== null && $monitor->certificateDaysLeft() <= $warnDays);
    $shown = 0;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>Site Monitor</h1>
            <p class="muted" style="margin-top:4px">
                Every site is asked for every {{ Settings::intervalSeconds() / 60 }} minutes from the machine Vito runs on.
                One that fails {{ Settings::failuresBeforeAlert() }} checks in a row is reported to the notification channels of its project.
            </p>
        </div>
        @unless ($embed)
            <div class="actions"><a class="btn" href="{{ Urls::servers() }}">Back to servers</a></div>
        @endunless
    </div>

    {!! $notices !!}

    @foreach ($silent as $project)
        <p class="notice warning" role="status">
            The project "{{ $project }}" has no notification channel: nobody is told when one of its sites goes down.
            Add one in Vito under Settings → Notification Channels.
        </p>
    @endforeach

    @if ($total === 0)
        <div class="card empty muted">
            @if ($serverCount === 0)
                There is no server whose sites you may see.
            @else
                The servers you may see have no sites. Sites are monitored by themselves as soon as Vito has them.
            @endif
        </div>
    @else
        <p style="margin-top:16px" data-summary>
            <strong>{{ $total }} {{ Str::plural('site', $total) }}</strong> on {{ $servers->count() }} {{ Str::plural('server', $servers->count()) }}:
            @if ($down > 0)
                <span class="badge bad">{{ $down }} down</span>
            @endif
            @if ($failing > 0)
                <span class="badge warn">{{ $failing }} failing</span>
            @endif
            <span class="badge ok">{{ (int) ($counts['up'] ?? 0) }} up</span>
            @if ($paused > 0)
                <span class="badge plain">{{ $paused }} paused</span>
            @endif
            @if (($counts['never'] ?? 0) > 0)
                <span class="badge plain">{{ $counts['never'] }} not checked yet</span>
            @endif
        </p>

        <nav class="tabs" aria-label="Which sites are shown">
            <a href="{{ Urls::index(array_diff_key($keep, ['show' => 1])) }}" @if (! $problems) aria-current="page" @endif>All sites</a>
            <a href="{{ Urls::index(['show' => 'problems'] + $keep) }}" @if ($problems) aria-current="page" @endif>Problems</a>
        </nav>

        @foreach ($servers as $server)
            @php
                $sites = $monitors[$server->id];
                $listed = $problems ? $sites->filter($isProblem) : $sites;
                $serverDown = $sites->filter(fn ($monitor) => $monitor->state() === 'down')->count();
                $shown += $listed->count();
            @endphp
            @continue($listed->isEmpty())
            <section class="card" aria-labelledby="server-{{ $server->id }}" data-server="{{ $server->id }}">
                <div class="card-head">
                    <div>
                        <h2 id="server-{{ $server->id }}">{{ $server->name }}</h2>
                        <p class="muted small">
                            {{ $sites->count() }} {{ Str::plural('site', $sites->count()) }}@if ($serverDown > 0), <strong>{{ $serverDown }} down</strong>@endif
                            @if ($serverDown >= 2 && $serverDown * 2 > $sites->where('paused', false)->count())
                                · the server itself looks affected
                            @endif
                        </p>
                    </div>
                    @if ($manageable[$server->id] ?? false)
                        <div class="actions">
                            <form method="POST" action="{{ Urls::to("servers/{$server->id}/check", $keep) }}">
                                @csrf
                                <button class="btn btn-small" type="submit">Check all now</button>
                            </form>
                        </div>
                    @endif
                </div>
                <ul class="sites">
                    @foreach ($listed as $monitor)
                        @php
                            $state = $monitor->state();
                            $days = $monitor->certificateDaysLeft();
                        @endphp
                        <li class="site" data-site="{{ $monitor->site_id }}" data-state="{{ $state }}">
                            <div class="site-main">
                                <div class="site-title">
                                    @switch($state)
                                        @case('down')
                                            <span class="badge bad">Down for {{ $monitor->failing_since?->diffForHumans(null, true) ?? 'a while' }}</span>
                                            @break
                                        @case('failing')
                                            <span class="badge warn">Failing</span>
                                            @break
                                        @case('paused')
                                            <span class="badge plain">Paused</span>
                                            @break
                                        @case('never')
                                            <span class="badge plain">Not checked yet</span>
                                            @break
                                        @default
                                            <span class="badge ok">Up</span>
                                    @endswitch
                                    <a href="{{ Urls::index(['site' => $monitor->site_id] + $keep) }}">{{ $monitor->domain }}</a>
                                    @if ($monitor->path !== '/')
                                        <code class="muted">{{ $monitor->path }}</code>
                                    @endif
                                </div>
                                <p class="muted small num" style="margin-top:2px">
                                    @if ($state === 'paused')
                                        Not checked, nothing is reported.
                                    @else
                                        {{ Overview::summary($monitor) }}
                                        @if ($days !== null)
                                            · <span @class(['badge warn' => $warnDays > 0 && $days <= $warnDays])>certificate {{ $days < 0 ? 'expired' : "{$days} ".Str::plural('day', $days) }}</span>
                                        @endif
                                    @endif
                                </p>
                                @if (in_array($state, ['down', 'failing'], true))
                                    <p class="error-text">
                                        @if ($state === 'failing')
                                            {{ $monitor->consecutive_failures }} of {{ Settings::failuresBeforeAlert() }} failed checks:
                                        @endif
                                        {{ Alerter::reason($monitor) }}
                                        {{ Alerter::origin($monitor) }}
                                    </p>
                                @elseif ($state === 'up' && $monitor->last_origin === 'unreachable')
                                    <p class="muted small">The server itself could not be asked directly; it may only let its CDN in.</p>
                                @endif
                            </div>
                            <div class="site-side">
                                @unless ($state === 'paused' || $state === 'never')
                                    {!! view()->file($views.'/history.blade.php', ['hours' => $history[$monitor->site_id] ?? []])->render() !!}
                                @endunless
                                @if ($manageable[$server->id] ?? false)
                                    <div class="actions">
                                        @if ($monitor->paused)
                                            <form method="POST" action="{{ Urls::to("sites/{$monitor->site_id}/resume", $keep) }}">
                                                @csrf
                                                <button class="btn btn-small" type="submit" aria-label="Resume {{ $monitor->domain }}">Resume</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ Urls::to("sites/{$monitor->site_id}/check", $keep) }}">
                                                @csrf
                                                <button class="btn btn-small" type="submit" aria-label="Check {{ $monitor->domain }} now">Check now</button>
                                            </form>
                                            <form method="POST" action="{{ Urls::to("sites/{$monitor->site_id}/pause", $keep) }}">
                                                @csrf
                                                <button class="btn btn-small" type="submit" aria-label="Pause {{ $monitor->domain }}">Pause</button>
                                            </form>
                                        @endif
                                        <a class="btn btn-small" href="{{ Urls::index(['site' => $monitor->site_id] + $keep) }}" aria-label="Settings and history of {{ $monitor->domain }}">Settings</a>
                                    </div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach

        @if ($shown === 0)
            <div class="card empty muted">No site has a problem right now.</div>
        @endif

        <p class="muted small" style="margin-top:16px">
            The strip of each site is its last 24 hours, one cell per hour, the newest on the right: green where every
            check was fine, amber where some failed, red where most failed.
        </p>
    @endif
</main>
</body>
</html>
