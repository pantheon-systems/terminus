<?php

namespace Pantheon\Terminus\Commands\Backup\Automatic;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class DisableCommand.
 *
 * Uses the Public API v1: DELETE /sites/{siteId}/environments/{env}/backup-schedule.
 *
 * @package Pantheon\Terminus\Commands\Backup\Automatic
 */
class DisableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Disables automatic backups.
     *
     * @command backup:automatic:disable
     * @interact
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     *
     * @usage <site>.<env> Disables the regular backup schedule for <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function disableSchedule($site_env)
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        // One call clears every day of the week (4.x deleted days 0-6 one by one). No workflow.
        $this->publicApi->delete(
            Client::path('/sites/%s/environments/%s/backup-schedule', $siteEnv->siteId, $siteEnv->envName)
        );
        $this->log()->notice('Backup schedule successfully canceled.');
    }
}
