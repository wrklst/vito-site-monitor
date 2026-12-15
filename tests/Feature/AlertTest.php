<?php

use App\Enums\SiteStatus;
use App\Models\NotificationChannel;
use App\Models\Project;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Checker;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Resolver;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Jobs\CheckSiteJob;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Slots;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Notifications\SiteAlert;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Plugin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-03-02 10:00:00');
    Notification::fake();
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();
    smCommands();

    $this->web = new SmTransport;
    $this->dns = new SmResolver;
    app()->instance(Transport::class, $this->web);
    app()->instance(Resolver::class, $this->dns);

    $this->server->update(['name' => 'web-one', 'ip' => SM_SERVER, 'local_ip' => null]);
    $this->site->update(['domain' => 'shop.example', 'aliases' => [], 'ssl_enabled' => true]);
    $this->dns->hosts = ['shop.example' => [SM_SERVER]];

    app(Scheduler::class)->sync();
    $this->monitor = Monitor::query()->where('site_id', $this->site->id)->firstOrFail();

    // One round, as the scheduler starts it every minute. The queue of the tests works at once, so the checks
    // that are due have run when it is over.
    $this->round = fn () => $this->artisan('site-monitor:tick')->assertSuccessful();
    // Rounds a minute apart.
    $this->rounds = function (int $minutes): void {
        for ($i = 0; $i < $minutes; $i++) {
            $this->travel(1)->minutes();
            ($this->round)();
        }
    };
    /** @return list<SiteAlert> */
    $this->sent = fn (?string $kind = null): array => Notification::sent($this->notificationChannel, SiteAlert::class)
        ->filter(fn (SiteAlert $alert): bool => $kind === null || $alert->kind === $kind)->values()->all();
});

test('a site is down after two failed checks in a row, not after one', function (): void {
    $this->web->answers['shop.example'] = [smAnswer(500), smAnswer(200), smAnswer(500), smAnswer(500)];

    $monitor = smCheck($this->monitor);
    expect($monitor->state())->toBe('failing')
        ->and($monitor->consecutive_failures)->toBe(1)
        // Asked again soon, not an interval later.
        ->and((int) now()->diffInSeconds($monitor->next_check_at))->toBe(60);

    // It answered again: that was a hiccup, and nobody hears of it.
    $monitor = smCheck($this->monitor);
    expect($monitor->state())->toBe('up')->and($monitor->consecutive_failures)->toBe(0);
    app(Alerter::class)->run();
    expect(($this->sent)())->toBeEmpty()->and(Event::query()->count())->toBe(0);

    $monitor = smCheck($this->monitor, 2);
    expect($monitor->state())->toBe('down')
        ->and($monitor->status)->toBe(Monitor::DOWN)
        ->and(Event::query()->where('type', Event::DOWN)->count())->toBe(1);
});

test('the number of failed checks it takes can be set', function (): void {
    config(['site-monitor.failures_before_alert' => 3]);
    $this->web->answers['shop.example'] = smAnswer(500);

    expect(smCheck($this->monitor, 2)->state())->toBe('failing')
        ->and(smCheck($this->monitor)->state())->toBe('down');
});

