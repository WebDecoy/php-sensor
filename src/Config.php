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
        public readonly string $source = 'php_sensor',
        public readonly array $trustedProxies = [],
        public readonly string $endpoint = '',
        public readonly bool $skipCli = true,
        public readonly bool $skipWordPress = true,
        public readonly string $killSwitchFile = '',
        /** @param string[] $tripwirePaths Extra bait paths beyond the defaults. */
        public readonly array $tripwirePaths = []
    ) {
    }

    public static function fromEnvironment(): self
    {
        $proxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) self::env('WEBDECOY_TRUSTED_PROXIES', ''))
        )));

        return new self(
            apiKey: (string) self::env('WEBDECOY_API_KEY', ''),
            source: (string) self::env('WEBDECOY_SOURCE', 'php_sensor'),
            trustedProxies: $proxies,
            endpoint: (string) self::env('WEBDECOY_ENDPOINT', ''),
            skipCli: self::boolEnv('WEBDECOY_REPORT_CLI', false) === false,
            skipWordPress: self::boolEnv('WEBDECOY_REPORT_WORDPRESS', false) === false,
            killSwitchFile: (string) self::env('WEBDECOY_DISABLE_FILE', ''),
            tripwirePaths: array_values(array_filter(array_map(
                'trim',
                explode(',', (string) self::env('WEBDECOY_TRIPWIRE_PATHS', ''))
            )))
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
