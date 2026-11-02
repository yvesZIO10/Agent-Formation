<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/** Who may do what, on each route, through the real stack. */
final class WorkspaceRolesTest extends HttpTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('gamma');
    }

    /**
     * @dataProvider actions
     * @param callable(Company):array{0:string,1:string,2?:array<string,mixed>} $action
     * @param array<string,int> $expected Status per role.
     */
    public function testActionPerRole(callable $action, array $expected): void
    {
        foreach ($expected as $role => $status) {
            $request = $action($this->c);
            $response = $this->request($request[0], $request[1], $this->c->{$role}, $request[2] ?? []);

            self::assertSame($status, $response->getStatusCode(), $role . ': ' . $response->getBody());

            // The refused cases come first: the accepted one may change the data.
            if ($status < 400) {
                break;
            }
        }
    }

    /** @return iterable<string,array{callable,array<string,int>}> */
    public static function actions(): iterable
    {
        $managers = ['learner' => 403, 'creator' => 403, 'admin' => 200];
        $owner = ['learner' => 403, 'creator' => 403, 'admin' => 403, 'owner' => 200];
        $ws = static fn(Company $c): string => '/api/workspaces/' . $c->id();

        yield 'rename the workspace' => [static fn(Company $c): array => ['PATCH', $ws($c), ['name' => 'Nouveau nom']], $managers];
        yield 'invite a learner' => [static fn(Company $c): array => ['POST', $ws($c) . '/invitations', ['email' => 'new@gamma.test']], $managers];
        yield 'invite an admin' => [static fn(Company $c): array => ['POST', $ws($c) . '/invitations', ['email' => 'new@gamma.test', 'role' => 'admin']], $owner];
        yield 'revoke an invitation' => [static fn(Company $c): array => ['DELETE', "{$ws($c)}/invitations/{$c->invitation->getId()}"], $managers];
        yield 'create a team' => [static fn(Company $c): array => ['POST', $ws($c) . '/teams', ['name' => 'Ventes']], ['learner' => 403, 'creator' => 403, 'admin' => 201]];
        yield 'rename a team' => [static fn(Company $c): array => ['PATCH', "{$ws($c)}/teams/{$c->team->getId()}", ['name' => 'Ventes']], $managers];
        yield 'delete a team' => [static fn(Company $c): array => ['DELETE', "{$ws($c)}/teams/{$c->team->getId()}"], ['learner' => 403, 'creator' => 403, 'admin' => 204]];
        yield 'add to a team' => [static fn(Company $c): array => ['POST', "{$ws($c)}/teams/{$c->team->getId()}/members", ['user_id' => (string) $c->creator->getId()]], $managers];
        yield 'remove from a team' => [static fn(Company $c): array => ['DELETE', "{$ws($c)}/teams/{$c->team->getId()}/members/{$c->learner->getId()}"], $managers];
        yield 'read the teams' => [static fn(Company $c): array => ['GET', $ws($c) . '/teams'], ['learner' => 403, 'creator' => 200]];
        yield 'read the orders' => [static fn(): array => ['GET', '/api/billing/orders'], $owner];
        yield 'count the orders' => [static fn(): array => ['GET', '/api/billing/orders/count'], $owner];
        yield 'cancel the subscription' => [static fn(): array => ['DELETE', '/api/billing/subscription'], ['learner' => 403, 'creator' => 403, 'admin' => 403, 'owner' => 204]];
        yield 'pay' => [static fn(): array => ['POST', '/api/billing/checkout', ['id' => '00000000-0000-4000-8000-000000000000']], ['learner' => 403, 'creator' => 403, 'admin' => 403]];
        yield 'delete the workspace' => [static fn(Company $c): array => ['DELETE', $ws($c)], ['learner' => 403, 'creator' => 403, 'admin' => 403, 'owner' => 204]];
        yield 'transfer the workspace' => [static fn(Company $c): array => ['PATCH', $ws($c), ['owner_id' => (string) $c->admin->getId()]], $owner];
        yield 'promote to admin' => [static fn(Company $c): array => ['PATCH', "{$ws($c)}/users/{$c->learner->getId()}", ['role' => 'admin']], $owner];
        yield 'change a learner into a creator' => [static fn(Company $c): array => ['PATCH', "{$ws($c)}/users/{$c->learner->getId()}", ['role' => 'creator']], $managers];
        yield 'demote an admin' => [static fn(Company $c): array => ['PATCH', "{$ws($c)}/users/{$c->admin->getId()}", ['role' => 'learner']], $owner];
        yield 'remove a creator' => [static fn(Company $c): array => ['DELETE', "{$ws($c)}/users/{$c->creator->getId()}"], ['learner' => 403, 'admin' => 200]];
        yield 'remove an admin' => [static fn(Company $c): array => ['DELETE', "{$ws($c)}/users/{$c->admin->getId()}"], ['learner' => 403, 'creator' => 403, 'owner' => 200]];
    }

    public function testAdminsCannotActOnEachOther(): void
    {
        $second = $this->user('admin2@gamma.test');
        $this->c->workspace->addUser($second, WorkspaceMembershipRole::ADMIN);
        $this->em()->flush();

        $path = "/api/workspaces/{$this->c->id()}/users/{$second->getId()}";

        self::assertSame(403, $this->request('DELETE', $path, $this->c->admin)->getStatusCode());
        self::assertSame(403, $this->request('PATCH', $path, $this->c->admin, ['role' => 'learner'])->getStatusCode());
    }

    public function testNoRoleCanBeSetToOwner(): void
    {
        $path = "/api/workspaces/{$this->c->id()}/users/{$this->c->admin->getId()}";

        self::assertSame(400, $this->request('PATCH', $path, $this->c->owner, ['role' => 'owner'])->getStatusCode());
        self::assertSame(400, $this->request(
            'POST',
            "/api/workspaces/{$this->c->id()}/invitations",
            $this->c->owner,
            ['email' => 'x@gamma.test', 'role' => 'owner'],
        )->getStatusCode());
    }

    public function testAnyMemberLeavesButNotTheOwner(): void
    {
        $id = $this->c->id();

        self::assertSame(204, $this->request('DELETE', "/api/workspaces/$id/users/{$this->c->learner->getId()}", $this->c->learner)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "/api/workspaces/$id/users/{$this->c->owner->getId()}", $this->c->owner)->getStatusCode());
    }

    public function testALearnerReadsTheWorkspaceWithoutTheInvitations(): void
    {
        $path = '/api/workspaces/' . $this->c->id();

        self::assertArrayNotHasKey('invitations', $this->json($this->request('GET', $path, $this->c->learner)));
        self::assertCount(1, $this->json($this->request('GET', $path, $this->c->admin))['invitations']);
    }

    public function testTheMembersShowTheirRole(): void
    {
        $users = $this->json($this->request('GET', '/api/workspaces/' . $this->c->id(), $this->c->owner))['users'];

        self::assertEqualsCanonicalizing(['admin', 'creator', 'learner'], array_column($users, 'role'));
    }

    public function testATransferSwapsOwnerAndNewOwner(): void
    {
        $id = $this->c->id();

        self::assertSame(200, $this->request('PATCH', "/api/workspaces/$id", $this->c->owner, ['owner_id' => (string) $this->c->admin->getId()])->getStatusCode());

        self::assertSame(403, $this->request('GET', '/api/billing/orders', $this->c->owner)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/api/workspaces/$id/teams", $this->c->owner)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/billing/orders', $this->c->admin, headers: ['X-Workspace-Id' => $id])->getStatusCode());
    }

    public function testRemovingAMemberTakesThemOutOfTheirTeams(): void
    {
        $id = $this->c->id();
        $this->request('DELETE', "/api/workspaces/$id/users/{$this->c->learner->getId()}", $this->c->owner);

        $teams = $this->json($this->request('GET', "/api/workspaces/$id/teams", $this->c->owner))['data'];

        self::assertSame([], $teams[0]['members']);
    }

    public function testTeamsLifeCycle(): void
    {
        $base = "/api/workspaces/{$this->c->id()}/teams";
        $owner = $this->c->owner;

        $created = $this->request('POST', $base, $owner, ['name' => 'Ventes']);
        self::assertSame(201, $created->getStatusCode());
        $id = $this->json($created)['id'];

        self::assertSame(422, $this->request('POST', $base, $owner, ['name' => 'VENTES'])->getStatusCode());
        self::assertSame(422, $this->request('PATCH', "$base/$id", $owner, ['name' => 'Equipe gamma'])->getStatusCode());

        $renamed = $this->request('PATCH', "$base/$id", $owner, ['name' => 'Logistique']);
        self::assertSame('Logistique', $this->json($renamed)['name']);

        self::assertSame(200, $this->request('POST', "$base/$id/members", $owner, ['user_id' => (string) $owner->getId()])->getStatusCode());
        $added = $this->request('POST', "$base/$id/members", $owner, ['user_id' => (string) $this->c->creator->getId()]);
        self::assertCount(2, $this->json($added)['members']);

        $removed = $this->request('DELETE', "$base/$id/members/{$this->c->creator->getId()}", $owner);
        self::assertCount(1, $this->json($removed)['members']);

        self::assertSame(204, $this->request('DELETE', "$base/$id", $owner)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "$base/$id", $owner)->getStatusCode());
    }

    public function testAStrangerCannotBeAddedToATeam(): void
    {
        $stranger = $this->user('stranger@elsewhere.test');
        $this->em()->flush();

        self::assertSame(404, $this->request(
            'POST',
            "/api/workspaces/{$this->c->id()}/teams/{$this->c->team->getId()}/members",
            $this->c->owner,
            ['user_id' => (string) $stranger->getId()],
        )->getStatusCode());
    }

    public function testDeletingAWorkspaceTakesEverythingWithItAndCancelsItsSubscription(): void
    {
        $id = $this->c->id();

        self::assertSame(204, $this->request('DELETE', "/api/workspaces/$id", $this->c->owner)->getStatusCode());

        $bytes = $this->c->workspace->getId()->getValue()->getBytes();
        foreach (['workspace_membership', 'workspace_invitation', 'team', 'team_membership', 'subscription', '`order`'] as $table) {
            self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM $table WHERE workspace_id = ?", [$bytes]), $table);
        }

        $learner = $this->em()->find(UserEntity::class, $this->c->learner->getId());
        self::assertNotNull($learner->getCurrentWorkspace(), 'The members fall back on their own workspace.');
    }
}
