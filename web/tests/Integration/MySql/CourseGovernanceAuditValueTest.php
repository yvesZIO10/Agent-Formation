<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Conversation\Application\Tools\GetValueReportTool;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\ParameterType;
use Learning\Application\AuditDossier;
use Learning\Application\Certificates;
use Learning\Domain\Entities\LessonEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.2: Integration tests for course review schedules, Enterprise formal approval workflow
 * (immutable decision log + mandatory rejection reason), Pro/Enterprise PDF & CSV Audit Dossier
 * (with CSV Formula Injection protection + security headers), Value Dashboard C1 & `get_value_report`.
 */
final class CourseGovernanceAuditValueTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $entCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('gov-std-co');
        $this->proCompany = $this->company('gov-pro-co');
        $this->entCompany = $this->company('gov-ent-co');
        $this->otherCompany = $this->company('gov-other-co');

        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->entCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
    }

    public function testPlanTierGuardsAndRoleBoundaries(): void
    {
        [$stdCourseId] = $this->createPublishedCourse($this->stdCompany, 'Procédure Standard');
        [$proCourseId] = $this->createPublishedCourse($this->proCompany, 'Procédure Pro');

        // 1. Standard tier: review schedule works (Unix timestamp), Value Dashboard works for creator,
        //    but Learner is strictly forbidden (403) on Value Dashboard!
        $dueTs = time() + 86400 * 30;
        $sched = $this->api(
            'PATCH',
            "/api/workspaces/{$this->stdCompany->id()}/courses/{$stdCourseId}/review-schedule",
            $this->stdCompany->creator,
            ['review_due_at' => $dueTs, 'review_interval_days' => 90],
        );
        self::assertSame(200, $sched['status'], json_encode($sched));
        self::assertSame($dueTs, $sched['body']['data']['review_due_at']);
        self::assertSame(90, $sched['body']['data']['review_interval_days']);
        self::assertFalse($sched['body']['data']['review_overdue']);

        $valCreator = $this->api('GET', "/api/workspaces/{$this->stdCompany->id()}/value-report?period=90d", $this->stdCompany->creator);
        self::assertSame(200, $valCreator['status']);
        self::assertFalse($valCreator['body']['data']['entitlements']['audit_export']);
        self::assertFalse($valCreator['body']['data']['entitlements']['approval_workflow']);
        self::assertIsInt($valCreator['body']['data']['generated_at']);

        $valLearner = $this->api('GET', "/api/workspaces/{$this->stdCompany->id()}/value-report", $this->stdCompany->learner);
        self::assertSame(403, $valLearner['status']);

        // 2. Standard tier blocks Audit PDF / CSV (403 feature_not_included) AND Approval workflow (403).
        $stdCsv = $this->request('GET', "/api/workspaces/{$this->stdCompany->id()}/audit-dossier.csv", $this->stdCompany->owner);
        self::assertSame(403, $stdCsv->getStatusCode());
        self::assertSame('feature_not_included', json_decode((string) $stdCsv->getBody(), true)['code'] ?? null);

        $stdPdf = $this->request('GET', "/api/workspaces/{$this->stdCompany->id()}/audit-dossier.pdf", $this->stdCompany->owner);
        self::assertSame(403, $stdPdf->getStatusCode());
        self::assertSame('feature_not_included', json_decode((string) $stdPdf->getBody(), true)['code'] ?? null);

        $stdApp = $this->api('POST', "/api/workspaces/{$this->stdCompany->id()}/courses/{$stdCourseId}/approvals", $this->stdCompany->creator, []);
        self::assertSame(403, $stdApp['status']);
        self::assertSame('feature_not_included', $stdApp['body']['code'] ?? null);

        // 3. Pro tier blocks Approval workflow (Enterprise only -> 403 feature_not_included).
        $proApp = $this->api('POST', "/api/workspaces/{$this->proCompany->id()}/courses/{$proCourseId}/approvals", $this->proCompany->creator, []);
        self::assertSame(403, $proApp['status']);
        self::assertSame('feature_not_included', $proApp['body']['code'] ?? null);
    }

    public function testProAuditDossierPdfAndCsvFormulaInjectionProtection(): void
    {
        // Craft a course title starting with '=' to test CSV Formula Injection neutralization!
        [$courseId, $lessonId] = $this->createPublishedCourse($this->proCompany, '=CMD|"/C calc"!A0 Formation');

        // Learner completes course -> generates valid certificate.
        $done = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/progress", $this->proCompany->learner, ['completed' => true]);
        self::assertSame(200, $done['status']);
        $this->service(Certificates::class)->deliver();

        $mine = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/certificates/mine", $this->proCompany->learner);
        self::assertSame(200, $mine['status']);
        self::assertCount(1, $mine['body']['data'] ?? [], 'A real certificate must be issued before audit export');
        $certCode = (string) $mine['body']['data'][0]['code'];

        // Creator (non-manager) cannot download Audit Dossier (403).
        $creatorCsv = $this->request('GET', "/api/workspaces/{$this->proCompany->id()}/audit-dossier.csv", $this->proCompany->creator);
        self::assertSame(403, $creatorCsv->getStatusCode());

        // Owner downloads CSV -> 200, security headers, formula cell prefixed with single quote, real certificate present, French statuses.
        $csvRes = $this->request('GET', "/api/workspaces/{$this->proCompany->id()}/audit-dossier.csv", $this->proCompany->owner);
        self::assertSame(200, $csvRes->getStatusCode());
        self::assertStringContainsString('text/csv', $csvRes->getHeaderLine('Content-Type'));
        self::assertSame('no-store, private', $csvRes->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $csvRes->getHeaderLine('X-Content-Type-Options'));
        $csvBody = (string) $csvRes->getBody();
        self::assertStringContainsString("'=CMD|", $csvBody);
        self::assertStringContainsString($certCode, $csvBody);
        self::assertStringContainsString('Aucune / À jour', $csvBody);

        // Unit check on all dangerous CSV prefixes (including leading newline)
        self::assertSame("'=1+1", AuditDossier::sanitizeCsvCell('=1+1'));
        self::assertSame("'+1+1", AuditDossier::sanitizeCsvCell('+1+1'));
        self::assertSame("'-2+3", AuditDossier::sanitizeCsvCell('-2+3'));
        self::assertSame("'@SUM(A1:A2)", AuditDossier::sanitizeCsvCell('@SUM(A1:A2)'));
        self::assertSame("'\tcmd", AuditDossier::sanitizeCsvCell("\tcmd"));
        self::assertSame("'\n=CMD()", AuditDossier::sanitizeCsvCell("\n=CMD()"));
        self::assertSame('Normal text', AuditDossier::sanitizeCsvCell('Normal text'));

        // Owner downloads PDF -> 200, valid %PDF header, security headers.
        $pdfRes = $this->request('GET', "/api/workspaces/{$this->proCompany->id()}/audit-dossier.pdf", $this->proCompany->owner);
        self::assertSame(200, $pdfRes->getStatusCode());
        self::assertSame('application/pdf', $pdfRes->getHeaderLine('Content-Type'));
        self::assertSame('no-store, private', $pdfRes->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $pdfRes->getHeaderLine('X-Content-Type-Options'));
        self::assertStringStartsWith('%PDF-', (string) $pdfRes->getBody());
    }

    public function testEnterpriseApprovalWorkflowImmutabilityCrossTenantAndChatTool(): void
    {
        [$courseId] = $this->createPublishedCourse($this->entCompany, 'Conformité ISO 27001');

        // 1. Creator submits for approval (201).
        $req1 = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals",
            $this->entCompany->creator,
            ['note' => 'Prêt pour revue conformité'],
        );
        self::assertSame(201, $req1['status'], json_encode($req1));
        $aid1 = (string) $req1['body']['data']['approval']['id'];
        self::assertSame('pending', $req1['body']['data']['approval']['status']);
        self::assertSame('pending', $req1['body']['data']['governance']['approval_status']);

        // 2. Duplicate pending request is refused (409).
        $dup = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals",
            $this->entCompany->creator,
            [],
        );
        self::assertSame(409, $dup['status']);

        // 3. Creator (non-manager) cannot decide approval (403).
        $creatorDecide = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals/{$aid1}/decide",
            $this->entCompany->creator,
            ['decision' => 'approved'],
        );
        self::assertSame(403, $creatorDecide['status']);

        // 4. Owner rejects WITHOUT reason -> 422.
        $rejEmpty = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals/{$aid1}/decide",
            $this->entCompany->owner,
            ['decision' => 'rejected', 'note' => '   '],
        );
        self::assertSame(422, $rejEmpty['status']);

        // 5. Owner rejects WITH reason -> 200, immutable!
        $rejOk = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals/{$aid1}/decide",
            $this->entCompany->owner,
            ['decision' => 'rejected', 'note' => 'Ajouter le contrôle des accès'],
        );
        self::assertSame(200, $rejOk['status']);
        self::assertSame('rejected', $rejOk['body']['data']['approval']['status']);
        self::assertSame('Ajouter le contrôle des accès', $rejOk['body']['data']['approval']['decision_note']);
        self::assertIsInt($rejOk['body']['data']['approval']['decided_at']);

        // 6. Attempting to re-decide the rejected approval fails (409 immutable).
        $reDecide = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals/{$aid1}/decide",
            $this->entCompany->owner,
            ['decision' => 'approved'],
        );
        self::assertSame(409, $reDecide['status']);

        // 7. Creator submits new request -> Owner approves -> history keeps BOTH immutable rows!
        $req2 = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals",
            $this->entCompany->creator,
            ['note' => 'Contrôle des accès ajouté'],
        );
        self::assertSame(201, $req2['status']);
        $aid2 = (string) $req2['body']['data']['approval']['id'];

        $appOk = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals/{$aid2}/decide",
            $this->entCompany->owner,
            ['decision' => 'approved', 'note' => 'Validé pour audit annuel'],
        );
        self::assertSame(200, $appOk['status']);
        self::assertSame('approved', $appOk['body']['data']['governance']['approval_status']);
        self::assertIsInt($appOk['body']['data']['governance']['approved_at']);

        $hist = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals", $this->entCompany->creator);
        self::assertSame(200, $hist['status']);
        self::assertCount(2, $hist['body']['data']['approvals'] ?? []);

        // 8. Cross-tenant isolation: another workspace gets 404 on approvals, value-report, and audit-dossier.
        $crossApp = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/courses/{$courseId}/approvals", $this->otherCompany->owner);
        self::assertSame(404, $crossApp['status']);
        $crossVal = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/value-report", $this->otherCompany->owner);
        self::assertSame(404, $crossVal['status']);
        $crossCsv = $this->request('GET', "/api/workspaces/{$this->entCompany->id()}/audit-dossier.csv", $this->otherCompany->owner);
        self::assertSame(404, $crossCsv->getStatusCode());

        // 9. Chat tool `get_value_report` returns real workspace metrics for creator.
        $ws = $this->em()->find(WorkspaceEntity::class, $this->entCompany->workspace->getId());
        $creator = $this->em()->find(UserEntity::class, $this->entCompany->creator->getId());
        self::assertNotNull($ws);
        self::assertNotNull($creator);
        $conv = new ConversationEntity($ws, $creator);
        $this->em()->persist($conv);
        $this->em()->flush();

        $tool = $this->service(GetValueReportTool::class);
        $report = $tool->call($conv, $creator, ['period' => '30d']);
        self::assertSame('30d', $report['period']);
        self::assertSame(1, $report['compliance']['approvals_approved']);
        self::assertTrue($report['entitlements']['audit_export']);
        self::assertTrue($report['entitlements']['approval_workflow']);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private function api(string $method, string $path, UserEntity $user, array $body = []): array
    {
        $response = $this->request($method, $path, $user, $body);
        $decoded = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    private function subscribePlan(WorkspaceEntity $workspace, string $tier): void
    {
        $ws = $this->em()->find(WorkspaceEntity::class, $workspace->getId());
        self::assertNotNull($ws);

        $plan = new PlanEntity(new Title('Plan ' . $tier), new Price(10000), BillingCycle::MONTHLY);
        $plan->setTier($tier);
        $this->em()->persist($plan);

        $snapshot = $plan->getSnapshot();
        $sub = new SubscriptionEntity($ws, $snapshot);
        $sub->grantPeriod(30);
        $this->em()->persist($sub);
        $ws->subscribe($sub);
        $this->em()->flush();

        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET tier = ? WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($snapshot);
    }

    /** @return array{0:string,1:string} */
    private function createPublishedCourse(Company $company, string $title): array
    {
        $created = $this->api('POST', "/api/workspaces/{$company->id()}/courses", $company->creator, ['title' => $title]);
        self::assertSame(201, $created['status'], json_encode($created));
        $courseId = (string) $created['body']['data']['id'];
        $sectionId = (string) $created['body']['data']['sections'][0]['id'];

        $add1 = $this->api('POST', "/api/workspaces/{$company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons", $company->creator, [
            'type' => LessonEntity::TEXT,
            'title' => 'Leçon 1 — Procédure',
            'body' => 'Contenu de conformité.',
        ]);
        self::assertSame(201, $add1['status'], json_encode($add1));
        $lessonId = (string) $add1['body']['data']['sections'][0]['lessons'][0]['id'];

        $pub = $this->api('PATCH', "/api/workspaces/{$company->id()}/courses/{$courseId}", $company->creator, ['status' => 'published']);
        self::assertSame(200, $pub['status'], json_encode($pub));

        return [$courseId, $lessonId];
    }
}
