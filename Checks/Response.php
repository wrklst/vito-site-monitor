<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

/**
 * What came back from one request: an answer, or the number and text of the error curl ran into.
 */
final class Response
{
    public function __construct(
        public readonly int $status = 0,
        public readonly string $body = '',
        public readonly ?string $location = null,
        public readonly int $ttfbMs = 0,
        public readonly int $totalMs = 0,
        public readonly int $errno = 0,
        public readonly string $error = '',
        /** When the certificate the server showed expires, as a timestamp. */
        public readonly ?int $certificateExpiresAt = null,
    ) {}

    public static function failed(int $errno, string $error, int $totalMs = 0): self
    {
        return new self(totalMs: $totalMs, errno: $errno, error: $error);
    }
}
