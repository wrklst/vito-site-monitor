<?php

// The one place where requests are really sent: to servers these tests start themselves on this machine, on a port
// of 127.0.0.1, and stop again. Nothing leaves the machine. They make sure that what is asked of curl (the pinned
// address, the limit on what is read, the timeout, the certificate) is what curl does.

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Probe;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Response;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Result;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use Symfony\Component\Process\Process;

function smFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    return $port;
}

function smWaitForPort(int $port): bool
{
    // Nobody listening yet is what is waited for here, not something to warn about.
    set_error_handler(fn (): bool => true);

    try {
        for ($i = 0; $i < 100; $i++) {
            if ($socket = fsockopen('127.0.0.1', $port, $errno, $error, 0.1)) {
                fclose($socket);

                return true;
            }

            usleep(50000);
        }

        return false;
    } finally {
        restore_error_handler();
    }
}

function smGet(string $url, string $host, int $port, bool $verify = true, int $timeout = 5, int $max = 262144): Response
{
    return (new Transport)->get($url, $host, $port, '127.0.0.1', $timeout, 2, $verify, $max, 'Vito-Site-Monitor/test');
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/site-monitor-test-'.bin2hex(random_bytes(6));
    mkdir($this->directory, 0700, true);
    $this->processes = [];

    $this->serve = function (string $script): int {
        file_put_contents("{$this->directory}/index.php", $script);
        $port = smFreePort();
        $process = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$this->directory}/index.php"], $this->directory);
        $process->start();
        $this->processes[] = $process;

        if (! smWaitForPort($port)) {
            $this->markTestSkipped('The local test server did not start.');
        }

        return $port;
    };
});

afterEach(function (): void {
    foreach ($this->processes as $process) {
        $process->stop(0);
    }

    array_map('unlink', glob("{$this->directory}/*") ?: []);
    rmdir($this->directory);
});

test('a request goes to the pinned address under the name of the site, and brings back what was asked', function (): void {
    $port = ($this->serve)(<<<'PHP'
        <?php
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if ($path === '/moved') { header('Location: /target?x=1', true, 302); exit; }
        if ($path === '/broken') { http_response_code(500); echo 'There has been a critical error on this website.'; exit; }
        if ($path === '/big') { echo str_repeat('0123456789', 100000); exit; }
        if ($path === '/slow') { sleep(4); echo 'late'; exit; }
        header('Content-Type: application/json');
        echo json_encode(['host' => $_SERVER['HTTP_HOST'], 'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null, 'cookie' => $_SERVER['HTTP_COOKIE'] ?? null, 'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null]);
        PHP);

    // The name does not exist anywhere: the request can only have arrived because it was pinned.
    $answer = smGet("http://shop.example:{$port}/", 'shop.example', $port);
    $seen = json_decode($answer->body, true);

    expect($answer->errno)->toBe(0)
        ->and($answer->status)->toBe(200)
        ->and($seen['host'])->toBe("shop.example:{$port}")
        ->and($seen['agent'])->toBe('Vito-Site-Monitor/test')
        ->and($seen['cookie'])->toBeNull()
        ->and($seen['authorization'])->toBeNull()
        ->and($answer->totalMs)->toBeGreaterThanOrEqual($answer->ttfbMs)
        ->and($answer->certificateExpiresAt)->toBeNull();

    // A redirect is reported, not followed.
    $moved = smGet("http://shop.example:{$port}/moved", 'shop.example', $port);
    expect($moved->status)->toBe(302)->and($moved->location)->toBe('/target?x=1');

    $broken = smGet("http://shop.example:{$port}/broken", 'shop.example', $port);
    expect($broken->status)->toBe(500)->and($broken->body)->toContain('critical error');

    // Of a megabyte only the limit is read, and that is no failure.
    $big = smGet("http://shop.example:{$port}/big", 'shop.example', $port, max: 4096);
    expect($big->errno)->toBe(0)->and($big->status)->toBe(200)->and(strlen($big->body))->toBe(4096);

    // An answer that takes longer than the timeout is a timeout, after the timeout.
    $started = microtime(true);
    $slow = smGet("http://shop.example:{$port}/slow", 'shop.example', $port, timeout: 1);
    expect($slow->errno)->toBe(28)
        ->and(Probe::failure($slow, 'shop.example')[0])->toBe(Result::TIMEOUT)
        ->and(microtime(true) - $started)->toBeLessThan(3);
});

test('nobody listening is a failed connection', function (): void {
    $port = smFreePort();
    $answer = smGet("http://shop.example:{$port}/", 'shop.example', $port);

    expect($answer->errno)->toBe(7)
        ->and(Probe::failure($answer, 'shop.example')[0])->toBe(Result::CONNECTION);
});

test('other protocols than http are not spoken', function (): void {
    $answer = smGet('file:///etc/hosts', 'localhost', 80);

    expect($answer->errno)->not->toBe(0)->and($answer->body ?? '')->toBe('');
});

test('a certificate nobody vouches for is refused, and its expiry is read where it is accepted', function (): void {
    $openssl = trim((string) shell_exec('command -v openssl'));

    if ($openssl === '') {
        $this->markTestSkipped('No openssl to start a TLS server with.');
    }

    // A certificate made here, for a made-up name, signed by nobody.
    $key = "{$this->directory}/key.pem";
    $certificate = "{$this->directory}/cert.pem";
    (new Process([$openssl, 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', $key, '-out', $certificate, '-days', '20', '-subj', '/CN=shop.example', '-addext', 'subjectAltName=DNS:shop.example']))->mustRun();

    $port = smFreePort();
    $server = new Process([$openssl, 's_server', '-accept', "127.0.0.1:{$port}", '-cert', $certificate, '-key', $key, '-www', '-quiet']);
    $server->start();
    $this->processes[] = $server;

    if (! smWaitForPort($port)) {
        $this->markTestSkipped('The local TLS server did not start.');
    }

    $refused = smGet("https://shop.example:{$port}/", 'shop.example', $port);
    expect($refused->errno)->toBe(60)
        ->and(Probe::failure($refused, 'shop.example')[0])->toBe(Result::CERTIFICATE);

    // Asked the way a server behind a CDN is asked: without judging the certificate.
    $accepted = smGet("https://shop.example:{$port}/", 'shop.example', $port, verify: false);
    expect($accepted->errno)->toBe(0)->and($accepted->status)->toBe(200);

    if ($accepted->certificateExpiresAt === null) {
        $this->markTestSkipped('This build of curl does not report the certificate.');
    }

    expect(abs($accepted->certificateExpiresAt - (time() + 20 * 86400)))->toBeLessThan(120);
});
