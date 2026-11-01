<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Ai\ListBrainstormsRequestHandler;
use Presentation\Services\BrainstormChatContext;
use Presentation\Services\BrainstormConversationList;
use Presentation\Services\BrainstormFeatureGate;
use Presentation\Services\ChatFeatureGate;
use Presentation\Services\ChatModelDirectory;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Workspace\Domain\Entities\WorkspaceEntity;

final class BrainstormFeatureGateTest extends TestCase
{
    public function testPlanEntitlementDefaultsOffAndRoundTripsExplicitly(): void
    {
        self::assertFalse((new PlanConfig())->tools['brainstorm']);

        $enabled = new PlanConfig([
            'tools' => ['brainstorm' => true],
        ]);
        $reloaded = new PlanConfig(
            json_decode(
                (string) json_encode($enabled),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
        );

        self::assertTrue($reloaded->tools['brainstorm']);
    }

    public function testAbsentOrFalsePlatformSwitchHidesTheView(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChatAndBrainstorm($workspace);
        $chat = new ChatFeatureGate(true);

        self::assertSame(
            [],
            $this->context(new BrainstormFeatureGate($chat))
                ->forModule('imagine', 'Brainstorm', $workspace),
        );
        self::assertSame(
            [],
            $this->context(new BrainstormFeatureGate($chat, false))
                ->forModule('imagine', 'Brainstorm', $workspace),
        );
    }

    public function testAbsentPlatformSwitchMakesTheListEndpointLookMissing(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChatAndBrainstorm($workspace);
        $handler = new ListBrainstormsRequestHandler(
            new BrainstormConversationList(
                new InMemoryLibraryItemRepository(),
            ),
            new BrainstormFeatureGate(new ChatFeatureGate(true)),
        );

        $this->expectException(NotFoundException::class);
        $handler->handle(
            (new ServerRequest())
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withAttribute(\User\Domain\Entities\UserEntity::class, $user)
                ->withQueryParams(['module' => 'imagine']),
        );
    }

    public function testChatAndDedicatedPlanEntitlementRemainMandatory(): void
    {
        [, $workspaceWithoutSubscription] = Fixtures::userAndWorkspace();
        [, $chatOnlyWorkspace] = Fixtures::userAndWorkspace();
        $this->enableChatAndBrainstorm(
            $chatOnlyWorkspace,
            brainstormEntitled: false,
        );

        self::assertFalse(
            (new BrainstormFeatureGate(new ChatFeatureGate(true), true))
                ->isEnabledFor($workspaceWithoutSubscription),
        );
        self::assertFalse(
            (new BrainstormFeatureGate(new ChatFeatureGate(true), true))
                ->isEnabledFor($chatOnlyWorkspace),
        );
        self::assertFalse(
            (new BrainstormFeatureGate(new ChatFeatureGate(false), true))
                ->isEnabledFor($chatOnlyWorkspace),
        );
    }

    public function testExplicitPlatformChatAndPlanGrantExposeViewAndList(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChatAndBrainstorm($workspace);
        $gate = new BrainstormFeatureGate(new ChatFeatureGate(true), true);

        $context = $this->context($gate)->forModule(
            'imagine',
            'Brainstorm',
            $workspace,
        );
        self::assertSame('imagine', $context['brainstorm_module']);

        $response = (new ListBrainstormsRequestHandler(
            new BrainstormConversationList(
                new InMemoryLibraryItemRepository(),
            ),
            $gate,
        ))->handle(
            (new ServerRequest())
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withAttribute(\User\Domain\Entities\UserEntity::class, $user)
                ->withQueryParams(['module' => 'imagine']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['data' => []],
            json_decode(
                (string) $response->getBody(),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function context(
        BrainstormFeatureGate $gate,
    ): BrainstormChatContext {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturn([]);

        return new BrainstormChatContext(
            new ChatModelDirectory($registry),
            $gate,
        );
    }

    private function enableChatAndBrainstorm(
        WorkspaceEntity $workspace,
        bool $brainstormEntitled = true,
    ): void {
        $plan = new PlanEntity(
            new Title('Brainstorm feature test'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'chat' => ['is_enabled' => true],
            'tools' => ['brainstorm' => $brainstormEntitled],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot(),
        ));
    }
}
