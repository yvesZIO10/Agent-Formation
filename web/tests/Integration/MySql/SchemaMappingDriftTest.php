<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;

/**
 * US-058 / US-059: the Doctrine mapping and the migrated MySQL schema are not
 * identical (tables driven by raw SQL, index names, column defaults). The
 * known differences are recorded in schema-drift-baseline.sql; this test
 * fails as soon as the difference changes, for instance when an entity gains
 * a column without its migration.
 *
 * To record a reviewed change:
 *   UPDATE_SCHEMA_DRIFT_BASELINE=1 vendor/bin/phpunit -c phpunit.mysql.xml --filter SchemaMappingDrift
 */
final class SchemaMappingDriftTest extends MySqlTestCase
{
    private const BASELINE = __DIR__ . '/schema-drift-baseline.sql';

    public function testMappingIsInternallyConsistent(): void
    {
        $errors = (new SchemaValidator($this->entityManager()))->validateMapping();

        self::assertSame([], $errors);
    }

    public function testDifferenceWithTheMigratedSchemaMatchesTheBaseline(): void
    {
        $entityManager = $this->entityManager();
        $statements = (new SchemaTool($entityManager))->getUpdateSchemaSql(
            $entityManager->getMetadataFactory()->getAllMetadata(),
        );
        sort($statements);

        if (getenv('UPDATE_SCHEMA_DRIFT_BASELINE') === '1') {
            file_put_contents(self::BASELINE, implode("\n", $statements) . "\n");
        }

        $expected = array_values(array_filter(
            explode("\n", (string) file_get_contents(self::BASELINE)),
            static fn (string $line): bool => $line !== '',
        ));

        self::assertSame(
            $expected,
            $statements,
            'The difference between the Doctrine mapping and the MySQL schema changed:'
            . ' add the missing migration, or record the reviewed difference in the baseline.',
        );
    }
}
