<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaAssets;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Application;
use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Learning\Application\DemoBrowserClient;
use Learning\Application\MirrorSandbox;
use Learning\Application\SimulationBuilder;
use Learning\Application\Simulations;
use Learning\Application\XapiConnector;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\MirrorSandboxSessionEntity;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 13, PR 13.3: End-to-end integration tests for DemoBox Mirror Niveau 2
 * (Pro/Enterprise plan entitlement, SSRF validation, strict workspace+user isolation,
 * hard 10-minute cap, hybrid DOM verifier, `browser:mirror_n2:minute` credit metering,
 * and automatic Tracking/Certificates/xAPI completion).
 */
final class MirrorSandboxTest extends HttpTestCase
{
    private Company $proCompany;
    private Company $standardCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proCompany = $this->company('mirror-n2-pro');
        $this->standardCompany = $this->company('mirror-n2-std');
        $this->otherCompany = $this->company('mirror-n2-other');

        // Give proCompany an active Pro subscription (FEATURE_MIRROR_N2 enabled)
        // and standardCompany an active Standard subscription (FEATURE_MIRROR_N2 disabled).
        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->standardCompany->workspace, PlanEntitlements::TIER_STANDARD);
    }

    public function testCreditRatesGridDeclaresMirrorN2Minute(): void
    {
        $rates = $this->service(CreditRates::class);
        $found = null;
        foreach ($rates->lines() as $row) {
            if (($row['key'] ?? null) === 'browser:mirror_n2:minute') {
                $found = $row;
                break;
            }
        }
        self::assertNotNull($found, 'browser:mirror_n2:minute must be declared in CreditRates.');
        self::assertSame('platform', $found['group'] ?? null);
    }

    public function testStandardPlanIsForbiddenAndSsrfIsRejected(): void
    {
        [$stdCourseId, $stdLessonId] = $this->createPublishedSimulationCourse($this->standardCompany);
        [$proCourseId, $proLessonId] = $this->createPublishedSimulationCourse($this->proCompany);

        // 1. Standard plan learner gets HTTP 403 `feature_not_included`.
        $stdRes = $this->api(
            'POST',
            "/api/workspaces/{$this->standardCompany->id()}/catalogue/{$stdCourseId}/lessons/{$stdLessonId}/mirror-n2/sessions",
            $this->standardCompany->learner,
            [],
        );
        self::assertSame(403, $stdRes['status'], json_encode($stdRes));
        self::assertSame('feature_not_included', $stdRes['body']['code'] ?? null);

        // 2. Pro plan learner passing a private/loopback SSRF URL gets HTTP 422.
        $ssrfLoopback = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$proCourseId}/lessons/{$proLessonId}/mirror-n2/sessions",
            $this->proCompany->learner,
            ['target_url' => 'http://127.0.0.1:8080/internal'],
        );
        self::assertSame(422, $ssrfLoopback['status'], json_encode($ssrfLoopback));

        $ssrfMeta = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$proCourseId}/lessons/{$proLessonId}/mirror-n2/sessions",
            $this->proCompany->learner,
            ['target_url' => 'http://169.254.169.254/latest/meta-data/'],
        );
        self::assertSame(422, $ssrfMeta['status'], json_encode($ssrfMeta));

        // 3. Cross-domain target_url override (different host from the lesson's app) MUST be rejected (HTTP 422)!
        $crossHost = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$proCourseId}/lessons/{$proLessonId}/mirror-n2/sessions",
            $this->proCompany->learner,
            ['target_url' => 'https://unrelated-external-site.example.org/watch'],
        );
        self::assertSame(422, $crossHost['status'], json_encode($crossHost));
    }

    public function testEndToEndMirrorN2IsolationVerificationHard10MinCapAndCertificates(): void
    {
        [$courseId, $lessonId] = $this->createPublishedSimulationCourse($this->proCompany);

        // Add a second learner in the SAME workspace to test strict cross-user session isolation.
        $secondLearner = $this->user('second-learner@mirror-n2-pro.test');
        $wsPro = $this->em()->find(WorkspaceEntity::class, $this->proCompany->workspace->getId());
        $managedSecond = $this->em()->find(UserEntity::class, $secondLearner->getId());
        self::assertNotNull($wsPro);
        self::assertNotNull($managedSecond);
        $this->em()->persist(new WorkspaceMembershipEntity($wsPro, $managedSecond, WorkspaceMembershipRole::LEARNER));
        $this->em()->flush();

        // Install a fake DemoBrowserClient HTTP transport that tracks calls & returns deterministic DOM verification.
        $verifyCallCount = 0;
        $closedBrowserSessions = [];
        $fakeHttp = new class ($verifyCallCount, $closedBrowserSessions) implements ClientInterface {
            public function __construct(public int &$verifyCount, public array &$closedIds)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $method = $request->getMethod();
                $path = $request->getUri()->getPath();
                $streams = new StreamFactory();

                if ($method === 'POST' && $path === '/sessions') {
                    return new Response($streams->createStream((string) json_encode([
                        'session_id' => 'browser-sess-n2-1',
                        'stream_token' => 'secret-token-never-exposed',
                        'viewport' => ['width' => 1280, 'height' => 720],
                        'max_duration_seconds' => 600,
                        'expires_at' => (new DateTimeImmutable('+600 seconds'))->format(DATE_ATOM),
                    ])), 201, ['Content-Type' => 'application/json']);
                }

                if ($method === 'GET' && str_starts_with($path, '/frame/')) {
                    return new Response($streams->createStream('LIVE-N2-JPEG-BYTES'), 200, ['Content-Type' => 'image/jpeg']);
                }

                if ($method === 'POST' && str_ends_with($path, '/action')) {
                    return new Response($streams->createStream((string) json_encode([
                        'ok' => true,
                        'observation' => ['url' => 'https://crm.example.com/clients/new', 'title' => 'Nouveau client'],
                    ])), 200, ['Content-Type' => 'application/json']);
                }

                if ($method === 'POST' && str_ends_with($path, '/verify-step')) {
                    $this->verifyCount++;
                    // Call 1: DOM not matched yet. Call 2+: DOM matched!
                    $matched = $this->verifyCount >= 2;

                    return new Response($streams->createStream((string) json_encode([
                        'ok' => true,
                        'url' => 'https://crm.example.com/clients/new',
                        'title' => 'Nouveau client',
                        'dom_matched' => $matched,
                        'confidence' => $matched ? 1.0 : 0.0,
                        'checks' => 1,
                        'matched_signals' => $matched ? ['input_value'] : [],
                        'missing_signals' => $matched ? [] : ['input_value'],
                    ])), 200, ['Content-Type' => 'application/json']);
                }

                if ($method === 'DELETE' && str_starts_with($path, '/sessions/')) {
                    $this->closedIds[] = basename($path);

                    return new Response($streams->createStream('{"closed":true}'), 200, ['Content-Type' => 'application/json']);
                }

                return new Response($streams->createStream('{"error":"not found"}'), 404, ['Content-Type' => 'application/json']);
            }
        };

        $client = $this->service(DemoBrowserClient::class);
        $httpProp = new \ReflectionProperty(DemoBrowserClient::class, 'http');
        $origHttp = $httpProp->getValue($client);
        $httpProp->setValue($client, $fakeHttp);

        try {
        // 1. Pro learner starts ephemeral Mirror N2 sandbox.
        $started = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions",
            $this->proCompany->learner,
            [],
        );
        self::assertSame(201, $started['status'], json_encode($started));
        $sid = (string) $started['body']['data']['id'];
        self::assertSame(600, $started['body']['data']['max_duration_seconds']);
        self::assertGreaterThan(0, $started['body']['data']['remaining_seconds']);
        self::assertArrayNotHasKey('stream_token', $started['body']['data']);
        self::assertArrayNotHasKey('browser_session_id', $started['body']['data']);

        // 2. Owner learner can stream frame and send guarded click action.
        $frameResp = $this->request(
            'GET',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/frame",
            $this->proCompany->learner,
        );
        self::assertSame(200, $frameResp->getStatusCode());
        self::assertSame('image/jpeg', $frameResp->getHeaderLine('Content-Type'));
        self::assertSame('LIVE-N2-JPEG-BYTES', (string) $frameResp->getBody());

        $actResp = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/action",
            $this->proCompany->learner,
            ['action' => 'click', 'x' => 420, 'y' => 310],
        );
        self::assertSame(200, $actResp['status'], json_encode($actResp));
        self::assertTrue($actResp['body']['data']['ok']);

        // 3. Cross-user isolation (SAME workspace, DIFFERENT learner): MUST get 404 on frame, action, verify, delete!
        $otherUserFrame = $this->request(
            'GET',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/frame",
            $secondLearner,
        );
        self::assertSame(404, $otherUserFrame->getStatusCode());

        $otherUserAct = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/action",
            $secondLearner,
            ['action' => 'click', 'x' => 10, 'y' => 10],
        );
        self::assertSame(404, $otherUserAct['status']);

        // 4. Cross-tenant isolation (DIFFERENT workspace): MUST get 404!
        $crossTenant = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/verify",
            $this->otherCompany->learner,
            [],
        );
        self::assertSame(404, $crossTenant['status']);

        // 5. Hybrid DOM verifier: first check fails (dom_matched=false), second check succeeds & completes lesson!
        $verify1 = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/verify",
            $this->proCompany->learner,
            [],
        );
        self::assertSame(200, $verify1['status'], json_encode($verify1));
        self::assertFalse($verify1['body']['data']['verified']);
        self::assertFalse($verify1['body']['data']['completed']);

        $verify2 = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/verify",
            $this->proCompany->learner,
            [],
        );
        self::assertSame(200, $verify2['status'], json_encode($verify2));
        self::assertTrue($verify2['body']['data']['verified']);
        self::assertTrue($verify2['body']['data']['completed']);
        self::assertSame('dom', $verify2['body']['data']['verifier']);
        self::assertSame(1, $verify2['body']['data']['session']['billed_minutes']);
        self::assertContains('browser-sess-n2-1', $closedBrowserSessions);

        // Course completed & certificate unlocked!
        $certsResp = $this->api(
            'GET',
            "/api/workspaces/{$this->proCompany->id()}/certificates/mine",
            $this->proCompany->learner,
        );
        self::assertSame(200, $certsResp['status'], json_encode($certsResp));
        self::assertCount(1, $certsResp['body']['data'] ?? []);

        // 6. Hard 10-minute cap enforcement: start a second session, backdate `expires_at` in DB -> HTTP 410!
        $started2 = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions",
            $this->proCompany->learner,
            [],
        );
        self::assertSame(201, $started2['status']);
        $sid2 = (string) $started2['body']['data']['id'];

        $this->connection()->executeStatement(
            'UPDATE mirror_sandbox_session SET started_at = ?, expires_at = ? WHERE id = ?',
            [
                (new DateTimeImmutable('-25 minutes'))->format('Y-m-d H:i:s'),
                (new DateTimeImmutable('-15 minutes'))->format('Y-m-d H:i:s'),
                (new Id($sid2))->getValue()->getBytes(),
            ],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );

        $expiredAct = $this->api(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid2}/action",
            $this->proCompany->learner,
            ['action' => 'click', 'x' => 50, 'y' => 50],
        );
        self::assertSame(410, $expiredAct['status'], json_encode($expiredAct));
        self::assertSame('mirror_sandbox_expired', $expiredAct['body']['code'] ?? null);

        // Verify session marked expired & billed minutes strictly capped at 10 (never 25!).
        $this->em()->clear();
        $this->service(WorkspaceScope::class)->enter($this->proCompany->workspace, $this->proCompany->learner);
        $reloaded = $this->em()->find(MirrorSandboxSessionEntity::class, new Id($sid2));
        self::assertNotNull($reloaded);
        self::assertSame(MirrorSandboxSessionEntity::STATUS_EXPIRED, $reloaded->getStatus());
        self::assertSame(MirrorSandboxSessionEntity::MAX_BILLABLE_MINUTES, $reloaded->getBilledMinutes());
        } finally {
            $httpProp->setValue($client, $origHttp);
        }
    }

    public function testHybridFallbackRequiresRealStepInteractionAndPropagatesDemoBrowser410(): void
    {
        [$courseId, $lessonId] = $this->createPublishedSimulationCourse($this->proCompany, false);

        $return410 = false;
        $fakeHttp = new class ($return410) implements ClientInterface {
            public function __construct(public bool &$expired)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $method = $request->getMethod();
                $path = $request->getUri()->getPath();
                $streams = new StreamFactory();

                if ($method === 'POST' && $path === '/sessions') {
                    return new Response($streams->createStream((string) json_encode([
                        'session_id' => 'browser-sess-hybrid-1',
                        'stream_token' => 'tok-hybrid',
                        'viewport' => ['width' => 1280, 'height' => 720],
                        'max_duration_seconds' => 600,
                    ])), 201, ['Content-Type' => 'application/json']);
                }

                if ($this->expired && $method !== 'DELETE') {
                    return new Response($streams->createStream('{"error":"Session expirée"}'), 410, ['Content-Type' => 'application/json']);
                }

                if ($method === 'POST' && str_ends_with($path, '/action')) {
                    return new Response($streams->createStream('{"ok":true,"observation":{"url":"https://crm.example.com","title":"CRM"}}'), 200, ['Content-Type' => 'application/json']);
                }

                if ($method === 'POST' && str_ends_with($path, '/verify-step')) {
                    return new Response($streams->createStream((string) json_encode([
                        'ok' => true,
                        'url' => 'https://crm.example.com',
                        'title' => 'CRM',
                        'dom_matched' => false,
                        'confidence' => 0.0,
                        'checks' => 0,
                        'matched_signals' => [],
                        'missing_signals' => [],
                    ])), 200, ['Content-Type' => 'application/json']);
                }

                if ($method === 'DELETE') {
                    return new Response($streams->createStream('{"closed":true}'), 200, ['Content-Type' => 'application/json']);
                }

                return new Response($streams->createStream('{"error":"not found"}'), 404, ['Content-Type' => 'application/json']);
            }
        };

        $client = $this->service(DemoBrowserClient::class);
        $httpProp = new \ReflectionProperty(DemoBrowserClient::class, 'http');
        $origHttp = $httpProp->getValue($client);
        $httpProp->setValue($client, $fakeHttp);

        try {
            $started = $this->api(
                'POST',
                "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions",
                $this->proCompany->learner,
                [],
            );
            self::assertSame(201, $started['status']);
            $sid = (string) $started['body']['data']['id'];

            // 1. Verify at 0 interactions: hybrid fallback MUST refuse (`verified: false`)!
            $zeroAct = $this->api(
                'POST',
                "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/verify",
                $this->proCompany->learner,
                [],
            );
            self::assertSame(200, $zeroAct['status'], json_encode($zeroAct));
            self::assertFalse($zeroAct['body']['data']['verified']);
            self::assertFalse($zeroAct['body']['data']['completed']);

            // 2. Perform a real click action -> now hybrid verify succeeds!
            $click = $this->api(
                'POST',
                "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/action",
                $this->proCompany->learner,
                ['action' => 'click', 'x' => 200, 'y' => 150],
            );
            self::assertSame(200, $click['status']);
            self::assertSame(1, $click['body']['data']['step_actions_count']);

            $afterAct = $this->api(
                'POST',
                "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid}/verify",
                $this->proCompany->learner,
                [],
            );
            self::assertSame(200, $afterAct['status'], json_encode($afterAct));
            self::assertTrue($afterAct['body']['data']['verified']);
            self::assertTrue($afterAct['body']['data']['completed']);

            // 3. Propagate HTTP 410 from demo-browser -> HTTP 410 `mirror_sandbox_expired` (not 502!).
            $started2 = $this->api(
                'POST',
                "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions",
                $this->proCompany->learner,
                [],
            );
            self::assertSame(201, $started2['status']);
            $sid2 = (string) $started2['body']['data']['id'];

            $return410 = true;
            $frame410 = $this->api(
                'GET',
                "/api/workspaces/{$this->proCompany->id()}/catalogue/{$courseId}/lessons/{$lessonId}/mirror-n2/sessions/{$sid2}/frame",
                $this->proCompany->learner,
            );
            self::assertSame(410, $frame410['status'], json_encode($frame410));
            self::assertSame('mirror_sandbox_expired', $frame410['body']['code'] ?? null);
        } finally {
            $httpProp->setValue($client, $origHttp);
        }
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

        $plan = new PlanEntity(
            new Title('Plan ' . $tier),
            new Price(10000),
            BillingCycle::MONTHLY,
        );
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

        // Seed unified credit balance so Pro workspace can run Mirror N2 sessions.
        if ($tier === PlanEntitlements::TIER_PRO) {
            $this->service(Credits::class)->grant($ws, 1000.0, 'topup', 'mirror-n2-test');
            $this->em()->flush();
        }
    }

    /** @return array{0:string,1:string} */
    private function createPublishedSimulationCourse(Company $company, bool $typingStep = true): array
    {
        $scope = $this->service(WorkspaceScope::class);
        $ws = $this->em()->find(WorkspaceEntity::class, $company->workspace->getId());
        $creator = $this->em()->find(UserEntity::class, $company->creator->getId());
        self::assertNotNull($ws);
        self::assertNotNull($creator);
        $scope->enter($ws, $creator);

        $request = new TrainingRequestEntity(
            $ws,
            $creator,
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
                $typingStep
                    ? ['action' => 'type', 'cible' => 'Nom du client', 'valeur' => 'Acme Corp', 'avant' => '', 'attendu' => 'Nom saisi']
                    : ['action' => 'left_click', 'cible' => 'Bouton Nouveau client', 'valeur' => '', 'avant' => '', 'attendu' => 'Formulaire ouvert'],
            ],
        ]);
        $this->em()->flush();

        $scenarioSteps = $request->getCurrentScenario()?->getScenario()['etapes'] ?? [];
        $captured = MediaAssets::captured(
            [
                $typingStep
                    ? ['step' => 1, 'avant' => 'avant_1.jpg', 'action' => 'type', 'expected_input' => 'Acme Corp']
                    : ['step' => 1, 'avant' => 'avant_1.jpg', 'action' => 'left_click', 'point' => [0.25, 0.5]],
            ],
            ['avant_1.jpg'],
            is_array($scenarioSteps) ? $scenarioSteps : [],
        );

        $asset = new MediaAssetEntity(
            null,
            512,
            str_repeat('e', 64),
            2000,
            [['step' => 1, 'start_ms' => 0, 'end_ms' => 2000]],
            $request,
        );
        $asset->uploaded();
        $asset->ready([], '', 2000);
        $asset->captured($captured);
        $this->em()->persist($asset);
        $this->em()->flush();

        $this->connection()->executeStatement(
            'UPDATE training_request SET status = ? WHERE id = ?',
            [TrainingRequestStatus::COMPLETED->value, $request->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($request);

        $this->service(SimulationBuilder::class)->buildForAsset($asset);
        $this->em()->flush();

        $created = $this->api('POST', "/api/workspaces/{$company->id()}/courses", $company->creator, ['title' => 'Cours Mirror N2']);
        self::assertSame(201, $created['status']);
        $courseId = (string) $created['body']['data']['id'];
        $sectionId = (string) $created['body']['data']['sections'][0]['id'];

        $added = $this->api(
            'POST',
            "/api/workspaces/{$company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons",
            $company->creator,
            [
                'type' => LessonEntity::SIMULATION,
                'title' => 'Atelier live CRM',
                'request_id' => (string) $request->getId(),
                'pass_percent' => 80,
            ],
        );
        self::assertSame(201, $added['status']);
        $lessonId = (string) $added['body']['data']['sections'][0]['lessons'][0]['id'];

        $pub = $this->api('PATCH', "/api/workspaces/{$company->id()}/courses/{$courseId}", $company->creator, ['status' => 'published']);
        self::assertSame(200, $pub['status']);

        return [$courseId, $lessonId];
    }
}
