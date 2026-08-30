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
 */
final class CurlTransport implements Transport
{
    public function __construct(
        private int $timeoutMs = 400,
        private int $connectTimeoutMs = 200
    ) {
    }

    /** @param array<string,mixed> $payload */
    public function send(string $url, string $apiKey, array $payload): void
    {
        $body = json_encode($payload);
        if ($body === false) {
            return;
        }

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

        // Deliberately ignoring the result. There is nothing useful a sensor
        // can do about a failed report in the middle of serving a page, and
        // retrying would turn a reporting failure into a latency problem for
        // the visitor, which is a strictly worse trade.
        @curl_exec($ch);

        // curl_close() has been a no-op since PHP 8.0 and emits a deprecation
        // from 8.5. A library that sprays notices into someone else's error log
        // is a library they uninstall, so it is called only where it still
        // means something. The handle is released either way.
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
    }
}
