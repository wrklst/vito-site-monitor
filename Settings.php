<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor;

/**
 * The settings, each within the bounds in which the monitor still works: a timeout of zero or an interval of a
 * second, typed by mistake, must not turn it into something that hammers the sites or never answers.
 */
class Settings
{
    public static function intervalSeconds(): int
    {
        return self::int('interval_minutes', 5, 1, 1440) * 60;
    }

    public static function retrySeconds(): int
    {
        return min(self::int('retry_seconds', 60, 10, 86400), self::intervalSeconds());
    }

    public static function failuresBeforeAlert(): int
    {
        return self::int('failures_before_alert', 2, 1, 20);
    }

    public static function reminderSeconds(): int
    {
        return self::int('reminder_hours', 6, 0, 720) * 3600;
    }

    public static function groupWaitSeconds(): int
    {
        return self::int('group_wait_seconds', 180, 0, 3600);
    }

    public static function timeout(): int
    {
        return self::int('timeout_seconds', 10, 1, 60);
    }

    public static function connectTimeout(): int
    {
        return min(self::int('connect_timeout_seconds', 5, 1, 60), self::timeout());
    }

    public static function maxRedirects(): int
    {
        return self::int('max_redirects', 5, 0, 10);
    }

    public static function maxBodyBytes(): int
    {
        return self::int('max_body_bytes', 262144, 1024, 4194304);
    }

    public static function parallelChecks(): int
    {
        return self::int('parallel_checks', 4, 1, 50);
    }

    public static function queue(): string
    {
        $queue = config('site-monitor.queue');

        return is_string($queue) && $queue !== '' ? $queue : 'default';
    }

    public static function acceptedStatuses(): string
    {
        $value = config('site-monitor.accepted_statuses');

        return is_string($value) && $value !== '' ? $value : '200-399,401,403';
    }

    public static function certificateWarningDays(): int
    {
        return self::int('certificate_warning_days', 14, 0, 365);
    }

    public static function userAgent(): string
    {
        $value = config('site-monitor.user_agent');

        // One line: what is set here goes into a header.
        return is_string($value) && preg_match('/^[\x20-\x7e]{1,200}$/', $value) === 1 ? $value : 'Vito-Site-Monitor/0.1 (uptime check)';
    }

    public static function keepChecksDays(): int
    {
        return self::int('keep_checks_days', 30, 1, 3650);
    }

    public static function keepEventsDays(): int
    {
        return max(self::int('keep_events_days', 365, 1, 3650), self::keepChecksDays());
    }

    private static function int(string $key, int $default, int $min, int $max): int
    {
        $value = config("site-monitor.{$key}", $default);

        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }
}
