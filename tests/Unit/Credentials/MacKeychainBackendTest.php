<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\CommandResult;
use Pantheon\Terminus\Credentials\MacKeychainBackend;
use Pantheon\Terminus\Credentials\SecretBackendException;
use PHPUnit\Framework\TestCase;

class MacKeychainBackendTest extends TestCase
{
    private function backend(FakeCommandRunner $runner, ?string $keychain = null): MacKeychainBackend
    {
        return new MacKeychainBackend($runner, 'pantheon-terminus', $keychain, '/usr/bin/security', 'Darwin');
    }

    public function testReadRunsFindGenericPasswordAndStripsTheTrailingNewline(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(new CommandResult(0, "{\"a\":1}\n"));

        $this->assertSame('{"a":1}', $this->backend($runner)->read('tokens'));
        $this->assertSame(
            ['/usr/bin/security', 'find-generic-password', '-s', 'pantheon-terminus', '-a', 'tokens', '-w'],
            $runner->calls[0]['command']
        );
        $this->assertNull($runner->calls[0]['input']);
    }

    public function testReadReturnsNullWhenTheItemDoesNotExist(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(44, '', 'security: SecKeychainSearchCopyNext: The specified item could not be found.')
        );

        $this->assertNull($this->backend($runner)->read('tokens'));
    }

    public function testReadThrowsOnOtherErrors(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(36, '', "security: User interaction is not allowed.\n")
        );

        $this->expectException(SecretBackendException::class);
        $this->expectExceptionMessage('User interaction is not allowed.');
        $this->backend($runner)->read('tokens');
    }

    public function testWritePassesTheSecretHexEncodedOnStdinNotInArguments(): void
    {
        $runner = new FakeCommandRunner();
        $secret = '{"me@example.com":{"token":"s3cr3t \"quoted\""}}';

        $this->backend($runner)->write('tokens', $secret);

        $call = $runner->calls[0];
        $this->assertSame(['/usr/bin/security', '-i'], $call['command']);
        $this->assertStringNotContainsString('s3cr3t', implode(' ', $call['command']));
        $this->assertStringNotContainsString('s3cr3t', (string) $call['input']);
        $this->assertSame(
            '"add-generic-password" "-U" "-s" "pantheon-terminus" "-a" "tokens" "-X" "' . bin2hex($secret) . '"'
            . "\n",
            $call['input']
        );
    }

    public function testWriteNamesTheKeychainWhenOneIsGiven(): void
    {
        $runner = new FakeCommandRunner();

        $this->backend($runner, '/tmp/test.keychain-db')->write('session', 'x');

        $this->assertStringEndsWith(' "/tmp/test.keychain-db"' . "\n", (string) $runner->calls[0]['input']);
    }

    public function testWriteThrowsWhenInteractiveModeReportsAnErrorDespiteExitCodeZero(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(0, '', "security: SecKeychainItemCreateFromContent: The keychain is locked.\nUsage: ...")
        );

        $this->expectException(SecretBackendException::class);
        $this->expectExceptionMessage('The keychain is locked.');
        $this->backend($runner)->write('tokens', 'x');
    }

    public function testWriteThrowsOnNonZeroExit(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(new CommandResult(2));

        $this->expectException(SecretBackendException::class);
        $this->expectExceptionMessage('exit code 2');
        $this->backend($runner)->write('tokens', 'x');
    }

    public function testWriteRefusesArgumentsThatCannotBeQuotedSafely(): void
    {
        $runner = new FakeCommandRunner();

        $this->expectException(SecretBackendException::class);
        $this->backend($runner, '/tmp/a"b.keychain-db')->write('tokens', 'x');
    }

    public function testASmallSecretIsOneItemAndLeftoverPartsAreDeleted(): void
    {
        $runner = new FakeCommandRunner();

        $this->backend($runner)->write('tokens', 'small');

        $this->assertCount(1, explode("\n", trim((string) $runner->calls[0]['input'])));
        $this->assertSame(
            ['/usr/bin/security', 'delete-generic-password', '-s', 'pantheon-terminus', '-a', 'tokens.chunk1'],
            $runner->calls[1]['command']
        );
        $this->assertCount(2, $runner->calls);
    }

    public function testALargeSecretIsSplitIntoShortLinesWithTheMainItemLast(): void
    {
        $runner = new FakeCommandRunner();
        $secret = str_repeat('x', 4000);

        $this->backend($runner, '/tmp/' . str_repeat('k', 200) . '.keychain-db')->write('tokens', $secret);

        $lines = explode("\n", trim((string) $runner->calls[0]['input']));
        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            // `security -i` cuts lines at about 4 KB and runs the rest as another command.
            $this->assertLessThanOrEqual(3800, strlen($line) + 1);
        }
        $this->assertStringContainsString('"-a" "tokens.chunk1"', $lines[0]);
        $this->assertStringContainsString('"-a" "tokens.chunk2"', $lines[1]);
        $this->assertStringContainsString('"-a" "tokens"', $lines[2]);
        $this->assertStringContainsString(
            bin2hex(MacKeychainBackend::CHUNK_MARKER . '3:'),
            $lines[2]
        );
    }

    public function testALineThatWouldStillBeTooLongIsRefusedBeforeRunningAnything(): void
    {
        $runner = new FakeCommandRunner();

        try {
            $this->backend($runner, '/tmp/' . str_repeat('k', 3800) . '.keychain-db')->write('tokens', 'x');
            $this->fail('Expected a SecretBackendException');
        } catch (SecretBackendException $e) {
            $this->assertStringContainsString('too long', $e->getMessage());
        }
        $this->assertSame([], $runner->calls);
    }

    public function testASplitSecretIsReassembledOnRead(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(0, MacKeychainBackend::CHUNK_MARKER . "3:part0-\n"),
            new CommandResult(0, "part1-\n"),
            new CommandResult(0, "part2\n")
        );

        $this->assertSame('part0-part1-part2', $this->backend($runner)->read('tokens'));
        $this->assertSame('tokens.chunk2', $runner->calls[2]['command'][5]);
    }

    public function testASplitSecretWithAMissingPartIsAnError(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(0, MacKeychainBackend::CHUNK_MARKER . "3:part0\n"),
            new CommandResult(44)
        );

        $this->expectException(SecretBackendException::class);
        $this->expectExceptionMessage('part 1 of the "tokens" item');
        $this->backend($runner)->read('tokens');
    }

    public function testACorruptPartCountIsAnError(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(0, MacKeychainBackend::CHUNK_MARKER . "lots:data\n")
        );

        $this->expectException(SecretBackendException::class);
        $this->expectExceptionMessage('corrupt');
        $this->backend($runner)->read('tokens');
    }

    public function testASecretThatStartsWithTheMarkerStillRoundTrips(): void
    {
        $secret = MacKeychainBackend::CHUNK_MARKER . '7:not a header';
        $writer = new FakeCommandRunner();
        $this->backend($writer)->write('tokens', $secret);

        // Replay what was written as what the keychain returns.
        preg_match_all('/"-X" "([0-9a-f]*)"/', (string) $writer->calls[0]['input'], $matches);
        $stored = array_map('hex2bin', $matches[1]);
        $reader = (new FakeCommandRunner())->willReturn(
            new CommandResult(0, end($stored) . "\n"),
            new CommandResult(0, $stored[0] . "\n")
        );

        $this->assertSame($secret, $this->backend($reader)->read('tokens'));
    }

    public function testDeleteRemovesEveryPart(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(
            new CommandResult(0),
            new CommandResult(0),
            new CommandResult(0),
            new CommandResult(44)
        );

        $this->backend($runner)->delete('tokens');

        $this->assertSame(
            ['tokens', 'tokens.chunk1', 'tokens.chunk2', 'tokens.chunk3'],
            array_map(fn ($call) => $call['command'][5], $runner->calls)
        );
    }

    public function testErrorsNeverRepeatTheHexEncodedSecret(): void
    {
        $secret = 'super-secret-token';
        $runner = (new FakeCommandRunner())->willReturn(new CommandResult(
            0,
            '',
            'security: unknown command "' . bin2hex($secret) . "\"\nmore"
        ));

        try {
            $this->backend($runner)->write('tokens', $secret);
            $this->fail('Expected a SecretBackendException');
        } catch (SecretBackendException $e) {
            $this->assertStringNotContainsString(bin2hex($secret), $e->getMessage());
            $this->assertStringNotContainsString(substr(bin2hex($secret), 0, 8), $e->getMessage());
            $this->assertStringContainsString('[redacted]', $e->getMessage());
        }
    }

    public function testDeleteIgnoresAMissingItem(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(new CommandResult(44));

        $this->backend($runner)->delete('tokens');

        $this->assertSame(
            ['/usr/bin/security', 'delete-generic-password', '-s', 'pantheon-terminus', '-a', 'tokens'],
            $runner->calls[0]['command']
        );
    }

    public function testDeleteThrowsOnOtherErrors(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(new CommandResult(1, '', 'security: denied'));

        $this->expectException(SecretBackendException::class);
        $this->backend($runner)->delete('tokens');
    }

    public function testRunnerFailuresPropagate(): void
    {
        $runner = (new FakeCommandRunner())->willReturn(new SecretBackendException('timed out'));

        $this->expectException(SecretBackendException::class);
        $this->expectExceptionMessage('timed out');
        $this->backend($runner)->read('tokens');
    }

    public function testIsAvailableOnlyOnMacOsWithTheSecurityTool(): void
    {
        $runner = new FakeCommandRunner();
        $existing = PHP_BINARY;

        $this->assertFalse((new MacKeychainBackend($runner, 's', null, $existing, 'Linux'))->isAvailable());
        $this->assertFalse((new MacKeychainBackend($runner, 's', null, '/nonexistent/security', 'Darwin'))
            ->isAvailable());
        $this->assertTrue((new MacKeychainBackend($runner, 's', null, $existing, 'Darwin'))->isAvailable());
    }

    public function testIsNotAvailableWhenTheNamedKeychainIsMissing(): void
    {
        // `security -i` would silently fall back to the default keychain.
        $backend = new MacKeychainBackend(
            new FakeCommandRunner(),
            's',
            '/nonexistent/k.keychain-db',
            PHP_BINARY,
            'Darwin'
        );

        $this->assertFalse($backend->isAvailable());
    }
}
