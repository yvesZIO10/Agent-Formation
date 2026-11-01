<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Stream\LibraryItemPart;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\AbstractFileEntity;
use PHPUnit\Framework\TestCase;

final class ToolResponseStreamTest extends TestCase
{
    public function testItPropagatesLibraryItemsAndGeneratedFiles(): void
    {
        $item = $this->createMock(AbstractLibraryItemEntity::class);
        $file = $this->createMock(AbstractFileEntity::class);
        $response = new CallResponse(
            'done',
            new CreditCount(0),
            item: $item,
            file: $file,
        );

        $attachments = iterator_to_array(
            (new ToolResponseStream())->attachments($response),
            false
        );

        self::assertCount(2, $attachments);
        self::assertInstanceOf(LibraryItemPart::class, $attachments[0]);
        self::assertSame($item, $attachments[0]->item);
        self::assertInstanceOf(Chunk::class, $attachments[1]);
        self::assertSame($file, $attachments[1]->data);
    }

    public function testItEmitsNothingWithoutAttachments(): void
    {
        $response = new CallResponse('done', new CreditCount(0));

        self::assertSame(
            [],
            iterator_to_array((new ToolResponseStream())->attachments($response))
        );
    }
}
