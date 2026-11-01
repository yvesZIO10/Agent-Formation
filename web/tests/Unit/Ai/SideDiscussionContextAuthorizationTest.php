<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\AiContextAccessService;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\Tools\SideDiscussionContext;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class SideDiscussionContextAuthorizationTest extends TestCase
{
    public function testForgedPrivateSourceIdNeverReturnsMessagesOrMetadata(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = $this->member('side-colleague@example.test', $workspace);
        $source = Fixtures::conversation($workspace, $owner);
        $source->setTitle(new \Ai\Domain\ValueObjects\Title('PRIVATE SOURCE TITLE'));
        Fixtures::userMessage($source, $owner, 'PRIVATE SOURCE MESSAGE');
        $sideDiscussion = Fixtures::conversation($workspace, $colleague)
            ->addMeta('brainstorm_context_id', (string) $source->getId());
        $tool = $this->tool((new InMemoryLibraryItemRepository())->add($source));

        $payload = json_decode(
            $tool->call($sideDiscussion, $workspace, $colleague)->content,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $serialized = json_encode($payload, JSON_THROW_ON_ERROR);

        self::assertSame(
            'The source conversation could not be found.',
            $payload['error'],
        );
        self::assertStringNotContainsString('PRIVATE SOURCE TITLE', $serialized);
        self::assertStringNotContainsString('PRIVATE SOURCE MESSAGE', $serialized);
        self::assertStringNotContainsString((string) $source->getId(), $serialized);
    }

    public function testWorkspaceShareIsReadableUntilItIsRevoked(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = $this->member('side-shared@example.test', $workspace);
        $source = Fixtures::conversation($workspace, $owner);
        $source->setTitle(new \Ai\Domain\ValueObjects\Title('Shared source'));
        $source->setVisibility(Visibility::WORKSPACE);
        Fixtures::userMessage($source, $owner, 'Shared context message');
        $sideDiscussion = Fixtures::conversation($workspace, $colleague)
            ->addMeta('brainstorm_context_id', (string) $source->getId());
        $tool = $this->tool((new InMemoryLibraryItemRepository())->add($source));

        $allowed = json_decode(
            $tool->call($sideDiscussion, $workspace, $colleague)->content,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame('Shared source', $allowed['title']);
        self::assertSame('Shared context message', $allowed['messages'][0]['content']);

        $source->setVisibility(Visibility::PRIVATE);
        $revoked = json_decode(
            $tool->call($sideDiscussion, $workspace, $colleague)->content,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            'The source conversation could not be found.',
            $revoked['error'],
        );
        self::assertArrayNotHasKey('messages', $revoked);
    }

    private function tool(InMemoryLibraryItemRepository $items): SideDiscussionContext
    {
        return new SideDiscussionContext(
            $items,
            new AiContextAccessService(new LibraryItemReadPolicy()),
        );
    }

    private function member(string $email, WorkspaceEntity $workspace): UserEntity
    {
        $user = new UserEntity(
            new Email($email),
            new FirstName('Side'),
            new LastName('Tester'),
        );
        $workspace->addUser($user);
        $user->setCurrentWorkspace($workspace);

        return $user;
    }
}
