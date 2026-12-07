<?php

namespace Pantheon\Terminus\Commands\Multidev;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class MergeToDevCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/dev/merges/cloud-to-dev.
 *
 * @package Pantheon\Terminus\Commands\Multidev
 */
class MergeToDevCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Merges code commits from a Multidev environment into the Dev environment.
     *
     * @interact
     *
     * @command multidev:merge-to-dev
     * @aliases env:merge-to-dev
     *
     * @param string $site_env Site & Multidev environment in the form `site-name.env`
     * @param false[] $options
     * @option boolean $updatedb Run update.php afterwards
     *
     * @usage <site>.<multidev> Merges code commits from <site>'s <multidev> environment into the Dev environment.
     * @usage <site>.<multidev> --updatedb Merges code commits from <site>'s <multidev> environment into the Dev environment and runs update.php afterwards.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function mergeToDev($site_env, $options = ['updatedb' => false,])
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        // As in 4.x, the merge runs on dev with the multidev as the source. v1 requires
        // params.fromEnvironment on this route.
        $payload = $this->publicApi->post(
            Client::path('/sites/%s/environments/%s/merges/cloud-to-dev', $siteEnv->siteId, 'dev'),
            [
                'siteId' => $siteEnv->siteId,
                'environment' => 'dev',
                'params' => [
                    'fromEnvironment' => $siteEnv->envName,
                    'updatedb' => (bool) ($options['updatedb'] ?? false),
                ],
            ]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteEnv->siteId, (array) $payload);

        $this->log()->notice(
            'Merged the {env} environment into dev.',
            ['env' => $siteEnv->envName]
        );
    }
}
