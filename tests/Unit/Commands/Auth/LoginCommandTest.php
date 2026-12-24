<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Commands\Auth;

use Pantheon\Terminus\Collections\SavedTokens;
use Pantheon\Terminus\Commands\Auth\LoginCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Models\SavedToken;
use Pantheon\Terminus\Session\Session;
use Pantheon\Terminus\Tests\Unit\Credentials\RecordingLogger;
use PHPUnit\Framework\TestCase;

class LoginCommandTest extends TestCase
{
    private function command(Session $session, RecordingLogger $logger): LoginCommand
    {
        $command = new LoginCommand();
        $command->setConfig(new TerminusConfig([]));
        $command->setSession($session);
        $command->setLogger($logger);
        return $command;
    }

    public function testWithoutOptionsItLogsInWithTheEnvironmentTokenAndSavesNothing(): void
    {
        $envToken = $this->createMock(SavedToken::class);
        $envToken->expects($this->once())->method('logIn');
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->expects($this->never())->method('create');
        $tokens->expects($this->never())->method('all');
        $session = $this->createMock(Session::class);
        $session->method('getTokens')->willReturn($tokens);
        $session->method('getEnvironmentToken')->willReturn('env-pat');
        $session->method('getAuthToken')->willReturn($envToken);
        $logger = new RecordingLogger();

        $this->command($session, $logger)->logIn(['machine-token' => null, 'email' => null]);

        $this->assertSame('Logged in via the TERMINUS_TOKEN environment variable.', $logger->records[0]['message']);
    }

    public function testAnExplicitTokenIsSavedEvenWhenTheEnvironmentTokenIsSet(): void
    {
        $saved = $this->createMock(SavedToken::class);
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('get')->willThrowException(new \Exception('not saved yet'));
        $tokens->expects($this->once())->method('create')->with('explicit-pat');
        // After create(), the command finds the one saved token, as it does today.
        $tokens->method('all')->willReturn(['me@example.com' => $saved]);
        $session = $this->createMock(Session::class);
        $session->method('getTokens')->willReturn($tokens);
        $session->method('getEnvironmentToken')->willReturn('env-pat');
        $session->expects($this->never())->method('getAuthToken');

        $this->command($session, new RecordingLogger())->logIn(['machine-token' => 'explicit-pat', 'email' => null]);
    }
}
