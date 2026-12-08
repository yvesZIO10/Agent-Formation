<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaAssets;
use Agent\Application\TutorialReplays;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\TutorialReplayEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Conversation\Application\Tools\GenerateSimulationTool;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\ParameterType;
use Learning\Application\SimulationBuilder;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonProgressEntity;
use Learning\Domain\Entities\SimulationAttemptEntity;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;

/**
 * Lot 13, PR 13.2: End-to-end integration tests for DemoBox Mirror Niveau 1
 * (`LessonEntity::SIMULATION`, server-side scoring, Guided vs Evaluation modes,
 * workspace-scoped frame proxy, anti-bypass on `Catalogue::record`, Certificates,
 * creator draft preview, cross-tenant isolation, and `generate_simulation` tool).
 */
final class SimulationPlayerTest extends HttpTestCase
{
    private Company $company;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company('mirror-player-co');
        $this->otherCompany = $this->company('mirror-other-co');
    }

    public function testEndToEndSimulationLifecycleScoringBypassProtectionAndTenantIsolation(): void
    {
        [$request, $asset] = $this->createReadyWorkstationAsset($this->company);

        // 1. Create a draft course and add a `simulation` lesson via HTTP API.
        $created = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/courses",
            $this->company->creator,
            ['title' => 'Parcours Mirror N1'],
        );
        self::assertSame(201, $created['status'], json_encode($created));
        $courseId = (string) $created['body']['data']['id'];
        $sectionId = (string) $created['body']['data']['sections'][0]['id'];

        $added = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons",
            $this->company->creator,
            [
                'type' => LessonEntity::SIMULATION,
                'title' => 'Créer un client (simulation)',
                'request_id' => (string) $request->getId(),
                'pass_percent' => 80,
            ],
        );
        self::assertSame(201, $added['status'], json_encode($added));
        $lessonId = (string) $added['body']['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(LessonEntity::SIMULATION, $added['body']['data']['sections'][0]['lessons'][0]['type']);
        self::assertSame(80, $added['body']['data']['sections'][0]['lessons'][0]['pass_percent']);

        // 2. Draft preview: creator can inspect simulation & frame, learner gets 404.
        $draftCreator = $this->api(
            'GET',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation",
            $this->company->creator,
        );
        self::assertSame(200, $draftCreator['status'], json_encode($draftCreator));
        self::assertSame(3, $draftCreator['body']['data']['step_count']);
        $frameUrl = (string) $draftCreator['body']['data']['steps'][0]['image_url'];
        self::assertStringContainsString("/catalogue/{$courseId}/lessons/{$lessonId}/simulation-frame/0", $frameUrl);
        // Raw S3 keys are never leaked in learner/preview payload.
        self::assertArrayNotHasKey('before_image_key', $draftCreator['body']['data']['steps'][0]);

        $draftLearner = $this->api(
            'GET',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation",
            $this->company->learner,
        );
        self::assertSame(404, $draftLearner['status']);

        // 3. Publish course so learner can take it.
        $published = $this->api(
            'PATCH',
            "/api/workspaces/{$this->company->id()}/courses/{$courseId}",
            $this->company->creator,
            ['status' => 'published'],
        );
        self::assertSame(200, $published['status'], json_encode($published));

        // 4. Cross-tenant isolation: another company's user gets 404 on simulation, frame & attempt.
        $crossGet = $this->api(
            'GET',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation",
            $this->otherCompany->learner,
        );
        self::assertSame(404, $crossGet['status']);

        $crossFrame = $this->request(
            'GET',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation-frame/0",
            $this->otherCompany->learner,
        );
        self::assertSame(404, $crossFrame->getStatusCode());

        $crossAttempt = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation/attempts",
            $this->otherCompany->learner,
            ['mode' => 'evaluation', 'steps' => []],
        );
        self::assertSame(404, $crossAttempt['status']);

        // 5. Authorized learner opens simulation and fetches workspace-scoped JPEG frame.
        $simView = $this->api(
            'GET',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation",
            $this->company->learner,
        );
        self::assertSame(200, $simView['status'], json_encode($simView));
        self::assertSame(80, $simView['body']['data']['pass_percent']);
        self::assertCount(3, $simView['body']['data']['steps']);

        $frameResp = $this->request(
            'GET',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation-frame/0",
            $this->company->learner,
        );
        self::assertSame(200, $frameResp->getStatusCode());
        self::assertSame('image/jpeg', $frameResp->getHeaderLine('Content-Type'));
        self::assertSame('FAKE-JPEG-STEP-0', (string) $frameResp->getBody());

        // 6. Anti-bypass: manual `PUT .../progress` with `completed: true` MUST NOT complete a simulation lesson!
        $bypass = $this->api(
            'PUT',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/progress",
            $this->company->learner,
            ['completed' => true],
        );
        self::assertSame(200, $bypass['status'], json_encode($bypass));
        self::assertFalse((bool) ($bypass['body']['data']['progress'][$lessonId]['completed'] ?? false));

        // 7. Guided mode attempt: records attempt (`passed: false`), does NOT mark lesson completed.
        $guided = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation/attempts",
            $this->company->learner,
            [
                'mode' => SimulationAttemptEntity::MODE_GUIDED,
                'steps' => [
                    ['step_index' => 0, 'click_nx' => 0.25, 'click_ny' => 0.50, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 1, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 2, 'typed_value' => 'Acme Corp', 'mistakes' => 0, 'hint_used' => false],
                ],
            ],
        );
        self::assertSame(200, $guided['status'], json_encode($guided));
        self::assertFalse($guided['body']['data']['passed']);
        self::assertSame(100, $guided['body']['data']['score_percent']);
        self::assertFalse((bool) ($guided['body']['course']['progress'][$lessonId]['completed'] ?? false));

        // 8. Evaluation mode with wrong click & wrong text: fails server-side (`passed: false`).
        $failedEval = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation/attempts",
            $this->company->learner,
            [
                'mode' => SimulationAttemptEntity::MODE_EVALUATION,
                'steps' => [
                    ['step_index' => 0, 'click_nx' => 0.95, 'click_ny' => 0.95, 'mistakes' => 2, 'hint_used' => true],
                    ['step_index' => 1, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 2, 'typed_value' => 'Wrong Corp', 'mistakes' => 1, 'hint_used' => false],
                ],
            ],
        );
        self::assertSame(200, $failedEval['status'], json_encode($failedEval));
        self::assertFalse($failedEval['body']['data']['passed']);
        self::assertLessThan(80, $failedEval['body']['data']['score_percent']);
        self::assertFalse((bool) ($failedEval['body']['course']['progress'][$lessonId]['completed'] ?? false));

        // 8b. Anti-bypass click without coordinates: posting `completed: true` without `click_nx`/`click_ny`
        // on a captured click step MUST NOT validate that step!
        $noCoordsBypass = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation/attempts",
            $this->company->learner,
            [
                'mode' => SimulationAttemptEntity::MODE_EVALUATION,
                'steps' => [
                    ['step_index' => 0, 'completed' => true, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 1, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 2, 'typed_value' => 'Acme Corp', 'mistakes' => 0, 'hint_used' => false],
                ],
            ],
        );
        self::assertSame(200, $noCoordsBypass['status'], json_encode($noCoordsBypass));
        self::assertFalse($noCoordsBypass['body']['data']['passed']);
        self::assertSame(2, $noCoordsBypass['body']['data']['steps_correct']);
        self::assertFalse((bool) ($noCoordsBypass['body']['course']['progress'][$lessonId]['completed'] ?? false));

        // 9. Evaluation mode with valid normalized click + redacted password step + exact typed input:
        // passes server-side, marks lesson completed, completes course & issues certificate!
        $passedEval = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/catalogue/{$courseId}/lessons/{$lessonId}/simulation/attempts",
            $this->company->learner,
            [
                'mode' => SimulationAttemptEntity::MODE_EVALUATION,
                'steps' => [
                    ['step_index' => 0, 'click_nx' => 0.252, 'click_ny' => 0.502, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 1, 'mistakes' => 0, 'hint_used' => false],
                    ['step_index' => 2, 'typed_value' => 'acme corp', 'mistakes' => 0, 'hint_used' => false],
                ],
            ],
        );
        self::assertSame(200, $passedEval['status'], json_encode($passedEval));
        self::assertTrue($passedEval['body']['data']['passed']);
        self::assertSame(100, $passedEval['body']['data']['score_percent']);
        self::assertTrue((bool) ($passedEval['body']['course']['progress'][$lessonId]['completed'] ?? false));

        // Verify persistence in DB: 3 simulation attempts + completed lesson progress + certificate issued.
        $this->em()->clear();
        $scope = $this->service(WorkspaceScope::class);
        $scope->enter($this->company->workspace, $this->company->learner);
        $attempts = $this->em()->getRepository(SimulationAttemptEntity::class)->findAll();
        self::assertCount(4, $attempts);

        $progressRows = $this->em()->getRepository(LessonProgressEntity::class)->findAll();
        self::assertNotEmpty($progressRows);
        self::assertNotNull($progressRows[0]->getCompletedAt());

        $enrollments = $this->em()->getRepository(EnrollmentEntity::class)->findAll();
        self::assertCount(1, $enrollments);
        self::assertNotNull($enrollments[0]->getCompletedAt());

        // Passing the simulation unlocks the learner's course completion certificate.
        $certsResp = $this->api(
            'GET',
            "/api/workspaces/{$this->company->id()}/certificates/mine",
            $this->company->learner,
        );
        self::assertSame(200, $certsResp['status'], json_encode($certsResp));
        self::assertCount(1, $certsResp['body']['data'] ?? []);
    }

    public function testGenerateSimulationToolWorksForWorkstationAndCloudAssetsAndEnforcesPermissions(): void
    {
        [$wsRequest, $wsAsset] = $this->createReadyWorkstationAsset($this->company);

        // Also create a Cloud Capture MediaAssetEntity::forCloud() with a simulation manifest.
        $cloudReq = new TrainingRequestEntity(
            $this->company->workspace,
            $this->company->creator,
            'Enregistrer une fiche cloud',
            TrainingSoftware::WEB,
            'https://app.example.com',
        );
        $this->em()->persist($cloudReq);
        $this->em()->flush();

        $cloudAsset = MediaAssetEntity::forCloud(
            $cloudReq,
            128,
            2000,
            [['step' => 1, 'start_ms' => 0, 'end_ms' => 2000]],
            ['mp4_key' => "media/{$this->company->id()}/cloud-captures/run-1/video.mp4"],
        );
        $cloudAsset->storeSimulationManifest([
            'version' => 1,
            'source' => 'cloud',
            'viewport' => ['width' => 1280, 'height' => 720],
            'step_count' => 1,
            'steps' => [
                [
                    'index' => 0,
                    'step' => 1,
                    'action' => 'click',
                    'instruction' => 'Cliquer sur Enregistrer',
                    'before_image_key' => "media/{$this->company->id()}/cloud-captures/run-1/avant_1.jpg",
                    'hotspot_rect' => ['x' => 100, 'y' => 100, 'w' => 120, 'h' => 40, 'cx' => 160, 'cy' => 120],
                    'norm_rect' => ['x' => 0.0781, 'y' => 0.1389, 'w' => 0.0938, 'h' => 0.0556, 'cx' => 0.125, 'cy' => 0.1667],
                    'expected_input' => null,
                    'input_redacted' => false,
                ],
            ],
        ]);
        $this->em()->persist($cloudAsset);
        $this->em()->flush();

        // Create a draft course to attach the simulation lesson to.
        $created = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/courses",
            $this->company->creator,
            ['title' => 'Cours IA Simulation'],
        );
        self::assertSame(201, $created['status']);
        $courseId = (string) $created['body']['data']['id'];

        // Re-fetch managed entities after `$this->api()` cleared the EntityManager.
        $ws = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->company->workspace->getId());
        $creator = $this->em()->find(UserEntity::class, $this->company->creator->getId());
        $learner = $this->em()->find(UserEntity::class, $this->company->learner->getId());
        self::assertNotNull($ws);
        self::assertNotNull($creator);
        self::assertNotNull($learner);

        $scope = $this->service(WorkspaceScope::class);
        $scope->enter($ws, $creator);

        $conversation = new ConversationEntity($ws, $creator);
        $this->em()->persist($conversation);
        $this->em()->flush();

        $tool = $this->service(GenerateSimulationTool::class);

        // 1. Creator runs tool on workstation asset + attaches lesson to course.
        $resWs = $tool->call($conversation, $creator, [
            'request_id' => (string) $wsRequest->getId(),
            'course_id' => $courseId,
            'title' => 'Atelier guidé CRM',
            'pass_percent' => 85,
        ]);
        self::assertTrue($resWs['generated'] ?? false, json_encode($resWs));
        self::assertSame(3, $resWs['step_count']);
        self::assertSame('workstation', $resWs['source']);
        self::assertSame(85, $resWs['pass_percent']);
        self::assertIsArray($resWs['lesson'] ?? null);
        self::assertSame($courseId, $resWs['lesson']['course_id'] ?? null);

        // 2. Creator runs tool on Cloud Capture asset by asset_id.
        $resCloud = $tool->call($conversation, $creator, [
            'asset_id' => (string) $cloudAsset->getId(),
        ]);
        self::assertTrue($resCloud['generated'] ?? false, json_encode($resCloud));
        self::assertSame('cloud', $resCloud['source']);
        self::assertSame(1, $resCloud['step_count']);

        // 3. Learner cannot invoke generate_simulation.
        $learnerConv = new ConversationEntity($ws, $learner);
        $this->em()->persist($learnerConv);
        $this->em()->flush();
        $learnerBlocked = false;
        try {
            $tool->call($learnerConv, $learner, ['asset_id' => (string) $wsAsset->getId()]);
        } catch (\RuntimeException) {
            $learnerBlocked = true;
        }
        self::assertTrue($learnerBlocked, 'Learner must be refused by GenerateSimulationTool.');

        // 4. Another workspace cannot access this company's asset.
        $otherWs = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->otherCompany->workspace->getId());
        $otherCreator = $this->em()->find(UserEntity::class, $this->otherCompany->creator->getId());
        self::assertNotNull($otherWs);
        self::assertNotNull($otherCreator);
        $scope->enter($otherWs, $otherCreator);
        $otherConv = new ConversationEntity($otherWs, $otherCreator);
        $this->em()->persist($otherConv);
        $this->em()->flush();
        $crossBlocked = false;
        try {
            $tool->call($otherConv, $otherCreator, ['asset_id' => (string) $wsAsset->getId()]);
        } catch (\Conversation\Application\ToolRefusal) {
            $crossBlocked = true;
        }
        self::assertTrue($crossBlocked, 'Cross-workspace asset must be refused by GenerateSimulationTool.');
    }

    public function testCreateSimulationLessonByAssetIdWithoutTitleAndLot8ReplaySwapsSimulationLessons(): void
    {
        [$request, $oldAsset] = $this->createReadyWorkstationAsset($this->company);

        // 1. Create a course & add a SIMULATION lesson using `asset_id` alone with empty `title` (no `request_id`).
        $created = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/courses",
            $this->company->creator,
            ['title' => 'Cours Lot 8 Simulation'],
        );
        self::assertSame(201, $created['status']);
        $courseId = (string) $created['body']['data']['id'];
        $sectionId = (string) $created['body']['data']['sections'][0]['id'];

        $added = $this->api(
            'POST',
            "/api/workspaces/{$this->company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons",
            $this->company->creator,
            [
                'type' => LessonEntity::SIMULATION,
                'title' => '',
                'asset_id' => (string) $oldAsset->getId(),
                'pass_percent' => 85,
            ],
        );
        self::assertSame(201, $added['status'], json_encode($added));
        $lessonRow = $added['body']['data']['sections'][0]['lessons'][0];
        self::assertNotSame('', trim((string) $lessonRow['title']));
        self::assertSame(85, $lessonRow['pass_percent']);
        $lessonId = (string) $lessonRow['id'];

        // 2. Lot 8 replay validation swaps `LessonEntity::SIMULATION` to the new asset while preserving pass_percent.
        $ws = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->company->workspace->getId());
        $creator = $this->em()->find(UserEntity::class, $this->company->creator->getId());
        $managedReq = $this->em()->find(TrainingRequestEntity::class, $request->getId());
        $managedOld = $this->em()->find(MediaAssetEntity::class, $oldAsset->getId());
        self::assertNotNull($ws);
        self::assertNotNull($creator);
        self::assertNotNull($managedReq);
        self::assertNotNull($managedOld);

        $scope = $this->service(WorkspaceScope::class);
        $scope->enter($ws, $creator);

        $newAsset = new MediaAssetEntity(
            null,
            2048,
            str_repeat('b', 64),
            4000,
            [['step' => 1, 'start_ms' => 0, 'end_ms' => 4000]],
            $managedReq,
        );
        $newAsset->uploaded();
        $newAsset->ready([], '', 4000);
        $newAsset->markPendingValidation();
        $this->em()->persist($newAsset);

        $replay = new TutorialReplayEntity(
            $managedReq,
            $managedOld,
            $creator,
            '2.0',
            TutorialReplayEntity::STATUS_READY_FOR_VALIDATION,
            [1],
        );
        $replay->attachCandidate($newAsset);
        $replay->markReadyForValidation();
        $this->em()->persist($replay);
        $this->em()->flush();

        $replays = $this->service(TutorialReplays::class);
        $summary = $replays->validate($replay, $creator);
        self::assertSame(1, $summary['swapped_lessons']);

        $this->em()->clear();
        $scope->enter($ws, $creator);
        $reloadedLesson = $this->em()->find(LessonEntity::class, new \Shared\Domain\ValueObjects\Id($lessonId));
        self::assertNotNull($reloadedLesson);
        self::assertSame((string) $newAsset->getId(), (string) $reloadedLesson->getVideo()?->getId());
        self::assertSame(85, $reloadedLesson->getSimulationPassPercent());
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

    /**
     * @return array{0:TrainingRequestEntity,1:MediaAssetEntity}
     */
    private function createReadyWorkstationAsset(Company $company): array
    {
        $scope = $this->service(WorkspaceScope::class);
        $scope->enter($company->workspace, $company->creator);

        $request = new TrainingRequestEntity(
            $company->workspace,
            $company->creator,
            'Créer un client dans le CRM',
            TrainingSoftware::WEB,
            'https://crm.example.com',
        );
        $this->em()->persist($request);
        $this->em()->flush();

        $this->connection()->executeStatement(
            'UPDATE training_request SET status = ? WHERE id = ?',
            [TrainingRequestStatus::EXPLORING->value, $request->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($request);

        $request->propose([
            'etapes' => [
                ['action' => 'left_click', 'cible' => 'Bouton Nouveau client', 'valeur' => '', 'avant' => '', 'attendu' => 'Formulaire ouvert'],
                ['action' => 'type', 'cible' => 'Champ mot de passe', 'valeur' => 'TopSecret!', 'avant' => '', 'attendu' => 'Mot de passe saisi'],
                ['action' => 'type', 'cible' => 'Nom du client', 'valeur' => 'Acme Corp', 'avant' => '', 'attendu' => 'Nom saisi'],
            ],
        ]);
        $this->em()->flush();

        $scenarioSteps = $request->getCurrentScenario()?->getScenario()['etapes'] ?? [];
        $captured = MediaAssets::captured(
            [
                [
                    'step' => 1,
                    'point' => [0.25, 0.50],
                    'avant' => 'avant_1.jpg',
                    'viewport' => [1920, 1080],
                    'hotspot_rect' => ['x' => 440, 'y' => 520, 'w' => 88, 'h' => 44, 'cx' => 484, 'cy' => 542],
                    'action' => 'left_click',
                ],
                [
                    'step' => 2,
                    'avant' => 'avant_2.jpg',
                    'action' => 'type',
                    'expected_input' => 'TopSecret!',
                ],
                [
                    'step' => 3,
                    'avant' => 'avant_3.jpg',
                    'action' => 'type',
                    'expected_input' => 'Acme Corp',
                ],
            ],
            ['avant_1.jpg', 'avant_2.jpg', 'avant_3.jpg'],
            is_array($scenarioSteps) ? $scenarioSteps : [],
        );

        $asset = new MediaAssetEntity(
            null,
            1024,
            str_repeat('a', 64),
            4000,
            [
                ['step' => 1, 'start_ms' => 0, 'end_ms' => 1200, 'click_ms' => 400],
                ['step' => 2, 'start_ms' => 1200, 'end_ms' => 2500],
                ['step' => 3, 'start_ms' => 2500, 'end_ms' => 4000],
            ],
            $request,
        );
        $asset->uploaded();
        $asset->ready([], '', 4000);
        $asset->captured($captured);
        $this->em()->persist($asset);
        $this->em()->flush();

        $this->connection()->executeStatement(
            'UPDATE training_request SET status = ? WHERE id = ?',
            [TrainingRequestStatus::COMPLETED->value, $request->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($request);

        // Upload the JPEG frame for step 0 in S3/MinIO so `GET .../simulation-frame/0` streams real bytes.
        $store = $this->service(MediaStore::class);
        $store->put($asset->prefix() . 'hls/avant_1.jpg', 'FAKE-JPEG-STEP-0', 'image/jpeg');

        $builder = $this->service(SimulationBuilder::class);
        $builder->buildForAsset($asset);
        $this->em()->flush();

        return [$request, $asset];
    }
}
