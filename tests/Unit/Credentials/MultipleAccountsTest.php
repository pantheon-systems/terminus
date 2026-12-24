<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use League\Container\Container;
use Pantheon\Terminus\Collections\SavedTokens;
use Pantheon\Terminus\Credentials\CredentialStoreFactory;
use Pantheon\Terminus\DataStore\DataStoreInterface;
use PHPUnit\Framework\TestCase;

/**
 * Several accounts can be saved on one machine, as in Terminus 4.x, whichever store holds them.
 */
class MultipleAccountsTest extends TestCase
{
    use TempDirectoryTrait;

    private InMemorySecretBackend $backend;

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function stores(): array
    {
        return [
            'secret store' => ['auto', 'keychain'],
            'files (no secret store on this OS)' => ['auto', null],
            'files (opted out)' => ['file', 'keychain'],
        ];
    }

    private function tokenStore(string $mode, ?string $platformBackend): DataStoreInterface
    {
        $this->backend = new InMemorySecretBackend();
        $factory = new CredentialStoreFactory(
            $mode,
            $this->tempDirectory(),
            $this->tempDirectory() . '/tokens',
            new RecordingLogger(),
            ['keychain' => $this->backend],
            $platformBackend
        );
        return $factory->tokenStore();
    }

    private function savedTokens(DataStoreInterface $store): SavedTokens
    {
        $tokens = new SavedTokens();
        $tokens->setContainer(new Container());
        $tokens->setDataStore($store);
        return $tokens;
    }

    /**
     * @dataProvider stores
     */
    public function testTwoAccountsAreSavedAndListedSeparately(string $mode, ?string $platformBackend): void
    {
        $store = $this->tokenStore($mode, $platformBackend);
        // What SavedToken::saveToDir() writes.
        $store->set('a@example.com', ['token' => 'pat-a', 'email' => 'a@example.com', 'date' => 1]);
        $store->set('b@example.com', ['token' => 'pat-b', 'email' => 'b@example.com', 'date' => 2]);

        $tokens = $this->savedTokens($store);

        $this->assertEqualsCanonicalizing(['a@example.com', 'b@example.com'], array_keys($tokens->all()));
        $this->assertSame('pat-a', $tokens->get('a@example.com')->get('token'));
        $this->assertSame('pat-b', $tokens->get('b@example.com')->get('token'));
    }

    /**
     * @dataProvider stores
     */
    public function testSavingOneAccountAgainKeepsTheOther(string $mode, ?string $platformBackend): void
    {
        $store = $this->tokenStore($mode, $platformBackend);
        $store->set('a@example.com', ['token' => 'pat-a', 'email' => 'a@example.com']);
        $store->set('b@example.com', ['token' => 'pat-b', 'email' => 'b@example.com']);
        $store->set('a@example.com', ['token' => 'pat-a2', 'email' => 'a@example.com']);

        $tokens = $this->savedTokens($store);

        $this->assertSame('pat-a2', $tokens->get('a@example.com')->get('token'));
        $this->assertSame('pat-b', $tokens->get('b@example.com')->get('token'));
    }

    /**
     * @dataProvider stores
     */
    public function testDeleteAllRemovesEveryAccount(string $mode, ?string $platformBackend): void
    {
        $store = $this->tokenStore($mode, $platformBackend);
        $store->set('a@example.com', ['token' => 'pat-a', 'email' => 'a@example.com']);
        $store->set('b@example.com', ['token' => 'pat-b', 'email' => 'b@example.com']);

        // What auth:logout and machine-token:delete-all do.
        $this->savedTokens($store)->deleteAll();

        $this->assertSame([], $this->savedTokens($store)->all());
        $this->assertSame([], $this->backend->secrets);
        $this->assertSame([], array_values(array_diff(scandir($this->tempDirectory() . '/tokens'), ['.', '..'])));
    }

    public function testALogoutWhileTheKeychainIsLockedLeavesNoTokenForTheNextRun(): void
    {
        $store = $this->tokenStore('auto', 'keychain');
        $store->set('a@example.com', ['token' => 'pat-a', 'email' => 'a@example.com']);
        $store->set('b@example.com', ['token' => 'pat-b', 'email' => 'b@example.com']);

        // Next run: the Keychain is locked during auth:logout.
        $backend = $this->backend;
        $backend->failReads = true;
        $backend->failWrites = true;
        $locked = new CredentialStoreFactory(
            'auto',
            $this->tempDirectory(),
            $this->tempDirectory() . '/tokens',
            new RecordingLogger(),
            ['keychain' => $backend],
            'keychain'
        );
        $this->savedTokens($locked->tokenStore())->deleteAll();

        // The run after: the Keychain works again.
        $backend->failReads = false;
        $backend->failWrites = false;
        $unlocked = new CredentialStoreFactory(
            'auto',
            $this->tempDirectory(),
            $this->tempDirectory() . '/tokens',
            new RecordingLogger(),
            ['keychain' => $backend],
            'keychain'
        );

        $this->assertSame([], $this->savedTokens($unlocked->tokenStore())->all());
        $this->assertSame([], $backend->secrets);
    }
}
