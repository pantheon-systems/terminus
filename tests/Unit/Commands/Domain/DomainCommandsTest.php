<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Domain;

use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Domain\AddCommand;
use Pantheon\Terminus\Commands\Domain\Primary\RemoveCommand as PrimaryRemoveCommand;
use Pantheon\Terminus\Commands\Domain\RemoveCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusProcessException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class DomainCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private AbstractLogger $logger;

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     */
    private function prepare($command, ClientTestHelper $h)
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
        return $command;
    }

    private static function lookupResponses(): array
    {
        return [
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
        ];
    }

    public function testAddPostsDomain(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, [
                'siteId' => self::SITE_ID,
                'environment' => 'live',
                'domain' => 'www.example.com',
                'ownershipStatus' => 'NOT_REQUIRED',
            ]),
        ]));
        $command = $this->prepare(new AddCommand(), $h);

        $command->add('my-site.live', 'www.example.com');

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/environments',
            'POST /v1/sites/' . self::SITE_ID . '/environments/live/domains',
        ], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'live', 'domain' => 'www.example.com'],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains('Added www.example.com to my-site.live', $this->logger->notices);
    }

    public function testAddReportsApiError(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(400, ['errors' => [['message' => 'domain already exists']]]),
        ]));
        $command = $this->prepare(new AddCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Error trying to add www.example.com to my-site.live:');
        $command->add('my-site.live', 'www.example.com');
    }

    public function testRemoveDeletesDomain(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, [
                'siteId' => self::SITE_ID,
                'environment' => 'live',
                'domain' => 'www.example.com',
                'message' => 'Domain deleted',
            ]),
        ]));
        $command = $this->prepare(new RemoveCommand(), $h);

        $command->remove('my-site.live', 'www.example.com');

        $this->assertSame(
            'DELETE /v1/sites/' . self::SITE_ID . '/environments/live/domains/www.example.com',
            $h->sent()[2]
        );
        $this->assertSame('', (string) $h->history[2]['request']->getBody());
        $this->assertContains('Removed www.example.com from my-site.live', $this->logger->notices);
    }

    public function testRemoveReportsApiError(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(404, ['errors' => [['message' => 'domain not found']]]),
        ]));
        $command = $this->prepare(new RemoveCommand(), $h);

        $this->expectException(TerminusProcessException::class);
        $this->expectExceptionMessage('Domain remove failed. my-site.live => nope.example.com:');
        $command->remove('my-site.live', 'nope.example.com');
    }

    public function testPrimaryRemoveSendsEmptyPrimaryDomainAndWaits(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED')),
        ]));
        $command = $this->prepare(new PrimaryRemoveCommand(), $h);

        $command->remove('my-site.live');

        $this->assertSame(
            'PUT /v1/sites/' . self::SITE_ID . '/environments/live/primary-domain',
            $h->sent()[2]
        );
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'environment' => 'live', 'primaryDomain' => ''],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains('Primary domain has been removed from my-site.live', $this->logger->notices);
    }

    public function testPrimaryRemoveFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper(array_merge(self::lookupResponses(), [
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'FAILED')),
        ]));
        $command = $this->prepare(new PrimaryRemoveCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('failed (result: FAILED');
        $command->remove('my-site.live');
    }
}
