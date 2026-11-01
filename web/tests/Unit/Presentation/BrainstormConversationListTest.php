<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Domain\Entities\ConversationEntity;
use PHPUnit\Framework\TestCase;
use Presentation\Services\BrainstormConversationList;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;

final class BrainstormConversationListTest extends TestCase
{
    public function testPinnedThreadsLeadOnceAndOtherModulesStayOut(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $items = new InMemoryLibraryItemRepository();

        $recent = $this->thread($workspace, $user, 'imagine');
        $pinned = $this->thread($workspace, $user, 'imagine');
        $pinned->pin();
        $other = $this->thread($workspace, $user, 'video');

        $items->add($recent)->add($pinned)->add($other);

        $ids = array_map(
            static fn($row): string => (string) $row->jsonSerialize()['id'],
            (new BrainstormConversationList($items))->forModule($workspace, $user, 'imagine', 15),
        );

        $this->assertSame([
            (string) $pinned->getId()->getValue(),
            (string) $recent->getId()->getValue(),
        ], $ids);
    }

    private function thread($workspace, $user, string $module): ConversationEntity
    {
        $conversation = new ConversationEntity($workspace, $user);
        $conversation->addMeta('brainstorm_module', $module);

        return $conversation;
    }
}
