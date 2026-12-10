<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Dashboard;

use GuzzleHttp\Psr7\Response;
use League\Container\Container;
use Pantheon\Terminus\Commands\Dashboard\ViewCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\Models\User;
use Pantheon\Terminus\Session\Session;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use PHPUnit\Framework\TestCase;

class DashboardCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private const SITE_URL = 'https://dashboard.pantheon.io/site-redirect/' . self::SITE_ID . '/';

    private function prepare(ClientTestHelper $h, ?Container $container = null): ViewCommand
    {
        $config = new TerminusConfig(['dashboard_protocol' => 'https', 'dashboard_host' => 'dashboard.pantheon.io']);
        $user = new User((object) ['id' => 'user-1']);
        $user->setConfig($config);
        $session = $this->createMock(Session::class);
        $session->method('getUser')->willReturn($user);

        $command = new ViewCommand();
        $command->setConfig($config);
        $command->setSession($session);
        $command->setContainer($container ?? new Container());
        $command->setPublicApiClient($h->client);
        return $command;
    }

    public function testNoArgumentPrintsDashboardRootWithoutApiCalls(): void
    {
        $h = new ClientTestHelper([]);

        $this->assertSame('https://dashboard.pantheon.io/', $this->prepare($h)->view(null, ['print' => true]));
        $this->assertSame([], $h->sent());
    }

    public function testSiteNameUsesSiteRedirect(): void
    {
        $h = new ClientTestHelper([new Response(200, [], json_encode(self::SITE_ID))]);

        $this->assertSame(self::SITE_URL, $this->prepare($h)->view('my-site', ['print' => true]));
        $this->assertSame(['GET /v1/sites/by-name/my-site'], $h->sent());
    }

    public function testSiteUuidIsLookedUp(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site'])]);

        $this->assertSame(self::SITE_URL, $this->prepare($h)->view(strtoupper(self::SITE_ID), ['print' => true]));
        $this->assertSame(['GET /v1/sites/' . self::SITE_ID], $h->sent());
    }

    public function testUnknownSiteUuidFails(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(403, ['code' => 'UNAUTHORIZED', 'message' => 'nope'])]);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Could not locate a site your user may access identified by ' . self::SITE_ID);
        $this->prepare($h)->view(self::SITE_ID, ['print' => true]);
    }

    public function testSiteEnvAddsEnvironment(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
        ]);

        $this->assertSame(
            self::SITE_URL . 'environment/test/',
            $this->prepare($h)->view('my-site.test', ['print' => true])
        );
        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/environments',
        ], $h->sent());
    }

    public function testUnknownEnvironmentFails(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, SiteEnvResolverTest::environments()),
        ]);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find an environment identified by nope.');
        $this->prepare($h)->view('my-site.nope', ['print' => true]);
    }

    public function testWithoutPrintOpensBrowser(): void
    {
        $h = new ClientTestHelper([new Response(200, [], json_encode(self::SITE_ID))]);
        $helper = $this->createMock(LocalMachineHelper::class);
        $helper->expects($this->once())->method('openUrl')->with(self::SITE_URL);
        $container = new Container();
        $container->add(LocalMachineHelper::class, $helper);

        $this->assertNull($this->prepare($h, $container)->view('my-site', ['print' => false]));
    }
}
