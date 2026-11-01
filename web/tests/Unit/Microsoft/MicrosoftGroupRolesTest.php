<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphResponse;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Identity\MicrosoftDepartures;
use Microsoft\Application\Identity\MicrosoftDirectory;
use Microsoft\Application\Identity\MicrosoftGroupRoles;
use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use Workspace\Domain\Entities\{WorkspaceEntity, WorkspaceMembershipEntity};
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\{WorkspaceMembershipOrigin, WorkspaceMembershipRole};

/** Trou n°4 : les groupes Microsoft donnent le rôle ; sans groupe relié on reste éditeur ; un compte parti perd l'accès. */
final class MicrosoftGroupRolesTest extends TestCase
{
    private const TENANT = '11111111-1111-4111-8111-111111111111';
    private const MEMBER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const MANAGERS = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private WorkspaceEntity $workspace;
    private UserEntity $member;
    private MicrosoftTenantConnectionEntity $connection;
    private ?WorkspaceMembershipEntity $stored = null;
    /** @var list<string> */
    private array $groups = [];
    private ?\Throwable $graphError = null;
    private ?array $account = ['id' => self::MEMBER, 'accountEnabled' => true];
    private int $graphCalls = 0;
    private bool $bound = true;

    protected function setUp(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->workspace = $owner->getCurrentWorkspace();
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Bob'), new LastName('Member'));
        $this->workspace->addUser($this->member);
        $this->connection = new MicrosoftTenantConnectionEntity($this->workspace, new MicrosoftTenantId(self::TENANT));
        $this->connection->activate();
        $this->connection->configureGraphApplications(
            new MicrosoftClientId('c1c1c1c1-c1c1-4c1c-8c1c-c1c1c1c1c1c1'),
            new MicrosoftClientId('c2c2c2c2-c2c2-4c2c-8c2c-c2c2c2c2c2c2'),
            new MicrosoftClientId('c3c3c3c3-c3c3-4c3c-8c3c-c3c3c3c3c3c3'),
        );
    }

    public function testAMemberInABoundGroupGetsItsRoleFromMicrosoft(): void
    {
        $this->groups = [strtoupper(self::MANAGERS)];
        $this->roles()->atSignIn($this->member, self::TENANT, self::MEMBER);

        self::assertSame(WorkspaceMembershipRole::MANAGER, $this->stored?->getRole());
        self::assertSame(WorkspaceMembershipOrigin::MICROSOFT, $this->stored?->getOrigin());
    }

    public function testAMemberInNoBoundGroupStaysAnEditor(): void
    {
        $this->groups = ['cccccccc-cccc-4ccc-8ccc-cccccccccccc'];
        $this->roles()->atSignIn($this->member, self::TENANT, self::MEMBER);
        self::assertNull($this->stored, 'no recorded role: the default editor');

        $this->stored = new WorkspaceMembershipEntity($this->workspace, $this->member, WorkspaceMembershipRole::MANAGER,
            WorkspaceMembershipOrigin::MICROSOFT, $this->connection);
        $this->roles()->atSignIn($this->member, self::TENANT, self::MEMBER);
        self::assertSame(WorkspaceMembershipRole::EDITOR, $this->stored->getRole());
        self::assertTrue($this->workspace->hasUser($this->member));
    }

    public function testMicrosoftUnavailableNeverBlocksTheSignInNorChangesTheRole(): void
    {
        $this->graphError = new GraphClientException('GRAPH_UNAVAILABLE', 'down', 503);
        $this->roles()->atSignIn($this->member, self::TENANT, self::MEMBER);

        self::assertNull($this->stored);
    }

    public function testAWorkspaceWithoutBoundGroupIsLeftToManualRoles(): void
    {
        $this->bound = false;
        $this->roles()->atSignIn($this->member, self::TENANT, self::MEMBER);

        self::assertSame(0, $this->graphCalls);
    }

