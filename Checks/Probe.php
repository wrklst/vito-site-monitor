<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;

/**
 * Asks for an address the way a visitor's browser would, following a few redirects, with every single request
 * vetted by the Guard and pinned to the address that was vetted.
 */
class Probe
{
    public function __construct(private readonly Transport $transport, private readonly Resolver $resolver, private readonly Guard $guard) {}

    /**
     * @param  list<string>  $siteHosts  the names of the site, lower case
     * @param  ?string  $pin  ask this address instead of the one the name resolves to (the server itself); no
     *                        redirect is followed then and the certificate is not verified: behind a CDN a server
     *                        may show a certificate only the CDN accepts
     */
    public function get(string $url, array $siteHosts, ?string $pin = null): Result
    {
        $deadline = microtime(true) + 2 * Settings::timeout();
        $total = 0;
        $firstAddress = null;
        $certificate = null;
        $previous = null;

        for ($hop = 0; ; $hop++) {
            $target = self::target($url);

            if ($target === null) {
                return $previous !== null
                    ? self::answer($previous, $total, $firstAddress, $certificate, 'It redirects to an address that cannot be requested.')
                    : new Result(false, Result::ERROR, 'The address of the site cannot be requested.', finalUrl: $url);
            }

            [$url, $scheme, $host, $port] = $target;

            // The server's own address goes past the same guard: a record in Vito that names this machine or a
            // metadata address is no server to ask.
            $address = $pin === null ? $this->address($host, $port, $siteHosts) : ($this->guard->allows($host, $pin, $port, $siteHosts) ? $pin : null);

            if (! is_string($address)) {
                // The first request decides whether the site can be checked at all. A redirect that leads to
                // somewhere the monitor does not go is not followed; what the site answered stands.
                if ($previous !== null) {
                    return self::answer($previous, $total, $firstAddress, $certificate, $address === false
                        ? "It redirects to {$host}, which does not resolve; the redirect was not followed."
                        : "It redirects to {$host}, which is not a public address; the redirect was not followed.");
                }

                if ($pin !== null) {
                    return new Result(false, Result::BLOCKED, 'The address Vito has for the server is not one the monitor connects to.', finalUrl: $url);
                }

                return $address === false
                    ? new Result(false, Result::DNS, "{$host} does not resolve to an address.", finalUrl: $url)
                    : new Result(false, Result::BLOCKED, "{$host} has no permitted address for this check. Verify DNS, managed server addresses and trusted load balancer IPs.", finalUrl: $url);
            }

            $firstAddress ??= $address;
            $left = (int) ceil($deadline - microtime(true));

            if ($left < 1) {
                return new Result(false, Result::TIMEOUT, 'No answer within '.(2 * Settings::timeout()).' seconds, redirects included.', finalUrl: $url, totalMs: $total, address: $firstAddress);
            }

            $response = $this->transport->get($url, $host, $port, $address, min(Settings::timeout(), $left), Settings::connectTimeout(), $pin === null, Settings::maxBodyBytes(), Settings::userAgent());
            $total += $response->totalMs;

            if ($response->errno !== 0) {
                [$reason, $message] = self::failure($response, $host);

                return new Result(false, $reason, $message, finalUrl: $url, totalMs: $total, address: $firstAddress, certificateExpiresAt: $certificate);
            }

            // The certificate that matters is the site's own, not that of wherever it redirects to.
            if ($certificate === null && $scheme === 'https' && in_array($host, $siteHosts, true)) {
                $certificate = $response->certificateExpiresAt;
            }

            $previous = ['response' => $response, 'url' => $url];
            $next = $pin === null && $response->status >= 300 && $response->status < 400 && $response->location !== null && $response->location !== ''
                ? self::resolve($url, $response->location)
                : null;

            if ($next === null) {
                return self::answer($previous, $total, $firstAddress, $certificate);
            }

            if ($hop >= Settings::maxRedirects()) {
                return new Result(false, Result::REDIRECT, 'More than '.Settings::maxRedirects().' redirects, the last one to '.self::short($next).'.', status: $response->status, finalUrl: $url, totalMs: $total, address: $firstAddress, certificateExpiresAt: $certificate);
            }

            $url = $next;
        }
    }

