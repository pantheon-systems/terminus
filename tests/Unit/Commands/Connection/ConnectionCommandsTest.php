<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Connection;

use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Connection\SetCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

class ConnectionCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private AbstractLogger $logger;

    /**
     * @param bool $yes Answer yes to confirmations (--yes); otherwise they are declined.
     */
    private function prepare(ClientTestHelper $h, bool $yes = true): SetCommand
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
        $command = new SetCommand();
        $input = new ArrayInput(
            $yes ? ['--yes' => true] : [],
            new InputDefinition([new InputOption('yes', 'y', InputOption::VALUE_NONE)])
        );
        $input->setInteractive(false);
        $command->setInput($input);
        $command->setOutput(new BufferedOutput());
        $command->setConfig(new TerminusConfig(['workflow_polling_delay_ms' => 1000]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function lookupResponses(array $devOverrides = []): array
    {
        return [
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments(['dev' => $devOverrides + [
                'developmentMode' => 'GIT',
                'diffstat' => [],
            ]])),
        ];
    }

    private static function finished(string $result = 'SUCCEEDED', array $reason = []): Response
    {
        $payload = WorkflowWaiterTest::payload('FINISHED', $result);
        $payload['status']['activeDescription'] = 'Enabled on-server development';
        $payload['status']['reason'] = $reason;
        return ClientTestHelper::json(200, $payload);
    }

    public function testGitToSftpPostsOnServerMode(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [self::finished()]));

        $this->prepare($h)->connectionSet('my-site.dev', 'SFTP');

        $this->assertSame(
            'POST /v1/sites/' . self::SITE_ID . '/environments/dev/development-mode/on-server',
            $h->sent()[2]
        );
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'dev'],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains('notice: Enabled on-server development', $this->logger->messages);
    }

    public function testSftpToGitPostsGitMode(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(['developmentMode' => 'SFTP']),
            [self::finished()]
        ));

        $this->prepare($h)->connectionSet('my-site.dev', 'git');

        $this->assertSame(
            'POST /v1/sites/' . self::SITE_ID . '/environments/dev/development-mode/git',
            $h->sent()[2]
        );
    }

    public function testAlreadyInModeIsANotice(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());

        $this->prepare($h)->connectionSet('my-site.dev', 'git');

        $this->assertCount(2, $h->sent(), 'no mode switch is requested');
        $this->assertContains('notice: The connection mode is already set to git.', $this->logger->messages);
    }

    public function testInvalidModeFails(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('You must specify the mode as either sftp or git.');
        $this->prepare($h)->connectionSet('my-site.dev', 'svn');
    }

    public function testTestAndLiveAreRejected(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Connection mode cannot be set on the live environment');
        $this->prepare($h)->connectionSet('my-site.live', 'sftp');
    }

    public function testUncommittedChangesWarnAndCanBeDeclined(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([
            'developmentMode' => 'SFTP',
            'diffstat' => [['path' => 'index.php', 'status' => 'MODIFIED', 'additions' => 1, 'deletions' => 0]],
        ]));

        $this->prepare($h, false)->connectionSet('my-site.dev', 'git');

        $this->assertCount(2, $h->sent(), 'declining stops before the mode switch');
        $this->assertContains(
            'warning: ' . SetCommand::UNCOMMITTED_CHANGE_WARNING
            . ' If you wish to save these changes, use `terminus env:commit my-site.dev`.',
            $this->logger->messages
        );
    }

    public function testUncommittedChangesConfirmedSwitches(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses([
            'developmentMode' => 'SFTP',
            'diffstat' => [['path' => 'index.php', 'status' => 'MODIFIED']],
        ]), [self::finished()]));

        $this->prepare($h)->connectionSet('my-site.dev', 'git');

        $this->assertCount(3, $h->sent());
    }

    public function testApiErrorMentioningTheModeIsNotSwallowed(): void
    {
        // The error names the route (.../development-mode/git), which contains the mode.
        $h = new ClientTestHelper(array_merge(self::lookupResponses(['developmentMode' => 'SFTP']), [
            ClientTestHelper::json(400, ['code' => 'BAD_REQUEST', 'message' => 'cannot switch to git']),
        ]));

        $this->expectException(TerminusException::class);
        $this->prepare($h)->connectionSet('my-site.dev', 'git');
    }

    public function testIntegratedComposerBuildFailureIsExplained(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(),
            [self::finished('FAILED', ['build_status is building'])]
        ));

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Cannot switch to SFTP mode because the most recent Integrated Composer build');
        $this->prepare($h)->connectionSet('my-site.dev', 'sftp');
    }
}
