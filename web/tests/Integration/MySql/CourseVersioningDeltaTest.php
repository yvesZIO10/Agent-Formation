<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Learning\Application\Certificates;
use Learning\Domain\Entities\DeltaAssignmentEntity;
use Learning\Domain\Entities\LessonEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.1: End-to-end integration tests for `course_version` (Minor / Major),
 * Brief C16 freshness badge, idempotent `delta_assignment`, plan entitlement guards,
 * immutable `v1` + `v2` certificates, and public `/verifier/{code}` versioned status.
 */
final class CourseVersioningDeltaTest extends HttpTestCase
{
    private Company $proCompany;
    private Company $stdCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proCompany = $this->company('delta-pro-co');
        $this->stdCompany = $this->company('delta-std-co');
        $this->otherCompany = $this->company('delta-other-co');

        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
    }

    public function testStandardAllowsFreshnessAndMinorUpdateButBlocksMajorDelta(): void
    {
        [$courseId, $l1, $l2] = $this->createPublishedTwoLessonCourse($this->stdCompany);

        // 1. Freshness C16 badge is exposed on Standard tier (Unix timestamp in seconds).
        $view = $this->api('GET', "/api/workspaces/{$this->stdCompany->id()}/courses/{$courseId}", $this->stdCompany->creator);
        self::assertSame(200, $view['status']);
        self::assertSame('v1.0', $view['body']['data']['freshness']['version_label'] ?? null);
        self::assertSame('fresh', $view['body']['data']['freshness']['status'] ?? null);
        self::assertIsInt($view['body']['data']['freshness']['updated_at'] ?? null);

        // 2. Minor update works on Standard tier (v1.0 -> v1.1) with 0 delta assignments.
        $minor = $this->api(
            'POST',
            "/api/workspaces/{$this->stdCompany->id()}/courses/{$courseId}/versions",
            $this->stdCompany->creator,
            ['kind' => 'minor', 'changelog' => 'Correction orthographique'],
        );
        self::assertSame(201, $minor['status'], json_encode($minor));
        self::assertSame('v1.1', $minor['body']['data']['version']['label'] ?? null);
        self::assertSame(0, $minor['body']['data']['delta_assigned_count'] ?? null);

        // 3. Major update (Delta Recertification) is forbidden on Standard tier (HTTP 403).
        $major = $this->api(
            'POST',
            "/api/workspaces/{$this->stdCompany->id()}/courses/{$courseId}/versions",
            $this->stdCompany->creator,
            ['kind' => 'major', 'changelog' => 'Nouvelle procédure', 'changed_lesson_ids' => [$l2]],
        );
        self::assertSame(403, $major['status'], json_encode($major));
        self::assertSame('feature_not_included', $major['body']['code'] ?? null);
    }

    public function testEndToEndMinorMajorDeltaRecertificationImmutableV1AndVersionedVerifier(): void
    {
        [$courseId, $l1, $l2] = $this->createPublishedTwoLessonCourse($this->proCompany);

        // 1. Learner completes both lessons on v1.0 -> earns immutable v1 certificate.
        $p1 = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$l1}/progress", $this->proCompany->learner, ['completed' => true]);
        $p2 = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$l2}/progress", $this->proCompany->learner, ['completed' => true]);
        self::assertSame(200, $p1['status']);
        self::assertSame(200, $p2['status']);

        $this->service(Certificates::class)->deliver();
        $certs1 = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/certificates/mine", $this->proCompany->learner);
        self::assertSame(200, $certs1['status']);
        self::assertCount(1, $certs1['body']['data'] ?? []);
        $codeV1 = (string) $certs1['body']['data'][0]['code'];
        self::assertSame(1, $certs1['body']['data'][0]['version_number']);

        // Public /verifier/{codeV1} shows Version 1 (à jour).
        $verV1Before = $this->request('GET', "/verifier/{$codeV1}", null);
        self::assertSame(200, $verV1Before->getStatusCode());
        $htmlV1Before = (string) $verV1Before->getBody();
        self::assertStringContainsString('Attestation valide', $htmlV1Before);
        self::assertStringContainsString('Version 1 (à jour)', $htmlV1Before);

        // 2. Creator publishes Minor update v1.1 -> 0 delta assignments.
        $minor = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/courses/{$courseId}/versions",
            $this->proCompany->creator,
            ['kind' => 'minor', 'changelog' => 'Ajustement mineur'],
        );
        self::assertSame(201, $minor['status'], json_encode($minor));
        self::assertSame('v1.1', $minor['body']['data']['version']['label']);
        self::assertSame(0, $minor['body']['data']['delta_assigned_count']);

        // 3. Creator publishes Major update v2.0 targeting ONLY lesson L2.
        $major = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/courses/{$courseId}/versions",
            $this->proCompany->creator,
            [
                'kind' => 'major',
                'changelog' => 'Nouvelle règle de conformité sur la leçon 2',
                'changed_lesson_ids' => [$l2],
                'due_days' => 14,
            ],
        );
        self::assertSame(201, $major['status'], json_encode($major));
        self::assertSame('v2.0', $major['body']['data']['version']['label']);
        self::assertSame(1, $major['body']['data']['delta_assigned_count']);

        // 4. Cross-tenant isolation: another workspace gets 404 on versions and 0 deltas.
        $crossHist = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/courses/{$courseId}/versions", $this->otherCompany->creator);
        self::assertSame(404, $crossHist['status']);

        $otherDeltas = $this->api('GET', "/api/workspaces/{$this->otherCompany->id()}/catalogue/deltas", $this->otherCompany->learner);
        self::assertSame(200, $otherDeltas['status']);
        self::assertCount(0, $otherDeltas['body']['data'] ?? []);

        // 5. Public /verifier/{codeV1} AFTER Major v2 publication: v1 is STILL valid & immutable,
        // AND displays the v2 update status ("recertification en cours").
        $verV1Pending = $this->request('GET', "/verifier/{$codeV1}", null);
        self::assertSame(200, $verV1Pending->getStatusCode());
        $htmlV1Pending = (string) $verV1Pending->getBody();
        self::assertStringContainsString('Attestation valide', $htmlV1Pending);
        self::assertStringContainsString('Version majeure v2 publiée', $htmlV1Pending);
        self::assertStringContainsString('recertification en cours', $htmlV1Pending);

        // 6. Learner sees pending delta targeting ONLY lesson L2 with Unix timestamps.
        $myDeltas = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/catalogue/deltas", $this->proCompany->learner);
        self::assertSame(200, $myDeltas['status']);
        self::assertCount(1, $myDeltas['body']['data'] ?? []);
        self::assertSame([$l2], $myDeltas['body']['data'][0]['lesson_ids']);
        self::assertSame(1, $myDeltas['body']['data'][0]['from_version']);
        self::assertSame(2, $myDeltas['body']['data'][0]['to_version']);
        self::assertIsInt($myDeltas['body']['data'][0]['assigned_at']);
        self::assertIsInt($myDeltas['body']['data'][0]['due_at']);

        $catView = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}", $this->proCompany->learner);
        self::assertSame(200, $catView['status']);
        self::assertSame('v2.0', $catView['body']['data']['freshness']['version_label']);
        self::assertNotNull($catView['body']['data']['pending_delta'] ?? null);

        // 6b. QA regression check: Certificates::deliver() MUST NOT prematurely issue v2 while delta is pending!
        $this->service(Certificates::class)->deliver();
        $certsBeforeDelta = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/certificates/mine", $this->proCompany->learner);
        self::assertSame(200, $certsBeforeDelta['status']);
        self::assertCount(1, $certsBeforeDelta['body']['data'] ?? [], 'v2 must not be issued before delta completion');
        self::assertSame(1, $certsBeforeDelta['body']['data'][0]['version_number']);

        // 6c. QA regression check: merely opening L2 (PUT {} with completed=false) MUST NOT auto-validate the delta!
        $openL2 = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$l2}/progress", $this->proCompany->learner, []);
        self::assertSame(200, $openL2['status']);
        self::assertNotNull($openL2['body']['data']['pending_delta'] ?? null, 'Opening lesson must not complete pending delta');

        $stillPending = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/catalogue/deltas", $this->proCompany->learner);
        self::assertCount(1, $stillPending['body']['data'] ?? []);

        $certsStillV1 = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/certificates/mine", $this->proCompany->learner);
        self::assertCount(1, $certsStillV1['body']['data'] ?? []);

        // 7. Learner explicitly re-completes ONLY lesson L2 -> delta completes & brand-new immutable v2 cert is issued!
        $doneL2 = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$l2}/progress", $this->proCompany->learner, ['completed' => true]);
        self::assertSame(200, $doneL2['status']);

        $afterDeltas = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/catalogue/deltas", $this->proCompany->learner);
        self::assertSame(200, $afterDeltas['status']);
        self::assertCount(0, $afterDeltas['body']['data'] ?? []);

        // Learner now holds BOTH immutable v1 AND immutable v2 certificates!
        $certs2 = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/certificates/mine", $this->proCompany->learner);
        self::assertSame(200, $certs2['status']);
        self::assertCount(2, $certs2['body']['data'] ?? []);
        $byVersion = [];
        foreach ($certs2['body']['data'] as $c) {
            $byVersion[(int) $c['version_number']] = (string) $c['code'];
        }
        self::assertSame($codeV1, $byVersion[1] ?? null);
        self::assertArrayHasKey(2, $byVersion);
        $codeV2 = $byVersion[2];
        self::assertNotSame($codeV1, $codeV2);

        // 8. Public /verifier/{codeV1} AFTER recertification: v1 STILL valid + links to v2!
        $verV1After = $this->request('GET', "/verifier/{$codeV1}", null);
        self::assertSame(200, $verV1After->getStatusCode());
        $htmlV1After = (string) $verV1After->getBody();
        self::assertStringContainsString('Attestation valide', $htmlV1After);
        self::assertStringContainsString('Recertifié en v2', $htmlV1After);
        self::assertStringContainsString("/verifier/{$codeV2}", $htmlV1After);

        // Public /verifier/{codeV2} shows Version 2 (à jour).
        $verV2 = $this->request('GET', "/verifier/{$codeV2}", null);
        self::assertSame(200, $verV2->getStatusCode());
        $htmlV2 = (string) $verV2->getBody();
        self::assertStringContainsString('Attestation valide', $htmlV2);
        self::assertStringContainsString('Version 2 (à jour)', $htmlV2);

        // 9. Creator version history shows initial v1.0, minor v1.1, major v2.0 with 1/1 delta completed.
        $hist = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/courses/{$courseId}/versions", $this->proCompany->creator);
        self::assertSame(200, $hist['status']);
        self::assertCount(3, $hist['body']['data']['versions'] ?? []);
        self::assertSame('v2.0', $hist['body']['data']['versions'][0]['label']);
        self::assertSame(1, $hist['body']['data']['versions'][0]['delta_assigned']);
        self::assertSame(1, $hist['body']['data']['versions'][0]['delta_completed']);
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

    /** @return array{0:string,1:string,2:string} */
    private function createPublishedTwoLessonCourse(Company $company): array
    {
        $created = $this->api('POST', "/api/workspaces/{$company->id()}/courses", $company->creator, ['title' => 'Conformité Procédures']);
        self::assertSame(201, $created['status']);
        $courseId = (string) $created['body']['data']['id'];
        $sectionId = (string) $created['body']['data']['sections'][0]['id'];

        $add1 = $this->api('POST', "/api/workspaces/{$company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons", $company->creator, [
            'type' => LessonEntity::TEXT,
            'title' => 'Leçon 1 — Principes généraux',
            'body' => 'Contenu initial 1.',
        ]);
        self::assertSame(201, $add1['status']);
        $l1 = (string) $add1['body']['data']['sections'][0]['lessons'][0]['id'];

        $add2 = $this->api('POST', "/api/workspaces/{$company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons", $company->creator, [
            'type' => LessonEntity::TEXT,
            'title' => 'Leçon 2 — Procédure critique',
            'body' => 'Contenu initial 2.',
        ]);
        self::assertSame(201, $add2['status']);
        $l2 = (string) $add2['body']['data']['sections'][0]['lessons'][1]['id'];

        $pub = $this->api('PATCH', "/api/workspaces/{$company->id()}/courses/{$courseId}", $company->creator, ['status' => 'published']);
        self::assertSame(200, $pub['status']);

        return [$courseId, $l1, $l2];
    }
}
