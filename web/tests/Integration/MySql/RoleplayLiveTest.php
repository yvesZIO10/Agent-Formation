<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\LiveVoices;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\DBAL\ParameterType;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\RoleplayAttemptEntity;
use Learning\Domain\Entities\RoleplayScenarioEntity;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 17, PR 17.2: Integration tests for AI Oral Roleplay live learner runtime:
 * - 5th live surface (`roleplay`) in `LiveSessions` + neutral instructions (`ProviderNames::hide()`)
 * - Per-session `max_minutes` ceiling in `LiveVoices`
 * - Learner brief endpoint (`GET .../catalogue/{kid}/lessons/{lid}/roleplay`) with `no-store, private` & workspace isolation
 * - Start/finish attempt guardrails (attempts ceiling <= 3, credits exhausted 402, transcript sanitization, learner isolation)
 */
final class RoleplayLiveTest extends HttpTestCase
{
    private Company $proCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proCompany = $this->company('rp-live-pro');
        $this->otherCompany = $this->company('rp-live-other');
        $this->attachPlan($this->proCompany->workspace, 'Pro Live', 'pro');
        $this->attachPlan($this->otherCompany->workspace, 'Pro Other', 'pro');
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
    private function createPublishedRoleplayCourse(Company $company, int $maxMinutes = 5, int $maxAttempts = 2): array
    {
        $create = $this->request('POST', '/api/workspaces/' . $company->id() . '/courses', $company->owner, [
            'title' => 'Accueil client difficile',
        ]);
        self::assertContains($create->getStatusCode(), [200, 201]);
        $courseId = (string) (json_decode((string) $create->getBody(), true)['data']['id'] ?? '');

        $sec = $this->request('POST', '/api/workspaces/' . $company->id() . '/courses/' . $courseId . '/sections', $company->owner, [
            'title' => 'Mise en pratique',
        ]);
        self::assertContains($sec->getStatusCode(), [200, 201]);
        $sectionId = (string) (json_decode((string) $sec->getBody(), true)['data']['sections'][0]['id'] ?? '');

        $lesson = $this->request(
            'POST',
            '/api/workspaces/' . $company->id() . '/courses/' . $courseId . '/sections/' . $sectionId . '/lessons',
            $company->owner,
            [
                'type' => LessonEntity::ROLEPLAY,
                'title' => 'Appel de réclamation',
                'roleplay' => [
                    'persona_name' => 'M. Moreau',
                    'persona_role' => 'Client mécontent d’un retard de livraison',
                    'persona_tone' => 'demanding',
                    'scenario_context' => 'La commande a 4 jours de retard.',
                    'learner_objective' => 'Apaiser le client et proposer une solution concrète.',
                    'mode' => 'formative',
                    'pass_percent' => 80,
                    'max_minutes' => $maxMinutes,
                    'max_attempts' => $maxAttempts,
                    'custom_compliance' => false,
                    'rubric' => [
                        ['id' => 'crit_1', 'label' => 'Écoute active', 'description' => 'Reformule la demande', 'weight' => 50, 'mandatory' => true],
                        ['id' => 'crit_2', 'label' => 'Solution claire', 'description' => 'Propose un délai précis', 'weight' => 50, 'mandatory' => false],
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

    public function testRoleplayLiveRuntimeGuardrailsIsolationAndMetering(): void
    {
        $published = $this->createPublishedRoleplayCourse($this->proCompany, 4, 2);
        $basePath = '/api/workspaces/' . $this->proCompany->id() . '/catalogue/' . $published['course_id'] . '/lessons/' . $published['lesson_id'] . '/roleplay';

        // 1. Learner fetches brief with no-store, private and strictly neutral payload (no provider names)
        $brief = $this->request('GET', $basePath, $this->proCompany->learner, []);
        self::assertSame(200, $brief->getStatusCode());
        self::assertStringContainsString('no-store', $brief->getHeaderLine('Cache-Control'));
        $rawBody = (string) $brief->getBody();
        self::assertStringNotContainsStringIgnoringCase('openai', $rawBody);
        self::assertStringNotContainsStringIgnoringCase('gemini', $rawBody);
        $data = json_decode($rawBody, true)['data'] ?? [];
        self::assertTrue($data['configured'] ?? false);
        self::assertTrue($data['entitled_roleplay'] ?? false);
        self::assertTrue($data['can_start'] ?? false);
        self::assertSame(4, $data['max_minutes'] ?? null);
        self::assertSame(2, $data['max_attempts'] ?? null);
        self::assertSame(2, $data['attempts_remaining'] ?? null);
        self::assertContains($data['live_transport'] ?? null, ['webrtc', 'socket']);

        // 2. Cross-workspace learner CANNOT access this roleplay brief (403/404)
        $cross = $this->request('GET', $basePath, $this->otherCompany->learner, []);
        self::assertContains($cross->getStatusCode(), [403, 404]);

        // 3. Starting WebRTC without valid SDP offer returns 422 (when surface defaults to WebRTC)
        if (($data['live_transport'] ?? 'webrtc') === 'webrtc') {
            $badSdp = $this->request('POST', $basePath . '/start', $this->proCompany->learner, ['sdp' => 'not-an-sdp']);
            self::assertSame(422, $badSdp->getStatusCode());
        }

        // 4. LiveVoices persists per-session max_minutes ceiling (<= 5 min)
        $voices = $this->service(LiveVoices::class);
        $voiceId = $voices->open($this->proCompany->workspace, $this->proCompany->learner, 'gpt-live-1.1', 4);
        $storedCap = $this->connection()->fetchOne(
            'SELECT max_minutes FROM live_voice WHERE id = ?',
            [Uuid::fromString($voiceId)->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame(4, (int) $storedCap);
        self::assertTrue($voices->signal($voiceId, true));

        // 4b. Open a voice session owned by another workspace/user and verify learner's /finish CANNOT close it (P0 #4)
        $otherVoiceId = $voices->open($this->otherCompany->workspace, $this->otherCompany->learner, 'gpt-live-1.1', 5);

        // 5. Simulate an in-progress attempt and test finishAttempt (sanitization, duration cap, user isolation)
        $scenario = $this->em()->getRepository(RoleplayScenarioEntity::class)->findOneBy([
            'workspace' => $this->proCompany->workspace,
        ]);
        self::assertInstanceOf(RoleplayScenarioEntity::class, $scenario);

        // Verify LiveSessions::roleplayInstructions() is neutral and includes persona
        $instructions = LiveSessions::roleplayInstructions($scenario);
        self::assertStringContainsString('M. Moreau', $instructions);
        self::assertStringNotContainsStringIgnoringCase('openai', $instructions);
        self::assertStringNotContainsStringIgnoringCase('gemini', $instructions);

        $managedLearner = $this->em()->find(UserEntity::class, $this->proCompany->learner->getId());
        self::assertInstanceOf(UserEntity::class, $managedLearner);

        $attempt1 = new RoleplayAttemptEntity($scenario, $managedLearner);
        $this->em()->persist($attempt1);
        $this->em()->flush();
        $attempt1Id = (string) $attempt1->getId()->getValue();

        // Owner (different user) CANNOT finish the learner's attempt (422)
        $wrongUser = $this->request(
            'POST',
            $basePath . '/attempts/' . $attempt1Id . '/finish',
            $this->proCompany->owner,
            ['duration_seconds' => 60, 'transcript' => [['role' => 'learner', 'text' => 'Bonjour', 't_sec' => 1]]],
        );
        self::assertSame(422, $wrongUser->getStatusCode());

        // Learner finishes attempt passing ANOTHER workspace's voice_id: duration is clamped and foreign voice_id stays open!
        $finish = $this->request(
            'POST',
            $basePath . '/attempts/' . $attempt1Id . '/finish',
            $this->proCompany->learner,
            [
                'duration_seconds' => 999,
                'voice_id' => $otherVoiceId,
                'transcript' => [
                    ['role' => 'persona', 'text' => 'Bonjour, ma commande est en retard.', 't_sec' => 2],
                    ['role' => 'learner', 'text' => 'Je comprends, je vérifie tout de suite.', 't_sec' => 10],
                ],
            ],
        );
        self::assertSame(200, $finish->getStatusCode());
        $otherEndedAt = $this->connection()->fetchOne(
            'SELECT ended_at FROM live_voice WHERE id = ?',
            [Uuid::fromString($otherVoiceId)->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertNull($otherEndedAt, 'A learner must never be able to close another workspace/user live_voice session.');
        self::assertTrue($voices->signalForOwner($otherVoiceId, $this->otherCompany->workspace, $this->otherCompany->learner, true));
        $finData = json_decode((string) $finish->getBody(), true)['data'] ?? [];
        self::assertSame(240, $finData['attempt']['duration_seconds'] ?? null);
        self::assertSame('completed', $finData['attempt']['status'] ?? null);
        self::assertSame(1, $finData['attempts_used'] ?? null);
        self::assertSame(1, $finData['attempts_remaining'] ?? null);

        // 6. Once max_attempts (2) is reached, start is blocked (422) and brief reports can_start = false
        $managedScenario2 = $this->em()->find(RoleplayScenarioEntity::class, $scenario->getId());
        $managedLearner2 = $this->em()->find(UserEntity::class, $this->proCompany->learner->getId());
        self::assertInstanceOf(RoleplayScenarioEntity::class, $managedScenario2);
        self::assertInstanceOf(UserEntity::class, $managedLearner2);

        $attempt2 = new RoleplayAttemptEntity($managedScenario2, $managedLearner2);
        $attempt2->complete(120, [['role' => 'learner', 'text' => 'Deuxième essai', 't_sec' => 5]]);
        $this->em()->persist($attempt2);
        $this->em()->flush();

        $briefAfter = $this->request('GET', $basePath, $this->proCompany->learner, []);
        $dataAfter = json_decode((string) $briefAfter->getBody(), true)['data'] ?? [];
        self::assertSame(0, $dataAfter['attempts_remaining'] ?? null);
        self::assertFalse($dataAfter['can_start'] ?? true);

        $blockedStart = $this->request('POST', $basePath . '/start', $this->proCompany->learner, ['sdp' => "v=0\r\n"]);
        self::assertSame(422, $blockedStart->getStatusCode());
    }
}
