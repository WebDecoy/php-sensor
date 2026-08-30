<?php

declare(strict_types=1);

namespace WebDecoy\Sensor\Tests;

use PHPUnit\Framework\TestCase;
use WebDecoy\Sensor\ClientIp;

/**
 * Getting client-IP resolution wrong does not raise an error. It collapses
 * every visitor onto one address, which silently defeats rate limiting and
 * actor correlation while looking like normal operation. It is pinned here
 * rather than trusted.
 */
final class ClientIpTest extends TestCase
{
    public function testWithNoTrustedProxiesTheSocketWins(): void
    {
        $r = new ClientIp([]);
        self::assertSame('203.0.113.9', $r->resolve('203.0.113.9', [
            'x-forwarded-for' => '1.2.3.4',
        ]), 'forwarding headers must be ignored when nothing is declared trusted');
    }

    public function testForwardedHeaderFromAnUntrustedPeerIsIgnored(): void
    {
        $r = new ClientIp(['10.0.0.0/8']);
        self::assertSame('198.51.100.5', $r->resolve('198.51.100.5', [
            'x-forwarded-for' => '1.2.3.4',
        ]), 'anyone can send X-Forwarded-For; only a trusted peer is believed');
    }

    public function testWalksRightToLeftPastTrustedHops(): void
    {
        $r = new ClientIp(['10.0.0.0/8']);
        self::assertSame('203.0.113.7', $r->resolve('10.0.0.1', [
            'x-forwarded-for' => '203.0.113.7, 10.0.0.9, 10.0.0.1',
        ]));
    }

    /**
     * The leftmost entry is whatever the CLIENT claimed. Trusting it is how a
     * visitor picks its own rate-limit key.
     */
    public function testAttackerCannotForgeTheClientAddress(): void
    {
        $r = new ClientIp(['10.0.0.0/8']);
        self::assertSame('203.0.113.7', $r->resolve('10.0.0.1', [
            'x-forwarded-for' => '9.9.9.9, 203.0.113.7, 10.0.0.1',
        ]), 'the injected 9.9.9.9 must not win');
    }

    public function testMalformedHopEndsTheWalk(): void
    {
        $r = new ClientIp(['10.0.0.0/8']);
        self::assertSame('10.0.0.1', $r->resolve('10.0.0.1', [
            'x-forwarded-for' => '203.0.113.7, not-an-ip, 10.0.0.1',
        ]), 'skipping junk would let a client push the walk past a real proxy');
    }

    public function testCloudflareHeaderOnlyWhenPeerIsTrusted(): void
    {
        $trusted = new ClientIp(['10.0.0.0/8']);
        self::assertSame('203.0.113.7', $trusted->resolve('10.0.0.1', ['cf-connecting-ip' => '203.0.113.7']));

        $untrusted = new ClientIp(['10.0.0.0/8']);
        self::assertSame('198.51.100.2', $untrusted->resolve('198.51.100.2', ['cf-connecting-ip' => '203.0.113.7']));
    }

    /** A prefix ending mid-byte must be honoured, not rounded to a byte. */
    public function testMidByteCidrPrefix(): void
    {
        $r = new ClientIp(['203.0.113.0/28']);
        self::assertSame('9.9.9.9', $r->resolve('203.0.113.5', ['x-forwarded-for' => '9.9.9.9']), '.5 is inside /28');

        $r2 = new ClientIp(['203.0.113.0/28']);
        self::assertSame('203.0.113.200', $r2->resolve('203.0.113.200', ['x-forwarded-for' => '9.9.9.9']), '.200 is outside /28');
    }

    public function testV4IsNeverMatchedAgainstAV6Block(): void
    {
        $r = new ClientIp(['2001:db8::/32']);
        self::assertSame('203.0.113.1', $r->resolve('203.0.113.1', ['x-forwarded-for' => '9.9.9.9']));
    }

    /** One client must key identically however its address is spelled. */
    public function testNormalisation(): void
    {
        $r = new ClientIp([]);
        self::assertSame('203.0.113.1', $r->normalize('::ffff:203.0.113.1'));
        self::assertSame('203.0.113.1', $r->normalize('203.0.113.1:443'));
        self::assertSame('2001:db8::1', $r->normalize('[2001:db8::1]:8443'));
        self::assertSame('fe80::1', $r->normalize('fe80::1%eth0'));
        self::assertSame('203.0.113.1', $r->normalize('  203.0.113.1 '));
    }
}
