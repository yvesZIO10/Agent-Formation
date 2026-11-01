<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Backend;

use Access\Infrastructure\AccessQueryScope;
use Affiliate\Domain\Entities\AffiliateEntity;
use Application;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\RequestHandlers\Api\Watch\ListWatchesRequestHandler;
use Presentation\Services\WatchAccessScope;
use Presentation\Services\WatchListQueryService;
use Presentation\Services\WatchListRequestParser;
use Presentation\Services\WatchOverviewAction;
use Presentation\Services\WatchOverviewResponseFactory;
use Presentation\Validation\ValidationException;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionMethod;
use ReflectionProperty;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchReadStateEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchReadStateRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchSignalRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchSourceRepository;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceKind;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchOverviewApiTest extends TestCase
{
    private EntityManagerInterface $em;

    /** @var array<string,?string> */
    private array $previousEnvironment = [];

    private UserEntity $user;
    private WorkspaceEntity $workspace;
    private ListWatchesRequestHandler $shadowHandler;
    private ListWatchesRequestHandler $enforcedHandler;
    private DateTimeImmutable $alertBoundary;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['DB_DRIVER', 'SQLITE_PATH', 'ACCESS_POLICY_MODE'] as $key) {
            $this->previousEnvironment[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';
        $_ENV['ACCESS_POLICY_MODE'] = 'shadow';

        $container = new Container();
        $application = new Application($container, true);
        (new DoctrineBootstrapper(
            $application,
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 4) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();
        $application->set(WorkFolderAccessControl::class, new WorkFolderAccessControl());
        $this->em = $container->get(EntityManagerInterface::class);
        $this->createSchema();
        $this->seedOverview();

        $feature = new WatchFeatureGate(true);
        $this->shadowHandler = new ListWatchesRequestHandler(
            $feature,
            $this->overviewAction(null, false),
        );
        $this->enforcedHandler = new ListWatchesRequestHandler(
            $feature,
            $this->overviewAction(
                new AccessQueryScope($this->em->getConnection()),
                true,
            ),
        );
    }

    private function overviewAction(
        ?AccessQueryScope $accessScope,
        bool $enforce,
    ): WatchOverviewAction {
        return new WatchOverviewAction(
            new WatchListRequestParser(),
            new WatchAccessScope($accessScope, $enforce),
            new WatchListQueryService($this->em),
            new WatchOverviewResponseFactory(),
        );
    }

    protected function tearDown(): void
    {
        $this->em->close();
        foreach ($this->previousEnvironment as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function testOverviewAppliesIsolationFiltersPaginationSortingAndMetrics(): void
    {
        $pageOne = $this->get($this->shadowHandler, [
            'state' => 'attention',
            'limit' => 2,
        ]);

        self::assertSame(3, $pageOne['meta']['total']);
        self::assertTrue($pageOne['meta']['has_more']);
        // Gravity mirrors the operational precedence error > degraded > overdue
        // so the badge shown on a row always matches its sort bucket.
        self::assertSame(
            ['Erreur critique', 'Dégradée'],
            array_column($pageOne['data'], 'name'),
        );
        self::assertSame(
            ['error', 'degraded'],
            array_column($pageOne['data'], 'operational_status'),
        );
        self::assertSame([
            'active' => 7,
            'attention' => 3,
            'overdue' => 1,
            'archived' => 1,
            'recent_alerts' => 3,
            'recent_alert_window_hours' => 24,
            'covered_folders' => 2,
        ], $pageOne['meta']['summary']);

        $pageTwo = $this->get($this->shadowHandler, [
            'state' => 'attention',
            'limit' => 2,
            'page' => 2,
        ]);
        self::assertFalse($pageTwo['meta']['has_more']);
        self::assertSame(['Échéance marché'], array_column($pageTwo['data'], 'name'));

        self::assertSame(7, $this->get($this->shadowHandler, ['state' => 'active'])['meta']['total']);
        self::assertSame(1, $this->get($this->shadowHandler, ['state' => 'paused'])['meta']['total']);
        self::assertSame(1, $this->get($this->shadowHandler, ['state' => 'error'])['meta']['total']);
        self::assertSame(1, $this->get($this->shadowHandler, ['state' => 'degraded'])['meta']['total']);
        self::assertSame(1, $this->get($this->shadowHandler, ['state' => 'overdue'])['meta']['total']);
        self::assertSame(7, $this->get($this->shadowHandler, ['query' => 'Direction'])['meta']['total']);
        self::assertSame(
            ['Saine'],
            array_column($this->get($this->shadowHandler, ['query' => 'quantum'])['data'], 'name'),
        );

        $all = $this->get($this->shadowHandler);
        self::assertSame(8, $all['meta']['total']);
        self::assertNotContains('Archivée', array_column($all['data'], 'name'));
        self::assertNotContains('Dossier inactif', array_column($all['data'], 'name'));
        self::assertNotContains('Dossier supprimé', array_column($all['data'], 'name'));
        self::assertNotContains('Autre espace', array_column($all['data'], 'name'));
    }

    public function testCollectableSourceCountIncludesActiveDomainsAndExcludesErrorsAndQueries(): void
    {
        $folder = new WorkFolderEntity(
            $this->workspace,
            WorkFolderType::PROJECT,
            'Quota candidates',
            $this->user,
        );
        $watch = new WatchEntity(
            $this->workspace,
            $folder,
            $this->user,
            'Quota candidates',
            WatchMode::URL,
        );
        $activeUrl = new WatchSourceEntity(
            $watch,
            WatchSourceKind::URL,
            'https://active.example/article',
        );
        $activeDomain = new WatchSourceEntity(
            $watch,
            WatchSourceKind::DOMAIN,
            'active.example',
        );
        $errored = new WatchSourceEntity(
            $watch,
            WatchSourceKind::URL,
            'https://error.example/article',
        );
        $errored->markError();
        $query = new WatchSourceEntity($watch, WatchSourceKind::QUERY, 'market change');
        foreach ([$folder, $watch, $activeUrl, $activeDomain, $errored, $query] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        self::assertSame(
            2,
            (new WatchSourceRepository($this->em))->countActiveCollectableSourcesByWatch($watch),
        );
    }

    public function testEnforcedAccessScopeExcludesFoldersOwnedByAnotherUser(): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';

        $overview = $this->get($this->enforcedHandler);

        self::assertSame(7, $overview['meta']['total']);
        self::assertSame(6, $overview['meta']['summary']['active']);
        self::assertSame(1, $overview['meta']['summary']['covered_folders']);
        self::assertNotContains('Veille privée', array_column($overview['data'], 'name'));
        self::assertSame(0, $this->get(
            $this->enforcedHandler,
            ['query' => 'Privé'],
        )['meta']['total']);
    }

    public function testAlertBoundaryIsInclusiveAndDeliveryStatusDoesNotChangeTheMetric(): void
    {
        $queries = new WatchListQueryService($this->em);
        $method = new ReflectionMethod(
            WatchListQueryService::class,
            'recentAlerts',
        );
        $count = $method->invoke(
            $queries,
            $this->workspace,
            null,
            $this->alertBoundary,
        );

        self::assertSame(3, $count);
    }

    public function testInvalidStateIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->get($this->shadowHandler, ['state' => 'broken']);
    }

    public function testUnseenCountIsPerReaderAndIgnoresDiscardedNoise(): void
    {
        $watch = $this->em->getRepository(WatchEntity::class)->findOneBy(['name' => 'Saine']);
        self::assertInstanceOf(WatchEntity::class, $watch);

        $run = new WatchRunEntity($watch, 'unseen-' . bin2hex(random_bytes(4)));
        $this->em->persist($run);
        foreach (
            [
            ['kept-one', WatchSignalDisposition::DIGEST],
            ['kept-two', WatchSignalDisposition::IMMEDIATE],
            ['noise', WatchSignalDisposition::DISMISSED],
            ] as [$key, $disposition]
        ) {
            $this->em->persist(new WatchSignalEntity(
                $watch,
                $run,
                'Signal ' . $key,
                new WatchSignalAssessment(WatchSignalSeverity::MEDIUM, 0.9, 0.8, 1),
                new WatchSignalEvidence(hash('sha256', $key), ['evidence/' . $key]),
                $disposition,
            ));
        }
        $this->em->flush();

        $signals = new WatchSignalRepository($this->em);
        $readStates = new WatchReadStateRepository($this->em);

        // Never read: everything worth reading is unseen, noise excluded.
        self::assertSame(2, $signals->countUnseen($watch, null));

        $other = new UserEntity(
            new Email('watch-reader-two@example.test'),
            new FirstName('Second'),
            new LastName('Reader'),
        );
        $this->em->persist($other);

        $mine = new WatchReadStateEntity($this->user, $watch, new DateTimeImmutable('+1 minute'));
        $readStates->add($mine);
        $this->em->flush();

        // Catching up clears my counter without touching my colleague's.
        self::assertSame(0, $signals->countUnseen($watch, $mine->getLastReadAt()));
        self::assertNull($readStates->findFor($other, $watch));
        self::assertSame(2, $signals->countUnseen($watch, null));

        // A stale request must never rewind the marker and resurface old items.
        $mine->markRead(new DateTimeImmutable('-1 day'));
        self::assertSame(0, $signals->countUnseen($watch, $mine->getLastReadAt()));
    }

    public function testAdminHealthCountersIgnoreWatchesThatNoLongerRun(): void
    {
        $repository = new WatchRepository($this->em);

        // The fixture holds one active watch in error and one active degraded
        // watch; the archived and paused ones must never inflate the counters.
        self::assertSame(1, $repository->countByHealth(WatchHealth::ERROR));
        self::assertSame(1, $repository->countByHealth(WatchHealth::DEGRADED));

        $archived = $this->em->getRepository(WatchEntity::class)
            ->findOneBy(['name' => 'Archivée']);
        self::assertInstanceOf(WatchEntity::class, $archived);
        $archived->recordFailure('provider_down', 'Indisponible');
        $archived->recordFailure('provider_down', 'Indisponible');
        $archived->recordFailure('provider_down', 'Indisponible');
        $archived->archive();
        $this->em->flush();

        self::assertSame(
            1,
            $repository->countByHealth(WatchHealth::ERROR),
            'An archived watch must not keep the Admin diagnostic red.',
        );
    }

    public function testArchivedWatchesStayHiddenUntilExplicitlyRequested(): void
    {
        $archived = $this->get($this->shadowHandler, ['state' => 'archived']);

        self::assertSame(1, $archived['meta']['total']);
        self::assertSame(['Archivée'], array_column($archived['data'], 'name'));
        self::assertSame(['archived'], array_column($archived['data'], 'operational_status'));
        self::assertSame(1, $archived['meta']['summary']['archived']);

        foreach (['all', 'active', 'attention', 'paused', 'overdue'] as $state) {
            self::assertNotContains(
                'Archivée',
                array_column($this->get($this->shadowHandler, ['state' => $state])['data'], 'name'),
                sprintf('State %s must not leak archived watches.', $state),
            );
        }
    }

    public function testSearchTreatsLikeWildcardsAsLiteralCharacters(): void
    {
        // A bare `%` used to match every row; it now matches only the literal
        // percent sign carried by a single watch name.
        self::assertSame(
            ['Marge 100% garantie'],
            array_column($this->get($this->shadowHandler, ['query' => '%'])['data'], 'name'),
        );
        self::assertSame(0, $this->get($this->shadowHandler, ['query' => '_'])['meta']['total']);
        self::assertSame(
            ['Marge 100% garantie'],
            array_column($this->get($this->shadowHandler, ['query' => '100%'])['data'], 'name'),
        );
    }

    /**
     * @dataProvider malformedPaginationProvider
     * @param array<string,mixed> $query
     */
    public function testMalformedParametersAreRejectedInsteadOfCrashing(array $query, string $param): void
    {
        try {
            $this->get($this->shadowHandler, $query);
            self::fail('Expected a validation error for ' . $param . '.');
        } catch (ValidationException $error) {
            self::assertSame($param, $error->getParam());
        }
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function malformedPaginationProvider(): array
    {
        return [
            'array state' => [['state' => ['active']], 'state'],
            'array query' => [['query' => ['a']], 'query'],
            'array limit' => [['limit' => ['5']], 'limit'],
            'non numeric limit' => [['limit' => 'abc'], 'limit'],
            'zero limit' => [['limit' => '0'], 'limit'],
            'negative page' => [['page' => '-3'], 'page'],
        ];
    }

    public function testOversizedLimitIsCappedAndDefaultsToFifty(): void
    {
        self::assertSame(100, $this->get($this->shadowHandler, ['limit' => 999])['meta']['limit']);
        self::assertSame(50, $this->get($this->shadowHandler)['meta']['limit']);
    }

    public function testOverdueBoundaryIgnoresWatchesLateByExactlyFiveMinutes(): void
    {
        $overdue = array_column(
            $this->get($this->shadowHandler, ['state' => 'overdue'])['data'],
            'name',
        );

        self::assertSame(['Échéance marché'], $overdue);
        self::assertNotContains('Frontière cinq minutes', $overdue);
    }

    /** @param array<string,int|string> $query */
    private function get(
        ListWatchesRequestHandler $handler,
        array $query = [],
    ): array {
        $request = (new ServerRequest())
            ->withQueryParams($query)
            ->withAttribute(WorkspaceEntity::class, $this->workspace)
            ->withAttribute(UserEntity::class, $this->user);

        return json_decode(
            (string) $handler->handle($request)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function createSchema(): void
    {
        $metadata = array_map(
            fn(string $class) => $this->em->getClassMetadata($class),
            [
                AffiliateEntity::class,
                PlanEntity::class,
                PlanSnapshotEntity::class,
                SubscriptionEntity::class,
                UserEntity::class,
                WorkspaceEntity::class,
                WorkFolderEntity::class,
                WatchEntity::class,
                WatchRunEntity::class,
                WatchSignalEntity::class,
                WatchAlertEntity::class,
                WatchReadStateEntity::class,
                WatchSourceEntity::class,
            ],
        );
        (new SchemaTool($this->em))->createSchema($metadata);

        $connection = $this->em->getConnection();
        $connection->executeStatement(
            'CREATE TABLE resource_access_grant ('
            . 'workspace_id BLOB NOT NULL, resource_type VARCHAR(64) NOT NULL,'
            . 'resource_id BLOB NOT NULL, principal_type VARCHAR(32) NOT NULL,'
            . 'principal_id BLOB NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE work_folder_closure ('
            . 'workspace_id BLOB NOT NULL, ancestor_folder_id BLOB NOT NULL,'
            . 'descendant_folder_id BLOB NOT NULL)',
        );
    }

    private function seedOverview(): void
    {
        $this->user = new UserEntity(
            new Email('watch-overview-owner@example.test'),
            new FirstName('Watch'),
            new LastName('Owner'),
        );
        $this->workspace = $this->user->getCurrentWorkspace();
        $plan = new PlanEntity(
            new Title('Watch overview test'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'watch' => ['is_enabled' => true],
        ]));
        $subscription = new SubscriptionEntity(
            $this->workspace,
            $plan->getSnapshot(),
        );
        $this->workspace->subscribe($subscription);
        $otherUser = new UserEntity(
            new Email('watch-overview-other@example.test'),
            new FirstName('Other'),
            new LastName('Owner'),
        );
        $otherWorkspace = $otherUser->getCurrentWorkspace();

        $ownedFolder = new WorkFolderEntity(
            $this->workspace,
            WorkFolderType::PROJECT,
            'Direction',
            $this->user,
        );
        $restrictedFolder = new WorkFolderEntity(
            $this->workspace,
            WorkFolderType::PROJECT,
            'Privé',
            $otherUser,
        );
        $inactiveFolder = (new WorkFolderEntity(
            $this->workspace,
            WorkFolderType::PROJECT,
            'Inactif',
            $this->user,
        ))->setStatus(WorkFolderStatus::ARCHIVED);
        $deletedFolder = (new WorkFolderEntity(
            $this->workspace,
            WorkFolderType::PROJECT,
            'Supprimé',
            $this->user,
        ))->trash($this->user);
        $otherFolder = new WorkFolderEntity(
            $otherWorkspace,
            WorkFolderType::PROJECT,
            'Externe',
            $otherUser,
        );

        $now = new DateTimeImmutable();
        $error = $this->watch($ownedFolder, 'Erreur critique', 'incident fournisseur');
        $error
            ->recordFailure('provider_down', 'Indisponible', $now)
            ->recordFailure('provider_down', 'Indisponible', $now)
            ->recordFailure('provider_down', 'Indisponible', $now)
            ->reschedule($now->modify('+1 hour'));
        $overdue = $this->watch($ownedFolder, 'Échéance marché', 'marché public')
            ->reschedule($now->modify('-10 minutes'));
        $degraded = $this->watch($ownedFolder, 'Dégradée', 'revue secteur')
            ->recordFailure('timeout', 'Délai dépassé', $now)
            ->reschedule($now->modify('+2 hours'));
        $healthy = $this->watch($ownedFolder, 'Saine', 'quantum')
            ->reschedule($now->modify('+3 hours'));
        // Inside the five minute grace period: due, but not late yet.
        $boundary = $this->watch($ownedFolder, 'Frontière cinq minutes', 'tolérance')
            ->reschedule($now->modify('-4 minutes -50 seconds'));
        $wildcard = $this->watch($ownedFolder, 'Marge 100% garantie', 'tarifs')
            ->reschedule($now->modify('+4 hours'));
        $paused = $this->watch($ownedFolder, 'En pause', 'veille suspendue')->pause();
        $archived = $this->watch($ownedFolder, 'Archivée', 'ancienne veille')->archive();
        $private = $this->watch($restrictedFolder, 'Veille privée', 'confidentiel');
        $inactive = $this->watch($inactiveFolder, 'Dossier inactif', 'masqué');
        $deleted = $this->watch($deletedFolder, 'Dossier supprimé', 'masqué');
        $external = new WatchEntity(
            $otherWorkspace,
            $otherFolder,
            $otherUser,
            'Autre espace',
            WatchMode::TOPIC,
            new WatchConfiguration(topic: 'isolation'),
        );

        $this->em->persist($plan);
        $this->em->persist($subscription);
        $this->em->persist($this->user);
        $this->em->persist($otherUser);
        foreach (
            [
            $ownedFolder,
            $restrictedFolder,
            $inactiveFolder,
            $deletedFolder,
            $otherFolder,
            $error,
            $overdue,
            $degraded,
            $healthy,
            $boundary,
            $wildcard,
            $paused,
            $archived,
            $private,
            $inactive,
            $deleted,
            $external,
            ] as $entity
        ) {
            $this->em->persist($entity);
        }

        $this->alertBoundary = $now->modify('-23 hours -59 minutes');
        $this->persistAlert($error, 'recent-pending', $now->modify('-1 hour'));
        $this->persistAlert($error, 'recent-failed', $now->modify('-2 hours'), true);
        $this->persistAlert($error, 'boundary', $this->alertBoundary);
        $this->persistAlert($error, 'too-old', $now->modify('-25 hours'));
        $this->em->flush();
    }

    private function watch(
        WorkFolderEntity $folder,
        string $name,
        string $topic,
    ): WatchEntity {
        return new WatchEntity(
            $folder->getWorkspace(),
            $folder,
            $folder->getOwner(),
            $name,
            WatchMode::TOPIC,
            new WatchConfiguration(topic: $topic),
        );
    }

    private function persistAlert(
        WatchEntity $watch,
        string $key,
        DateTimeImmutable $createdAt,
        bool $failed = false,
    ): void {
        $run = new WatchRunEntity($watch, $key);
        $signal = new WatchSignalEntity(
            $watch,
            $run,
            'Signal ' . $key,
            new WatchSignalAssessment(
                WatchSignalSeverity::MEDIUM,
                0.9,
                0.8,
                1,
                WatchSourceAuthority::PRIMARY,
            ),
            new WatchSignalEvidence(hash('sha256', $key), ['evidence-' . $key]),
        );
        $alert = new WatchAlertEntity($watch, $signal, ['internal']);
        if ($failed) {
            $alert->recordDelivery('internal', ['code' => 'failed'], false);
        }
        (new ReflectionProperty(WatchAlertEntity::class, 'createdAt'))
            ->setValue($alert, $createdAt);

        $this->em->persist($run);
        $this->em->persist($signal);
        $this->em->persist($alert);
    }
}
