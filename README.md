# WebDecoy PHP Sensor

Report bot and AI-crawler traffic to WebDecoy from any PHP application.

PHP runs roughly 70% of the server-side web, and WordPress is about 58% of that.
Everything else (Laravel, Symfony, Magento, Drupal, bespoke PHP) had no way to
report a detection at all. This is that way.

**It is a sensor, not a firewall.** It observes and reports. It never blocks,
never challenges, never modifies a response. Enforcement is a separate decision
made elsewhere, with the evidence this produces.

---

## Install

```bash
composer require webdecoy/sensor
```

## Use it

Pick the narrowest integration your stack allows. In order of preference:

### A framework middleware (preferred)

You have a request object, so use it. Nothing global, nothing to remember.

```php
use WebDecoy\Sensor\{Sensor, Config, Request};

$sensor = new Sensor(new Config(
    apiKey: (string) getenv('WEBDECOY_API_KEY'),
    framework: 'laravel',             // metadata only; the source is always php_sensor
    trustedProxies: ['10.0.0.0/8'],   // see below, this one matters
));

// Laravel: in a terminable middleware, so reporting happens after the
// response has already been sent to the visitor.
public function terminate($request, $response): void
{
    $this->sensor->observe(new Request(
        $request->method(),
        $request->fullUrl(),
        (string) $request->server('REMOTE_ADDR', ''),
        $request->headers->all()
    ));
}
```

### `auto_prepend_file` (covers everything, bigger blast radius)

For a host where you want coverage without touching application code.

```ini
; php.ini
auto_prepend_file = /path/to/vendor/webdecoy/sensor/bootstrap.php
```

```apache
# .htaccess, which LiteSpeed also honours
php_value auto_prepend_file /path/to/vendor/webdecoy/sensor/bootstrap.php
```

Configure it from the environment:

```bash
WEBDECOY_API_KEY=sk_live_...
WEBDECOY_TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12
WEBDECOY_FRAMEWORK=laravel        # optional, metadata only
```

**Understand what this switches on.** A prepended file runs for *every* PHP
process on the host: web requests, cron jobs, queue workers, `composer install`.
The sensor skips the CLI by default for that reason, but the blast radius is the
whole machine rather than one application. Prefer a middleware where you have
one.

---

## Turning it off

Two ways, because an operator whose site is misbehaving needs it off *now*,
without a deploy and without waiting for us.

```bash
WEBDECOY_DISABLE=1            # if you can restart PHP
```

```bash
# if you cannot: point at a path, then create the file
WEBDECOY_DISABLE_FILE=/var/run/webdecoy.disabled
touch /var/run/webdecoy.disabled
```

Either one stops the sensor before it does anything else.

## Uninstalling

Remove the configuration first and the package last. The order matters for
`auto_prepend_file`: PHP refuses every request on the host if the prepended file
is missing, so deleting the package while php.ini still points at it takes the
site down.

1. **Remove the registration.**
   - Middleware: delete the middleware from your framework's middleware list
     (in Laravel, `bootstrap/app.php` or `app/Http/Kernel.php`) and deploy.
   - `auto_prepend_file`: delete the line from `php.ini`, or the `php_value`
     line from `.htaccess`.
2. **Reload PHP** so the change takes effect: `sudo systemctl reload php8.3-fpm`
   (use your version), `sudo apachectl graceful` for Apache with mod_php, or
   `sudo /usr/local/lsws/bin/lswsctrl restart` for LiteSpeed. An `.htaccess`
   change needs no reload.
