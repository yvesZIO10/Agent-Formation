<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\AssignmentEntity;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Learning\Domain\Entities\OnboardingRuleEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.3 (Brief C3): Idempotent automatic onboarding rules mapping SCIM groups / workspace teams
 * (or all new workspace members) to published courses or learning paths.
 */
final class OnboardingRules
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function list(WorkspaceEntity $workspace): array
    {
        $rules = $this->em->getRepository(OnboardingRuleEntity::class)->findBy(
            ['workspace' => $workspace],
            ['createdAt' => 'DESC'],
        );

        return array_map([$this, 'describe'], $rules);
    }

    /** @return array<string,mixed> */
    public function create(
        WorkspaceEntity $workspace,
        UserEntity $by,
        ?string $teamId,
        string $itemKind,
        string $itemId,
        ?int $dueDays,
    ): array {
        $team = null;
        if ($teamId !== null && trim($teamId) !== '') {
            if (!Uuid::isValid($teamId)) {
                throw new InvalidArgumentException('Équipe introuvable.');
            }
            $team = $this->em->find(TeamEntity::class, new Id($teamId));
            if ($team === null || !$team->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new InvalidArgumentException('Équipe introuvable.');
            }
        }

        if (!Uuid::isValid($itemId)) {
            throw new InvalidArgumentException('Contenu introuvable.');
        }
        $targetId = new Id($itemId);
        if ($itemKind === OnboardingRuleEntity::KIND_COURSE) {
            $item = $this->em->find(CourseEntity::class, $targetId);
            if ($item === null || !$item->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new InvalidArgumentException('Formation introuvable.');
            }
        } elseif ($itemKind === OnboardingRuleEntity::KIND_PATH) {
            $item = $this->em->find(LearningPathEntity::class, $targetId);
            if ($item === null || !$item->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new InvalidArgumentException('Parcours introuvable.');
            }
        } else {
            throw new InvalidArgumentException('Type de contenu invalide (course ou path).');
        }

        // Idempotent upsert: if the same (workspace, team, kind, itemId) rule already exists, return it.
        $existing = $this->em->getRepository(OnboardingRuleEntity::class)->findBy([
            'workspace' => $workspace,
            'team' => $team,
            'itemKind' => $itemKind,
        ]);
        foreach ($existing as $one) {
            if ($one->getItemId()->equals($targetId)) {
                $one->setActive(true);
                $this->em->flush();

                return $this->describe($one);
            }
        }

        $rule = new OnboardingRuleEntity($workspace, $team, $itemKind, $targetId, $dueDays, $by);
        $this->em->persist($rule);
        $this->em->flush();

        return $this->describe($rule);
    }

    public function delete(WorkspaceEntity $workspace, string $ruleId): void
    {
        if (!Uuid::isValid($ruleId)) {
            throw new InvalidArgumentException('Règle introuvable.');
        }
        $rule = $this->em->find(OnboardingRuleEntity::class, new Id($ruleId));
        if ($rule === null || !$rule->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Règle introuvable.');
        }
        $this->em->remove($rule);
        $this->em->flush();
    }

    /**
     * Applies all matching active onboarding rules for `$user` in `$workspace`
     * (workspace-wide rules where `team === null`, plus team-specific rules when `$team !== null`).
     * Strictly idempotent: never creates duplicate `AssignmentEntity` rows for the same user & item.
     *
     * @return int Number of newly created assignments
     */
    public function applyForUser(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?TeamEntity $team = null,
    ): int {
        $allActive = $this->em->getRepository(OnboardingRuleEntity::class)->findBy([
            'workspace' => $workspace,
            'active' => true,
        ]);

        $created = 0;
        $assigner = $workspace->getOwner();

        foreach ($allActive as $rule) {
            $ruleTeam = $rule->getTeam();
            if ($ruleTeam !== null) {
                if ($team === null || !$ruleTeam->getId()->equals($team->getId())) {
                    continue;
                }
            }

            $item = $this->resolvePublishedItem($workspace, $rule->getItemKind(), $rule->getItemId());
            if ($item === null) {
                continue;
            }

            // Idempotency check: skip if an assignment already exists for this user + item in this workspace.
            $existing = $this->em->getRepository(AssignmentEntity::class)->findOneBy([
                'workspace' => $workspace,
                'user' => $user,
                $item instanceof CourseEntity ? 'course' : 'path' => $item,
            ]);
            if ($existing !== null) {
                continue;
            }

            $dueOn = $rule->getDueDays() !== null
                ? (new DateTimeImmutable())->modify('+' . $rule->getDueDays() . ' days')
                : null;

            $assignment = new AssignmentEntity(
                $workspace,
                $rule->getCreatedBy() ?? $assigner,
                $item,
                $user,
                $dueOn,
                true,
            );
            $this->em->persist($assignment);
            $created++;
        }

        if ($created > 0) {
            $this->em->flush();
        }

        return $created;
    }

    private function resolvePublishedItem(
        WorkspaceEntity $workspace,
        string $kind,
        Id $itemId,
    ): CourseEntity|LearningPathEntity|null {
        if ($kind === OnboardingRuleEntity::KIND_COURSE) {
            $course = $this->em->find(CourseEntity::class, $itemId);
            if (
                $course !== null
                && $course->getWorkspace()->getId()->equals($workspace->getId())
                && $course->getStatus() === CourseEntity::PUBLISHED
            ) {
                return $course;
            }

            return null;
        }

        $path = $this->em->find(LearningPathEntity::class, $itemId);
        if (
            $path !== null
            && $path->getWorkspace()->getId()->equals($workspace->getId())
            && $path->getStatus() === CourseEntity::PUBLISHED
        ) {
            return $path;
        }

        return null;
    }

    /** @return array<string,mixed> */
    private function describe(OnboardingRuleEntity $rule): array
    {
        $title = '';
        if ($rule->getItemKind() === OnboardingRuleEntity::KIND_COURSE) {
            $c = $this->em->find(CourseEntity::class, $rule->getItemId());
            $title = $c?->getTitle() ?? '';
        } else {
            $p = $this->em->find(LearningPathEntity::class, $rule->getItemId());
            $title = $p?->getTitle() ?? '';
        }

        return [
            'id' => (string) $rule->getId(),
            'team_id' => $rule->getTeam() !== null ? (string) $rule->getTeam()->getId() : null,
            'team_name' => $rule->getTeam()?->getName()->value,
            'item_kind' => $rule->getItemKind(),
            'item_id' => (string) $rule->getItemId(),
            'item_title' => $title,
            'due_days' => $rule->getDueDays(),
            'active' => $rule->isActive(),
            'created_at' => $rule->getCreatedAt()->getTimestamp(),
        ];
    }
}
