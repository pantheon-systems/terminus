<?php

namespace Pantheon\Terminus\Commands\Site\Team;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class RoleCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId}/users, PUT /sites/{siteId}/users/{userId}.
 *
 * @package Pantheon\Terminus\Commands\Site\Team
 */
class RoleCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Updates a user role on a site team.
     *
     * @interact
     *
     * @command site:team:role
     *
     * @param string $site_id Site name
     * @param string $member Email, UUID, or full name
     * @param string $role [site_admin|team_member|developer] Role
     *
     * @usage <site> <user> <role> Updates <user> to be a <role> on <site>'s team.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function role($site_id, $member, $role)
    {
        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        $userId = (new SiteTeamMembers($this->publicApi))->findUserId($siteId, (string) $member);

        $payload = $this->publicApi->request(
            'PUT',
            Client::path('/sites/%s/users/%s', $siteId, $userId),
            [],
            [
                'siteId' => $siteId,
                'userId' => $userId,
                'role' => SiteTeamMembers::role((string) $role),
                'ou' => SiteTeamMembers::REQUESTING_OU,
            ]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $status = $waiter->wait($siteId, (array) $payload);

        $this->log()->notice((string) ($status['activeDescription'] ?? ''));
    }
}
