<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

/**
 * One GET request, sent to an address that was chosen beforehand.
 *
 * The address is never left to curl: the name is resolved and vetted first (see Guard) and the connection is
 * pinned to exactly that address, the way `curl --resolve` does. A name that answers with a public address when
 * it is vetted and with an internal one a moment later can therefore not send the request somewhere else. The
 * same pinning asks a server directly for a site that is behind a CDN.
 *
 * Redirects are not followed in here; Probe follows them, one vetted request at a time.
 */
class Transport
{
    /**
     * @param  string  $url  http or https, without credentials
     * @param  string  $address  the IP address to connect to
     */
    public function get(string $url, string $host, int $port, string $address, int $timeout, int $connectTimeout, bool $verifyCertificate, int $maxBytes, string $userAgent): Response
    {
        $handle = curl_init();

        if ($handle === false) {
            return Response::failed(2, 'curl could not be started');
        }

        $body = '';
        $location = null;
        $capped = false;

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8'],
            // Whatever compression curl can undo; the limit below counts what comes out.
            CURLOPT_ENCODING => '',
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeout),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => $verifyCertificate,
            CURLOPT_CERTINFO => true,
            // A proxy from the environment would make its own choice of address.
            CURLOPT_PROXY => '',
            // No credentials from a .netrc, and none kept between requests: every request starts with nothing.
            CURLOPT_NETRC => false,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$location): int {
                // A status line starts a new set of headers (after "100 Continue", for example).
                if (str_starts_with($line, 'HTTP/')) {
                    $location = null;
                } elseif (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$body, &$capped, $maxBytes): int {
                $room = $maxBytes - strlen($body);

                if (strlen($chunk) > $room) {
                    $body .= substr($chunk, 0, max(0, $room));
                    $capped = true;

                    // Any other number than the length ends the transfer: nothing past the limit is fetched.
                    return -1;
                }

                $body .= $chunk;

                return strlen($chunk);
            },
        ];

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $options[CURLOPT_RESOLVE] = [$host.':'.$port.':'.(str_contains($address, ':') ? "[{$address}]" : $address)];
        }

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        curl_setopt_array($handle, $options);
        curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, $verifyCertificate ? 2 : 0);
        curl_exec($handle);

        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $info = curl_getinfo($handle);
        $status = (int) $info['http_code'];
        $total = (int) round(((float) $info['total_time']) * 1000);

        // Stopping at the limit is what was asked for, not a failure.
        if ($errno !== 0 && ! ($capped && $errno === CURLE_WRITE_ERROR && $status > 0)) {
            return Response::failed($errno, $error, $total);
        }

        return new Response(
            status: $status,
            body: $body,
            location: $location,
            ttfbMs: (int) round(((float) $info['starttransfer_time']) * 1000),
            totalMs: $total,
            certificateExpiresAt: self::expiry($info['certinfo']),
        );
    }

    /**
     * When the certificate of the server itself expires: the first of the chain curl reports.
     */
    public static function expiry(mixed $chain): ?int
    {
        $date = is_array($chain) && is_array($chain[0] ?? null) ? ($chain[0]['Expire date'] ?? null) : null;
        $time = is_string($date) ? strtotime($date) : false;

        return $time === false ? null : $time;
    }
}
