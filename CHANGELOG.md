# Changelog

## 0.1.2

- A status code that is accepted for a site is accepted from the server behind its CDN as well. A site that shows
  its own maintenance page with 503 on purpose, behind a CDN, was reported as failing at the server.

## 0.1.1

- Static analysis passes on PHP 8.4 as well; nothing changes in what the plugin does.

## 0.1.0

The first version.

- Every site Vito has is checked every 5 minutes without being set up: a `GET` of `https://<domain>/` from the
  machine Vito runs on, with a timeout, up to 5 redirects, and the status code, the times, the final address and
  the reason of a failure written down. The sites are spread over the interval, a site is never checked twice at
  the same time, and no more than 4 checks run at once.
- Up is 2xx, 3xx, 401 and 403. Down is everything else, the error pages of WordPress ("There has been a critical
  error on this website", "Error establishing a database connection") also where they come with 200, and a page
  without the text it has to contain.
- Where a CDN or a proxy is in front of a site, the server is asked directly as well, so a message tells whether
  the site fails at the server or in front of it. A site whose CDN still answers while the server fails counts as
  down.
- Messages to the notification channels of the project: down after 2 failed checks in a row, once; a reminder at
  most every 6 hours; one message when the site is back, with how long it was down. Sites of one server failing
  together are one message, which says so when the server looks affected.
- Certificates: the expiry date is read with every check; a warning 14, 3 and 1 days before.
- Per site: pause, path, scheme, the status codes that are fine, a text the page has to contain, and whether the
  server is asked directly.
- A page in Vito with all sites by server, their state, last status and response time, certificate, last error,
  the last 24 hours, "Check now" and the settings; an entry in Vito's navigation with the number of sites that are
  down.
- An API for the same: states, one site with its history, settings, check now, changes of state.
- History in tables of its own: checks for 30 days, changes of state for a year.
- Requests only go to the site's own domain and to the server Vito has for it, each to an address that was
  resolved, checked and pinned beforehand; redirects to other names only to public addresses. See "Security" in
  the README.
