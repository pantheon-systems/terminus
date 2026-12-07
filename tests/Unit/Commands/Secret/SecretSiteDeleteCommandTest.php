<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Secret;

use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Secret\Site\DeleteCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class SecretSiteDeleteCommandTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private AbstractLogger $logger;

    private function prepare(ClientTestHelper $h): DeleteCommand
    {
        $this->logger = new class extends AbstractLogger {
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = $level . ': ' . $message;
            }
        };
        $command = new DeleteCommand();
        $command->setConfig(new TerminusConfig());
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    public function testDeletesSiteSecretByName(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, ['name' => 'API_KEY']),
        ]);
        $command = $this->prepare($h);

        $command->deleteSecret('my-site', 'API_KEY');

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'DELETE /v1/sites/' . self::SITE_ID . '/secrets/API_KEY',
        ], $h->sent());
        $this->assertSame(['notice: Secret successfully deleted.'], $this->logger->messages);
    }

    public function testDeletesSiteSecretBySiteUuidWithoutLookup(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, ['name' => 'API_KEY'])]);
        $command = $this->prepare($h);

        $command->deleteSecret(self::SITE_ID, 'API_KEY');

        $this->assertSame(['DELETE /v1/sites/' . self::SITE_ID . '/secrets/API_KEY'], $h->sent());
    }

    public function testDeletesEnvironmentOverride(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, ['name' => 'API_KEY']),
        ]);
        $command = $this->prepare($h);

        $command->deleteSecret('my-site.test', 'API_KEY');

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'DELETE /v1/secrets/API_KEY/overrides/test?siteId=' . self::SITE_ID,
        ], $h->sent());
        $this->assertSame(
            ['notice: Secret environment override deleted if it existed.'],
            $this->logger->messages
        );
    }

    public function testErrorIsLoggedAndThrown(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(400, ['errors' => [['message' => 'secret not found']]]),
        ]);
        $command = $this->prepare($h);

        try {
            $command->deleteSecret(self::SITE_ID, 'MISSING');
            $this->fail('Expected a PublicApiException');
        } catch (PublicApiException $e) {
            $this->assertStringContainsString('secret not found', $e->getMessage());
        }
        $this->assertSame(
            ['error: An error happened when trying to delete the secret.'],
            $this->logger->messages
        );
    }
}
