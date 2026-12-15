<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

/**
 * The addresses of a name, as the machine Vito runs on sees them.
 */
class Resolver
{
    /**
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        // The system's own resolution first: it is what every other program on this machine gets.
        $found = @gethostbynamel($host);

        if (is_array($found) && $found !== []) {
            return $found;
        }

        // A name that only has IPv6 addresses.
        $records = @dns_get_record($host, DNS_AAAA);

        return is_array($records) ? array_values(array_filter(array_map(fn (array $record): mixed => $record['ipv6'] ?? null, $records), 'is_string')) : [];
    }
}