    /**
     * The address to connect to for a name: the first one the Guard allows. False where the name has none, null
     * where it has some and none is allowed.
     *
     * @param  list<string>  $siteHosts
     */
    private function address(string $host, int $port, array $siteHosts): string|false|null
    {
        $addresses = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false ? [trim($host, '[]')] : $this->resolver->addresses($host);

        if ($addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            if ($this->guard->allows($host, $address, $port, $siteHosts)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * The parts of an address that may be requested: http or https, a host, no credentials.
     *
     * @return ?array{string, string, string, int}
     */
    public static function target(string $url): ?array
    {
        // Nothing a header or a request line could be broken with, and no backslash: programs do not agree on
        // which side of one the host is.
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || $host === ''
            || preg_match('/^(?:[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?\.)*[a-z0-9]([a-z0-9-]*[a-z0-9])?\.?$|^\[[0-9a-f:.]+\]$/', $host) !== 1) {
            return null;
        }

        // parse_url only lets ports through that exist.
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $default = $port === ($scheme === 'https' ? 443 : 80);
        // Put together again without a user name, a password or a fragment: none is ever sent.
        $clean = $scheme.'://'.$host.($default ? '' : ':'.$port).($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return [$clean, $scheme, $host, $port];
    }

    /**
     * Where a Location header leads, seen from the address that sent it.
     */
    public static function resolve(string $from, string $location): ?string
    {
        $location = trim($location);

        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $base = parse_url($from);

        if (! is_array($base) || ! isset($base['scheme'], $base['host']) || preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return null;
        }

        if (str_starts_with($location, '//')) {
            return $base['scheme'].':'.$location;
        }

        $root = $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');

        if (str_starts_with($location, '/')) {
            return $root.$location;
        }

        if (str_starts_with($location, '?')) {
            return $root.($base['path'] ?? '/').$location;
        }

        $path = $base['path'] ?? '/';

        return $root.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
    }

    /**
     * @param  array{response: Response, url: string}  $last
     */
    private static function answer(array $last, int $total, ?string $address, ?int $certificate, ?string $note = null): Result
    {
        $response = $last['response'];

        return new Result(true, Result::OK, "HTTP {$response->status}", $response->status, $response->body, $last['url'], $response->ttfbMs, $total, $address, $certificate, $note);
    }

    /**
     * What an error of curl means for a site.
     *
     * @return array{string, string}
     */
    public static function failure(Response $response, string $host): array
    {
        $detail = self::short(trim($response->error) !== '' ? trim($response->error) : "curl error {$response->errno}");

        return match (true) {
            $response->errno === 6 => [Result::DNS, "{$host} does not resolve to an address."],
            $response->errno === 28 => [Result::TIMEOUT, "No answer in time: {$detail}"],
            $response->errno === 7 => [Result::CONNECTION, "The connection failed: {$detail}"],
            // Nothing came back, or the connection broke while sending or receiving.
            in_array($response->errno, [52, 55, 56, 18], true) => [Result::CONNECTION, "The connection broke: {$detail}"],
            // The certificate was not accepted: expired, for another name, from nobody known.
            in_array($response->errno, [51, 60], true) => [Result::CERTIFICATE, "The certificate was not accepted: {$detail}"],
            in_array($response->errno, [35, 53, 54, 58, 59, 64, 66, 77, 80, 82, 83, 90, 91], true) => [Result::TLS, "The encrypted connection failed: {$detail}"],
            default => [Result::ERROR, "The request failed: {$detail}"],
        };
    }

    private static function short(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return strlen($text) > 300 ? substr($text, 0, 297).'...' : $text;
    }
}
