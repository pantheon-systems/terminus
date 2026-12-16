<?php

namespace Pantheon\Terminus\Tests\Unit\Commands;

use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Redis\DisableCommand as RedisDisableCommand;
use Pantheon\Terminus\Commands\Redis\EnableCommand as RedisEnableCommand;
use Pantheon\Terminus\Commands\Search\DisableCommand as SearchDisableCommand;
use Pantheon\Terminus\Commands\Search\EnableCommand as SearchEnableCommand;
use Pantheon\Terminus\Commands\Solr\DisableCommand as SolrDisableCommand;
use Pantheon\Terminus\Commands\Solr\EnableCommand as SolrEnableCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * redis:*, solr:* and search:* (PUT /sites/{siteId}/addons/{addonType}).
 */
class SiteAddonCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private const DOCS_NOTICE = 'Read the documentation to complete the Elasticsearch configuration for your site: '
        . 'https://docs.pantheon.io/pantheon-search';

    private AbstractLogger $logger;

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     */
    private function prepare($command, ClientTestHelper $h)
    {
        $this->logger = new class extends AbstractLogger {
            /** @var string[] "level: message" */
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    $replace['{' . $k . '}'] = (string) $v;
                }
                $this->lines[] = $level . ': ' . strtr((string) $message, $replace);
            }
        };
        $command->setConfig(new TerminusConfig(['workflow_polling_delay_ms' => 1000]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function byName(): Response
    {
        return new Response(200, [], json_encode(self::SITE_ID));
    }

    private static function site(?string $framework): Response
    {
        return ClientTestHelper::json(200, [
            'id' => self::SITE_ID,
            'machineName' => 'my-site',
            'upstream' => ['id' => 'upstream-1', 'framework' => $framework],
        ]);
    }

    /**
     * An already-finished workflow payload, so the waiter does not poll.
     */
    private static function finished(string $result = 'SUCCEEDED'): Response
    {
        return ClientTestHelper::json(200, [
            'id' => WorkflowWaiterTest::WID,
            'status' => WorkflowWaiterTest::status('FINISHED', $result, [
                'description' => 'Enable add-on',
                'activeDescription' => 'Enabled add-on',
            ]),
        ]);
    }

    private static function put(string $addonType, bool $enable): string
    {
        return sprintf(
            'PUT /v1/sites/%s/addons/%s?enable=%s',
            self::SITE_ID,
            $addonType,
            $enable ? 'true' : 'false'
        );
    }

    public function testRedisEnable(): void
    {
        $h = new ClientTestHelper([self::byName(), self::finished()]);
        $command = $this->prepare(new RedisEnableCommand(), $h);

        $command->enable('my-site');

        $this->assertSame(['GET /v1/sites/by-name/my-site', self::put('CACHESERVER', true)], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'enable' => true, 'addonType' => 'CACHESERVER'],
            json_decode((string) $h->history[1]['request']->getBody(), true)
        );
        $this->assertSame(['notice: Enabled add-on'], $this->logger->lines);
    }

    public function testRedisDisableWithUuidSkipsLookup(): void
    {
        $h = new ClientTestHelper([self::finished()]);
        $command = $this->prepare(new RedisDisableCommand(), $h);

        $command->disable(self::SITE_ID);

        $this->assertSame([self::put('CACHESERVER', false)], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'enable' => false, 'addonType' => 'CACHESERVER'],
            json_decode((string) $h->history[0]['request']->getBody(), true)
        );
    }

    public function testRedisEnableFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper([self::byName(), self::finished('FAILED')]);
        $command = $this->prepare(new RedisEnableCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Enable add-on failed (result: FAILED');
        $command->enable('my-site');
    }

    public function testUnknownSite(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(403, ['code' => 'UNAUTHORIZED', 'message' => 'not authorized']),
        ]);
        $command = $this->prepare(new RedisEnableCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Could not locate a site your user may access identified by nope');
        $command->enable('nope');
    }

    public function testSolrEnableWarnsAndEnablesIndexServer(): void
    {
        $h = new ClientTestHelper([self::byName(), self::finished()]);
        $command = $this->prepare(new SolrEnableCommand(), $h);

        $command->enable('my-site');

        $this->assertSame(self::put('INDEXSERVER', true), $h->sent()[1]);
        $this->assertStringStartsWith('warning: The "solr:enable" command is deprecated.', $this->logger->lines[0]);
        $this->assertSame('notice: Enabled add-on', $this->logger->lines[1]);
    }

    public function testSolrDisableWarnsAndDisablesIndexServer(): void
    {
        $h = new ClientTestHelper([self::byName(), self::finished()]);
        $command = $this->prepare(new SolrDisableCommand(), $h);

        $command->disable('my-site');

        $this->assertSame(self::put('INDEXSERVER', false), $h->sent()[1]);
        $this->assertStringStartsWith('warning: The "solr:disable" command is deprecated.', $this->logger->lines[0]);
    }

    public function testSearchEnableDefaultsToElasticsearchOnWordpress(): void
    {
        $h = new ClientTestHelper([self::byName(), self::site('WORDPRESS'), self::finished()]);
        $command = $this->prepare(new SearchEnableCommand(), $h);

        $command->enable('my-site', ['flavor' => null]);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID,
            self::put('ELASTICSEARCH', true),
        ], $h->sent());
        $this->assertSame([
            'notice: Enabling Elasticsearch for my-site...',
            'notice: Enabled add-on',
            'notice: ' . self::DOCS_NOTICE,
        ], $this->logger->lines);
    }

    public function testSearchEnableDefaultsToSolrOnDrupal(): void
    {
        $h = new ClientTestHelper([self::byName(), self::site('DRUPAL8'), self::finished()]);
        $command = $this->prepare(new SearchEnableCommand(), $h);

        $command->enable('my-site', ['flavor' => null]);

        $this->assertSame(self::put('INDEXSERVER', true), $h->sent()[2]);
        $this->assertSame(
            ['notice: Enabling Solr for my-site...', 'notice: Enabled add-on'],
            $this->logger->lines
        );
    }

    public function testSearchEnableRejectsElasticsearchOnDrupal(): void
    {
        $h = new ClientTestHelper([self::byName(), self::site('DRUPAL')]);
        $command = $this->prepare(new SearchEnableCommand(), $h);

        try {
            $command->enable('my-site', ['flavor' => 'Elasticsearch']);
            $this->fail('Expected a TerminusException');
        } catch (TerminusException $e) {
            $this->assertSame(
                'Elasticsearch is not supported for Drupal sites. Please use Solr instead.',
                $e->getMessage()
            );
        }
        $this->assertCount(2, $h->sent(), 'no add-on call is made');
    }

    public function testSearchEnableRejectsUnknownFlavor(): void
    {
        $h = new ClientTestHelper([self::byName(), self::site('WORDPRESS')]);
        $command = $this->prepare(new SearchEnableCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Invalid flavor "bogus"');
        $command->enable('my-site', ['flavor' => 'bogus']);
    }

    public function testSearchDisableDefaultsToElasticsearchOnWordpressNetwork(): void
    {
        $h = new ClientTestHelper([self::byName(), self::site('WORDPRESS_NETWORK'), self::finished()]);
        $command = $this->prepare(new SearchDisableCommand(), $h);

        $command->disable('my-site', ['flavor' => null]);

        $this->assertSame(self::put('ELASTICSEARCH', false), $h->sent()[2]);
        $this->assertSame(
            ['notice: Disabling Elasticsearch for my-site...', 'notice: Enabled add-on'],
            $this->logger->lines
        );
    }

    public function testSearchDisableHonoursFlavorAndDefaultsToSolrWithoutFramework(): void
    {
        $h = new ClientTestHelper([
            self::byName(),
            self::site('WORDPRESS'),
            self::finished(),
            self::byName(),
            self::site(null),
            self::finished(),
        ]);
        $command = $this->prepare(new SearchDisableCommand(), $h);

        $command->disable('my-site', ['flavor' => 'solr']);
        $command->disable('my-site', ['flavor' => null]);

        $this->assertSame(self::put('INDEXSERVER', false), $h->sent()[2]);
        $this->assertSame(self::put('INDEXSERVER', false), $h->sent()[5]);
    }
}
