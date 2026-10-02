<?php

declare(strict_types=1);

namespace WebDecoy\Sensor\Tests;

use PHPUnit\Framework\TestCase;
use WebDecoy\Sensor\CurlTransport;

/**
 * A WebDecoy outage must not become the host's latency problem (#1245):
 * reports are sent after the response, and a failed report pauses sending
 * for every later request instead of costing each page view a timeout.
 */
final class CurlTransportTest extends TestCase
{
    private string $state;

    protected function setUp(): void
    {
        $this->state = tempnam(sys_get_temp_dir(), 'wdsensor');
        @unlink($this->state);
    }

    protected function tearDown(): void
    {
        @unlink($this->state);
    }

    public function testRefusedReportPausesSending(): void
    {
        // Nothing listens on port 9: the connection is refused at once.
        $t = new CurlTransport(400, 200, false, $this->state);
        $this->assertFalse($t->backingOff());
        $t->send('http://127.0.0.1:9/api/v1/detect', 'k', ['a' => 1]);
        $this->assertTrue($t->backingOff(), 'a failed report pauses sending');

        // The pause is shared: a new transport (the next request) sees it.
        $next = new CurlTransport(400, 200, false, $this->state);
        $this->assertTrue($next->backingOff());
    }

    public function testNoAttemptWhilePaused(): void
    {
        file_put_contents($this->state, (string) (time() + 30));
        // A non-routable address would cost the full timeout if contacted.
        $t = new CurlTransport(2000, 2000, false, $this->state);
        $start = microtime(true);
        $t->send('http://10.255.255.1/api/v1/detect', 'k', ['a' => 1]);
        $this->assertLessThan(0.05, microtime(true) - $start, 'no request is made while paused');
    }

    public function testDeferredSendNeverBlocksTheRequest(): void
    {
        $t = new CurlTransport(400, 200, true, $this->state);
        $start = microtime(true);
        $t->send('http://10.255.255.1/api/v1/detect', 'k', ['a' => 1]);
        $this->assertLessThan(0.05, microtime(true) - $start, 'the report waits for shutdown');
    }

    public function testPauseExpires(): void
    {
        file_put_contents($this->state, (string) (time() - 1));
        $this->assertFalse((new CurlTransport(400, 200, false, $this->state))->backingOff());
    }
}
