<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Env;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use GuzzleHttp\Psr7\Response;
use League\Container\Container;
use Pantheon\Terminus\Commands\Env\ClearCacheCommand;
use Pantheon\Terminus\Commands\Env\CloneContentCommand;
use Pantheon\Terminus\Commands\Env\CommitCommand;
use Pantheon\Terminus\Commands\Env\DeployCommand;
use Pantheon\Terminus\Commands\Env\DiffStatCommand;
use Pantheon\Terminus\Commands\Env\ViewCommand;
use Pantheon\Terminus\Commands\Env\WakeCommand;
use Pantheon\Terminus\Commands\Env\WipeCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Exceptions\TerminusUnsupportedSiteException;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Request\Request;
use Pantheon\Terminus\Request\RequestOperationResult;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Unit tests for the env:* commands ported to the Public API v1.
 */
class EnvCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private const SITE_PATH = '/v1/sites/' . self::SITE_ID;

    private const LOOKUP = [
        'GET /v1/sites/by-name/my-site',
        'GET ' . self::SITE_PATH,
        'GET ' . self::SITE_PATH . '/environments',
    ];

    private AbstractLogger $logger;

    /** @var LocalMachineHelper&MockObject */
    private $localMachine;

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     * @param bool $yes Whether `--yes` answers the confirmation prompt.
     */
    private function prepare($command, ClientTestHelper $h, bool $yes = true)
    {
        $this->logger = new class extends AbstractLogger {
            /** @var string[] "level: message" */
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    if (is_scalar($v)) {
                        $replace['{' . $k . '}'] = (string) $v;
                    }
                }
                $this->messages[] = $level . ': ' . strtr((string) $message, $replace);
            }
        };
        $command->setConfig(new TerminusConfig(['workflow_polling_delay_ms' => 1000]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);

        $input = new ArrayInput(
            ['--yes' => $yes],
            new InputDefinition([new InputOption('yes', 'y', InputOption::VALUE_NONE)])
        );
        $input->setInteractive(false);
        $command->setInput($input);
        $command->setOutput(new BufferedOutput());

        $this->localMachine = $this->createMock(LocalMachineHelper::class);
        $container = new Container();
        $container->add(LocalMachineHelper::class, $this->localMachine);
        $command->setContainer($container);
        return $command;
    }

    private static function site(array $overrides = []): array
    {
        return $overrides + [
            'id' => self::SITE_ID,
            'machineName' => 'my-site',
            'isFrozen' => false,
            'upstream' => ['framework' => 'DRUPAL8', 'isEvcs' => false],
        ];
    }

    private static function commit(string $sha): array
    {
        return ['sha' => $sha, 'author' => 'Dev', 'message' => 'Commit ' . $sha];
    }

    /**
     * dev, test and live (plus any extra environment IDs in $overrides), with the v1 fields the env commands read.
     */
    private static function environments(array $overrides = []): array
    {
        $ids = array_unique(array_merge(['dev', 'test', 'live'], array_keys($overrides)));
        $edges = [];
        foreach ($ids as $id) {
            $edges[] = ['cursor' => $id, 'node' => ($overrides[$id] ?? []) + [
                'id' => $id,
                'name' => $id,
                'isInitialized' => true,
                'isLocked' => false,
                'username' => null,
                'password' => null,
                'dnsZone' => 'pantheonsite.io',
                'developmentMode' => $id === 'test' || $id === 'live' ? null : 'GIT',
                'diffstat' => [],
                'commitLog' => [self::commit('c1')],
            ]];
        }
        return [
            'edges' => $edges,
            'pageInfo' => ['hasNextPage' => false, 'hasPreviousPage' => false, 'endCursor' => end($ids)],
            'totalCount' => count($ids),
        ];
    }

    private static function lookupResponses(array $envOverrides = [], array $siteOverrides = []): array
    {
        return [
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::site($siteOverrides)),
            ClientTestHelper::json(200, self::environments($envOverrides)),
        ];
    }

    /**
     * An already-finished workflow payload, so tests don't sleep through a poll.
     */
    private static function finished(string $activeDescription = 'Done', string $result = 'SUCCEEDED'): Response
    {
        $payload = WorkflowWaiterTest::payload('FINISHED', $result);
        $payload['status']['activeDescription'] = $activeDescription;
        return ClientTestHelper::json(200, $payload);
    }

    private static function body(ClientTestHelper $h, int $index): array
    {
        $request = $h->history[$index]['request'];
        self::assertSame('', $request->getUri()->getQuery(), 'arguments go in the body, not the query string');
        return json_decode((string) $request->getBody(), true);
    }

    // env:clear-cache

    public function testClearCachePostsFrameworkCacheAndWaits(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [self::finished()]));
        $command = $this->prepare(new ClearCacheCommand(), $h);

        $command->clearCache('my-site.dev');

        $this->assertSame(
            array_merge(self::LOOKUP, ['POST ' . self::SITE_PATH . '/environments/dev/cache/clear']),
            $h->sent()
        );
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'dev', 'frameworkCache' => true],
            self::body($h, 3)
        );
        $this->assertContains('notice: Caches cleared on dev.', $this->logger->messages);
    }

    public function testFrozenSiteFailsBeforeReadingEnvironments(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::site(['isFrozen' => true])),
        ]);
        $command = $this->prepare(new ClearCacheCommand(), $h);

        try {
            $command->clearCache('my-site.dev');
            $this->fail('Expected the frozen-site error.');
        } catch (TerminusException $e) {
            $this->assertStringContainsString('This site is frozen.', $e->getMessage());
        }
        $this->assertCount(2, $h->sent());
    }

    public function testUnknownEnvironment(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new ClearCacheCommand(), $h);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find an environment identified by nope.');
        $command->clearCache('my-site.nope');
    }

    public function testClearCacheFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [self::finished('x', 'FAILED')]));
        $command = $this->prepare(new ClearCacheCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('failed (result: FAILED');
        $command->clearCache('my-site.dev');
    }

    // env:wipe

    public function testWipeConfirmsPostsAndLogsWorkflowMessage(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(),
            [self::finished('Wiped files and database in "dev"')]
        ));
        $command = $this->prepare(new WipeCommand(), $h);

        $command->wipe('my-site.dev');

        $this->assertSame('POST ' . self::SITE_PATH . '/environments/dev/wipe', $h->sent()[3]);
        $this->assertSame(['siteId' => self::SITE_ID, 'environment' => 'dev'], self::body($h, 3));
        $this->assertSame([
            'notice: Wiping the "dev" environment of "my-site"',
            'notice: Wiped files and database in "dev"',
        ], $this->logger->messages);
    }

    public function testWipeDeclinedDoesNothing(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new WipeCommand(), $h, false);

        $command->wipe('my-site.dev');

        $this->assertSame(self::LOOKUP, $h->sent());
    }

    // env:view

    public function testViewPrintsPlatformUrl(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['mymd' => []]));
        $command = $this->prepare(new ViewCommand(), $h);

        $this->assertSame('https://mymd-my-site.pantheonsite.io/', $command->view('my-site.mymd', ['print' => true]));
    }

    public function testViewEmbedsLockCredentialsAndOpensBrowser(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([
            'test' => ['isLocked' => true, 'username' => 'u', 'password' => 'p'],
        ]));
        $command = $this->prepare(new ViewCommand(), $h);
        $this->localMachine->expects($this->once())
            ->method('openUrl')
            ->with('https://u:p@test-my-site.pantheonsite.io/');

        $this->assertNull($command->view('my-site.test', ['print' => false]));
    }

    // env:diffstat

    public function testDiffstatMapsV1FilesToLegacyRows(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['dev' => ['diffstat' => [
            ['path' => 'a.txt', 'status' => 'ADDED', 'deletions' => 0, 'additions' => 1],
            ['path' => 'logo.png', 'status' => 'MODIFIED', 'deletions' => null, 'additions' => null],
            ['path' => 'old.txt new.txt', 'status' => null, 'deletions' => 0, 'additions' => 0],
        ]]]));
        $command = $this->prepare(new DiffStatCommand(), $h);

        $rows = $command->diffstat('my-site.dev');

        $this->assertInstanceOf(RowsOfFields::class, $rows);
        $this->assertSame([
            ['file' => 'a.txt', 'status' => 'A', 'deletions' => '0', 'additions' => '1'],
            ['file' => 'logo.png', 'status' => 'M', 'deletions' => '-', 'additions' => '-'],
            ['file' => 'old.txt new.txt', 'status' => '', 'deletions' => '0', 'additions' => '0'],
        ], $rows->getArrayCopy());
    }

    public function testDiffstatWithNoChanges(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new DiffStatCommand(), $h);

        $this->assertSame([], $command->diffstat('my-site.dev')->getArrayCopy());
        $this->assertContains('notice: No changes on server.', $this->logger->messages);
    }

    public function testDiffstatRejectsEvcsSite(): void
    {
        $h = new ClientTestHelper(
            self::lookupResponses([], ['upstream' => ['framework' => 'DRUPAL8', 'isEvcs' => true]])
        );
        $command = $this->prepare(new DiffStatCommand(), $h);

        $this->expectException(TerminusUnsupportedSiteException::class);
        $this->expectExceptionMessage('This action only works for sites on Pantheon Git repositories');
        $command->diffstat('my-site.dev');
    }

    // env:commit

    private function expectGitConfig(): void
    {
        $this->localMachine->method('exec')->willReturnMap([
            ['git config user.email', null, ['output' => "dev@example.com\n", 'stderr' => '', 'exit_code' => 0]],
            ['git config user.name', null, ['output' => "Dev Person\n", 'stderr' => '', 'exit_code' => 0]],
        ]);
    }

    public function testCommitPostsWithLocalGitCommitter(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(['dev' => [
                'developmentMode' => 'SFTP',
                'diffstat' => [['path' => 'a.txt', 'status' => 'ADDED', 'deletions' => 0, 'additions' => 1]],
            ]]),
            [self::finished()]
        ));
        $command = $this->prepare(new CommitCommand(), $h);
        $this->expectGitConfig();

        $command->commit('my-site.dev', ['message' => 'My change', 'force' => false]);

        $this->assertSame('POST ' . self::SITE_PATH . '/environments/dev/commits', $h->sent()[3]);
        $this->assertSame([
            'siteId' => self::SITE_ID,
            'environment' => 'dev',
            'message' => 'My change',
            'committerName' => "Dev Person\n",
            'committerEmail' => "dev@example.com\n",
        ], self::body($h, 3));
        $this->assertContains('notice: Your code was committed.', $this->logger->messages);
    }

    public function testCommitWithNothingToCommit(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['dev' => ['developmentMode' => 'SFTP']]));
        $command = $this->prepare(new CommitCommand(), $h);

        $command->commit('my-site.dev', ['message' => 'm', 'force' => false]);

        $this->assertSame(self::LOOKUP, $h->sent());
        $this->assertContains('warning: There is no code to commit.', $this->logger->messages);
    }

    public function testCommitRequiresSftpMode(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new CommitCommand(), $h);

        // --force skips the diffstat check, so the connection mode check is what stops it.
        $command->commit('my-site.dev', ['message' => 'm', 'force' => true]);

        $this->assertSame(self::LOOKUP, $h->sent());
        $this->assertContains(
            'warning: You can only commit code in an environment that is set to sftp mode.',
            $this->logger->messages
        );
    }

    public function testCommitRejectsEvcsSiteUnlessForced(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([], ['upstream' => ['isEvcs' => true]]));
        $command = $this->prepare(new CommitCommand(), $h);

        $this->expectException(TerminusUnsupportedSiteException::class);
        $command->commit('my-site.dev', ['message' => 'm', 'force' => false]);
    }

    public function testForcedCommitWithEmptyDiffstat(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(['dev' => ['developmentMode' => 'SFTP']]),
            [self::finished()]
        ));
        $command = $this->prepare(new CommitCommand(), $h);
        $this->expectGitConfig();

        $command->commit('my-site.dev', ['message' => 'm', 'force' => true]);

        $this->assertSame('POST ' . self::SITE_PATH . '/environments/dev/commits', $h->sent()[3]);
    }

    // env:deploy

    private const DEPLOY_DEFAULTS = [
        'sync-content' => false,
        'note' => 'Deploy from Terminus',
        'cc' => false,
        'updatedb' => false,
    ];

    public function testDeployRejectsDevelopmentEnvironments(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new DeployCommand(), $h);

        $this->expectExceptionMessage('This command should only be used to deploy to test or live environments.');
        $command->deploy('my-site.dev', self::DEPLOY_DEFAULTS);
    }

    public function testDeployWithNothingToDeploy(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([
            'dev' => ['commitLog' => [self::commit('c2'), self::commit('c1')]],
            'test' => ['commitLog' => [self::commit('c2'), self::commit('c1')]],
        ]));
        $command = $this->prepare(new DeployCommand(), $h);

        $command->deploy('my-site.test', self::DEPLOY_DEFAULTS);

        $this->assertSame(self::LOOKUP, $h->sent());
        $this->assertContains('notice: There is nothing to deploy.', $this->logger->messages);
    }

    public function testDeployPostsDeploymentWithLegacyParams(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses([
                'test' => ['commitLog' => [self::commit('c2'), self::commit('c1')]],
                'live' => ['commitLog' => [self::commit('c1')]],
            ]),
            [self::finished('Deploy to "live"')]
        ));
        $command = $this->prepare(new DeployCommand(), $h);

        $command->deploy(
            'my-site.live',
            ['note' => 'Ship it', 'cc' => true, 'updatedb' => false] + self::DEPLOY_DEFAULTS
        );

        $this->assertSame('POST ' . self::SITE_PATH . '/environments/live/deployments', $h->sent()[3]);
        $this->assertSame([
            'siteId' => self::SITE_ID,
            'environment' => 'live',
            'updateDb' => false,
            'annotation' => 'Ship it',
            'clearCache' => true,
        ], self::body($h, 3));
        $this->assertContains('notice: Deploy to "live"', $this->logger->messages);
    }

    public function testDeployTestWithSyncContentClonesFromLive(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(['dev' => ['commitLog' => [self::commit('c2'), self::commit('c1')]]]),
            [self::finished()]
        ));
        $command = $this->prepare(new DeployCommand(), $h);

        $command->deploy('my-site.test', ['sync-content' => true] + self::DEPLOY_DEFAULTS);

        $body = self::body($h, 3);
        $this->assertSame(['fromEnvironment' => 'live'], $body['cloneFiles']);
        $this->assertSame(['fromEnvironment' => 'live'], $body['cloneDatabase']);
    }

    public function testDeploySyncContentNeedsInitializedLive(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([
            'dev' => ['commitLog' => [self::commit('c2'), self::commit('c1')]],
            'live' => ['isInitialized' => false],
        ]));
        $command = $this->prepare(new DeployCommand(), $h);

        $this->expectExceptionMessage(
            "my-site's live environment cannot be cloned because it has not been initialized."
        );
        $command->deploy('my-site.test', ['sync-content' => true] + self::DEPLOY_DEFAULTS);
    }

    public function testFirstDeployCreatesTheEnvironment(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(['test' => ['isInitialized' => false, 'commitLog' => null]]),
            [self::finished('Created environment "test"')]
        ));
        $command = $this->prepare(new DeployCommand(), $h);

        $command->deploy('my-site.test', self::DEPLOY_DEFAULTS);

        $this->assertSame('POST ' . self::SITE_PATH . '/environments', $h->sent()[3]);
        $this->assertSame([
            'siteId' => self::SITE_ID,
            'environment' => 'test',
            'annotation' => 'Deploy from Terminus',
            'cloneDatabaseFrom' => 'dev',
            'cloneFilesFrom' => 'dev',
        ], self::body($h, 3));
        $this->assertContains('notice: Created environment "test"', $this->logger->messages);
    }

    public function testDeployFailsWithoutACodeLog(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['dev' => ['commitLog' => null]]));
        $command = $this->prepare(new DeployCommand(), $h);

        $this->expectExceptionMessage('Could not read the code log of the dev environment.');
        $command->deploy('my-site.test', self::DEPLOY_DEFAULTS);
    }

    // env:clone-content

    private const CLONE_DEFAULTS = [
        'cc' => false,
        'db-only' => false,
        'files-only' => false,
        'updatedb' => false,
        'from-url' => '',
        'to-url' => '',
    ];

    public function testCloneContentRejectsDbOnlyWithFilesOnly(): void
    {
        $h = new ClientTestHelper([]);
        $command = $this->prepare(new CloneContentCommand(), $h);

        $this->expectExceptionMessage('You cannot specify both --db-only and --files-only');
        $command->cloneContent('my-site.live', 'dev', ['db-only' => true, 'files-only' => true] + self::CLONE_DEFAULTS);
    }

    public function testCloneContentSkipsSameEnvironment(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new CloneContentCommand(), $h);

        $command->cloneContent('my-site.dev', 'dev', self::CLONE_DEFAULTS);

        $this->assertSame(self::LOOKUP, $h->sent());
        $this->assertContains(
            'notice: The clone has been skipped because the source and target environments are the same.',
            $this->logger->messages
        );
    }

    public function testCloneContentNeedsInitializedTarget(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['test' => ['isInitialized' => false]]));
        $command = $this->prepare(new CloneContentCommand(), $h);

        $this->expectExceptionMessage(
            "my-site's test environment cannot be cloned into because it has not been initialized. "
            . 'Please run `env:deploy my-site.test` to initialize it.'
        );
        $command->cloneContent('my-site.dev', 'test', self::CLONE_DEFAULTS);
    }

    public function testCloneContentClonesFilesThenDatabase(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses(),
            [
                self::finished('Cloned files from "live" to "dev"'),
                self::finished('Cloned database from "live" to "dev"'),
            ]
        ));
        $command = $this->prepare(new CloneContentCommand(), $h);

        $command->cloneContent('my-site.live', 'dev', ['cc' => true, 'updatedb' => true] + self::CLONE_DEFAULTS);

        $this->assertSame(array_merge(self::LOOKUP, [
            'POST ' . self::SITE_PATH . '/environments/dev/files/clone',
            'POST ' . self::SITE_PATH . '/environments/dev/database/clone',
        ]), $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'dev', 'fromEnvironment' => 'live'],
            self::body($h, 3)
        );
        // Not WordPress: no URL search/replace.
        $this->assertSame([
            'siteId' => self::SITE_ID,
            'environment' => 'dev',
            'fromEnvironment' => 'live',
            'clearCache' => true,
            'updateDb' => true,
        ], self::body($h, 4));
        $this->assertSame([
            'notice: Cloning files from live environment to dev environment',
            'notice: Cloned files from "live" to "dev"',
            'notice: Cloning database from live environment to dev environment',
            'notice: Cloned database from "live" to "dev"',
        ], $this->logger->messages);
    }

    public function testCloneContentWordPressReplacesPlatformUrls(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses([], ['upstream' => ['framework' => 'WORDPRESS', 'isEvcs' => false]]),
            [self::finished()]
        ));
        $command = $this->prepare(new CloneContentCommand(), $h);

        $command->cloneContent('my-site.live', 'test', ['db-only' => true] + self::CLONE_DEFAULTS);

        $this->assertCount(4, $h->sent(), 'db-only clones only the database');
        $this->assertSame(
            ['fromUrl' => 'https://live-my-site.pantheonsite.io', 'toUrl' => 'https://test-my-site.pantheonsite.io'],
            self::body($h, 3)['wpReplaceSiteURL']
        );
    }

    public function testCloneContentWordPressUsesGivenUrls(): void
    {
        $h = new ClientTestHelper(array_merge(
            self::lookupResponses([], ['upstream' => ['framework' => 'WORDPRESS_NETWORK', 'isEvcs' => false]]),
            [self::finished()]
        ));
        $command = $this->prepare(new CloneContentCommand(), $h);

        $command->cloneContent(
            'my-site.live',
            'test',
            ['db-only' => true, 'from-url' => 'www.example.com', 'to-url' => 'test.example.com'] + self::CLONE_DEFAULTS
        );

        $this->assertSame(
            ['fromUrl' => 'www.example.com', 'toUrl' => 'test.example.com'],
            self::body($h, 3)['wpReplaceSiteURL']
        );
    }

    public function testCloneContentDeclinedDoesNothing(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new CloneContentCommand(), $h, false);

        $command->cloneContent('my-site.live', 'dev', self::CLONE_DEFAULTS);

        $this->assertSame(self::LOOKUP, $h->sent());
    }

    // env:wake

    /**
     * @param string|null $url The health check URL the command must request (every time), or null to not check.
     */
    private function mockWakeRequest(WakeCommand $command, array $results, ?string $url = null): void
    {
        $request = $this->createMock(Request::class);
        // Never the refreshing request(): a 401 from the site must not log in to the Pantheon API again.
        $request->expects($this->never())->method('request');
        $mocker = $request->expects($this->exactly(count($results)))->method('requestWithoutRefreshHandling');
        if ($url !== null) {
            $mocker->with($url);
        }
        $mocker->willReturnOnConsecutiveCalls(...$results);
        $command->setRequest($request);
    }

    private static function httpResult(int $status): RequestOperationResult
    {
        return new RequestOperationResult([
            'data' => 'OK',
            'headers' => [],
            'status_code' => $status,
            'status_code_reason' => '',
        ]);
    }

    public function testWakePingsPlatformDomain(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new WakeCommand(), $h);
        $this->mockWakeRequest(
            $command,
            [self::httpResult(200)],
            'https://dev-my-site.pantheonsite.io/pantheon_healthcheck'
        );

        $command->wake('my-site.dev', ['retry' => 3, 'delay' => 0]);

        $this->assertSame(self::LOOKUP, $h->sent());
        $this->assertContains('notice: OK >> dev-my-site.pantheonsite.io responded', $this->logger->messages);
    }

    public function testWakeUsesReadyCheckForNodejs(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([], ['upstream' => ['framework' => 'NODEJS']]));
        $command = $this->prepare(new WakeCommand(), $h);
        $this->mockWakeRequest(
            $command,
            [self::httpResult(200)],
            'https://dev-my-site.pantheonsite.io/pantheon-platform/readycheck'
        );

        $command->wake('my-site.dev', ['retry' => 3, 'delay' => 0]);
    }

    public function testWakeRetriesThenFails(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new WakeCommand(), $h);
        $this->mockWakeRequest($command, [self::httpResult(503), self::httpResult(503)]);

        $this->expectExceptionMessage('Failed to wake the site after 2 attempts.');
        $command->wake('my-site.dev', ['retry' => 2, 'delay' => 0]);
    }

    public function testWakeRetriesAfterAnError(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new WakeCommand(), $h);
        $request = $this->createMock(Request::class);
        $request->method('requestWithoutRefreshHandling')->willReturnCallback(function () {
            static $calls = 0;
            if ($calls++ === 0) {
                throw new \RuntimeException('connection refused');
            }
            return self::httpResult(200);
        });
        $command->setRequest($request);

        $command->wake('my-site.dev', ['retry' => 3, 'delay' => 0]);

        $this->assertContains('notice: OK >> dev-my-site.pantheonsite.io responded', $this->logger->messages);
    }
}
