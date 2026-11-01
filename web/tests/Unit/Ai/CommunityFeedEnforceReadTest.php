<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Under ENFORCE, AccessDecisionService leaves PUBLIC items to their own
 * routes. An item listed in the community feed must still open for the people
 * reading the feed, without that opening anything the owner did not list.
 */
final class CommunityFeedEnforceReadTest extends TestCase
{
    private ?string $previousMode = null;

    protected function setUp(): void
    {
        $this->previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';
    }

    protected function tearDown(): void
    {
        if ($this->previousMode === null) {
            unset($_ENV['ACCESS_POLICY_MODE']);
        } else {
            $_ENV['ACCESS_POLICY_MODE'] = $this->previousMode;
        }
    }

    public function testListedItemIsReadableButNothingMore(): void
    {
        [$owner, $colleague, $outsider] = $this->actors();
        $control = $this->control(true);

        $listed = $this->image($owner, Visibility::PRIVATE);
        $listed->shareToCommunity();

        foreach ([$colleague, $outsider] as $reader) {
            self::assertTrue($control->isGranted(Permission::LIBRARY_ITEM_READ, $reader, $listed));
            self::assertFalse($control->isGranted(Permission::LIBRARY_ITEM_EDIT, $reader, $listed));
            self::assertFalse($control->isGranted(Permission::LIBRARY_ITEM_DELETE, $reader, $listed));
        }
    }

    public function testUnlistedItemsStayClosed(): void
    {
        [$owner, $colleague] = $this->actors();
        $control = $this->control(true);

        $private = $this->image($owner, Visibility::PRIVATE);
        // Reachable by a public route, but not listed in the feed.
        $public = $this->image($owner, Visibility::PUBLIC);
        $withdrawn = $this->image($owner, Visibility::PRIVATE);
        $withdrawn->shareToCommunity();
        $withdrawn->unshareFromCommunity();
        $trashed = $this->image($owner, Visibility::PRIVATE);
        $trashed->shareToCommunity();
        $trashed->trash($owner);

        foreach ([$private, $public, $withdrawn, $trashed] as $item) {
            self::assertFalse($control->isGranted(Permission::LIBRARY_ITEM_READ, $colleague, $item));
        }

        self::assertTrue($control->isGranted(Permission::LIBRARY_ITEM_READ, $owner, $private));
    }

    public function testFeedSwitchedOffOpensNothing(): void
    {
        [$owner, $colleague] = $this->actors();

        $listed = $this->image($owner, Visibility::PRIVATE);
        $listed->shareToCommunity();

        self::assertFalse(
            $this->control(false)->isGranted(Permission::LIBRARY_ITEM_READ, $colleague, $listed)
        );
    }

    private function control(bool $communityEnabled): LibraryItemAccessControl
    {
        $grants = $this->createStub(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);

        return new LibraryItemAccessControl(
            $this->createStub(Dispatcher::class),
            new LibraryItemReadPolicy(),
            new AccessDecisionService($grants, new AccessResourceDescriptorFactory()),
            $communityEnabled,
        );
    }

    /** @return array{UserEntity,UserEntity,UserEntity} */
    private function actors(): array
    {
        $owner = $this->user('community-owner@example.test');
        $workspace = $owner->getCurrentWorkspace();

        $colleague = $this->user('community-colleague@example.test');
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        return [$owner, $colleague, $this->user('community-outsider@example.test')];
    }

    private function image(UserEntity $owner, Visibility $visibility): ImageEntity
    {
        return new ImageEntity(
            $owner->getCurrentWorkspace(),
            $owner,
            new Model('test-image-model'),
            visibility: $visibility,
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Community'),
            new LastName('Reader')
        );
    }
}
