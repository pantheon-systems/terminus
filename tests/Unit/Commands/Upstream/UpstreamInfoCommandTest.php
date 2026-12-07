<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Upstream;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Pantheon\Terminus\Commands\Upstream\InfoCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class UpstreamInfoCommandTest extends TestCase
{
    private const USER_ID = '99999999-8888-7777-6666-555555555555';

    private const UPSTREAM_ID = 'e8fe8550-1ab9-4964-8838-2b9abdccf4bf';

    private const ORG_ID = '0238f947-88b4-4b63-b594-343b0d6fd2a2';

    private function command(ClientTestHelper $h): InfoCommand
    {
        $command = new InfoCommand();
        $command->setConfig(new TerminusConfig([]));
        $command->setLogger(new NullLogger());
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function user(array $workspaces = [], bool $hasNextPage = false): array
    {
        return [
            'id' => self::USER_ID,
            'email' => 'me@example.com',
            'personalWorkspace' => ['id' => 'personal-ws', 'name' => 'Me'],
            'workspacesConnection' => [
                'edges' => array_map(fn ($ws) => ['cursor' => 'c-' . $ws['id'], 'node' => [
                    'id' => 'm-' . $ws['id'],
                    'roleLabel' => 'Admin',
                    'roleMachineName' => 'admin',
                    'workspace' => $ws,
                ]], $workspaces),
                'pageInfo' => ['hasNextPage' => $hasNextPage, 'endCursor' => $hasNextPage ? 'next' : ''],
                'totalCount' => count($workspaces),
            ],
        ];
    }

    private static function upstreams(): array
    {
        return [
            [
                'id' => 'core-wp',
                'label' => 'WordPress',
                'machineName' => 'wordpress',
                'type' => 'CORE',
                'framework' => 'WORDPRESS',
                'repositoryURL' => 'https://github.com/pantheon-systems/WordPress',
                'description' => null,
            ],
            [
                'id' => self::UPSTREAM_ID,
                'label' => 'Agency Starter',
                'machineName' => 'agency-starter',
                'type' => 'CUSTOM',
                'framework' => 'DRUPAL8',
                'repositoryURL' => 'https://github.com/agency/starter',
                'description' => 'Our starter',
                'orgId' => self::ORG_ID,
                'workspaceId' => self::ORG_ID,
            ],
        ];
    }

    public function testInfoByMachineNameWithOrganization(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::user([['id' => self::ORG_ID, 'name' => 'Agency']])),
            ClientTestHelper::json(200, self::upstreams()),
        ]);

        $list = $this->command($h)->info('agency-starter');

        $this->assertInstanceOf(PropertyList::class, $list);
        $this->assertSame([
            'id' => self::UPSTREAM_ID,
            'label' => 'Agency Starter',
            'machine_name' => 'agency-starter',
            'type' => 'custom',
            'framework' => 'drupal8',
            'repository_url' => 'https://github.com/agency/starter',
            'description' => 'Our starter',
            'organization' => 'Agency',
        ], $list->getArrayCopy());
        $this->assertSame(
            ['GET /v1/current-user', 'GET /v1/users/' . self::USER_ID . '/upstreams'],
            $h->sent()
        );
    }

    public function testInfoByIdWithoutOrganization(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::user()),
            ClientTestHelper::json(200, self::upstreams()),
        ]);

        $list = $this->command($h)->info('core-wp');

        $this->assertSame('wordpress', $list['machine_name']);
        $this->assertSame('core', $list['type']);
        $this->assertSame('wordpress', $list['framework']);
        $this->assertNull($list['organization']);
    }

    public function testInfoByLabel(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::user()),
            ClientTestHelper::json(200, self::upstreams()),
        ]);

        $this->assertSame('core-wp', $this->command($h)->info('WordPress')['id']);
    }

    public function testOrganizationOnLaterPageIsFound(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::user([['id' => 'other', 'name' => 'Other']], true)),
            ClientTestHelper::json(200, self::upstreams()),
            ClientTestHelper::json(200, self::user([['id' => 'other', 'name' => 'Other']], true)),
            ClientTestHelper::json(200, self::user([['id' => self::ORG_ID, 'name' => 'Agency']])),
        ]);

        $list = $this->command($h)->info(self::UPSTREAM_ID);

        $this->assertSame('Agency', $list['organization']);
        $page = 'GET /v1/current-user?currentUser_workspacesConnection_first=100';
        $this->assertSame([
            'GET /v1/current-user',
            'GET /v1/users/' . self::USER_ID . '/upstreams',
            $page,
            $page . '&currentUser_workspacesConnection_after=next',
        ], $h->sent());
    }

    public function testOrganizationTheUserIsNotInIsNull(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::user()),
            ClientTestHelper::json(200, self::upstreams()),
        ]);

        $this->assertNull($this->command($h)->info('agency-starter')['organization']);
    }

    public function testUnknownUpstream(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, self::user()),
            ClientTestHelper::json(200, self::upstreams()),
        ]);

        $this->expectException(TerminusNotFoundException::class);
        $this->expectExceptionMessage('Could not find an upstream identified by nope.');
        $this->command($h)->info('nope');
    }
}
