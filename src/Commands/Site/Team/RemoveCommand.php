<?php

namespace Pantheon\Terminus\Commands\Site\Team;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class RemoveCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId}/users, GET /current-user, then
 * DELETE /sites/{siteId}/users/{userId}, or POST /sites/{siteId}/leave to remove yourself.
 *
 * @package Pantheon\Terminus\Commands\Site\Team
 */
class RemoveCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Removes a user from a site team.
     *
     * @interact
     *
     * @command site:team:remove
     * @aliases site:team:rm
     *
     * @param string $site_id Site name
     * @param string $member Email, UUID, or full name
     *
     * @usage <site> <user> Removes <user> from <site>'s team.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function remove($site_id, $member)
    {
        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        $userId = (new SiteTeamMembers($this->publicApi))->findUserId($siteId, (string) $member);

        // v1 lets a site admin remove others (DELETE, scope site_admin) and anyone leave (POST .../leave,
        // scope developer). 4.x used the same workflow for both.
        $currentUser = $this->publicApi->get('/current-user');
        $removingSelf = is_array($currentUser) && ($currentUser['id'] ?? null) === $userId;
        if ($removingSelf) {
            $payload = $this->publicApi->post(
                Client::path('/sites/%s/leave', $siteId),
                ['siteId' => $siteId, 'userId' => $userId]
            );
        } else {
            $payload = $this->publicApi->delete(Client::path('/sites/%s/users/%s', $siteId, $userId));
        }

        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        try {
            $status = $waiter->wait($siteId, (array) $payload);
            $message = (string) ($status['activeDescription'] ?? '');
        } catch (PublicApiException $e) {
            // Once you leave, you can no longer read the site's workflows. 4.x saw a 404 here; v1
            // answers 403 for sites you can't access.
            if (!$removingSelf || !in_array($e->getStatusCode(), [403, 404], true)) {
                throw $e;
            }
            $message = 'Removed your user from site team';
        }
        $this->log()->notice($message);
    }
}
