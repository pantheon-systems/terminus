<?php

namespace Pantheon\Terminus\Commands\Site\Org;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class ListCommand.
 *
 * Uses the Public API v1: the supportingWorkspaces of GET /sites/{siteId}.
 *
 * @package Pantheon\Terminus\Commands\Site\Org
 */
class ListCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays the list of supporting organizations associated with a site.
     *
     * @filter-output
     * @interact
     *
     * @command site:org:list
     * @aliases site:orgs
     *
     * @field-labels
     *     org_name: Name
     *     org_id: ID
     * @return RowsOfFields
     *
     * @param string $site_id Site name
     *
     * @usage <site> Displays the list of supporting organizations associated with <site>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function listOrgs($site_id)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $site = $resolver->getSite($resolver->resolveSiteId((string) $site_id));

        // supportingWorkspaces is read from the same Yggdrasil list as 4.x
        // (sites/{id}/memberships/organizations). v1 has only the workspace's display name, not its
        // machine name, so org_name now shows the name the dashboard shows.
        $rows = [];
        foreach ((array) ($site['supportingWorkspaces'] ?? []) as $workspace) {
            if (!is_array($workspace) || empty($workspace['id'])) {
                continue;
            }
            $rows[(string) $workspace['id']] = [
                'org_id' => (string) $workspace['id'],
                'org_name' => $workspace['name'] ?? null,
                'site_id' => (string) ($site['id'] ?? ''),
                'site_name' => (string) ($site['machineName'] ?? $site_id),
            ];
        }
        if (empty($rows)) {
            $this->log()->warning('This site has no supporting organizations.');
        }
        return new RowsOfFields($rows);
    }
}
