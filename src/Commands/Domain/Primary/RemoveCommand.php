<?php

namespace Pantheon\Terminus\Commands\Domain\Primary;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class RemoveCommand.
 *
 * Uses the Public API v1: PUT /sites/{siteId}/environments/{env}/primary-domain.
 *
 * @package Pantheon\Terminus\Commands\Domain\Primary
 */
class RemoveCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Removes the primary designation from the primary domain in the site and environment.
     *
     * @interact
     *
     * @command domain:primary:remove
     * @aliases domain:primary:rm
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     *
     * @usage <site>.<env> Un-designates the primary domain of <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function remove($site_env)
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        // 4.x ran set_primary_domain with primary_domain null. primaryDomain is optional in the v1
        // spec, but subgraph-yay's resolver dereferences it unconditionally, so send an empty string:
        // the workflow treats any falsy primary_domain as "unset the primary domain".
        $payload = $this->publicApi->request(
            'PUT',
            Client::path('/sites/%s/environments/%s/primary-domain', $siteEnv->siteId, $siteEnv->envName),
            [],
            [
                'siteId' => $siteEnv->siteId,
                'environment' => $siteEnv->envName,
                'primaryDomain' => '',
            ]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteEnv->siteId, (array) $payload);

        $this->log()->notice(
            'Primary domain has been removed from {site}.{env}',
            ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
        );
    }
}
