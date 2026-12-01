<?php

declare(strict_types=1);

namespace WebDecoy\Sensor\Tests;

use PHPUnit\Framework\TestCase;
use WebDecoy\Sensor\Config;
use WebDecoy\Sensor\Request;
use WebDecoy\Sensor\Sensor;
use WebDecoy\Sensor\Transport;

final class RecordingTransport implements Transport
{
    /** @var array<int,array{url:string,key:string,payload:array<string,mixed>}> */
    public array $sent = [];

    public function send(string $url, string $apiKey, array $payload): void
    {
        $this->sent[] = ['url' => $url, 'key' => $apiKey, 'payload' => $payload];
    }
}

final class ExplodingTransport implements Transport
{
    public function send(string $url, string $apiKey, array $payload): void
    {
        throw new \RuntimeException('the network is on fire');
    }
}

final class SensorTest extends TestCase
{
    private function request(array $headers = [], string $url = 'https://example.com/pricing'): Request
    {
        return new Request('GET', $url, '10.0.0.1', array_merge([
            'user-agent'      => 'GPTBot/1.0 (+https://openai.com/gptbot)',
            'accept-language' => 'en-US,en;q=0.9',
            'accept-encoding' => 'gzip, deflate, br',
            'accept'          => '*/*',
        ], $headers));
    }

    private function config(array $over = []): Config
    {
        return new Config(
            apiKey: $over['apiKey'] ?? 'sk_live_test',
            source: $over['source'] ?? 'php_sensor',
            trustedProxies: $over['trustedProxies'] ?? ['10.0.0.0/8'],
            skipCli: $over['skipCli'] ?? false,
            skipWordPress: $over['skipWordPress'] ?? false,
            killSwitchFile: $over['killSwitchFile'] ?? ''
        );
    }

    /**
     * Laravel, Symfony and PSR-7 hand over headers as lists of values. The
     * README's Laravel middleware passes them as is; before #875 that threw a
     * TypeError inside observe(), which swallowed it, so the install reported
     * nothing at all.
     */
    public function testFrameworkShapedHeadersAreReported(): void
    {
        $t = new RecordingTransport();
        $sent = (new Sensor($this->config(), $t))->observe(new Request('GET', 'https://example.com/pricing', '10.0.0.1', [
            'User-Agent'      => ['GPTBot/1.0 (+https://openai.com/gptbot)'],
            'accept-language' => ['en-US,en;q=0.9'],
            'referer'         => ['https://chatgpt.com/'],
            'x-forwarded-for' => ['203.0.113.7', '10.0.0.2'],
        ]));

        self::assertTrue($sent);
        self::assertCount(1, $t->sent);
        $p = $t->sent[0]['payload'];
        self::assertSame('GPTBot/1.0 (+https://openai.com/gptbot)', $p['ua']);
        self::assertSame('https://chatgpt.com/', $p['ref']);
    }

    public function testRepeatedHeaderValuesAreJoinedAsHttpCombinesThem(): void
    {
        $r = new Request('GET', 'https://example.com/', '10.0.0.1', [
            'X-Forwarded-For' => ['203.0.113.7', '10.0.0.2'],
            'Accept'          => 'text/html',
            0                 => 'not a header',
            'x-object'        => new \stdClass(),
        ]);

        self::assertSame(['x-forwarded-for' => '203.0.113.7, 10.0.0.2', 'accept' => 'text/html'], $r->headers);
    }

    public function testPayloadCarriesEveryRequiredField(): void
    {
        $t = new RecordingTransport();
        (new Sensor($this->config(), $t))->observe($this->request());

        self::assertCount(1, $t->sent);
        $p = $t->sent[0]['payload'];
        foreach (['source', 'ua', 'ip', 'url', 'f', 'cs'] as $field) {
            self::assertArrayHasKey($field, $p, "missing required field {$field}");
        }
        self::assertSame('sk_live_test', $t->sent[0]['key']);
    }

