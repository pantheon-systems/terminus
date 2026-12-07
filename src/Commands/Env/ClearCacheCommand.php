<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class ClearCacheCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/{env}/cache/clear.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class ClearCacheCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * Clears caches for the environment.
     *
     * @interact
     *
     * @command env:clear-cache
     * @aliases env:cc
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     *
     * @usage <site>.<env> Clears caches for <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function clearCache($site_env)
    {
        [$siteEnv] = $this->resolveUnfrozenSiteEnv($site_env);

        // Same workflow params as 4.x: only framework_cache is set.
        $payload = $this->publicApi->post(
            Client::path('/sites/%s/environments/%s/cache/clear', $siteEnv->siteId, $siteEnv->envName),
            ['siteId' => $siteEnv->siteId, 'environment' => $siteEnv->envName, 'frameworkCache' => true]
        );
        $this->waitForPublicApiWorkflow($siteEnv->siteId, $payload);
        $this->log()->notice(
            'Caches cleared on {env}.',
            ['env' => $siteEnv->envName]
        );
    }
}
