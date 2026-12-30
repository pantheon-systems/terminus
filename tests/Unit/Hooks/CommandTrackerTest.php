<?php

namespace Pantheon\Terminus\Tests\Unit\Hooks;

use Consolidation\Config\Config;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Hooks\CommandTracker;
use Pantheon\Terminus\PublicApi\ClientFactory;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class CommandTrackerTest extends TestCase
{
    private function terminate(CommandTracker $tracker, int $exitCode): void
    {
        $tracker->terminateCommand(
            new ConsoleTerminateEvent(new Command('site:list'), new ArrayInput([]), new NullOutput(), $exitCode)
        );
    }

    public function testPostsTheCommandResultToThePublicApi(): void
    {
        $h = new ClientTestHelper([new Response(204)]);
        $tracker = new CommandTracker();
        $tracker->setTrackingClient($h->client);

        $this->terminate($tracker, 3);

        $this->assertSame(['POST /v1/terminus/track'], $h->sent());
        $request = $h->history[0]['request'];
        $this->assertSame('Bearer ' . ClientTestHelper::TOKEN, $request->getHeaderLine('Authorization'));
        $this->assertSame('Terminus/test', $request->getHeaderLine('User-Agent'));
        $this->assertSame('trace-1', $request->getHeaderLine('X-Pantheon-Trace-Id'));

        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame(['exit_code', 'duration', 'time_start', 'time_end'], array_keys($body));
        $this->assertSame(3, $body['exit_code']);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2}$/', $body['duration']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $body['time_start']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $body['time_end']);
    }

    public function testSwallowsAnErrorResponse(): void
    {
        $h = new ClientTestHelper([new Response(500)]);
        $tracker = new CommandTracker();
        $tracker->setTrackingClient($h->client);

        $this->terminate($tracker, 0);

        $this->assertCount(1, $h->history);
    }

    public function testSwallowsAConnectFailure(): void
    {
        $h = new ClientTestHelper(
            [new ConnectException('Connection refused', new Psr7Request('POST', '/x'))],
            ['http_max_retries' => 0]
        );
        $tracker = new CommandTracker();
        $tracker->setTrackingClient($h->client);

        $this->terminate($tracker, 0);

        $this->assertCount(1, $h->history);
    }

    /**
     * Builds the tracker with the production tracking client (as Terminus.php wires it), over a
     * MockHandler that records what reaches the wire.
     */
    private function trackerWithTrackingClient(array $responses, ?string $token, array &$history): CommandTracker
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $tracker = new CommandTracker();
        $tracker->setTrackingClient(ClientFactory::createForTracking(
            new Config(['public_api_url' => 'https://api.example.test/v1', 'http_max_retries' => 5]),
            fn () => $token,
            fn () => ['User-Agent' => 'Terminus/test'],
            new NullLogger(),
            $stack
        ));
        return $tracker;
    }

    public function testTrackingClientPostsOnceAndDoesNotRetry(): void
    {
        $history = [];
        $tracker = $this->trackerWithTrackingClient(
            [new ConnectException('Connection refused', new Psr7Request('POST', '/x')), new Response(204)],
            'token',
            $history
        );

        $this->terminate($tracker, 0);

        $this->assertCount(1, $history);
        $this->assertSame('/v1/terminus/track', $history[0]['request']->getUri()->getPath());
    }

    public function testSendsNothingWhenNotLoggedIn(): void
    {
        $history = [];
        $tracker = $this->trackerWithTrackingClient([new Response(204)], '', $history);

        $this->terminate($tracker, 0);

        $this->assertCount(0, $history);
    }

    public function testDoesNothingWithoutAClient(): void
    {
        $this->terminate(new CommandTracker(), 0);

        $this->addToAssertionCount(1);
    }

    public function testIsNotGivenTheSharedRetryingClient(): void
    {
        $this->assertNotInstanceOf(PublicApiAwareInterface::class, new CommandTracker());
    }
}
