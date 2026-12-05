<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Workspace\Application\CommandHandlers\DeleteWorkspaceCommandHandler;
use Workspace\Application\Commands\DeleteWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/** A deleted workspace does not stay subscribed at the payment provider. */
final class DeleteWorkspaceTest extends TestCase
{
    public function testTheSubscriptionIsCancelledBeforeTheWorkspaceGoes(): void
    {
        $workspace = $this->subscribedWorkspace();
        $calls = [];

        $repository = $this->createMock(WorkspaceRepositoryInterface::class);
        $repository->method('remove')->willReturnCallback(function () use (&$calls, $repository) {
            $calls[] = 'remove';
            return $repository;
        });
        $repository->method('flush')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'flush';
        });
        $commands = $this->createMock(Dispatcher::class);
        $commands->method('dispatch')->willReturnCallback(function (object $command) use (&$calls, $workspace) {
            self::assertInstanceOf(CancelSubscriptionCommand::class, $command);
            self::assertSame($workspace->getSubscription(), $command->subscription);
            $calls[] = 'cancel';
            return null;
        });

        $this->handler($repository, $commands)->handle(new DeleteWorkspaceCommand($workspace));

        self::assertSame(['cancel', 'remove', 'flush'], $calls);
    }

    public function testARefusalOfTheProviderStopsTheDeletion(): void
    {
        $repository = $this->createMock(WorkspaceRepositoryInterface::class);
        $repository->expects(self::never())->method('remove');
        $commands = $this->createMock(Dispatcher::class);
        $commands->method('dispatch')->willThrowException(new RuntimeException('provider down'));

        $this->expectException(RuntimeException::class);

        $this->handler($repository, $commands)->handle(new DeleteWorkspaceCommand($this->subscribedWorkspace()));
    }

    public function testAWorkspaceWithoutSubscriptionIsSimplyDeleted(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        $repository = $this->createMock(WorkspaceRepositoryInterface::class);
        $repository->expects(self::once())->method('remove');
        $commands = $this->createMock(Dispatcher::class);
        $commands->expects(self::never())->method('dispatch');

        $this->handler($repository, $commands)->handle(new DeleteWorkspaceCommand($workspace));
    }

    private function handler(WorkspaceRepositoryInterface $repository, Dispatcher $commands): DeleteWorkspaceCommandHandler
    {
        return new DeleteWorkspaceCommandHandler(
            $repository,
            $this->createMock(EventDispatcherInterface::class),
            $commands,
        );
    }

    private function subscribedWorkspace(): WorkspaceEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Plan'), new Price(5000), BillingCycle::MONTHLY);
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        return $workspace;
    }
}
