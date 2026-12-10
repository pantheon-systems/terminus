<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class WipeCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/{env}/wipe.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class WipeCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * Deletes all files and database content in the environment.
     *
     * @interact
     *
     * @command env:wipe
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     *
     * @usage <site>.<env> Deletes all database/files on <site>'s <env> environment.
     */
    public function wipe($site_env)
    {
        [$siteEnv] = $this->resolveUnfrozenSiteEnv($site_env);

        if (
            !$this->confirm(
                'Are you sure you want to wipe {env} on {site}?',
                ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
            )
        ) {
            return;
        }

        // v1 starts a `wipe_environment` workflow; the platform runs the 4.x `wipe` type as an alias of it.
        $payload = $this->publicApi->post(
            Client::path('/sites/%s/environments/%s/wipe', $siteEnv->siteId, $siteEnv->envName),
            ['siteId' => $siteEnv->siteId, 'environment' => $siteEnv->envName]
        );
        $this->log()->notice(
            'Wiping the "{env}" environment of "{site}"',
            ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
        );
        $this->logWorkflowMessage($this->waitForPublicApiWorkflow($siteEnv->siteId, $payload));
    }
}
