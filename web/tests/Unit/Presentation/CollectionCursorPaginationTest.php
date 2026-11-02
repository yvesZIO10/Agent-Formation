<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Validation\ValidationException;

final class CollectionCursorPaginationTest extends TestCase
{
    public function testUsesBoundedDefaultsAndAnOpaqueNextCursor(): void
    {
        $first = CollectionCursorPagination::fromParams([])->page(range(1, 25));

        self::assertSame(range(1, 20), $first['items']);
        self::assertTrue($first['meta']['has_more']);
        self::assertIsString($first['meta']['next_cursor']);
        self::assertStringNotContainsString('20', $first['meta']['next_cursor']);

        $second = CollectionCursorPagination::fromParams([
            'cursor' => $first['meta']['next_cursor'],
        ])->page(range(1, 25));

        self::assertSame(range(21, 25), $second['items']);
        self::assertFalse($second['meta']['has_more']);
        self::assertNull($second['meta']['next_cursor']);
    }

    public function testCapsLimitAtFifty(): void
    {
        $page = CollectionCursorPagination::fromParams(['limit' => 500]);

        self::assertSame(50, $page->limit);
    }

    public function testRejectsInvalidCursor(): void
    {
        $this->expectException(ValidationException::class);

        CollectionCursorPagination::fromParams(['cursor' => 'not-a-valid-cursor']);
    }
}
