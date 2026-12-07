<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Site;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Site\LookupCommand;
use Pantheon\Terminus\Commands\Site\Org\ListCommand as OrgListCommand;
use Pantheon\Terminus\Commands\Site\Team\AddCommand as TeamAddCommand;
use Pantheon\Terminus\Commands\Site\Team\RemoveCommand as TeamRemoveCommand;
use Pantheon\Terminus\Commands\Site\Team\RoleCommand as TeamRoleCommand;
use Pantheon\Terminus\Commands\Site\Upstream\ClearCacheCommand;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class SiteCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private const USER_ID = '11111111-2222-3333-4444-555555555555';

    private const ME_ID = '99999999-8888-7777-6666-555555555555';

    private AbstractLogger $logger;

    /**
     * @param TerminusCommand&PublicApiAwareInterface $command
     */
    private function prepare($command, ClientTestHelper $h)
    {
        $this->logger = new class extends AbstractLogger {
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    $replace['{' . $k . '}'] = (string) $v;
                }
                $this->messages[] = $level . ': ' . strtr((string) $message, $replace);
            }
        };
        $command->setConfig(new TerminusConfig(['workflow_polling_delay_ms' => 1000]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function siteIdResponse(): Response
    {
        return new Response(200, [], json_encode(self::SITE_ID));
    }

    private static function site(array $overrides = []): array
    {
        return $overrides + ['id' => self::SITE_ID, 'machineName' => 'my-site', 'label' => 'My Site'];
    }

    private static function team(): array
    {
        $member = fn (string $id, string $email, string $first, string $last, string $role) => [
            'cursor' => '',
            'node' => [
                'role' => $role,
                'subject' => [
                    'id' => $id,
                    'email' => $email,
                    'firstName' => $first,
                    'lastName' => $last,
                    'name' => "$first $last",
                    'createdOn' => '2020-01-01T00:00:00Z',
                ],
            ],
        ];
        return [
            'edges' => [
                $member(self::ME_ID, 'me@example.com', 'Me', 'Myself', 'SITE_ADMIN'),
                $member(self::USER_ID, 'dev@example.com', 'Dev', 'Eloper', 'DEVELOPER'),
            ],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => ''],
        ];
    }

    private static function finished(string $activeDescription): Response
    {
        $payload = WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED');
        $payload['status']['activeDescription'] = $activeDescription;
        return ClientTestHelper::json(200, $payload);
    }

    private function body(ClientTestHelper $h, int $i): array
    {
        return (array) json_decode((string) $h->history[$i]['request']->getBody(), true);
    }

    public function testLookupByName(): void
    {
        $h = new ClientTestHelper([self::siteIdResponse(), ClientTestHelper::json(200, self::site())]);
        $command = $this->prepare(new LookupCommand(), $h);

        $list = $command->lookup('my-site');

        $this->assertInstanceOf(PropertyList::class, $list);
        $this->assertSame(['id' => self::SITE_ID, 'name' => 'my-site'], $list->getArrayCopy());
        $this->assertSame(['GET /v1/sites/by-name/my-site', 'GET /v1/sites/' . self::SITE_ID], $h->sent());
    }

    public function testLookupByUuidReadsSite(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, self::site())]);
        $command = $this->prepare(new LookupCommand(), $h);

        $list = $command->lookup(self::SITE_ID);

        $this->assertSame(['id' => self::SITE_ID, 'name' => 'my-site'], $list->getArrayCopy());
        $this->assertSame(['GET /v1/sites/' . self::SITE_ID], $h->sent());
    }

    public function testLookupUnknownSite(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(403, ['errors' => [['message' => 'Unauthorized']]])]);
        $command = $this->prepare(new LookupCommand(), $h);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Could not locate a site your user may access identified by nope');
        $command->lookup('nope');
    }

    public function testOrgListUsesSupportingWorkspaces(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::site(['supportingWorkspaces' => [
                ['id' => 'org-1', 'name' => 'Agency One', 'role' => 'team_member', 'logoUrl' => ''],
                ['id' => 'org-2', 'name' => 'Agency Two', 'role' => 'developer'],
            ]])),
        ]);
        $command = $this->prepare(new OrgListCommand(), $h);

        $rows = $command->listOrgs('my-site');

        $this->assertInstanceOf(RowsOfFields::class, $rows);
        $site = ['site_id' => self::SITE_ID, 'site_name' => 'my-site'];
        $this->assertSame([
            'org-1' => ['org_id' => 'org-1', 'org_name' => 'Agency One'] + $site,
            'org-2' => ['org_id' => 'org-2', 'org_name' => 'Agency Two'] + $site,
        ], $rows->getArrayCopy());
    }

    public function testOrgListEmptyWarns(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::site(['supportingWorkspaces' => []])),
        ]);
        $command = $this->prepare(new OrgListCommand(), $h);

        $rows = $command->listOrgs('my-site');

        $this->assertSame([], $rows->getArrayCopy());
        $this->assertContains('warning: This site has no supporting organizations.', $this->logger->messages);
    }

    public function testTeamAddPostsMembershipWithOu(): void
    {
        $h = new ClientTestHelper([self::siteIdResponse(), self::finished('Adding dev@example.com to the team')]);
        $command = $this->prepare(new TeamAddCommand(), $h);

        $command->add('my-site', 'dev@example.com', 'site_admin');

        $this->assertSame(
            ['GET /v1/sites/by-name/my-site', 'POST /v1/sites/' . self::SITE_ID . '/users'],
            $h->sent()
        );
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'userEmail' => 'dev@example.com', 'role' => 'SITE_ADMIN', 'ou' => 'terminus'],
            $this->body($h, 1)
        );
        $this->assertContains('notice: Adding dev@example.com to the team', $this->logger->messages);
    }

    public function testTeamAddDefaultsToTeamMember(): void
    {
        $h = new ClientTestHelper([self::siteIdResponse(), self::finished('Adding')]);
        $command = $this->prepare(new TeamAddCommand(), $h);

        $command->add('my-site', 'dev@example.com');

        $this->assertSame('TEAM_MEMBER', $this->body($h, 1)['role']);
    }

    public function testTeamRoleFindsMemberByEmailAndPuts(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::team()),
            self::finished('Updating role'),
        ]);
        $command = $this->prepare(new TeamRoleCommand(), $h);

        $command->role('my-site', 'dev@example.com', 'team_member');

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/users',
            'PUT /v1/sites/' . self::SITE_ID . '/users/' . self::USER_ID,
        ], $h->sent());
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'userId' => self::USER_ID, 'role' => 'TEAM_MEMBER', 'ou' => 'terminus'],
            $this->body($h, 2)
        );
        $this->assertContains('notice: Updating role', $this->logger->messages);
    }

    public function testTeamRoleFindsMemberByFullName(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::team()),
            self::finished('Updating role'),
        ]);
        $command = $this->prepare(new TeamRoleCommand(), $h);

        $command->role('my-site', 'Dev Eloper', 'developer');

        $this->assertSame('PUT /v1/sites/' . self::SITE_ID . '/users/' . self::USER_ID, $h->sent()[2]);
    }

    public function testTeamRoleUnknownMember(): void
    {
        $h = new ClientTestHelper([self::siteIdResponse(), ClientTestHelper::json(200, self::team())]);
        $command = $this->prepare(new TeamRoleCommand(), $h);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find a site-user membership identified by nobody@example.com.');
        $command->role('my-site', 'nobody@example.com', 'developer');
    }

    public function testTeamRemoveOtherMemberDeletes(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::team()),
            ClientTestHelper::json(200, ['id' => self::ME_ID, 'email' => 'me@example.com']),
            self::finished('Removing dev@example.com'),
        ]);
        $command = $this->prepare(new TeamRemoveCommand(), $h);

        $command->remove('my-site', self::USER_ID);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/users',
            'GET /v1/current-user',
            'DELETE /v1/sites/' . self::SITE_ID . '/users/' . self::USER_ID,
        ], $h->sent());
        $this->assertContains('notice: Removing dev@example.com', $this->logger->messages);
    }

    public function testTeamRemoveSelfLeavesAndTreats403WhilePollingAsSuccess(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::team()),
            ClientTestHelper::json(200, ['id' => self::ME_ID, 'email' => 'me@example.com']),
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('STARTED')),
            ClientTestHelper::json(403, ['errors' => [['message' => 'Unauthorized']]]),
        ]);
        $command = $this->prepare(new TeamRemoveCommand(), $h);

        $command->remove('my-site', 'me@example.com');

        $this->assertSame('POST /v1/sites/' . self::SITE_ID . '/leave', $h->sent()[3]);
        $this->assertSame(['siteId' => self::SITE_ID, 'userId' => self::ME_ID], $this->body($h, 3));
        $this->assertContains('notice: Removed your user from site team', $this->logger->messages);
    }

    public function testTeamRemoveOtherMemberDoesNotSwallow403(): void
    {
        $h = new ClientTestHelper([
            self::siteIdResponse(),
            ClientTestHelper::json(200, self::team()),
            ClientTestHelper::json(200, ['id' => self::ME_ID]),
            ClientTestHelper::json(403, ['errors' => [['message' => 'Unauthorized']]]),
        ]);
        $command = $this->prepare(new TeamRemoveCommand(), $h);

        $this->expectException(PublicApiException::class);
        $command->remove('my-site', 'dev@example.com');
    }

    public function testClearCachePostsAndWaits(): void
    {
        $h = new ClientTestHelper([self::siteIdResponse(), self::finished('Clearing code cache')]);
        $command = $this->prepare(new ClearCacheCommand(), $h);

        $command->clearCache('my-site');

        $this->assertSame(
            ['GET /v1/sites/by-name/my-site', 'POST /v1/sites/' . self::SITE_ID . '/code-cache/clear'],
            $h->sent()
        );
        $this->assertSame(['siteId' => self::SITE_ID], $this->body($h, 1));
        $this->assertContains('notice: Code cache cleared on my-site.', $this->logger->messages);
    }

    public function testClearCacheByUuidUsesSiteName(): void
    {
        $h = new ClientTestHelper([ClientTestHelper::json(200, self::site()), self::finished('Clearing')]);
        $command = $this->prepare(new ClearCacheCommand(), $h);

        $command->clearCache(self::SITE_ID);

        $this->assertContains('notice: Code cache cleared on my-site.', $this->logger->messages);
    }
}
