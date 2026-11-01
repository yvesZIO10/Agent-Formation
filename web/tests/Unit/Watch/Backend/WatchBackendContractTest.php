<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Backend;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Watch\AuthorizesWatchResources;
use Presentation\RequestHandlers\Api\Watch\PaginatesWatchLists;
use Presentation\Resources\Api\WatchResource;
use Presentation\Resources\Api\WatchSignalResource;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Support\Fixtures;
use Watch\Application\CommandHandlers\RunWatchCommandHandler;
use Watch\Application\Commands\RunWatchCommand;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Application\Services\WatchOperationalState;
use Watch\Application\Services\WatchRunAdmissionResult;
use Watch\Application\Services\WatchRunAdmissionServiceInterface;
use Watch\Application\Services\WatchRunDispatcher;
use Watch\Application\Services\WatchRunDispatcherInterface;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Domain\ValueObjects\WatchStatus;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchBackendContractTest extends TestCase
{
    public function testFeatureGateIsDisabledByDefault(): void
    {
        $this->expectException(HttpException::class);
        try {
            (new WatchFeatureGate())->assertEnabled();
        } catch (HttpException $error) {
            self::assertSame(StatusCode::NOT_FOUND, $error->statusCode);
            self::assertSame('watch_feature_disabled', $error->errorCode);
            throw $error;
        }
    }

    public function testWatchResourceKeepsFunctionalStatusAndTechnicalHealthSeparate(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché public'),
        );
        $watch->pause()->recordFailure('provider_down', 'Indisponible');
        $payload = (new WatchResource($watch))->jsonSerialize();

        self::assertSame(WatchStatus::PAUSED->value, $payload['status']);
        self::assertSame(WatchHealth::DEGRADED->value, $payload['health']);
        self::assertSame(WatchOperationalState::PAUSED, $payload['operational_status']);
        self::assertFalse($payload['overdue']);
        self::assertSame('provider_down', $payload['last_error']['code']);
    }

    public function testOperationalStateDetectsOverdueWatchesWithAFiveMinuteGracePeriod(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $now = new DateTimeImmutable('2026-07-23T12:00:00Z');
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché public'),
        );

        $watch->reschedule($now->modify('-5 minutes'));
        self::assertSame(WatchOperationalState::HEALTHY, WatchOperationalState::for($watch, $now)->status);

        $watch->reschedule($now->modify('-5 minutes -1 second'));
        $overdue = WatchOperationalState::for($watch, $now);
        self::assertSame(WatchOperationalState::OVERDUE, $overdue->status);
        self::assertTrue($overdue->overdue);

        $watch->recordFailure('provider_down', 'Indisponible', $now)->reschedule($now->modify('-10 minutes'));
        $degraded = WatchOperationalState::for($watch, $now);
        self::assertSame(WatchOperationalState::DEGRADED, $degraded->status);
        self::assertTrue($degraded->overdue);

        $watch
            ->recordFailure('provider_down', 'Indisponible', $now)
            ->recordFailure('provider_down', 'Indisponible', $now)
            ->reschedule($now->modify('-10 minutes'));
        $error = WatchOperationalState::for($watch, $now);
        self::assertSame(WatchOperationalState::ERROR, $error->status);
        self::assertTrue($error->overdue);

        $watch->pause();
        self::assertSame(WatchOperationalState::PAUSED, WatchOperationalState::for($watch, $now)->status);
        self::assertFalse(WatchOperationalState::for($watch, $now)->overdue);

        $watch->archive();
        self::assertSame(WatchOperationalState::ARCHIVED, WatchOperationalState::for($watch, $now)->status);
    }

    /**
     * A JSON payload decodes nested objects to stdClass. `(array) $parsedBody`
     * only casts the top level, so `config` was silently replaced by an empty
     * array: primary URLs typed by the user vanished without any error.
     */
    public function testNestedJsonObjectsSurviveBodyNormalisation(): void
    {
        $handler = new class {
            use PaginatesWatchLists;

            /** @return array<string,mixed> */
            public function read(ServerRequestInterface $request): array
            {
                return $this->jsonBody($request);
            }
        };

        $payload = json_decode(
            '{"name":"Veille","urls":["https://a.test"],'
            . '"config":{"primary_urls":["https://a.test"],"nested":{"deep":true}}}',
        );
        $body = $handler->read((new ServerRequest())->withParsedBody($payload));

        self::assertSame(['primary_urls' => ['https://a.test'], 'nested' => ['deep' => true]], $body['config']);
        self::assertSame(['https://a.test'], $body['urls']);
        self::assertSame([], $handler->read(new ServerRequest()));
    }

    /**
     * MySQL reserved words must stay quoted in the mapping. `usage` was not,
     * so every watch_run INSERT failed on MariaDB while SQLite, used by this
     * suite, accepted it and hid the defect.
     */
    public function testEveryReservedColumnNameStaysQuotedInTheMapping(): void
    {
        // Reserved in MySQL 8 / MariaDB and plausible as a domain field name.
        $reserved = [
            'usage', 'order', 'group', 'range', 'rank', 'system', 'read',
            'status' => null, 'interval', 'match', 'option', 'key', 'lead',
            'signal', 'condition', 'partition', 'window', 'current_role',
        ];
        $reserved = array_values(array_filter(
            $reserved,
            static fn(mixed $value): bool => is_string($value),
        ));

        $offenders = [];
        foreach (glob(dirname(__DIR__, 4) . '/src/Watch/Domain/Entities/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all(
                '/#\[ORM\\\\Column\((?P<args>[^\]]*)\)\]\s*(?:\/\*\*.*?\*\/\s*)?'
                . 'private\s+\??[\w\\\\|]+\s+\$(?P<property>\w+)/s',
                $source,
                $matches,
                PREG_SET_ORDER,
            );
            foreach ($matches as $match) {
                $column = preg_match('/name:\s*\'([^\']+)\'/', $match['args'], $named) === 1
                    ? $named[1]
                    : $this->snakeCase($match['property']);
                if (!in_array(strtolower(trim($column, '`')), $reserved, true)) {
                    continue;
                }
                if (!str_starts_with($column, '`')) {
                    $offenders[] = basename($file) . '::$' . $match['property'] . ' -> ' . $column;
                }
            }
        }

        self::assertSame([], $offenders, 'Reserved SQL identifiers must be quoted in the Doctrine mapping.');
    }

    private function snakeCase(string $property): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $property));
    }

    public function testSignalKeepsProvenanceAndPublicationDateForTheReader(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché public'),
        );
        $run = new WatchRunEntity($watch, 'provenance');
        $published = new DateTimeImmutable('2026-07-25T02:00:00Z');

        $signal = new WatchSignalEntity(
            $watch,
            $run,
            'Une décision réglementaire entre en vigueur.',
            new WatchSignalAssessment(
                WatchSignalSeverity::HIGH,
                0.92,
                0.80,
                2,
                WatchSourceAuthority::PRIMARY,
            ),
            new WatchSignalEvidence(
                hash('sha256', 'provenance'),
                ['evidence/one'],
                // Duplicates, blanks and casing come from real provider payloads.
                ['LeMonde.fr', 'lemonde.fr', ' ', 'cnil.fr'],
                $published,
            ),
            WatchSignalDisposition::DIGEST,
        );

        self::assertSame(['lemonde.fr', 'cnil.fr'], $signal->getSourceDomains());
        self::assertEquals($published, $signal->getPublishedAt());

        $payload = (new WatchSignalResource($signal))->jsonSerialize();
        self::assertSame(['lemonde.fr', 'cnil.fr'], $payload['source_domains']);
        self::assertNotNull($payload['published_at']);

        // Signals predating the migration must degrade cleanly, never crash.
        $legacy = new WatchSignalEntity(
            $watch,
            $run,
            'Signal historique.',
            new WatchSignalAssessment(WatchSignalSeverity::INFO, 0.9, 0.9, 1),
            new WatchSignalEvidence(hash('sha256', 'legacy'), ['evidence/two']),
        );
        self::assertSame([], $legacy->getSourceDomains());
        self::assertNull($legacy->getPublishedAt());
    }

    public function testRunCarriesTheBriefingLeadParagraph(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché public'),
        );
        $run = new WatchRunEntity($watch, 'summary');

        self::assertNull($run->getSummary());
        $run->summarize('  L’AI Act entre en application sur le volet biométrie.  ');
        self::assertSame('L’AI Act entre en application sur le volet biométrie.', $run->getSummary());
        $run->summarize('   ');
        self::assertNull($run->getSummary());
    }

    public function testShorteningTheFrequencyPullsTheNextRunForward(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché public'),
        );

        $watch->reschedule(new DateTimeImmutable('+1 day'));
        $before = $watch->getNextRunAt();

        $watch->reconfigure(frequencyMinutes: 60);
        $after = $watch->getNextRunAt();

        self::assertNotNull($after);
        self::assertLessThan($before, $after, 'An hourly watch must not keep a daily due date.');
        self::assertLessThanOrEqual(
            (new DateTimeImmutable('+61 minutes'))->getTimestamp(),
            $after->getTimestamp(),
        );

        // Lengthening the cadence must not drag an imminent run further away.
        $watch->reschedule(new DateTimeImmutable('+5 minutes'));
        $imminent = $watch->getNextRunAt();
        $watch->reconfigure(frequencyMinutes: 10080);
        self::assertEquals($imminent, $watch->getNextRunAt());
    }

    public function testOperationalStateTreatsAnActiveWatchWithoutAnExecutionDateAsOverdue(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché public'),
        );
        $property = new \ReflectionProperty($watch, 'nextRunAt');
        $property->setValue($watch, null);

        $state = WatchOperationalState::for($watch, new DateTimeImmutable('2026-07-23T12:00:00Z'));

        self::assertSame(WatchOperationalState::OVERDUE, $state->status);
        self::assertTrue($state->overdue);
    }

    public function testManualRunIsPersistedBeforeWorkflowLaunch(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableWatch($workspace);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'URL', WatchMode::URL);
        $events = [];
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::once())->method('add')->willReturnCallback(
            function (WatchRunEntity $run) use (&$events, $runs): WatchRunRepositoryInterface {
                $events[] = 'add:' . $run->getTrigger();
                return $runs;
            }
        );
        $runs->expects(self::exactly(3))->method('flush')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'flush';
        });
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->expects(self::once())->method('start')->willReturnCallback(
            static function () use (&$events): string {
                $events[] = 'launch';
                return 'workflow';
            }
        );
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('admit')->willReturnCallback(
            function (
                WatchEntity $admittedWatch,
                string $key,
                string $trigger,
                string $workflowId,
            ) use ($runs): WatchRunAdmissionResult {
                $run = new WatchRunEntity($admittedWatch, $key, $trigger, $workflowId);
                $runs->add($run)->flush();
                return new WatchRunAdmissionResult(
                    WatchRunAdmissionResult::CREATED,
                    $run,
                    WatchRunAdmissionResult::LAUNCH,
                );
            },
        );

        $run = (new RunWatchCommandHandler(
            $admission,
            new WatchRunDispatcher($runs, $launcher),
            new WatchFeatureGate(true),
        ))->handle(new RunWatchCommand($watch));

        self::assertSame(['add:manual', 'flush', 'flush', 'launch', 'flush'], $events);
        self::assertSame('manual', $run->getTrigger());
        self::assertStringStartsWith('watch-run-', (string) $run->getWorkflowId());
    }

    public function testManualLaunchFailureBecomesRetryableFailedRunWithoutPausingWatch(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableWatch($workspace);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'URL', WatchMode::URL);
        $captured = null;
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('add')->willReturnCallback(
            function (WatchRunEntity $run) use (&$captured, $runs): WatchRunRepositoryInterface {
                $captured = $run;
                return $runs;
            }
        );
        $runs->expects(self::exactly(3))->method('flush');
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('start')->willThrowException(new \RuntimeException('Temporal unavailable'));
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('admit')->willReturnCallback(
            function (
                WatchEntity $admittedWatch,
                string $key,
                string $trigger,
                string $workflowId,
            ) use ($runs): WatchRunAdmissionResult {
                $run = new WatchRunEntity($admittedWatch, $key, $trigger, $workflowId);
                $runs->add($run)->flush();
                return new WatchRunAdmissionResult(
                    WatchRunAdmissionResult::CREATED,
                    $run,
                    WatchRunAdmissionResult::LAUNCH,
                );
            },
        );

        try {
            (new RunWatchCommandHandler(
                $admission,
                new WatchRunDispatcher($runs, $launcher),
                new WatchFeatureGate(true),
            ))->handle(new RunWatchCommand($watch));
            self::fail('The launch error must be propagated to the API layer.');
        } catch (\RuntimeException $error) {
            self::assertSame('Watch workflow launch is pending recovery.', $error->getMessage());
        }

        self::assertInstanceOf(WatchRunEntity::class, $captured);
        self::assertSame(WatchRunStatus::LAUNCHING, $captured->getStatus());
        self::assertTrue($captured->getErrors()[0]['retryable']);
        self::assertSame(WatchStatus::ACTIVE, $watch->getStatus());
        self::assertSame(WatchHealth::DEGRADED, $watch->getHealth());
    }

    public function testManualIdempotencyKeyCreatesAndLaunchesExactlyOneRun(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableWatch($workspace);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'URL', WatchMode::URL);
        $run = null;
        $admittedKeys = [];
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->expects(self::exactly(2))->method('admit')->willReturnCallback(
            static function (
                WatchEntity $admittedWatch,
                string $key,
                string $trigger,
                string $workflowId,
            ) use (
                &$run,
                &$admittedKeys,
            ): WatchRunAdmissionResult {
                $admittedKeys[] = $key;
                if ($run !== null) {
                    return new WatchRunAdmissionResult(WatchRunAdmissionResult::EXISTING, $run);
                }
                $run = new WatchRunEntity($admittedWatch, $key, $trigger, $workflowId);
                return new WatchRunAdmissionResult(
                    WatchRunAdmissionResult::CREATED,
                    $run,
                    WatchRunAdmissionResult::LAUNCH,
                );
            },
        );
        $dispatcher = $this->createMock(WatchRunDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('launch')->willReturn(true);
        $handler = new RunWatchCommandHandler(
            $admission,
            $dispatcher,
            new WatchFeatureGate(true),
        );
        $command = new RunWatchCommand($watch, idempotencyKey: 'client-request-42');

        $first = $handler->handle($command);
        $second = $handler->handle($command);

        self::assertSame($first, $second);
        self::assertCount(2, $admittedKeys);
        self::assertSame($admittedKeys[0], $admittedKeys[1]);
        self::assertStringContainsString(hash('sha256', 'client-request-42'), $admittedKeys[0]);
    }

    public function testDirectCommandCannotBypassTheWorkspaceEntitlement(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Disabled watch',
            $user,
        );
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Disabled',
            WatchMode::URL,
        );
        $admission = $this->createMock(
            WatchRunAdmissionServiceInterface::class,
        );
        $admission->expects(self::never())->method('admit');
        $dispatcher = $this->createMock(
            WatchRunDispatcherInterface::class,
        );
        $dispatcher->expects(self::never())->method('launch');

        try {
            (new RunWatchCommandHandler(
                $admission,
                $dispatcher,
                new WatchFeatureGate(true),
            ))->handle(new RunWatchCommand($watch));
            self::fail('The direct command must not bypass the plan gate.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::NOT_FOUND, $error->statusCode);
            self::assertSame('watch_feature_disabled', $error->errorCode);
        }
    }

    public function testCrossWorkspaceWatchLookupReturnsNotFound(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$outsider, $otherWorkspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $owner);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $owner,
            'Marché',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'marché'),
        );
        $repository = $this->createMock(WatchRepositoryInterface::class);
        $repository->method('find')->willReturn($watch);
        $request = (new ServerRequest())
            ->withAttribute('watch_id', (string) $watch->getId())
            ->withAttribute(WorkspaceEntity::class, $otherWorkspace)
            ->withAttribute(\User\Domain\Entities\UserEntity::class, $outsider);

        $this->expectException(NotFoundException::class);
        (new WatchAuthorizationProbe())->watch($request, $repository);
    }

    private function enableWatch(WorkspaceEntity $workspace): void
    {
        $plan = new PlanEntity(
            new Title('Watch backend test'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'watch' => ['is_enabled' => true],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot(),
        ));
    }

    public function testOpenApiContainsEveryPublicWatchOperation(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/docs/openapi.json');
        $document = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        $expected = [
            '/watches' => ['get'],
            '/work-folders/{folder_id}/watches' => ['get', 'post'],
            '/watches/{watch_id}' => ['get', 'patch', 'delete'],
            '/watches/{watch_id}/run' => ['post'],
            '/watches/{watch_id}/runs' => ['get'],
            '/watch-runs/{run_id}' => ['get'],
            '/watches/{watch_id}/signals' => ['get'],
            '/watch-signals/{signal_id}/review' => ['post'],
            '/watches/{watch_id}/alerts' => ['get'],
            '/watch-alerts/{alert_id}/acknowledge' => ['post'],
            '/watch-alerts/{alert_id}/feedback' => ['post'],
            '/watches/{watch_id}/digests' => ['get'],
        ];
        foreach ($expected as $path => $methods) {
            foreach ($methods as $method) {
                self::assertArrayHasKey($method, $document['paths'][$path], $method . ' ' . $path);
            }
        }
    }
}

final class WatchAuthorizationProbe
{
    use AuthorizesWatchResources;

    public function watch(ServerRequestInterface $request, WatchRepositoryInterface $repository): WatchEntity
    {
        return $this->findWatch($request, $repository, Permission::WORK_FOLDER_READ);
    }
}
