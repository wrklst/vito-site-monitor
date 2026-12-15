<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

/**
 * A list of status codes that count as "the site answers", written like "200-399,401,403".
 */
final class StatusCodes
{
    /**
     * @param  list<array{int, int}>  $ranges
     */
    private function __construct(private readonly array $ranges) {}

    /**
     * Null where the text is not such a list.
     */
    public static function parse(string $text): ?self
    {
        $ranges = [];

        foreach (preg_split('/[\s,;]+/', trim($text)) ?: [] as $part) {
            if ($part === '') {
                continue;
            }

            if (preg_match('/^([1-5]\d\d)(?:-([1-5]\d\d))?$/', $part, $match) !== 1) {
                return null;
            }

            $from = (int) $match[1];
            $to = (int) ($match[2] ?? $match[1]);

            if ($to < $from) {
                return null;
            }

            $ranges[] = [$from, $to];
        }

        if ($ranges === [] || count($ranges) > 30) {
            return null;
        }

        sort($ranges);

        return new self($ranges);
    }

    public static function standard(): self
    {
        return new self([[200, 399], [401, 401], [403, 403]]);
    }

    public function accepts(int $status): bool
    {
        foreach ($this->ranges as [$from, $to]) {
            if ($status >= $from && $status <= $to) {
                return true;
            }
        }

        return false;
    }

    public function __toString(): string
    {
        return implode(',', array_map(fn (array $range): string => $range[0] === $range[1] ? (string) $range[0] : "{$range[0]}-{$range[1]}", $this->ranges));
    }
}
