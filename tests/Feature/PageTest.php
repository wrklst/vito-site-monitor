<?php

use App\Enums\UserRole;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Resolver;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Plugin;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\ServerFeatures\OpenMonitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Urls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-03-02 10:00:00');
    SchemaManager::forget();
    $this->actingAs($this->user);
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    $this->web = new SmTransport;
    $this->dns = new SmResolver;
    app()->instance(Transport::class, $this->web);
    app()->instance(Resolver::class, $this->dns);

    $this->server->update(['name' => 'web-one', 'ip' => SM_SERVER, 'local_ip' => null]);
    $this->site->update(['domain' => 'shop.example', 'aliases' => [], 'ssl_enabled' => true]);
    $this->dns->hosts = ['shop.example' => [SM_SERVER]];

    app(Scheduler::class)->sync();
    $this->monitor = Monitor::query()->where('site_id', $this->site->id)->firstOrFail();
    $this->id = $this->site->id;

    $this->viewer = function (): User {
        $member = User::factory()->create();
        $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
        $member->update(['current_project_id' => $this->server->project_id]);

        return $member;
    };
});

test('the page lists the sites by server with their states', function (): void {
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two', 'ip' => '203.0.113.20']);
    $blog = smSite($second, 'blog.example', $this->dns);
    $docs = smSite($second, 'docs.example', $this->dns);
    $new = smSite($second, 'new.example', $this->dns);
    $old = smSite($this->server, 'old.example', $this->dns);

    $this->web->answers['shop.example'] = smAnswer(200, expires: now()->addDays(9)->addHour()->getTimestamp(), total: 340);
    $this->web->answers['blog.example'] = smAnswer(500, smWordPressError());
    $this->web->answers['docs.example'] = smError(28, 'Operation timed out after 10001 milliseconds');
    smCheck($this->monitor);
    smCheck($blog, 2);
    smCheck($docs);
    app(SiteSettings::class)->apply($old, ['paused' => true]);
    $this->travel(3)->minutes();

    $this->get(Urls::index())
        ->assertOk()
        ->assertSee('Site Monitor')
        ->assertSeeInOrder(['5 sites', 'on 2 servers', '1 down', '1 failing', '1 up', '1 paused', '1 not checked yet'])
        ->assertSeeInOrder([
            'web-one', '2 sites',
            'Up', 'shop.example', 'HTTP 200', '340 ms', 'checked 3 minutes ago', 'certificate 9 days',
            'Paused', 'old.example', 'Not checked, nothing is reported.',
            'web-two', '3 sites', '1 down',
            'Down for 3 minutes', 'blog.example', 'HTTP 500', 'HTTP 500 with the WordPress error page', 'The domain points straight at the server',
            'Failing', 'docs.example', 'Timeout', '1 of 2 failed checks:', 'Operation timed out',
            'Not checked yet', 'new.example', 'the first check comes within 5 minutes',
        ])
        ->assertSee(Urls::to("sites/{$this->id}/check"))
        ->assertSee(Urls::to("sites/{$this->id}/pause"))
        ->assertSee(Urls::to("sites/{$old->site_id}/resume"))
        ->assertSee(Urls::to("servers/{$second->id}/check"))
        ->assertSee('Last 24 hours: 1 check fine, 0 failed', false)
        ->assertSee('Last 24 hours: 0 checks fine, 2 failed', false);

    // Only what needs a look: down, failing, or a certificate about to expire.
    $this->get(Urls::index(['show' => 'problems']))
        ->assertOk()
        ->assertSeeInOrder(['shop.example', 'blog.example', 'docs.example'])
        ->assertDontSee('old.example')
        ->assertDontSee('new.example');
});

