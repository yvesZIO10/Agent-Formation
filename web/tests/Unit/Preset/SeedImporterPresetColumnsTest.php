<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use PHPUnit\Framework\TestCase;

/**
 * Version 5 writes starter templates with raw SQL, and its column for a
 * preset's recommended model is `model`. Avatawork already had that column as
 * `default_model` (the entity maps V5's property onto it), so a raw `model`
 * key makes every template import fail with "Unknown column 'model'". Found by
 * importing the seeds into a migrated database on 2026-09-18.
 */
final class SeedImporterPresetColumnsTest extends TestCase
{
    public function testPresetRowsUseAvataworksRecommendedModelColumn(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Preset/Infrastructure/Services/SeedImporter.php');
        self::assertIsString($source);

        self::assertStringContainsString("'default_model' => \$row['model'] ?? null", $source);
        self::assertDoesNotMatchRegularExpression("/^\\s*'model'\\s*=>/m", $source);
    }
}
