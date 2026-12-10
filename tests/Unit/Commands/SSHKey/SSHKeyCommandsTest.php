<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\SSHKey;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\SSHKey\AddCommand;
use Pantheon\Terminus\Commands\SSHKey\ListCommand;
use Pantheon\Terminus\Commands\SSHKey\RemoveCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class SSHKeyCommandsTest extends TestCase
{
    private const FINGERPRINT_A = '0123456789abcdef0123456789abcdef';
    private const FINGERPRINT_B = 'fedcba9876543210fedcba9876543210';

    private AbstractLogger $logger;

    private string $keyFile;

    protected function setUp(): void
    {
        $this->keyFile = tempnam(sys_get_temp_dir(), 'terminus-ssh-key-test');
        file_put_contents($this->keyFile, "ssh-rsa AAAAB3NzaC1yc2E dev@example.com\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
    }

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     */
    private function prepare($command, ClientTestHelper $h)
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
        $command->setConfig(new TerminusConfig());
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function currentUser(array $sshKeys): array
    {
        return ['id' => 'user-uuid', 'email' => 'dev@example.com', 'sshKeys' => $sshKeys];
    }

    private static function twoKeys(): array
    {
        return self::currentUser([
            ['fingerprint' => self::FINGERPRINT_A, 'comment' => 'dev@example.com'],
            ['fingerprint' => self::FINGERPRINT_B, 'comment' => null],
        ]);
    }

    public function testListKeysRowsById(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, self::twoKeys())]);
        $command = $this->prepare(new ListCommand(), $h);

        $rows = $command->listSSHKeys();

        $this->assertInstanceOf(RowsOfFields::class, $rows);
        $this->assertSame(
            [
                self::FINGERPRINT_A => [
                    'id' => self::FINGERPRINT_A,
                    'hex' => '01:23:45:67:89:ab:cd:ef:01:23:45:67:89:ab:cd:ef',
                    'comment' => 'dev@example.com',
                ],
                self::FINGERPRINT_B => [
                    'id' => self::FINGERPRINT_B,
                    'hex' => 'fe:dc:ba:98:76:54:32:10:fe:dc:ba:98:76:54:32:10',
                    'comment' => '',
                ],
            ],
            $rows->getArrayCopy()
        );
        $this->assertSame(['GET /v1/current-user'], $h->sent());
    }

    public function testListAcceptsColonFingerprints(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, self::currentUser([
            ['fingerprint' => '01:23:45:67:89:ab:cd:ef:01:23:45:67:89:ab:cd:ef'],
        ]))]);
        $command = $this->prepare(new ListCommand(), $h);

        $rows = $command->listSSHKeys()->getArrayCopy();

        $this->assertSame([self::FINGERPRINT_A], array_keys($rows));
        $this->assertSame('01:23:45:67:89:ab:cd:ef:01:23:45:67:89:ab:cd:ef', $rows[self::FINGERPRINT_A]['hex']);
    }

    public function testListWarnsWhenEmpty(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, self::currentUser([]))]);
        $command = $this->prepare(new ListCommand(), $h);

        $this->assertSame([], $command->listSSHKeys()->getArrayCopy());
        $this->assertSame(['warning: You have no SSH keys.'], $this->logger->messages);
    }

    public function testAddPostsKeyInBody(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, ['fingerprint' => self::FINGERPRINT_A, 'comment' => 'dev@example.com']),
        ]);
        $command = $this->prepare(new AddCommand(), $h);

        $command->add($this->keyFile);

        $this->assertSame(['POST /v1/users/ssh-keys'], $h->sent());
        $this->assertSame(
            ['pubkey' => 'ssh-rsa AAAAB3NzaC1yc2E dev@example.com'],
            json_decode((string) $h->history[0]['request']->getBody(), true)
        );
        $this->assertSame(
            'notice: Added SSH key from file ' . $this->keyFile . '.',
            $this->logger->messages[0]
        );
    }

    public function testAddMissingFile(): void
    {
        $h = new ClientTestHelper([]);
        $command = $this->prepare(new AddCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('cannot be accessed by Terminus');
        try {
            $command->add('/nonexistent/key.pub');
        } finally {
            $this->assertSame([], $h->sent());
        }
    }

    public function testAddRejectedKeyLogsErrorWithoutThrowing(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(400, ['errors' => [[
                'message' => 'error creating SSH key: 400 Bad Request: '
                    . "SSH validation failed: Unknown SSH key type 'ssh-ed25519'.",
            ]]]),
        ]);
        $command = $this->prepare(new AddCommand(), $h);

        $command->add($this->keyFile);

        $this->assertSame(
            ["error: SSH keys of type 'ed25519' are not yet supported. Please use a different key type."],
            $this->logger->messages
        );
    }

    public function testAddServerErrorThrows(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(500, ['errors' => [['message' => 'boom']]]),
            ClientTestHelper::json(500, ['errors' => [['message' => 'boom']]]),
            ClientTestHelper::json(500, ['errors' => [['message' => 'boom']]]),
            ClientTestHelper::json(500, ['errors' => [['message' => 'boom']]]),
        ]);
        $command = $this->prepare(new AddCommand(), $h);

        $this->expectException(PublicApiException::class);
        $command->add($this->keyFile);
    }

    /**
     * @dataProvider removeArguments
     */
    public function testRemoveByIdOrHex(string $argument): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::twoKeys()),
            ClientTestHelper::json(200, ['fingerprint' => self::FINGERPRINT_A]),
        ]);
        $command = $this->prepare(new RemoveCommand(), $h);

        $command->delete($argument);

        $this->assertSame(
            ['GET /v1/current-user', 'DELETE /v1/users/ssh-keys/' . self::FINGERPRINT_A],
            $h->sent()
        );
        $this->assertSame(
            [
                'notice: Deleting SSH key ' . self::FINGERPRINT_A . ' ...',
                'notice: Deleted SSH key ' . self::FINGERPRINT_A . '!',
            ],
            $this->logger->messages
        );
    }

    public static function removeArguments(): array
    {
        return [
            'id' => [self::FINGERPRINT_A],
            'hex' => ['01:23:45:67:89:ab:cd:ef:01:23:45:67:89:ab:cd:ef'],
        ];
    }

    public function testRemoveSendsV1FingerprintVerbatim(): void
    {
        $colons = '01:23:45:67:89:ab:cd:ef:01:23:45:67:89:ab:cd:ef';
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::currentUser([['fingerprint' => $colons]])),
            ClientTestHelper::json(200, ['fingerprint' => $colons]),
        ]);
        $command = $this->prepare(new RemoveCommand(), $h);

        $command->delete(self::FINGERPRINT_A);

        $this->assertSame('DELETE /v1/users/ssh-keys/' . rawurlencode($colons), $h->sent()[1]);
    }

    public function testRemoveUnknownKey(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, self::twoKeys())]);
        $command = $this->prepare(new RemoveCommand(), $h);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find a SSH key identified by nope.');
        $command->delete('nope');
    }
}