test('the page of a site shows its last check, its history and its settings', function (): void {
    $this->web->answers['shop.example'] = [smAnswer(200, ttfb: 150, total: 340), smAnswer(503), smAnswer(503), smAnswer(200)];
    smCheck($this->monitor, 3);

    $this->get(Urls::index(['site' => $this->id]))
        ->assertOk()
        ->assertSeeInOrder(['shop.example', 'Down since 2026-03-02 10:00:00', 'https://shop.example/', 'Last check', 'HTTP 503', 'Last 24 hours', '1 check fine, 2 failed',
            'Settings', 'Path to request', 'Status codes that are fine', '200-399,401,403', 'Text the page has to contain', 'Save settings',
            'Changes of state', 'Down', 'HTTP 503', 'Last checks', 'HTTP 503', 'HTTP 503', 'HTTP 200', '150 / 340 ms'])
        ->assertSee(Urls::to("sites/{$this->id}/settings", ['site' => $this->id]));

    $this->travel(90)->minutes();
    smCheck($this->monitor);
    $this->get(Urls::index(['site' => $this->id]))->assertOk()->assertSeeInOrder(['Up', 'Changes of state', 'Back after 1 hour 30 minutes', 'Down']);

    $this->get(Urls::index(['site' => 999999]))->assertNotFound();
});

test('the settings of a site are saved from the page, and what makes no sense is refused', function (): void {
    $url = Urls::to("sites/{$this->id}/settings", ['site' => $this->id]);

    $this->post($url, ['path' => '/health', 'scheme' => 'https', 'accepted_statuses' => '200, 503', 'body_text' => ' Shop ', 'origin_check' => '0', 'paused' => '0'])
        ->assertRedirect(Urls::index(['site' => $this->id]))
        ->assertSessionHas('site-monitor.status');

    $monitor = $this->monitor->refresh();
    expect($monitor->path)->toBe('/health')
        ->and($monitor->accepted_statuses)->toBe('200,503')
        ->and($monitor->body_text)->toBe('Shop')
        ->and($monitor->origin_check)->toBeFalse()
        ->and($monitor->paused)->toBeFalse()
        // Checked with them in the next round.
        ->and($monitor->next_check_at->lte(now()))->toBeTrue();

    foreach ([
        ['path' => 'health'],
        ['path' => '//other.example/'],
        ['path' => "/a\r\nHost: other.example"],
        ['path' => '/a b'],
        ['path' => ['a', 'list']],
        ['scheme' => 'ftp'],
        ['accepted_statuses' => 'all'],
        ['accepted_statuses' => '200-99'],
        ['accepted_statuses' => '600'],
        ['body_text' => str_repeat('a', 201)],
        ['paused' => 'maybe'],
    ] as $bad) {
        $this->post($url, $bad)->assertRedirect()->assertSessionHas('site-monitor.error');
    }

    // Nothing of that was saved, and an empty list of codes means the default again.
    expect($this->monitor->refresh()->path)->toBe('/health')->and($this->monitor->paused)->toBeFalse();

    $this->post($url, ['accepted_statuses' => '', 'body_text' => '', 'path' => ''])->assertSessionHas('site-monitor.status');
    expect($this->monitor->refresh()->accepted_statuses)->toBeNull()
        ->and($this->monitor->body_text)->toBeNull()
        ->and($this->monitor->path)->toBe('/')
        ->and((string) $this->monitor->statuses())->toBe('200-399,401,403');
});

test('a site is paused, resumed and checked from the page', function (): void {
    $this->post(Urls::to("sites/{$this->id}/pause"))->assertRedirect(Urls::index())->assertSessionHas('site-monitor.status');
    expect($this->monitor->refresh()->paused)->toBeTrue();

    // A paused site is not checked, also not when asked.
    $this->post(Urls::to("sites/{$this->id}/check"))->assertRedirect()->assertSessionHas('site-monitor.error');
    expect($this->web->calls)->toBeEmpty();

    $this->post(Urls::to("sites/{$this->id}/resume", ['embed' => 1]))->assertRedirect(Urls::index(['embed' => 1]));
    expect($this->monitor->refresh()->paused)->toBeFalse();

    // The queue of the tests works at once: the answer is there when the page comes back.
    $this->web->answers['shop.example'] = smAnswer(502);
    $this->post(Urls::to("sites/{$this->id}/check"))->assertRedirect()->assertSessionHas('site-monitor.status');

    expect($this->monitor->refresh()->last_status_code)->toBe(502)
        ->and(Check::query()->where('manual', true)->count())->toBe(1);

    smSite($this->server, 'blog.example', $this->dns);
    $this->post(Urls::to("servers/{$this->server->id}/check"))->assertRedirect()->assertSessionHas('site-monitor.status', '2 sites on web-one are being checked.');
    expect(Check::query()->count())->toBe(3);
});

