<?php

namespace Pantheon\Terminus\Tests\Unit\PublicApi;

use Consolidation\Config\Config;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\PublicApi\ClientFactory;
use Pantheon\Terminus\PublicApi\PublicApiException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

/**
 * The tracking client runs as every command exits, so it must never retry or wait long.
 */
class ClientFactoryTrackingTest extends TestCase
{
    private function trackingClient(callable $handler, array $config = [])
    {
        return ClientFactory::createForTracking(
            new Config($config + ['public_api_url' => 'https://api.example.test/v1', 'http_max_retries' => 5]),
            fn () => 'token',
            fn () => ['User-Agent' => 'Terminus/test'],
            new NullLogger(),
            $handler
        );
    }

    public function testDoesNotRetryAConnectFailure(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new ConnectException('Connection refused', new Psr7Request('POST', '/x')),
            new Response(204),
        ]));
        $stack->push(Middleware::history($history));

        try {
            $this->trackingClient($stack)->post('/terminus/track', ['exit_code' => 0]);
            $this->fail('Expected PublicApiException');
        } catch (PublicApiException $e) {
            $this->assertStringContainsString('Connection refused', $e->getMessage());
        }
        $this->assertCount(1, $history, 'http_max_retries is ignored');
    }

    public function testDoesNotRetryARateLimit(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(429), new Response(204)]));
        $stack->push(Middleware::history($history));

        $this->expectException(PublicApiException::class);
        try {
            $this->trackingClient($stack)->post('/terminus/track', []);
        } finally {
            $this->assertCount(1, $history);
        }
    }

    public function testSetsShortTimeouts(): void
    {
        $options = null;
        $handler = function (RequestInterface $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;
            return Create::promiseFor(new Response(204));
        };

        $this->trackingClient($handler)->post('/terminus/track', []);

        $this->assertSame(ClientFactory::TRACKING_TIMEOUT_SECONDS, $options['timeout']);
        $this->assertSame(ClientFactory::TRACKING_TIMEOUT_SECONDS, $options['connect_timeout']);
    }

    public function testSharedClientHasNoTimeout(): void
    {
        $options = null;
        $handler = function (RequestInterface $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;
            return Create::promiseFor(new Response(200));
        };

        ClientFactory::create(
            new Config(['public_api_url' => 'https://api.example.test/v1']),
            fn () => 'token',
            fn () => [],
            new NullLogger(),
            $handler,
            0
        )->get('/x');

        $this->assertArrayNotHasKey('timeout', $options);
    }
}
