<?php

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Guard;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Judge;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Probe;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\StatusCodes;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;

test('lists of status codes are read, tidied and refused where they are none', function (): void {
    $codes = StatusCodes::parse(' 503, 200-399 ;401 403');

    expect((string) $codes)->toBe('200-399,401,403,503')
        ->and($codes->accepts(200))->toBeTrue()
        ->and($codes->accepts(399))->toBeTrue()
        ->and($codes->accepts(400))->toBeFalse()
        ->and($codes->accepts(503))->toBeTrue()
        ->and($codes->accepts(500))->toBeFalse()
        ->and((string) StatusCodes::standard())->toBe('200-399,401,403');

    foreach (['', 'all', '200-', '99', '600', '300-200', '2xx', '200,,x', '-200', '200-300-400'] as $text) {
        expect(StatusCodes::parse($text))->toBeNull();
    }
});

test('by default 2xx and 3xx, 401 and 403 are fine and nothing else', function (int $status, bool $fine): void {
    expect((new Judge)->judge($status, '', StatusCodes::standard())[0])->toBe($fine);
})->with([[200, true], [204, true], [301, true], [304, true], [401, true], [403, true], [400, false], [404, false], [410, false], [429, false], [500, false], [502, false], [503, false], [504, false]]);

test('only public addresses count as public', function (string $address, bool $public): void {
    expect(Guard::isPublic($address))->toBe($public);
})->with([
    ['9.9.9.9', true],
    ['2620:fe::fe', true],
    ['127.0.0.1', false],
    ['127.8.8.8', false],
    ['0.0.0.0', false],
    ['10.0.0.1', false],
    ['172.16.5.5', false],
    ['192.168.1.1', false],
    ['169.254.169.254', false],
    ['100.64.0.1', false],
    ['198.18.0.1', false],
    ['203.0.113.10', false],
    ['224.0.0.1', false],
    ['255.255.255.255', false],
    ['::1', false],
    ['::', false],
    ['fe80::1', false],
    ['fc00::1', false],
    ['fd12:3456::1', false],
    ['ff02::1', false],
    ['::ffff:127.0.0.1', false],
    ['::ffff:10.0.0.1', false],
    ['::ffff:9.9.9.9', true],
    ['64:ff9b::a00:1', false],
    ['2002:a00:1::1', false],
    ['2001:db8::1', false],
    ['not an address', false],
    ['', false],
]);

test('only http and https addresses with a plain host are requested, and never with credentials', function (): void {
    expect(Probe::target('https://shop.example/'))->toBe(['https://shop.example/', 'https', 'shop.example', 443])
        ->and(Probe::target('HTTP://Shop.Example'))->toBe(['http://shop.example/', 'http', 'shop.example', 80])
        ->and(Probe::target('https://shop.example:8443/a?b=c#d'))->toBe(['https://shop.example:8443/a?b=c', 'https', 'shop.example', 8443])
        ->and(Probe::target('https://user:secret@shop.example/a')[0])->toBe('https://shop.example/a')
        ->and(Probe::target('http://[::1]:8080/')[2])->toBe('[::1]');

    foreach (['', 'ftp://shop.example/', 'file:///etc/passwd', 'gopher://shop.example/', 'javascript:alert(1)', '//shop.example/', '/only/a/path', 'https://', 'https:///path',
        "https://shop.example/\r\nHost: other.example", 'https://shop.example/a b', 'https://shop example/', 'https://shop.example\\@other.example/', 'https://'.str_repeat('a', 2000).'.example/'] as $url) {
        expect(Probe::target($url))->toBeNull();
    }
});

test('a location header is read from where it was sent', function (string $location, ?string $expected): void {
    expect(Probe::resolve('https://shop.example/a/b?c=d', $location))->toBe($expected);
})->with([
    ['https://www.shop.example/', 'https://www.shop.example/'],
    ['HTTP://other.example/x', 'HTTP://other.example/x'],
    ['//cdn.example/x', 'https://cdn.example/x'],
    ['/login', 'https://shop.example/login'],
    ['next', 'https://shop.example/a/next'],
    ['?page=2', 'https://shop.example/a/b?page=2'],
    ['file:///etc/passwd', null],
    ['javascript:alert(1)', null],
    ['ftp://other.example/', null],
]);

test('the expiry of a certificate is read from what curl reports of it', function (): void {
    expect(Transport::expiry([['Subject' => 'CN = shop.example', 'Expire date' => 'Mar 15 12:00:00 2027 GMT'], ['Expire date' => 'Jan  1 00:00:00 2035 GMT']]))->toBe(gmmktime(12, 0, 0, 3, 15, 2027))
        ->and(Transport::expiry([]))->toBeNull()
        ->and(Transport::expiry(null))->toBeNull()
        ->and(Transport::expiry([['Expire date' => 'nonsense']]))->toBeNull();
});

test('durations are written the way people say them', function (int $seconds, string $words): void {
    expect(Alerter::duration($seconds))->toBe($words);
})->with([[0, '0 seconds'], [1, '1 second'], [59, '59 seconds'], [60, '1 minute'], [125, '2 minutes'], [3600, '1 hour'], [43380, '12 hours 3 minutes'], [90061, '1 day 1 hour'], [1209600, '2 weeks']]);
