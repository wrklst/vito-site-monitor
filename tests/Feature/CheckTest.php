<?php

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Checker;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Guard;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Resolver;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Result;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Check;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    $this->web = new SmTransport;
    $this->dns = new SmResolver;
    app()->instance(Transport::class, $this->web);
    app()->instance(Resolver::class, $this->dns);

    $this->server->update(['name' => 'web-one', 'ip' => SM_SERVER, 'local_ip' => null]);
    $this->site->update(['domain' => 'shop.example', 'aliases' => ['www.shop.example'], 'ssl_enabled' => true]);
    $this->dns->hosts = ['shop.example' => [SM_SERVER], 'www.shop.example' => [SM_SERVER]];

    app(Scheduler::class)->sync();
    $this->monitor = Monitor::query()->where('site_id', $this->site->id)->firstOrFail();
});

test('a site that answers is up, and the check writes down what it saw', function (): void {
    $expires = now()->addDays(60)->getTimestamp();
    $this->web->answers['shop.example'] = smAnswer(200, expires: $expires, ttfb: 140, total: 210);

    $monitor = smCheck($this->monitor);
    $check = Check::query()->firstOrFail();

    expect($monitor->state())->toBe('up')
        ->and($monitor->last_status_code)->toBe(200)
        ->and($monitor->last_ttfb_ms)->toBe(140)
        ->and($monitor->last_total_ms)->toBe(210)
        ->and($monitor->last_final_url)->toBe('https://shop.example/')
        ->and($monitor->certificate_expires_at->getTimestamp())->toBe($expires)
        ->and($monitor->certificateDaysLeft())->toBe(59)
        ->and($check->ok)->toBeTrue()
        ->and($check->reason)->toBe(Result::OK)
        // The name points at the server, so the server was asked: no second request.
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_SAME)
        ->and($this->web->asked())->toBe(['https://shop.example/ @ '.SM_SERVER])
        ->and($this->web->calls[0]['verify'])->toBeTrue()
        ->and($this->web->calls[0]['agent'])->toStartWith('Vito-Site-Monitor/')->not->toContain('@')
        ->and($this->web->calls[0]['timeout'])->toBeLessThanOrEqual(10)
        ->and($this->web->calls[0]['max'])->toBe(262144);
});

test('a login wall, a closed site and a redirect are answers', function (int $status): void {
    $this->web->answers['shop.example'] = smAnswer($status);

    expect(smCheck($this->monitor)->last_ok)->toBeTrue();
})->with([204, 301, 401, 403]);

test('errors of the server and missing pages are failures', function (int $status): void {
    $this->web->answers['shop.example'] = smAnswer($status);
    $monitor = smCheck($this->monitor);

    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::HTTP_STATUS)
        ->and($monitor->last_error)->toBe("HTTP {$status}")
        ->and($monitor->state())->toBe('failing');
})->with([500, 502, 503, 404, 429]);

test('no answer is a failure, with the reason', function (int $errno, string $reason): void {
    $this->web->answers['shop.example'] = smError($errno, 'what curl said');
    $monitor = smCheck($this->monitor);

    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe($reason)
        ->and($monitor->last_status_code)->toBeNull()
        ->and($monitor->last_error)->toContain('what curl said');
})->with([
    'timeout' => [28, Result::TIMEOUT],
    'connection refused' => [7, Result::CONNECTION],
    'connection reset' => [56, Result::CONNECTION],
    'empty reply' => [52, Result::CONNECTION],
    'tls handshake' => [35, Result::TLS],
    'certificate not accepted' => [60, Result::CERTIFICATE],
    'something else' => [3, Result::ERROR],
]);

test('a name that does not resolve is a failure of dns, and the server is asked directly', function (): void {
    $this->dns->hosts = [];
    $monitor = smCheck($this->monitor);

    expect($monitor->last_reason)->toBe(Result::DNS)
        ->and($monitor->last_error)->toContain('shop.example does not resolve')
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_OK)
        ->and($this->web->asked())->toBe(['https://shop.example/ @ '.SM_SERVER]);
});

