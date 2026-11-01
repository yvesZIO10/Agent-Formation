<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name as AssistantName;
use Assistant\Application\Commands\AttachDataUnitCommand;
use Assistant\Application\Commands\DeleteDataUnitCommand;
use Assistant\Application\CommandHandlers\AttachDataUnitCommandHandler;
use Assistant\Application\CommandHandlers\DeleteDataUnitCommandHandler;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use DomainException;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\ValueObjects\Url;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\SourceAccessControl;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class AssistantSourceSecurityTest extends TestCase
{
    public function testLibraryItemFromAnotherCurrentWorkspaceIsDenied(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $outsider = $this->user('outsider@example.test', 'Outsider');
        $conversation = new ConversationEntity(
            $owner->getCurrentWorkspace(),
            $owner
        );
        $conversation->setVisibility(Visibility::WORKSPACE);

        $ac = new LibraryItemAccessControl($this->dispatcher());

        self::assertFalse($ac->isGranted(
            Permission::LIBRARY_ITEM_READ,
            $outsider,
            $conversation
        ));
    }

    public function testSourceReadRequiresCurrentWorkspaceAndVisibility(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $member = $this->user('member@example.test', 'Member');
        $outsider = $this->user('outsider@example.test', 'Outsider');
        $workspace = $owner->getCurrentWorkspace();
        $workspace->addUser($member);
        $member->setCurrentWorkspace($workspace);

        $source = new LinkUnitEntity(new Url('https://example.test/source'));
        $source->setOwner($workspace, $owner);
        $source->setVisibility(Visibility::WORKSPACE);

        $ac = new SourceAccessControl($this->dispatcher());

        self::assertTrue($ac->isGranted(Permission::READ, $member, $source));
        self::assertFalse($ac->isGranted(Permission::READ, $outsider, $source));

        $source->setVisibility(Visibility::PRIVATE);
        self::assertFalse($ac->isGranted(Permission::READ, $member, $source));
        self::assertTrue($ac->isGranted(Permission::READ, $owner, $source));
    }

    public function testAttachingTheSameSourceTwiceIsIdempotent(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $source = new LinkUnitEntity(new Url('https://example.test/source'));
        $source->setOwner($owner->getCurrentWorkspace(), $owner);
        $assistant = new AssistantEntity(new AssistantName('Assistant'));
        $assistant->setOwner($owner->getCurrentWorkspace(), $owner);

        $assistant->addDataUnit($source);
        $assistant->addDataUnit($source);

        self::assertCount(1, iterator_to_array($assistant->getDataset()));
    }

    public function testCommandRejectsCrossWorkspaceSourceAttachment(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $other = $this->user('other@example.test', 'Other');
        $assistant = new AssistantEntity(new AssistantName('Assistant'));
        $assistant->setOwner($owner->getCurrentWorkspace(), $owner);
        $source = new LinkUnitEntity(new Url('https://example.test/source'));
        $source->setOwner($other->getCurrentWorkspace(), $other);

        $handler = new AttachDataUnitCommandHandler(
            $this->createStub(AssistantRepositoryInterface::class),
            $this->createStub(DataUnitRepositoryInterface::class)
        );

        $this->expectException(DomainException::class);
        $handler->handle(new AttachDataUnitCommand($assistant, $source));
    }

    public function testLegacyAssistantDeleteOnlyDetachesSharedSource(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $assistant = new AssistantEntity(new AssistantName('Assistant'));
        $assistant->setOwner($owner->getCurrentWorkspace(), $owner);
        $source = new LinkUnitEntity(new Url('https://example.test/source'));
        $source->setOwner($owner->getCurrentWorkspace(), $owner);
        $assistant->addDataUnit($source);

        $handler = new DeleteDataUnitCommandHandler(
            $this->createStub(AssistantRepositoryInterface::class)
        );
        $handler->handle(new DeleteDataUnitCommand($assistant, $source));

        self::assertCount(0, iterator_to_array($assistant->getDataset()));
        self::assertSame($owner, $source->getUser());
    }

    private function user(string $email, string $firstName): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName($firstName),
            new LastName('User')
        );
    }

    private function dispatcher(): Dispatcher
    {
        return $this->createStub(Dispatcher::class);
    }
}
