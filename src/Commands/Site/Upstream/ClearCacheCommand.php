<?php

namespace Pantheon\Terminus\Commands\Site\Upstream;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class ClearCacheCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/code-cache/clear.
 *
 * @package Pantheon\Terminus\Commands\Site\Upstream
 */
class ClearCacheCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Clears caches for the site codeserver.
     *
     * @interact
     *
     * @command site:upstream:clear-cache
     * @aliases site:upstream:cc upstream:cache-clear upstream:cc
     *
     * @param string $site The name or UUID of a site
     *
     * @usage <site> Clears the code cache for <site>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function clearCache($site)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId((string) $site);
        $siteName = SiteEnvResolver::isUuid((string) $site)
            ? (string) ($resolver->getSite($siteId)['machineName'] ?? $site)
            : (string) $site;

        $payload = $this->publicApi->post(
            Client::path('/sites/%s/code-cache/clear', $siteId),
            ['siteId' => $siteId]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteId, (array) $payload);

        $this->log()->notice('Code cache cleared on {site}.', ['site' => $siteName]);
    }
}