test('the error pages of wordpress are failures even with status 200, and the check says so', function (string $text, string $named): void {
    $this->web->answers['shop.example'] = smAnswer(200, smWordPressError($text));
    $monitor = smCheck($this->monitor);

    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::WORDPRESS_ERROR)
        ->and($monitor->last_error)->toBe("HTTP 200, but the page is the WordPress error page \"{$named}\"");
})->with([
    ['There has been a critical error on this website.', 'There has been a critical error on this website'],
    ['Error establishing a database connection', 'Error establishing a database connection'],
    ['Es gab einen kritischen Fehler auf deiner Website.', 'Es gab einen kritischen Fehler auf deiner Website'],
    ['Fehler beim Aufbau einer Datenbankverbindung', 'Fehler beim Aufbau einer Datenbankverbindung'],
]);

test('with status 500 the wordpress error page is named as well', function (): void {
    $this->web->answers['shop.example'] = smAnswer(500, smWordPressError());

    expect(smCheck($this->monitor)->last_error)->toBe('HTTP 500 with the WordPress error page "There has been a critical error on this website"');
});

test('a long page that only writes about the error is no error page', function (): void {
    $this->web->answers['shop.example'] = smAnswer(200, '<html><body><h1>How to fix "Error establishing a database connection"</h1>'.str_repeat('<p>Some paragraph of an article.</p>', 800).'</body></html>');

    expect(smCheck($this->monitor)->last_ok)->toBeTrue();
});

test('the owner decides which status codes are fine for a site', function (): void {
    $this->web->answers['shop.example'] = smAnswer(503, '<html>We are rebuilding the shop.</html>');
    expect(smCheck($this->monitor)->last_ok)->toBeFalse();

    app(SiteSettings::class)->apply($this->monitor, ['accepted_statuses' => '200-399, 503']);
    $monitor = smCheck($this->monitor);

    expect($monitor->accepted_statuses)->toBe('200-399,503')
        ->and($monitor->last_ok)->toBeTrue()
        ->and($monitor->state())->toBe('up');

    // And what was fine by default is not when it is not on the list.
    $this->web->answers['shop.example'] = smAnswer(403);
    expect(smCheck($this->monitor)->last_ok)->toBeFalse();
});

test('a text the page has to contain is looked for', function (): void {
    app(SiteSettings::class)->apply($this->monitor, ['body_text' => 'Add to cart']);

    $this->web->answers['shop.example'] = smAnswer(200, '<html><button>ADD TO CART</button></html>');
    expect(smCheck($this->monitor)->last_ok)->toBeTrue();

    $this->web->answers['shop.example'] = smAnswer(200, '<html>Nothing here</html>');
    $monitor = smCheck($this->monitor);

    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::BODY_MISSING)
        ->and($monitor->last_error)->toBe('HTTP 200, but the text "Add to cart" is not in the answer');
});

test('the path and the scheme of a site are what is asked for', function (): void {
    app(SiteSettings::class)->apply($this->monitor, ['path' => '/health?full=1', 'scheme' => 'http']);
    smCheck($this->monitor);

    expect($this->web->asked())->toBe(['http://shop.example/health?full=1 @ '.SM_SERVER]);
});

test('redirects are followed, each to an address that was looked up and vetted', function (): void {
    $this->dns->hosts['pay.example'] = [SM_CDN];
    $this->web->answers['shop.example'] = smAnswer(301, '', 'https://www.shop.example/start');
    $this->web->answers['www.shop.example'] = smAnswer(302, '', '//pay.example/in?from=shop');
    $this->web->answers['pay.example'] = smAnswer(200, total: 300);

    $monitor = smCheck($this->monitor);

    expect($monitor->last_ok)->toBeTrue()
        ->and($monitor->last_status_code)->toBe(200)
        ->and($monitor->last_final_url)->toBe('https://pay.example/in?from=shop')
        // The time of all three requests.
        ->and($monitor->last_total_ms)->toBe(180 + 180 + 300)
        ->and($this->web->asked())->toBe(['https://shop.example/ @ '.SM_SERVER, 'https://www.shop.example/start @ '.SM_SERVER, 'https://pay.example/in?from=shop @ '.SM_CDN]);
});

