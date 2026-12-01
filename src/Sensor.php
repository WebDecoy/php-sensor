<?php

declare(strict_types=1);

namespace WebDecoy\Sensor;

/**
 * Report bot and AI-crawler traffic to WebDecoy from any PHP application.
 *
 * WHY THIS EXISTS. PHP is roughly 70% of the server-side web and WordPress is
 * about 58% of that. Everything else — Laravel, Symfony, Magento, Drupal,
 * bespoke PHP — had no way to report a detection at all. Not a hard way: none.
 * The only PHP detection code WebDecoy shipped lived inside the WordPress
 * plugin and could not make a network call anywhere else.
 *
 * WHAT IT IS NOT. This is a sensor, not a firewall. It observes and reports. It
 * never blocks, never challenges, never modifies a response, and never delays
 * one meaningfully. Enforcement is a separate decision made with evidence this
 * produces, and it happens somewhere that can afford to be wrong.
 *
 * The wire contract is public: https://docs.webdecoy.com/reference/sensor-protocol/
 */
final class Sensor
{
    public const VERSION = '0.2.2';

    private const DEFAULT_ENDPOINT = 'https://in.webdecoy.com/api/v1/detect';

    /**
     * Extensions we never report. Assets are noise, and reporting them burns
     * the customer's volume for nothing.
     */
    private const STATIC_EXTENSIONS = [
        'css', 'js', 'mjs', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif',
        'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm',
        'mp3', 'pdf', 'zip', 'gz',
    ];

    private Config $config;
    private Transport $transport;
    private ClientIp $clientIp;
    private Tripwire $tripwire;

    public function __construct(Config $config, ?Transport $transport = null, ?Tripwire $tripwire = null)
    {
        $this->config = $config;
        $this->transport = $transport ?? new CurlTransport();
        $this->clientIp = new ClientIp($config->trustedProxies);
        $this->tripwire = $tripwire ?? new Tripwire($config->tripwirePaths);
    }

    /**
     * Observe a request and report it if it is worth reporting.
     *
     * Returns true when a detection was sent. The return value is for tests and
     * diagnostics; callers should ignore it, because there is nothing useful to
     * do with it while serving a page.
     *
     * NEVER THROWS. Everything is wrapped, because the failure mode of a sensor
     * that raises into its host application is a broken site, and no amount of
     * bot visibility is worth that.
     */
    public function observe(?Request $request = null): bool
    {
        try {
            if (!$this->shouldRun()) {
                return false;
            }

            $request = $request ?? Request::fromGlobals();

            // Checked BEFORE the static-asset skip. Several bait paths end in
            // an extension the skip list would otherwise discard — /backup.zip,
            // /database.sql, /.DS_Store — and dropping the single most
            // conclusive signal we can observe in order to save a beacon on an
            // asset would be a bad trade.
            $trapHit = $this->tripwire->isHit($request->path());

            if (!$trapHit && $this->isStaticAsset($request->path())) {
                return false;
            }

            $this->transport->send(
                $this->config->endpoint ?: self::DEFAULT_ENDPOINT,
                $this->config->apiKey,
                $this->buildPayload($request, $trapHit)
            );

            return true;
        } catch (\Throwable $e) {
            // Deliberately swallowed. See the class comment.
            return false;
        }
    }

    /**
     * The payload, exactly as the published protocol defines it.
     *
     * @return array<string,mixed>
     */
    public function buildPayload(Request $request, ?bool $trapHit = null): array
    {
        $trapHit = $trapHit ?? $this->tripwire->isHit($request->path());

        $ip = $this->clientIp->resolve($request->remoteAddr, $request->headers);

        $payload = [
            'source' => $this->config->source,
            'ua'     => $request->userAgent(),
            'ip'     => $ip,
            'url'    => $request->url,
            // A trap hit is the one thing a server-side sensor can observe that
            // needs no browser, no fingerprint and no reputation lookup: nobody
            // browses to /.env by accident.
            'f'      => $trapHit ? ['tripwire'] : [],
            'cs'     => ClientSignals::fromHeaders($request->headers),
            'ts'     => (int) round(microtime(true) * 1000),
            'metadata' => [
                'sensor_version' => self::VERSION,
                'method'         => $request->method,
                'trap_hit'       => $trapHit,
            ],
        ];

        // The framework travels here, never in the source (#998): the source is
        // the one value WebDecoy has agreed to attribute and score, and a value
        // chosen per install lands in "unknown". An install still configured the
        // old way also says what it was configured as, so it can be found.
        if ($this->config->framework !== '') {
            $payload['metadata']['framework'] = $this->config->framework;
        }
        if ($this->config->configuredSource !== '') {
            $payload['metadata']['configured_source'] = $this->config->configuredSource;
        }

        $referer = $request->referer();
        if ($referer !== '') {
            // Absence is itself a signal, so send it only when it is real
            // rather than sending an empty string that reads as present.
            $payload['ref'] = $referer;
        }

        return $payload;
    }

    /**
     * Whether this process should report at all.
     *
     * Three gates, and each one exists because of a way this goes wrong on a
     * machine we do not own.
     */
    private function shouldRun(): bool
    {
        // 1. The kill switch. An operator who needs this off needs it off
        //    without editing PHP configuration or waiting for a release. It is
        //    checked first so nothing else can prevent it working.
        if ($this->config->disabled()) {
            return false;
        }

        // 2. Not on the command line. auto_prepend_file runs for EVERY PHP
        //    process, which includes cron jobs, queue workers, migrations and
        //    `composer install`. Reporting those is meaningless traffic and,
        //    on a busy queue, a lot of it.
        if ($this->config->skipCli && PHP_SAPI === 'cli') {
            return false;
        }

        // 3. Not inside WordPress. The plugin is already reporting there, and
        //    two sensors on one request means every visit counted twice.
        if ($this->config->skipWordPress && $this->looksLikeWordPress()) {
            return false;
        }

        return $this->config->apiKey !== '';
    }

    private function looksLikeWordPress(): bool
    {
        // ABSPATH is defined by wp-load.php before any plugin runs. A prepended
        // file executes BEFORE that, so this is only true when the sensor is
        // invoked later in the request, which is exactly when it would double
        // up with the plugin.
        return defined('ABSPATH') || function_exists('add_action');
    }

    private function isStaticAsset(string $path): bool
    {
        $dot = strrpos($path, '.');
        if ($dot === false) {
            return false;
        }
        $ext = strtolower(substr($path, $dot + 1));
        return in_array($ext, self::STATIC_EXTENSIONS, true);
    }
}