test('an outage is reported once, then reminded of every few hours, then reported as over', function (): void {
    $this->web->answers['shop.example'] = smAnswer(500, smWordPressError());

    // 10:00 the first failed check, 10:01 the second, 10:02 the message.
    ($this->round)();
    Monitor::query()->update(['next_check_at' => now()]);
    ($this->rounds)(1);
    expect($this->monitor->refresh()->state())->toBe('failing')->and(($this->sent)())->toBeEmpty();

    ($this->rounds)(2);
    $alerts = ($this->sent)();

    expect($this->monitor->refresh()->state())->toBe('down')
        ->and($alerts)->toHaveCount(1)
        ->and($alerts[0]->kind)->toBe(SiteAlert::DOWN)
        ->and($alerts[0]->subject)->toBe('Down: shop.example on web-one')
        ->and($alerts[0]->rawText())
        ->toContain('shop.example on server [web-one] is down since 2026-03-02 10:01 UTC (2 failed checks in a row).')
        ->toContain('Reason: HTTP 500 with the WordPress error page "There has been a critical error on this website".')
        ->toContain('The domain points straight at the server, so it is the server that fails.');

    // It stays down: nothing more for hours, however many checks fail.
    ($this->rounds)(120);
    expect(($this->sent)())->toHaveCount(1)
        ->and(Check::query()->where('ok', false)->count())->toBeGreaterThan(20);

    // Six hours after the message: one reminder. And the next one six hours later.
    $this->travelTo('2026-03-02 16:04:00');
    ($this->round)();
    ($this->rounds)(30);
    $reminders = ($this->sent)(SiteAlert::REMINDER);

    expect(($this->sent)())->toHaveCount(2)
        ->and($reminders[0]->subject)->toBe('Still down: shop.example on web-one')
        ->and($reminders[0]->rawText())->toContain('shop.example: down for 6 hours 3 minutes, since 2026-03-02 10:01 UTC. HTTP 500');

    $this->travelTo('2026-03-02 22:05:00');
    ($this->rounds)(3);
    expect(($this->sent)(SiteAlert::REMINDER))->toHaveCount(2);

    // 22:20: it answers again.
    $this->travelTo('2026-03-02 22:20:00');
    $this->web->answers['shop.example'] = smAnswer(200, total: 340);
    ($this->rounds)(8);
    $back = ($this->sent)(SiteAlert::RECOVERED);

    expect($this->monitor->refresh()->state())->toBe('up')
        ->and($back)->toHaveCount(1)
        ->and($back[0]->subject)->toBe('Back: shop.example on web-one')
        ->and($back[0]->rawText())->toMatch('/shop\.example on server \[web-one\] is back after 12 hours 2\d minutes \(down since 2026-03-02 10:01 UTC\)\. It answers HTTP 200 in 340 ms\./')
        ->and(Event::query()->orderBy('id')->pluck('type')->all())->toBe([Event::DOWN, Event::UP])
        ->and(Event::query()->where('type', Event::UP)->value('down_seconds'))->toBeGreaterThan(12 * 3600);

    // And then nothing more.
    ($this->rounds)(60);
    expect(($this->sent)())->toHaveCount(4);
});

test('no reminders where they are switched off', function (): void {
    config(['site-monitor.reminder_hours' => 0]);
    $this->web->answers['shop.example'] = smAnswer(500);
    smCheck($this->monitor, 2);
    ($this->round)();

    $this->travel(3)->days();
    ($this->rounds)(3);

    expect(($this->sent)())->toHaveCount(1);
});

test('all sites of a server failing together is one message that says the server looks affected', function (): void {
    foreach (['blog.example', 'docs.example', 'mail.example', 'wiki.example'] as $domain) {
        smSite($this->server, $domain, $this->dns);
    }

    $this->web->answers['*'] = smError(7, 'Failed to connect: Connection refused');

    // Only one of them is due; the others are checked because of it.
    Monitor::query()->update(['next_check_at' => now()->addMinutes(4)]);
    $this->monitor->update(['next_check_at' => now()]);

    ($this->rounds)(8);
    $alerts = ($this->sent)();

    expect(Monitor::query()->where('status', Monitor::DOWN)->count())->toBe(5)
        ->and($alerts)->toHaveCount(1)
        ->and($alerts[0]->subject)->toBe('Server web-one looks affected: 5 of 5 sites are down')
        ->and($alerts[0]->rawText())
        ->toContain('5 of the 5 monitored sites on server [web-one] are down since about 2026-03-02 10:0')
        ->toContain('the server itself looks affected')
        ->toContain('- blog.example: The connection failed: Failed to connect: Connection refused.')
        ->toContain('- shop.example:')->toContain('- docs.example:')->toContain('- mail.example:')->toContain('- wiki.example:')
        ->and($alerts[0]->siteIds)->toHaveCount(5);

    // One reminder for all of them, and one message when they are back.
    $this->travel(6)->hours();
    ($this->rounds)(2);
    expect(($this->sent)(SiteAlert::REMINDER))->toHaveCount(1)
        ->and(($this->sent)(SiteAlert::REMINDER)[0]->subject)->toBe('Still down: 5 sites on web-one');

    $this->web->answers['*'] = smAnswer(200);
    ($this->rounds)(7);
    $back = ($this->sent)(SiteAlert::RECOVERED);

    expect(Monitor::query()->where('status', Monitor::UP)->count())->toBe(5)
        ->and($back)->toHaveCount(1)
        ->and($back[0]->subject)->toBe('Back: 5 sites on web-one')
        ->and($back[0]->siteIds)->toHaveCount(5);
});

test('one site of several failing is reported as that site, once the others were looked at', function (): void {
    foreach (['blog.example', 'docs.example'] as $domain) {
        smSite($this->server, $domain, $this->dns);
    }

    $this->web->answers['shop.example'] = smAnswer(500);
    Monitor::query()->update(['next_check_at' => now()->addMinutes(4)]);
    $this->monitor->update(['next_check_at' => now()]);

    ($this->rounds)(2);
    // Confirmed down, and the others were made due at once to find out whether it is the server.
    expect($this->monitor->refresh()->state())->toBe('down');
    ($this->rounds)(2);
    $alerts = ($this->sent)();

    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]->subject)->toBe('Down: shop.example on web-one')
        ->and($alerts[0]->rawText())->not->toContain('affected')
        ->and(Monitor::query()->where('status', Monitor::UP)->whereNotNull('last_checked_at')->count())->toBe(2);
});

