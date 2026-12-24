<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\CredentialStore;
use Pantheon\Terminus\Credentials\FallbackState;
use Pantheon\Terminus\Credentials\SecretStore;
use Pantheon\Terminus\DataStore\FileStore;
use Pantheon\Terminus\Exceptions\TerminusException;
use PHPUnit\Framework\TestCase;

class CredentialStoreTest extends TestCase
{
    use TempDirectoryTrait;

    private InMemorySecretBackend $backend;
    private RecordingLogger $logger;
    private FileStore $files;
    private FallbackState $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backend = new InMemorySecretBackend();
        $this->logger = new RecordingLogger();
        $this->files = new FileStore($this->tempDirectory());
        $this->state = new FallbackState($this->logger, $this->backend->name(), $this->tempDirectory());
    }

    private function autoStore(string $secret = 'tokens'): CredentialStore
    {
        return new CredentialStore(new SecretStore($this->backend, $secret), $this->files, $this->state);
    }

    private function strictStore(string $secret = 'tokens'): CredentialStore
    {
        return new CredentialStore(new SecretStore($this->backend, $secret), $this->files, null);
    }

    public function testWritesGoToTheSecretStoreAndNotToFiles(): void
    {
        $this->autoStore()->set('a@example.com', ['token' => 'pat-a']);

        $this->assertArrayHasKey('tokens', $this->backend->secrets);
        $this->assertSame([], $this->files->keys());
        $this->assertSame([], $this->logger->warnings());
    }

    public function testReadFailureFallsBackToFilesAndWarnsOnce(): void
    {
        $this->files->set('a@example.com', ['token' => 'pat-from-file']);
        $this->backend->failReads = true;
        $store = $this->autoStore();

        $this->assertSame('pat-from-file', $store->get('a@example.com')->token);
        $this->assertTrue($store->has('a@example.com'));
        $this->assertSame(['a@example.com'], $store->keys());

        $warnings = $this->logger->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame('the store is locked', $warnings[0]['context']['reason']);
    }

    public function testAFailureInOneStoreSwitchesTheOtherStoreToFilesToo(): void
    {
        $tokens = $this->autoStore('tokens');
        $session = $this->autoStore('session');
        $this->backend->failReads = true;

        $tokens->keys();
        $readsAfterFailure = $this->backend->reads;
        $session->set('session', ['session' => 'abc']);

        $this->assertSame($readsAfterFailure, $this->backend->reads);
        $this->assertSame('abc', $this->files->get('session')->session);
        $this->assertCount(1, $this->logger->warnings());
    }

    public function testWriteFailureSavesToFiles(): void
    {
        $this->backend->failWrites = true;
        $store = $this->autoStore();

        $store->set('a@example.com', ['token' => 'pat-a']);

        $this->assertSame('pat-a', $this->files->get('a@example.com')->token);
        $this->assertSame('pat-a', $store->get('a@example.com')->token);
        $this->assertCount(1, $this->logger->warnings());
    }

    public function testFileOnlyKeysAreStillRead(): void
    {
        // E.g. a token saved to a file in an earlier run whose secret store write failed.
        $this->files->set('old@example.com', ['token' => 'pat-old']);
        $store = $this->autoStore();
        $store->set('new@example.com', ['token' => 'pat-new']);

        $this->assertSame('pat-old', $store->get('old@example.com')->token);
        $this->assertEqualsCanonicalizing(['old@example.com', 'new@example.com'], $store->keys());
    }

    /**
     * Starts a new Terminus run: a fresh FallbackState, and the secret store working again.
     */
    private function nextRun(): void
    {
        $this->backend->failReads = false;
        $this->backend->failWrites = false;
        $this->state = new FallbackState($this->logger, $this->backend->name(), $this->tempDirectory());
    }

    public function testTheSecretStoreWinsOverAnUnmarkedFileCopy(): void
    {
        // E.g. a token file 4.x saved for the same account.
        $this->files->set('a@example.com', ['token' => 'from-4x']);
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'current']);

        $this->assertSame('current', $this->autoStore()->get('a@example.com')->token);
    }

    public function testAValueSavedDuringAFailureWinsOverTheOlderSecretStoreValue(): void
    {
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'old-pat']);
        $this->backend->failWrites = true;
        $this->autoStore()->set('a@example.com', ['token' => 'new-pat']);

        $this->nextRun();
        $store = $this->autoStore();

        $value = $store->get('a@example.com');
        $this->assertSame('new-pat', $value->token);
        $this->assertObjectNotHasProperty(CredentialStore::PENDING_MARKER, $value);
        // Moved into the secret store, and the plaintext copy is gone.
        $this->assertSame('new-pat', (new SecretStore($this->backend, 'tokens'))->get('a@example.com')->token);
        $this->assertFalse($this->files->has('a@example.com'));
    }

    public function testAPendingValueIsReturnedWithoutItsMarkerWhileTheSecretStoreStillFails(): void
    {
        $this->backend->failWrites = true;
        $this->autoStore()->set('session', ['session' => 'abc']);

        $this->nextRun();
        $this->backend->failReads = true;
        $value = $this->autoStore()->get('session');

        $this->assertSame('abc', $value->session);
        $this->assertObjectNotHasProperty(CredentialStore::PENDING_MARKER, $value);
    }

    public function testARemoveDuringAFailureIsFinishedInTheSecretStoreOnTheNextRun(): void
    {
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'pat-a']);
        $this->backend->failReads = true;
        $store = $this->autoStore();

        // What auth:logout does while the Keychain is locked.
        $store->remove('a@example.com');
        $this->assertSame([], $store->keys());

        $this->nextRun();
        $next = $this->autoStore();

        $this->assertNull($next->get('a@example.com'));
        $this->assertSame([], $next->keys());
        $this->assertArrayNotHasKey('tokens', $this->backend->secrets);
        $this->assertFalse($this->files->has(CredentialStore::PENDING_DELETES));
    }

    public function testASaveAfterARemoveInTheSameFailingRunSurvivesTheNextRun(): void
    {
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'old-pat']);
        $this->backend->failReads = true;
        $this->backend->failWrites = true;
        $store = $this->autoStore();
        $store->remove('a@example.com');
        $store->set('a@example.com', ['token' => 'new-pat']);

        $this->nextRun();

        $this->assertSame('new-pat', $this->autoStore()->get('a@example.com')->token);
    }

    public function testRemoveAllDuringAFailureClearsEvenTokensItCouldNotList(): void
    {
        (new SecretStore($this->backend, 'tokens'))->set('keychain-only@example.com', ['token' => 'pat-k']);
        $this->files->set('file@example.com', ['token' => 'pat-f']);
        $this->backend->failReads = true;
        $store = $this->autoStore();

        // The Keychain is locked, so only the file token can be listed.
        $this->assertSame(['file@example.com'], $store->keys());
        $store->removeAll();
        $this->assertSame([], $store->keys());

        $this->nextRun();
        $next = $this->autoStore();

        $this->assertSame([], $next->keys());
        $this->assertArrayNotHasKey('tokens', $this->backend->secrets);
        $this->assertFalse($this->files->has(CredentialStore::PENDING_DELETES));
    }

    public function testRemoveAllClearsTheSecretAndTheFiles(): void
    {
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'pat-a']);
        $this->files->set('b@example.com', ['token' => 'pat-b']);

        $this->autoStore()->removeAll();

        $this->assertSame([], $this->backend->secrets);
        $this->assertSame([], $this->files->keys());
    }

    public function testStrictModeDeletesThePlaintextCopyAfterASave(): void
    {
        $this->files->set('a@example.com', ['token' => 'plaintext']);

        $this->strictStore()->set('a@example.com', ['token' => 'pat-a']);

        $this->assertFalse($this->files->has('a@example.com'));
        $this->assertSame('pat-a', (new SecretStore($this->backend, 'tokens'))->get('a@example.com')->token);
    }

    public function testStrictModeRemoveAndRemoveAllDeleteFileCopies(): void
    {
        $this->files->set('a@example.com', ['token' => 'plaintext-a']);
        $this->files->set('b@example.com', ['token' => 'plaintext-b']);
        $store = $this->strictStore();

        $store->remove('a@example.com');
        $this->assertFalse($this->files->has('a@example.com'));

        $store->removeAll();
        $this->assertSame([], $this->files->keys());
    }

    public function testStrictModeFinishesRemovesLeftByAnEarlierFallbackRun(): void
    {
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'pat-a']);
        $this->backend->failReads = true;
        $this->autoStore()->remove('a@example.com');

        $this->nextRun();
        $this->strictStore()->keys();

        $this->assertArrayNotHasKey('tokens', $this->backend->secrets);
    }

    public function testThePendingDeletesListIsNotAKey(): void
    {
        $this->backend->failReads = true;
        $store = $this->autoStore();
        $store->remove('a@example.com');

        $this->assertTrue($this->files->has(CredentialStore::PENDING_DELETES));
        $this->assertSame([], $store->keys());
    }

    public function testASuccessfulSecureWriteDeletesThePlaintextCopy(): void
    {
        $this->files->set('a@example.com', ['token' => 'plaintext']);

        $this->autoStore()->set('a@example.com', ['token' => 'pat-a']);

        $this->assertFalse($this->files->has('a@example.com'));
    }

    public function testRemoveDeletesFromBothStores(): void
    {
        $this->files->set('a@example.com', ['token' => 'plaintext']);
        $store = $this->autoStore();
        (new SecretStore($this->backend, 'tokens'))->set('a@example.com', ['token' => 'pat-a']);

        $store->remove('a@example.com');

        $this->assertFalse($store->has('a@example.com'));
        $this->assertFalse($this->files->has('a@example.com'));
        $this->assertArrayNotHasKey('tokens', $this->backend->secrets);
    }

    public function testStrictModeNeverUsesFiles(): void
    {
        $this->files->set('a@example.com', ['token' => 'plaintext']);
        $store = $this->strictStore();

        $this->assertNull($store->get('a@example.com'));
        $this->assertSame([], $store->keys());
    }

    public function testStrictModeReadFailureIsAnError(): void
    {
        $this->backend->failReads = true;

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage(
            'Could not use the test secret store for Terminus credentials: the store is locked'
        );
        $this->strictStore()->get('a@example.com');
    }

    public function testStrictModeWriteFailureIsAnErrorAndWritesNoFile(): void
    {
        $this->backend->failWrites = true;

        try {
            $this->strictStore()->set('a@example.com', ['token' => 'pat-a']);
            $this->fail('Expected a TerminusException');
        } catch (TerminusException $e) {
            $this->assertStringContainsString('writing was denied', $e->getMessage());
        }
        $this->assertSame([], $this->files->keys());
    }
}
