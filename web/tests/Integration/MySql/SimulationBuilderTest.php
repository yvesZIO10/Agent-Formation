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
use Doctrine\DBAL\ParameterType;
use Learning\Application\SimulationBuilder;

/**
 * Lot 13, PR 13.1: DemoBox Mirror N1 `guide.json` enrichment (`hotspot_rect`, `norm_rect`,
 * redacted `expected_input`, `before_image_key` under `media/{wsId}/...`), legacy backward
 * compatibility, Cloud Capture guide persistence, and Lot 8 chapter replay auto-regeneration.
 */
final class SimulationBuilderTest extends PaystackTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company('mirror-builder-co');
    }

    public function testBuildsManifestFromEnrichedWorkstationAssetAndRedactsSensitiveInput(): void
    {
        $request = new TrainingRequestEntity(
            $this->company->workspace,
            $this->company->creator,
            'Créer un client dans OpenAI CRM',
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
                ['action' => 'left_click', 'cible' => 'Bouton Nouveau client OpenAI', 'valeur' => '', 'avant' => '', 'attendu' => 'Formulaire ouvert'],
                ['action' => 'type', 'cible' => 'Champ mot de passe', 'valeur' => 'TopSecret!', 'avant' => '', 'attendu' => 'Mot de passe saisi'],
                ['action' => 'type', 'cible' => 'Nom du client', 'valeur' => 'Acme Corp', 'avant' => '', 'attendu' => 'Nom saisi'],
            ],
        ]);
        $this->em()->flush();

        // Ingest enriched Rust agent captures via MediaAssets::captured() WITH scenario context
        // so sensitive `expected_input` is redacted BEFORE persisting into `media_asset.steps`.
        $scenarioSteps = $request->getCurrentScenario()?->getScenario()['etapes'] ?? [];
        $captured = MediaAssets::captured(
            [
                [
                    'step' => 1,
                    'point' => [0.25, 0.5],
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
        $asset->captured($captured);
        $this->em()->persist($asset);

        $builder = $this->service(SimulationBuilder::class);
        $manifest = $builder->buildForAsset($asset);
        $this->em()->flush();

        self::assertSame(1, $manifest['version']);
        self::assertSame('workstation', $manifest['source']);
        self::assertSame(3, $manifest['step_count']);
        self::assertSame(['width' => 1920, 'height' => 1080], $manifest['viewport']);

        // Step 1: bounded hotspot + normalized rect + media/{wsId}/... key + ProviderNames::hide()
        $s1 = $manifest['steps'][0];
        self::assertStringNotContainsString('OpenAI', (string) $s1['instruction']);
        self::assertStringStartsWith("media/{$this->company->id()}/", (string) $s1['before_image_key']);
        self::assertStringEndsWith('/hls/avant_1.jpg', (string) $s1['before_image_key']);
        self::assertSame(440, $s1['hotspot_rect']['x']);
        self::assertGreaterThan(0.0, $s1['norm_rect']['cx']);
        self::assertLessThanOrEqual(1.0, $s1['norm_rect']['cx']);
        self::assertTrue($s1['interactive']);

        // Step 2: sensitive password field MUST be redacted even if raw expected_input was sent.
        $s2 = $manifest['steps'][1];
        self::assertNull($s2['expected_input']);

        // Step 3: normal input preserved.
        $s3 = $manifest['steps'][2];
        self::assertSame('Acme Corp', $s3['expected_input']);
        self::assertTrue($s3['interactive']);

        // Persisted cleanly on MediaAssetEntity, AND sensitive input was NEVER persisted in `media_asset.steps`!
        $this->em()->clear();
        $reloaded = $this->em()->find(MediaAssetEntity::class, $asset->getId()->getValue());
        self::assertInstanceOf(MediaAssetEntity::class, $reloaded);
        self::assertSame(3, $reloaded->getSimulationManifest()['step_count'] ?? null);
        self::assertArrayNotHasKey('expected_input', $reloaded->getSteps()['2'] ?? []);
        self::assertSame('Acme Corp', $reloaded->getSteps()['3']['expected_input'] ?? null);
    }

    public function testBackwardCompatibilityWithLegacyGuideWithoutHotspotRect(): void
    {
        $request = new TrainingRequestEntity(
            $this->company->workspace,
            $this->company->creator,
            'Ancien tuto',
            TrainingSoftware::WORD,
        );
        $this->em()->persist($request);

        $asset = new MediaAssetEntity(
            null,
            2048,
            str_repeat('b', 64),
            3000,
            [['step' => 1, 'start_ms' => 0, 'end_ms' => 3000]],
            $request,
        );
        // Legacy format: only `point`, no `hotspot_rect`, no `before`, but `$output['guide']['1']` exists!
        $asset->captured(['1' => ['point' => [0.5, 0.25], 'change' => 0.12]]);
        $asset->uploaded();
        $asset->ready(['hls' => 'master.m3u8', 'guide' => ['1' => 'frame_1.jpg']], 'enc-legacy', 3000);
        $this->em()->persist($asset);

        $manifest = $this->service(SimulationBuilder::class)->buildForAsset($asset);
        self::assertSame(1, $manifest['step_count']);
        self::assertSame(1, $manifest['interactive_count']);
        $step = $manifest['steps'][0];
        self::assertStringEndsWith('/hls/frame_1.jpg', (string) $step['before_image_key']);
        self::assertNotNull($step['hotspot_rect']);
        self::assertNotNull($step['norm_rect']);
        self::assertEqualsWithDelta(0.5, $step['norm_rect']['cx'], 0.01);
        self::assertEqualsWithDelta(0.25, $step['norm_rect']['cy'], 0.01);
    }

    public function testCloudGuideUploadsBeforeScreenshotsUnderRgpdMediaPrefixAndStripsBase64(): void
    {
        $storedObjects = [];
        $fakeStore = new class ($storedObjects) extends MediaStore {
            /** @param array<string,array{bytes:string,type:string}> $stored */
            public function __construct(public array &$stored)
            {
                parent::__construct('http://storage:8333', 'http://localhost:8333', 'test-bucket', 'ak', 'sk');
            }

            public function put(string $key, string $bytes, string $type): void
            {
                $this->stored[$key] = ['bytes' => $bytes, 'type' => $type];
            }
        };

        $builder = new SimulationBuilder($fakeStore);
        $wsId = $this->company->id();
        $runPrefix = "media/{$wsId}/cloud-captures/run-test-1";

        $manifest = $builder->buildFromCloudGuide(
            $this->company->workspace,
            [
                'viewport' => ['width' => 1280, 'height' => 720],
                'steps' => [
                    [
                        'action' => 'click',
                        'selector' => '[data-testid="save"]',
                        'label' => 'Enregistrer',
                        'hotspot_rect' => ['x' => 1240, 'y' => 700, 'w' => 100, 'h' => 60, 'cx' => 1290, 'cy' => 730],
                        'before_screenshot_base64' => base64_encode('fake-jpeg-bytes'),
                    ],
                    [
                        'action' => 'fill',
                        'selector' => 'input[type="password"]',
                        'label' => 'Mot de passe',
                        'expected_input' => 'ShouldBeRedacted',
                    ],
                ],
            ],
            $runPrefix,
        );

        self::assertSame('cloud', $manifest['source']);
        self::assertSame(2, $manifest['step_count']);
        $s1 = $manifest['steps'][0];
        self::assertSame("{$runPrefix}/step_1_before.jpg", $s1['before_image_key']);
        self::assertArrayHasKey("{$runPrefix}/step_1_before.jpg", $storedObjects);
        self::assertArrayNotHasKey('before_screenshot_base64', $s1);
        // Strictly clamped inside 1280×720.
        self::assertLessThanOrEqual(1280, $s1['hotspot_rect']['x'] + $s1['hotspot_rect']['w']);
        self::assertLessThanOrEqual(720, $s1['hotspot_rect']['y'] + $s1['hotspot_rect']['h']);
        // Password redacted.
        self::assertNull($manifest['steps'][1]['expected_input']);
    }

    public function testLot8ReplayValidationCopiesUnchangedStepCapturesAndRegeneratesManifest(): void
    {
        $request = new TrainingRequestEntity(
            $this->company->workspace,
            $this->company->creator,
            'Procédure ERP v2',
            TrainingSoftware::WEB,
            'https://erp.example.com',
        );
        $this->em()->persist($request);

        $base = new MediaAssetEntity(
            null,
            1024,
            str_repeat('c', 64),
            4000,
            [
                ['step' => 1, 'start_ms' => 0, 'end_ms' => 2000],
                ['step' => 2, 'start_ms' => 2000, 'end_ms' => 4000],
            ],
            $request,
        );
        $base->captured([
            '1' => ['point' => [0.2, 0.2], 'before' => 'avant_1.jpg'],
            '2' => ['point' => [0.4, 0.4], 'before' => 'avant_2.jpg'],
        ]);
        $base->uploaded();
        $base->ready(['hls' => 'master.m3u8'], 'enc-key-base', 4000);
        $this->em()->persist($base);

        // Partial replay: step 1 unchanged (copied metadata from base), step 2 re-recorded on candidate.
        $candidate = new MediaAssetEntity(
            null,
            1024,
            str_repeat('d', 64),
            4000,
            [
                ['step' => 1, 'start_ms' => 0, 'end_ms' => 2000],
                ['step' => 2, 'start_ms' => 2000, 'end_ms' => 4000],
            ],
            $request,
        );
        $candidate->captured([
            '1' => ['point' => [0.2, 0.2], 'before' => 'avant_1.jpg'],
            '2' => [
                'viewport' => [1280, 720],
                'hotspot_rect' => ['x' => 500, 'y' => 300, 'w' => 90, 'h' => 44, 'cx' => 545, 'cy' => 322],
                'before' => 'avant_2.jpg',
            ],
        ]);
        $candidate->uploaded();
        $candidate->ready(['hls' => 'master.m3u8'], 'enc-key-cand', 4000);
        $candidate->markPendingValidation();
        $this->em()->persist($candidate);

        $replay = new TutorialReplayEntity(
            $request,
            $base,
            $this->company->creator,
            '2.0',
            TutorialReplayEntity::STATUS_READY_FOR_VALIDATION,
            [2],
        );
        $replay->attachCandidate($candidate);
        $replay->markReadyForValidation();
        $this->em()->persist($replay);
        $this->em()->flush();

        // In-memory MediaStore seeded with step 1 on `$base` and step 2 on `$candidate` only.
        $bucket = [
            $base->prefix() . 'hls/avant_1.jpg' => 'jpeg-step-1-from-base',
            $candidate->prefix() . 'hls/avant_2.jpg' => 'jpeg-step-2-from-candidate',
        ];
        $memStore = new class ($bucket) extends MediaStore {
            /** @param array<string,string> $objects */
            public function __construct(public array &$objects)
            {
                parent::__construct('http://storage:8333', 'http://localhost:8333', 'test-bucket', 'ak', 'sk');
            }

            public function size(string $key): ?int
            {
                return isset($this->objects[$key]) ? strlen($this->objects[$key]) : null;
            }

            public function read(string $key): string
            {
                return $this->objects[$key];
            }

            public function put(string $key, string $bytes, string $type): void
            {
                $this->objects[$key] = $bytes;
            }
        };

        $replays = new TutorialReplays(
            $this->em(),
            $this->service(MediaAssets::class),
            $this->service(\Agent\Application\MediaPlayback::class),
            $memStore,
            $this->service(\Shared\Infrastructure\Notifications\Notifications::class),
            $this->service(\Shared\Infrastructure\Audit\SecurityAuditTrail::class),
            new SimulationBuilder($memStore),
        );

        self::assertNull($candidate->getSimulationManifest());
        $replays->validate($replay, $this->company->creator, false);

        $manifest = $candidate->getSimulationManifest();
        self::assertIsArray($manifest);
        self::assertSame(2, $manifest['step_count']);
        $key1 = (string) $manifest['steps'][0]['before_image_key'];
        $key2 = (string) $manifest['steps'][1]['before_image_key'];
        // Both step 1 (copied from base!) and step 2 (re-recorded!) MUST exist in storage under `$candidate`!
        self::assertArrayHasKey($key1, $bucket);
        self::assertSame('jpeg-step-1-from-base', $bucket[$key1]);
        self::assertArrayHasKey($key2, $bucket);
        self::assertSame('jpeg-step-2-from-candidate', $bucket[$key2]);
        self::assertSame(500, $manifest['steps'][1]['hotspot_rect']['x']);
    }
}
