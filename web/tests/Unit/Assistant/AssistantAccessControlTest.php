<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Domain\ValueObjects\Model;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name as AssistantName;
use Assistant\Domain\ValueObjects\Status;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\Permission;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AssistantAccessControlTest extends TestCase
{
    public function testPrivateAssistantIsBoundToOwnerAndCurrentWorkspace(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $other = $this->user('other@example.test', 'Other');
        $assistant = $this->assistant($owner);

        $ac = $this->accessControl();

        self::assertTrue($ac->isGranted(
            Permission::ASSISTANT_EDIT,
            $owner,
            $assistant
        ));
        self::assertFalse($ac->isGranted(
            Permission::ASSISTANT_EDIT,
            $other,
            $assistant
        ));

        $owner->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Other'));
        self::assertFalse($ac->isGranted(
            Permission::ASSISTANT_EDIT,
            $owner,
            $assistant
        ));
    }

    public function testUseRequiresActiveStatusAndPlanGrant(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $assistant = $this->assistant($owner);
        $assistant->setVisibility(Visibility::PUBLIC);
        // Workspace custom assistants are governed by the custom-assistant
        // entitlement, not by the built-in assistant allow-list.
        $this->subscribe($owner->getCurrentWorkspace(), []);

        $ac = $this->accessControl();
        self::assertTrue($ac->isGranted(
            Permission::ASSISTANT_USE,
            $owner,
            $assistant
        ));

        $assistant->setStatus(Status::INACTIVE);
        self::assertFalse($ac->isGranted(
            Permission::ASSISTANT_USE,
            $owner,
            $assistant
        ));
    }

    public function testARecommendedModelTheWorkspaceCannotUseDoesNotBlockTheAssistant(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $assistant = $this->assistant($owner);
        $assistant->setModel(new Model('retired-model'));
        $this->subscribe($owner->getCurrentWorkspace(), []);

        // Generation always runs on the model the request names; the pinned
        // one is a hint. Before, a retired hint returned 403 "not in your plan"
        // while the picker still showed the assistant as granted.
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(false);
        $ac = new AssistantAccessControl($this->createStub(Dispatcher::class), $models, null);

        self::assertTrue($ac->isGranted(Permission::ASSISTANT_USE, $owner, $assistant));
    }

    public function testUseRejectsAssistantMissingFromPlan(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $assistant = new AssistantEntity(new AssistantName('System assistant'));
        $assistant->setVisibility(Visibility::PUBLIC);
        $this->subscribe($owner->getCurrentWorkspace(), []);

        self::assertFalse($this->accessControl()->isGranted(
            Permission::ASSISTANT_USE,
            $owner,
            $assistant
        ));
    }

    public function testPublicAssistantUseDoesNotCreateAnInternalAccessRole(): void
    {
        $owner = $this->user('public-owner@example.test', 'Owner');
        $assistant = $this->assistant($owner);
        $assistant->setVisibility(Visibility::PUBLIC);

        $viewer = $this->user('public-viewer@example.test', 'Viewer');
        $this->subscribe($viewer->getCurrentWorkspace(), null);

        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $access = new AccessDecisionService($grants, new AccessResourceDescriptorFactory());
        $control = $this->accessControl($access);
        $previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';

        try {
            self::assertNull($access->decide($viewer, $assistant)->role);
            self::assertTrue($control->isGranted(Permission::ASSISTANT_USE, $viewer, $assistant));
            self::assertFalse($control->isGranted(Permission::ASSISTANT_EDIT, $viewer, $assistant));
        } finally {
            if ($previousMode === null) {
                unset($_ENV['ACCESS_POLICY_MODE']);
            } else {
                $_ENV['ACCESS_POLICY_MODE'] = $previousMode;
            }
        }
    }

    private function assistant(UserEntity $owner): AssistantEntity
    {
        $assistant = new AssistantEntity(new AssistantName('Assistant'));
        $assistant->setOwner($owner->getCurrentWorkspace(), $owner);
        $assistant->setVisibility(Visibility::PRIVATE);

        return $assistant;
    }

    private function subscribe(WorkspaceEntity $workspace, ?array $assistants): void
    {
        $plan = new PlanEntity(
            new Title('Test'),
            new Price(0),
            BillingCycle::MONTHLY
        );
        $plan->setConfig(new PlanConfig([
            'assistants' => $assistants,
            'models' => null,
            'chat' => [
                'is_enabled' => true,
                'custom_assistants_cap' => null,
            ],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot()
        ));
    }

    private function accessControl(?AccessDecisionService $access = null): AssistantAccessControl
    {
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);

        return new AssistantAccessControl(
            $this->createStub(Dispatcher::class),
            $models,
            $access,
        );
    }

    private function user(string $email, string $firstName): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName($firstName),
            new LastName('User')
        );
    }
}
