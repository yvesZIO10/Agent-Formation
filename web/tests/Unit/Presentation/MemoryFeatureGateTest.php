<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Services\Memory\MemoryQuotaService;
use Ai\Application\Services\Memory\MemorySaveResult;
use Ai\Application\Services\Memory\MemoryUsage;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\ValueObjects\Content;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\Memories\CreateMemoryRequestHandler;
use Presentation\RequestHandlers\Api\Library\Memories\ReadMemoryQuotaRequestHandler;
use Presentation\Services\MemoryFeatureGate;
use Presentation\Validation\Validator;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MemoryFeatureGateTest extends TestCase
{
    public function testAbsentPlatformSwitchBlocksCreationBeforeValidation(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableMemory($workspace);
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::never())->method('validateRequest');
        $memories = $this->createMock(MemoryWriteService::class);
        $memories->expects(self::never())->method('save');
        $handler = new CreateMemoryRequestHandler(
            $validator,
            $memories,
            new MemoryFeatureGate(),
        );

        $this->expectException(NotFoundException::class);
        $handler->handle(
            $this->request($workspace, $user)
                ->withParsedBody((object) ['content' => 'Private fact']),
        );
    }

    public function testFalsePlatformSwitchBlocksQuotaLookup(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableMemory($workspace);
        $quota = $this->createMock(MemoryQuotaService::class);
        $quota->expects(self::never())->method('usageFor');
        $handler = new ReadMemoryQuotaRequestHandler(
            $quota,
            new MemoryFeatureGate(false),
        );

        $this->expectException(NotFoundException::class);
        $handler->handle($this->request($workspace, $user));
    }

    public function testPlatformSwitchCannotReplaceThePlanEntitlement(): void
    {
        [, $workspaceWithoutSubscription] = Fixtures::userAndWorkspace();
        [, $workspaceWithoutTool] = Fixtures::userAndWorkspace();
        $this->enableMemory($workspaceWithoutTool, toolEnabled: false);
        $gate = new MemoryFeatureGate(true);

        self::assertFalse($gate->isEnabledFor($workspaceWithoutSubscription));
        self::assertFalse($gate->isEnabledFor($workspaceWithoutTool));
    }

    public function testExplicitPlatformAndPlanGrantsAllowCreationAndQuota(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableMemory($workspace);
        $gate = new MemoryFeatureGate(true);
        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Private fact'),
        );
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $memories = $this->createMock(MemoryWriteService::class);
        $memories
            ->expects(self::once())
            ->method('save')
            ->willReturn(new MemorySaveResult(
                MemorySaveResult::CREATED,
                $memory,
            ));

        $created = (new CreateMemoryRequestHandler(
            $validator,
            $memories,
            $gate,
        ))->handle(
            $this->request($workspace, $user)
                ->withParsedBody((object) ['content' => 'Private fact']),
        );
        self::assertSame(201, $created->getStatusCode());

        $quota = $this->createMock(MemoryQuotaService::class);
        $quota
            ->expects(self::once())
            ->method('usageFor')
            ->willReturn(new MemoryUsage(2, 10));
        $read = (new ReadMemoryQuotaRequestHandler(
            $quota,
            $gate,
        ))->handle($this->request($workspace, $user));

        self::assertSame(200, $read->getStatusCode());
        self::assertSame(
            8,
            json_decode(
                (string) $read->getBody(),
                true,
                flags: JSON_THROW_ON_ERROR,
            )['remaining'],
        );
    }

    private function enableMemory(
        WorkspaceEntity $workspace,
        bool $toolEnabled = true,
    ): void {
        $plan = new PlanEntity(
            new Title('Memory feature test'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'memory' => ['is_enabled' => true],
            'tools' => ['memory' => $toolEnabled],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot(),
        ));
    }

    private function request(
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ServerRequest {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
