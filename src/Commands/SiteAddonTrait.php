<?php

namespace Pantheon\Terminus\Commands;

use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Enables or disables a site add-on through the Public API v1:
 * PUT /sites/{siteId}/addons/{addonType}, then waits for the workflow it starts.
 *
 * For commands that extend TerminusCommand and implement PublicApiAwareInterface
 * (redis:*, solr:*, search:*).
 *
 * @package Pantheon\Terminus\Commands
 */
trait SiteAddonTrait
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Sets the add-on on or off, waits for the workflow and logs its message, as the legacy
     * commands did with processWorkflow() and Workflow::getMessage().
     *
     * @param string $siteId
     * @param string $addonType v1 AddonType: CACHESERVER, INDEXSERVER or ELASTICSEARCH.
     * @param bool $enable
     *
     * @return array The finished (flat) WorkflowStatus.
     * @throws \Pantheon\Terminus\Exceptions\TerminusException When the workflow fails.
     * @throws \Pantheon\Terminus\PublicApi\PublicApiException
     */
    protected function setSiteAddon(string $siteId, string $addonType, bool $enable): array
    {
        // The spec requires `enable` both as a query parameter and in the body.
        $payload = $this->publicApi->request(
            'PUT',
            Client::path('/sites/%s/addons/%s', $siteId, $addonType),
            ['enable' => $enable ? 'true' : 'false'],
            ['siteId' => $siteId, 'enable' => $enable, 'addonType' => $addonType]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $status = $waiter->wait($siteId, (array) $payload);

        $message = $status['activeDescription'] ?? null;
        if (is_string($message) && $message !== '') {
            $this->log()->notice($message);
        }
        return $status;
    }
}
