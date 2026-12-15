<?php

use App\Enums\UserRole;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Resolver;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Jobs\CheckSiteJob;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-03-02 10:00:00');
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    $this->web = new SmTransport;
    $this->dns = new SmResolver;
    app()->instance(Transport::class, $this->web);
    app()->instance(Resolver::class, $this->dns);
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->server->update(['name' => 'web-one', 'ip' => SM_SERVER, 'local_ip' => null]);
    $this->site->update(['domain' => 'shop.example', 'aliases' => [], 'ssl_enabled' => true]);
    $this->dns->hosts = ['shop.example' => [SM_SERVER]];

    app(Scheduler::class)->sync();
    $this->monitor = Monitor::query()->where('site_id', $this->site->id)->firstOrFail();
    $this->project = "/api/projects/{$this->server->project_id}/site-monitor";
    $this->one = "{$this->project}/sites/{$this->site->id}";
});

test('the states of all sites of a project are listed by server', function (): void {
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two', 'ip' => '203.0.113.20']);
    $blog = smSite($second, 'blog.example', $this->dns);
    $this->web->answers['shop.example'] = smAnswer(200, expires: now()->addDays(40)->addHour()->getTimestamp(), ttfb: 150, total: 340);
    $this->web->answers['blog.example'] = smAnswer(500);
    smCheck($this->monitor);
    smCheck($blog, 2);

    $this->getJson($this->project)
        ->assertOk()
        ->assertJsonPath('summary', ['sites' => 2, 'up' => 1, 'down' => 1, 'failing' => 0, 'paused' => 0, 'never' => 0])
        ->assertJsonCount(2, 'servers')
        ->assertJsonPath('servers.0.name', 'web-one')
        ->assertJsonPath('servers.0.sites.0.site_id', $this->site->id)
        ->assertJsonPath('servers.0.sites.0.domain', 'shop.example')
        ->assertJsonPath('servers.0.sites.0.url', 'https://shop.example/')
        ->assertJsonPath('servers.0.sites.0.state', 'up')
        ->assertJsonPath('servers.0.sites.0.down_since', null)
        ->assertJsonPath('servers.0.sites.0.last_check.ok', true)
        ->assertJsonPath('servers.0.sites.0.last_check.status_code', 200)
        ->assertJsonPath('servers.0.sites.0.last_check.ttfb_ms', 150)
        ->assertJsonPath('servers.0.sites.0.last_check.total_ms', 340)
        ->assertJsonPath('servers.0.sites.0.last_check.origin', 'same')
        ->assertJsonPath('servers.0.sites.0.certificate.days_left', 40)
        ->assertJsonPath('servers.0.sites.0.settings', ['paused' => false, 'scheme' => 'https', 'path' => '/', 'accepted_statuses' => null, 'accepted_statuses_in_effect' => '200-399,401,403', 'body_text' => null, 'origin_check' => true])
        ->assertJsonPath('servers.1.name', 'web-two')
        ->assertJsonPath('servers.1.sites.0.state', 'down')
        ->assertJsonPath('servers.1.sites.0.down_since', now()->toIso8601String())
        ->assertJsonPath('servers.1.sites.0.consecutive_failures', 2)
        ->assertJsonPath('servers.1.sites.0.last_check.reason', 'http_status')
        ->assertJsonPath('servers.1.sites.0.last_check.message', 'HTTP 500');

    // The same for one server.
    $this->getJson("/api/projects/{$this->server->project_id}/servers/{$second->id}/site-monitor")
        ->assertOk()
        ->assertJsonPath('summary.sites', 1)
        ->assertJsonPath('summary.down', 1)
        ->assertJsonCount(1, 'servers')
        ->assertJsonPath('servers.0.sites.0.domain', 'blog.example');

    $this->getJson("{$this->project}/events")
        ->assertOk()
        ->assertJsonCount(1, 'events')
        ->assertJsonPath('events.0.type', 'down')
        ->assertJsonPath('events.0.domain', 'blog.example')
        ->assertJsonPath('events.0.detail', 'HTTP 500');
});

test('a site that was just added is in the list without waiting for a round', function (): void {
    Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'new.example']);

    $this->getJson($this->project)->assertOk()->assertJsonPath('summary.sites', 2)->assertJsonPath('servers.0.sites.0.state', 'never');
});

test('one site comes with its history', function (): void {
    $this->web->answers['shop.example'] = [smAnswer(200), smAnswer(503), smAnswer(503), smAnswer(200)];
    smCheck($this->monitor, 3);
    $this->travel(2)->hours();
    smCheck($this->monitor);

    $this->getJson($this->one)
        ->assertOk()
        ->assertJsonPath('domain', 'shop.example')
        ->assertJsonPath('state', 'up')
        ->assertJsonCount(24, 'last_day')
        ->assertJsonPath('last_day.21', ['from' => '2026-03-02T10:00:00+00:00', 'ok' => 1, 'failed' => 2])
        ->assertJsonPath('last_day.23', ['from' => '2026-03-02T12:00:00+00:00', 'ok' => 1, 'failed' => 0])
        ->assertJsonCount(4, 'checks')
        ->assertJsonPath('checks.0.ok', true)
        ->assertJsonPath('checks.1.status_code', 503)
        ->assertJsonPath('checks.1.message', 'HTTP 503')
        ->assertJsonCount(2, 'events')
        ->assertJsonPath('events.0.type', 'up')
        ->assertJsonPath('events.0.down_seconds', 7200)
        ->assertJsonPath('events.1.type', 'down');

    $this->getJson("{$this->one}?checks=2")->assertOk()->assertJsonCount(2, 'checks');
    $this->getJson("{$this->project}/sites/999999")->assertNotFound();
});

