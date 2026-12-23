<?php

namespace Pantheon\Terminus\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Pantheon\Terminus\Collections\SavedTokens;
use Pantheon\Terminus\DataStore\DataStoreInterface;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Models\SavedToken;
use Pantheon\Terminus\Session\Session;
use Pantheon\Terminus\Config\TerminusConfig;

class SessionTest extends TestCase
{
    private function createSession(SavedTokens $tokens, array $configValues = [], array $sessionData = []): Session
    {
        $dataStore = $this->createMock(DataStoreInterface::class);
        $dataStore->method('get')->willReturn($sessionData);

        $session = new Session($dataStore);
        $session->setConfig(new TerminusConfig($configValues));
        // SavedTokens::$tokens is public; Session::getTokens() uses it directly
        // if already set, so this avoids needing a real container/collection.
        $session->tokens = $tokens;

        return $session;
    }

    public function testGetAuthTokenWithSingleSavedToken()
    {
        $token = $this->createMock(SavedToken::class);
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn(['someone@example.com' => $token]);

        $session = $this->createSession($tokens);

        $this->assertSame($token, $session->getAuthToken());
    }

    public function testGetAuthTokenWithConfiguredUserEmail()
    {
        $matchingToken = $this->createMock(SavedToken::class);
        $otherToken = $this->createMock(SavedToken::class);
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn([
            'someone@example.com' => $otherToken,
            'match@example.com' => $matchingToken,
        ]);
        $tokens->method('get')->with('match@example.com')->willReturn($matchingToken);

        $session = $this->createSession($tokens, ['user' => 'match@example.com']);

        $this->assertSame($matchingToken, $session->getAuthToken());
    }

    public function testGetAuthTokenWithMultipleTokensAndNoConfiguredUserThrows()
    {
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn([
            'someone@example.com' => $this->createMock(SavedToken::class),
            'someone-else@example.com' => $this->createMock(SavedToken::class),
        ]);

        $session = $this->createSession($tokens);

        $this->expectException(TerminusException::class);
        $session->getAuthToken();
    }

    public function testGetAuthTokenWithMultipleTokensUsesTheSessionAccount()
    {
        $sessionToken = $this->createMock(SavedToken::class);
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn([
            'someone@example.com' => $this->createMock(SavedToken::class),
            'session@example.com' => $sessionToken,
        ]);

        $session = $this->createSession($tokens, [], ['token_email' => 'session@example.com']);

        $this->assertSame($sessionToken, $session->getAuthToken());
    }

    public function testConfiguredUserWinsOverTheSessionAccount()
    {
        $configuredToken = $this->createMock(SavedToken::class);
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn([
            'configured@example.com' => $configuredToken,
            'session@example.com' => $this->createMock(SavedToken::class),
        ]);
        $tokens->method('get')->with('configured@example.com')->willReturn($configuredToken);

        $session = $this->createSession(
            $tokens,
            ['user' => 'configured@example.com'],
            ['token_email' => 'session@example.com']
        );

        $this->assertSame($configuredToken, $session->getAuthToken());
    }

    public function testSessionAccountWithoutASavedTokenStillThrows()
    {
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn([
            'someone@example.com' => $this->createMock(SavedToken::class),
            'someone-else@example.com' => $this->createMock(SavedToken::class),
        ]);

        $session = $this->createSession($tokens, [], ['token_email' => 'gone@example.com']);

        $this->expectException(TerminusException::class);
        $session->getAuthToken();
    }

    public function testSetTokenEmailKeepsSessionData()
    {
        $dataStore = $this->createMock(DataStoreInterface::class);
        $dataStore->method('get')->willReturn(['user_id' => 'u1', 'session' => 's1']);
        $dataStore->expects($this->once())->method('set')->with(
            'session',
            ['user_id' => 'u1', 'session' => 's1', 'token_email' => 'me@example.com']
        );
        $session = new Session($dataStore);

        $session->setTokenEmail('me@example.com');

        $this->assertSame('me@example.com', $session->get('token_email'));
        $this->assertSame('u1', $session->get('user_id'));
    }
}
