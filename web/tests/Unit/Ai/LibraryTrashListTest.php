<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\ListLibraryItemsCommandHandler;
use Ai\Application\Commands\ListLibraryItemsCommand;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;

/** The Library's trash (e22): what was deleted, and only that. */
final class LibraryTrashListTest extends TestCase
{
    public function testTheTrashListsTheDeletedDocumentsOnly(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $kept = Fixtures::document($workspace, $owner, 'Brief en cours');
        $binned = Fixtures::document($workspace, $owner, 'Ancien brief');
        $binned->trash($owner);

        $command = new ListLibraryItemsCommand();
        $command->user = $owner;
        $command->workspace = $workspace;
        $command->trash = true;

        $titles = array_map(
            fn ($item) => $item->getTitle()->value,
            iterator_to_array((new ListLibraryItemsCommandHandler((new InMemoryLibraryItemRepository())->add($kept)->add($binned)))->handle($command), false)
        );

        self::assertSame(['Ancien brief'], $titles);
    }

    public function testTheTotalCountsWhatTheListShows(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $kept = Fixtures::document($workspace, $owner, 'Brief en cours');
        $binned = Fixtures::document($workspace, $owner, 'Ancien brief');
        $binned->trash($owner);
        $repository = (new InMemoryLibraryItemRepository())->add($kept)->add($binned);

        $count = new \Ai\Application\Commands\CountLibraryItemsCommand();
        $count->user = $owner;
        $count->workspace = $workspace;
        $count->trash = true;

        // r11: the trash's total is the trash's, not the live items'.
        self::assertSame(1, (new \Ai\Application\CommandHandlers\CountLibraryItemsCommandHandler($repository))->handle($count));
    }
}