test('a redirect to an internal address is not followed, whatever name it hides behind', function (string $location, array $hosts): void {
    $this->dns->hosts += $hosts;
    $this->web->answers['shop.example'] = smAnswer(302, '', $location);

    $monitor = smCheck($this->monitor);

    // The site answered with a redirect; that stands. Nothing was sent anywhere else.
    expect($this->web->asked())->toBe(['https://shop.example/ @ '.SM_SERVER])
        ->and($monitor->last_ok)->toBeTrue()
        ->and($monitor->last_status_code)->toBe(302)
        ->and($monitor->last_error)->toContain('the redirect was not followed');
})->with([
    'loopback' => ['http://127.0.0.1:8080/admin', []],
    'cloud metadata' => ['http://169.254.169.254/latest/meta-data/', []],
    'a private address' => ['https://10.0.0.5/', []],
    'a name for a private address' => ['https://intranet.example/', ['intranet.example' => ['192.168.1.20']]],
    'a name for loopback' => ['https://local.example/', ['local.example' => ['127.0.0.1']]],
    'ipv6 loopback' => ['http://[::1]/', []],
    'an ipv4 address written as ipv6' => ['http://[::ffff:10.0.0.5]/', []],
    // The address of a server of Vito is only for the names of the site that is checked.
    'another name for the server' => ['https://other.example/', ['other.example' => [SM_SERVER]]],
    'the server on another port' => ['https://shop.example:8443/', []],
]);

test('other schemes and credentials in a redirect lead nowhere', function (): void {
    $this->web->answers['shop.example'] = smAnswer(302, '', 'file:///etc/passwd');
    expect(smCheck($this->monitor)->last_status_code)->toBe(302)
        ->and($this->web->calls)->toHaveCount(1);

    // A user name and a password in an address are never sent on.
    $this->dns->hosts['pay.example'] = [SM_CDN];
    $this->web->answers['shop.example'] = smAnswer(302, '', 'https://user:secret@pay.example/in#top');
    smCheck($this->monitor);

    expect(end($this->web->calls)['url'])->toBe('https://pay.example/in');
});

test('redirects without end are a failure', function (): void {
    $this->web->answers['shop.example'] = smAnswer(302, '', 'https://www.shop.example/');
    $this->web->answers['www.shop.example'] = smAnswer(302, '', 'https://shop.example/');

    $monitor = smCheck($this->monitor);

    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::REDIRECT)
        ->and($this->web->calls)->toHaveCount(6);
});

test('a site whose name resolves to an internal address that is no server of vito is not requested', function (string $address): void {
    $this->dns->hosts['shop.example'] = [$address];
    $monitor = smCheck($this->monitor);

    expect($this->web->calls)->toBeEmpty()
        ->and($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::BLOCKED);
})->with(['127.0.0.1', '10.1.2.3', '169.254.169.254', '192.168.0.1', '::1', '0.0.0.0']);

test('a shared load balancer is pinned without a hostname entry', function (): void {
    config(['site-monitor.trusted_load_balancer_ips' => ['10.0.3.5', '10.0.3.6']]);
    app(SiteSettings::class)->apply($this->monitor, ['origin_check' => false]);
    $this->dns->hosts['shop.example'] = ['10.0.3.7', '10.0.3.6', '10.0.3.5'];

    expect(smCheck($this->monitor)->last_ok)->toBeTrue()
        ->and($this->web->asked())->toBe(['https://shop.example/ @ 10.0.3.6']);
});

test('shared and per-host addresses combine within the site and port restrictions', function (): void {
    config([
        'site-monitor.trusted_load_balancer_ips' => ['10.0.3.5', 'fd00::5'],
        'site-monitor.load_balancer_ips' => ['shop.example' => ['10.0.1.5']],
    ]);
    $guard = new Guard;
    $names = ['shop.example', 'www.shop.example'];

    expect($guard->allows('shop.example', '10.0.3.5', 443, $names))->toBeTrue()
        ->and($guard->allows('shop.example', '10.0.1.5', 443, $names))->toBeTrue()
        ->and($guard->allows('www.shop.example', 'fd00:0::5', 80, $names))->toBeTrue()
        ->and($guard->allows('www.shop.example', '10.0.1.5', 443, $names))->toBeFalse()
        ->and($guard->allows('other.example', '10.0.3.5', 443, $names))->toBeFalse()
        ->and($guard->allows('shop.example', '10.0.3.5', 8080, $names))->toBeFalse();
});

test('a single IP works in either setting and hostname keys are case insensitive', function (): void {
    config([
        'site-monitor.trusted_load_balancer_ips' => '172.16.0.5',
        'site-monitor.load_balancer_ips' => ['Shop.Example' => '192.168.0.5'],
    ]);
    $guard = new Guard;

    expect($guard->allows('shop.example', '172.16.0.5', 443, ['shop.example']))->toBeTrue()
        ->and($guard->allows('SHOP.EXAMPLE', '192.168.0.5', 443, ['shop.example']))->toBeTrue();
});

