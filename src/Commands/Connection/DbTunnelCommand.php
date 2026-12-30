<?php

namespace Pantheon\Terminus\Commands\Connection;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\Site\SiteAwareInterface;
use Pantheon\Terminus\Site\SiteAwareTrait;
use Symfony\Component\Process\Process;

/**
 * Class DbTunnelCommand.
 *
 * Opens an SSH tunnel to a Pantheon site environment's database server.
 *
 * @package Pantheon\Terminus\Commands\Connection
 */
class DbTunnelCommand extends TerminusCommand implements SiteAwareInterface
{
    use SiteAwareTrait;

    private const SSH_PORT = 2222;
    private const REMOTE_MYSQL_PORT = 3306;

    /**
     * Opens an SSH port-forward tunnel to the environment's MySQL database.
     *
     * @authorize
     * @interact
     *
     * @command connection:db-tunnel
     * @aliases db:tunnel
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @option int $local-port Local TCP port to bind on 127.0.0.1 (default: 3306)
     *
     * @usage <site>.<env> Opens a foreground SSH tunnel on 127.0.0.1:3306 to the environment's MySQL server.
     * @usage <site>.<env> --local-port=13306 Opens a foreground SSH tunnel on 127.0.0.1:13306.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function dbTunnel(string $site_env, array $options = ['local-port' => 3306]): void
    {
        $local_port = (int)($options['local-port'] ?? 3306);
        if ($local_port < 1 || $local_port > 65535) {
            throw new TerminusException(
                'Invalid --local-port "{port}". Must be between 1 and 65535.',
                ['port' => (string)$options['local-port']]
            );
        }

        $env = $this->getEnv($site_env);
        $db = $env->databaseConnectionInfo();
        if (empty($db['host'])) {
            throw new TerminusException(
                'No database connection information available for {env} environment.',
                ['env' => $site_env]
            );
        }

        $ssh_user = sprintf('%s.%s', $env->id, $env->getSite()->id);
        $ssh_target = sprintf('%s@%s', $ssh_user, $db['host']);
        $args = self::buildSshArgs($local_port, $ssh_target);

        $this->log()->notice(
            'Opening SSH tunnel on 127.0.0.1:{local_port} -> {target} (press Ctrl+C to close)...',
            ['local_port' => $local_port, 'target' => $ssh_target]
        );
        $this->log()->notice(
            'Connect with: mysql -u {user} -p{pass} -h 127.0.0.1 -P {local_port} {db}',
            [
                'user' => $db['username'] ?? 'pantheon',
                'pass' => $db['password'] ?? '',
                'local_port' => $local_port,
                'db' => $db['database'] ?? 'pantheon',
            ]
        );

        $process = new Process($args);
        $process->setTimeout(null);
        $local_machine = $this->getContainer()->get(LocalMachineHelper::class);
        if ($local_machine->useTty()) {
            $process->setTty(true);
        }
        $exit_code = $process->run();

        if ($exit_code !== 0) {
            throw new TerminusException(
                'SSH tunnel exited with status {code}: {err}',
                ['code' => $exit_code, 'err' => trim($process->getErrorOutput())]
            );
        }
    }

    /**
     * Builds the OpenSSH argument list for the database tunnel.
     *
     * @param int $local_port
     * @param string $ssh_target
     * @return string[]
     */
    public static function buildSshArgs(int $local_port, string $ssh_target): array
    {
        return [
            'ssh',
            '-N',
            '-o',
            'ExitOnForwardFailure=yes',
            '-o',
            'ServerAliveInterval=30',
            '-L',
            sprintf('127.0.0.1:%d:localhost:%d', $local_port, self::REMOTE_MYSQL_PORT),
            '-p',
            (string)self::SSH_PORT,
            $ssh_target,
        ];
    }
}
