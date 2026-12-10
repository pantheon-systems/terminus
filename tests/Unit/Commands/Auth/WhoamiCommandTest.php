<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Auth;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Pantheon\Terminus\Commands\Auth\WhoamiCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Models\SavedToken;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\Session\Session;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class WhoamiCommandTest extends TestCase
{
    private AbstractLogger $logger;

    private function prepare(ClientTestHelper $h, ?string $savedToken): WhoamiCommand
    {
        $this->logger = new class extends AbstractLogger {
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    $replace['{' . $k . '}'] = (string) $v;
                }
                $this->messages[] = $level . ': ' . strtr((string) $message, $replace);
            }
        };

        $session = $this->createMock(Session::class);
        if ($savedToken === null) {
            $session->method('getAuthToken')->willThrowException(
                new TerminusException('You are not logged in.')
            );
        } else {
            $token = $this->createMock(SavedToken::class);
            $token->method('get')->with('token')->willReturn($savedToken);
            $session->method('getAuthToken')->willReturn($token);
        }

        $command = new WhoamiCommand();
        $command->setConfig(new TerminusConfig());
        $command->setLogger($this->logger);
        $command->setSession($session);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    public function testShowsCurrentUser(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, [
                'id' => 'user-uuid',
                'email' => 'dev@example.com',
                'firstName' => 'Dev',
                'lastName' => 'User',
                'createdOn' => '2020-01-01T00:00:00Z',
                'sshKeys' => [],
            ]),
        ]);
        $command = $this->prepare($h, ClientTestHelper::TOKEN);

        $list = $command->whoAmI();

        $this->assertInstanceOf(PropertyList::class, $list);
        $this->assertSame(
            ['firstname' => 'Dev', 'lastname' => 'User', 'email' => 'dev@example.com', 'id' => 'user-uuid'],
            $list->getArrayCopy()
        );
        $this->assertSame(['GET /v1/current-user'], $h->sent());
    }

    public function testNoSavedTokenIsNotLoggedInWithoutCallingTheApi(): void
    {
        $h = new ClientTestHelper([]);
        $command = $this->prepare($h, null);

        $this->assertNull($command->whoAmI());
        $this->assertSame([], $h->sent());
        $this->assertSame(['notice: You are not logged in.'], $this->logger->messages);
    }

    public function testRejectedTokenIsNotLoggedIn(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(401, ['errors' => [['message' => 'invalid token']]]),
        ]);
        $command = $this->prepare($h, 'machine-token-value');

        $this->assertNull($command->whoAmI());
        $this->assertSame('notice: You are not logged in.', $this->logger->messages[0]);
        $this->assertStringContainsString('invalid token', $this->logger->messages[1]);
    }

    public function testOtherErrorsAreThrown(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(400, ['errors' => [['message' => 'bad request']]]),
        ]);
        $command = $this->prepare($h, ClientTestHelper::TOKEN);

        $this->expectException(PublicApiException::class);
        $this->expectExceptionMessage('bad request');
        $command->whoAmI();
    }
}