test('the shared list ignores ranges, invalid entries and local destinations', function (): void {
    config(['site-monitor.trusted_load_balancer_ips' => [
        '10.1.2.0/24', '*', null, ['10.1.2.9'], '127.0.0.1', '169.254.169.254', '::1', 'fe80::1', '::ffff:127.0.0.1',
    ]]);
    $this->dns->hosts['shop.example'] = ['10.1.2.9', '127.0.0.1', '169.254.169.254', '::1', 'fe80::1', '::ffff:127.0.0.1'];

    expect(smCheck($this->monitor)->last_reason)->toBe(Result::BLOCKED)
        ->and($this->web->calls)->toBeEmpty();
});

test('the first eligible load balancer IP is pinned for the configured hostname', function (string $address): void {
    config(['site-monitor.load_balancer_ips' => ['shop.example' => ['10.1.2.3', '10.1.2.4', 'fd00::5']]]);
    app(SiteSettings::class)->apply($this->monitor, ['origin_check' => false]);
    $this->dns->hosts['shop.example'] = ['10.1.2.9', $address];

    expect(smCheck($this->monitor)->last_ok)->toBeTrue()
        ->and($this->web->asked())->toBe(['https://shop.example/ @ '.$address]);
})->with(['10.1.2.3', '10.1.2.4', 'fd00::5']);

test('load balancer IPs are scoped to one name and cannot authorize local destinations', function (string $address): void {
    config(['site-monitor.load_balancer_ips' => [
        'staging.example' => ['10.1.2.9'],
        'shop.example' => ['10.1.2.0/24', '127.0.0.1', '169.254.169.254', '::1', 'fe80::1', '::ffff:127.0.0.1'],
    ]]);
    $this->dns->hosts['shop.example'] = [$address];

    expect(smCheck($this->monitor)->last_reason)->toBe(Result::BLOCKED)
        ->and($this->web->calls)->toBeEmpty();
})->with(['10.1.2.9', '127.0.0.1', '169.254.169.254', '::1', 'fe80::1', '::ffff:127.0.0.1']);

test('a server of vito in a private network is requested, and a server record that names this machine is not', function (): void {
    $this->server->update(['ip' => '10.20.0.5']);
    $this->dns->hosts['shop.example'] = ['10.20.0.5'];

    expect(smCheck($this->monitor)->last_ok)->toBeTrue()
        ->and($this->web->asked())->toBe(['https://shop.example/ @ 10.20.0.5']);

    $this->web->calls = [];
    $this->server->update(['ip' => '127.0.0.1']);
    $this->dns->hosts['shop.example'] = ['127.0.0.1'];
    smCheck($this->monitor);

    expect($this->web->calls)->toBeEmpty();
});

test('the server is not asked directly at an address that never is a server', function (string $address): void {
    $this->server->update(['ip' => $address]);
    $this->dns->hosts['shop.example'] = [SM_CDN];
    $monitor = smCheck($this->monitor);

    expect($this->web->asked())->toBe(['https://shop.example/ @ '.SM_CDN])
        ->and($monitor->last_ok)->toBeTrue()
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_UNREACHABLE);
})->with(['127.0.0.1', '169.254.169.254', '::1', '0.0.0.0', 'fe80::1', '224.0.0.1', 'ff02::1', '::ffff:127.0.0.1']);

test('a status the owner accepts for a site is accepted from the server behind the cdn too', function (): void {
    // A site that shows its own maintenance page on purpose, through a CDN: 503 from both.
    $this->dns->hosts['shop.example'] = [SM_CDN];
    $this->web->answers['shop.example@'.SM_CDN] = smAnswer(503);
    $this->web->answers['shop.example@'.SM_SERVER] = smAnswer(503);
    $this->monitor->update(['accepted_statuses' => '200-399,503']);

    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeTrue()
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_OK);

    // Another failure of the server still counts.
    $this->web->answers['shop.example@'.SM_SERVER] = smAnswer(500);
    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::ORIGIN);
});