test('a message does not wait for the other sites longer than set', function (): void {
    $other = smSite($this->server, 'blog.example', $this->dns);
    $this->web->answers['shop.example'] = smAnswer(500);
    smCheck($this->monitor, 2);

    // The other site is stuck in the queue: it is never looked at.
    $other->update(['queued_at' => now()]);

    app(Alerter::class)->run();
    expect(($this->sent)())->toBeEmpty();

    $this->travel(181)->seconds();
    app(Alerter::class)->run();
    expect(($this->sent)())->toHaveCount(1);
});

test('sites failing in front of a server that answers are told apart from a server that fails', function (): void {
    $blog = smSite($this->server, 'blog.example', $this->dns, SM_CDN);
    $this->dns->hosts['shop.example'] = [SM_CDN];
    $this->web->answers['*'] = fn (array $call) => $call['address'] === SM_CDN ? smAnswer(521) : smAnswer(200);

    smCheck($this->monitor, 2);
    smCheck($blog, 2);
    ($this->round)();
    $alerts = ($this->sent)();

    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]->subject)->toBe('2 of 2 sites on web-one are down, the server itself answers')
        ->and($alerts[0]->rawText())->toContain('Asked directly, the server answers for every one of them: the problem is in front of it (CDN, proxy or DNS).');
});

test('the message of a single site says what the server said when asked directly', function (): void {
    $this->dns->hosts['shop.example'] = [SM_CDN];
    $this->web->answers['shop.example@'.SM_CDN] = smAnswer(502);
    smCheck($this->monitor, 2);
    ($this->round)();

    expect(($this->sent)()[0]->rawText())->toContain('Reason: HTTP 502.')
        ->toContain('Asked directly, the server answers (HTTP 200): the problem is in front of it (CDN, proxy or DNS).');
});

test('nobody is told about a site that is paused, and pausing ends an outage silently', function (): void {
    $this->web->answers['shop.example'] = smAnswer(500);
    app(SiteSettings::class)->apply($this->monitor, ['paused' => true]);
    Monitor::query()->update(['next_check_at' => now()]);

    ($this->rounds)(10);
    expect($this->web->calls)->toBeEmpty()
        ->and(($this->sent)())->toBeEmpty()
        ->and($this->monitor->refresh()->state())->toBe('paused');

    // Resumed, it goes down and is reported; paused again, the outage is nobody's business any more.
    app(SiteSettings::class)->apply($this->monitor, ['paused' => false]);
    ($this->rounds)(4);
    expect(($this->sent)())->toHaveCount(1)->and($this->monitor->refresh()->state())->toBe('down');

    app(SiteSettings::class)->apply($this->monitor, ['paused' => true]);
    $this->web->answers['shop.example'] = smAnswer(200);
    $this->travel(7)->hours();
    ($this->rounds)(3);

    expect(($this->sent)())->toHaveCount(1)
        ->and($this->monitor->refresh()->status)->toBe(Monitor::UNKNOWN)
        ->and($this->monitor->alerted_at)->toBeNull();
});

test('a certificate that expires soon is warned of once, and again when it gets close', function (): void {
    $expires = now()->addDays(10)->addHours(2);
    $this->web->answers['shop.example'] = function () use (&$expires) {
        return smAnswer(200, expires: $expires->getTimestamp());
    };

    ($this->round)();
    Monitor::query()->update(['next_check_at' => now()]);
    ($this->rounds)(2);
    $warnings = ($this->sent)(SiteAlert::CERTIFICATE);

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->subject)->toBe('Certificate of shop.example expires in 10 days')
        ->and($warnings[0]->rawText())->toContain('The certificate of shop.example on server [web-one] expires in 10 days, on 2026-03-12.')
        ->and(Event::query()->where('type', Event::CERTIFICATE)->count())->toBe(1);

    // Not every round, not every day.
    ($this->rounds)(30);
    $this->travel(5)->days();
    ($this->rounds)(3);
    expect(($this->sent)(SiteAlert::CERTIFICATE))->toHaveCount(1);

    // Three days before, and one day before.
    $this->travel(2)->days();
    ($this->rounds)(3);
    expect(($this->sent)(SiteAlert::CERTIFICATE))->toHaveCount(2)
        ->and(($this->sent)(SiteAlert::CERTIFICATE)[1]->subject)->toBe('Certificate of shop.example expires in 3 days');

    $this->travel(2)->days();
    ($this->rounds)(3);
    expect(($this->sent)(SiteAlert::CERTIFICATE))->toHaveCount(3);

    // Renewed: nothing more, and the next one starts over.
    $expires = now()->addDays(90);
    ($this->rounds)(8);
    expect(($this->sent)(SiteAlert::CERTIFICATE))->toHaveCount(3)
        ->and($this->monitor->refresh()->certificateDaysLeft())->toBe(89);

    $this->travel(80)->days();
    ($this->rounds)(8);
    expect(($this->sent)(SiteAlert::CERTIFICATE))->toHaveCount(4);
});

