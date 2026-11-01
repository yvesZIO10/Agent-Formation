<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\UpdateLibraryItemCommandHandler;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use PHPUnit\Framework\TestCase;

final class UpdateLibraryItemPinTest extends TestCase
{
    public function testLibraryItemCanBePinned(): void
    {
        $item = $this->libraryItemMock();
        $item->expects(self::once())->method('pin');
        $item->expects(self::never())->method('unpin');

        $command = new UpdateLibraryItemCommand($item);
        $command->setPinned(true);

        self::assertSame($item, $this->handler()->handle($command));
    }

    public function testLibraryItemCanBeUnpinned(): void
    {
        $item = $this->libraryItemMock();
        $item->expects(self::never())->method('pin');
        $item->expects(self::once())->method('unpin');

        $command = new UpdateLibraryItemCommand($item);
        $command->setPinned(false);

        self::assertSame($item, $this->handler()->handle($command));
    }

    public function testLibraryItemCanBeMadePermanent(): void
    {
        $item = $this->libraryItemMock();
        $item->expects(self::once())->method('makePermanent');

        $command = new UpdateLibraryItemCommand($item);
        $command->requestPermanent();

        self::assertTrue($command->isPermanentRequested());
        self::assertSame($item, $this->handler()->handle($command));
    }

    private function libraryItemMock(): AbstractLibraryItemEntity
    {
        return $this->getMockBuilder(AbstractLibraryItemEntity::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['pin', 'unpin', 'makePermanent'])
            ->getMock();
    }

    private function handler(): UpdateLibraryItemCommandHandler
    {
        return new UpdateLibraryItemCommandHandler(
            $this->createMock(LibraryItemRepositoryInterface::class)
        );
    }
}