test('behind a cdn the server is asked directly, which tells the site from what is in front of it', function (): void {
    $this->dns->hosts['shop.example'] = [SM_CDN];

    // Both answer.
    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeTrue()
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_OK)
        ->and($this->web->asked())->toBe(['https://shop.example/ @ '.SM_CDN, 'https://shop.example/ @ '.SM_SERVER])
        // The server may show a certificate only the CDN accepts.
        ->and($this->web->calls[1]['verify'])->toBeFalse();

    // The CDN fails, the server is fine.
    $this->web->answers['shop.example@'.SM_CDN] = smAnswer(502);
    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::HTTP_STATUS)
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_OK)
        ->and($monitor->last_origin_status_code)->toBe(200);

    // The CDN still answers from its cache, the server fails.
    $this->web->answers['shop.example@'.SM_CDN] = smAnswer(200);
    $this->web->answers['shop.example@'.SM_SERVER] = smAnswer(500, smWordPressError());
    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_reason)->toBe(Result::ORIGIN)
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_ERROR)
        ->and($monitor->last_error)->toBe('The site answers HTTP 200 through what is in front of it, but the server itself answers HTTP 500 with the WordPress error page "There has been a critical error on this website"');

    // Both fail.
    $this->web->answers['shop.example@'.SM_CDN] = smAnswer(522);
    $this->web->answers['shop.example@'.SM_SERVER] = smError(7, 'Connection refused');
    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeFalse()
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_UNREACHABLE)
        ->and($monitor->last_origin_error)->toContain('Connection refused');

    // A server that only lets its CDN in is no outage while the site answers.
    $this->web->answers['shop.example@'.SM_CDN] = smAnswer(200);
    $this->web->answers['shop.example@'.SM_SERVER] = smError(28, 'Connection timed out');
    $monitor = smCheck($this->monitor);
    expect($monitor->last_ok)->toBeTrue()
        ->and($monitor->last_origin)->toBe(Checker::ORIGIN_UNREACHABLE);
});

test('the server is not asked directly where that is switched off, and unencrypted where vito has no certificate', function (): void {
    $this->dns->hosts['shop.example'] = [SM_CDN];
    $this->site->update(['ssl_enabled' => false]);
    smCheck($this->monitor);

    expect($this->web->asked())->toBe(['https://shop.example/ @ '.SM_CDN, 'http://shop.example/ @ '.SM_SERVER]);

    $this->web->calls = [];
    app(SiteSettings::class)->apply($this->monitor, ['origin_check' => false]);

    expect(smCheck($this->monitor)->last_origin)->toBe(Checker::ORIGIN_SKIPPED)
        ->and($this->web->asked())->toBe(['https://shop.example/ @ '.SM_CDN]);
});

test('a redirect of the server is not followed when it is asked directly', function (): void {
    $this->dns->hosts['shop.example'] = [SM_CDN];
    $this->web->answers['shop.example@'.SM_SERVER] = smAnswer(301, '', 'https://www.shop.example/');

    expect(smCheck($this->monitor)->last_origin)->toBe(Checker::ORIGIN_OK)
        ->and($this->web->calls)->toHaveCount(2);
});

test('a site is never checked twice at the same time', function (): void {
    // Somebody is checking it.
    $lock = Cache::lock("site-monitor:site:{$this->monitor->id}", 60);
    expect($lock->get())->toBeTrue()
        ->and(app(Checker::class)->check($this->monitor->id))->toBeNull()
        ->and($this->web->calls)->toBeEmpty()
        ->and(Check::query()->count())->toBe(0);

    $lock->release();

    // A check that is asked for while one runs: the request of the first is still under way.
    $inner = 'not asked';
    $this->web->answers['shop.example'] = function () use (&$inner) {
        $inner = app(Checker::class)->check($this->monitor->id);

        return smAnswer();
    };

    expect(app(Checker::class)->check($this->monitor->id))->toBeInstanceOf(Check::class)
        ->and($inner)->toBeNull()
        ->and(Check::query()->count())->toBe(1)
        ->and($this->web->calls)->toHaveCount(1);
});

test('a site that vito no longer has is forgotten instead of checked', function (): void {
    $id = $this->monitor->id;
    $this->site->delete();

    expect(app(Checker::class)->check($id))->toBeNull()
        ->and(Monitor::query()->find($id))->toBeNull()
        ->and($this->web->calls)->toBeEmpty();
});

test('every server of vito counts as managed, with both of its addresses', function (): void {
    Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'ip' => SM_CDN, 'local_ip' => '10.9.9.9']);
    $this->dns->hosts['shop.example'] = ['10.9.9.9'];

    expect(smCheck($this->monitor)->last_reason)->not->toBe(Result::BLOCKED)
        ->and($this->web->calls[0]['address'])->toBe('10.9.9.9');
});
