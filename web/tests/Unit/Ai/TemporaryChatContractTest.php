<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\CreateConversationCommandHandler;
use Ai\Application\CommandHandlers\UpdateLibraryItemCommandHandler;
use Ai\Application\Commands\CreateConversationCommand;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Infrastructure\Services\Tools\ChatHistory;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Ai\ConversationApi;
use Presentation\Resources\Api\ConversationResource;
use ReflectionProperty;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class TemporaryChatContractTest extends TestCase
{
    public function testTemporaryLifecycleIsExposedAndCanBeMadePermanent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        self::assertFalse($conversation->isTemporary());

        $conversation->markTemporary(new DateTimeImmutable('+1 day'), \Ai\Domain\ValueObjects\PrivateSessionId::generate());
        self::assertTrue($conversation->isTemporary());
        self::assertTrue(
            (new ConversationResource($conversation))->jsonSerialize()['is_temporary']
        );

        $command = new UpdateLibraryItemCommand($conversation);
        $command->requestPermanent();
        (new UpdateLibraryItemCommandHandler(new InMemoryLibraryItemRepository()))
            ->handle($command);

        self::assertFalse($conversation->isTemporary());
        self::assertNull($conversation->getExpiresAt());
    }

    public function testPrivateModeMakesTheCreatedConversationTemporary(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $billing = $this->createMock(BillingService::class);
        $privateMode = new \Ai\Application\Services\PrivateModeContext(3);
        $privateMode->activate(\Ai\Domain\ValueObjects\PrivateSessionId::generate());

        $handler = new CreateConversationCommandHandler(
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(WorkspaceRepositoryInterface::class),
            new InMemoryLibraryItemRepository(),
            $billing,
            $privateMode,
        );

        $conversation = $handler->handle(new CreateConversationCommand($workspace, $user));

        self::assertTrue($conversation->isTemporary());
        self::assertTrue($conversation->isAccessibleIn($privateMode->getSession()));
        self::assertFalse($conversation->isAccessibleIn(null));
        self::assertLessThanOrEqual(
            (new DateTimeImmutable('+3 days +2 seconds'))->getTimestamp(),
            $conversation->getExpiresAt()?->getTimestamp()
        );
    }

    public function testChatHistoryNeverReturnsTemporaryConversations(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $permanent = Fixtures::conversation($workspace, $user);
        Fixtures::userMessage($permanent, $user, 'Visible permanent context.');

        $temporary = Fixtures::conversation($workspace, $user);
        $temporary->markTemporary(new DateTimeImmutable('+1 day'), \Ai\Domain\ValueObjects\PrivateSessionId::generate());
        Fixtures::userMessage($temporary, $user, 'Sensitive incognito context.');

        $repository = new InMemoryLibraryItemRepository();
        $repository->add($permanent)->add($temporary);

        $response = (new ChatHistory($repository, true))->call(
            $permanent,
            $workspace,
            $user
        );

        self::assertStringContainsString(
            'Visible permanent context.',
            $response->content
        );
        self::assertStringNotContainsString(
            'Sensitive incognito context.',
            $response->content
        );
    }

    public function testChatHistoryFallsBackToLegacyMessageContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage(
            $conversation,
            $user,
            'Legacy message content.'
        );

        // Simulate a pre-parts row that still only has the legacy content column.
        $property = new ReflectionProperty(MessageEntity::class, 'parts');
        $property->setValue($message, new Parts(new PartCollection()));

        $repository = new InMemoryLibraryItemRepository();
        $repository->add($conversation);

        $response = (new ChatHistory($repository, true))->call(
            $conversation,
            $workspace,
            $user
        );

        self::assertStringContainsString(
            'Legacy message content.',
            $response->content
        );
    }

    public function testExpiryIndexMigrationExistsForMysqlAndSqlite(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['mysql', 'sqlite'] as $driver) {
            $migration = file_get_contents(
                $root . '/migrations/' . $driver . '/Version44600.php'
            ) ?: '';

            self::assertStringContainsString(
                'IDX_LIBRARY_ITEM_EXPIRES_AT',
                $migration
            );
            self::assertStringContainsString(
                'CREATE INDEX',
                $migration
            );
        }
    }
}
