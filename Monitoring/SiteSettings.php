<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks\StatusCodes;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;

/**
 * What the owner can set for one site. Only what was sent is changed, so a program can pause a site without
 * knowing its other settings.
 */
class SiteSettings
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function apply(Monitor $monitor, array $input): Monitor
    {
        $changes = [];

        if (array_key_exists('path', $input)) {
            // A form that was sent with the field left empty means the start page.
            $path = is_string($input['path']) ? trim($input['path']) : ($input['path'] === null ? '' : null);
            $path = $path === '' ? '/' : $path;

            // It goes into the request line of every check: a path and maybe a query, nothing else.
            if ($path === null || ! str_starts_with($path, '/') || str_starts_with($path, '//') || strlen($path) > 1000 || preg_match('/^[\x21-\x7e]+$/', $path) !== 1 || str_contains($path, '#')) {
                throw new Refused('The path has to start with one "/" and may hold up to 1000 characters without spaces, such as "/health" or "/?check=1".');
            }

            $changes['path'] = $path;
        }

        if (array_key_exists('scheme', $input)) {
            if (! in_array($input['scheme'], ['https', 'http'], true)) {
                throw new Refused('A site is asked for with "https" or with "http".');
            }

            $changes['scheme'] = $input['scheme'];
        }

        if (array_key_exists('accepted_statuses', $input)) {
            $text = is_string($input['accepted_statuses']) ? trim($input['accepted_statuses']) : (is_int($input['accepted_statuses']) ? (string) $input['accepted_statuses'] : '');
            $codes = $text === '' ? null : StatusCodes::parse($text);

            if ($text !== '' && $codes === null) {
                throw new Refused('The status codes that are fine are written as codes and ranges, such as "200-399,401,403" or "200,503".');
            }

            // Empty: whatever the default is, now and after it is changed.
            $changes['accepted_statuses'] = $codes === null ? null : (string) $codes;
        }

        if (array_key_exists('body_text', $input)) {
            $text = is_string($input['body_text']) ? trim($input['body_text']) : '';

            if (mb_strlen($text) > 200) {
                throw new Refused('The text a site has to contain may be up to 200 characters long.');
            }

            $changes['body_text'] = $text === '' ? null : $text;
        }

        if (array_key_exists('origin_check', $input)) {
            $changes['origin_check'] = self::flag($input['origin_check'], 'origin_check');
        }

        $wasPaused = $monitor->paused;

        if (array_key_exists('paused', $input)) {
            $changes['paused'] = self::flag($input['paused'], 'paused');
        }

        $monitor->fill($changes);

        if (! $monitor->isDirty()) {
            return $monitor;
        }

        if ($monitor->paused && ! $wasPaused) {
            // Nothing is known of a site nobody looks at, and nobody is waiting to hear that it is back.
            $monitor->fill(['status' => Monitor::UNKNOWN, 'consecutive_failures' => 0, 'failing_since' => null, 'alerted_at' => null, 'reminded_at' => null, 'queued_at' => null, 'check_requested_at' => null]);
        } elseif (! $monitor->paused) {
            // What was changed shows with the next round, not an interval later.
            $monitor->next_check_at = now();
        }

        $monitor->save();

        return $monitor;
    }

    private static function flag(mixed $value, string $name): bool
    {
        $flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($flag === null || is_array($value)) {
            throw new Refused("\"{$name}\" is true or false.");
        }

        return $flag;
    }
}
