<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\AiContextAccessService;
use Ai\Application\Services\BrainstormConversationManager;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title as PlanTitle;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Ai\BrainstormConversationRequestHandler;
use Presentation\Services\BrainstormFeatureGate;
use Presentation\Services\ChatFeatureGate;
use Presentation\Validation\ValidationException;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class BrainstormConversationAuthorizationTest extends TestCase
{
    public function testDedicatedPlatformGateRemainsMandatory(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $items = new InMemoryLibraryItemRepository();

        $this->expectException(NotFoundException::class);
        $this->handler($items, brainstormPlatformEnabled: false)->handle(
            $this->request($workspace, $user, ['module' => 'imagine']),
        );
    }

    public function testChatPlatformGateRemainsMandatory(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $items = new InMemoryLibraryItemRepository();

        $this->expectException(NotFoundException::class);
        $this->handler($items, chatPlatformEnabled: false)->handle(
            $this->request($workspace, $user, ['module' => 'imagine']),
        );
    }

    public function testPlanGateRemainsMandatory(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $items = new InMemoryLibraryItemRepository();

        $this->expectException(NotFoundException::class);
        $this->handler($items)->handle(
            $this->request($workspace, $user, ['module' => 'imagine']),
        );
    }

    public function testChatPlanWithoutBrainstormEntitlementIsNotEnough(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace, brainstormEntitled: false);
        $items = new InMemoryLibraryItemRepository();

        $this->expectException(NotFoundException::class);
        $this->handler($items)->handle(
            $this->request($workspace, $user, ['module' => 'imagine']),
        );
    }

    public function testPrivateConversationOfColleagueIsIndistinguishableFromMissing(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $colleague = $this->member('brainstorm-colleague@example.test', $workspace);
        $private = Fixtures::conversation($workspace, $owner);
        $items = (new InMemoryLibraryItemRepository())->add($private);
        $handler = $this->handler($items);

        try {
            $handler->handle($this->request($workspace, $colleague, [
                'module' => 'chat',
                'context_id' => (string) $private->getId(),
            ]));
            self::fail('A private source conversation must not be disclosed.');
        } catch (ValidationException $error) {
            self::assertSame('Unknown source conversation', $error->getMessage());
            self::assertSame('context_id', $error->getParam());
        }

        self::assertSame(1, $items->count());
    }

    public function testMissingWrongTypeAndUnauthorizedSourceUseSameError(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $colleague = $this->member('brainstorm-uniform@example.test', $workspace);
        $private = Fixtures::conversation($workspace, $owner);
        $wrongType = Fixtures::document($workspace, $owner, 'Not a conversation');
        $wrongType->setVisibility(Visibility::WORKSPACE);
        $items = (new InMemoryLibraryItemRepository())
            ->add($private)
            ->add($wrongType);
        $handler = $this->handler($items);

        $unauthorized = $this->captureSourceError(
            $handler,
            $workspace,
            $colleague,
            (string) $private->getId(),
        );
        $missing = $this->captureSourceError(
            $handler,
            $workspace,
            $colleague,
            '019f0000-0000-7000-8000-000000000001',
        );
        $invalidType = $this->captureSourceError(
            $handler,
            $workspace,
            $colleague,
            (string) $wrongType->getId(),
        );

        self::assertSame($unauthorized->getMessage(), $missing->getMessage());
        self::assertSame($unauthorized->getMessage(), $invalidType->getMessage());
        self::assertSame($unauthorized->getParam(), $missing->getParam());
        self::assertSame($unauthorized->getParam(), $invalidType->getParam());
    }

    public function testWorkspaceSharedConversationCreatesWorkspaceScopedSideDiscussion(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $colleague = $this->member('brainstorm-shared@example.test', $workspace);
        $source = Fixtures::conversation($workspace, $owner);
        $source->setVisibility(Visibility::WORKSPACE);
        $items = (new InMemoryLibraryItemRepository())->add($source);

        $response = $this->handler($items)->handle($this->request($workspace, $colleague, [
            'module' => 'chat',
            'context_id' => (string) $source->getId(),
        ]));
        $payload = json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $created = $items->ofId(new \Shared\Domain\ValueObjects\Id($payload['id']));

        self::assertSame(201, $response->getStatusCode());
        self::assertInstanceOf(ConversationEntity::class, $created);
        self::assertSame(
            sprintf(
                'brainstorm:chat:workspace:%s:context:%s:user:%s',
                $workspace->getId(),
                $source->getId(),
                $colleague->getId(),
            ),
            $created->getExternalId()->value,
        );
        self::assertSame((string) $source->getId(), $created->getMeta('brainstorm_context_id'));
    }

    public function testPlatformAdminMustBelongToTheActiveWorkspace(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $admin = new UserEntity(
            new Email('brainstorm-admin@example.test'),
            new FirstName('Brainstorm'),
            new LastName('Admin'),
        );
        $admin->setRole(Role::ADMIN);
        $source = Fixtures::conversation($workspace, $owner);
        $items = (new InMemoryLibraryItemRepository())->add($source);
        $handler = $this->handler($items);

        $outsideError = $this->captureSourceError(
            $handler,
            $workspace,
            $admin,
            (string) $source->getId(),
        );
        self::assertSame('Unknown source conversation', $outsideError->getMessage());
        self::assertSame(1, $items->count());

        $workspace->addUser($admin);
        $admin->setCurrentWorkspace($workspace);
        $response = $handler->handle($this->request($workspace, $admin, [
            'module' => 'chat',
            'context_id' => (string) $source->getId(),
        ]));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(2, $items->count());
    }

    public function testLegacyExternalIdMigratesOnlyForExactOwnerAndWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $legacy = Fixtures::conversation($workspace, $user);
        $legacy->setExternalId(new ExternalId(sprintf(
            'brainstorm:imagine:user:%s',
            $user->getId(),
        )));
        $items = (new InMemoryLibraryItemRepository())->add($legacy);

        $response = $this->handler($items)->handle($this->request($workspace, $user, [
            'module' => 'imagine',
        ]));
        $payload = json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame((string) $legacy->getId(), $payload['id']);
        self::assertSame(
            sprintf(
                'brainstorm:imagine:workspace:%s:user:%s',
                $workspace->getId(),
                $user->getId(),
            ),
            $legacy->getExternalId()->value,
        );
    }

    public function testForeignWorkspaceLegacyThreadIsIgnoredEvenWhenResetIsRequested(): void
    {
        [$user, $firstWorkspace] = Fixtures::userAndWorkspace();
        $this->enableChat($firstWorkspace);
        $legacyId = sprintf('brainstorm:imagine:user:%s', $user->getId());
        $foreignLegacy = Fixtures::conversation($firstWorkspace, $user);
        $foreignLegacy->setExternalId(new ExternalId($legacyId));

        $activeWorkspace = $user->createWorkspace(new Name('Second workspace'));
        $this->enableChat($activeWorkspace);
        $items = (new InMemoryLibraryItemRepository())->add($foreignLegacy);
        $response = $this->handler($items)->handle($this->request(
            $activeWorkspace,
            $user,
            ['module' => 'imagine', 'reset' => true],
        ));
        $payload = json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $created = $items->ofId(new \Shared\Domain\ValueObjects\Id($payload['id']));

        self::assertSame(201, $response->getStatusCode());
        self::assertNotSame((string) $foreignLegacy->getId(), $payload['id']);
        self::assertSame($legacyId, $foreignLegacy->getExternalId()->value);
        self::assertSame(
            sprintf(
                'brainstorm:imagine:workspace:%s:user:%s',
                $activeWorkspace->getId(),
                $user->getId(),
            ),
            $created->getExternalId()->value,
        );
    }

    public function testSourceFromAnotherWorkspaceOfTheSameUserIsUnknown(): void
    {
        [$user, $firstWorkspace] = Fixtures::userAndWorkspace();
        $source = Fixtures::conversation($firstWorkspace, $user);
        $secondWorkspace = $user->createWorkspace(new Name('Source isolation workspace'));
        $this->enableChat($secondWorkspace);
        $items = (new InMemoryLibraryItemRepository())->add($source);

        $error = $this->captureSourceError(
            $this->handler($items),
            $secondWorkspace,
            $user,
            (string) $source->getId(),
        );

        self::assertSame('Unknown source conversation', $error->getMessage());
        self::assertSame('context_id', $error->getParam());
        self::assertSame(1, $items->count());
    }

    public function testUnreadableWorkFolderIsNotInherited(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableChat($workspace);
        $source = Fixtures::conversation($workspace, $user);
        $source->setWorkFolder(new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Restricted folder',
            $user,
        ));
        $items = (new InMemoryLibraryItemRepository())->add($source);
        $previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';

        try {
            $response = $this->handler($items)->handle($this->request($workspace, $user, [
                'module' => 'chat',
                'context_id' => (string) $source->getId(),
            ]));
        } finally {
            if ($previousMode === null) {
                unset($_ENV['ACCESS_POLICY_MODE']);
            } else {
                $_ENV['ACCESS_POLICY_MODE'] = $previousMode;
            }
        }

        $payload = json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $created = $items->ofId(new \Shared\Domain\ValueObjects\Id($payload['id']));

        self::assertNull($created->getWorkFolder());
        self::assertFalse($created->hasMeta('work_folder_id'));
    }

    private function handler(
        InMemoryLibraryItemRepository $items,
        bool $brainstormPlatformEnabled = true,
        bool $chatPlatformEnabled = true,
    ): BrainstormConversationRequestHandler {
        return new BrainstormConversationRequestHandler(
            new BrainstormConversationManager(
                $items,
                new AiContextAccessService(new LibraryItemReadPolicy()),
            ),
            new BrainstormFeatureGate(
                new ChatFeatureGate($chatPlatformEnabled),
                $brainstormPlatformEnabled,
            ),
        );
    }

    /** @param array<string,mixed> $payload */
    private function request(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
    ): ServerRequest {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($payload);
    }

    private function enableChat(
        WorkspaceEntity $workspace,
        bool $brainstormEntitled = true,
    ): void {
        $plan = new PlanEntity(
            new PlanTitle('Brainstorm test'),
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

    private function captureSourceError(
        BrainstormConversationRequestHandler $handler,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $sourceId,
    ): ValidationException {
        try {
            $handler->handle($this->request($workspace, $user, [
                'module' => 'chat',
                'context_id' => $sourceId,
            ]));
            self::fail('The source must not be accepted.');
        } catch (ValidationException $error) {
            return $error;
        }
    }

    private function member(string $email, WorkspaceEntity $workspace): UserEntity
    {
        $user = new UserEntity(
            new Email($email),
            new FirstName('Brainstorm'),
            new LastName('Tester'),
        );
        $workspace->addUser($user);
        $user->setCurrentWorkspace($workspace);

        return $user;
    }
}
