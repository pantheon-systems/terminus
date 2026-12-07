<?php

namespace Pantheon\Terminus\Commands\Site;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class LookupCommand.
 *
 * Uses the Public API v1: GET /sites/by-name/{name}, GET /sites/{siteId}.
 *
 * @package Pantheon\Terminus\Commands\Site
 */
class LookupCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays the UUID of a site given its name.
     *
     * @interact
     *
     * @command site:lookup
     *
     * @field-labels
     *     id: ID
     *     name: Name
     * @default-string-field id
     * @return PropertyList
     *
     * @param string $site_name Name of a site to look up
     *
     * @usage <site> Displays the UUID of <site> if it exists and is accessible to you.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function lookup($site_name)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId((string) $site_name);
        // Read the site as 4.x did: it confirms a UUID argument and gives the canonical name.
        $site = $resolver->getSite($siteId);

        return new PropertyList([
            'id' => (string) ($site['id'] ?? $siteId),
            'name' => (string) ($site['machineName'] ?? $site_name),
        ]);
    }
}
