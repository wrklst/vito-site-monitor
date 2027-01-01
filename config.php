<?php

return [
    // How often every site is checked, in minutes. The sites are spread over this time, so they are not all asked
    // in the same second.
    'interval_minutes' => 5,

    // After a failed check the site is asked again this many seconds later, not a whole interval later: an outage
    // is confirmed sooner and a single hiccup is forgotten sooner.
    'retry_seconds' => 60,

    // How many checks in a row have to fail before a site counts as down and is reported.
    'failures_before_alert' => 2,

    // While a site stays down it is reported again at most this often, in hours. 0 never reminds.
    'reminder_hours' => 6,

    // When a site goes down, the other sites of its server are checked right away and the message waits for them
    // at most this long, so one message can tell that the whole server looks affected.
    'group_wait_seconds' => 180,

    // Exact private load balancer IPs shared by all sites and aliases on this installation.
    'trusted_load_balancer_ips' => [],

    // Exact private load balancer IPs by hostname, e.g. ['shop.example' => ['10.0.1.5', '10.0.1.6']].
    'load_balancer_ips' => [],

    // How long one request may take and how long connecting may take, in seconds.
    'timeout_seconds' => 10,
    'connect_timeout_seconds' => 5,

    // How many redirects a check follows.
    'max_redirects' => 5,

    // How much of an answer is read at most, in bytes. The text a site has to contain and the error pages of
    // WordPress are looked for in this part only.
    'max_body_bytes' => 262144,

    // How many checks run at the same time, however many queue workers there are.
    'parallel_checks' => 4,

    // The queue the checks run in. Vito's `ssh` queue holds work that runs for an hour; checks do not belong there.
    'queue' => 'default',

    // Status codes that count as "the site answers" where a site has no list of its own. A login wall (401) and a
    // closed site (403) are answers.
    'accepted_statuses' => '200-399,401,403',

    // Warn this many days before a certificate expires, and again 3 days and 1 day before. 0 never warns.
    'certificate_warning_days' => 14,

    // What every request says it is.
    'user_agent' => 'Vito-Site-Monitor/0.1 (uptime check)',

    // Single checks are deleted after this many days; state changes (down, back, certificate warnings) later.
    'keep_checks_days' => 30,
    'keep_events_days' => 365,

    // Whether the page gets an entry in Vito's main navigation and opens inside Vito's layout. From Vito 4.4 on the
    // entry is Vito's own; a small script added to its pages shows the number and the frame (up to 4.3 it adds the
    // entry, too). Set to false for neither; the page stays reachable at /site-monitor and from the Features of
    // every server.
    'vito_navigation' => true,

    // Whether uninstalling the plugin also drops its tables, the history included.
    'drop_tables_on_uninstall' => false,
];
