<?php

namespace Pantheon\Terminus\Commands\Site\Team;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Models\SiteUserMembership;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class AddCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/users.
 *
 * @package Pantheon\Terminus\Commands\Site\Team
 */
class AddCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Adds a user to a site team.
     * Note: An invite will be sent if the email is not associated with a Pantheon account.
     *
     * @interact
     *
     * @command site:team:add
     *
     * @param string $site_id Site name
     * @param string $member Email of user
     * @param string $role [site_admin|team_member|developer] Role
     *
     * @usage <site> <user> Adds <user> as a team_member to <site>'s team.
     * @usage <site> <user> <role> Adds <user> as a <role> to <site>'s team.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     * @throws \Exception
     */
    public function add($site_id, $member, $role = SiteUserMembership::ROLE_TEAM_MEMBER)
    {
        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);

        $payload = $this->publicApi->post(
            Client::path('/sites/%s/users', $siteId),
            [
                'siteId' => $siteId,
                'userEmail' => $member,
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
