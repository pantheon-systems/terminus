<?php

namespace Pantheon\Terminus\Commands\Site\Team;

use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\Pager;
use Pantheon\Terminus\PublicApi\PublicApiException;

/**
 * Site team helpers for the site:team:* commands on the Public API v1.
 */
class SiteTeamMembers
{
    /**
     * Sent as `ou` on POST/PUT /sites/{siteId}/users. It becomes the workflow's `req_ou`, which
     * identifies the calling application to Yggdrasil for metrics (the dashboard sends "dashboard").
     */
    public const REQUESTING_OU = 'terminus';

    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * Converts a 4.x site role (site_admin, team_member, developer) to the v1 UserMembershipRole.
     */
    public static function role(string $role): string
    {
        return strtoupper($role);
    }

    /**
     * Finds a site team member by user ID, email or full name, as 4.x's SiteUserMemberships::get() did.
     *
     * @return string The member's user ID.
     * @throws TerminusNotFoundException When the member is not on the team.
     * @throws PublicApiException
     */
    public function findUserId(string $siteId, string $member): string
    {
        foreach ($this->all($siteId) as $membership) {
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
            if (in_array($member, $references, true)) {
                return $id;
            }
        }
        throw new TerminusNotFoundException(
            'Could not find a {model} identified by {id}.',
            ['model' => 'site-user membership', 'id' => $member]
        );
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
    public function all(string $siteId): array
    {
        $path = Client::path('/sites/%s/users', $siteId);
        $memberships = [];
        $query = [];
        $seenCursors = [];
        for ($page = 0; $page < Pager::MAX_PAGES; $page++) {
            $connection = $this->client->get($path, $query);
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
