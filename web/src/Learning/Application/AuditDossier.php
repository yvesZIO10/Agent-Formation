<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\PlanEntitlements;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.2: Compliance Audit Dossier exporter (Pro & Enterprise tiers).
 * Generates structured audit data, Formula-Injection-safe CSV, and Brand-Kit PDF via `StudioPdfRenderer`.
 */
final class AuditDossier
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private StudioPdfRenderer $pdfRenderer,
    ) {
    }

    /**
     * Collects the complete workspace-scoped audit snapshot (optionally filtered to one course).
     *
     * @return array<string,mixed>
     */
    public function collect(WorkspaceEntity $workspace, ?string $courseId = null): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_AUDIT_EXPORT);

        $wsBin = $workspace->getId()->getValue()->getBytes();
        $courseFilter = null;
        if ($courseId !== null && trim($courseId) !== '') {
            if (!Uuid::isValid($courseId)) {
                throw new InvalidArgumentException('Formation introuvable.');
            }
            $course = $this->em->find(CourseEntity::class, new Id($courseId));
            if ($course === null || !$course->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new InvalidArgumentException('Formation introuvable.');
            }
            $courseFilter = $course;
        }

        $courses = $courseFilter !== null
            ? [$courseFilter]
            : $this->em->getRepository(CourseEntity::class)->findBy(
                ['workspace' => $workspace],
                ['updatedAt' => 'DESC'],
                200,
            );

        $conn = $this->em->getConnection();
        $courseIdsBin = array_map(static fn(CourseEntity $c): string => $c->getId()->getValue()->getBytes(), $courses);

        $courseRows = [];
        $totalCerts = 0;
        $totalDeltasPending = 0;
        $totalDeltasCompleted = 0;
        $totalReviewOverdue = 0;

        foreach ($courses as $course) {
            $cBin = $course->getId()->getValue()->getBytes();
            $freshness = $course->freshness();
            $gov = $course->governance();
            if ($gov['review_overdue']) {
                $totalReviewOverdue++;
            }

            $enrolled = (int) $conn->fetchOne(
                'SELECT COUNT(*) FROM enrollment WHERE workspace_id = ? AND course_id = ?',
                [$wsBin, $cBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $completed = (int) $conn->fetchOne(
                'SELECT COUNT(*) FROM enrollment WHERE workspace_id = ? AND course_id = ? AND completed_at IS NOT NULL',
                [$wsBin, $cBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $certsCount = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM certificate WHERE workspace_id = ? AND item_kind = 'course' AND item_id = ? AND revoked_at IS NULL",
                [$wsBin, $cBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $deltasPending = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM delta_assignment WHERE workspace_id = ? AND course_id = ? AND status = 'pending'",
                [$wsBin, $cBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $deltasCompleted = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM delta_assignment WHERE workspace_id = ? AND course_id = ? AND status = 'completed'",
                [$wsBin, $cBin],
                [ParameterType::BINARY, ParameterType::BINARY],
            );

            $totalCerts += $certsCount;
            $totalDeltasPending += $deltasPending;
            $totalDeltasCompleted += $deltasCompleted;

            $courseRows[] = [
                'id' => (string) $course->getId(),
                'title' => ProviderNames::hide($course->getTitle()),
                'status' => $course->getStatus(),
                'version_label' => $freshness['version_label'],
                'freshness_status' => $freshness['status'],
                'updated_at' => $freshness['updated_at'],
                'review_due_at' => $gov['review_due_at'],
                'review_overdue' => $gov['review_overdue'],
                'approval_status' => $gov['approval_status'],
                'approved_at' => $gov['approved_at'],
                'approved_by_name' => $gov['approved_by_name'],
                'enrolled' => $enrolled,
                'completed' => $completed,
                'certificates' => $certsCount,
                'deltas_pending' => $deltasPending,
                'deltas_completed' => $deltasCompleted,
            ];
        }

        // Fetch recent certificates (strictly workspace-scoped)
        $certSql = <<<'SQL'
            SELECT c.code, c.item_id, c.version_number, c.issued_at, c.revoked_at,
                   co.title AS course_title,
                   u.first_name, u.last_name, u.email
            FROM certificate c
            LEFT JOIN course co ON co.id = c.item_id AND co.workspace_id = c.workspace_id
            LEFT JOIN `user` u ON u.id = c.user_id
            WHERE c.workspace_id = ? AND c.item_kind = 'course'
        SQL;
        $certParams = [$wsBin];
        $certTypes = [ParameterType::BINARY];
        if ($courseFilter !== null) {
            $certSql .= ' AND c.item_id = ?';
            $certParams[] = $courseFilter->getId()->getValue()->getBytes();
            $certTypes[] = ParameterType::BINARY;
        }
        $certSql .= ' ORDER BY c.issued_at DESC LIMIT 500';

        $certRows = [];
        foreach ($conn->fetchAllAssociative($certSql, $certParams, $certTypes) as $r) {
            $learner = trim((string) ($r['first_name'] ?? '') . ' ' . (string) ($r['last_name'] ?? ''));
            if ($learner === '') {
                $learner = (string) ($r['email'] ?? 'Apprenant');
            }
            $certRows[] = [
                'code' => (string) ($r['code'] ?? ''),
                'course_title' => ProviderNames::hide((string) ($r['course_title'] ?? '')),
                'learner_name' => $learner,
                'learner_email' => (string) ($r['email'] ?? ''),
                'version_number' => (int) ($r['version_number'] ?? 1),
                'issued_at' => self::toUnixTimestamp($r['issued_at'] ?? null),
                'revoked' => $r['revoked_at'] !== null,
            ];
        }

        // Fetch immutable approval log (strictly workspace-scoped)
        $appSql = <<<'SQL'
            SELECT a.id, a.version_number, a.status, a.requested_at, a.request_note,
                   a.decided_at, a.decision_note,
                   co.title AS course_title,
                   req.first_name AS req_first, req.last_name AS req_last, req.email AS req_email,
                   dec_u.first_name AS dec_first, dec_u.last_name AS dec_last, dec_u.email AS dec_email
            FROM course_approval a
            INNER JOIN course co ON co.id = a.course_id AND co.workspace_id = a.workspace_id
            LEFT JOIN `user` req ON req.id = a.requested_by_id
            LEFT JOIN `user` dec_u ON dec_u.id = a.decided_by_id
            WHERE a.workspace_id = ?
        SQL;
        $appParams = [$wsBin];
        $appTypes = [ParameterType::BINARY];
        if ($courseFilter !== null) {
            $appSql .= ' AND a.course_id = ?';
            $appParams[] = $courseFilter->getId()->getValue()->getBytes();
            $appTypes[] = ParameterType::BINARY;
        }
        $appSql .= ' ORDER BY a.requested_at DESC LIMIT 200';

        $approvalRows = [];
        foreach ($conn->fetchAllAssociative($appSql, $appParams, $appTypes) as $r) {
            $reqName = trim((string) ($r['req_first'] ?? '') . ' ' . (string) ($r['req_last'] ?? '')) ?: (string) ($r['req_email'] ?? '');
            $decName = trim((string) ($r['dec_first'] ?? '') . ' ' . (string) ($r['dec_last'] ?? '')) ?: (string) ($r['dec_email'] ?? '');
            $approvalRows[] = [
                'id' => is_string($r['id']) && strlen($r['id']) === 16 ? Uuid::fromBytes($r['id'])->toString() : (string) $r['id'],
                'course_title' => ProviderNames::hide((string) ($r['course_title'] ?? '')),
                'version_number' => (int) ($r['version_number'] ?? 1),
                'status' => (string) ($r['status'] ?? ''),
                'requested_by' => $reqName,
                'requested_at' => isset($r['requested_at']) ? (new DateTimeImmutable((string) $r['requested_at']))->getTimestamp() : null,
                'request_note' => $r['request_note'] !== null ? ProviderNames::hide((string) $r['request_note']) : null,
                'decided_by' => $decName !== '' ? $decName : null,
                'decided_at' => $r['decided_at'] !== null ? (new DateTimeImmutable((string) $r['decided_at']))->getTimestamp() : null,
                'decision_note' => $r['decision_note'] !== null ? ProviderNames::hide((string) $r['decision_note']) : null,
            ];
        }

        return [
            'workspace_name' => $workspace->getName()->value,
            'generated_at' => (new DateTimeImmutable())->getTimestamp(),
            'summary' => [
                'courses_count' => count($courseRows),
                'certificates_valid' => $totalCerts,
                'deltas_completed' => $totalDeltasCompleted,
                'deltas_pending' => $totalDeltasPending,
                'reviews_overdue' => $totalReviewOverdue,
                'approvals_count' => count($approvalRows),
            ],
            'courses' => $courseRows,
            'certificates' => $certRows,
            'approvals' => $approvalRows,
            'course_ids_count' => count($courseIdsBin),
        ];
    }

    /**
     * Generates a UTF-8 CSV audit dossier with strict CSV Formula Injection protection.
     */
    public function exportCsv(WorkspaceEntity $workspace, ?string $courseId = null): string
    {
        $data = $this->collect($workspace, $courseId);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        // UTF-8 BOM for clean Excel / LibreOffice opening in French locales
        fwrite($stream, "\xEF\xBB\xBF");

        $writeRow = static function (array $cells) use ($stream): void {
            $safe = array_map(static fn(mixed $v): string => self::sanitizeCsvCell((string) $v), $cells);
            fputcsv($stream, $safe, ';', '"', '\\');
        };

        $writeRow(['SECTION', 'FORMATION', 'VERSION', 'STATUT', 'APPRENANT / ACTEUR', 'CODE / DÉCISION', 'DATE', 'NOTES / DÉTAILS']);

        foreach ($data['courses'] as $c) {
            $writeRow([
                'FORMATION',
                $c['title'],
                $c['version_label'],
                self::approvalLabelFr((string) $c['approval_status']) . ' / ' . self::freshnessLabelFr((string) $c['freshness_status']),
                $c['approved_by_name'] ?? '',
                sprintf('%d cert. · %d/%d delta', $c['certificates'], $c['deltas_completed'], $c['deltas_completed'] + $c['deltas_pending']),
                $c['review_due_at'] ? date('Y-m-d', (int) $c['review_due_at']) : '',
                $c['review_overdue'] ? 'Revue échue' : 'Conforme',
            ]);
        }

        foreach ($data['certificates'] as $cert) {
            $writeRow([
                'ATTESTATION',
                $cert['course_title'],
                'v' . $cert['version_number'],
                $cert['revoked'] ? 'Révoquée' : 'Valide',
                $cert['learner_name'] . ($cert['learner_email'] !== '' ? ' <' . $cert['learner_email'] . '>' : ''),
                $cert['code'],
                $cert['issued_at'] ? date('Y-m-d H:i', (int) $cert['issued_at']) : '',
                '',
            ]);
        }

        foreach ($data['approvals'] as $app) {
            $statusFr = self::approvalLabelFr((string) $app['status']);
            $writeRow([
                'APPROBATION',
                $app['course_title'],
                'v' . $app['version_number'],
                $statusFr,
                ($app['requested_by'] !== '' ? 'Demande: ' . $app['requested_by'] : '')
                    . ($app['decided_by'] ? ' · Décision: ' . $app['decided_by'] : ''),
                $statusFr,
                $app['decided_at']
                    ? date('Y-m-d H:i', (int) $app['decided_at'])
                    : ($app['requested_at'] ? date('Y-m-d H:i', (int) $app['requested_at']) : ''),
                trim((string) ($app['decision_note'] ?? $app['request_note'] ?? '')),
            ]);
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * Generates a Brand-Kit A4 PDF audit dossier via `StudioPdfRenderer`.
     */
    public function exportPdf(WorkspaceEntity $workspace, ?string $courseId = null): string
    {
        $data = $this->collect($workspace, $courseId);

        return $this->pdfRenderer->renderAuditDossier($workspace, $data);
    }

    /**
     * Neutralizes spreadsheet Formula Injection (`=`, `+`, `-`, `@`, `\t`, `\r`, `\n`) in CSV cells.
     */
    public static function sanitizeCsvCell(string $value): string
    {
        $clean = str_replace("\0", '', $value);
        if ($clean === '') {
            return '';
        }
        $first = $clean[0];
        $trimmedFirst = ltrim($clean, " \t\r\n")[0] ?? '';
        $dangerous = ['=', '+', '-', '@', "\t", "\r"];
        if (in_array($first, $dangerous, true) || in_array($trimmedFirst, $dangerous, true)) {
            return "'" . $clean;
        }

        return $clean;
    }

    private static function toUnixTimestamp(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            return (int) $raw;
        }

        return (new DateTimeImmutable((string) $raw))->getTimestamp();
    }

    private static function approvalLabelFr(string $status): string
    {
        return match ($status) {
            'approved' => 'Approuvée',
            'pending' => 'En attente',
            'rejected' => 'Rejetée',
            default => 'Aucune',
        };
    }

    private static function freshnessLabelFr(string $status): string
    {
        return match ($status) {
            'fresh' => 'À jour',
            'aging' => 'À revoir',
            'stale' => 'Obsolète',
            default => $status,
        };
    }
}
