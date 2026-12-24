<?php

namespace Pantheon\Terminus\PublicApi;

use Closure;
use Consolidation\Config\ConfigInterface;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\RequestOptions;
use Psr\Log\LoggerInterface;

/**
 * Builds the Public API Client from Terminus config.
 *
 * Config keys:
 *   public_api_url      Base URL (default https://api.pantheon.io/v1; env TERMINUS_PUBLIC_API_URL).
 *   http_max_retries    Shared with Request (default 5, capped at 10).
 *   http_retry_backoff  Shared with Request (seconds, default 5, minimum 3).
 *   verify_host_cert    Shared with Request.
 *   host_cert           Shared with Request.
 */
class ClientFactory
{
    public const DEFAULT_BASE_URL = 'https://api.pantheon.io/v1';

    /**
     * Timeout for the tracking client, in seconds. Matches the 2s the pantheonapi tracker allowed.
     * With the StreamHandler used here, `timeout` bounds the connect and each read rather than the
     * whole request, and `connect_timeout` only takes effect with the curl handler; DNS lookup is
     * not bounded by either.
     */
    public const TRACKING_TIMEOUT_SECONDS = 2;

    /**
     * @param ConfigInterface $config
     * @param Closure $tokenProvider fn(): string — the saved token (personal access token).
     * @param Closure $headersProvider fn(): array — Terminus default headers.
     * @param LoggerInterface $logger
     * @param callable|null $handler Guzzle handler; tests pass a MockHandler.
     * @param int|null $backoffSeconds Overrides http_retry_backoff without the 3s minimum (tests pass 0).
     */
    public static function create(
        ConfigInterface $config,
        Closure $tokenProvider,
        Closure $headersProvider,
        LoggerInterface $logger,
        ?callable $handler = null,
        ?int $backoffSeconds = null
    ): Client {
        return self::build(
            $config,
            $tokenProvider,
            $headersProvider,
            $logger,
            $handler,
            (int) $config->get('http_max_retries', 5),
            $backoffSeconds ?? max(3, (int) $config->get('http_retry_backoff', 5)),
            []
        );
    }

    /**
     * Builds a Client for command tracking (see Hooks\CommandTracker), which runs as every
     * command exits: no retries, and a short timeout, so a slow or unreachable API never holds
     * up the user's shell.
     *
     * @param callable|null $handler Guzzle handler; tests pass a MockHandler.
     */
    public static function createForTracking(
        ConfigInterface $config,
        Closure $tokenProvider,
        Closure $headersProvider,
        LoggerInterface $logger,
        ?callable $handler = null
    ): Client {
        return self::build(
            $config,
            $tokenProvider,
            $headersProvider,
            $logger,
            $handler,
            0,
            0,
            [
                RequestOptions::TIMEOUT => self::TRACKING_TIMEOUT_SECONDS,
                RequestOptions::CONNECT_TIMEOUT => self::TRACKING_TIMEOUT_SECONDS,
            ]
        );
    }

    private static function build(
        ConfigInterface $config,
        Closure $tokenProvider,
        Closure $headersProvider,
        LoggerInterface $logger,
        ?callable $handler,
        int $maxRetries,
        int $backoffSeconds,
        array $extraOptions
    ): Client {
        $decider = new RetryDecider($maxRetries, $backoffSeconds, $logger);

        $stack = HandlerStack::create($handler ?? new StreamHandler());
        $stack->push(Middleware::retry([$decider, 'shouldRetry'], [$decider, 'delayMs']), 'public_api_retry');

        $options = [
            'handler' => $stack,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::VERIFY => (bool) $config->get('verify_host_cert', true),
        ] + $extraOptions;
        $hostCert = $config->get('host_cert');
        if ($hostCert !== null) {
            $options[RequestOptions::CERT] = $hostCert;
        }

        return new Client(
            new GuzzleClient($options),
            (string) $config->get('public_api_url', self::DEFAULT_BASE_URL),
            $tokenProvider,
            $headersProvider,
            $logger
        );
    }
}
