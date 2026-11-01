<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Infrastructure\Privacy\PrivacyDatabaseEraser;

/**
 * C2-39: on the migrated schema, every table that carries a workspace_id
 * column is classified as purged or retained by the erasure. This test
 * fails as soon as a migration adds such a table without classifying it.
 */
final class PrivacyErasureClassificationTest extends MySqlTestCase
{
    public function testEveryTableWithAWorkspaceColumnIsClassified(): void
    {
        $eraser = $this->service(PrivacyDatabaseEraser::class);

        self::assertSame(
            [],
            $eraser->unclassifiedWorkspaceTables(),
            'Classify these tables in PrivacyDatabaseEraser (purged or retained).',
        );
    }
}
