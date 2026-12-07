<?php

namespace Pantheon\Terminus\Commands\Multidev;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class MergeFromDevCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/{multidev}/merges/dev-to-cloud.
 *
 * @package Pantheon\Terminus\Commands\Multidev
 */
class MergeFromDevCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Merges code commits from the Dev environment into a Multidev environment.
     *
     * @interact
     *
     * @command multidev:merge-from-dev
     * @aliases env:merge-from-dev
     *
     * @param string $site_env Site & Multidev environment in the form `site-name.env`
     * @param false[] $options
     * @option boolean $updatedb Run update.php afterwards
     *
     * @usage <site>.<multidev> Merges code commits from <site>'s Dev environment into the <multidev> environment.
     * @usage <site>.<multidev> --updatedb Merges code commits from <site>'s Dev environment into the <multidev> environment and runs update.php afterwards.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function mergeFromDev($site_env, $options = ['updatedb' => false,])
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);
        if (in_array($siteEnv->envName, ['dev', 'test', 'live'], true)) {
            throw new TerminusException(
                'The {env} environment is not a multidev environment',
                ['env' => $siteEnv->envName]
            );
        }

        // The merge runs on the multidev. v1 requires `params` to be present.
        $payload = $this->publicApi->post(
            Client::path('/sites/%s/environments/%s/merges/dev-to-cloud', $siteEnv->siteId, $siteEnv->envName),
            [
                'siteId' => $siteEnv->siteId,
                'environment' => $siteEnv->envName,
                'params' => ['updatedb' => (bool) ($options['updatedb'] ?? false)],
            ]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteEnv->siteId, (array) $payload);

        $this->log()->notice(
            'Merged the dev environment into {env}.',
            ['env' => $siteEnv->envName]
        );
    }
}