test('settings are changed over the api, only what is sent', function (): void {
    $this->putJson($this->one, ['accepted_statuses' => '200-399,503', 'path' => '/health'])
        ->assertOk()
        ->assertJsonPath('settings.accepted_statuses', '200-399,503')
        ->assertJsonPath('settings.path', '/health')
        ->assertJsonPath('settings.paused', false);

    $this->putJson($this->one, ['paused' => true])
        ->assertOk()
        ->assertJsonPath('state', 'paused')
        ->assertJsonPath('settings.path', '/health')
        ->assertJsonPath('next_check_at', null);

    $this->putJson($this->one, ['body_text' => 'Welcome', 'origin_check' => false, 'scheme' => 'http', 'paused' => false, 'accepted_statuses' => null])
        ->assertOk()
        ->assertJsonPath('settings', ['paused' => false, 'scheme' => 'http', 'path' => '/health', 'accepted_statuses' => null, 'accepted_statuses_in_effect' => '200-399,401,403', 'body_text' => 'Welcome', 'origin_check' => false]);

    foreach ([['path' => 'no-slash'], ['accepted_statuses' => 'fine'], ['scheme' => 'gopher'], ['paused' => 'perhaps'], ['origin_check' => ['a']], ['path' => "/x\nHost: y"]] as $bad) {
        $this->putJson($this->one, $bad)->assertStatus(422)->assertJsonStructure(['message']);
    }

    expect($this->monitor->refresh()->path)->toBe('/health')->and($this->monitor->scheme)->toBe('http');
});

test('a check is asked for over the api and answers at once', function (): void {
    Queue::fake();

    $this->postJson("{$this->one}/check")->assertStatus(202)->assertJsonPath('last_check', null);
    Queue::assertPushed(CheckSiteJob::class, fn (CheckSiteJob $job): bool => $job->monitorId === $this->monitor->id && $job->manual);

    $this->putJson($this->one, ['paused' => true])->assertOk();
    $this->postJson("{$this->one}/check")->assertStatus(409)->assertJsonStructure(['message']);
    Queue::assertPushed(CheckSiteJob::class, 1);
});

test('with a queue that works the check has been made when the site is asked for again', function (): void {
    $this->web->answers['shop.example'] = smAnswer(502);
    $this->postJson("{$this->one}/check")->assertStatus(202);

    $this->getJson($this->one)->assertOk()->assertJsonPath('last_check.status_code', 502)->assertJsonPath('checks.0.manual', true)->assertJsonPath('state', 'failing');
});

test('a key that may only read changes nothing and starts nothing', function (): void {
    Sanctum::actingAs($this->user, ['read']);

    $this->getJson($this->project)->assertOk();
    $this->getJson($this->one)->assertOk();
    $this->getJson("{$this->project}/events")->assertOk();
    $this->getJson("/api/projects/{$this->server->project_id}/servers/{$this->server->id}/site-monitor")->assertOk();
    $this->putJson($this->one, ['paused' => true])->assertForbidden();
    $this->postJson("{$this->one}/check")->assertForbidden();

    expect($this->monitor->refresh()->paused)->toBeFalse()->and($this->web->calls)->toBeEmpty();
});

test('who may only look at a project reads and changes nothing, whatever the key may do', function (): void {
    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    Sanctum::actingAs($member, ['read', 'write']);

    $this->getJson($this->project)->assertOk()->assertJsonPath('summary.sites', 1);
    $this->getJson($this->one)->assertOk();
    $this->putJson($this->one, ['paused' => true])->assertForbidden();
    $this->postJson("{$this->one}/check")->assertForbidden();

    expect($this->monitor->refresh()->paused)->toBeFalse()->and($this->web->calls)->toBeEmpty();
});

test('other projects are out of reach', function (): void {
    $stranger = User::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => Project::factory()->create()->id, 'ip' => '203.0.113.30']);
    $theirs = smSite($foreign, 'theirs.example', $this->dns);

    // Their project is not ours to see.
    $this->getJson("/api/projects/{$foreign->project_id}/site-monitor")->assertForbidden();
    $this->getJson("/api/projects/{$foreign->project_id}/site-monitor/sites/{$theirs->site_id}")->assertForbidden();
    $this->getJson("/api/projects/{$foreign->project_id}/servers/{$foreign->id}/site-monitor")->assertForbidden();

    // And their sites and servers are not part of ours.
    $this->getJson("{$this->project}/sites/{$theirs->site_id}")->assertNotFound();
    $this->putJson("{$this->project}/sites/{$theirs->site_id}", ['paused' => true])->assertNotFound();
    $this->postJson("{$this->project}/sites/{$theirs->site_id}/check")->assertNotFound();
    $this->getJson("/api/projects/{$this->server->project_id}/servers/{$foreign->id}/site-monitor")->assertNotFound();
    $this->getJson($this->project)->assertOk()->assertJsonPath('summary.sites', 1);

    expect($theirs->refresh()->paused)->toBeFalse()->and($this->web->calls)->toBeEmpty();

    // Somebody who is in no project at all.
    Sanctum::actingAs(User::factory()->create(), ['read', 'write']);
    $this->getJson($this->project)->assertForbidden();
    $this->putJson($this->one, ['paused' => true])->assertForbidden();
});

test('without a key there is no answer', function (): void {
    app('auth')->forgetGuards();

    $this->getJson($this->project)->assertUnauthorized();
    $this->putJson($this->one, ['paused' => true])->assertUnauthorized();
    $this->postJson("{$this->one}/check")->assertUnauthorized();
});
