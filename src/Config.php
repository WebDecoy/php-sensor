<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * How the sensor is configured, and how it is turned off.
 *
 * Everything can come from the environment, because the intended deployment is
 * auto_prepend_file, where there is no application bootstrap to read a config
 * file from and no framework container to ask.
 */
final class Config
{
    /**
     * The one source value this package writes.
     *
     * Fixed on purpose. WebDecoy attributes, buckets and scores a detection by
     * its source, and it can only do that for values it has agreed to in
     * advance; a value chosen per install is a value the dashboard shows as
     * "unknown" and activation counts as no install at all. The framework or
     * adapter the sensor runs under is real information, so it travels in
     * `metadata.framework` instead, where nothing depends on it.
     */
    public const WIRE_SOURCE = 'php_sensor';

    /** Always self::WIRE_SOURCE. Kept as a property so nothing that read it breaks. */
    public readonly string $source;

    /**
     * The framework or adapter this sensor runs under: 'laravel', 'symfony',
     * 'magento', or '' when it was not said. Sent as metadata, never as the
     * source.
     */
    public readonly string $framework;

    /**
     * What `source` was configured as before this package fixed it, when that
     * was something other than the wire value. Sent as metadata so an install
     * that still sets the old option can be found and updated; empty otherwise.
     */
    public readonly string $configuredSource;

    /**
     * @param string $source DEPRECATED. Earlier releases and README examples
     *                       accepted any value here ('laravel_middleware'). It
     *                       is still accepted: a value other than the wire
     *                       source is treated as the framework name when no
     *                       framework was given, and reported as
     *                       `metadata.configured_source`, so nothing breaks and
     *                       the install can be found. The wire source is
     *                       always self::WIRE_SOURCE.
     * @param string[] $trustedProxies CIDR blocks or addresses whose forwarding
     *                                 headers may be believed. EMPTY BY DEFAULT:
     *                                 with nothing declared we trust the socket
     *                                 and nothing else, which is wrong for a
     *                                 site behind a CDN and safe for one that
     *                                 is not. Safe is the right default when we
     *                                 cannot know.
     */
    public function __construct(
        public readonly string $apiKey = '',
        string $source = self::WIRE_SOURCE,
        public readonly array $trustedProxies = [],
        public readonly string $endpoint = '',
        public readonly bool $skipCli = true,
        public readonly bool $skipWordPress = true,
        public readonly string $killSwitchFile = '',
        /** @param string[] $tripwirePaths Extra bait paths beyond the defaults. */
        public readonly array $tripwirePaths = [],
        string $framework = ''
    ) {
        $source = trim($source);
        $framework = self::normalizeFramework($framework);

        $this->source = self::WIRE_SOURCE;
        if ($source === '' || $source === self::WIRE_SOURCE) {
            $this->configuredSource = '';
            $this->framework = $framework;
            return;
        }

        // The deprecated path. The old advice was to name the adapter in the
        // source, so the value is almost certainly a framework name with a
        // suffix ('laravel_middleware'). Keep what it said, verbatim, and
        // derive the framework from it only when none was given.
        $this->configuredSource = $source;
        $this->framework = $framework !== '' ? $framework : self::frameworkFromLegacySource($source);
    }

    public static function fromEnvironment(): self
    {
        $proxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) self::env('WEBDECOY_TRUSTED_PROXIES', ''))
        )));

        return new self(
            apiKey: (string) self::env('WEBDECOY_API_KEY', ''),
            // WEBDECOY_SOURCE is deprecated and still honoured; see the constructor.
            source: (string) self::env('WEBDECOY_SOURCE', self::WIRE_SOURCE),
            trustedProxies: $proxies,
            endpoint: (string) self::env('WEBDECOY_ENDPOINT', ''),
            skipCli: self::boolEnv('WEBDECOY_REPORT_CLI', false) === false,
            skipWordPress: self::boolEnv('WEBDECOY_REPORT_WORDPRESS', false) === false,
            killSwitchFile: (string) self::env('WEBDECOY_DISABLE_FILE', ''),
            tripwirePaths: array_values(array_filter(array_map(
                'trim',
                explode(',', (string) self::env('WEBDECOY_TRIPWIRE_PATHS', ''))
            ))),
            framework: (string) self::env('WEBDECOY_FRAMEWORK', '')
        );
    }

    /**
     * Whether the sensor is switched off.
     *
     * TWO WAYS, and both are deliberate. An operator whose site is misbehaving
     * needs to stop this without a deploy, without editing php.ini, and without
     * waiting for us. The environment variable covers the case where they can
     * restart PHP; the file covers the case where they cannot, because dropping
     * a file needs nothing but shell access.
     *
     * A sensor that cannot be switched off without a deploy is one an operator
     * cannot recover from at the moment they most need to.
     */
    public function disabled(): bool
    {
        if (self::boolEnv('WEBDECOY_DISABLE', false)) {
            return true;
        }
        if ($this->killSwitchFile !== '' && @file_exists($this->killSwitchFile)) {
            return true;
        }
        return false;
    }

    /** Lower-case, one token, so 'Laravel' and 'laravel' are the same framework. */
    private static function normalizeFramework(string $framework): string
    {
        $framework = strtolower(trim($framework));
        return preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/', $framework) === 1 ? $framework : '';
    }

    /**
     * 'laravel_middleware' -> 'laravel', 'symfony-kernel' -> 'symfony',
     * 'custom' -> 'custom'. The first token is the framework; the rest was the
     * old way of saying "middleware".
     */
    private static function frameworkFromLegacySource(string $source): string
    {
        $parts = preg_split('/[_\-.]/', strtolower(trim($source)), 2) ?: [];
        return self::normalizeFramework($parts[0] ?? '');
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
        }
        return is_scalar($value) && (string) $value !== '' ? (string) $value : $default;
    }

    private static function boolEnv(string $key, bool $default): bool
    {
        $raw = strtolower(trim(self::env($key, $default ? '1' : '0')));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }
}
