<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The plugin's own tables. A plugin has no migrations Vito would run, so they are created where they are missing.
 * Nothing here touches a table of Vito.
 */
class SchemaManager
{
    /** One row per site of Vito: its settings and what is known of it right now. */
    public const string MONITORS = 'site_monitor_sites';

    /** Every single check. Pruned after days. */
    public const string CHECKS = 'site_monitor_checks';

    /** State changes: down, back, certificate warnings. Kept longer than the checks. */
    public const string EVENTS = 'site_monitor_events';

    /** Checked once per process: this runs on every request of the plugin. */
    private static bool $ready = false;

    public function ensureInstalled(): void
    {
        if (self::$ready) {
            return;
        }

        if (! Schema::hasTable(self::MONITORS)) {
            Schema::create(self::MONITORS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id')->unique();
                $table->unsignedBigInteger('server_id')->index();
                // The domain as last seen, so history stays readable when Vito no longer has the site.
                $table->string('domain')->default('');

                // What the owner set for this site. Null means: the default.
                $table->boolean('paused')->default(false);
                $table->string('scheme')->default('https');
                $table->string('path', 2000)->default('/');
                $table->string('accepted_statuses')->nullable();
                $table->string('body_text', 500)->nullable();
                $table->boolean('origin_check')->default(true);

                // unknown, up, down. "down" is only set after enough failed checks in a row.
                $table->string('status')->default('unknown')->index();
                $table->unsignedInteger('consecutive_failures')->default(0);
                // The first failed check of the run of failures that is going on.
                $table->timestamp('failing_since')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamp('recovered_at')->nullable();
                $table->unsignedBigInteger('last_down_seconds')->nullable();

                // The last check.
                $table->timestamp('last_checked_at')->nullable();
                $table->boolean('last_ok')->nullable();
                $table->unsignedSmallInteger('last_status_code')->nullable();
                $table->unsignedInteger('last_ttfb_ms')->nullable();
                $table->unsignedInteger('last_total_ms')->nullable();
                $table->string('last_reason')->nullable();
                $table->text('last_error')->nullable();
                $table->string('last_final_url', 2000)->nullable();
                // same, ok, error, unreachable, skipped: what the server said when asked directly.
                $table->string('last_origin')->nullable();
                $table->unsignedSmallInteger('last_origin_status_code')->nullable();
                $table->text('last_origin_error')->nullable();

                $table->timestamp('certificate_expires_at')->nullable();
                // Which of the warnings (so many days before) was sent for the certificate that expires then.
                $table->unsignedSmallInteger('certificate_warned_days')->nullable();
                $table->timestamp('certificate_warned_for')->nullable();

                // Scheduling and alerts.
                $table->timestamp('next_check_at')->nullable()->index();
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('check_requested_at')->nullable();
                $table->timestamp('alerted_at')->nullable();
                $table->timestamp('reminded_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable(self::CHECKS)) {
            Schema::create(self::CHECKS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('server_id');
                $table->timestamp('checked_at')->index();
                $table->boolean('ok');
                $table->unsignedSmallInteger('status_code')->nullable();
                $table->unsignedInteger('ttfb_ms')->nullable();
                $table->unsignedInteger('total_ms')->nullable();
                $table->string('reason')->nullable();
                $table->text('error')->nullable();
                $table->string('final_url', 2000)->nullable();
                $table->string('origin')->nullable();
                $table->unsignedSmallInteger('origin_status_code')->nullable();
                $table->boolean('manual')->default(false);
                $table->index(['site_id', 'checked_at']);
            });
        }

        if (! Schema::hasTable(self::EVENTS)) {
            Schema::create(self::EVENTS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id')->index();
                $table->unsignedBigInteger('server_id')->index();
                $table->unsignedBigInteger('project_id')->nullable()->index();
                $table->string('domain');
                // down, up, certificate
                $table->string('type')->index();
                $table->text('detail')->nullable();
                // For "up": how long the site was down.
                $table->unsignedBigInteger('down_seconds')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        self::$ready = true;
    }

    public static function forget(): void
    {
        self::$ready = false;
    }

    public function uninstall(): void
    {
        if ((bool) config('site-monitor.drop_tables_on_uninstall', false)) {
            foreach ([self::MONITORS, self::CHECKS, self::EVENTS] as $table) {
                Schema::dropIfExists($table);
            }

            self::$ready = false;
        }
    }
}
