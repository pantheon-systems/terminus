<?php

namespace Pantheon\Terminus\Commands\Import;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class CompleteCommand
 *
 * Uses the Public API v1: POST /sites/{siteId}/migration/complete.
 *
 * @package Pantheon\Terminus\Commands\Import
 */
class CompleteCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Finalizes the Pantheon import process.
     *
     * @interact
     *
     * @command import:complete
     * @aliases site:import:complete
     *
     * @param string $site_name Site name
     *
     * @usage <site> Finalizes <site>'s Pantheon import process.
     */
    public function complete($site_name)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site_name);
        $siteName = SiteEnvResolver::isUuid($site_name)
            ? (string) ($resolver->getSite($siteId)['machineName'] ?? $site_name)
            : $site_name;

        $payload = $this->publicApi->post(
            Client::path('/sites/%s/migration/complete', $siteId),
            ['siteId' => $siteId]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteId, (array) $payload);

        $this->log()->notice('The import of {site} has been marked as complete.', ['site' => $siteName]);
    }
}
