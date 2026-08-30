<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * How a detection reaches WebDecoy.
 *
 * An interface so tests do not make network calls, and so a host application
 * that already owns an HTTP client (Guzzle, a queue, a background worker) can
 * supply its own rather than paying for a second one.
 *
 * An implementation MUST NOT throw. Reporting is not worth a visitor's request.
 */
interface Transport
{
    /** @param array<string,mixed> $payload */
    public function send(string $url, string $apiKey, array $payload): void;
}
