<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Backup;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Backup\Automatic\DisableCommand;
use Pantheon\Terminus\Commands\Backup\Automatic\EnableCommand;
use Pantheon\Terminus\Commands\Backup\ListCommand;
use Pantheon\Terminus\Commands\Backup\RestoreCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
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

class BackupCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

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

    private static function lookupResponses(): array
    {
        return [
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
        ];
    }

    private static function download(string $folder, string $name, $size, int $timestamp, int $ttl = 2592000): array
    {
        return [
            'id' => 'dl-' . $name,
            'folder' => $folder,
            'name' => $name,
            'size' => (string) $size,
            'timestamp' => $timestamp,
            'ttl' => $ttl,
        ];
    }

    /**
     * Two backup sets as v1 returns them: a manual one (code+db+files) and an older automated one
     * (db+files, plus an unfinished code archive with size 0).
     */
    private static function backups(): array
    {
        return [
            [
                'id' => 'set-1',
                'date' => '1700000200',
                'type' => 'MANUAL',
                'code' => self::download('1700000200_backup', 'site_dev_code.tar.gz', 2097152, 1700000300),
                'database' => self::download('1700000200_backup', 'site_dev_database.sql.gz', 52429, 1700000250),
                'files' => self::download('1700000200_backup', 'site_dev_files.tar.gz', 1048576, 1700000400),
            ],
            [
                'id' => 'set-2',
                'date' => '1600000000',
                'type' => 'AUTOMATED',
                'code' => self::download('1600000000_automated', 'old_code.tar.gz', 0, 1600000050),
                'database' => self::download('1600000000_automated', 'old_database.sql.gz', 3145728, 1600000100, 691200),
                'files' => null,
            ],
        ];
    }

    public function testListFlattensSetsInCatalogOrder(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, self::backups()),
        ]));
        $command = $this->prepare(new ListCommand(), $h);

        $table = $command->listBackups('my-site.dev', ['element' => 'all']);

        $this->assertInstanceOf(RowsOfFields::class, $table);
        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/environments',
            'GET /v1/sites/' . self::SITE_ID . '/environments/dev/backups',
        ], $h->sent());
        $this->assertSame([
            '1700000200_backup_files' => [
                'file' => 'site_dev_files.tar.gz',
                'size' => '1.0MB',
                'date' => 1700000400,
                'expiry' => 1700000400 + 2592000,
                'initiator' => 'manual',
                'url' => null,
                'type' => 'files',
            ],
            '1700000200_backup_database' => [
                'file' => 'site_dev_database.sql.gz',
                'size' => '0.1MB',
                'date' => 1700000250,
                'expiry' => 1700000250 + 2592000,
                'initiator' => 'manual',
                'url' => null,
                'type' => 'database',
            ],
            '1700000200_backup_code' => [
                'file' => 'site_dev_code.tar.gz',
                'size' => '2.0MB',
                'date' => 1700000300,
                'expiry' => 1700000300 + 2592000,
                'initiator' => 'manual',
                'url' => null,
                'type' => 'code',
            ],
            '1600000000_automated_database' => [
                'file' => 'old_database.sql.gz',
                'size' => '3.0MB',
                'date' => 1600000100,
                'expiry' => 1600000100 + 691200,
                'initiator' => 'automated',
                'url' => null,
                'type' => 'database',
            ],
        ], $table->getArrayCopy());
    }

    public function testListFiltersByElementAlias(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, self::backups()),
        ]));
        $command = $this->prepare(new ListCommand(), $h);

        $table = $command->listBackups('my-site.dev', ['element' => 'db']);

        // Keyed by the 4.x catalog key, so --format=json prints an object, as 4.x did.
        $this->assertSame(
            ['1700000200_backup_database', '1600000000_automated_database'],
            array_keys($table->getArrayCopy())
        );
        $this->assertSame(
            ['site_dev_database.sql.gz', 'old_database.sql.gz'],
            array_column($table->getArrayCopy(), 'file')
        );
    }

    public function testListWarnsWhenEmpty(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, []),
        ]));
        $command = $this->prepare(new ListCommand(), $h);

        $table = $command->listBackups('my-site.dev', ['element' => 'all']);

        $this->assertSame([], $table->getArrayCopy());
        $this->assertContains('You have no backups.', $this->logger->notices);
    }

    public function testRestoreAllRestoresNewestOfEachElement(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, self::backups()),
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
        ]));
        $command = $this->prepare(new RestoreCommand(), $h);

        $command->restoreBackup('my-site.dev', ['file' => null, 'element' => 'all']);

        $restore = 'POST /v1/sites/' . self::SITE_ID . '/backups/restore';
        $this->assertSame([$restore, $restore, $restore], array_slice($h->sent(), 3));
        $bodies = array_map(
            fn ($entry) => json_decode((string) $entry['request']->getBody(), true),
            array_slice($h->history, 3)
        );
        $this->assertSame([
            [
                'siteId' => self::SITE_ID,
                'environment' => 'dev',
                'type' => 'RESTORE_CODE_BACKUP',
                'key' => self::SITE_ID . '/dev/1700000200_backup/site_dev_code.tar.gz',
            ],
            [
                'siteId' => self::SITE_ID,
                'environment' => 'dev',
                'type' => 'RESTORE_FILES_BACKUP',
                'key' => self::SITE_ID . '/dev/1700000200_backup/site_dev_files.tar.gz',
            ],
            [
                'siteId' => self::SITE_ID,
                'environment' => 'dev',
                'type' => 'RESTORE_DATABASE_BACKUP',
                'key' => self::SITE_ID . '/dev/1700000200_backup/site_dev_database.sql.gz',
            ],
        ], $bodies);
        $this->assertContains('Restored the code backup to dev.', $this->logger->notices);
        $this->assertContains('Restored the database backup to dev.', $this->logger->notices);
    }

    public function testRestoreByFileRestoresThatFileOnly(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, self::backups()),
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
        ]));
        $command = $this->prepare(new RestoreCommand(), $h);

        $command->restoreBackup('my-site.dev', ['file' => 'old_database.sql.gz', 'element' => 'all']);

        $this->assertCount(4, $h->history);
        $this->assertSame(
            [
                'siteId' => self::SITE_ID,
                'environment' => 'dev',
                'type' => 'RESTORE_DATABASE_BACKUP',
                'key' => self::SITE_ID . '/dev/1600000000_automated/old_database.sql.gz',
            ],
            json_decode((string) $h->history[3]['request']->getBody(), true)
        );
    }

    public function testRestoreRejectsFileWithElement(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new RestoreCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('You cannot specify a file and an element at the same time.');
        $command->restoreBackup('my-site.dev', ['file' => 'x.tar.gz', 'element' => 'db']);
    }

    public function testRestoreRejectsUnknownElement(): void
    {
        $h = new ClientTestHelper(self::lookupResponses());
        $command = $this->prepare(new RestoreCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Element should be one of the following items: code, files, database, db, all');
        $command->restoreBackup('my-site.dev', ['file' => null, 'element' => 'nope']);
    }

    public function testRestoreFailsWhenNoBackups(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, []),
        ]));
        $command = $this->prepare(new RestoreCommand(), $h);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('No backups available. Create one with `terminus backup:create my-site.dev`');
        $command->restoreBackup('my-site.dev', ['file' => null, 'element' => 'all']);
    }

    public function testRestoreStopsWithoutConfirmation(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, self::backups()),
        ]));
        $command = $this->prepare(new RestoreCommand(), $h, false);

        $command->restoreBackup('my-site.dev', ['file' => null, 'element' => 'files']);

        $this->assertCount(3, $h->history, 'no restore is sent when the user declines');
    }

    public function testRestoreMapsQueuedMessageToGenericError(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, self::backups()),
            ClientTestHelper::json(200, [
                'id' => WorkflowWaiterTest::WID,
                'status' => WorkflowWaiterTest::status('FINISHED', 'FAILED', [
                    'reason' => ['Successfully queued restore_site'],
                ]),
            ]),
        ]));
        $command = $this->prepare(new RestoreCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('There was an error while restoring your backup.');
        $command->restoreBackup('my-site.dev', ['file' => null, 'element' => 'code']);
    }

    public function testAutomaticEnablePutsScheduleAndWaits(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
        ]));
        $command = $this->prepare(new EnableCommand(), $h);

        $command->enableSchedule('my-site.dev', ['day' => 'Tuesday', 'keep-for' => 10]);

        $this->assertSame(
            'PUT /v1/sites/' . self::SITE_ID . '/environments/dev/backup-schedule',
            $h->sent()[2]
        );
        $body = json_decode((string) $h->history[2]['request']->getBody(), true);
        $this->assertSame(self::SITE_ID, $body['siteId']);
        $this->assertSame('dev', $body['environment']);
        $this->assertSame(EnableCommand::DAYS, array_column($body['schedule'], 'day'));
        $this->assertSame(
            [691200, 691200, 864000, 691200, 691200, 691200, 691200],
            array_column($body['schedule'], 'ttl'),
            'Tuesday keeps the weekly backup for --keep-for days; the rest keep dailies for 8 days'
        );
        foreach (array_column($body['schedule'], 'hour') as $hour) {
            $this->assertIsInt($hour);
            $this->assertGreaterThanOrEqual(0, $hour);
            $this->assertLessThanOrEqual(23, $hour);
        }
        $this->assertContains('Backup schedule successfully set.', $this->logger->notices);
    }

    public function testAutomaticEnableDefaultsToOneWeeklyDayOf32Days(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
        ]));
        $command = $this->prepare(new EnableCommand(), $h);

        $command->enableSchedule('my-site.dev', ['day' => null, 'keep-for' => null]);

        $ttls = array_column(json_decode((string) $h->history[2]['request']->getBody(), true)['schedule'], 'ttl');
        $this->assertSame([2764800], array_values(array_filter($ttls, fn ($ttl) => $ttl !== 691200)));
    }

    public function testAutomaticEnableFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'FAILED')),
        ]));
        $command = $this->prepare(new EnableCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('failed (result: FAILED');
        $command->enableSchedule('my-site.dev', ['day' => null, 'keep-for' => null]);
    }

    public function testAutomaticDisableDeletesSchedule(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, 'OK'),
        ]));
        $command = $this->prepare(new DisableCommand(), $h);

        $command->disableSchedule('my-site.dev');

        $this->assertSame(
            ['DELETE /v1/sites/' . self::SITE_ID . '/environments/dev/backup-schedule'],
            array_slice($h->sent(), 2)
        );
        $this->assertContains('Backup schedule successfully canceled.', $this->logger->notices);
    }
}
