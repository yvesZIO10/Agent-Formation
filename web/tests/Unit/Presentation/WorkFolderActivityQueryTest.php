<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\ListWorkFoldersRequestHandler;

/**
 * US-028: the folder activity statements are literals for a closed list of
 * tables; a table name can never be injected.
 */
final class WorkFolderActivityQueryTest extends TestCase
{
    /**
     * @dataProvider activityTables
     */
    public function testEachAllowListedTableHasItsOwnLiteralStatement(string $table): void
    {
        $sql = ListWorkFoldersRequestHandler::lastActivitySql($table);

        self::assertStringContainsString(' FROM ' . $table . ' WHERE folder_id IN (:ids)', $sql);
        self::assertStringContainsString('MAX(COALESCE(updated_at, created_at)) AS last_activity_at', $sql);
        self::assertStringNotContainsString('%', $sql, 'no printf placeholder survives');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function activityTables(): iterable
    {
        foreach (['work_folder_task', 'work_folder_item', 'work_folder_link', 'work_folder_contact'] as $table) {
            yield $table => [$table];
        }
    }

    /**
     * @dataProvider foreignTables
     */
    public function testAnyOtherTableNameIsRejected(string $table): void
    {
        $this->expectException(InvalidArgumentException::class);

        ListWorkFoldersRequestHandler::lastActivitySql($table);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignTables(): iterable
    {
        yield 'other table' => ['user'];
        yield 'injection attempt' => ['work_folder_task; DROP TABLE user; --'];
        yield 'case variant' => ['WORK_FOLDER_TASK'];
        yield 'empty' => [''];
    }

    public function testHandlerNoLongerFormatsTableNamesIntoSql(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3)
                . '/src/Presentation/RequestHandlers/Api/WorkFolders/ListWorkFoldersRequestHandler.php',
        );

        self::assertDoesNotMatchRegularExpression('/sprintf\s*\(\s*["\'][^"\']*FROM\s+%s/i', $source);
    }
}