test('the page refreshes while a check that was asked for is on its way', function (): void {
    Queue::fake();

    expect((string) $this->get(Urls::index())->getContent())->toContain('<meta http-equiv="refresh" content="60">');

    $this->post(Urls::to("sites/{$this->id}/check"))->assertRedirect();

    expect((string) $this->get(Urls::index())->getContent())->toContain('<meta http-equiv="refresh" content="4">')
        // The page of a site holds a form somebody may be typing in: it only refreshes while it waits for an answer.
        ->and((string) $this->get(Urls::index(['site' => $this->id]))->getContent())->toContain('<meta http-equiv="refresh" content="4">');

    Monitor::query()->update(['check_requested_at' => null]);
    expect((string) $this->get(Urls::index(['site' => $this->id]))->getContent())->not->toContain('http-equiv="refresh"');
});

test('who may only look at a project sees the page and changes nothing', function (): void {
    $this->actingAs(($this->viewer)());

    $this->get(Urls::index())->assertOk()->assertSee('shop.example')->assertDontSee('Check now')->assertDontSee('Pause');
    $this->get(Urls::index(['site' => $this->id]))->assertOk()->assertDontSee('Save settings')->assertSee('Changing them takes write access to the project.');
    $this->getJson(Urls::to('summary'))->assertOk()->assertJson(['sites' => 1, 'down' => 0]);

    $this->post(Urls::to("sites/{$this->id}/pause"))->assertForbidden();
    $this->post(Urls::to("sites/{$this->id}/resume"))->assertForbidden();
    $this->post(Urls::to("sites/{$this->id}/check"))->assertForbidden();
    $this->post(Urls::to("sites/{$this->id}/settings"), ['path' => '/x'])->assertForbidden();
    $this->post(Urls::to("servers/{$this->server->id}/check"))->assertForbidden();

    expect($this->monitor->refresh()->paused)->toBeFalse()->and($this->monitor->path)->toBe('/')->and($this->web->calls)->toBeEmpty();
});

test('the sites of other projects do not exist for a person', function (): void {
    $stranger = User::factory()->create();
    $project = Project::factory()->create();
    $project->users()->create(['user_id' => $stranger->id, 'role' => UserRole::OWNER]);
    $stranger->update(['current_project_id' => $project->id]);
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => $project->id, 'name' => 'theirs', 'ip' => '203.0.113.30']);
    $theirs = smSite($foreign, 'theirs.example', $this->dns);

    $this->get(Urls::index())->assertOk()->assertSee('shop.example')->assertDontSee('theirs.example')->assertDontSee('theirs');
    $this->get(Urls::index(['site' => $theirs->site_id]))->assertNotFound();
    $this->post(Urls::to("sites/{$theirs->site_id}/pause"))->assertNotFound();
    $this->post(Urls::to("sites/{$theirs->site_id}/check"))->assertNotFound();
    $this->post(Urls::to("sites/{$theirs->site_id}/settings"), ['paused' => '1'])->assertNotFound();
    $this->post(Urls::to("servers/{$foreign->id}/check"))->assertNotFound();
    $this->getJson(Urls::to('summary'))->assertJson(['sites' => 1]);

    expect($theirs->refresh()->paused)->toBeFalse()->and($this->web->calls)->toBeEmpty();

    $this->actingAs($stranger);
    $this->get(Urls::index())->assertOk()->assertSee('theirs.example')->assertDontSee('shop.example');
    $this->post(Urls::to("sites/{$this->id}/pause"))->assertNotFound();
});

test('the page is for people who are signed in', function (): void {
    auth()->logout();

    expect($this->get(Urls::index())->assertRedirect()->getContent())->not->toContain('shop.example');
    $this->post(Urls::to("sites/{$this->id}/pause"))->assertRedirect();
    $this->getJson(Urls::to('summary'))->assertUnauthorized();
    expect($this->monitor->refresh()->paused)->toBeFalse();
});

