<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Import;

use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Import\CompleteCommand;
use Pantheon\Terminus\Commands\Import\DatabaseCommand;
use Pantheon\Terminus\Commands\Import\FilesCommand;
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
use Symfony\Component\Console\Output\NullOutput;

class ImportCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private const URL = 'https://example.com/archive.tar.gz';

    private AbstractLogger $logger;

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     */
    private function prepare($command, ClientTestHelper $h, bool $yes = true)
    {
        $this->logger = new class extends AbstractLogger {
            public array $notices = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    $replace['{' . $k . '}'] = (string) $v;
                }
                $this->notices[] = strtr((string) $message, $replace);
            }
        };
        $command->setConfig(new TerminusConfig(['workflow_polling_delay_ms' => 1000]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        $input = new ArrayInput($yes ? ['--yes' => true] : [], new InputDefinition([new InputOption('yes', 'y')]));
        $input->setInteractive(false);
        $command->setInput($input);
        $command->setOutput(new NullOutput());
        return $command;
    }

    private static function finished(string $result = 'SUCCEEDED'): Response
    {
        return ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', $result));
    }

    public function testDatabaseChecksFrozenThenImportsByUrl(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site', 'isFrozen' => false]),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
            self::finished(),
        ]);
        $command = $this->prepare(new DatabaseCommand(), $h);

        $command->import('my-site.dev', self::URL);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID,
            'GET /v1/sites/' . self::SITE_ID . '/environments',
            'POST /v1/sites/' . self::SITE_ID . '/environments/dev/imports/by-url',
        ], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'dev', 'type' => 'DATABASE', 'url' => self::URL],
            json_decode((string) $h->history[3]['request']->getBody(), true)
        );
        $this->assertContains('Imported database to my-site.dev.', $this->logger->notices);
    }

    public function testDatabaseRefusesFrozenSite(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site', 'isFrozen' => true]),
        ]);
        $command = $this->prepare(new DatabaseCommand(), $h);

        try {
            $command->import('my-site.dev', self::URL);
            $this->fail('A frozen site must be refused.');
        } catch (TerminusException $e) {
            $this->assertStringStartsWith('This site is frozen.', $e->getMessage());
        }
        $this->assertCount(2, $h->history, 'nothing is imported into a frozen site');
    }

    public function testDatabaseStopsWithoutConfirmation(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site', 'isFrozen' => false]),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
        ]);
        $command = $this->prepare(new DatabaseCommand(), $h, false);

        $command->import('my-site.dev', self::URL);

        $this->assertCount(3, $h->history);
    }

    public function testFilesImportsByUrlWithoutFrozenCheck(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
            self::finished(),
        ]);
        $command = $this->prepare(new FilesCommand(), $h);

        $command->import('my-site.test', self::URL);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/environments',
            'POST /v1/sites/' . self::SITE_ID . '/environments/test/imports/by-url',
        ], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'test', 'type' => 'FILES', 'url' => self::URL],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains('Imported files to my-site.test.', $this->logger->notices);
    }

    public function testFilesFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
            self::finished('FAILED'),
        ]);
        $command = $this->prepare(new FilesCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('failed (result: FAILED');
        $command->import('my-site.dev', self::URL);
    }

    public function testCompletePostsMigrationComplete(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            self::finished(),
        ]);
        $command = $this->prepare(new CompleteCommand(), $h);

        $command->complete('my-site');

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'POST /v1/sites/' . self::SITE_ID . '/migration/complete',
        ], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID],
            json_decode((string) $h->history[1]['request']->getBody(), true)
        );
        $this->assertContains('The import of my-site has been marked as complete.', $this->logger->notices);
    }

    public function testCompleteByUuidUsesMachineName(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site']),
            self::finished(),
        ]);
        $command = $this->prepare(new CompleteCommand(), $h);

        $command->complete(self::SITE_ID);

        $this->assertSame('GET /v1/sites/' . self::SITE_ID, $h->sent()[0]);
        $this->assertContains('The import of my-site has been marked as complete.', $this->logger->notices);
    }
}