3. **Check it stopped.** Send the test request from
   [Testing your install](#testing-your-install). No new test detection should
   appear in your dashboard.
4. **Remove the package and settings:** `composer remove webdecoy/sensor`, then
   delete the `WEBDECOY_*` environment variables.

---

## Trusted proxies: the setting to get right

**Default is empty, which means the socket address is used and forwarding
headers are ignored.** That is correct for a server with nothing in front of it
and wrong for one behind a CDN or load balancer.

If you are behind Cloudflare, a load balancer, or any reverse proxy, list it:

```php
trustedProxies: ['10.0.0.0/8', '172.16.0.0/12']
```

Get this wrong and nothing errors. Every visitor collapses onto one address, the
address of your proxy, which silently defeats rate limiting and makes actor
correlation meaningless. It looks exactly like normal operation.

The sensor walks `X-Forwarded-For` from the right, skipping hops you have
declared trusted, and stops at the first one you have not. The leftmost entry is
whatever the client claimed, so it is never believed on its own.

---

## Tripwire paths

Nobody browses to `/.env` by accident. A request for one is not suspicious, it
is conclusive: the caller is enumerating for credentials, and no JavaScript,
fingerprint, or reputation lookup was needed to know it. That makes a trap hit
the most valuable thing a server-side sensor can observe, and the cheapest,
since it is a string comparison on the path.

Eighteen paths are armed by default (credential files, source-control metadata,
database dumps, debug endpoints). Add your own:

```php
tripwirePaths: ['/admin-backup', '/old-wp-config.txt']
```

```bash
WEBDECOY_TRIPWIRE_PATHS=/admin-backup,/old-wp-config.txt
```

**Matching a tripwire changes nothing about the response.** The sensor does not
block, redirect, or serve anything different. It reports, and reports honestly
that a trap was reached. What happens next is a decision made elsewhere, with
more context than a single request has.

Matching is an exact comparison on the normalized path (lowercased, query and
fragment removed, trailing slash trimmed). Deliberately not a prefix or
substring match: a legitimate page whose URL merely contains one of these
strings would otherwise register as a trap hit, and a false positive on the
heaviest signal we have costs more than a missed scan.

Trap hits are checked before the static-asset skip, because several bait paths
end in an extension that skip list would otherwise discard (`/backup.zip`,
`/database.sql`, `/.DS_Store`).

The same eighteen paths ship in the Node SDK and the WordPress plugin, so one
request is a trap hit on every stack or on none.

---

## What it sends

The full wire contract is public:
**<https://docs.webdecoy.com/reference/sensor-protocol/>**

Request metadata only: user agent, resolved client IP, URL, method, and the
client's header *names* plus `Accept-Language` and `Accept-Encoding`.

It does not send request or response bodies, cookie values, or credentials.
Header names, not values, because the name set is what carries the signal and
your visitors' header values are not ours to collect.

---

## Testing your install

```bash
curl -A "WebDecoy-Test/1.0" https://your-site.example/
```

A detection appears in your dashboard, labelled as a test and excluded from
statistics, billing, and enforcement. If one does not appear, the sensor is not
seeing the request, which is the failure worth catching: a sensor reporting
nothing looks exactly like a quiet site.

---

## Behaviour you can rely on

- **It never throws.** Every path is wrapped. A sensor that raises into your
  application is a broken site, and no amount of bot visibility is worth that.
- **It fails open.** Unreachable, slow, or erroring: your request is served.
- **It is bounded.** 500ms to connect, 1.5s total, abandoned rather than
  retried. A failed report pauses sending for 30 seconds, so an outage costs one
  attempt per window, not one per page view.
- **It reports after your response, where PHP allows it.** See below.
- **It skips static assets.** They are noise and they cost you volume.

## What your visitors wait for

The sensor reports at shutdown. Whether the visitor waits for that depends on
how PHP runs:

- **PHP-FPM** (nginx, Caddy, Apache with `proxy_fcgi`) and **LiteSpeed**: the
  response is handed back first, then the report is sent. Visitors do not wait.
- **Apache mod_php and other SAPIs**: PHP has no way to release the response
  early, so the visitor waits for the report. With a healthy endpoint that is
  one network round trip to WebDecoy on every report. When WebDecoy is slow or
  unreachable it is at most 500ms (no connection) or 1.5s (no answer), and only
  for one request per 30-second pause.

Measured with the sensor loaded through `auto_prepend_file`, ten requests per case,
the sensor's pause cleared before each one (worst case), against a stand-in
endpoint on the same Docker network:

| Endpoint | PHP-FPM 8.3 + nginx | Apache 2.4 + mod_php 8.3 |
| --- | --- | --- |
| Healthy | 1ms | 2ms (one round trip) |
| Answers after 5s | 1ms | 1.51s |
| No answer (blackholed) | 1ms | 507ms |
| Connection refused | 1ms | 1ms |
| DNS failure | 1ms | 4ms |

Every response was a 200 with an unchanged body. Under PHP-FPM a stalled report
still holds its worker for up to 1.5s after the response is sent, so a pool
with very few workers can queue the next request briefly.

The limits leave room for a normal report: a fresh HTTPS connection to
WebDecoy's ingest typically takes 200 to 350ms, so a tighter cap would drop
healthy reports and pause the sensor.

If you run mod_php and that round trip matters, run PHP-FPM, or use the kill
switch while you decide.

## Requirements

PHP 8.1+, `ext-curl`, `ext-json`.

8.1 is the real floor, not a preference: the package uses `readonly` promoted
properties, which earlier versions cannot parse. Through v0.1.0 `composer.json`
claimed 7.4, so Composer would install happily on 7.4 or 8.0 and the code then
failed to parse. That matters more than a normal incompatibility here, because a
parse error happens before any of this package's error handling can run: under
`auto_prepend_file` it would take down every PHP request on the host. Declaring
8.1 makes Composer refuse the install instead.

## Note for maintainers

**The source of truth is `php-sensor/` in the WebDecoy application monorepo.**
`WebDecoy/php-sensor`, which is what Composer and Packagist read, is an output
of it.

Release from the monorepo:

```bash
cd php-sensor && ./release.sh 0.2.0
```

That checks `Sensor::VERSION` matches the tag, runs the tests, syncs, pushes,
and tags. Do not edit `WebDecoy/php-sensor` directly: a change made there is
lost on the next release, and a hand-copied mirror is the drift this project has
already paid for once with the WordPress plugin.

This package is deliberately **not** bundled inside the WordPress plugin.
WordPress.org's Plugin Check reports every `curl_*` call as an error, so a
plugin shipping this file would fail review. Keeping the sensor standalone is
what lets a WordPress plugin pass review while non-WordPress PHP can still
report detections.

---

## What the sensor reports as

Every report from this package carries `source: php_sensor`. That value is
fixed: WebDecoy attributes, buckets and scores a detection by its source, and
it can only do that for values agreed in advance. A value chosen per install
shows on the dashboard as "unknown" and counts as no install at all.

The framework or adapter you run it under is still worth knowing, so say it
where nothing depends on it:

```php
new Config(apiKey: ..., framework: 'laravel')
```

```bash
WEBDECOY_FRAMEWORK=laravel
```

It is sent as `metadata.framework`.

**Upgrading from a custom source.** Releases before 1.1 accepted any `source`
value, and this README said to send `laravel_middleware`. That still works and
nothing breaks: a custom value is treated as the framework name when no
framework is given (`laravel_middleware` becomes `framework: laravel`), the
wire source becomes `php_sensor`, and the value you configured is reported as
`metadata.configured_source` so the install can be found and updated. `source`
and `WEBDECOY_SOURCE` are deprecated and will be removed in 2.0. Rows already
stored under the old value keep their meaning; WebDecoy recognises
`laravel_middleware` as this package.
