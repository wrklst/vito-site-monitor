<?php

// Stand-ins for the network, for the tests.
//
// No test sends a request to a site and none asks DNS for a name. The two classes that would (Transport, Resolver)
// are replaced by the ones below, which answer from what a test set up and write down what they were asked. All
// that decides about a site (which address may be requested, redirects, what counts as up, alerts) is the plugin's
// own code and runs as it is.

use App\Models\Server;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Checker;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Resolver;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Response;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\Transport;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Console\PruneCommand;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Console\TickCommand;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Scheduler;
use Illuminate\Contracts\Console\Kernel;

// The address of the tests' server, from the range kept for documentation.
const SM_SERVER = '203.0.113.10';

// The stand-in for the address of a CDN. The documentation ranges are, rightly, not public addresses for the
// Guard, so this has to be one that is: the well-known address of a public DNS resolver. Nothing is ever sent to it.
const SM_CDN = '9.9.9.9';

class SmTransport extends Transport
{
    /**
     * What to answer, by "host@address", by host, or for everything ("*"). An answer, a list of answers that are
     * used up one after the other (the last one stays), or a function of the call.
     *
     * @var array<string, Response|list<Response>|Closure>
     */
    public array $answers = [];

    /** @var list<array{url: string, host: string, port: int, address: string, verify: bool, agent: string, timeout: int, max: int}> */
    public array $calls = [];

    public function get(string $url, string $host, int $port, string $address, int $timeout, int $connectTimeout, bool $verifyCertificate, int $maxBytes, string $userAgent): Response
    {
        $call = ['url' => $url, 'host' => $host, 'port' => $port, 'address' => $address, 'verify' => $verifyCertificate, 'agent' => $userAgent, 'timeout' => $timeout, 'max' => $maxBytes];
        $this->calls[] = $call;

        foreach (["{$host}@{$address}", $host, '*'] as $key) {
            if (! array_key_exists($key, $this->answers)) {
                continue;
            }

            $answer = $this->answers[$key];

            if (is_array($answer)) {
                $answer = count($answer) > 1 ? array_shift($this->answers[$key]) : $answer[0];
            }

            return $answer instanceof Closure ? $answer($call) : $answer;
        }

        return smAnswer();
    }

    /**
     * @return list<string>
     */
    public function asked(): array
    {
        return array_map(fn (array $call): string => "{$call['url']} @ {$call['address']}", $this->calls);
    }
}

class SmResolver extends Resolver
{
    /** @var array<string, list<string>> */
    public array $hosts = [];

    /**
     * The addresses of every name that is not listed.
     *
     * @var list<string>
     */
    public array $fallback = [];

    /** @var list<string> */
    public array $asked = [];

    public function addresses(string $host): array
    {
        $this->asked[] = $host;

        return $this->hosts[$host] ?? $this->fallback;
    }
}

function smAnswer(int $status = 200, string $body = '<html><body>Welcome</body></html>', ?string $location = null, ?int $expires = null, int $ttfb = 120, int $total = 180): Response
{
    return new Response(status: $status, body: $body, location: $location, ttfbMs: $ttfb, totalMs: $total, certificateExpiresAt: $expires);
}

/**
 * An error of curl by its number: 6 name not resolved, 7 connection failed, 28 timeout, 35 TLS, 60 certificate.
 */
function smError(int $errno, string $error = ''): Response
{
    return Response::failed($errno, $error !== '' ? $error : "curl error {$errno}", 50);
}

/**
 * The page WordPress sends when PHP died, as WordPress writes it.
 */
function smWordPressError(string $text = 'There has been a critical error on this website.'): string
{
    return '<!DOCTYPE html><html lang="en-US"><head><title>WordPress &rsaquo; Error</title></head><body id="error-page"><div class="wp-die-message"><p>'.$text.'</p></div></body></html>';
}

/**
 * Another site of a server, with its monitor, whose name resolves to the given address.
 */
function smSite(Server $server, string $domain, SmResolver $resolver, ?string $address = null): Monitor
{
    $site = Site::factory()->create(['server_id' => $server->id, 'domain' => $domain]);
    $resolver->hosts[$domain] = [$address ?? (string) $server->ip];
    app(Scheduler::class)->sync();

    return Monitor::query()->where('site_id', $site->id)->firstOrFail();
}

/**
 * Check a site the given number of times, as the queue would.
 */
function smCheck(Monitor $monitor, int $times = 1): Monitor
{
    for ($i = 0; $i < $times; $i++) {
        app(Checker::class)->check($monitor->id);
    }

    return $monitor->refresh();
}

/**
 * Vito adds the commands of plugins when it starts; a plugin that a test starts afterwards adds its own.
 */
function smCommands(): void
{
    foreach ([TickCommand::class, PruneCommand::class] as $command) {
        app(Kernel::class)->registerCommand(app($command));
    }
}
