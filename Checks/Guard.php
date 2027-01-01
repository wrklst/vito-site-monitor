<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

use App\Models\Server;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decides which addresses a check may connect to.
 *
 * What is requested comes from data in Vito (the domain of a site) and from what a site answers (a redirect).
 * Neither may turn the machine Vito runs on into a way to reach what only that machine can reach: its own
 * services, the metadata address of a cloud, a private network.
 *
 * - A public address is fine.
 * - Any other address is fine only for one of the site's own names, on port 80 or 443, and only when it is the
 *   address of a server Vito manages or a private load balancer IP trusted globally or for that name.
 * - Everything else is refused, including a redirect to another name that resolves to such an address.
 */
class Guard
{
    /** @var ?array<string, true> */
    private ?array $managed = null;

    /**
     * @param  list<string>  $siteHosts  the names of the site that is checked
     */
    public function allows(string $host, string $address, int $port, array $siteHosts): bool
    {
        if (self::isPublic($address)) {
            return true;
        }

        $host = strtolower($host);
        if (! in_array($host, $siteHosts, true) || ! in_array($port, [80, 443], true)) {
            return false;
        }

        return $this->isManaged($address) || self::isLoadBalancer($host, $address);
    }

    private static function isLoadBalancer(string $host, string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false || ! IpUtils::checkIp($address, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'])) {
            return false;
        }

        $shared = config('site-monitor.trusted_load_balancer_ips', []);
        $hosts = config('site-monitor.load_balancer_ips', []);
        $specific = is_array($hosts) ? (array_change_key_case($hosts, CASE_LOWER)[$host] ?? []) : [];

        foreach ([$shared, $specific] as $ips) {
            if (is_string($ips)) {
                $ips = [$ips];
            }

            if (! is_array($ips)) {
                continue;
            }

            foreach ($ips as $ip) {
                if (is_string($ip) && @inet_pton($ip) === $packed) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isManaged(string $address): bool
    {
        if ($this->managed === null) {
            $this->managed = [];

            foreach (Server::query()->get(['ip', 'local_ip']) as $server) {
                foreach ([$server->ip, $server->local_ip] as $known) {
                    if (is_string($known) && ($packed = @inet_pton($known)) !== false && ! self::isLocal($known)) {
                        $this->managed[$packed] = true;
                    }
                }
            }
        }

        $packed = @inet_pton($address);

        return $packed !== false && isset($this->managed[$packed]);
    }

    /**
     * Whether an address is one of the internet: not private, not loopback, not link-local, not reserved.
     */
    public static function isPublic(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        // Multicast is nobody's address.
        if ((strlen($packed) === 4 && (ord($packed[0]) & 0xF0) === 0xE0) || (strlen($packed) === 16 && $packed[0] === "\xff")) {
            return false;
        }

        if (strlen($packed) === 16) {
            // An IPv4 address written as IPv6 is judged as the IPv4 address it is.
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                return self::isPublic((string) inet_ntop(substr($packed, 12)));
            }

            // Addresses that carry an IPv4 address to somewhere else: NAT64, 6to4, Teredo.
            foreach (["\x00\x64\xff\x9b", "\x20\x02", "\x20\x01\x00\x00"] as $prefix) {
                if (str_starts_with($packed, $prefix)) {
                    return false;
                }
            }
        }

        // A valid address comes back as it went in. Compared that way, and not with false, because static analysis
        // on PHP 8.4 takes the answer for a string in every case and calls the other comparison pointless.
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) === $address;
    }

    /**
     * Addresses that never are a server, whatever a record in Vito says: this machine itself, the link-local
     * range, in which clouds keep their metadata service, and multicast.
     */
    private static function isLocal(string $address): bool
    {
        $packed = (string) @inet_pton($address);

        if (strlen($packed) === 4) {
            return $packed[0] === "\x7f" || $packed[0] === "\0" || str_starts_with($packed, "\xa9\xfe") || (ord($packed[0]) & 0xF0) === 0xE0;
        }

        if (strlen($packed) === 16 && $packed[0] === "\xff") {
            return true;
        }

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::isLocal((string) inet_ntop(substr($packed, 12)));
        }

        return $packed === str_repeat("\0", 15)."\x01" || $packed === str_repeat("\0", 16) || (strlen($packed) === 16 && $packed[0] === "\xfe" && (ord($packed[1]) & 0xC0) === 0x80);
    }
}