    public function testADeletedOrDisabledAccountLosesTheWorkspaceButAnOutageRemovesNobody(): void
    {
        $this->graphError = new GraphClientException('GRAPH_UNAVAILABLE', 'down', 503);
        self::assertSame(0, $this->departures()->remove());
        self::assertTrue($this->workspace->hasUser($this->member));

        $this->graphError = null;
        $this->account = ['id' => self::MEMBER, 'accountEnabled' => false];
        self::assertSame(1, $this->departures()->remove());
        self::assertFalse($this->workspace->hasUser($this->member));

        $this->workspace->addUser($this->member);
        $this->graphError = new GraphClientException('GRAPH_NOT_FOUND', 'gone', 404);
        self::assertSame(1, $this->departures()->remove());
        self::assertFalse($this->workspace->hasUser($this->member));
    }

    private function roles(): MicrosoftGroupRoles
    {
        return new MicrosoftGroupRoles($this->em(), $this->directory(), $this->memberships());
    }

    private function departures(): MicrosoftDepartures
    {
        return new MicrosoftDepartures($this->em(), $this->directory(), $this->memberships());
    }

    private function em(): EntityManagerInterface
    {
        $identities = $this->createMock(EntityRepository::class);
        $identities->method('findBy')->willReturn([
            new FederatedIdentityEntity('microsoft', self::TENANT . ':' . self::MEMBER, $this->member, 'member@example.test'),
        ]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($identities);

        return $em;
    }

    private function directory(): MicrosoftDirectory
    {
        $connections = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('listActive')->willReturn([$this->connection]);
        $bindings = $this->createMock(MicrosoftGroupRoleBindingRepositoryInterface::class);
        $bindings->method('forWorkspaceConnection')->willReturn($this->bound ? [new MicrosoftGroupRoleBindingEntity(
            $this->workspace, $this->connection, new MicrosoftObjectId(self::MANAGERS), WorkspaceMembershipRole::MANAGER,
        )] : []);

        return new MicrosoftDirectory($this->graph(), $connections, $bindings);
    }

    private function graph(): GraphClientInterface
    {
        $test = $this;

        return new class ($test) implements GraphClientInterface {
            public function __construct(private MicrosoftGroupRolesTest $test) {}
            public function request(GraphSecurityContext $context, GraphCapability $capability, GraphRequest $request): GraphResponse
            {
                return new GraphResponse(200, [], (string) json_encode($this->test->answer($capability, $request)), 'test');
            }
            public function paginate(GraphSecurityContext $context, GraphCapability $capability, GraphRequest $request, int $maxPages = 20, int $maxItems = 1000): array
            {
                return $this->test->answer($capability, $request);
            }
        };
    }

    /** @internal answers the fake Graph client */
    public function answer(GraphCapability $capability, GraphRequest $request): array
    {
        ++$this->graphCalls;
        self::assertSame(GraphCapability::DIRECTORY, $capability);
        self::assertStringStartsWith('/v1.0/users/' . self::MEMBER, $request->pathOrNextLink);
        if ($this->graphError !== null) {
            throw $this->graphError;
        }

        return str_contains($request->pathOrNextLink, 'transitiveMemberOf')
            ? array_map(static fn (string $id): array => ['id' => $id], $this->groups)
            : (array) $this->account;
    }

    private function memberships(): WorkspaceMembershipRepositoryInterface
    {
        $test = $this;

        return new class ($test) implements WorkspaceMembershipRepositoryInterface {
            public function __construct(private MicrosoftGroupRolesTest $test) {}
            public function add(WorkspaceMembershipEntity $membership): void { $this->test->keep($membership); }
            public function findForWorkspaceAndUser(Id $workspaceId, Id $userId): ?WorkspaceMembershipEntity { return $this->test->kept(); }
            public function findMicrosoftMembership(WorkspaceEntity $workspace, UserEntity $user, MicrosoftTenantConnectionEntity $connection): ?WorkspaceMembershipEntity { return $this->test->kept(); }
        };
    }

    /** @internal */
    public function keep(WorkspaceMembershipEntity $membership): void { $this->stored = $membership; }

    /** @internal */
    public function kept(): ?WorkspaceMembershipEntity { return $this->stored; }
}
