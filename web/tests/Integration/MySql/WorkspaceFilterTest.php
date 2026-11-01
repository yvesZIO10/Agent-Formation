<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Doctrine\ORM\Mapping\ClassMetadata;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\TeamMembershipEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;

final class WorkspaceFilterTest extends HttpTestCase
{
    private const SCOPED = [
        OrderEntity::class,
        SubscriptionEntity::class,
        TeamEntity::class,
        TeamMembershipEntity::class,
        WorkspaceInvitationEntity::class,
        WorkspaceMembershipEntity::class,
    ];

    private Company $a;
    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->company('alpha');
        $this->b = $this->company('beta');
        $this->em()->clear();
    }

    /** @dataProvider scopedEntities */
    public function testWithoutACurrentWorkspaceNothingReads(string $entity): void
    {
        $this->scope()->reset();

        self::assertSame(0, $this->rows($entity));
    }

    /** @dataProvider scopedEntities */
    public function testInACompanyOnlyItsRowsRead(string $entity): void
    {
        $everywhere = $this->rows($entity);
        self::assertGreaterThan(0, $everywhere);

        $this->scope()->reset();
        $this->enter($this->a);
        $inA = $this->rows($entity);
        $this->em()->clear();
        $this->enter($this->b);
        $inB = $this->rows($entity);

        self::assertGreaterThan(0, $inA);
        self::assertGreaterThan(0, $inB);
        self::assertSame($everywhere, $inA + $inB);
    }

    /** @return iterable<string,array{string}> */
    public static function scopedEntities(): iterable
    {
        foreach (self::SCOPED as $entity) {
            yield $entity => [$entity];
        }
    }

    public function testFindAndAssociationsAreFiltered(): void
    {
        $this->scope()->reset();
        $this->enter($this->a);

        self::assertNull($this->em()->find(OrderEntity::class, $this->b->order->getId()));
        self::assertNotNull($this->em()->find(OrderEntity::class, $this->a->order->getId()));
        self::assertSame(0, iterator_count(
            $this->em()->find(WorkspaceEntity::class, $this->b->workspace->getId())->getTeams()
        ));
    }

    public function testAGlobalAccessIsOverWhenItReturns(): void
    {
        $this->scope()->reset();
        $this->enter($this->a);

        $read = $this->scope()->global(fn() => $this->em()->find(OrderEntity::class, $this->b->order->getId()));
        self::assertNotNull($read);

        $this->em()->clear();
        self::assertNull($this->em()->find(OrderEntity::class, $this->b->order->getId()));
    }

    public function testAPersonSeesTheirOwnMembershipsEverywhereAndNoOneElses(): void
    {
        $this->scope()->reset();
        $this->enter($this->a);

        $own = $this->em()->getRepository(WorkspaceMembershipEntity::class)->findBy(['user' => $this->a->learner]);
        $other = $this->em()->getRepository(WorkspaceMembershipEntity::class)->findBy(['user' => $this->b->learner]);

        self::assertCount(1, $own);
        self::assertCount(0, $other);
    }

    public function testWhatPointsAtAWorkspaceIsScoped(): void
    {
        /** @var ClassMetadata<object> $metadata */
        foreach ($this->em()->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->getName() === UserEntity::class || $metadata->isMappedSuperclass) {
                continue; // The current workspace of a person is a preference.
            }

            foreach ($metadata->getAssociationMappings() as $association) {
                if ($association->targetEntity !== WorkspaceEntity::class) {
                    continue;
                }

                self::assertTrue(
                    is_subclass_of($metadata->getName(), WorkspaceScoped::class),
                    $metadata->getName() . ' belongs to a workspace: mark it WorkspaceScoped.',
                );
            }
        }
    }

    /** @param class-string $entity */
    private function rows(string $entity): int
    {
        return (int) $this->em()->createQueryBuilder()
            ->select('COUNT(e)')
            ->from($entity, 'e')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function enter(Company $company): void
    {
        $this->scope()->enter($company->workspace, $company->owner);
    }
}
