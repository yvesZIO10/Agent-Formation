<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/** Audit AX Brain 02/10 (P1): a shared conversation showed internal passages to people without the right. */
final class KnowledgeConversationAuthorOnlyTest extends TestCase
{
    public function testAConversationHoldingKnowledgeStaysWithItsAuthorWhateverItsSharing(): void
    {
        [$author, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('Test'));
        $workspace->addUser($member);
        $member->setCurrentWorkspace($workspace);
        $admin = new UserEntity(new Email('admin@example.test'), new FirstName('Admin'), new LastName('Test'));
        $admin->setRole(Role::ADMIN);
        $admin->setCurrentWorkspace($workspace);
        $conversation = Fixtures::conversation($workspace, $author);
        $policy = new LibraryItemReadPolicy();

        $conversation->setVisibility(Visibility::WORKSPACE);
        self::assertTrue($policy->isGranted($member, $conversation), 'An ordinary shared conversation stays readable.');
        self::assertFalse(LibraryItemReadPolicy::keptByAuthor($conversation));

        $conversation->addMeta(LibraryItemReadPolicy::AUTHOR_ONLY_META, true);
        self::assertTrue(LibraryItemReadPolicy::keptByAuthor($conversation));
        foreach ([Visibility::WORKSPACE, Visibility::PUBLIC] as $visibility) {
            $conversation->setVisibility($visibility);
            self::assertTrue($policy->isGranted($author, $conversation));
            self::assertFalse($policy->isGranted($member, $conversation));
            self::assertFalse($policy->isGranted($admin, $conversation));
            self::assertFalse(LibraryItemReadPolicy::authorOnly($member, $conversation));
        }
    }

    /** The chat said « Knowledge available » above an assistant that could not search it. */
    public function testOnlyAnAssistantAllowedToSearchKnowledgeShowsItAvailable(): void
    {
        $reads = \Presentation\Resources\Api\AssistantResource::readsWorkspaceKnowledge(...);
        self::assertTrue($reads(null));
        self::assertTrue($reads(['workspace_knowledge']));
        self::assertTrue($reads(['search_workspace_knowledge']));
        self::assertFalse($reads(['web_search']));
        self::assertFalse($reads([]));
    }
}
