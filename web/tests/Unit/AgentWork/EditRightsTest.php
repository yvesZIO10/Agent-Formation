<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use Access\Domain\ValueObjects\{AccessRole, PrincipalType, ResourceType};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMedia, MissionMembership, StudioFeatures};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Billing\Domain\Entities\{PlanEntity, PlanSnapshotEntity, SubscriptionEntity};
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\{BillingCycle, PlanConfig, Price, Title as PlanTitle};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** The edit editor keeps the project's rules (t24, 01/10): the Studios of the plan, and the right to change the work. */
final class EditRightsTest extends TestCase
{
    private const ON = ['video' => ['is_enabled' => '1'], 'imagine' => ['is_enabled' => '1'], 'composer' => ['is_enabled' => '1'], 'transcriber' => ['is_enabled' => '1']];

    public function testAStudioIsOpenOnlyWhereThePlatformAndThePlanOpenIt(): void
    {
        $plan = $this->workspace(['video' => ['is_enabled' => true], 'transcriber' => ['is_enabled' => true]]);

        self::assertTrue((new StudioFeatures(self::ON))->allows($plan, 'video'));
        self::assertTrue((new StudioFeatures(self::ON))->allows($plan, 'transcription'));
        self::assertFalse((new StudioFeatures(self::ON))->allows($plan, 'image'), 'not in the plan');
        self::assertFalse((new StudioFeatures(['video' => ['is_enabled' => '0']] + self::ON))->allows($plan, 'video'), 'closed on the platform');
        self::assertFalse((new StudioFeatures(self::ON))->allows($this->workspace(null), 'video'), 'no plan');

        try { (new StudioFeatures(self::ON))->assert($plan, 'composition'); self::fail(); }
        catch (MissionException $error) { self::assertSame(['studio_not_in_plan', 403], [$error->reason, $error->httpStatus]); }
    }

    public function testOnlyTheOwnerAndThoseItIsSharedWithAsEditorsMayChangeTheWork(): void
    {
        $owner = $this->user('owner@example.test');
        $workspace = $owner->getCurrentWorkspace();
        $reader = $this->user('reader@example.test', $workspace);
        $editor = $this->user('editor@example.test', $workspace);
        $mission = ['id' => '018f2c11-2222-7000-8000-000000000000', 'owner_id' => (string) $owner->getId()];
        $grant = fn (UserEntity $user, AccessRole $role) => new ResourceAccessGrantEntity($workspace, ResourceType::AGENT_MISSION, new Id($mission['id']), PrincipalType::USER, $user->getId(), $role, $owner);
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([$grant($reader, AccessRole::VIEWER), $grant($editor, AccessRole::EDITOR)]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($owner);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants(new MissionStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])), $em, $membership));

        self::assertTrue($access->canWrite($mission, $workspace, $owner));
        self::assertTrue($access->canWrite($mission, $workspace, $editor));
        self::assertFalse($access->canWrite($mission, $workspace, $reader), 'reading the work is not spending on it');
    }

    public function testAStudioThePlanLacksOffersNoModelAndRefusesThePersonWithItsReason(): void
    {
        $user = $this->user('owner@example.test');
        $workspace = $user->getCurrentWorkspace();
        $plan = new PlanEntity(new PlanTitle('No video'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['video' => ['is_enabled' => false]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 100], null, 'running');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'kling', 'type' => 'video', 'enabled' => true, 'multiplier' => 8, 'rates' => [['key' => 'kling', 'unit' => 'seconds']]],
        ]]]);
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['kling' => 10]), $this->createMock(Dispatcher::class), $this->createMock(BillingService::class), $em,
            $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class),
            $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class), features: new StudioFeatures(self::ON));

        self::assertSame([], json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'video'])['output'], true)['models'], 'the Agent is offered nothing');
        self::assertSame(['video' => false, 'image' => false, 'composition' => false, 'transcription' => false], $media->studios($mission));
        try { $media->generation($mission, ['kind' => 'video', 'model' => 'kling', 'prompt' => 'x'], false); self::fail(); }
        catch (MissionException $error) { self::assertSame(['studio_not_in_plan', 403], [$error->reason, $error->httpStatus]); }
    }

    private function workspace(?array $config): WorkspaceEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));
        $workspace->method('isModelGranted')->willReturn(true);
        if ($config !== null) {
            $plan = $this->createMock(PlanSnapshotEntity::class);
            $plan->method('getConfig')->willReturn(new PlanConfig($config));
            $subscription = $this->createMock(SubscriptionEntity::class);
            $subscription->method('getPlan')->willReturn($plan);
            $workspace->method('getSubscription')->willReturn($subscription);
        }
        return $workspace;
    }

    private function user(string $email, ?WorkspaceEntity $workspace = null): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Edit'), new LastName('Tester'));
        if ($workspace !== null) { $workspace->addUser($user); $user->setCurrentWorkspace($workspace); }
        return $user;
    }
}
