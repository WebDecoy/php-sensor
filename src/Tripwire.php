<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * Paths that exist only to be asked for.
 *
 * Nobody browses to /.env. A request for one is not suspicious, it is
 * conclusive: the caller is enumerating for credentials, and it needed no
 * JavaScript, no fingerprint and no reputation lookup for us to know it.
 *
 * That makes this the most valuable thing a server-side sensor can observe,
 * and the cheapest. It is a string comparison on the path.
 *
 * IMPORTANT: matching a path here does NOT mean the sensor blocks or serves
 * anything different. It reports, and reports honestly that a trap was reached.
 * What happens next is a decision made elsewhere with more context.
 *
 * KEEP IN SYNC with DEFAULT_TRIPWIRE_PATHS in the Node SDK
 * (packages/webdecoy/src/rules/tripwire-rule.ts) and TripwireRule.php in the
 * WordPress plugin. Three lists, one meaning: a path present in one and absent
 * from another means the same request is a trap hit on one stack and invisible
 * on the next.
 */
final class Tripwire
{
    /**
     * The default bait set: credential files, source-control metadata, database
     * dumps and debug endpoints. All are things a real visitor never requests
     * and an automated scanner always does.
     */
    public const DEFAULT_PATHS = [
        '/.git/config',
        '/.git/HEAD',
        '/.env',
        '/.env.local',
        '/.env.production',
        '/wp-config.php',
        '/config.php',
        '/.aws/credentials',
        '/.ssh/id_rsa',
        '/backup.zip',
        '/backup.sql',
        '/database.sql',
        '/dump.sql',
        '/.DS_Store',
        '/phpinfo.php',
        '/server-status',
        '/actuator/env',
        '/.vscode/sftp.json',
    ];

    /** @var array<string,true> */
    private array $paths;

    /**
     * @param string[] $extra           Additional paths for this site.
     * @param bool     $includeDefaults Whether to arm the default set.
     */
    public function __construct(array $extra = [], bool $includeDefaults = true)
    {
        $this->paths = [];
        if ($includeDefaults) {
            foreach (self::DEFAULT_PATHS as $p) {
                $this->paths[self::normalize($p)] = true;
            }
        }
        foreach ($extra as $p) {
            $n = self::normalize((string) $p);
            if ($n !== '') {
                $this->paths[$n] = true;
            }
        }
    }

    /**
     * Was this path a trap?
     *
     * Exact match on the normalized path, deliberately. Prefix or substring
     * matching would turn a legitimate /config.php.bak page, or any URL that
     * merely contains one of these strings, into a false trap hit, and a false
     * positive on the heaviest signal we have is far more expensive than a
     * missed scan.
     */
    public function isHit(string $path): bool
    {
        return isset($this->paths[self::normalize($path)]);
    }

    /** Lowercased, query and fragment removed, trailing slash trimmed. */
    private static function normalize(string $path): string
    {
        $p = strtolower(trim($path));
        foreach (['?', '#'] as $cut) {
            $at = strpos($p, $cut);
            if ($at !== false) {
                $p = substr($p, 0, $at);
            }
        }
        if (strlen($p) > 1 && substr($p, -1) === '/') {
            $p = rtrim($p, '/');
        }
        return $p;
    }
}
