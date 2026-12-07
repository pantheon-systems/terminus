<?php

namespace Pantheon\Terminus\Commands\Import;

use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\SiteEnv;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Imports a database or files archive from a URL through the Public API v1:
 * POST /sites/{siteId}/environments/{env}/imports/by-url, then waits for the workflow it starts.
 *
 * For commands that extend TerminusCommand and implement PublicApiAwareInterface
 * (import:database, import:files).
 *
 * @package Pantheon\Terminus\Commands\Import
 */
trait PublicApiImportTrait
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * @param SiteEnv $siteEnv
     * @param string $type v1 ImportType: DATABASE or FILES.
     * @param string $url Publicly accessible URL of the archive.
     *
     * @return array The finished (flat) WorkflowStatus.
     * @throws \Pantheon\Terminus\Exceptions\TerminusException When the workflow fails.
     * @throws \Pantheon\Terminus\PublicApi\PublicApiException
     */
    protected function importFromUrl(SiteEnv $siteEnv, string $type, string $url): array
    {
        $payload = $this->publicApi->post(
            Client::path('/sites/%s/environments/%s/imports/by-url', $siteEnv->siteId, $siteEnv->envName),
            [
                'siteId' => $siteEnv->siteId,
                'environment' => $siteEnv->envName,
                'type' => $type,
                'url' => $url,
            ]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        return $waiter->wait($siteEnv->siteId, (array) $payload);
    }
}
