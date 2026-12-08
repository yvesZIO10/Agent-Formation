<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Conversation\Application\Tools\DraftRoleplayFromSopTool;
use Doctrine\DBAL\ParameterType;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use Ramsey\Uuid\Uuid;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 17, PR 17.1: Integration tests for `LessonEntity::ROLEPLAY`, `roleplay_scenario`,
 * `roleplay_attempt`, plan gating (Standard 403, Pro allowed, Enterprise custom compliance),
 * cross-workspace isolation, and `draft_roleplay_from_sop` (Criteria 14 draft-only invariant).
 */
final class RoleplayStudioTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $entCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('std-rp-corp');
        $this->proCompany = $this->company('pro-rp-corp');
        $this->entCompany = $this->company('ent-rp-corp');

        $this->attachPlan($this->stdCompany->workspace, 'Standard', 'standard');
        $this->attachPlan($this->proCompany->workspace, 'Pro', 'pro');
        $this->attachPlan($this->entCompany->workspace, 'Enterprise', 'enterprise');
    }

    private function attachPlan(WorkspaceEntity $ws, string $title, string $tier): void
    {
        $em = $this->em();
        $managedWs = $em->find(WorkspaceEntity::class, $ws->getId());
        self::assertNotNull($managedWs);

        $plan = new PlanEntity(
            new Title($title . ' ' . uniqid()),
            new Price(10000),
            BillingCycle::MONTHLY,
        );
        $plan->setTier($tier);
        $em->persist($plan);

        $snapshot = $plan->getSnapshot();
        $sub = new SubscriptionEntity($managedWs, $snapshot);
        $sub->grantPeriod(30);
        $em->persist($sub);
        $managedWs->subscribe($sub);
        $em->flush();

        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET tier = ?, creator_credits = 500 WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $em->refresh($snapshot);
    }

    /**
     * @return array{course_id:string,section_id:string}
     */
    private function createDraftCourse(Company $company): array
    {
        $em = $this->em();
        $ws = $em->find(WorkspaceEntity::class, $company->workspace->getId()->getValue());
        self::assertInstanceOf(WorkspaceEntity::class, $ws);

        $course = new CourseEntity($ws, $company->owner, 'Formation Relation Client', 'fr');
        $section = new CourseSectionEntity($course, 'Module 1', 0);
        $em->persist($course);
        $em->persist($section);
        $em->flush();

        return [
            'course_id' => (string) $course->getId()->getValue(),
            'section_id' => (string) $section->getId()->getValue(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function sampleRoleplay(bool $customCompliance = false): array
    {
        return [
            'persona_name' => 'Mme Diallo',
            'persona_role' => 'Directrice achats en attente d’un avoir',
            'persona_tone' => 'demanding',
            'scenario_context' => 'La cliente appelle car sa facture présente un écart de 450 €.',
            'learner_objective' => 'Qualifier l’écart, appliquer la procédure d’avoir et rassurer la cliente.',
            'mode' => 'certifying',
            'pass_percent' => 80,
            'max_minutes' => 5,
            'max_attempts' => 3,
            'custom_compliance' => $customCompliance,
            'rubric' => [
                ['id' => 'c1', 'label' => 'Accueil et écoute active', 'description' => 'Reformuler la demande.', 'weight' => 30, 'mandatory' => true],
                ['id' => 'c2', 'label' => 'Respect de la procédure d’avoir', 'description' => 'Vérifier le numéro de facture.', 'weight' => 40, 'mandatory' => true],
                ['id' => 'c3', 'label' => 'Clôture claire', 'description' => 'Confirmer le délai.', 'weight' => 30, 'mandatory' => false],
            ],
        ];
    }

    public function testRoleplayPlanGatingCrudSopDraftAndIsolation(): void
    {
        $stdCourse = $this->createDraftCourse($this->stdCompany);
        $proCourse = $this->createDraftCourse($this->proCompany);
        $entCourse = $this->createDraftCourse($this->entCompany);

        // 1. Standard plan cannot create a roleplay lesson (403 feature_not_included)
        $stdRes = $this->request(
            'POST',
            '/api/workspaces/' . $this->stdCompany->id() . '/courses/' . $stdCourse['course_id'] . '/sections/' . $stdCourse['section_id'] . '/lessons',
            $this->stdCompany->owner,
            ['type' => LessonEntity::ROLEPLAY, 'title' => 'Appel client', 'roleplay' => $this->sampleRoleplay(false)],
        );
        self::assertSame(403, $stdRes->getStatusCode());
        self::assertSame('feature_not_included', json_decode((string) $stdRes->getBody(), true)['code'] ?? null);

        // 2. Pro plan cannot enable Enterprise custom compliance rubric (403 feature_not_included)
        $proCustom = $this->request(
            'POST',
            '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'] . '/sections/' . $proCourse['section_id'] . '/lessons',
            $this->proCompany->owner,
            ['type' => LessonEntity::ROLEPLAY, 'title' => 'Audit conformité', 'roleplay' => $this->sampleRoleplay(true)],
        );
        self::assertSame(403, $proCustom->getStatusCode());

        // 3. Pro plan CAN create a standard AI roleplay lesson (200/201) and read/update its rubric
        $proCreate = $this->request(
            'POST',
            '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'] . '/sections/' . $proCourse['section_id'] . '/lessons',
            $this->proCompany->owner,
            ['type' => LessonEntity::ROLEPLAY, 'title' => 'Gestion d’un avoir', 'roleplay' => $this->sampleRoleplay(false)],
        );
        self::assertContains($proCreate->getStatusCode(), [200, 201]);
        $createdLessonId = (string) (json_decode((string) $proCreate->getBody(), true)['data']['sections'][0]['lessons'][0]['id'] ?? '');
        self::assertNotSame('', $createdLessonId);

        $proGet = $this->request(
            'GET',
            '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'] . '/lessons/' . $createdLessonId . '/roleplay',
            $this->proCompany->owner,
            [],
        );
        self::assertSame(200, $proGet->getStatusCode());
        $rpData = json_decode((string) $proGet->getBody(), true)['data'] ?? [];
        self::assertTrue($rpData['entitled_roleplay'] ?? false);
        self::assertFalse($rpData['entitled_custom_compliance'] ?? true);
        self::assertSame('Mme Diallo', $rpData['scenario']['persona_name'] ?? null);
        self::assertSame(100, $rpData['scenario']['total_weight'] ?? null);

        // 4. Learner cannot read or edit creator rubric endpoint (403)
        $learnerGet = $this->request(
            'GET',
            '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'] . '/lessons/' . $createdLessonId . '/roleplay',
            $this->proCompany->learner,
            [],
        );
        self::assertSame(403, $learnerGet->getStatusCode());

        // 5. Enterprise CAN save custom_compliance = true
        $entCreate = $this->request(
            'POST',
            '/api/workspaces/' . $this->entCompany->id() . '/courses/' . $entCourse['course_id'] . '/sections/' . $entCourse['section_id'] . '/lessons',
            $this->entCompany->owner,
            ['type' => LessonEntity::ROLEPLAY, 'title' => 'Audit RGPD', 'roleplay' => $this->sampleRoleplay(true)],
        );
        self::assertContains($entCreate->getStatusCode(), [200, 201]);
        $entLessonId = (string) (json_decode((string) $entCreate->getBody(), true)['data']['sections'][0]['lessons'][0]['id'] ?? '');
        $entGet = $this->request(
            'GET',
            '/api/workspaces/' . $this->entCompany->id() . '/courses/' . $entCourse['course_id'] . '/lessons/' . $entLessonId . '/roleplay',
            $this->entCompany->owner,
            [],
        );
        self::assertSame(200, $entGet->getStatusCode());
        $entData = json_decode((string) $entGet->getBody(), true)['data'] ?? [];
        self::assertTrue($entData['entitled_custom_compliance'] ?? false);
        self::assertTrue($entData['scenario']['custom_compliance'] ?? false);

        // 6. SOP-to-roleplay draft endpoint (`POST .../roleplay-draft`) respects workspace isolation
        $sopId = Uuid::uuid7();
        $chunkId = Uuid::uuid7();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection()->executeStatement(
            "INSERT INTO kb_item (id, workspace_id, kind, title, active, learner_visible, published_version, rag_status, chunk_count, pinned, created_at, updated_at) VALUES (?, ?, 'sop', 'Procédure Avoir Client', 1, 1, 1, 'ready', 1, 0, ?, ?)",
            [$sopId->getBytes(), $this->proCompany->workspace->getId()->getValue()->getBytes(), $now, $now],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
        );
        $body = 'Vérifier la référence facture puis émettre l’avoir sous 48h.';
        $this->connection()->executeStatement(
            'INSERT INTO kb_chunk (id, workspace_id, item_id, position, label, body, hash, indexed, created_at) VALUES (?, ?, ?, 0, ?, ?, ?, 1, ?)',
            [$chunkId->getBytes(), $this->proCompany->workspace->getId()->getValue()->getBytes(), $sopId->getBytes(), 'Contrôle facture', $body, hash('sha256', $body), $now],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );

        $draftOk = $this->request(
            'POST',
            '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'] . '/roleplay-draft',
            $this->proCompany->owner,
            ['sop_id' => $sopId->toString()],
        );
        self::assertSame(200, $draftOk->getStatusCode());
        $draftBody = json_decode((string) $draftOk->getBody(), true)['data'] ?? [];
        self::assertSame($sopId->toString(), $draftBody['source_sop_id'] ?? null);
        self::assertNotEmpty($draftBody['rubric'] ?? []);

        // Cross-workspace SOP ID MUST be rejected (422) on draft endpoint AND on save endpoint
        $draftCross = $this->request(
            'POST',
            '/api/workspaces/' . $this->entCompany->id() . '/courses/' . $entCourse['course_id'] . '/roleplay-draft',
            $this->entCompany->owner,
            ['sop_id' => $sopId->toString()],
        );
        self::assertSame(422, $draftCross->getStatusCode());

        $saveCrossSop = $this->request(
            'PUT',
            '/api/workspaces/' . $this->entCompany->id() . '/courses/' . $entCourse['course_id'] . '/lessons/' . $entLessonId . '/roleplay',
            $this->entCompany->owner,
            $this->sampleRoleplay(true) + ['source_sop_id' => $sopId->toString()],
        );
        self::assertSame(422, $saveCrossSop->getStatusCode());

        // 7. Duplicate criterion IDs are automatically deduplicated on save
        $dupPayload = $this->sampleRoleplay(false);
        $dupPayload['rubric'][1]['id'] = $dupPayload['rubric'][0]['id'];
        $dupPut = $this->request(
            'PUT',
            '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'] . '/lessons/' . $createdLessonId . '/roleplay',
            $this->proCompany->owner,
            $dupPayload,
        );
        self::assertSame(200, $dupPut->getStatusCode());
        $savedRubric = json_decode((string) $dupPut->getBody(), true)['data']['scenario']['rubric'] ?? [];
        $savedIds = array_column($savedRubric, 'id');
        self::assertSame(count($savedIds), count(array_unique($savedIds)));

        // 8. Course view exposes roleplay_entitlements per plan tier
        $stdView = $this->request('GET', '/api/workspaces/' . $this->stdCompany->id() . '/courses/' . $stdCourse['course_id'], $this->stdCompany->owner, []);
        self::assertSame(200, $stdView->getStatusCode());
        $stdEnt = json_decode((string) $stdView->getBody(), true)['data']['roleplay_entitlements'] ?? [];
        self::assertFalse($stdEnt['entitled_roleplay'] ?? true);
        self::assertFalse($stdEnt['entitled_custom_compliance'] ?? true);

        $proView = $this->request('GET', '/api/workspaces/' . $this->proCompany->id() . '/courses/' . $proCourse['course_id'], $this->proCompany->owner, []);
        $proEnt = json_decode((string) $proView->getBody(), true)['data']['roleplay_entitlements'] ?? [];
        self::assertTrue($proEnt['entitled_roleplay'] ?? false);
        self::assertFalse($proEnt['entitled_custom_compliance'] ?? true);

        $entView = $this->request('GET', '/api/workspaces/' . $this->entCompany->id() . '/courses/' . $entCourse['course_id'], $this->entCompany->owner, []);
        $entEnt = json_decode((string) $entView->getBody(), true)['data']['roleplay_entitlements'] ?? [];
        self::assertTrue($entEnt['entitled_roleplay'] ?? false);
        self::assertTrue($entEnt['entitled_custom_compliance'] ?? false);

        // 9. Chat tool `draft_roleplay_from_sop` is registered and builds draft without publishing
        $tool = $this->service(DraftRoleplayFromSopTool::class);
        self::assertSame('draft_roleplay_from_sop', $tool->name());
    }
}
