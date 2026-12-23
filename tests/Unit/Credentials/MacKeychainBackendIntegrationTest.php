<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\MacKeychainBackend;
use Pantheon\Terminus\Credentials\ProcessCommandRunner;
use Pantheon\Terminus\Credentials\SecretStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the real /usr/bin/security against a throwaway keychain file. macOS only.
 *
 * Never against the login keychain: `security -i` falls back to the default keychain when the named keychain is
 * missing, so the test only runs once the throwaway keychain file exists, and the backend refuses to work without it.
 *
 * @group keychain
 */
class MacKeychainBackendIntegrationTest extends TestCase
{
    use TempDirectoryTrait;

    private string $keychain;

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY !== 'Darwin' || !is_executable(MacKeychainBackend::DEFAULT_BINARY)) {
            $this->markTestSkipped('Needs macOS and /usr/bin/security.');
        }
        $this->keychain = $this->tempDirectory() . '/terminus-test.keychain-db';
        $create = new Process(
            [MacKeychainBackend::DEFAULT_BINARY, 'create-keychain', '-p', 'test-password', $this->keychain],
            null,
            null,
            null,
            20
        );
        $create->run();
        if (!$create->isSuccessful() || !is_file($this->keychain)) {
            $this->markTestSkipped('Could not create a throwaway keychain: ' . $create->getErrorOutput());
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->keychain) && is_file($this->keychain)) {
            $delete = [MacKeychainBackend::DEFAULT_BINARY, 'delete-keychain', $this->keychain];
            (new Process($delete, null, null, null, 20))->run();
        }
        parent::tearDown();
    }

    private function backend(): MacKeychainBackend
    {
        return new MacKeychainBackend(new ProcessCommandRunner(20.0), 'pantheon-terminus-test', $this->keychain);
    }

    public function testRoundTripsASecret(): void
    {
        $backend = $this->backend();
        $this->assertTrue($backend->isAvailable());
        $secret = '{"me@example.com":{"token":"pat with spaces and \"quotes\" and \\\\ backslash"}}';

        $this->assertNull($backend->read('tokens'));
        $backend->write('tokens', $secret);
        $this->assertSame($secret, $backend->read('tokens'));

        $backend->write('tokens', '{"replaced":true}');
        $this->assertSame('{"replaced":true}', $backend->read('tokens'));

        $backend->delete('tokens');
        $this->assertNull($backend->read('tokens'));
        $backend->delete('tokens');
    }

    public function testASecretTooLargeForOneLineIsSplitAndShrinksBackCleanly(): void
    {
        $backend = $this->backend();
        $large = str_repeat('0123456789abcdef', 400);

        $backend->write('tokens', $large);
        $this->assertSame($large, $backend->read('tokens'));

        // Shrinking removes the leftover parts.
        $backend->write('tokens', 'small');
        $this->assertSame('small', $backend->read('tokens'));
        $this->assertNull($this->rawRead('tokens.chunk1'));

        $backend->write('tokens', $large);
        $backend->delete('tokens');
        $this->assertNull($backend->read('tokens'));
        $this->assertNull($this->rawRead('tokens.chunk1'));
    }

    private function rawRead(string $account): ?string
    {
        $find = new Process(
            [MacKeychainBackend::DEFAULT_BINARY, 'find-generic-password', '-s', 'pantheon-terminus-test', '-a',
                $account, '-w', $this->keychain],
            null,
            null,
            null,
            20
        );
        $find->run();
        return $find->isSuccessful() ? $find->getOutput() : null;
    }

    public function testSecretStoreKeepsSeveralAccounts(): void
    {
        $store = new SecretStore($this->backend(), 'tokens');
        $store->set('a@example.com', ['token' => 'pat-a', 'email' => 'a@example.com']);
        $store->set('b@example.com', ['token' => 'pat-b', 'email' => 'b@example.com']);

        $reloaded = new SecretStore($this->backend(), 'tokens');

        $this->assertSame(['a@example.com', 'b@example.com'], $reloaded->keys());
        $this->assertSame('pat-b', $reloaded->get('b@example.com')->token);
    }
}
