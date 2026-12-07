<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Workflow;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Commands\Workflow\Info\StatusCommand;
use Pantheon\Terminus\Commands\Workflow\ListCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class WorkflowCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private AbstractLogger $logger;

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
        $command->setConfig(new TerminusConfig(['date_format' => 'Y-m-d H:i:s']));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    /**
     * A v1 WorkflowStatus.
     */
    private static function status(string $id, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'siteId' => self::SITE_ID,
            'type' => 'CLEAR_CACHE',
            'description' => 'Clear cache for "dev"',
            'activeDescription' => 'Cleared caches for "dev"',
            'environment' => 'dev',
            'phase' => 'FINISHED',
            'result' => 'SUCCEEDED',
            'createdAt' => '2026-11-02T19:32:08Z',
            'finishedAt' => '2026-11-02T19:32:38Z',
            'userEmail' => 'dev@example.com',
            'hasMoreDetails' => false,
            'reason' => [],
        ];
    }

    private static function connection(array $statuses): array
    {
        return [
            'edges' => array_map(fn ($s) => ['cursor' => base64_encode($s['id']), 'node' => $s], $statuses),
            'pageInfo' => ['hasNextPage' => false, 'hasPreviousPage' => false],
        ];
    }

    private static function siteIdResponse(): Response
    {
        return new Response(200, [], json_encode(self::SITE_ID));
    }

    public function testListMapsV1StatusesTo4xRows(): void
    {
        $recent = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        $old = gmdate('Y-m-d\TH:i:s\Z', time() - 25 * 3600);
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::connection([
                self::status('w1'),
                self::status('w2', ['result' => 'FAILED', 'userEmail' => null]),
                self::status(
                    'w3',
                    ['phase' => 'STARTED', 'result' => 'ACTIVE', 'createdAt' => $recent, 'finishedAt' => null]
                ),
                self::status('w4', ['phase' => 'QUEUED', 'result' => null, 'createdAt' => $old, 'finishedAt' => null]),
                self::status('w5', ['result' => 'ABORTED']),
            ])),
        ]);
        $command = $this->prepare(new ListCommand(), $h);

        $table = $command->wfList('my-site', ['all' => false]);

        $this->assertInstanceOf(RowsOfFields::class, $table);
        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/workflows?first=100',
        ], $h->sent());
        $rows = $table->getArrayCopy();
        $this->assertSame(['w1', 'w2', 'w3', 'w4', 'w5'], array_keys($rows), 'rows are keyed by workflow ID');
        $this->assertSame([
            'id' => 'w1',
            'env' => 'dev',
            'workflow' => 'Clear cache for "dev"',
            'user' => 'dev@example.com',
            'status' => 'succeeded',
            'time' => '30s',
            'finished_at' => 1793647958,
            'started_at' => 1793647928,
        ], $rows['w1']);
        $this->assertSame('failed', $rows['w2']['status']);
        $this->assertSame('Pantheon', $rows['w2']['user']);
        $this->assertSame('running', $rows['w3']['status']);
        $this->assertNull($rows['w3']['finished_at']);
        $this->assertSame('stalled', $rows['w4']['status']);
        $this->assertSame('failed', $rows['w5']['status']);
    }

    public function testListAllWalksBackWithStartUntilNothingNew(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::connection([self::status('w1'), self::status('w2')])),
            // `start` is inclusive, so the next batch repeats w2.
            ClientTestHelper::json(200, self::connection([self::status('w2'), self::status('w3')])),
            ClientTestHelper::json(200, self::connection([self::status('w3')])),
        ]);
        $command = $this->prepare(new ListCommand(), $h);

        $rows = $command->wfList('my-site', ['all' => true])->getArrayCopy();

        $this->assertSame(['w1', 'w2', 'w3'], array_keys($rows));
        $base = 'GET /v1/sites/' . self::SITE_ID . '/workflows?first=200';
        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            $base,
            $base . '&start=w2',
            $base . '&start=w3',
        ], $h->sent());
    }

    public function testListWarnsWhenEmptyUsingTheSiteName(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site']),
            ClientTestHelper::json(200, self::connection([])),
        ]);
        $command = $this->prepare(new ListCommand(), $h);

        $this->assertSame([], $command->wfList(self::SITE_ID, ['all' => false])->getArrayCopy());
        $this->assertSame('GET /v1/sites/' . self::SITE_ID, $h->sent()[0]);
        $this->assertContains('warning: No workflows have been run on my-site.', $this->logger->messages);
    }

    public function testStatusById(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::status('w9')),
        ]);
        $command = $this->prepare(new StatusCommand(), $h);

        $list = $command->status('my-site', ['id' => 'w9']);

        $this->assertInstanceOf(PropertyList::class, $list);
        $this->assertSame('GET /v1/sites/' . self::SITE_ID . '/workflows/w9', $h->sent()[1]);
        $this->assertSame('w9', $list->getArrayCopy()['id']);
        $this->assertSame('succeeded', $list->getArrayCopy()['status']);
        $this->assertArrayNotHasKey('operations', $list->getArrayCopy());
        $this->assertSame([], array_filter($this->logger->messages, fn ($m) => strpos($m, 'Showing') !== false));
    }

    public function testStatusDefaultsToLatestWorkflow(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::connection([self::status('w1')])),
        ]);
        $command = $this->prepare(new StatusCommand(), $h);

        $list = $command->status('my-site', ['id' => null]);

        $this->assertSame('GET /v1/sites/' . self::SITE_ID . '/workflows?first=1', $h->sent()[1]);
        $this->assertSame('w1', $list->getArrayCopy()['id']);
        $this->assertContains('notice: Showing latest workflow on my-site.', $this->logger->messages);
    }

    public function testStatusUnknownIdIsNotFound(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(404, ['code' => 'NOT_FOUND', 'message' => 'workflow nope does not exist']),
        ]);
        $command = $this->prepare(new StatusCommand(), $h);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find a workflow identified by nope.');
        $command->status('my-site', ['id' => 'nope']);
    }

    public function testStatusWithNoWorkflowsFails(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::connection([])),
        ]);
        $command = $this->prepare(new StatusCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('No workflows have been run on my-site.');
        $command->status('my-site', ['id' => null]);
    }
}