test('fifty sites stand below each other and nothing on the page is a column of a table', function (): void {
    $servers = [$this->server];

    foreach (range(2, 5) as $number) {
        $servers[] = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => "web-{$number}", 'ip' => "203.0.113.{$number}"]);
    }

    foreach (range(1, 49) as $number) {
        Site::factory()->create(['server_id' => $servers[$number % 5]->id, 'domain' => "a-rather-long-name-of-site-number-{$number}.customers.example"]);
    }

    app(Scheduler::class)->sync();
    $this->dns->fallback = [SM_CDN];
    $this->web->answers['*'] = fn (array $call) => str_contains($call['host'], '-7.') ? smAnswer(500) : smAnswer(200);
    Monitor::query()->get()->each(fn (Monitor $monitor) => smCheck($monitor, 2));

    $document = new DOMDocument;
    @$document->loadHTML((string) $this->get(Urls::index())->assertOk()->getContent());
    $page = new DOMXPath($document);

    expect($page->query('//li[@data-site]')->length)->toBe(50)
        ->and($page->query('//section[@data-server]')->length)->toBe(5)
        ->and($page->query('//li[@data-state="down"]')->length)->toBe(1)
        // What is down stands first in the list of its server.
        ->and($page->query('//li[@data-state="down"]/preceding-sibling::li')->length)->toBe(0)
        // No table, so no row that would need the window to be as wide as its cells.
        ->and($page->query('//table')->length)->toBe(0)
        // Each site is one entry of the list of its server, and every action in it is a form that is posted.
        ->and($page->query('//section[@data-server]/ul/li[@data-site]')->length)->toBe(50)
        ->and($page->query('//li[@data-site]//form[@method="POST"]')->length)->toBe(100)
        ->and($page->query('//li[@data-site]//form[not(input[@name="_token"])]')->length)->toBe(0)
        ->and($page->query('//script[@src]')->length)->toBe(0)
        // A day of every site: 24 cells in a strip of fixed width.
        ->and($page->query('//li[@data-site]//div[contains(@class, "history")]/span')->length)->toBe(50 * 24);
});

test('the page tells when nobody would hear of an outage', function (): void {
    $this->get(Urls::index())->assertOk()->assertDontSee('has no notification channel');

    $this->notificationChannel->delete();
    $this->get(Urls::index())->assertOk()->assertSee('has no notification channel: nobody is told when one of its sites goes down.');
});

test('the navigation script goes on the pages of vito, not on the page itself, and can be switched off', function (): void {
    $page = $this->get('/servers')->assertOk();
    expect((string) $page->getContent())->toContain(InjectNavigation::MARKER)->toContain('/site-monitor/assets/');

    preg_match('/<script src="([^"]+site-monitor[^"]+navigation\.js)"/', (string) $page->getContent(), $match);
    $this->get($match[1])->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
    $this->get('/site-monitor/assets/0123456789/other.js')->assertNotFound();

    expect((string) $this->get(Urls::index())->getContent())->not->toContain(InjectNavigation::MARKER)
        ->and(Urls::inVito())->toEndWith('/servers?site-monitor=all');

    config(['site-monitor.vito_navigation' => false]);
    expect((string) $this->get('/servers')->getContent())->not->toContain(InjectNavigation::MARKER)
        ->and(Urls::inVito())->toBe(Urls::index());
});

test('the number in the navigation is the number of sites that are down', function (): void {
    $blog = smSite($this->server, 'blog.example', $this->dns);
    $this->web->answers['blog.example'] = smAnswer(500);
    smCheck($blog, 2);
    smCheck($this->monitor);

    $this->getJson(Urls::to('summary'))->assertOk()->assertExactJson(['sites' => 2, 'down' => 1]);
});

test('the feature of a server opens the page, and starting the plugin twice does no harm', function (): void {
    (new Plugin)->boot();

    expect(config('server.features.site-monitor.label'))->toBe('Site Monitor')
        ->and((new OpenMonitor($this->server))->form()?->toArray())->toBeArray()
        ->and((new OpenMonitor($this->server))->active())->toBeTrue();
});
