<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Helpers\Utility;

use Consolidation\Config\ConfigInterface;

/**
 * Builds an environment's SSH/SFTP connection details from the site ID and environment ID.
 *
 * Shared by Environment::sshConnectionInfo() (legacy model) and the remote:* commands (Public API v1),
 * which need the same connection string without the legacy models. No API call is involved.
 *
 * @package Pantheon\Terminus\Helpers\Utility
 */
class SshConnectionInfo
{
    /**
     * @param ConfigInterface $config Terminus config (ssh_host and host override the default host).
     * @param string $siteId The site's UUID.
     * @param string $envId The environment ID (dev, test, live or a multidev name).
     *
     * @return array Elements: username, host, port, url, command.
     */
    public static function build(ConfigInterface $config, string $siteId, string $envId): array
    {
        if (!empty($ssh_host = $config->get('ssh_host'))) {
            $username = "appserver.{$envId}.{$siteId}";
            $domain = $ssh_host;
        } elseif (strpos($config->get('host') ?? '', 'onebox') !== false) {
            $username = "appserver.{$envId}.{$siteId}";
            $domain = $config->get('host');
        } else {
            $username = "{$envId}.{$siteId}";
            $domain = "appserver.{$envId}.{$siteId}.drush.in";
        }
        $port = '2222';
        $url = "sftp://$username@$domain:$port";
        $command = "sftp -o Port=$port $username@$domain";
        return [
            'username' => $username,
            'host' => $domain,
            'port' => $port,
            'url' => $url,
            'command' => $command,
        ];
    }
}
