# Site Monitor for VitoDeploy

A plugin for [VitoDeploy](https://github.com/vitodeploy/vito) that asks for every site every few minutes and tells
the project when one stops answering: why, since when, whether the server itself still answers, and when the site
is back.

![Site Monitor inside Vito: the sites of each server with their state, response time, certificate and the last 24 hours](docs/screenshot.png)

## Why

Vito knows whether a server can be reached over SSH. It does not know whether the sites on it answer. A WordPress
site whose PHP runs out of memory answers every visitor with an error for hours, on a server that is perfectly
fine, and nobody is told. This plugin looks at the sites the way a visitor does.

## What it does

**Every site, without setting anything up.** Whatever Vito has as a site is monitored as soon as Vito has it, and
forgotten when Vito no longer has it. Sites that Vito is still installing or is deleting are not checked.

**A check** is one `GET https://<domain of the site>/` from the machine Vito runs on, with a timeout of 10 seconds
and up to 5 redirects followed. It records the status code, the time to the first byte and the time in all, the
address it ended at, and, where there was no answer, the reason: DNS, connection failed, timeout, TLS error,
certificate not accepted, too many redirects.

**What counts as up.** Status codes 200 to 399, and 401 and 403: a login wall or a closed site is an answer.
Everything else is a failure: 5xx, other 4xx, timeouts, TLS and connection errors. Two things are failures whatever
the status code says:

- the error pages of WordPress, "There has been a critical error on this website" and "Error establishing a
  database connection" (in English and German), which some sites, caches and CDNs deliver with status 200;
- a page that lacks the text you said it has to contain, where you set one.

**The site or what is in front of it.** Where the domain does not point straight at the server (a CDN, a proxy),
the same request is sent a second time, directly to the address of the server with the name of the site, like
`curl --resolve`. The two answers together tell where a problem is. Asked directly, the server only counts as failing
with 5xx, a WordPress error page or no answer: with a 404 or a missing text it can be the cause although the message
says that the problem is in front of it.

| Through the domain | The server directly | Means |
| --- | --- | --- |
| fails | answers | the problem is in front of the server: CDN, proxy or DNS |
| fails | fails too, or does not answer | the server |
| answers | answers with 5xx or a WordPress error page | **down**: visitors get pages from a cache while the server fails |
| answers | cannot be reached | up; the server may only let its CDN in |

**Certificates.** The expiry date of the certificate a site shows is read with every check. A warning is sent 14
days before it expires, and again 3 days and 1 day before. A certificate that is not accepted (expired, for another
name) makes the check itself fail.

**Messages worth reading.** They go to the notification channels of the project the server belongs to, the same
way Vito sends its own.

- A site is reported as down after 2 failed checks in a row, not after one. After a first failure it is asked again
  60 seconds later, so an outage is confirmed within one to two minutes of being seen.
- Once, with the reason, since when, the status code and what the server said when asked directly.
- A reminder at most every 6 hours while it stays down.
- One message when it is back, with how long it was down.
- When a site goes down, the other sites of its server are checked right away and the message waits for them (at
  most 3 minutes). Several sites failing together are **one** message, and where they are most of what is on the
  server it says that the server looks affected, or, where the server answers for all of them when asked directly,
  that the problem is in front of it. The reminder and the "back" message are one per server as well.

```
Server web-one looks affected: 5 of 5 sites are down
5 of the 5 monitored sites on server [web-one] are down since about 2026-03-02 10:01 UTC.
With that many at once, the server itself looks affected.
- blog.example: The connection failed: Failed to connect: Connection refused.
- shop.example: …
```

```
Down: shop.example on web-one
shop.example on server [web-one] is down since 2026-03-02 10:01 UTC (2 failed checks in a row).
Reason: HTTP 500 with the WordPress error page "There has been a critical error on this website".
The domain points straight at the server, so it is the server that fails.
```

**History.** Every check is kept for 30 days, every change of state (down, back, certificate warning) for a year.

## Where it is

- **In Vito's main navigation**, as an entry "Site Monitor" after "Sites", with the number of sites that are down.
  It opens inside Vito's layout. From Vito 4.4 on the entry is Vito's own (the plugin registers it); a small script
  added to Vito's pages puts the number and the plugin's icon on it and shows the page in a frame. Up to Vito 4.3,
  which has no place for plugins in the navigation, the script adds the entry itself. Set
  `site-monitor.vito_navigation` to `false` for neither.
- **At `/site-monitor`**, the same page on its own.
- **In the Features of every server**, as "Site Monitor → Open".

The page lists the sites of the servers of your projects, by server, what needs a look first: the state (up, down
for how long, failing, paused, not checked yet), the last status code and response time, the days the certificate
has left, the last error with what the server said when asked directly, the last 24 hours as a strip of one cell
per hour, and "Check now", "Pause" and "Settings". "Problems" narrows it to what is down, failing or has a
certificate about to expire. A site's own page has its settings, its last check in full, its changes of state and
its last 40 checks.

Sites stand below each other and their parts wrap; nothing is a column of a table, so nothing scrolls sideways,
with 50 sites or on a phone. The page follows Vito's light and dark appearance. Every action is a form that is
posted; the page needs no script of its own.

## Settings of a site

On the page of the site, or over the API:

| Setting | Default | |
| --- | --- | --- |
| Paused | no | Not checked, nothing reported. Pausing a site that is down ends the outage silently |
| Path | `/` | What is asked for, such as `/health` or `/?check=1` |
| Asked for with | `https` | `http` for a site that has no certificate on purpose |
| Status codes that are fine | `200-399,401,403` | Codes and ranges. A site that shows its own maintenance page with 503 on purpose: `200-399,503`, or pause it |
| Text the page has to contain | none | Looked for in the first 256 KB of the answer, whatever the case of the letters a to z |
| Ask the server directly | yes | Switch off for a server that answers everybody but its CDN with an error |

## Settings of the plugin

They are read from `config('site-monitor')`. To change one, create `config/site-monitor.php` in the Vito
installation with the keys that differ, rebuild the configuration cache if Vito uses one
(`php artisan config:cache`), and restart the queue workers, which read the settings when they start
(`sudo supervisorctl restart worker:*`, or the container):

```php
<?php

return [
    'interval_minutes' => 3,
    'reminder_hours' => 12,
    'trusted_load_balancer_ips' => ['10.0.3.5', '10.0.3.6'],
    'load_balancer_ips' => [
        'shop.example' => ['10.0.1.5', '10.0.1.6'],
        'staging.shop.example' => ['10.0.2.5'],
    ],
];
```

Vito's update script removes this file, and a new container starts without it. Repeat all the steps above right away:
until then the defaults apply, and history they do not keep is deleted within the hour.

| Key | Default | |
| --- | --- | --- |
| `interval_minutes` | 5 | How often every site is checked. The sites are spread over this time |
| `retry_seconds` | 60 | How soon a site is asked again after a failed check, until the outage is confirmed |
| `failures_before_alert` | 2 | Failed checks in a row before a site counts as down |
| `reminder_hours` | 6 | Reminder while a site stays down. 0 never reminds |
| `group_wait_seconds` | 180 | How long a message waits for the other sites of the server to be checked |
| `trusted_load_balancer_ips` | `[]` | Exact private load balancer IPs shared by all sites and aliases |
| `load_balancer_ips` | `[]` | Exact private load balancer IPs per hostname (see Security) |
| `timeout_seconds` | 10 | Per request |
| `connect_timeout_seconds` | 5 | |
| `max_redirects` | 5 | |
| `max_body_bytes` | 262144 | How much of an answer is read |
| `parallel_checks` | 4 | Checks at the same time, however many queue workers there are |
| `queue` | `default` | The queue the checks run in |
| `accepted_statuses` | `200-399,401,403` | For sites without a list of their own |
| `certificate_warning_days` | 14 | 0 never warns |
| `user_agent` | `Vito-Site-Monitor/0.1 (uptime check)` | |
| `keep_checks_days` | 30 | |
| `keep_events_days` | 365 | |
| `vito_navigation` | `true` | The entry in Vito's navigation |
| `drop_tables_on_uninstall` | `false` | |

## How it runs

Two things have to run on the Vito host, both of which Vito needs for itself:

- **The scheduler** (`php artisan schedule:run` every minute). It starts `site-monitor:tick` every minute and
  `site-monitor:prune` every hour. A round tells what changed and puts the checks into the queue that are due within
  that minute, each at its own second: every site has its own second within the interval, worked out from its ID.
- **A queue worker for the queue `default`** (Vito's Horizon has one). The checks run there, and so do the
  notifications. A check that cannot start within one interval is dropped, so a queue that is behind does not fill
  up with checks of the past. Checks do not run in Vito's `ssh` queue, which holds work that runs for an hour.

A site is never checked twice at the same time (a lock per site), and no more than `parallel_checks` checks run at
once (a fixed number of places). Both use Vito's cache; with several queue workers on several machines that cache
has to be a shared one.

Without the scheduler nothing is checked and nothing is reported; the page then shows sites as "not checked yet" or
with a last check that gets older. "Check now" needs only the queue worker.

## Who can do what

| | Page | API |
| --- | --- | --- |
| See the sites of a project, their states and history | everybody in the project | a key with `read`, of somebody in the project |
| Pause, change settings, "Check now" | owner and admin of the project | a key with `write`, of an owner or admin |

Sites of projects a person is not in do not exist for them: not on the page, not in the numbers, not in the API.

## API

With an API key of Vito, below `/api/projects/{project}/site-monitor`:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/` | All servers of the project with their sites: `state` (`up`, `down`, `failing`, `paused`, `never`), `down_since`, `last_check` (status code, times, `reason`, `message`, `final_url`, `origin`), `certificate`, `settings`, and a `summary` with the number of sites per state |
| `GET` | `/sites/{site}` | One site: the same, `last_day` (24 hours, per hour the checks that were fine and that failed), the last `checks` (`?checks=`, up to 500) and `events` |
| `PUT` | `/sites/{site}` | Change settings: `paused`, `scheme`, `path`, `accepted_statuses` (`null` for the default), `body_text`, `origin_check`. What is not sent stays. `422` with the reason for what makes no sense |
| `POST` | `/sites/{site}/check` | Check now. Answers `202` at once; the result is there when `last_check.at` moved on. `409` for a paused site |
| `GET` | `/events` | What went down, came back or is about to expire, newest first (`?limit=`, up to 500) |

And `GET /api/projects/{project}/servers/{server}/site-monitor`: the same list as `GET /` for one server.

`{site}` is the ID of the site in Vito. `GET` needs the ability `read`, everything else `write`.

```sh
# Is anything down?
curl https://vito.example.com/api/projects/1/site-monitor \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json"

# The shop shows its own maintenance page with 503 tonight: accept it, or pause the site.
curl -X PUT https://vito.example.com/api/projects/1/site-monitor/sites/7 \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json" \
  -H "Content-Type: application/json" -d '{"accepted_statuses": "200-399,503"}'

curl -X POST https://vito.example.com/api/projects/1/site-monitor/sites/7/check \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json"
```

## Installation

In Vito: **Admin → Plugins**, install the plugin from this repository's URL, then enable it. It needs PHP's curl
extension, which Vito needs as well.

The plugin creates three tables of its own (`site_monitor_sites`, `site_monitor_checks`, `site_monitor_events`)
and changes none of Vito's. Uninstalling keeps them; set `site-monitor.drop_tables_on_uninstall` to `true` to have
them dropped.

The first checks come within one interval of enabling. A site that fails then is reported like any other, so
expect one message per server for whatever is already down, parked or closed; pause those sites or tell the plugin
which status codes are fine for them.

Make sure the project has a notification channel (Vito: Settings → Notification Channels). The page says so when a
project has none.

## Security

The plugin makes the machine Vito runs on send requests, and where they go is decided by data: the domain of a
site in Vito, and the redirects a site answers with. Somebody who can add a site, or who controls what a site or
its DNS answers, must not be able to use that to reach what only the Vito machine can reach (its own services, the
metadata address of a cloud, a private network).

- **Only three things are ever asked for:** the site under its own domain, the same request sent to the address
  Vito has for the server of that site, and the addresses the site redirects to (see "Redirects").
- **Every request is vetted and pinned.** The name is resolved first, the address is checked, and the connection
  is then made to exactly that address (as `curl --resolve` does). A name that resolves to a public address when it
  is checked and to an internal one a moment later cannot move the request (DNS rebinding).
- **Which addresses are allowed.** Public addresses. Any other address (private, shared, reserved, documentation
  ranges) only for a name of the site itself (its domain or an alias), on port 80 or 443, and only when it is the
  address or the local address of a server Vito manages, or a configured private load balancer IP.
  Use `trusted_load_balancer_ips` for addresses every project may reach. Use `load_balancer_ips` for additional
  addresses limited to a hostname. List aliases separately in the per-host map. The lists are additive.
  For example, with the settings above, both sites can use 10.0.3.5, but only shop.example can use 10.0.1.5.
  To isolate environments, keep their addresses out of the shared list.
  Hostname keys are case insensitive. A single IP can also be given as a string instead of a list.
  Both lists accept exact RFC 1918 IPv4 and unique local IPv6 addresses. Wildcards and CIDR entries are ignored.
  The monitor still pins the first eligible DNS answer. These settings do not override DNS or test every IP.
  Loopback, link-local (which includes `169.254.169.254`), unspecified and multicast addresses are never asked,
  also not when a server in Vito is recorded with one. IPv4 addresses mapped into IPv6 (`::ffff:10.0.0.1`) are
  treated as what they carry or refused; NAT64 (`64:ff9b::`), 6to4 and Teredo addresses never count as public.
- **Redirects** are followed by the plugin, one vetted request at a time, never by curl. A redirect to another
  name is followed only when that name resolves to a public address. One that is not followed is no failure: the
  redirect the site answered with stands as its answer, and nothing is sent to the target. Only `http` and `https`
  are spoken. The server asked directly is asked once; its redirects are not followed.
- **Nothing is sent along.** No cookies, no credentials, no client certificate, no `.netrc`; a user name or
  password in a redirect address is dropped; every request uses a fresh connection. Proxies from the environment
  are not used, because a proxy would choose the address itself.
- **What is read is capped** at 256 KB per answer and by the timeout. The body is searched for a few texts and
  then thrown away; it is never stored. Stored are status code, times, the final address and curl's error text.
- **What a person can set** for a site is a path, a list of status codes, a text and three switches. The path has
  to start with one `/` and consist of printable ASCII without spaces; it cannot carry a host, a line break or a
  header. The domain is Vito's and cannot be changed here.
- **The certificate is verified** for the request through the domain. For the request sent directly to the server
  it is not: behind a CDN a server may show a certificate only the CDN accepts. That request tells whether the
  server answers, nothing about who it is, and nothing but the request line, the name of the site and the headers
  User-Agent, Accept and Accept-Encoding goes to it.
- **Reading and changing** follow Vito's own rules (see "Who can do what"); all actions of the page are posted with
  Vito's CSRF token. The navigation script is a static file and is served without a session because Vito's sign-in
  page loads it; it contains no data.

What remains: the plugin tells everybody in a project whether the sites of that project answer and what curl said
about them. And a request to a public address is a request from the Vito machine: a site that redirects to
somebody else's public address makes Vito ask that address for one page every few minutes, with the plugin's
User-Agent.

## Limitations

- **One place to look from.** The checks come from the machine Vito runs on. A site that is unreachable only from
  elsewhere is not noticed, and when the Vito machine loses its own network every site looks down: one message per
  server. When Vito itself is down, nothing is checked and nobody is told; an outside check of Vito is still needed.
- **One address per site.** The domain of the site, one path. Aliases and other pages are not checked.
- **WordPress error pages** are recognised in English and German. In other languages they are caught by their
  status code (500) where the site sends it, not where a cache turns it into 200.
- **The text a page has to contain** and the error pages are looked for in the first 256 KB only.
- **A server that only lets its CDN in** cannot be asked directly; the message then says the server does not
  answer, which is true for the monitor and not for the CDN. A server that answers everybody else with 5xx makes
  the site look down: switch "Ask the server directly" off for it.
- **Directly asked, the server is asked over https only where Vito has a certificate for the site,** over http
  otherwise. A server that redirects http to https answers with that redirect, which counts as an answer.
- **IPv4 first.** A name is resolved with the system's resolver; IPv6 is used only for names that have no IPv4
  address. A proxy the Vito machine needs to reach the internet is not used.
- **The certificate's expiry** is read from what curl reports, which needs a curl built with OpenSSL, GnuTLS or
  similar (the usual on Linux). Where it reports nothing the page says "not known" and nothing is warned of. Only
  the certificate the domain shows is looked at, which behind a CDN is the CDN's.
- **Settings of the plugin** are a configuration file, not a page. Settings per site are on the page.
- **Reminders and waits are per server**, messages go to all channels of the project; there is no way to send some
  sites' messages elsewhere, no quiet hours and no acknowledging an outage. Pause the site instead.
- **A message is not retried by the plugin.** It is handed to Vito's notification channels once; if a channel fails
  to deliver, that is Vito's queue to look at. The page shows the state either way.
- **Changing the interval** moves the second of every site. The history is by hour and does not care.
- Up to Vito 4.3 the entry in Vito's navigation relies on Vito's markup and silently does nothing when that changes;
  the page stays reachable at `/site-monitor`.
- Tested against Vito 4.3.0, 4.4.0 and the 4.x branch. The plugin uses Vito's models, policies, notifier and the way
  plugins add routes and schedules, which are not a public interface.

## Development

The plugin only resolves inside a VitoDeploy checkout. `bin/ci` takes care of that: it keeps a checkout in `.vito/`,
installs the plugin into it and runs what the GitHub workflow runs: code style, static analysis, the tests, and a
check with cached routes and configuration, as Vito runs in production.

```sh
bin/ci                  # against Vito 4.4.0
VITO_REF=4.x bin/ci     # against the moving release branch
bin/fix                 # apply the code style
```

The tests contact no site and ask no DNS. The two classes that would (`Checks\Transport`, `Checks\Resolver`) are
replaced by stand-ins that answer from what a test set up; everything that decides (which address may be asked,
redirects, what counts as up, alerts) runs as it is. `tests/Unit/TransportTest.php` is the exception: it sends real
requests through curl to servers it starts itself on `127.0.0.1` (PHP's built-in server, and `openssl s_server`
with a certificate made on the spot), to make sure pinning, the limit on what is read, the timeout and reading the
certificate do what they are asked to.

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-site-monitor/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| [Dashboard](https://github.com/wrklst/vito-dashboard) | Everything that needs attention on one page: updates, restarts, new versions of Vito and its plugins; with the plugins below also sites and containers that are down, and failed backups. |
| **Site Monitor** (this one) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| [Backup Policies](https://github.com/wrklst/vito-backup-policies) | Nightly site backups: files and MySQL or MariaDB databases in one archive, kept as long as you set, with restore. |
| [WordPress Overview](https://github.com/wrklst/vito-wordpress-overview) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| [Docker Overview](https://github.com/wrklst/vito-docker-overview) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| [SSH Access](https://github.com/wrklst/vito-ssh-access) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving Hetzner Cloud servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
