<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * The one answer to "what is this request's client address".
 *
 * There is no second one in this package, deliberately. Client-IP resolution
 * duplicated across call sites is a reliable source of drift: a correction
 * lands in one and not the others, and every site left behind quietly lets a
 * client choose its own rate-limit key. One implementation, used everywhere.
 *
 * Two rules, and both matter:
 *
 * 1. Forwarding headers are honoured ONLY when the connection arrives from an
 *    address you have declared trusted. Anyone can send X-Forwarded-For.
 * 2. The walk goes RIGHT to left, skipping addresses you trust, and stops at
 *    the first one you do not. The leftmost entry is whatever the client
 *    claimed; the rightmost untrusted one is the earliest hop you can actually
 *    vouch for.
 *
 * Getting this wrong does not raise an error. It collapses every visitor onto
 * one address, which silently defeats rate limiting and actor correlation, and
 * looks exactly like normal operation.
 */
final class ClientIp
{
    /**
     * @param string[] $trustedProxies CIDR blocks or bare addresses whose
     *                                 forwarding headers may be believed.
     */
    public function __construct(private array $trustedProxies = [])
    {
    }

    /**
     * Resolve the client address from the peer and its forwarding headers.
     *
     * @param string               $remoteAddr The socket peer.
     * @param array<string,string> $headers    Lowercased header name => value.
     */
    public function resolve(string $remoteAddr, array $headers): string
    {
        $remoteAddr = $this->normalize($remoteAddr);

        // Secure by default. With nothing declared trusted we believe the
        // socket and nothing else, which is correct for a host with no proxy
        // in front and safe for one whose operator has not told us yet.
        if ($this->trustedProxies === [] || !$this->isTrusted($remoteAddr)) {
            return $remoteAddr;
        }

        $forwarded = $headers['x-forwarded-for'] ?? '';
        if ($forwarded === '') {
            // A trusted proxy that forwarded nothing. Some send only these.
            foreach (['cf-connecting-ip', 'true-client-ip', 'x-real-ip'] as $single) {
                $candidate = $this->normalize($headers[$single] ?? '');
                if ($candidate !== '' && $this->isIp($candidate)) {
                    return $candidate;
                }
            }
            return $remoteAddr;
        }

        $hops = array_map(
            fn (string $h): string => $this->normalize($h),
            explode(',', $forwarded)
        );

        // Right to left: the last hop is the one nearest us.
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $hop = $hops[$i];
            if ($hop === '' || !$this->isIp($hop)) {
                // A malformed entry ends the walk. Skipping it would let a
                // client insert junk to push the walk past a real proxy.
                return $remoteAddr;
            }
            if (!$this->isTrusted($hop)) {
                return $hop;
            }
        }

        // Every hop was ours, so the client is one of our own proxies.
        return $remoteAddr;
    }

    /**
     * Normalize an address so the same client keys identically everywhere.
     *
     * IPv4-mapped IPv6, bracketed IPv6, zone identifiers, and appended ports
     * all describe one client while comparing unequal as strings.
     */
    public function normalize(string $raw): string
    {
        $ip = trim($raw);
        if ($ip === '') {
            return '';
        }

        // "[2001:db8::1]:443" or "[2001:db8::1]"
        if ($ip[0] === '[') {
            $close = strpos($ip, ']');
            if ($close !== false) {
                $ip = substr($ip, 1, $close - 1);
            }
        } elseif (substr_count($ip, ':') === 1 && strpos($ip, '.') !== false) {
            // "203.0.113.1:443" — one colon and a dot means v4 with a port.
            $ip = substr($ip, 0, (int) strpos($ip, ':'));
        }

        // Zone id, as in fe80::1%eth0.
        $percent = strpos($ip, '%');
        if ($percent !== false) {
            $ip = substr($ip, 0, $percent);
        }

        // ::ffff:203.0.113.1 is the same host as 203.0.113.1.
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }

        return $ip;
    }

    private function isIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    private function isTrusted(string $ip): bool
    {
        foreach ($this->trustedProxies as $range) {
            if ($this->inRange($ip, (string) $range)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Match an address against a CIDR block or a bare address.
     *
     * Compares whole bytes and then the remaining bits, so a prefix that ends
     * mid-byte (a /12, a /27) is honoured rather than rounded. Getting that
     * wrong widens the trusted set silently.
     */
    private function inRange(string $ip, string $range): bool
    {
        if (strpos($range, '/') === false) {
            return $this->normalize($range) === $ip;
        }

        [$subnet, $bitsRaw] = explode('/', $range, 2);
        $subnet = $this->normalize($subnet);
        $bits = (int) $bitsRaw;

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false) {
            return false;
        }
        // Never compare a v4 address against a v6 block, or the byte
        // comparison below succeeds on a coincidence.
        if (strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        if ($bits < 0 || $bits > strlen($ipBin) * 8) {
            return false;
        }

        $wholeBytes = intdiv($bits, 8);
        if ($wholeBytes > 0 && strncmp($ipBin, $subnetBin, $wholeBytes) !== 0) {
            return false;
        }

        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }

        $mask = ~((1 << (8 - $remaining)) - 1) & 0xFF;
        return (ord($ipBin[$wholeBytes]) & $mask) === (ord($subnetBin[$wholeBytes]) & $mask);
    }
}
