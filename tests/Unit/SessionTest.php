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

    public function testSessionDataIsReadOnFirstUseNotOnConstruction()
    {
        $dataStore = $this->createMock(DataStoreInterface::class);
        $dataStore->expects($this->once())->method('get')->with('session')->willReturn(['user_id' => 'u1']);

        $session = new Session($dataStore);
        $this->assertSame('u1', $session->get('user_id'));
        $this->assertSame('u1', $session->get('user_id'));
    }

    public function testEnvironmentTokenWinsOverSavedTokensAndIsNotSaved()
    {
        $envToken = $this->createMock(SavedToken::class);
        $envToken->method('get')->with('token')->willReturn('env-pat');
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn(['saved@example.com' => $this->createMock(SavedToken::class)]);
        $tokens->expects($this->once())->method('createTransient')->with('env-pat')->willReturn($envToken);
        $tokens->expects($this->never())->method('create');

        $session = $this->createSession($tokens, ['token' => " env-pat\n", 'user' => 'saved@example.com']);

        $this->assertSame('env-pat', $session->getEnvironmentToken());
        $this->assertSame($envToken, $session->getAuthToken());
        // Built once per run.
        $this->assertSame($envToken, $session->getAuthToken());
    }

    public function testBlankEnvironmentTokenIsIgnored()
    {
        $token = $this->createMock(SavedToken::class);
        $tokens = $this->createMock(SavedTokens::class);
        $tokens->method('all')->willReturn(['someone@example.com' => $token]);
        $tokens->expects($this->never())->method('createTransient');

        $session = $this->createSession($tokens, ['token' => '  ']);

        $this->assertNull($session->getEnvironmentToken());
        $this->assertSame($token, $session->getAuthToken());
    }

    public function testSessionFromTheEnvironmentTokenIsActive()
    {
        $session = $this->createSession(
            $this->createMock(SavedTokens::class),
            ['token' => 'env-pat'],
            ['session' => 's1', 'expires_at' => time() + 3600, 'token_hash' => SavedToken::hashToken('env-pat')]
        );

        $this->assertTrue($session->isActive());
    }

    public function testSessionFromAnotherTokenIsNotActiveWhenAnEnvironmentTokenIsSet()
    {
        $session = $this->createSession(
            $this->createMock(SavedTokens::class),
            ['token' => 'env-pat'],
            ['session' => 's1', 'expires_at' => time() + 3600, 'token_hash' => SavedToken::hashToken('other-pat')]
        );

        $this->assertFalse($session->isActive());
    }

    public function testSessionWithoutATokenHashIsNotActiveWhenAnEnvironmentTokenIsSet()
    {
        $session = $this->createSession(
            $this->createMock(SavedTokens::class),
            ['token' => 'env-pat'],
            ['session' => 's1', 'expires_at' => time() + 3600]
        );

        $this->assertFalse($session->isActive());
    }

    public function testASavedAccountsSessionIsActiveWithoutAnEnvironmentToken()
    {
        $session = $this->createSession(
            $this->createMock(SavedTokens::class),
            [],
            [
                'session' => 's1',
                'expires_at' => time() + 3600,
                'token_hash' => SavedToken::hashToken('saved-pat'),
                'token_email' => 'me@example.com',
            ]
        );

        $this->assertTrue($session->isActive());
    }

    public function testASessionFromAnEnvironmentTokenEndsWhenTheVariableIsUnset()
    {
        // Logged in with TERMINUS_TOKEN (never saved, so no token_email), then the variable was unset.
        $session = $this->createSession(
            $this->createMock(SavedTokens::class),
            [],
            ['session' => 's1', 'expires_at' => time() + 3600, 'token_hash' => SavedToken::hashToken('env-pat')]
        );

        $this->assertFalse($session->isActive());
    }

    public function testASessionSavedBeforeTokenHashesExistedIsStillActive()
    {
        $session = $this->createSession(
            $this->createMock(SavedTokens::class),
            [],
            ['session' => 's1', 'expires_at' => time() + 3600]
        );

        $this->assertTrue($session->isActive());
    }
}
