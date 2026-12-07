<?php

namespace Pantheon\Terminus\Commands\Upstream;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\Pager;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;

/**
 * Class InfoCommand.
 *
 * Uses the Public API v1: GET /current-user, GET /users/{userId}/upstreams, and the user's workspace
 * memberships from GET /current-user for the organization name.
 *
 * @package Pantheon\Terminus\Commands\Upstream
 */
class InfoCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays information about an upstream.
     *
     * @interact
     *
     * @command upstream:info
     *
     * @param string $upstream Upstream name or UUID
     *
     * @field-labels
     *     id: ID
     *     label: Name
     *     machine_name: Machine Name
     *     type: Type
     *     framework: Framework
     *     repository_url: URL
     *     description: Description
     *     organization: Organization
     * @return PropertyList
     *
     * @usage <upstream> Displays information about the <upstream> upstream.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function info($upstream)
    {
        $user = (array) $this->publicApi->get('/current-user');
        $userId = (string) ($user['id'] ?? '');
        if ($userId === '') {
            throw new PublicApiException('Unexpected response from /current-user: no user ID.');
        }

        $found = $this->findUpstream($userId, (string) $upstream);
        $orgId = $found['orgId'] ?? $found['workspaceId'] ?? null;

        // Output contract (same field names as 4.x). v1 enums are uppercase; 4.x printed lowercase.
        return new PropertyList([
            'id' => $found['id'] ?? null,
            'label' => $found['label'] ?? null,
            'machine_name' => $found['machineName'] ?? null,
            'type' => is_string($found['type'] ?? null) ? strtolower($found['type']) : null,
            'framework' => is_string($found['framework'] ?? null) ? strtolower($found['framework']) : null,
            'repository_url' => $found['repositoryURL'] ?? null,
            'description' => $found['description'] ?? null,
            'organization' => is_string($orgId) && $orgId !== '' ? $this->workspaceName($user, $orgId) : null,
        ]);
    }

    /**
     * Picks the upstream from the user's upstreams by ID, label or machine name, as 4.x's
     * Upstreams::get() did. 4.x also matched product_id, which v1 doesn't have.
     *
     * @throws TerminusNotFoundException
     * @throws PublicApiException
     */
    private function findUpstream(string $userId, string $upstream): array
    {
        $upstreams = $this->publicApi->get(Client::path('/users/%s/upstreams', $userId));
        foreach (is_array($upstreams) ? $upstreams : [] as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $references = [$candidate['id'] ?? null, $candidate['label'] ?? null, $candidate['machineName'] ?? null];
            if (in_array($upstream, $references, true)) {
                return $candidate;
            }
        }
        throw new TerminusNotFoundException(
            'Could not find an {model} identified by {id}.',
            ['model' => 'upstream', 'id' => $upstream]
        );
    }

    /**
     * The name of one of the user's workspaces, or null when the user isn't a member (as in 4.x,
     * which labelled an upstream only with organizations from the user's own memberships).
     *
     * @throws PublicApiException
     */
    private function workspaceName(array $user, string $workspaceId): ?string
    {
        $personal = $user['personalWorkspace'] ?? null;
        if (is_array($personal) && ($personal['id'] ?? null) === $workspaceId) {
            return isset($personal['name']) ? (string) $personal['name'] : null;
        }
        // The first page of memberships came with the user; page through the rest only if needed.
        $firstPage = is_array($user['workspacesConnection'] ?? null) ? $user['workspacesConnection'] : [];
        $name = self::findWorkspaceName(Pager::nodes($firstPage), $workspaceId);
        if ($name !== null || empty($firstPage['pageInfo']['hasNextPage'])) {
            return $name;
        }
        $memberships = (new Pager($this->publicApi))->all(
            '/current-user',
            [],
            'currentUser_workspacesConnection_first',
            'currentUser_workspacesConnection_after',
            ['workspacesConnection']
        );
        return self::findWorkspaceName($memberships, $workspaceId);
    }

    /**
     * @param array[] $memberships v1 WorkspaceMembership nodes.
     */
    private static function findWorkspaceName(array $memberships, string $workspaceId): ?string
    {
        foreach ($memberships as $membership) {
            $workspace = $membership['workspace'] ?? null;
            if (is_array($workspace) && ($workspace['id'] ?? null) === $workspaceId) {
                return isset($workspace['name']) ? (string) $workspace['name'] : null;
            }
        }
        return null;
    }
}
