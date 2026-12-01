<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * The default transport.
 *
 * NOTE FOR ANYONE MOVING THIS CODE: it must never be bundled inside a
 * WordPress plugin. WordPress.org's Plugin Check reports every curl_* call as
 * an ERROR, so a plugin carrying this file fails review. That constraint is why
 * this package is standalone.
 *
 * Bounded and silent on purpose. A sensor that can slow a page down, or raise
 * an exception into someone else's application, is worse than no sensor.
 *
 * Two things keep a WebDecoy outage from becoming the host's latency problem:
 *
 *  - Reports are sent at shutdown, after fastcgi_finish_request() (PHP-FPM)
 *    or litespeed_finish_request() (LiteSpeed) hands the response back, so
 *    the visitor never waits. Other SAPIs, Apache mod_php among them, have no
 *    such call: there the visitor waits for the report, bounded by the
 *    timeouts below (measured in #875).
 *  - A report that fails (no answer, 429 or 5xx) pauses sending for
 *    BACKOFF_SECONDS across every request on this host, so an outage costs one
 *    attempt per window rather than one per page view. The pause is kept in
 *    APCu when it is available, otherwise in a small file in the temp dir.
 */
final class CurlTransport implements Transport
{
    public const BACKOFF_SECONDS = 30;

    /** Most reports one request may queue. */
    private const MAX_QUEUED = 5;

    /** @var array<int,array{0:string,1:string,2:string}> */
    private array $queue = [];

    private bool $registered = false;

    public function __construct(
        private int $timeoutMs = 1500,
        private int $connectTimeoutMs = 500,
        private bool $defer = true,
        private ?string $stateFile = null
    ) {
    }

    /** @param array<string,mixed> $payload */
    public function send(string $url, string $apiKey, array $payload): void
    {
        if ($this->backingOff()) {
            return;
        }

        $body = json_encode($payload);
        if ($body === false) {
            return;
        }

        if (!$this->defer) {
            $this->deliver($url, $apiKey, $body);
            return;
        }

        if (count($this->queue) >= self::MAX_QUEUED) {
            return;
        }
        $this->queue[] = [$url, $apiKey, $body];
        if (!$this->registered) {
            $this->registered = true;
            register_shutdown_function([$this, 'flush']);
        }
    }

    /**
     * Shutdown handler: release the visitor first, then report.
     *
     * @internal
     */
    public function flush(): void
    {
        if ($this->queue === []) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        }
        $queue = $this->queue;
        $this->queue = [];
        foreach ($queue as [$url, $apiKey, $body]) {
            if ($this->backingOff()) {
                return;
            }
            $this->deliver($url, $apiKey, $body);
        }
    }

    /** Whether sending is paused after a failed report. */
    public function backingOff(): bool
    {
        $until = $this->readPause();
        return $until > time();
    }

    private function deliver(string $url, string $apiKey, string $body): void
    {
        $ch = curl_init();
        if ($ch === false) {
            return;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $this->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
                'User-Agent: webdecoy-php-sensor/' . Sensor::VERSION,
                'Expect:',
            ],
        ]);

        // The result is used only to decide whether to pause. There is nothing
        // useful a sensor can do about a failed report, and retrying would turn
        // a WebDecoy outage into a latency problem for someone else's visitors.
        $ok = @curl_exec($ch) !== false;
        $code = (int) @curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!$ok || $code === 0 || $code === 429 || $code >= 500) {
            $this->writePause(time() + self::BACKOFF_SECONDS);
        }

        // curl_close() has been a no-op since PHP 8.0 and emits a deprecation
        // from 8.5. A library that sprays notices into someone else's error log
        // is a library they uninstall, so it is called only where it still
        // means something. The handle is released either way.
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
    }

    private function stateFile(): string
    {
        return $this->stateFile ?? (rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'webdecoy-sensor-pause');
    }

    private function useApcu(): bool
    {
        return $this->stateFile === null && function_exists('apcu_enabled') && @apcu_enabled();
    }

    private function readPause(): int
    {
        if ($this->useApcu()) {
            $v = @apcu_fetch('webdecoy_sensor_pause');
            return is_int($v) ? $v : 0;
        }
        $v = @file_get_contents($this->stateFile());
        return $v === false ? 0 : (int) $v;
    }

    private function writePause(int $until): void
    {
        if ($this->useApcu()) {
            @apcu_store('webdecoy_sensor_pause', $until, self::BACKOFF_SECONDS);
            return;
        }
        @file_put_contents($this->stateFile(), (string) $until, LOCK_EX);
    }
}
