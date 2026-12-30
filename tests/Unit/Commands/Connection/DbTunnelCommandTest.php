<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Connection;

use Pantheon\Terminus\Commands\Connection\DbTunnelCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use PHPUnit\Framework\TestCase;

class DbTunnelCommandTest extends TestCase
{
    public function testBuildSshArgsUsesStandardMysqlAliasPort()
    {
        $args = DbTunnelCommand::buildSshArgs(
            3306,
            'dev.site-uuid-123@dbserver.dev.site-uuid-123.drush.in'
        );

        $this->assertSame([
            'ssh',
            '-N',
            '-o',
            'ExitOnForwardFailure=yes',
            '-o',
            'ServerAliveInterval=30',
            '-L',
            '127.0.0.1:3306:localhost:3306',
            '-p',
            '2222',
            'dev.site-uuid-123@dbserver.dev.site-uuid-123.drush.in',
        ], $args);
    }

    public function testBuildSshArgsSupportsCustomLocalPort()
    {
        $args = DbTunnelCommand::buildSshArgs(
            13306,
            'live.site-uuid-123@dbserver.live.site-uuid-123.drush.in'
        );

        $this->assertContains('127.0.0.1:13306:localhost:3306', $args);
    }

    public function testDbTunnelRejectsInvalidLocalPort()
    {
        $command = new DbTunnelCommand();
        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Invalid --local-port');
        $command->dbTunnel('my-site.dev', ['local-port' => 70000]);
    }
}