test('a certificate with time left is not warned of, and the warning can be switched off', function (): void {
    $this->web->answers['shop.example'] = smAnswer(200, expires: now()->addDays(15)->getTimestamp());
    smCheck($this->monitor);
    ($this->round)();
    expect(($this->sent)())->toBeEmpty();

    config(['site-monitor.certificate_warning_days' => 0]);
    $this->travel(10)->days();
    ($this->round)();
    expect(($this->sent)())->toBeEmpty();
});

test('the message goes to the channels of the project of the server, as vito sends its own', function (): void {
    $elsewhere = NotificationChannel::factory()->create(['user_id' => $this->user->id, 'project_id' => Project::factory()->create()->id, 'provider' => 'email', 'connected' => true, 'data' => ['email' => 'other@example.com']]);
    $this->web->answers['shop.example'] = smAnswer(500);
    smCheck($this->monitor, 2);
    ($this->round)();

    Notification::assertSentTo($this->notificationChannel, SiteAlert::class);
    Notification::assertNotSentTo($elsewhere, SiteAlert::class);
    expect(Alerter::reaches($this->server->project))->toBeTrue();

    $this->notificationChannel->delete();
    expect(Alerter::reaches($this->server->project))->toBeFalse();
});

test('every site of vito is monitored by itself, spread over the interval', function (): void {
    foreach (range(1, 12) as $number) {
        smSite($this->server, "site-{$number}.example", $this->dns);
    }

    $monitors = Monitor::query()->get();
    $seconds = $monitors->map(fn (Monitor $monitor): int => $monitor->next_check_at->getTimestamp() - now()->getTimestamp());

    expect($monitors)->toHaveCount(13)
        ->and($seconds->min())->toBeGreaterThan(0)
        ->and($seconds->max())->toBeLessThanOrEqual(300)
        // Not all in the same second, nor in the same minute.
        ->and($seconds->unique()->count())->toBe(13)
        ->and($seconds->map(fn (int $second): int => intdiv($second - 1, 60))->unique()->count())->toBeGreaterThan(2);

    // A round queues what is due within its minute, each at its own second, and nothing twice.
    Queue::fake();
    $due = $seconds->filter(fn (int $second): bool => $second < 60)->count();

    expect(app(Scheduler::class)->dispatchDue())->toBe($due)
        ->and(app(Scheduler::class)->dispatchDue())->toBe(0);
    Queue::assertPushed(CheckSiteJob::class, $due);
    Queue::assertPushed(CheckSiteJob::class, fn (CheckSiteJob $job): bool => $job->queue === 'default' && $job->delay >= 0 && $job->delay < 60);

    // Over one interval every site is checked exactly once.
    $this->travel(1)->minutes();
    $count = $due;

    for ($minute = 1; $minute < 5; $minute++) {
        $count += app(Scheduler::class)->dispatchDue();
        $this->travel(1)->minutes();
    }

    expect($count)->toBe(13);
});

test('a check that was queued and never ran is queued again after a while', function (): void {
    Queue::fake();
    $this->monitor->update(['next_check_at' => now()]);

    expect(app(Scheduler::class)->dispatchDue())->toBe(1);
    $this->travel(9)->minutes();
    expect(app(Scheduler::class)->dispatchDue())->toBe(0);
    $this->travel(2)->minutes();
    expect(app(Scheduler::class)->dispatchDue())->toBe(1);
});

test('sites that vito is installing or deleting are not checked, and deleted ones are forgotten', function (): void {
    $this->site->update(['status' => SiteStatus::INSTALLING]);
    Monitor::query()->update(['next_check_at' => now()]);
    ($this->rounds)(6);

    expect($this->web->calls)->toBeEmpty();

    $this->site->update(['status' => SiteStatus::READY]);
    ($this->rounds)(1);
    expect($this->web->calls)->not->toBeEmpty();

    $this->site->delete();
    ($this->round)();
    expect(Monitor::query()->count())->toBe(0);
});

