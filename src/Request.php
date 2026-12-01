<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * One observed HTTP request, as plain data.
 *
 * The seam exists so the sensor is not welded to $_SERVER. The PHP core in the
 * WordPress plugin reads superglobals through a private accessor with no way to
 * inject, which makes it untestable without faking globals and unreliable under
 * Swoole, RoadRunner and FrankenPHP, where $_SERVER is not per-request.
 *
 * fromGlobals() is the convenience for classic mod_php and FPM. Anything else
 * builds this from its own framework request object.
 */
final class Request
{
    /** @var array<string,string> Lowercased header name => value. */
    public readonly array $headers;

    /**
     * @param array<string,string|array<int,string>> $headers Header name =>
     *        value. Frameworks (Laravel, Symfony, PSR-7) hand over each header
     *        as a list of values; those are joined with ", " as HTTP combines
     *        repeated headers. Names are lowercased here.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly string $remoteAddr,
        array $headers
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            if (is_array($value)) {
                $value = implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
            } elseif (!is_scalar($value)) {
                continue;
            }
            $normalized[strtolower($name)] = (string) $value;
        }
        $this->headers = $normalized;
    }

    /** @param array<string,mixed>|null $server Defaults to $_SERVER. */
    public static function fromGlobals(?array $server = null): self
    {
        $server = $server ?? $_SERVER;

        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            if (strpos($key, 'HTTP_') === 0) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        // These two arrive without the HTTP_ prefix.
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $name) {
            if (isset($server[$k]) && is_scalar($server[$k])) {
                $headers[$name] = (string) $server[$k];
            }
        }

        $https = (string) ($server['HTTPS'] ?? '');
        $scheme = ($https !== '' && strtolower($https) !== 'off') ? 'https' : 'http';
        $host = (string) ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? '');
        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        return new self(
            strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')),
            $host === '' ? $uri : $scheme . '://' . $host . $uri,
            (string) ($server['REMOTE_ADDR'] ?? ''),
            $headers
        );
    }

    public function userAgent(): string
    {
        return $this->headers['user-agent'] ?? '';
    }

    public function referer(): string
    {
        return $this->headers['referer'] ?? '';
    }

    /** The path alone, without query or fragment. */
    public function path(): string
    {
        $path = (string) parse_url($this->url, PHP_URL_PATH);
        return $path === '' ? '/' : $path;
    }
}
