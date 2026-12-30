<?php

namespace Pantheon\Terminus\Tests\Unit;

use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Models\Environment;
use Pantheon\Terminus\Models\Site;
use PHPUnit\Framework\TestCase;

class EnvironmentTest extends TestCase
{
    private function createEnvironment(string $envId): Environment
    {
        $site = new Site((object)['id' => 'site-uuid-123']);
        $site->setConfig(new TerminusConfig([
            'dashboard_protocol' => 'https',
            'dashboard_host' => 'dashboard.pantheon.io',
        ]));

        return new Environment((object)['id' => $envId], ['site' => $site]);
    }

    public function testDashboardUrlPutsEnvironmentInThePath()
    {
        $this->assertSame(
            'https://dashboard.pantheon.io/site-redirect/site-uuid-123/environment/live/',
            $this->createEnvironment('live')->dashboardUrl()
        );
    }

    public function testDashboardUrlPassesMultidevNameThrough()
    {
        $this->assertSame(
            'https://dashboard.pantheon.io/site-redirect/site-uuid-123/environment/my-feature/',
            $this->createEnvironment('my-feature')->dashboardUrl()
        );
    }

    public function testDatabaseConnectionInfoIncludesSshTunnelAndTunnelCommand()
    {
        $site = $this->createMock(Site::class);
        $site->id = 'site-uuid-123';
        $site->method('isNodejs')->willReturn(false);

        $env = $this->getMockBuilder(Environment::class)
            ->setConstructorArgs([(object)['id' => 'dev'], ['site' => $site]])
            ->onlyMethods(['fetchEnvironmentVars'])
            ->getMock();
        $env->method('fetchEnvironmentVars')->willReturn([
            'DB_PORT' => '15432',
            'DB_PASSWORD' => 'secretpw',
            'DB_USER' => 'pantheon',
            'DB_NAME' => 'pantheon',
        ]);

        $info = $env->databaseConnectionInfo();

        $this->assertSame('dbserver.dev.site-uuid-123.drush.in', $info['host']);
        $this->assertSame('15432', $info['port']);
        $this->assertSame(
            'ssh -f -N -L 3306:localhost:3306 -p 2222 dev.site-uuid-123@dbserver.dev.site-uuid-123.drush.in',
            $info['ssh_tunnel_command']
        );
        $this->assertSame(
            'mysql -u pantheon -psecretpw -h dbserver.dev.site-uuid-123.drush.in -P 15432 pantheon',
            $info['command']
        );
        $this->assertSame(
            'mysql -u pantheon -psecretpw -h 127.0.0.1 -P 3306 pantheon',
            $info['tunnel_command']
        );
        $this->assertSame(
            'mysql://pantheon:secretpw@dbserver.dev.site-uuid-123.drush.in:15432/pantheon',
            $info['url']
        );
    }
}
