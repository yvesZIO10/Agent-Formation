<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;

final class GenerationFeedbackMigrationContractTest extends TestCase
{
    public function testBothDriversCreateTheSamePrivacySafeTriageContract(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version44840.php') ?: '';
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version44840.php') ?: '';

        foreach ([$mysql, $sqlite] as $migration) {
            self::assertStringContainsString('generation_feedback', $migration);
            self::assertStringContainsString('UNIQ_GENERATION_FEEDBACK_ITEM_USER', $migration);
            self::assertStringContainsString('IDX_GENERATION_FEEDBACK_TRIAGE', $migration);
            self::assertStringContainsString('assignee_id', $migration);
            self::assertStringContainsString('ui_version', $migration);
            self::assertStringContainsString('error_code', $migration);
            self::assertStringNotContainsString('prompt LONGTEXT', $migration);
            self::assertStringNotContainsString('output_url', $migration);
            self::assertStringNotContainsString('provider_id', $migration);
        }
    }

    public function testPrivacyExportIncludesFeedbackWithoutProviderData(): void
    {
        $root = dirname(__DIR__, 3);
        $exporter = file_get_contents(
            $root . '/src/User/Infrastructure/Privacy/PrivacyDataExporter.php'
        ) ?: '';
        $categoryStart = strpos($exporter, "'generation_feedback' => [");
        $nextCategory = strpos($exporter, "'messages' => [", (int) $categoryStart);
        $category = substr($exporter, (int) $categoryStart, (int) $nextCategory - (int) $categoryStart);

        self::assertNotFalse($categoryStart);
        self::assertStringContainsString("'scope' => 'authored'", $category);
        self::assertStringContainsString("'error_code'", $category);
        self::assertStringNotContainsString("'prompt'", $category);
        self::assertStringNotContainsString("'output_url'", $category);
        self::assertStringNotContainsString("'external_id'", $category);
    }
}
