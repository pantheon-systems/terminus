<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Remote;

use GuzzleHttp\Psr7\Response;
use League\Container\Container;
use Pantheon\Terminus\Commands\Remote\DrushCommand;
use Pantheon\Terminus\Commands\Remote\SSHBaseCommand;
use Pantheon\Terminus\Commands\Remote\WPCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Exceptions\TerminusProcessException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * remote:drush and remote:wp resolve the site and environment on the Public API v1, then run the
 * command over SSH. test_mode diverts the SSH call, so these tests check the lookups and the
 * connection string without connecting anywhere.
 */
class RemoteCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private AbstractLogger $logger;

    private function prepare(SSHBaseCommand $command, ClientTestHelper $h, array $config = []): SSHBaseCommand
    {
        $this->logger = new class extends AbstractLogger {
            /** @var array<int, array{string, string}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    $replace['{' . $k . '}'] = (string) $v;
                }
                $this->records[] = [(string) $level, strtr((string) $message, $replace)];
            }

            public function messages(string $level): array
            {
                return array_values(array_map(
                    fn ($r) => $r[1],
                    array_filter($this->records, fn ($r) => $r[0] === $level)
                ));
            }
        };
        $command->setConfig(new TerminusConfig($config + ['ssh_command' => 'ssh', 'test_mode' => true]));
        $command->setLogger($this->logger);
        $command->setContainer(new Container());
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function site(array $overrides = []): array
    {
        return $overrides + [
            'id' => self::SITE_ID,
            'machineName' => 'my-site',
            'upstream' => ['id' => 'u1', 'framework' => 'DRUPAL8'],
        ];
    }

    private static function lookupResponses(array $site = [], array $envOverrides = []): array
    {
        return [
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::site($site)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments($envOverrides)),
        ];
    }

    private function shellCommand(): string
    {
        foreach ($this->logger->messages('debug') as $message) {
            if (strpos($message, 'shell command: ') === 0) {
                return substr($message, strlen('shell command: '));
            }
        }
        $this->fail('No shell command was logged.');
    }

    public function testDrushResolvesOnV1AndBuildsTheSameSshCommand(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([], ['dev' => ['developmentMode' => 'SFTP']]));
        $command = $this->prepare(new DrushCommand(), $h);

        $command->drushCommand('my-site.dev', ['status'], ['progress' => false, 'retry' => 0]);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID,
            'GET /v1/sites/' . self::SITE_ID . '/environments',
        ], $h->sent());
        $this->assertStringStartsWith(
            sprintf(
                'ssh -T dev.%1$s@appserver.dev.%1$s.drush.in -p 2222 '
                . '-o "StrictHostKeyChecking=no" -o "AddressFamily inet" -o SetEnv="TRACE_ID=',
                self::SITE_ID
            ),
            $this->shellCommand()
        );
        $this->assertStringEndsWith(" drush status'", $this->shellCommand());
        $this->assertContains(
            'Command: my-site.dev -- drush status [Exit: 0] (Attempt 1/1)',
            $this->logger->messages('notice')
        );
        $this->assertSame([], $this->logger->messages('warning'));
    }

    public function testWpUsesWpBinary(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([], ['live' => ['developmentMode' => 'GIT']]));
        $command = $this->prepare(new WPCommand(), $h);

        $command->wpCommand('my-site.live', ['plugin', 'list'], ['progress' => false, 'retry' => 0]);

        $this->assertStringContainsString(
            sprintf('live.%1$s@appserver.live.%1$s.drush.in', self::SITE_ID),
            $this->shellCommand()
        );
        $this->assertContains(
            'Command: my-site.live -- wp plugin [Exit: 0] (Attempt 1/1)',
            $this->logger->messages('notice')
        );
        // No Git mode warning outside dev/multidev.
        $this->assertSame([], $this->logger->messages('warning'));
    }

    public function testSiteUuidIsUsedAsIsAndNameComesFromSite(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::site()),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
        ]);
        $command = $this->prepare(new DrushCommand(), $h);

        $command->drushCommand(strtoupper(self::SITE_ID) . '.test', ['cr'], ['progress' => false, 'retry' => 0]);

        $this->assertSame([
            'GET /v1/sites/' . self::SITE_ID,
            'GET /v1/sites/' . self::SITE_ID . '/environments',
        ], $h->sent());
        $this->assertContains(
            'Command: my-site.test -- drush cr [Exit: 0] (Attempt 1/1)',
            $this->logger->messages('notice')
        );
    }

    public function testGitModeWarningOnDevelopmentEnvironments(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([], ['dev' => ['developmentMode' => 'GIT']]));
        $command = $this->prepare(new DrushCommand(), $h);

        $command->drushCommand('my-site.dev', ['cr'], ['progress' => false, 'retry' => 0]);

        $this->assertCount(1, $this->logger->messages('warning'));
        $this->assertStringContainsString('read-only Git mode', $this->logger->messages('warning')[0]);
    }

    public function testGitModeWarningCanBeHidden(): void
    {
        $h = new ClientTestHelper(self::lookupResponses([], ['dev' => ['developmentMode' => 'GIT']]));
        $command = $this->prepare(new DrushCommand(), $h, ['hide_git_mode_warning' => true]);

        $command->drushCommand('my-site.dev', ['cr'], ['progress' => false, 'retry' => 0]);

        $this->assertSame([], $this->logger->messages('warning'));
    }

    public function testNodejsSitesAreRefused(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['upstream' => ['id' => 'u2', 'framework' => 'NODEJS']]));
        $command = $this->prepare(new DrushCommand(), $h);

        try {
            $command->drushCommand('my-site.dev', ['cr'], ['progress' => false, 'retry' => 0]);
            $this->fail('Expected the Node.js site to be refused.');
        } catch (TerminusProcessException $e) {
            $this->assertSame('This command is not supported for Node.js sites.', $e->getMessage());
        }
        $this->assertNotContains('shell command', array_map(
            fn ($m) => substr($m, 0, 13),
            $this->logger->messages('debug')
        ));
    }

    public function testSiteWithoutUpstreamIsNotTreatedAsNodejs(): void
    {
        $h = new ClientTestHelper(self::lookupResponses(['upstream' => null]));
        $command = $this->prepare(new DrushCommand(), $h);

        $command->drushCommand('my-site.dev', ['cr'], ['progress' => false, 'retry' => 0]);

        $this->assertNotEmpty($this->shellCommand());
    }

    public function testSshHostConfigOverridesHost(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new DrushCommand(), $h, ['ssh_host' => 'ssh.example.test']);

        $command->drushCommand('my-site.dev', ['cr'], ['progress' => false, 'retry' => 0]);

        $this->assertStringStartsWith(
            sprintf('ssh -T appserver.dev.%s@ssh.example.test -p 2222 ', self::SITE_ID),
            $this->shellCommand()
        );
    }

    public function testUnknownEnvironment(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new DrushCommand(), $h);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find an environment identified by nope.');
        $command->drushCommand('my-site.nope', ['cr'], ['progress' => false, 'retry' => 0]);
    }

    public function testRequiresEnvironmentBeforeAnyCall(): void
    {
        $h = new ClientTestHelper([]);
        $command = $this->prepare(new DrushCommand(), $h);

        try {
            $command->drushCommand('my-site', ['cr'], ['progress' => false, 'retry' => 0]);
            $this->fail('Expected a missing environment to be rejected.');
        } catch (TerminusException $e) {
            $this->assertStringContainsString('<site_name>.<environment>', $e->getMessage());
        }
        $this->assertSame([], $h->sent());
    }
}
