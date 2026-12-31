<?php

namespace Pantheon\Terminus\Commands\Owner;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\Pager;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class SetCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId}/users, POST /sites/{siteId}/users/{userId}/promote-to-owner.
 *
 * @package Pantheon\Terminus\Commands\Owner
 */
class SetCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Change the owner of a site
     *
     * @interact
     *
     * @command owner:set
     *
     * @param string $site_name The name or UUID of a site to assign a new owner to
     * @param string $owner The UUID, email, or full name of the user to set as the site's new owner
     *
     * @usage <site> <new_owner> Promotes <new_owner> to be the owner of <site>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function setOwner($site_name, $owner)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site_name);
        $siteName = SiteEnvResolver::isUuid($site_name)
            ? (string) ($resolver->getSite($siteId)['machineName'] ?? $site_name)
            : $site_name;

        $userId = $this->findTeamMemberId($siteId, (string) $owner);
        if ($userId === null) {
            throw new TerminusNotFoundException(
                'The new owner must be added with "terminus site:team:add" before promoting.'
            );
        }

        $payload = $this->publicApi->post(
            Client::path('/sites/%s/users/%s/promote-to-owner', $siteId, $userId),
            ['siteId' => $siteId, 'userId' => $userId]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteId, (array) $payload);

        $this->log()->notice(
            'Promoted {user} to owner of {site}',
            ['user' => $owner, 'site' => $siteName]
        );
    }

    /**
     * Finds a site team member by user ID, full name or email, as 4.x's SiteUserMemberships::get()
     * did (exact match).
     *
     * @return string|null The member's user ID, or null when they are not on the team.
     * @throws PublicApiException
     */
    private function findTeamMemberId(string $siteId, string $owner): ?string
    {
        foreach ($this->listTeamMembers($siteId) as $membership) {
            $user = $membership['subject'] ?? null;
            $id = is_array($user) ? ($user['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            // 4.x matched the profile's full_name; v1 has a display `name` plus first/last names.
            $references = array_filter([
                $id,
                $user['email'] ?? null,
                $user['name'] ?? null,
                trim(($user['firstName'] ?? '') . ' ' . ($user['lastName'] ?? '')),
            ], fn ($value) => is_string($value) && $value !== '');
            if (in_array($owner, $references, true)) {
                return $id;
            }
        }
        return null;
    }

    /**
     * All of a site's user memberships (v1 Membership nodes).
     *
     * GET /sites/{id}/users is read without `first`: with it, the API can answer 0 edges,
     * hasNextPage true and endCursor null even when the site has members (seen live 2026-11-10).
     * Without `first` the whole team comes back with an empty cursor. A real cursor is still
     * followed, in case the API starts paging the default response.
     *
     * @return array[]
     * @throws PublicApiException
     */
    private function listTeamMembers(string $siteId): array
    {
        $path = Client::path('/sites/%s/users', $siteId);
        $memberships = [];
        $query = [];
        $seenCursors = [];
        for ($page = 0; $page < Pager::MAX_PAGES; $page++) {
            $connection = $this->publicApi->get($path, $query);
            if (!is_array($connection) || !array_key_exists('edges', $connection)) {
                throw new PublicApiException(sprintf(
                    'Unexpected response from %s: expected a list with "edges".',
                    $path
                ));
            }
            array_push($memberships, ...Pager::nodes($connection));

            $pageInfo = $connection['pageInfo'] ?? [];
            $endCursor = $pageInfo['endCursor'] ?? null;
            if (
                empty($pageInfo['hasNextPage'])
                || !is_string($endCursor) || $endCursor === ''
                || isset($seenCursors[$endCursor])
            ) {
                return $memberships;
            }
            $seenCursors[$endCursor] = true;
            $query = ['after' => $endCursor];
        }
        return $memberships;
    }
}
