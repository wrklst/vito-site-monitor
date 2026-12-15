<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

/**
 * What asking for one address came to, redirects followed: an answer, or why there was none.
 */
final class Result
{
    public const string OK = 'ok';

    /** The site answered with a status code that is not fine. */
    public const string HTTP_STATUS = 'http_status';

    /** The answer is an error page of WordPress, whatever its status code. */
    public const string WORDPRESS_ERROR = 'wordpress_error';

    /** The text the site has to contain is not in the answer. */
    public const string BODY_MISSING = 'body_missing';

    public const string DNS = 'dns';

    public const string CONNECTION = 'connection';

    public const string TIMEOUT = 'timeout';

    public const string TLS = 'tls';

    public const string CERTIFICATE = 'certificate';

    /** Too many redirects, or one that leads nowhere. */
    public const string REDIRECT = 'redirect';

    /** The name resolves to an address the monitor does not connect to. */
    public const string BLOCKED = 'blocked';

    /** The site answers through what is in front of it, the server itself fails. */
    public const string ORIGIN = 'origin';

    public const string ERROR = 'error';

    /** @var array<string, string> */
    public const array LABELS = [
        self::OK => 'OK',
        self::HTTP_STATUS => 'HTTP status',
        self::WORDPRESS_ERROR => 'WordPress error page',
        self::BODY_MISSING => 'Expected text missing',
        self::DNS => 'DNS',
        self::CONNECTION => 'Connection failed',
        self::TIMEOUT => 'Timeout',
        self::TLS => 'TLS error',
        self::CERTIFICATE => 'Certificate invalid',
        self::REDIRECT => 'Redirect',
        self::BLOCKED => 'Not requested',
        self::ORIGIN => 'Server fails behind the CDN',
        self::ERROR => 'Error',
    ];

    public function __construct(
        /** Whether there was an HTTP answer at all. Whether that answer is fine is for the Judge. */
        public readonly bool $answered,
        public readonly string $reason,
        public readonly string $message,
        public readonly int $status = 0,
        public readonly string $body = '',
        public readonly string $finalUrl = '',
        public readonly int $ttfbMs = 0,
        public readonly int $totalMs = 0,
        /** The address the first request went to. */
        public readonly ?string $address = null,
        public readonly ?int $certificateExpiresAt = null,
        /** Something worth telling that is no failure, a redirect that was not followed for example. */
        public readonly ?string $note = null,
    ) {}
}
