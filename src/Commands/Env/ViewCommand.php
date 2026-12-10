<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class ViewCommand.
 *
 * Uses the Public API v1: the site from GET /sites/{siteId} and the environment's DNS zone and lock
 * credentials from GET /sites/{siteId}/environments.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class ViewCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * Displays the URL for the environment or opens the environment in a browser.
     *
     * @interact
     *
     * @command env:view
     * @aliases site:view
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @option boolean $print Print URL only
     * @return string|null
     *
     * @usage <site>.<env> Opens the browser to <site>'s <env> environment.
     * @usage <site>.<env> --print Prints the URL for <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function view($site_env, $options = ['print' => false,])
    {
        [$siteEnv] = $this->resolveUnfrozenSiteEnv($site_env);
        $environment = $siteEnv->environment;

        $domain = self::environmentDomain($siteEnv->siteName, $environment);
        $protocol = 'https';

        if (!empty($environment['isLocked'])) {
            $domain = ($environment['username'] ?? '') . ':' . ($environment['password'] ?? '') . '@' . $domain;
        }
        $url = "$protocol://$domain/";

        // Return the URL if the user just wants to see it.
        if ($options['print']) {
            return $url;
        }
        $this->getContainer()->get(LocalMachineHelper::class)->openUrl($url);

        return null;
    }
}
