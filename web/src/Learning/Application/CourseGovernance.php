<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\PlanEntitlements;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseApprovalEntity;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.2: Course review scheduling (all tiers) and immutable formal approval workflow
 * (Enterprise tier via `PlanEntitlements::FEATURE_APPROVAL_WORKFLOW`).
 */
final class CourseGovernance
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
    ) {
    }

    /**
     * Sets or clears a course's review due date and optional recurring interval (in days).
     *
     * @return array{
     *     review_due_at:?int,
     *     review_overdue:bool,
     *     review_interval_days:?int,
     *     approval_status:string,
     *     approved_at:?int,
     *     approved_by_name:?string
     * }
     */
    public function setReviewSchedule(
        WorkspaceEntity $workspace,
        string $courseId,
        ?int $reviewDueAtUnix,
        ?int $intervalDays,
    ): array {
        $course = $this->findCourse($workspace, $courseId);

        $dueAt = null;
        if ($reviewDueAtUnix !== null) {
            if ($reviewDueAtUnix <= 0) {
                throw new InvalidArgumentException('Date de revue invalide.');
            }
            $dueAt = (new DateTimeImmutable())->setTimestamp($reviewDueAtUnix);
        }

        $course->scheduleReview($dueAt, $intervalDays);
        $this->em->flush();

        return $course->governance();
    }

    /**
     * Lists immutable approval records for a course (most recent first).
     *
     * @return array{
     *     entitled:bool,
     *     required_tier:string,
     *     governance:array<string,mixed>,
     *     approvals:list<array<string,mixed>>
     * }
     */
    public function listApprovals(WorkspaceEntity $workspace, string $courseId): array
    {
        $course = $this->findCourse($workspace, $courseId);
        $rows = $this->em->getRepository(CourseApprovalEntity::class)->findBy(
            ['workspace' => $workspace, 'course' => $course],
            ['requestedAt' => 'DESC'],
            50,
        );

        return [
            'entitled' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_APPROVAL_WORKFLOW),
            'required_tier' => PlanEntitlements::requiredTierFor(PlanEntitlements::FEATURE_APPROVAL_WORKFLOW),
            'governance' => $course->governance(),
            'approvals' => array_map([$this, 'describeApproval'], $rows),
        ];
    }

    /**
     * Submits a course for formal approval (Enterprise tier only).
     *
     * @return array{approval:array<string,mixed>,governance:array<string,mixed>}
     */
    public function requestApproval(
        WorkspaceEntity $workspace,
        UserEntity $requester,
        string $courseId,
        ?string $note = null,
    ): array {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_APPROVAL_WORKFLOW);
        $course = $this->findCourse($workspace, $courseId);

        $existingPending = $this->em->getRepository(CourseApprovalEntity::class)->findOneBy([
            'workspace' => $workspace,
            'course' => $course,
            'status' => CourseApprovalEntity::STATUS_PENDING,
        ]);
        if ($existingPending !== null) {
            throw new DomainException('Une demande d’approbation est déjà en attente pour cette formation.');
        }

        $approval = new CourseApprovalEntity($workspace, $course, $requester, $note);
        $course->markApprovalPending();
        $this->em->persist($approval);
        $this->em->flush();

        return [
            'approval' => $this->describeApproval($approval),
            'governance' => $course->governance(),
        ];
    }

    /**
     * Approves or rejects a pending approval request immutably (Enterprise tier, manager/owner only).
     * Rejection requires a non-empty reason (`$note`).
     *
     * @return array{approval:array<string,mixed>,governance:array<string,mixed>}
     */
    public function decideApproval(
        WorkspaceEntity $workspace,
        UserEntity $decider,
        string $courseId,
        string $approvalId,
        string $decision,
        ?string $note = null,
    ): array {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_APPROVAL_WORKFLOW);
        $course = $this->findCourse($workspace, $courseId);

        $approval = $this->findApproval($workspace, $course, $approvalId);
        if (!$approval->isPending()) {
            throw new DomainException('Cette demande d’approbation a déjà été tranchée et est immuable.');
        }

        $normalized = strtolower(trim($decision));
        if ($normalized === CourseApprovalEntity::STATUS_APPROVED) {
            $approval->approve($decider, $note);
            $course->markApproved($decider);
        } elseif ($normalized === CourseApprovalEntity::STATUS_REJECTED) {
            $approval->reject($decider, (string) $note);
            $course->markRejected();
        } else {
            throw new InvalidArgumentException('Décision invalide : choisissez "approved" ou "rejected".');
        }

        $this->em->flush();

        return [
            'approval' => $this->describeApproval($approval),
            'governance' => $course->governance(),
        ];
    }

    private function findCourse(WorkspaceEntity $workspace, string $courseId): CourseEntity
    {
        if (!Uuid::isValid($courseId)) {
            throw new InvalidArgumentException('Formation introuvable.');
        }

        $course = $this->em->find(CourseEntity::class, new Id($courseId));
        if ($course === null || !$course->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Formation introuvable.');
        }

        return $course;
    }

    private function findApproval(
        WorkspaceEntity $workspace,
        CourseEntity $course,
        string $approvalId,
    ): CourseApprovalEntity {
        if (!Uuid::isValid($approvalId)) {
            throw new InvalidArgumentException('Demande d’approbation introuvable.');
        }

        $approval = $this->em->find(CourseApprovalEntity::class, new Id($approvalId));
        if (
            $approval === null
            || !$approval->getWorkspace()->getId()->equals($workspace->getId())
            || !$approval->getCourse()->getId()->equals($course->getId())
        ) {
            throw new InvalidArgumentException('Demande d’approbation introuvable.');
        }

        return $approval;
    }

    /** @return array<string,mixed> */
    private function describeApproval(CourseApprovalEntity $a): array
    {
        return [
            'id' => (string) $a->getId(),
            'course_id' => (string) $a->getCourse()->getId(),
            'version_number' => $a->getVersionNumber(),
            'status' => $a->getStatus(),
            'requested_by_name' => self::userName($a->getRequestedBy()),
            'requested_at' => $a->getRequestedAt()->getTimestamp(),
            'request_note' => $a->getRequestNote(),
            'decided_by_name' => self::userName($a->getDecidedBy()),
            'decided_at' => $a->getDecidedAt()?->getTimestamp(),
            'decision_note' => $a->getDecisionNote(),
        ];
    }

    private static function userName(?UserEntity $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $name = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);

        return $name !== '' ? $name : $user->getEmail()->value;
    }
}
