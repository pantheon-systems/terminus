<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Multidev;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Multidev\DeleteCommand;
use Pantheon\Terminus\Commands\Multidev\ListCommand;
use Pantheon\Terminus\Commands\Multidev\MergeFromDevCommand;
use Pantheon\Terminus\Commands\Multidev\MergeToDevCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

class MultidevCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private AbstractLogger $logger;

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     * @param bool $yes Answer yes to confirmations (--yes); otherwise they are declined.
     */
    private function prepare($command, ClientTestHelper $h, bool $yes = true)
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
        $input = new ArrayInput(
            $yes ? ['--yes' => true] : [],
            new InputDefinition([new InputOption('yes', 'y', InputOption::VALUE_NONE)])
        );
        $input->setInteractive(false);
        $command->setInput($input);
        $command->setOutput(new BufferedOutput());
        $command->setConfig(new TerminusConfig([
            'workflow_polling_delay_ms' => 1000,
            'date_format' => 'Y-m-d H:i:s',
        ]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    /**
     * The v1 environment list with dev/test/live and the given multidevs.
     */
    private static function environments(array $multidevs = []): array
    {
        $list = SiteEnvResolverTest::environments();
        foreach ($multidevs as $id => $fields) {
            $list['edges'][] = ['cursor' => $id, 'node' => $fields + [
                'id' => $id,
                'name' => $id,
                'isInitialized' => true,
                'isLocked' => false,
            ]];
        }
        return $list;
    }

    private static function lookupResponses(array $multidevs = ['md1' => []]): array
    {
        return [
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::environments($multidevs)),
        ];
    }

    private static function finished(): Response
    {
        // An already-finished payload, so the test does not sleep through a poll.
        return ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED'));
    }

    public function testDeleteSendsDeleteGitBranchFalseByDefault(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [self::finished()]));
        $command = $this->prepare(new DeleteCommand(), $h);

        $command->deleteMultidev('my-site.md1', ['delete-branch' => false]);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/environments',
            'DELETE /v1/sites/' . self::SITE_ID . '/multidevs/md1?deleteGitBranch=false',
        ], $h->sent());
        $this->assertContains('notice: Deleted the multidev environment md1.', $this->logger->messages);
    }

    public function testDeleteBranchChecksEvcsThenDeletesBranch(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'upstream' => ['isEvcs' => false]]),
            self::finished(),
        ]));
        $command = $this->prepare(new DeleteCommand(), $h);

        $command->deleteMultidev('my-site.md1', ['delete-branch' => true]);

        $this->assertSame('GET /v1/sites/' . self::SITE_ID, $h->sent()[2]);
        $this->assertSame(
            'DELETE /v1/sites/' . self::SITE_ID . '/multidevs/md1?deleteGitBranch=true',
            $h->sent()[3]
        );
    }

    public function testDeleteBranchOnEvcsSiteKeepsBranch(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'upstream' => ['isEvcs' => true]]),
            self::finished(),
        ]));
        $command = $this->prepare(new DeleteCommand(), $h);

        $command->deleteMultidev('my-site.md1', ['delete-branch' => true]);

        $this->assertSame(
            'DELETE /v1/sites/' . self::SITE_ID . '/multidevs/md1?deleteGitBranch=false',
            $h->sent()[3]
        );
        $this->assertContains(
            'warning: Cannot delete the branch for md1 because it is an external version control site.',
            $this->logger->messages
        );
    }

    public function testDeleteDeclinedDoesNothing(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new DeleteCommand(), $h, false);

        $command->deleteMultidev('my-site.md1', ['delete-branch' => false]);

        $this->assertCount(2, $h->sent(), 'only the lookup calls are made');
    }

    public function testDeleteUnknownEnvironmentFails(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new DeleteCommand(), $h);

        $this->expectExceptionMessage('Could not find an environment identified by nope.');
        $command->deleteMultidev('my-site.nope', ['delete-branch' => false]);
    }

    public function testMergeFromDevPostsOnTheMultidev(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [self::finished()]));
        $command = $this->prepare(new MergeFromDevCommand(), $h);

        $command->mergeFromDev('my-site.md1', ['updatedb' => true]);

        $this->assertSame(
            'POST /v1/sites/' . self::SITE_ID . '/environments/md1/merges/dev-to-cloud',
            $h->sent()[2]
        );
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'md1', 'params' => ['updatedb' => true]],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains('notice: Merged the dev environment into md1.', $this->logger->messages);
    }

    public function testMergeFromDevRejectsStandardEnvironments(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new MergeFromDevCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('The test environment is not a multidev environment');
        $command->mergeFromDev('my-site.test', ['updatedb' => false]);
    }

    public function testMergeToDevPostsOnDevFromTheMultidev(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [self::finished()]));
        $command = $this->prepare(new MergeToDevCommand(), $h);

        $command->mergeToDev('my-site.md1', ['updatedb' => false]);

        $this->assertSame(
            'POST /v1/sites/' . self::SITE_ID . '/environments/dev/merges/cloud-to-dev',
            $h->sent()[2]
        );
        $this->assertSame(
            [
                'siteId' => self::SITE_ID,
                'environment' => 'dev',
                'params' => ['fromEnvironment' => 'md1', 'updatedb' => false],
            ],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains('notice: Merged the md1 environment into dev.', $this->logger->messages);
    }

    public function testMergeToDevFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'FAILED')),
        ]));
        $command = $this->prepare(new MergeToDevCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('failed (result: FAILED');
        $command->mergeToDev('my-site.md1', ['updatedb' => false]);
    }

    public function testListKeepsOnlyMultidevsWith4xFields(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::environments([
                'md1' => [
                    'createdAt' => '2026-11-02T19:32:08Z',
                    'dnsZone' => 'pantheonsite.io',
                    'developmentMode' => 'SFTP',
                    'isLocked' => true,
                ],
                'md2' => [
                    'createdAt' => '2026-11-02T22:13:16.000011585Z',
                    'dnsZone' => 'pantheonsite.io',
                    'developmentMode' => 'GIT',
                ],
            ])),
        ]);
        $command = $this->prepare(new ListCommand(), $h);

        $table = $command->listMultidevs('my-site');

        $this->assertInstanceOf(RowsOfFields::class, $table);
        $this->assertSame([
            'md1' => [
                'id' => 'md1',
                'created' => 1793647928,
                'domain' => 'md1-my-site.pantheonsite.io',
                'onserverdev' => true,
                'locked' => true,
                'initialized' => true,
            ],
            'md2' => [
                'id' => 'md2',
                'created' => 1793657596,
                'domain' => 'md2-my-site.pantheonsite.io',
                'onserverdev' => null,
                'locked' => false,
                'initialized' => true,
            ],
        ], $table->getArrayCopy());
        $this->assertSame(
            ['GET /v1/sites/by-name/my-site', 'GET /v1/sites/' . self::SITE_ID . '/environments'],
            $h->sent()
        );
    }

    public function testListBySiteIdUsesMachineNameForDomain(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site']),
            ClientTestHelper::json(200, self::environments(['md1' => ['dnsZone' => 'pantheonsite.io']])),
        ]);
        $command = $this->prepare(new ListCommand(), $h);

        $rows = $command->listMultidevs(self::SITE_ID)->getArrayCopy();

        $this->assertSame(['md1'], array_keys($rows));
        $this->assertSame('md1-my-site.pantheonsite.io', $rows['md1']['domain']);
        $this->assertNull($rows['md1']['created']);
    }

    public function testListWarnsWhenThereAreNoMultidevs(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([]));
        $command = $this->prepare(new ListCommand(), $h);

        $this->assertSame([], $command->listMultidevs('my-site')->getArrayCopy());
        $this->assertContains('warning: You have no multidev environments.', $this->logger->messages);
    }
}
