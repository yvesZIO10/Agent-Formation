<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Learning\Application\Certificates;
use Learning\Application\RoleplayEvaluator;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\RoleplayAttemptEntity;
use Learning\Domain\Entities\RoleplayScenarioEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 17, PR 17.3: Integration tests for deterministic AI Oral Roleplay rubric evaluation,
 * mandatory criterion enforcement, Enterprise custom compliance trainer sign-off,
 * HMAC audit (`roleplay.attempt.reviewed`), Tracking/Certificates & xAPI integration.
 */
final class RoleplayEvaluatorTest extends HttpTestCase
{
    private Company $entCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = json_encode(['1' => base64_encode(str_repeat('r', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';

        $this->entCompany = $this->company('rp-eval-ent');
        $this->otherCompany = $this->company('rp-eval-other');
        $this->attachPlan($this->entCompany->workspace, 'Enterprise Eval', 'enterprise');
        $this->attachPlan($this->otherCompany->workspace, 'Enterprise Other', 'enterprise');
    }

    protected function tearDown(): void
    {
        unset($_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        parent::tearDown();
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
     * @return array{course_id:string,lesson_id:string}
     */
    private function createPublishedCourse(Company $company, string $mode, bool $customCompliance): array
    {
        $create = $this->request('POST', '/api/workspaces/' . $company->id() . '/courses', $company->owner, [
            'title' => 'Conformité Avoir ' . $mode,
        ]);
        self::assertContains($create->getStatusCode(), [200, 201]);
        $courseId = (string) (json_decode((string) $create->getBody(), true)['data']['id'] ?? '');

        $sec = $this->request('POST', '/api/workspaces/' . $company->id() . '/courses/' . $courseId . '/sections', $company->owner, [
            'title' => 'Évaluation orale',
        ]);
        self::assertContains($sec->getStatusCode(), [200, 201]);
        $sectionId = (string) (json_decode((string) $sec->getBody(), true)['data']['sections'][0]['id'] ?? '');

        $lesson = $this->request(
            'POST',
            '/api/workspaces/' . $company->id() . '/courses/' . $courseId . '/sections/' . $sectionId . '/lessons',
            $company->owner,
            [
                'type' => LessonEntity::ROLEPLAY,
                'title' => 'Traitement réclamation',
                'roleplay' => [
                    'persona_name' => 'Mme Diallo',
                    'persona_role' => 'Cliente mécontente',
                    'persona_tone' => 'demanding',
                    'scenario_context' => 'Erreur de facturation sur la commande.',
                    'learner_objective' => 'Vérifier la référence facture et confirmer un avoir sous 48h.',
                    'mode' => $mode,
                    'pass_percent' => 70,
                    'max_minutes' => 5,
                    'max_attempts' => 3,
                    'custom_compliance' => $customCompliance,
                    'rubric' => [
                        [
                            'id' => 'crit_facture',
                            'label' => 'Vérification référence facture',
                            'description' => 'Demander et vérifier la référence facture avant toute action.',
                            'weight' => 20,
                            'mandatory' => true,
                        ],
                        [
                            'id' => 'crit_avoir',
                            'label' => 'Proposition avoir délai 48h',
                            'description' => 'Confirmer la création de l’avoir avec un délai précis de 48h.',
                            'weight' => 80,
                            'mandatory' => false,
                        ],
                    ],
                ],
            ],
        );
        self::assertContains($lesson->getStatusCode(), [200, 201]);
        $lessonId = (string) (json_decode((string) $lesson->getBody(), true)['data']['sections'][0]['lessons'][0]['id'] ?? '');

        $pub = $this->request('PATCH', '/api/workspaces/' . $company->id() . '/courses/' . $courseId, $company->owner, ['status' => 'published']);
        self::assertSame(200, $pub->getStatusCode());

        return ['course_id' => $courseId, 'lesson_id' => $lessonId];
    }

    public function testMandatoryCriterionFailureForcesFailEvenAbovePassPercent(): void
    {
        $created = $this->createPublishedCourse($this->entCompany, 'formative', false);
        $scenario = $this->em()->getRepository(RoleplayScenarioEntity::class)->findOneBy([
            'workspace' => $this->entCompany->workspace,
        ]);
        self::assertInstanceOf(RoleplayScenarioEntity::class, $scenario);

        $evaluator = new RoleplayEvaluator();
        // Learner hits the 80% non-mandatory criterion (`avoir` + `délai` + `48h`) and mentions numeric refs (`1 200 €`, `FAC-2026-8841`)
        // without triggering PHP int-key TypeError, while MISSING the 20% mandatory criterion (`référence facture`).
        $eval = $evaluator->evaluate($scenario, [
            ['role' => 'persona', 'text' => 'Bonjour, j’ai un souci sur ma commande de 1 200 €.', 't_sec' => 2],
            ['role' => 'learner', 'text' => 'Je vais confirmer la proposition d’avoir de 1 200 € (dossier 2026-8841) avec un délai précis de 48h.', 't_sec' => 14],
        ], 45);

        self::assertSame(80, $eval['score_percent']);
        self::assertTrue($eval['mandatory_failed']);
        self::assertFalse($eval['passed'], 'A missed mandatory criterion MUST force passed = false even when score >= pass_percent.');
        self::assertSame(14, $eval['criteria'][1]['citation']['t_sec'] ?? null);
        self::assertStringContainsString('48h', $eval['criteria'][1]['citation']['quote'] ?? '');
    }

    public function testCertifyingComplianceSignoffReviewAuditAndCertificateIssuance(): void
    {
        $created = $this->createPublishedCourse($this->entCompany, 'certifying', true);
        $scenario = $this->em()->getRepository(RoleplayScenarioEntity::class)->findOneBy([
            'workspace' => $this->entCompany->workspace,
        ]);
        self::assertInstanceOf(RoleplayScenarioEntity::class, $scenario);

        $managedLearner = $this->em()->find(UserEntity::class, $this->entCompany->learner->getId());
        self::assertInstanceOf(UserEntity::class, $managedLearner);

        $attempt = new RoleplayAttemptEntity($scenario, $managedLearner);
        $this->em()->persist($attempt);
        $this->em()->flush();
        $attemptId = (string) $attempt->getId()->getValue();

        // 0. An in_progress attempt MUST NOT appear in trainer review queue and CANNOT be reviewed (422)
        $emptyQueue = $this->request('GET', '/api/workspaces/' . $this->entCompany->id() . '/roleplay-attempts', $this->entCompany->owner, []);
        self::assertSame(200, $emptyQueue->getStatusCode());
        self::assertCount(0, json_decode((string) $emptyQueue->getBody(), true)['data'] ?? []);

        $earlyReview = $this->request(
            'POST',
            '/api/workspaces/' . $this->entCompany->id() . '/roleplay-attempts/' . $attemptId . '/review',
            $this->entCompany->owner,
            ['score_percent' => 100, 'passed' => true, 'note' => 'Trop tôt'],
        );
        self::assertSame(422, $earlyReview->getStatusCode());

        // 1. Learner finishes with a complete passing transcript -> evaluated with score 100%, awaiting trainer sign-off!
        $finishPath = '/api/workspaces/' . $this->entCompany->id() . '/catalogue/' . $created['course_id'] . '/lessons/' . $created['lesson_id'] . '/roleplay/attempts/' . $attemptId . '/finish';
        $fin = $this->request('POST', $finishPath, $this->entCompany->learner, [
            'duration_seconds' => 90,
            'transcript' => [
                ['role' => 'persona', 'text' => 'Ma facture comporte une erreur.', 't_sec' => 3],
                ['role' => 'learner', 'text' => 'Pouvez-vous me donner votre référence facture pour vérification avant toute action ?', 't_sec' => 12],
                ['role' => 'learner', 'text' => 'Merci, je confirme la proposition d’avoir avec un délai précis de 48h.', 't_sec' => 38],
            ],
        ]);
        self::assertSame(200, $fin->getStatusCode());
        $finBody = json_decode((string) $fin->getBody(), true);
        self::assertSame(100, $finBody['data']['attempt']['score_percent'] ?? null);
        self::assertTrue($finBody['data']['attempt']['passed'] ?? false);
        self::assertTrue($finBody['data']['attempt']['awaiting_signoff'] ?? false);
        self::assertFalse($finBody['data']['lesson_passed'] ?? true, 'Certifying custom compliance requires trainer sign-off before lesson completion.');

        // 2. Learner CANNOT access trainer review endpoints (403)
        $learnerQueue = $this->request('GET', '/api/workspaces/' . $this->entCompany->id() . '/roleplay-attempts', $this->entCompany->learner, []);
        self::assertSame(403, $learnerQueue->getStatusCode());

        // 3. Cross-workspace owner CANNOT review this attempt (422)
        $crossReview = $this->request(
            'POST',
            '/api/workspaces/' . $this->otherCompany->id() . '/roleplay-attempts/' . $attemptId . '/review',
            $this->otherCompany->owner,
            ['score_percent' => 100, 'passed' => true, 'note' => 'Tentative croisée'],
        );
        self::assertSame(422, $crossReview->getStatusCode());

        // 4. Owner lists queue and approves the attempt -> HMAC audit + lesson completion + Certificate + xAPI!
        $queue = $this->request('GET', '/api/workspaces/' . $this->entCompany->id() . '/roleplay-attempts', $this->entCompany->owner, []);
        self::assertSame(200, $queue->getStatusCode());
        self::assertStringContainsString('no-store', $queue->getHeaderLine('Cache-Control'));
        $queueRows = json_decode((string) $queue->getBody(), true)['data'] ?? [];
        self::assertCount(1, $queueRows);
        self::assertSame($attemptId, $queueRows[0]['id'] ?? null);

        $review = $this->request(
            'POST',
            '/api/workspaces/' . $this->entCompany->id() . '/roleplay-attempts/' . $attemptId . '/review',
            $this->entCompany->owner,
            ['score_percent' => 95, 'passed' => true, 'note' => 'Conformité validée, excellente posture.'],
        );
        self::assertSame(200, $review->getStatusCode());
        $revData = json_decode((string) $review->getBody(), true)['data'] ?? [];
        self::assertSame('reviewed', $revData['status'] ?? null);
        self::assertSame(95, $revData['score_percent'] ?? null);
        self::assertTrue($revData['passed'] ?? false);
        self::assertFalse($revData['awaiting_signoff'] ?? true);

        // Verify HMAC audit event was recorded
        $auditCount = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM security_audit_log WHERE event_type = 'roleplay.attempt.reviewed'",
        );
        self::assertGreaterThanOrEqual(1, $auditCount);

        // Verify course completion (`enrollment.completed_at`) and certificate delivery via `Certificates::deliver()`!
        $completedCount = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM enrollment WHERE workspace_id = ? AND user_id = ? AND completed_at IS NOT NULL',
            [
                $this->entCompany->workspace->getId()->getValue()->getBytes(),
                $this->entCompany->learner->getId()->getValue()->getBytes(),
            ],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        self::assertSame(1, $completedCount, 'Approving the sole roleplay lesson must mark the course enrollment completed.');

        $delivered = $this->service(Certificates::class)->deliver($this->entCompany->learner->getId());
        self::assertSame(1, $delivered);

        $certCount = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM certificate WHERE workspace_id = ? AND user_id = ?',
            [
                $this->entCompany->workspace->getId()->getValue()->getBytes(),
                $this->entCompany->learner->getId()->getValue()->getBytes(),
            ],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        self::assertSame(1, $certCount, 'Approving the sole roleplay lesson must issue the course certificate.');
    }
}
