<?php

namespace Pantheon\Terminus\Commands\Multidev;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class DeleteCommand.
 *
 * Uses the Public API v1: DELETE /sites/{siteId}/multidevs/{name}, plus GET /sites/{siteId}
 * (Site.upstream.isEvcs) for the eVCS check when --delete-branch is given.
 *
 * @package Pantheon\Terminus\Commands\Multidev
 */
class DeleteCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Deletes a Multidev environment.
     *
     * @interact
     *
     * @command multidev:delete
     * @aliases env:delete
     *
     * @param string $site_env Site & Multidev environment in the format `site-name.env`
     * @param false[] $options
     * @option boolean $delete-branch Delete associated Git branch
     *
     * @usage <site>.<multidev> Deletes <site>'s <multidev> Multidev environment.
     * @usage <site>.<multidev> --delete-branch Deletes <site>'s <multidev> Multidev environment and deletes its associated Git branch.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function deleteMultidev($site_env, $options = ['delete-branch' => false,])
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteEnv = $resolver->resolve($site_env);

        if (
            !$this->confirm(
                'Are you sure you want to delete {env}?',
                ['env' => $siteEnv->envName]
            )
        ) {
            return;
        }

        $deleteBranch = (bool) ($options['delete-branch'] ?? false);
        // 4.x read the IS_EVCS_SITE environment variable; v1 exposes the same fact as Site.upstream.isEvcs.
        if ($deleteBranch && !empty($resolver->getSite($siteEnv->siteId)['upstream']['isEvcs'])) {
            $this->log()->warning(
                'Cannot delete the branch for {env} because it is an external version control site.',
                ['env' => $siteEnv->envName]
            );
            $deleteBranch = false;
        }

        // Always send deleteGitBranch: v1 rejects the request when it is omitted.
        $payload = $this->publicApi->delete(
            Client::path('/sites/%s/multidevs/%s', $siteEnv->siteId, $siteEnv->envName),
            ['deleteGitBranch' => $deleteBranch ? 'true' : 'false']
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteEnv->siteId, (array) $payload);

        $this->log()->notice(
            'Deleted the multidev environment {env}.',
            ['env' => $siteEnv->envName]
        );
    }
}
