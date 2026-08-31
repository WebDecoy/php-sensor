<?php

declare(strict_types=1);

namespace WebDecoy\Sensor\Tests;

use PHPUnit\Framework\TestCase;
use WebDecoy\Sensor\Config;
use WebDecoy\Sensor\Request;
use WebDecoy\Sensor\Sensor;
use WebDecoy\Sensor\Tripwire;

final class TripwireTest extends TestCase
{
    private function request(string $path): Request
    {
        return new Request('GET', 'https://example.com' . $path, '203.0.113.5', [
            'user-agent' => 'curl/8.4.0',
            'accept'     => '*/*',
        ]);
    }

    private function config(): Config
    {
        return new Config(apiKey: 'sk_live_test', skipCli: false, skipWordPress: false);
    }

    public function testDefaultBaitPathsAreHits(): void
    {
        $t = new Tripwire();
        foreach (['/.env', '/.git/config', '/wp-config.php', '/.aws/credentials', '/actuator/env'] as $path) {
            self::assertTrue($t->isHit($path), "{$path} should be a trap hit");
        }
    }

    public function testOrdinaryPathsAreNot(): void
    {
        $t = new Tripwire();
        foreach (['/', '/pricing', '/blog/post', '/api/users', '/environment'] as $path) {
            self::assertFalse($t->isHit($path), "{$path} must not be a trap hit");
        }
    }

    /**
     * A false positive on the heaviest signal we have is far more expensive
     * than a missed scan, so matching is exact rather than prefix or substring.
     */
    public function testMatchingIsExactNotSubstring(): void
    {
        $t = new Tripwire();
        self::assertFalse($t->isHit('/config.php.bak'), 'a backup file is not the bait path');
        self::assertFalse($t->isHit('/docs/.env-example'), 'a doc page mentioning .env is not a hit');
        self::assertFalse($t->isHit('/my-server-status-page'), 'substring match would be a false positive');
    }

    public function testQueryAndCaseAndTrailingSlashAreNormalised(): void
    {
        $t = new Tripwire();
        self::assertTrue($t->isHit('/.env?foo=bar'));
        self::assertTrue($t->isHit('/.ENV'));
        self::assertTrue($t->isHit('/actuator/env/'));
        self::assertTrue($t->isHit('/.env#frag'));
    }

    public function testSiteSpecificPathsCanBeArmed(): void
    {
        $t = new Tripwire(['/secret-admin']);
        self::assertTrue($t->isHit('/secret-admin'));
        self::assertTrue($t->isHit('/.env'), 'defaults stay armed alongside extras');

        $only = new Tripwire(['/secret-admin'], false);
        self::assertTrue($only->isHit('/secret-admin'));
        self::assertFalse($only->isHit('/.env'), 'defaults can be turned off');
    }

    /**
     * The bait set includes /backup.zip, /database.sql and /.DS_Store, all of
     * which end in an extension the static-asset skip would otherwise discard.
     * Dropping the most conclusive signal we can observe to save one beacon on
     * an asset would be a bad trade.
     */
    public function testTrapHitSurvivesTheStaticAssetSkip(): void
    {
        $t = new RecordingTransport();
        $sensor = new Sensor($this->config(), $t);

        self::assertTrue($sensor->observe($this->request('/backup.zip')), '/backup.zip is bait, not an asset');
        self::assertCount(1, $t->sent);
        self::assertContains('tripwire', $t->sent[0]['payload']['f']);
        self::assertTrue($t->sent[0]['payload']['metadata']['trap_hit']);
    }

    public function testOrdinaryAssetsAreStillSkipped(): void
    {
        $t = new RecordingTransport();
        $sensor = new Sensor($this->config(), $t);
        self::assertFalse($sensor->observe($this->request('/app.css')));
        self::assertCount(0, $t->sent);
    }

    public function testNormalRequestCarriesNoTrapFlag(): void
    {
        $t = new RecordingTransport();
        (new Sensor($this->config(), $t))->observe($this->request('/pricing'));
        self::assertNotContains('tripwire', $t->sent[0]['payload']['f']);
        self::assertFalse($t->sent[0]['payload']['metadata']['trap_hit']);
    }

    /**
     * Three copies of this list exist: here, the Node SDK, and the WordPress
     * plugin. A path in one and absent from another means the same request is a
     * trap hit on one stack and invisible on the next.
     */
    public function testDefaultSetMatchesTheCanonicalList(): void
    {
        self::assertCount(18, Tripwire::DEFAULT_PATHS,
            'the canonical list in the Node SDK has 18 entries; if that changed, sync all three');
    }
}