    /**
     * Omitting `cs` leaves the network fingerprint tier empty and the header
     * score at zero, and makes every detection fingerprint as the reporter
     * rather than the client. It is the most expensive field to forget.
     */
    public function testClientSignalsAreSentAndStripInfrastructureHeaders(): void
    {
        $t = new RecordingTransport();
        (new Sensor($this->config(), $t))->observe($this->request([
            'cf-ray'          => 'abc123',
            'x-forwarded-for' => '203.0.113.7',
            'x-real-ip'       => '203.0.113.7',
        ]));

        $cs = $t->sent[0]['payload']['cs'];
        self::assertSame('en-US,en;q=0.9', $cs['al']);
        self::assertSame('gzip, deflate, br', $cs['ae']);
        self::assertContains('user-agent', $cs['hn']);
        foreach (['cf-ray', 'x-forwarded-for', 'x-real-ip'] as $infra) {
            self::assertNotContains($infra, $cs['hn'], "{$infra} is ours, not the client's");
        }
        $sorted = $cs['hn'];
        sort($sorted);
        self::assertSame($sorted, $cs['hn'], 'header names must be sorted so the same client keys alike');
    }

    public function testClientIpIsResolvedNotTakenFromTheSocket(): void
    {
        $t = new RecordingTransport();
        (new Sensor($this->config(), $t))->observe($this->request([
            'x-forwarded-for' => '203.0.113.7, 10.0.0.1',
        ]));
        self::assertSame('203.0.113.7', $t->sent[0]['payload']['ip']);
    }

    /** Absence of a referer is itself a signal, so an empty one is not sent. */
    public function testRefererOmittedWhenAbsent(): void
    {
        $t = new RecordingTransport();
        (new Sensor($this->config(), $t))->observe($this->request());
        self::assertArrayNotHasKey('ref', $t->sent[0]['payload']);

        $t2 = new RecordingTransport();
        (new Sensor($this->config(), $t2))->observe($this->request(['referer' => 'https://example.com/']));
        self::assertSame('https://example.com/', $t2->sent[0]['payload']['ref']);
    }

    public function testStaticAssetsAreNotReported(): void
    {
        foreach (['/app.css', '/logo.png', '/bundle.js', '/font.woff2'] as $path) {
            $t = new RecordingTransport();
            $sent = (new Sensor($this->config(), $t))->observe($this->request([], 'https://example.com' . $path));
            self::assertFalse($sent, "{$path} should not be reported");
            self::assertCount(0, $t->sent);
        }
    }

    public function testHtmlPathsAreReported(): void
    {
        $t = new RecordingTransport();
        self::assertTrue((new Sensor($this->config(), $t))->observe($this->request([], 'https://example.com/blog/post')));
    }

    /**
     * The most important behaviour in the package. A sensor that raises into
     * its host application is a broken site, and no amount of bot visibility
     * is worth that.
     */
    public function testATransportThatThrowsNeverReachesTheCaller(): void
    {
        $sensor = new Sensor($this->config(), new ExplodingTransport());
        self::assertFalse($sensor->observe($this->request()), 'must swallow, not propagate');
    }

    public function testNoApiKeyMeansNoReport(): void
    {
        $t = new RecordingTransport();
        self::assertFalse((new Sensor($this->config(['apiKey' => '']), $t))->observe($this->request()));
        self::assertCount(0, $t->sent);
    }

    /**
     * The kill switch has to work before anything else does, because an
     * operator reaches for it when something is already going wrong.
     */
    public function testKillSwitchFileStopsEverything(): void
    {
        $file = sys_get_temp_dir() . '/webdecoy-test-disable-' . getmypid();
        touch($file);
        try {
            $t = new RecordingTransport();
            $sensor = new Sensor($this->config(['killSwitchFile' => $file]), $t);
            self::assertFalse($sensor->observe($this->request()));
            self::assertCount(0, $t->sent);
        } finally {
            @unlink($file);
        }
    }

    public function testKillSwitchEnvironmentVariable(): void
    {
        putenv('WEBDECOY_DISABLE=1');
        try {
            $t = new RecordingTransport();
            self::assertFalse((new Sensor($this->config(), $t))->observe($this->request()));
        } finally {
            putenv('WEBDECOY_DISABLE');
        }
    }

    /**
     * auto_prepend_file runs for every PHP process, including cron jobs, queue
     * workers and `composer install`. Reporting those is meaningless traffic
     * and, on a busy queue, a great deal of it.
     */
    public function testCliIsSkippedWhenConfigured(): void
    {
        $t = new RecordingTransport();
        $sensor = new Sensor($this->config(['skipCli' => true]), $t);
        // The suite itself runs under the CLI SAPI, which is the point.
        self::assertSame('cli', PHP_SAPI);
        self::assertFalse($sensor->observe($this->request()));
    }
}
