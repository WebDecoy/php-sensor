<?php

declare(strict_types=1);

namespace WebDecoy\Sensor\Tests;

use PHPUnit\Framework\TestCase;
use WebDecoy\Sensor\Config;
use WebDecoy\Sensor\Request;
use WebDecoy\Sensor\Sensor;

/**
 * The wire source is fixed (#998). WebDecoy attributes, buckets and scores a
 * detection by its source and can only do that for values agreed in advance;
 * this package once let every install pick its own, and its own README said
 * to. These pin the contract that replaced that, including the path an
 * install configured the old way still takes.
 */
final class ConfigTest extends TestCase
{
    private function observe(Config $config): array
    {
        $t = new RecordingTransport();
        (new Sensor($config, $t))->observe(new Request('GET', 'https://example.com/pricing', '10.0.0.1', [
            'user-agent' => 'GPTBot/1.0 (+https://openai.com/gptbot)',
        ]));
        self::assertCount(1, $t->sent);
        return $t->sent[0]['payload'];
    }

    public function testTheWireSourceIsAlwaysPhpSensor(): void
    {
        self::assertSame('php_sensor', Config::WIRE_SOURCE);
        $config = new Config(apiKey: 'sk_live_test', skipCli: false);
        self::assertSame('php_sensor', $config->source);
        self::assertSame('php_sensor', $this->observe($config)['source']);
    }

    public function testFrameworkTravelsAsMetadataNotAsSource(): void
    {
        $config = new Config(apiKey: 'sk_live_test', skipCli: false, framework: 'Laravel');
        $payload = $this->observe($config);

        self::assertSame('php_sensor', $payload['source']);
        self::assertSame('laravel', $payload['metadata']['framework']);
        self::assertArrayNotHasKey('configured_source', $payload['metadata']);
    }

    public function testALegacyCustomSourceStillWorksAndIsReportedAsWhatItWas(): void
    {
        // The README's own example before #998. It must not break, must not
        // reach the wire, and must stay findable.
        $config = new Config(apiKey: 'sk_live_test', source: 'laravel_middleware', skipCli: false);
        $payload = $this->observe($config);

        self::assertSame('php_sensor', $payload['source']);
        self::assertSame('laravel', $payload['metadata']['framework']);
        self::assertSame('laravel_middleware', $payload['metadata']['configured_source']);
    }

    public function testAnExplicitFrameworkWinsOverALegacySource(): void
    {
        $config = new Config(apiKey: 'sk_live_test', source: 'custom_hook', framework: 'symfony');
        self::assertSame('symfony', $config->framework);
        self::assertSame('custom_hook', $config->configuredSource);
    }

    public function testAFrameworkNameIsNormalizedAndBounded(): void
    {
        self::assertSame('magento', (new Config(framework: ' Magento '))->framework);
        // Not a framework name: dropped rather than sent as free text.
        self::assertSame('', (new Config(framework: "<script>alert(1)</script>"))->framework);
        self::assertSame('', (new Config(framework: str_repeat('a', 80)))->framework);
    }

    public function testNoFrameworkMeansNoFrameworkKey(): void
    {
        $payload = $this->observe(new Config(apiKey: 'sk_live_test', skipCli: false));
        self::assertArrayNotHasKey('framework', $payload['metadata']);
    }

    public function testEnvironmentHonoursTheDeprecatedSourceAndTheNewFramework(): void
    {
        putenv('WEBDECOY_API_KEY=sk_live_env');
        putenv('WEBDECOY_SOURCE=laravel_middleware');
        putenv('WEBDECOY_FRAMEWORK=');
        try {
            $config = Config::fromEnvironment();
            self::assertSame('php_sensor', $config->source);
            self::assertSame('laravel', $config->framework);
            self::assertSame('laravel_middleware', $config->configuredSource);

            putenv('WEBDECOY_SOURCE=');
            putenv('WEBDECOY_FRAMEWORK=drupal');
            $config = Config::fromEnvironment();
            self::assertSame('php_sensor', $config->source);
            self::assertSame('drupal', $config->framework);
            self::assertSame('', $config->configuredSource);
        } finally {
            putenv('WEBDECOY_API_KEY');
            putenv('WEBDECOY_SOURCE');
            putenv('WEBDECOY_FRAMEWORK');
        }
    }
}
