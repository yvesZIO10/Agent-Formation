<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class AssistantCategoryPresentationTest extends TestCase
{
    public function testCategoryFormUsesAvataworkChecksForBothTargets(): void
    {
        $template = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/admin/category.twig'
        );

        self::assertIsString($template);
        self::assertStringContainsString(
            'x-model="model.is_for_promptkit"',
            $template
        );
        self::assertStringContainsString(
            'x-model="model.is_for_assistants"',
            $template
        );
        self::assertStringContainsString('ti-square-rounded', $template);
        self::assertStringContainsString(
            'ti-square-rounded-check-filled',
            $template
        );
    }

    public function testAssistantFormsAndCatalogUseAssistantCategories(): void
    {
        $appTemplate = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/app/assistant.twig'
        );
        $catalog = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/app/assistants.twig'
        );
        $script = file_get_contents(
            dirname(__DIR__, 3) . '/resources/assets/js/app/assistant.js'
        );

        self::assertIsString($appTemplate);
        self::assertIsString($catalog);
        self::assertIsString($script);
        self::assertStringContainsString(
            'x-model="model.category_id"',
            $appTemplate
        );
        self::assertStringContainsString(
            "category_target: 'assistants'",
            $catalog
        );
        self::assertStringContainsString(
            "getCategoryList('assistants')",
            $script
        );
    }
}
