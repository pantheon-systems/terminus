<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\CredentialStoreFactory;
use Pantheon\Terminus\Exceptions\TerminusException;
use PHPUnit\Framework\TestCase;

class CredentialStoreFactoryTest extends TestCase
{
    use TempDirectoryTrait;

    private InMemorySecretBackend $backend;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backend = new InMemorySecretBackend();
        $this->logger = new RecordingLogger();
    }

    private function factory(string $mode, ?string $platformBackend = 'keychain'): CredentialStoreFactory
    {
        return new CredentialStoreFactory(
            $mode,
            $this->tempDirectory(),
            $this->tempDirectory() . '/tokens',
            $this->logger,
            ['keychain' => $this->backend],
            $platformBackend
        );
    }

    public function testAutoUsesThePlatformBackend(): void
    {
        $factory = $this->factory('auto');

        $factory->tokenStore()->set('a@example.com', ['token' => 'pat-a']);
        $factory->sessionStore()->set('session', ['session' => 'abc']);

        $this->assertArrayHasKey('tokens', $this->backend->secrets);
        $this->assertArrayHasKey('session', $this->backend->secrets);
        $this->assertFileDoesNotExist($this->tempDirectory() . '/tokens/a@example.com');
        $this->assertFileDoesNotExist($this->tempDirectory() . '/session');
    }

    public function testAnEmptyModeMeansAuto(): void
    {
        $this->factory('')->tokenStore()->set('a@example.com', ['token' => 'pat-a']);

        $this->assertArrayHasKey('tokens', $this->backend->secrets);
    }

    public function testAutoWithoutAPlatformBackendUsesPrivateFilesSilently(): void
    {
        $factory = $this->factory('auto', null);

        $factory->tokenStore()->set('a@example.com', ['token' => 'pat-a']);

        $this->assertSame([], $this->backend->secrets);
        $this->assertFileExists($this->tempDirectory() . '/tokens/a@example.com');
        $this->assertSame(0700, fileperms($this->tempDirectory() . '/tokens') & 0777);
        $this->assertSame(0600, fileperms($this->tempDirectory() . '/tokens/a@example.com') & 0777);
        $this->assertSame([], $this->logger->warnings());
    }

    public function testAutoWithAnUnavailableBackendUsesFilesAndWarns(): void
    {
        $this->backend->available = false;
        $factory = $this->factory('auto');

        $factory->tokenStore()->set('a@example.com', ['token' => 'pat-a']);
        $factory->sessionStore()->get('session');

        $this->assertSame([], $this->backend->secrets);
        $this->assertFileExists($this->tempDirectory() . '/tokens/a@example.com');
        $this->assertCount(1, $this->logger->warnings());
    }

    public function testFileModeNeverTouchesTheBackend(): void
    {
        $factory = $this->factory('FILE');

        $factory->tokenStore()->set('a@example.com', ['token' => 'pat-a']);
        $factory->sessionStore()->get('session');

        $this->assertSame(0, $this->backend->reads);
        $this->assertSame(0, $this->backend->writes);
        $this->assertFileExists($this->tempDirectory() . '/tokens/a@example.com');
    }

    public function testNamedBackendIsUsedWithoutAFileFallback(): void
    {
        $this->backend->failWrites = true;

        $this->expectException(TerminusException::class);
        $this->factory('keychain')->tokenStore()->set('a@example.com', ['token' => 'pat-a']);
    }

    public function testNamedBackendThatIsUnavailableIsAnError(): void
    {
        $this->backend->available = false;

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('the test secret store is not available on this system');
        $this->factory('keychain')->tokenStore()->keys();
    }

    public function testUnknownModeIsAnError(): void
    {
        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Use one of: auto, file, keychain.');
        $this->factory('vault')->sessionStore()->get('session');
    }

    public function testErrorsAreDeferredUntilTheStoreIsUsed(): void
    {
        // Building the stores happens at startup, where errors can't be reported cleanly.
        $factory = $this->factory('vault');

        $factory->sessionStore();
        $factory->tokenStore();

        $this->assertSame(0, $this->backend->reads);
    }
}
