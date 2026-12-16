<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Owner;

use GuzzleHttp\Psr7\Response;
use Pantheon\Terminus\Commands\Owner\SetCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Tests\Unit\PublicApi\ClientTestHelper;
use Pantheon\Terminus\Tests\Unit\PublicApi\SiteEnvResolverTest;
use Pantheon\Terminus\Tests\Unit\PublicApi\WorkflowWaiterTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class OwnerCommandsTest extends TestCase
{
    private const SITE_ID = SiteEnvResolverTest::SITE_ID;

    private const USER_ID = '11111111-2222-4333-8444-555555555555';

    private const OTHER_USER_ID = '99999999-8888-4777-8666-555555555555';

    private AbstractLogger $logger;

    private function prepare(ClientTestHelper $h): SetCommand
    {
        $this->logger = new class extends AbstractLogger {
            public array $notices = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $k => $v) {
                    $replace['{' . $k . '}'] = (string) $v;
                }
                $this->notices[] = strtr((string) $message, $replace);
            }
        };
        $command = new SetCommand();
        $command->setConfig(new TerminusConfig(['workflow_polling_delay_ms' => 1000]));
        $command->setLogger($this->logger);
        $command->setPublicApiClient($h->client);
        return $command;
    }

    private static function membership(string $id, string $email, string $name, string $role = 'TEAM_MEMBER'): array
    {
        [$first, $last] = explode(' ', $name, 2);
        return [
            'role' => $role,
            'subject' => [
                'id' => $id,
                'email' => $email,
                'name' => $name,
                'firstName' => $first,
                'lastName' => $last,
                'createdOn' => [],
            ],
        ];
    }

    /**
     * A MembershipsConnection as GET /sites/{id}/users returns it without `first`.
     */
    private static function users(array $memberships, bool $hasNextPage = false, ?string $endCursor = ''): array
    {
        return [
            'edges' => array_map(fn ($node) => ['cursor' => '', 'node' => $node], $memberships),
            'pageInfo' => ['hasNextPage' => $hasNextPage, 'hasPreviousPage' => false, 'endCursor' => $endCursor],
        ];
    }

    private static function team(): array
    {
        return self::users([
            self::membership(self::OTHER_USER_ID, 'current@example.com', 'Current Owner', 'ADMIN'),
            self::membership(self::USER_ID, 'new.owner@example.com', 'New Owner'),
        ]);
    }

    private static function finished(): Response
    {
        // An already-finished payload, so the test does not sleep through a poll.
        return ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'SUCCEEDED'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ownerReferences(): array
    {
        return [
            'email' => ['new.owner@example.com'],
            'user id' => [self::USER_ID],
            'full name' => ['New Owner'],
        ];
    }

    /**
     * @dataProvider ownerReferences
     */
    public function testPromotesTeamMemberAndWaitsForWorkflow(string $owner): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::team()),
            self::finished(),
        ]);

        $this->prepare($h)->setOwner('my-site', $owner);

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/users',
            'POST /v1/sites/' . self::SITE_ID . '/users/' . self::USER_ID . '/promote-to-owner',
        ], $h->sent(), 'the users list must be read without `first` (see the pagination quirk)');
        $this->assertSame(
            ['siteId' => self::SITE_ID, 'userId' => self::USER_ID],
            json_decode((string) $h->history[2]['request']->getBody(), true)
        );
        $this->assertContains("Promoted $owner to owner of my-site", $this->logger->notices);
    }

    public function testSiteUuidIsResolvedToItsNameForTheMessage(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(200, ['id' => self::SITE_ID, 'machineName' => 'my-site']),
            ClientTestHelper::json(200, self::team()),
            self::finished(),
        ]);

        $this->prepare($h)->setOwner(self::SITE_ID, 'new.owner@example.com');

        $this->assertSame('GET /v1/sites/' . self::SITE_ID, $h->sent()[0]);
        $this->assertContains('Promoted new.owner@example.com to owner of my-site', $this->logger->notices);
    }

    public function testFollowsRealCursorsButStopsOnEmptyOne(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::users(
                [self::membership(self::OTHER_USER_ID, 'current@example.com', 'Current Owner', 'ADMIN')],
                true,
                'cursor-2'
            )),
            ClientTestHelper::json(200, self::users(
                [self::membership(self::USER_ID, 'new.owner@example.com', 'New Owner')],
                true,
                null
            )),
            self::finished(),
        ]);

        $this->prepare($h)->setOwner('my-site', 'new.owner@example.com');

        $this->assertSame([
            'GET /v1/sites/by-name/my-site',
            'GET /v1/sites/' . self::SITE_ID . '/users',
            'GET /v1/sites/' . self::SITE_ID . '/users?after=cursor-2',
            'POST /v1/sites/' . self::SITE_ID . '/users/' . self::USER_ID . '/promote-to-owner',
        ], $h->sent());
    }

    public function testNonMemberIsRejectedWithoutPromoting(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::team()),
        ]);
        $command = $this->prepare($h);

        try {
            $command->setOwner('my-site', 'stranger@example.com');
            $this->fail('Expected TerminusNotFoundException');
        } catch (TerminusNotFoundException $e) {
            $this->assertSame(
                'The new owner must be added with "terminus site:team:add" before promoting.',
                $e->getMessage()
            );
        }
        $this->assertCount(2, $h->sent(), 'no promote call for a non-member');
    }

    public function testMatchIsExact(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::team()),
        ]);

        $this->expectException(TerminusNotFoundException::class);
        $this->prepare($h)->setOwner('my-site', 'new owner');
    }

    public function testUnknownSite(): void
    {
        $h = new ClientTestHelper([
            ClientTestHelper::json(403, ['message' => 'UNAUTHORIZED']),
        ]);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('Could not locate a site your user may access identified by no-such-site');
        $this->prepare($h)->setOwner('no-such-site', 'new.owner@example.com');
    }

    public function testFailsWhenWorkflowFails(): void
    {
        $h = new ClientTestHelper([
            new Response(200, [], json_encode(self::SITE_ID)),
            ClientTestHelper::json(200, self::team()),
            ClientTestHelper::json(200, WorkflowWaiterTest::payload('FINISHED', 'FAILED')),
        ]);

        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('failed (result: FAILED');
        $this->prepare($h)->setOwner('my-site', 'new.owner@example.com');
    }
}
