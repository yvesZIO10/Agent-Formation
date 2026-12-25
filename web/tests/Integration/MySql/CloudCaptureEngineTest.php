<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\CloudBrowserSessions;
use Agent\Application\CloudCaptureRunner;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\CreditEstimator;
use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Application\Tools\StartRecordingTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Application\EngagingGesture;
use Doctrine\DBAL\ParameterType;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\Name;
use InvalidArgumentException;
use Learning\Application\DemoBrowserClient;
use Learning\Application\SimulationBuilder;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/**
 * Lot 12, PR 12.2: Cloud Capture Web engine (`explore`, `rehearse`, `record`) orchestration:
 * - Decrypted `storageState` injection & strict zero-leak guide sanitization
 * - Canonical `guide.json` (`hotspot_rect`, DOM selector, before-action screenshot)
 * - Workspace-scoped presigned S3/R2 PUT URLs in `record` mode
 * - Auth-wall detection (`auth_required: true`) -> `needs_reauth` + C18 pause on active request
 * - `PlanEntitlements::FEATURE_CLOUD_CAPTURE` guard & cross-tenant isolation
 */
final class CloudCaptureEngineTest extends PaystackTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company('cloud-engine-co');
    }

    public function testExploreAndRecordModesGenerateGuideAndPresignedUploadUrls(): void
    {
        $session = $this->createActiveSession($this->company, 'erp.example.com', 'https://erp.example.com/invoices');

        $capturedRequests = [];
        $responses = $this->service(ResponseFactoryInterface::class);
        $streams = $this->service(StreamFactoryInterface::class);
        $http = new class ($capturedRequests, $responses, $streams) implements ClientInterface {
            /** @param list<array{method:string,uri:string,body:array<string,mixed>}> $captured */
            public function __construct(
                public array &$captured,
                private ResponseFactoryInterface $responses,
                private StreamFactoryInterface $streams,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $body = json_decode((string) $request->getBody(), true);
                $this->captured[] = [
                    'method' => $request->getMethod(),
                    'uri' => (string) $request->getUri(),
                    'body' => is_array($body) ? $body : [],
                ];

                $mode = $body['mode'] ?? 'explore';
                $payload = [
                    'ok' => true,
                    'auth_required' => false,
                    'mode' => $mode,
                    'width' => 1280,
                    'height' => 720,
                    'final_url' => 'https://erp.example.com/invoices',
                    'title' => 'Factures OpenAI ERP',
                    'duration_ms' => $mode === 'record' ? 4200 : null,
                    'size_bytes' => $mode === 'record' ? 185_000 : null,
                    'uploaded' => $mode === 'record' && !empty($body['upload_url']),
                    'guide' => [
                        'version' => 1,
                        'mode' => $mode,
                        'cookies' => [['name' => 'should_be_stripped', 'value' => 'secret']],
                        'viewport' => ['width' => 1280, 'height' => 720],
                        'url' => 'https://erp.example.com/invoices',
                        'title' => 'Factures OpenAI ERP',
                        'steps' => [
                            [
                                'step_index' => 0,
                                'action' => 'click',
                                'selector' => '[data-testid="new-invoice"]',
                                'label' => 'Nouvelle facture',
                                'hotspot_rect' => ['x' => 120, 'y' => 84, 'w' => 164, 'h' => 38, 'cx' => 202, 'cy' => 103],
                                'expected_input' => null,
                                'url' => 'https://erp.example.com/invoices',
                                'timestamp_ms' => 410,
                                'before_screenshot_base64' => 'ZmFrZS1qcGVn',
                            ],
                        ],
                    ],
                    'discovered_elements' => $mode === 'explore'
                        ? [['tag' => 'button', 'selector' => '[data-testid="new-invoice"]', 'label' => 'Nouvelle facture']]
                        : [],
                ];

                return $this->responses->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode($payload, JSON_THROW_ON_ERROR)));
            }
        };

        $mediaStore = new class () extends MediaStore {
            public function __construct()
            {
                parent::__construct('http://storage:8333', 'http://localhost:8333', 'test-bucket', 'ak', 'sk');
            }

            public function putUrl(string $key, int $seconds, bool $public = false): string
            {
                return 'https://r2.example.com/test-bucket/' . $key . '?X-Amz-Expires=' . $seconds;
            }

            public function put(string $key, string $bytes, string $type): void
            {
                // Accepted in-memory for test.
            }
        };

        $runner = $this->makeRunner($http, $mediaStore);

        // 1. Explore mode
        $explore = $runner->run(
            $this->company->workspace,
            $session,
            CloudCaptureRunner::MODE_EXPLORE,
            ['steps' => [['action' => 'click', 'selector' => '[data-testid="new-invoice"]', 'label' => 'Nouvelle facture']]],
            null,
            $this->company->creator,
        );

        self::assertTrue($explore['ok']);
        self::assertFalse($explore['auth_required']);
        self::assertSame('explore', $explore['mode']);
        self::assertArrayNotHasKey('cookies', $explore['guide']);
        self::assertStringNotContainsString('OpenAI', (string) $explore['title']);
        self::assertCount(1, $explore['guide']['steps']);
        self::assertSame(202, $explore['guide']['steps'][0]['hotspot_rect']['cx']);
        self::assertNotNull($session->getLastUsedAt());

        // 2. Record mode: generates workspace-scoped presigned PUT URLs for video + poster
        $record = $runner->run(
            $this->company->workspace,
            $session,
            CloudCaptureRunner::MODE_RECORD,
            ['steps' => [['action' => 'click', 'selector' => '[data-testid="new-invoice"]', 'label' => 'Nouvelle facture']]],
            null,
            $this->company->creator,
        );

        self::assertTrue($record['ok']);
        self::assertTrue($record['uploaded']);
        self::assertSame(4200, $record['duration_ms']);
        self::assertSame(185_000, $record['size_bytes']);
        $wsId = $this->company->id();
        self::assertStringStartsWith("media/{$wsId}/cloud-captures/", (string) $record['video_key']);
        self::assertStringEndsWith('/video.mp4', (string) $record['video_key']);
        self::assertStringStartsWith("media/{$wsId}/cloud-captures/", (string) $record['poster_key']);
        self::assertStringEndsWith('/poster.png', (string) $record['poster_key']);

        $sentRecordPayload = $capturedRequests[1]['body'];
        self::assertSame('record', $sentRecordPayload['mode']);
        self::assertFalse($sentRecordPayload['include_inline_media']);
        self::assertTrue($sentRecordPayload['openscreen_cursor']);
        self::assertStringContainsString("media/{$wsId}/cloud-captures/", (string) $sentRecordPayload['upload_url']);
        self::assertStringContainsString('/video.mp4.cursor.json', (string) $sentRecordPayload['cursor_upload_url']);
        self::assertSame('sid', $sentRecordPayload['storage_state']['cookies'][0]['name']);
        // Raw base64 screenshot is stripped from returned `$guide` once uploaded to S3/R2!
        self::assertArrayNotHasKey('before_screenshot_base64', $record['guide']['steps'][0]);
        self::assertStringStartsWith("media/{$wsId}/cloud-captures/", (string) ($record['guide']['steps'][0]['before_image_key'] ?? ''));
    }

    public function testAuthRequiredMarksSessionNeedsReauthAndPausesRequestInC18(): void
    {
        $session = $this->createActiveSession($this->company, 'crm.example.com', 'https://crm.example.com/deals');

        // Create an active training request in EXPLORING state so C18 pause engages.
        $trainingRequest = new TrainingRequestEntity(
            $this->company->workspace,
            $this->company->creator,
            'Créer une opportunité',
            TrainingSoftware::WEB,
            'https://crm.example.com/deals',
        );
        $this->em()->persist($trainingRequest);
        $this->em()->flush();
        $this->connection()->executeStatement(
            'UPDATE training_request SET status = ? WHERE id = ?',
            [TrainingRequestStatus::EXPLORING->value, $trainingRequest->getId()->getValue()->getBytes()],
        );
        $this->em()->refresh($trainingRequest);

        $responses = $this->service(ResponseFactoryInterface::class);
        $streams = $this->service(StreamFactoryInterface::class);
        $http = new class ($responses, $streams) implements ClientInterface {
            public function __construct(
                private ResponseFactoryInterface $responses,
                private StreamFactoryInterface $streams,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->responses->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode([
                        'ok' => false,
                        'auth_required' => true,
                        'mode' => 'rehearse',
                        'step_index' => 2,
                        'step_label' => 'Enregistrer le deal',
                        'url' => 'https://crm.example.com/login',
                        'reason' => 'La session web a expiré.',
                        'guide' => ['version' => 1, 'steps' => []],
                    ], JSON_THROW_ON_ERROR)));
            }
        };

        $runner = $this->makeRunner($http);
        $res = $runner->run(
            $this->company->workspace,
            $session,
            CloudCaptureRunner::MODE_REHEARSE,
            [],
            $trainingRequest,
            $this->company->creator,
        );

        self::assertFalse($res['ok']);
        self::assertTrue($res['auth_required']);
        self::assertTrue($res['request_paused']);
        self::assertSame(CloudBrowserSessionEntity::STATUS_NEEDS_REAUTH, $session->getStatus());
        self::assertSame(TrainingRequestStatus::NEEDS_DECISION, $trainingRequest->getStatus());
        self::assertSame(2, $trainingRequest->getPauseStepIndex());
        self::assertSame('Enregistrer le deal', $trainingRequest->getPauseState()['step_label']);
    }

    public function testMissingElementStepFailureIsPropagatedAsOkFalse(): void
    {
        $session = $this->createActiveSession($this->company, 'crm.example.com', 'https://crm.example.com/deals');
        $responses = $this->service(ResponseFactoryInterface::class);
        $streams = $this->service(StreamFactoryInterface::class);
        $http = new class ($responses, $streams) implements ClientInterface {
            public function __construct(
                private ResponseFactoryInterface $responses,
                private StreamFactoryInterface $streams,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->responses->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode([
                        'ok' => false,
                        'auth_required' => false,
                        'mode' => 'rehearse',
                        'failed_step_index' => 0,
                        'failed_step_label' => 'Bouton fantôme',
                        'url' => 'https://crm.example.com/deals',
                        'reason' => 'Élément cible introuvable pour l’étape « Bouton fantôme ».',
                        'guide' => ['version' => 1, 'steps' => []],
                    ], JSON_THROW_ON_ERROR)));
            }
        };

        $runner = $this->makeRunner($http);
        $res = $runner->run(
            $this->company->workspace,
            $session,
            CloudCaptureRunner::MODE_REHEARSE,
            ['steps' => [['action' => 'click', 'selector' => '#does-not-exist', 'label' => 'Bouton fantôme']]],
            null,
            $this->company->creator,
        );

        self::assertFalse($res['ok']);
        self::assertFalse($res['auth_required']);
        self::assertSame(0, $res['failed_step_index']);
        self::assertSame('Bouton fantôme', $res['failed_step_label']);
        self::assertStringContainsString('introuvable', (string) $res['reason']);
        self::assertSame(CloudBrowserSessionEntity::STATUS_ACTIVE, $session->getStatus());
    }

    /** Only the film makes the step that nothing undoes: its creator has validated it. */
    public function testARehearsalStopsBeforeTheStepThatEngages(): void
    {
        $session = $this->createActiveSession($this->company, 'app.exemple.ci', 'https://app.exemple.ci/messages');
        $http = new class ($this->service(ResponseFactoryInterface::class), $this->service(StreamFactoryInterface::class)) implements ClientInterface {
            /** @var list<array<string,mixed>> */
            public array $sent = [];

            public function __construct(private ResponseFactoryInterface $responses, private StreamFactoryInterface $streams)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = $asked = (array) json_decode((string) $request->getBody(), true);
                $stopped = $asked['mode'] === 'record' ? [] : ['stopped_before' => ['step' => 2, 'label' => 'Bouton Envoyer', 'says' => 'Envoyer']];

                return $this->responses->createResponse(200)->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode(['ok' => true, 'guide' => ['steps' => []], 'duration_ms' => 1000] + $stopped, JSON_THROW_ON_ERROR)));
            }
        };
        $steps = [
            ['action' => 'type', 'cible' => 'Message', 'valeur' => 'Bonjour'],
            ['action' => 'left_click', 'cible' => 'Bouton Envoyer', 'irreversible' => true],
            ['action' => 'wait'],
        ];
        $play = fn(string $mode, array $steps): array => $this->makeRunner($http)
            ->run($this->company->workspace, $session, $mode, ['steps' => $steps], null, $this->company->creator);
        $actions = static fn(array $sent): array => array_column($sent['steps'], 'action');

        $rehearsed = $play(CloudCaptureRunner::MODE_REHEARSE, $steps);
        self::assertSame(['type', 'hover'], $actions($http->sent[0]), 'the button is looked for, not pressed');
        self::assertSame(EngagingGesture::words(), $http->sent[0]['engaging']);
        self::assertSame(['step' => 2, 'label' => 'Bouton Envoyer', 'says' => 'Envoyer', 'steps_after' => 1], $rehearsed['stopped_before']);

        // An address that acts as soon as it is opened, a key that sends: neither.
        $play(CloudCaptureRunner::MODE_EXPLORE, [['action' => 'navigate', 'url' => 'https://app.exemple.ci/logout']]);
        $play(CloudCaptureRunner::MODE_REHEARSE, [['action' => 'press_key', 'key' => 'Enter', 'irreversible' => true]]);
        self::assertSame([['wait'], ['wait']], array_map($actions, array_slice($http->sent, 1)));

        self::assertNull($play(CloudCaptureRunner::MODE_RECORD, $steps)['stopped_before']);
        self::assertSame(['type', 'left_click', 'wait'], $actions($http->sent[3]), 'the film does it all');
    }

    public function testPlanEntitlementAndCrossTenantIsolationAreEnforced(): void
    {
        $session = $this->createActiveSession($this->company, 'erp.example.com', 'https://erp.example.com');
        $other = $this->company('intruder-engine');

        // Cross-tenant HTTP route returns 404.
        $crossRes = $this->request(
            'POST',
            "/api/workspaces/{$other->id()}/cloud-sessions/{$session->getId()}/run",
            $other->creator,
            ['mode' => 'explore'],
        );
        self::assertSame(404, $crossRes->getStatusCode());

        // Cross-tenant service call throws InvalidArgumentException.
        $responses = $this->service(ResponseFactoryInterface::class);
        $streams = $this->service(StreamFactoryInterface::class);
        $http = new class ($responses, $streams) implements ClientInterface {
            public function __construct(
                private ResponseFactoryInterface $responses,
                private StreamFactoryInterface $streams,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->responses->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream('{"ok":true}'));
            }
        };
        $runner = $this->makeRunner($http);

        $threwIsolation = false;
        try {
            $runner->run($other->workspace, $session, CloudCaptureRunner::MODE_EXPLORE);
        } catch (InvalidArgumentException) {
            $threwIsolation = true;
        }
        self::assertTrue($threwIsolation);

        // Plan without FEATURE_CLOUD_CAPTURE throws PlanEntitlementException.
        $snapId = $this->company->subscription->getPlan()->getId()->getValue()->getBytes();
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET feature_flags = ? WHERE id = ?',
            [json_encode([PlanEntitlements::FEATURE_CLOUD_CAPTURE => false]), $snapId],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->clear();
        $reloadedWorkspace = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->company->workspace->getId()->getValue());
        $reloadedSession = $this->em()->find(CloudBrowserSessionEntity::class, $session->getId()->getValue());
        self::assertNotNull($reloadedWorkspace);
        self::assertNotNull($reloadedSession);

        $threwPlan = false;
        try {
            $runner->run($reloadedWorkspace, $reloadedSession, CloudCaptureRunner::MODE_EXPLORE);
        } catch (FeatureNotIncludedException) {
            $threwPlan = true;
        }
        self::assertTrue($threwPlan);
    }

    public function testCreditRateMeteringC19EstimateAndC13StandardDiscoveryQuota(): void
    {
        // 1. `browser:cloud_capture:minute` is listed in CreditRates under `platform`.
        $rates = $this->service(CreditRates::class);
        $cloudLine = null;
        foreach ($rates->lines() as $line) {
            if ($line['key'] === 'browser:cloud_capture:minute') {
                $cloudLine = $line;
                break;
            }
        }
        self::assertNotNull($cloudLine);
        self::assertSame('platform', $cloudLine['group']);
        self::assertSame(1, $cloudLine['unit_size']);
        self::assertSame('minute', $cloudLine['unit']);
        self::assertGreaterThan(0.0, (float) $cloudLine['cost_usd']);

        // Configure credit conversion settings so rates & estimator return positive credits.
        $perUsd = new \ReflectionProperty($rates, 'perUsd');
        $perUsd->setValue($rates, '100');
        $margin = new \ReflectionProperty($rates, 'defaultMargin');
        $margin->setValue($rates, '20');

        // 2. C19 pre-estimation for `start_recording` includes `browser:cloud_capture:minute` when target is `cloud`.
        $estimator = new CreditEstimator($rates, $this->service(Credits::class));
        $wsEstimate = $estimator->forToolCall($this->company->workspace, 'start_recording', ['execution_target' => 'workstation']);
        $cloudEstimate = $estimator->forToolCall($this->company->workspace, 'start_recording', ['execution_target' => 'cloud']);
        self::assertNotNull($wsEstimate);
        self::assertNotNull($cloudEstimate);
        self::assertGreaterThan($wsEstimate['estimated_credits'], $cloudEstimate['estimated_credits']);

        // 3. Conversation `execution_target` persists on POST /conversations & exposes quota on GET /cloud-sessions.
        $convRes = $this->request('POST', "/api/workspaces/{$this->company->id()}/conversations", $this->company->creator, [
            'creation_mode' => 'tutorial',
            'execution_target' => 'cloud',
        ]);
        self::assertSame(201, $convRes->getStatusCode(), (string) $convRes->getBody());
        $convJson = $this->json($convRes);
        self::assertSame('tutorial', $convJson['creation_mode']);
        self::assertSame('cloud', $convJson['execution_target']);

        $sessionsRes = $this->request('GET', "/api/workspaces/{$this->company->id()}/cloud-sessions", $this->company->creator);
        self::assertSame(200, $sessionsRes->getStatusCode());
        $sessionsJson = $this->json($sessionsRes);
        self::assertArrayHasKey('quota', $sessionsJson);
        self::assertTrue($sessionsJson['quota']['discovery_mode']);
        self::assertSame(PlanEntitlements::CLOUD_CAPTURE_STANDARD_MONTHLY_QUOTA, $sessionsJson['quota']['monthly_limit']);

        // 4. Exhausted credits block cloud capture before contacting demo-browser.
        $wsRef = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->company->workspace->getId()->getValue());
        $userRef = $this->em()->find(\User\Domain\Entities\UserEntity::class, $this->company->creator->getId()->getValue());
        self::assertNotNull($wsRef);
        self::assertNotNull($userRef);
        $session = new CloudBrowserSessionEntity($wsRef, $userRef, 'erp.example.com', 'https://erp.example.com', 'Test App');
        $this->service(CloudBrowserSessions::class)->encryptAndStore($session, ['cookies' => [], 'origins' => []], 0, 30);
        $this->em()->persist($session);
        $this->em()->flush();

        $credits = $this->service(Credits::class);
        $avail = (float) $credits->balance($wsRef)['available'];
        if ($avail > 0) {
            $credits->consume($wsRef, $userRef, 'test', $avail, 'exhaust-for-test');
        }
        $this->em()->flush();
        $reloadedWs = $wsRef;
        $reloadedSession = $session;

        $responses = $this->service(ResponseFactoryInterface::class);
        $streams = $this->service(StreamFactoryInterface::class);
        $http = new class ($responses, $streams) implements ClientInterface {
            public function __construct(
                private ResponseFactoryInterface $responses,
                private StreamFactoryInterface $streams,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->responses->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream('{"ok":true,"guide":{"steps":[]}}'));
            }
        };
        $runner = $this->makeRunner($http);
        $threwCredits = false;
        try {
            $runner->run($reloadedWs, $reloadedSession, CloudCaptureRunner::MODE_EXPLORE);
        } catch (InsufficientCreditsException) {
            $threwCredits = true;
        }
        self::assertTrue($threwCredits);
    }

    public function testCloudRequestsNeverRouteToWindowsWorkstationsAndStartRecordingRunsInCloud(): void
    {
        // 1. Pair a Windows workstation for the creator.
        $ws = new WorkstationEntity($this->company->workspace, new Name('PC Créateur'), $this->company->creator);
        $token = (string) $ws->getToken();
        $this->em()->persist($ws);

        // 2. Create a cloud-targeted training request in SUBMITTED (waitingForARun).
        $cloudSession = $this->createActiveSession($this->company, 'erp.example.com', 'https://erp.example.com/invoices');
        $cloudReq = new TrainingRequestEntity(
            $this->company->workspace,
            $this->company->creator,
            'Créer une facture cloud',
            TrainingSoftware::WEB,
            'https://erp.example.com/invoices',
        );
        $cloudReq->setExecutionTarget(TrainingRequestEntity::EXECUTION_TARGET_CLOUD);
        $cloudReq->useCloudSession($cloudSession);
        $this->em()->persist($cloudReq);
        $this->em()->flush();

        // 3. Windows workstation polling (/next) AND SSE (/stream?wait=0) MUST NOT pick up the cloud request!
        $nextRes = $this->request('GET', '/api/agent/requests/next', null, [], ['Authorization' => 'Bearer ' . $token]);
        self::assertSame(204, $nextRes->getStatusCode(), (string) $nextRes->getBody());

        $streamRes = $this->request('GET', '/api/agent/stream?wait=0', null, [], ['Authorization' => 'Bearer ' . $token]);
        self::assertSame(200, $streamRes->getStatusCode());
        self::assertStringNotContainsString((string) $cloudReq->getId(), (string) $streamRes->getBody());

        // 4. StartRecordingTool executes CloudCaptureRunner::run(..., 'record') when target is `cloud`.
        $reloadedWs = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->company->workspace->getId()->getValue());
        $reloadedUser = $this->em()->find(\User\Domain\Entities\UserEntity::class, $this->company->creator->getId()->getValue());
        $reloadedReq = $this->em()->find(TrainingRequestEntity::class, $cloudReq->getId()->getValue());
        self::assertNotNull($reloadedWs);
        self::assertNotNull($reloadedUser);
        self::assertNotNull($reloadedReq);

        // Transition request to VALIDATED with a rehearsed scenario v1.
        $this->connection()->executeStatement(
            'UPDATE training_request SET status = ? WHERE id = ?',
            [TrainingRequestStatus::EXPLORING->value, $reloadedReq->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($reloadedReq);
        self::assertTrue($reloadedReq->propose(['etapes' => [['action' => 'click', 'selector' => '#save', 'label' => 'Enregistrer']]]));
        self::assertTrue($reloadedReq->decide(true));

        $conv = new ConversationEntity($reloadedWs, $reloadedUser, 'Tuto cloud');
        $conv->useExecutionTarget('cloud');
        $conv->attach($reloadedReq);
        $this->em()->persist($conv);
        $this->em()->flush();

        $responses = $this->service(ResponseFactoryInterface::class);
        $streams = $this->service(StreamFactoryInterface::class);
        $http = new class ($responses, $streams) implements ClientInterface {
            public function __construct(
                private ResponseFactoryInterface $responses,
                private StreamFactoryInterface $streams,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->responses->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode([
                        'ok' => true,
                        'auth_required' => false,
                        'mode' => 'record',
                        'duration_ms' => 2500,
                        'size_bytes' => 95_000,
                        'uploaded' => true,
                        'guide' => ['version' => 1, 'steps' => []],
                    ], JSON_THROW_ON_ERROR)));
            }
        };

        $mediaStore = new class () extends MediaStore {
            public function __construct()
            {
                parent::__construct('http://storage:8333', 'http://localhost:8333', 'test-bucket', 'ak', 'sk');
            }

            public function putUrl(string $key, int $seconds, bool $public = false): string
            {
                return 'https://r2.example.com/test-bucket/' . $key . '?X-Amz-Expires=' . $seconds;
            }

            public function put(string $key, string $bytes, string $type): void
            {
                // Accepted in-memory for test.
            }
        };

        $tool = new StartRecordingTool(
            $this->service(TrainingRequests::class),
            $this->service(WorkspaceMembershipRepositoryInterface::class),
            $this->makeRunner($http, $mediaStore),
            $this->service(CloudBrowserSessions::class),
        );

        $out = $tool->call($conv, $reloadedUser, ['version' => 1, 'execution_target' => 'cloud']);
        self::assertSame('completed', $out['recording']);
        self::assertSame('cloud', $out['execution_target']);
        self::assertNotEmpty($out['asset_id']);
        self::assertStringStartsWith("media/{$this->company->id()}/cloud-captures/", (string) $out['video_key']);
        self::assertStringNotContainsString('poste', strtolower((string) $out['next']));
        self::assertSame(TrainingRequestStatus::COMPLETED, $reloadedReq->getStatus());

        // Verify the Cloud Capture `simulation_manifest` was actually persisted in MySQL on MediaAssetEntity!
        $persistedAsset = $this->em()->find(MediaAssetEntity::class, new \Shared\Domain\ValueObjects\Id((string) $out['asset_id']));
        self::assertInstanceOf(MediaAssetEntity::class, $persistedAsset);
        self::assertSame('cloud', $persistedAsset->getSimulationManifest()['source'] ?? null);
        self::assertSame((string) $persistedAsset->getId(), $persistedAsset->getSimulationManifest()['asset_id'] ?? null);
    }

    private function createActiveSession(Company $co, string $domain, string $url): CloudBrowserSessionEntity
    {
        $service = $this->service(CloudBrowserSessions::class);
        $session = new CloudBrowserSessionEntity($co->workspace, $co->creator, $domain, $url, 'Test App');
        $service->encryptAndStore(
            $session,
            [
                'cookies' => [['name' => 'sid', 'value' => 'opaque-session-token', 'domain' => $domain]],
                'origins' => [],
            ],
            1,
            30,
        );
        $this->em()->persist($session);
        $this->em()->flush();

        return $session;
    }

    private function makeRunner(ClientInterface $http, ?MediaStore $mediaStore = null): CloudCaptureRunner
    {
        $browser = new DemoBrowserClient(
            $http,
            $this->service(RequestFactoryInterface::class),
            $this->service(StreamFactoryInterface::class),
            'http://demo-browser:3100',
            'test-secret',
        );

        $store = $mediaStore ?? new MediaStore('', '', 'test', '', '');

        return new CloudCaptureRunner(
            $this->em(),
            $this->service(CloudBrowserSessions::class),
            $browser,
            $store,
            $this->service(PlanEntitlements::class),
            $this->service(SecurityAuditTrail::class),
            $this->service(Credits::class),
            $this->service(CreditMeter::class),
            new SimulationBuilder($store),
        );
    }
}