test('a site that was moved to another name starts over', function (): void {
    $this->web->answers['shop.example'] = smAnswer(500);
    smCheck($this->monitor, 2);
    $this->site->update(['domain' => 'store.example']);
    app(Scheduler::class)->sync();

    expect($this->monitor->refresh()->domain)->toBe('store.example')
        ->and($this->monitor->status)->toBe(Monitor::UNKNOWN)
        ->and($this->monitor->consecutive_failures)->toBe(0);
});

test('only so many checks run at the same time', function (): void {
    config(['site-monitor.parallel_checks' => 2]);
    $slots = app(Slots::class);
    $first = $slots->take();
    $second = $slots->take();

    expect($first)->not->toBeNull()->and($second)->not->toBeNull()->and($slots->take())->toBeNull();

    // With every place taken a check does not run; it goes back to the queue.
    (new CheckSiteJob($this->monitor->id))->handle(app(Checker::class), $slots);
    expect($this->web->calls)->toBeEmpty();

    $first->release();
    (new CheckSiteJob($this->monitor->id))->handle(app(Checker::class), $slots);
    expect($this->web->calls)->toHaveCount(1)
        // The place is free again afterwards.
        ->and($slots->take())->not->toBeNull();
});

test('checks are deleted after days, changes of state much later', function (): void {
    $this->web->answers['shop.example'] = [smAnswer(500), smAnswer(500), smAnswer(200)];
    smCheck($this->monitor, 3);
    expect(Check::query()->count())->toBe(3)->and(Event::query()->count())->toBe(2);

    $this->travel(29)->days();
    smCheck($this->monitor);
    $this->artisan('site-monitor:prune')->assertSuccessful();
    expect(Check::query()->count())->toBe(4);

    $this->travel(2)->days();
    $this->artisan('site-monitor:prune')->assertSuccessful();
    expect(Check::query()->count())->toBe(1)->and(Event::query()->count())->toBe(2);

    // How long is a setting.
    config(['site-monitor.keep_checks_days' => 1]);
    $this->artisan('site-monitor:prune')->assertSuccessful();
    expect(Check::query()->count())->toBe(0);

    $this->travel(340)->days();
    $this->artisan('site-monitor:prune')->assertSuccessful();
    expect(Event::query()->count())->toBe(0);
});

test('the rounds are on the schedule of vito', function (): void {
    $commands = array_map(fn ($event): string => (string) $event->command, app(Schedule::class)->events());

    expect(array_filter($commands, fn (string $command): bool => str_contains($command, 'site-monitor:tick')))->toHaveCount(1)
        ->and(array_filter($commands, fn (string $command): bool => str_contains($command, 'site-monitor:prune')))->toHaveCount(1);
});

test('a check that was queued for a site that was paused since does not run', function (): void {
    $this->monitor->update(['queued_at' => now()]);
    app(SiteSettings::class)->apply($this->monitor, ['paused' => true]);
    (new CheckSiteJob($this->monitor->id))->handle(app(Checker::class), app(Slots::class));

    expect($this->web->calls)->toBeEmpty()
        ->and(Check::query()->count())->toBe(0)
        ->and($this->monitor->refresh()->queued_at)->toBeNull();
});

test('times are right where vito does not run in utc', function (): void {
    config(['app.timezone' => 'Europe/Berlin']);
    date_default_timezone_set('Europe/Berlin');

    try {
        $this->travelTo('2026-03-02 10:00:00');
        $monitor = smSite($this->server, 'blog.example', $this->dns);
        $ahead = now()->diffInSeconds($monitor->refresh()->next_check_at);

        $this->web->answers['blog.example'] = [smAnswer(200, expires: now()->addDays(20)->addHour()->getTimestamp()), smAnswer(500)];
        $monitor = smCheck($monitor);
        expect($ahead)->toBeGreaterThan(0)->toBeLessThanOrEqual(300)
            ->and($monitor->certificateDaysLeft())->toBe(20)
            ->and(now()->diffInSeconds($monitor->next_check_at))->toBeGreaterThan(0)->toBeLessThanOrEqual(300);

        smCheck($monitor, 2);
        // One round to look at the other site of the server, one to send the message.
        ($this->round)();
        ($this->rounds)(1);

        expect(($this->sent)(SiteAlert::DOWN)[0]->rawText())->toContain('is down since 2026-03-02 10:00 CET');
    } finally {
        date_default_timezone_set('UTC');
    }
});
