@php
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Result;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Overview;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
    use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Urls;

    $state = $monitor->state();
    $days = $monitor->certificateDaysLeft();
    $zone = config('app.timezone', 'UTC');
    $at = fn ($time) => $time?->copy()->setTimezone($zone)->format('Y-m-d H:i:s');
    $origin = [
        'same' => 'The domain points straight at the server.',
        'ok' => 'Asked directly, the server answers'.($monitor->last_origin_status_code ? " (HTTP {$monitor->last_origin_status_code})." : '.'),
        'error' => 'Asked directly, the server fails'.($monitor->last_origin_status_code ? " (HTTP {$monitor->last_origin_status_code})." : '.'),
        'unreachable' => 'Asked directly, the server does not answer: '.$monitor->last_origin_error,
        'skipped' => 'The server was not asked directly.',
    ][$monitor->last_origin] ?? 'Not known yet.';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <p class="muted small"><a href="{{ Urls::index($keep) }}">Site Monitor</a> · {{ $server?->name }}</p>
            <h1>{{ $monitor->domain }}</h1>
            <p style="margin-top:6px">
                @switch($state)
                    @case('down')
                        <span class="badge bad">Down since {{ $at($monitor->failing_since) }} ({{ $monitor->failing_since?->diffForHumans(null, true) }})</span>
                        @break
                    @case('failing')
                        <span class="badge warn">Failing: {{ $monitor->consecutive_failures }} of {{ Settings::failuresBeforeAlert() }} failed checks</span>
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
                <code class="muted">{{ $monitor->url() }}</code>
            </p>
        </div>
        <div class="actions">
            <a class="btn" href="{{ Urls::index($keep) }}">All sites</a>
            @if ($manageable && ! $monitor->paused)
                <form method="POST" action="{{ Urls::to("sites/{$monitor->site_id}/check", ['site' => $monitor->site_id] + $keep) }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Check now</button>
                </form>
            @endif
        </div>
    </div>

    {!! $notices !!}

    @if (in_array($state, ['down', 'failing'], true))
        <p class="notice error" role="status">{{ Alerter::reason($monitor) }} {{ Alerter::origin($monitor) }}</p>
    @endif

    <section aria-labelledby="last-title">
        <h2 id="last-title">Last check</h2>
        <div class="card pad">
            @if ($monitor->last_checked_at === null)
                <p class="muted">{{ $state === 'paused' ? 'The site is paused.' : Overview::summary($monitor) }}</p>
            @else
                <dl class="facts num">
                    <div><dt>When</dt><dd>{{ $at($monitor->last_checked_at) }} <span class="muted">({{ $monitor->last_checked_at->diffForHumans() }})</span></dd></div>
                    <div><dt>Answer</dt><dd>{{ $monitor->last_status_code ? "HTTP {$monitor->last_status_code}" : (Result::LABELS[$monitor->last_reason ?? ''] ?? 'None') }}</dd></div>
                    <div><dt>Time to first byte / in all</dt><dd>{{ $monitor->last_ttfb_ms !== null ? "{$monitor->last_ttfb_ms} ms" : '–' }} / {{ $monitor->last_total_ms !== null ? "{$monitor->last_total_ms} ms" : '–' }}</dd></div>
                    <div><dt>Final address</dt><dd><code>{{ $monitor->last_final_url ?? '–' }}</code></dd></div>
                    <div><dt>The server itself</dt><dd>{{ $origin }}</dd></div>
                    <div><dt>Certificate</dt><dd>
                        @if ($monitor->certificate_expires_at === null)
                            Not known
                        @else
                            expires {{ $monitor->certificate_expires_at->copy()->setTimezone($zone)->format('Y-m-d') }}
                            <span @class(['badge warn' => Settings::certificateWarningDays() > 0 && $days <= Settings::certificateWarningDays(), 'muted' => true])>{{ $days < 0 ? 'expired' : "{$days} ".Str::plural('day', $days).' left' }}</span>
                        @endif
                    </dd></div>
                </dl>
            @endif
        </div>
    </section>

    <section aria-labelledby="day-title">
        <h2 id="day-title">Last 24 hours</h2>
        <div class="card pad">
            {!! view()->file($views.'/history.blade.php', ['hours' => $history, 'wide' => true])->render() !!}
            <p class="legend muted small">
                <span>One cell per hour, the newest on the right.</span>
                <span>{{ array_sum(array_column($history, 'ok')) }} {{ Str::plural('check', array_sum(array_column($history, 'ok'))) }} fine, {{ array_sum(array_column($history, 'failed')) }} failed.</span>
            </p>
        </div>
    </section>

    <section aria-labelledby="settings-title">
        <h2 id="settings-title">Settings</h2>
        @if ($manageable)
            <form class="card pad" method="POST" action="{{ Urls::to("sites/{$monitor->site_id}/settings", ['site' => $monitor->site_id] + $keep) }}">
                @csrf
                <div class="fields">
                    <div>
                        <label for="path">Path to request</label>
                        <input type="text" id="path" name="path" value="{{ $monitor->path }}" maxlength="1000" autocomplete="off" spellcheck="false">
                        <p class="muted small" style="margin-top:4px">Such as <code>/</code> or <code>/health</code>.</p>
                    </div>
                    <div>
                        <label for="scheme">Asked for with</label>
                        <select id="scheme" name="scheme">
                            <option value="https" @selected($monitor->scheme === 'https')>https</option>
                            <option value="http" @selected($monitor->scheme === 'http')>http (a site without a certificate)</option>
                        </select>
                    </div>
                    <div>
                        <label for="accepted_statuses">Status codes that are fine</label>
                        <input type="text" id="accepted_statuses" name="accepted_statuses" value="{{ $monitor->accepted_statuses }}" placeholder="{{ Settings::acceptedStatuses() }}" maxlength="200" autocomplete="off" spellcheck="false">
                        <p class="muted small" style="margin-top:4px">Empty: the default, <code>{{ Settings::acceptedStatuses() }}</code>. A site that shows its own maintenance page with 503 on purpose: <code>200-399,503</code>.</p>
                    </div>
                    <div>
                        <label for="body_text">Text the page has to contain</label>
                        <input type="text" id="body_text" name="body_text" value="{{ $monitor->body_text }}" maxlength="200" autocomplete="off">
                        <p class="muted small" style="margin-top:4px">Optional. Looked for in the first {{ (int) round(Settings::maxBodyBytes() / 1024) }} KB of the answer, whatever the case of the letters.</p>
                    </div>
                    <div class="full">
                        <input type="hidden" name="origin_check" value="0">
                        <label class="check"><input type="checkbox" name="origin_check" value="1" @checked($monitor->origin_check)>
                            <span>Also ask the server directly when something is in front of it (a CDN, a proxy), so a message can tell which of the two fails.
                                <span class="muted">Switch it off for a server that only lets its CDN in and answers others with an error.</span></span></label>
                    </div>
                    <div class="full">
                        <input type="hidden" name="paused" value="0">
                        <label class="check"><input type="checkbox" name="paused" value="1" @checked($monitor->paused)>
                            <span>Paused: the site is not checked and nothing is reported about it.</span></label>
                    </div>
                    <div class="full"><button class="btn btn-primary" type="submit">Save settings</button></div>
                </div>
            </form>
        @else
            <div class="card pad">
                <dl class="facts">
                    <div><dt>Path</dt><dd><code>{{ $monitor->path }}</code></dd></div>
                    <div><dt>Status codes that are fine</dt><dd><code>{{ $monitor->statuses() }}</code></dd></div>
                    <div><dt>Text the page has to contain</dt><dd>{{ $monitor->body_text ?? 'None' }}</dd></div>
                    <div><dt>Paused</dt><dd>{{ $monitor->paused ? 'Yes' : 'No' }}</dd></div>
                </dl>
                <p class="muted small" style="margin-top:10px">Changing them takes write access to the project.</p>
            </div>
        @endif
    </section>

    <section aria-labelledby="events-title">
        <h2 id="events-title">Changes of state</h2>
        <div class="card">
            @if ($events->isEmpty())
                <p class="empty muted">Nothing happened yet: the site did not go down since it is monitored.</p>
            @else
                <ol class="rows">
                    @foreach ($events as $event)
                        <li>
                            <span class="when num muted">{{ $at($event->created_at) }}</span>
                            <span class="what">
                                @if ($event->type === Event::DOWN)
                                    <span class="badge bad">Down</span>
                                @elseif ($event->type === Event::UP)
                                    <span class="badge ok">Back{{ $event->down_seconds !== null ? ' after '.Alerter::duration($event->down_seconds) : '' }}</span>
                                @else
                                    <span class="badge warn">Certificate</span>
                                @endif
                                {{ $event->detail }}
                            </span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </section>

    <section aria-labelledby="checks-title">
        <h2 id="checks-title">Last checks</h2>
        <div class="card">
            @if ($checks->isEmpty())
                <p class="empty muted">No checks yet.</p>
            @else
                <ol class="rows">
                    @foreach ($checks as $check)
                        <li>
                            <span class="when num muted">{{ $at($check->checked_at) }}</span>
                            <span class="what num">
                                <span @class(['badge', 'ok' => $check->ok, 'bad' => ! $check->ok])>{{ $check->status_code ? "HTTP {$check->status_code}" : (Result::LABELS[$check->reason ?? ''] ?? 'No answer') }}</span>
                                @if ($check->total_ms !== null && $check->status_code)
                                    <span class="muted">{{ $check->ttfb_ms }} / {{ $check->total_ms }} ms</span>
                                @endif
                                @if ($check->manual)
                                    <span class="muted">· asked for</span>
                                @endif
                                @if ($check->error)
                                    <span @class(['error-text' => ! $check->ok, 'muted' => $check->ok])>{{ $check->error }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </section>
</main>
</body>
</html>
