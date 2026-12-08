<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\PlanEntitlements;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Shared\Domain\ProviderNames;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.2 (Brief C1): Value Dashboard & ROI reporting for workspace creators/managers.
 * Strictly workspace-scoped, never exposed to learners, and always sanitized through `ProviderNames::hide()`.
 */
final class ValueDashboard
{
    public const PERIODS = ['30d', '90d', '365d', 'all'];

    /** Transparent, conservative estimation factors (in hours). */
    private const HOURS_PER_TUTORIAL = 2.5;
    private const HOURS_PER_SIMULATION = 1.0;
    private const HOURS_PER_SOP = 1.5;
    private const HOURS_PER_ANSWERED_QUESTION = 0.25;

    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
    ) {
    }

    /**
     * Computes the workspace Value & Governance report for a given period (`30d` | `90d` | `365d` | `all`).
     *
     * @return array<string,mixed>
     */
    public function report(WorkspaceEntity $workspace, string $period = '90d'): array
    {
        $period = in_array($period, self::PERIODS, true) ? $period : '90d';
        $now = new DateTimeImmutable();
        $since = match ($period) {
            '30d' => $now->modify('-30 days'),
            '90d' => $now->modify('-90 days'),
            '365d' => $now->modify('-365 days'),
            default => null,
        };
        $sinceStr = $since?->format('Y-m-d H:i:s');
        $wsBin = $workspace->getId()->getValue()->getBytes();
        $conn = $this->em->getConnection();

        // 1. Course portfolio freshness & governance counts
        $courses = $this->em->getRepository(CourseEntity::class)->findBy(['workspace' => $workspace]);
        $publishedCount = 0;
        $freshCount = 0;
        $agingCount = 0;
        $staleCount = 0;
        $reviewOverdueCount = 0;
        $approvalsPending = 0;
        $approvalsApproved = 0;

        foreach ($courses as $c) {
            if ($c->getStatus() === CourseEntity::PUBLISHED) {
                $publishedCount++;
            }
            $f = $c->freshness();
            if ($f['status'] === 'fresh') {
                $freshCount++;
            } elseif ($f['status'] === 'aging') {
                $agingCount++;
            } else {
                $staleCount++;
            }
            $g = $c->governance();
            if ($g['review_overdue']) {
                $reviewOverdueCount++;
            }
            if ($g['approval_status'] === CourseEntity::APPROVAL_PENDING) {
                $approvalsPending++;
            } elseif ($g['approval_status'] === CourseEntity::APPROVAL_APPROVED) {
                $approvalsApproved++;
            }
        }

        // 2. Enrollments, completions, active learners, certificates
        $enrollParams = [$wsBin];
        $enrollTypes = [ParameterType::BINARY];
        $dateClause = '';
        if ($sinceStr !== null) {
            $dateClause = ' AND started_at >= ?';
            $enrollParams[] = $sinceStr;
            $enrollTypes[] = ParameterType::STRING;
        }
        $enrollments = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM enrollment WHERE workspace_id = ?' . $dateClause,
            $enrollParams,
            $enrollTypes,
        );
        $completions = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM enrollment WHERE workspace_id = ? AND completed_at IS NOT NULL'
            . ($sinceStr !== null ? ' AND completed_at >= ?' : ''),
            $enrollParams,
            $enrollTypes,
        );
        $activeLearners = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT user_id) FROM enrollment WHERE workspace_id = ?' . $dateClause,
            $enrollParams,
            $enrollTypes,
        );

        $certParams = [$wsBin];
        $certTypes = [ParameterType::BINARY];
        $certDateClause = '';
        if ($since !== null) {
            $certDateClause = ' AND issued_at >= ?';
            $certParams[] = $since->getTimestamp();
            $certTypes[] = ParameterType::INTEGER;
        }
        $certsIssued = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM certificate WHERE workspace_id = ? AND revoked_at IS NULL' . $certDateClause,
            $certParams,
            $certTypes,
        );

        // 3. Delta recertification & assignments compliance
        $deltasTotal = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM delta_assignment WHERE workspace_id = ?',
            [$wsBin],
            [ParameterType::BINARY],
        );
        $deltasCompleted = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM delta_assignment WHERE workspace_id = ? AND status = 'completed'",
            [$wsBin],
            [ParameterType::BINARY],
        );
        $deltasPending = $deltasTotal - $deltasCompleted;

        $complianceRate = $enrollments > 0
            ? min(100, (int) round(($completions / $enrollments) * 100))
            : ($deltasTotal > 0 ? min(100, (int) round(($deltasCompleted / $deltasTotal) * 100)) : null);

        // 4. Authoring & Support hours saved (Brief C1)
        $tutorialsProduced = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM media_asset WHERE workspace_id = ? AND status = 'ready'"
            . ($sinceStr !== null ? ' AND created_at >= ?' : ''),
            $enrollParams,
            $enrollTypes,
        );
        $simulationsCount = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM lesson WHERE workspace_id = ? AND type = 'simulation'",
            [$wsBin],
            [ParameterType::BINARY],
        );

        $schemaManager = $conn->createSchemaManager();
        $sopCount = 0;
        if ($schemaManager->tablesExist(['kb_item'])) {
            $sopCount = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM kb_item WHERE workspace_id = ? AND kind = 'sop' AND active = 1",
                [$wsBin],
                [ParameterType::BINARY],
            );
        }

        $questionsAnswered = 0;
        $unansweredGaps = 0;
        if ($schemaManager->tablesExist(['learner_question'])) {
            $questionsAnswered = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM learner_question WHERE workspace_id = ? AND status = 'answered'"
                . ($sinceStr !== null ? ' AND created_at >= ?' : ''),
                $enrollParams,
                $enrollTypes,
            );
            $unansweredGaps = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM learner_question WHERE workspace_id = ? AND status = 'unanswered' AND (handled IS NULL OR handled = 'requested')"
                . ($sinceStr !== null ? ' AND created_at >= ?' : ''),
                $enrollParams,
                $enrollTypes,
            );
        }

        $authoringHoursSaved = round(
            ($tutorialsProduced * self::HOURS_PER_TUTORIAL)
            + ($simulationsCount * self::HOURS_PER_SIMULATION)
            + ($sopCount * self::HOURS_PER_SOP),
            1,
        );
        $supportHoursSaved = round($questionsAnswered * self::HOURS_PER_ANSWERED_QUESTION, 1);
        $totalHoursSaved = round($authoringHoursSaved + $supportHoursSaved, 1);

        // 5. Top 5 courses by completions
        $topRows = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT c.title, c.current_version, c.current_minor, c.approval_status,
                       COUNT(e.id) AS enrolled,
                       SUM(CASE WHEN e.completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed
                FROM course c
                LEFT JOIN enrollment e ON e.course_id = c.id AND e.workspace_id = c.workspace_id
                WHERE c.workspace_id = ?
                GROUP BY c.id, c.title, c.current_version, c.current_minor, c.approval_status
                ORDER BY completed DESC, enrolled DESC
                LIMIT 5
            SQL,
            [$wsBin],
            [ParameterType::BINARY],
        );

        $topCourses = [];
        foreach ($topRows as $r) {
            $enr = (int) ($r['enrolled'] ?? 0);
            $comp = (int) ($r['completed'] ?? 0);
            $topCourses[] = [
                'title' => ProviderNames::hide((string) ($r['title'] ?? '')),
                'version_label' => 'v' . ((int) ($r['current_version'] ?? 1)) . '.' . ((int) ($r['current_minor'] ?? 0)),
                'approval_status' => (string) ($r['approval_status'] ?? 'none'),
                'enrolled' => $enr,
                'completed' => $comp,
                'completion_rate' => $enr > 0 ? min(100, (int) round(($comp / $enr) * 100)) : 0,
            ];
        }

        return [
            'period' => $period,
            'generated_at' => $now->getTimestamp(),
            'entitlements' => [
                'audit_export' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_AUDIT_EXPORT),
                'approval_workflow' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_APPROVAL_WORKFLOW),
            ],
            'value' => [
                'total_hours_saved' => $totalHoursSaved,
                'authoring_hours_saved' => $authoringHoursSaved,
                'support_hours_saved' => $supportHoursSaved,
                'tutorials_produced' => $tutorialsProduced,
                'simulations_count' => $simulationsCount,
                'sop_count' => $sopCount,
                'questions_answered' => $questionsAnswered,
                'unanswered_gaps' => $unansweredGaps,
            ],
            'learning' => [
                'courses_total' => count($courses),
                'courses_published' => $publishedCount,
                'active_learners' => $activeLearners,
                'enrollments' => $enrollments,
                'completions' => $completions,
                'completion_rate' => $enrollments > 0 ? min(100, (int) round(($completions / $enrollments) * 100)) : 0,
                'certificates_issued' => $certsIssued,
            ],
            'compliance' => [
                'compliance_rate' => $complianceRate,
                'courses_fresh' => $freshCount,
                'courses_aging' => $agingCount,
                'courses_stale' => $staleCount,
                'reviews_overdue' => $reviewOverdueCount,
                'approvals_pending' => $approvalsPending,
                'approvals_approved' => $approvalsApproved,
                'deltas_completed' => $deltasCompleted,
                'deltas_pending' => $deltasPending,
            ],
            'top_courses' => $topCourses,
        ];
    }
}
