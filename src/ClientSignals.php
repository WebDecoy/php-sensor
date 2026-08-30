<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * The `cs` block: the ORIGINAL client's fingerprint material.
 *
 * This is the field most easily forgotten and the most expensive to omit. Your
 * sensor reports over its own HTTP connection, so the request WebDecoy receives
 * carries your server's headers, not the visitor's. Without `cs` the network
 * fingerprint tier is empty and the header score is zero. Worse, every
 * detection you send then fingerprints as the same actor: your reporter. That
 * collapses unrelated crawlers into a single identity, and any conclusion drawn
 * about that identity is meaningless.
 *
 * Header NAMES only, never values. The name set is what carries the entropy,
 * and a sensor has no business shipping its visitors' cookies to get it. The
 * two values that are sent, Accept-Language and Accept-Encoding, are read
 * directly by the fingerprint tier.
 */
final class ClientSignals
{
    /**
     * Header name prefixes and names added by infrastructure rather than by the
     * client. Stripping them is what makes the same visitor fingerprint alike
     * whether they were seen at a CDN edge or at your origin.
     */
    private const INFRASTRUCTURE_PREFIXES = ['cf-', 'x-forwarded-', 'x-amz-', 'x-azure-', 'fastly-', 'akamai-', 'x-vercel-'];

    private const INFRASTRUCTURE_NAMES = [
        'x-real-ip', 'true-client-ip', 'forwarded', 'x-request-id',
        'x-correlation-id', 'x-envoy-external-address', 'via',
        'x-original-forwarded-for', 'x-client-ip',
    ];

    /**
     * @param array<string,string> $headers Lowercased header name => value.
     * @return array{hn: string[], al: string, ae: string}
     */
    public static function fromHeaders(array $headers): array
    {
        $names = [];
        foreach (array_keys($headers) as $name) {
            $name = strtolower((string) $name);
            if (self::isInfrastructure($name)) {
                continue;
            }
            $names[] = $name;
        }

        // Sorted and de-duplicated so the same client produces the same set
        // regardless of the order the server happened to expose them in.
        $names = array_values(array_unique($names));
        sort($names);

        return [
            'hn' => $names,
            'al' => (string) ($headers['accept-language'] ?? ''),
            'ae' => (string) ($headers['accept-encoding'] ?? ''),
        ];
    }

    private static function isInfrastructure(string $name): bool
    {
        foreach (self::INFRASTRUCTURE_PREFIXES as $prefix) {
            if (strpos($name, $prefix) === 0) {
                return true;
            }
        }
        return in_array($name, self::INFRASTRUCTURE_NAMES, true);
    }
}
