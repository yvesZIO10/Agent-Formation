<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;

final class CoachFeatureVisibilityTemplateTest extends TestCase
{
    /**
     * @dataProvider coachTemplateProvider
     */
    public function testCoachTemplatesUseFalseSafeFeatureChecks(string $path): void
    {
        $contents = $this->read($path);

        self::assertStringNotContainsString(
            'option.features.coach.is_enabled|default(true)',
            $contents
        );
        self::assertStringNotContainsString(
            'workspace.subscription.plan.config.coach.is_enabled|default(true)',
            $contents
        );
        self::assertStringContainsString(
            'option.features.coach.is_enabled is defined ? option.features.coach.is_enabled : true',
            $contents
        );
        self::assertStringContainsString(
            'workspace.subscription.plan.config.coach.is_enabled is defined ? workspace.subscription.plan.config.coach.is_enabled : true',
            $contents
        );
        self::assertStringContainsString(
            'coach_enabled = coach_global_enabled and coach_plan_enabled',
            $contents
        );
    }

    public function testStudioToolsAreVersionFiveNavEntriesWithPlanLocks(): void
    {
        $contents = $this->read('resources/views/snippets/navigation.twig');

        // One nav entry per tool, as in Version 5: no grouped Studio menu.
        self::assertStringNotContainsString('studio_items', $contents);
        self::assertStringContainsString(
            "item.url != '/app/visual-studio' or visual_studio_global_enabled",
            $contents
        );
        // Tools the plan leaves out stay listed behind Version 5's lock.
        self::assertStringContainsString("'/app/visual-studio': visual_studio_plan_enabled", $contents);
        self::assertStringContainsString('}|filter(enabled => not enabled)|keys %}', $contents);
        self::assertStringContainsString('ti ti-lock group-hover:block', $contents);
        self::assertStringContainsString('Not included in your plan', $contents);
    }

    public function testVisualStudioNavigationUsesDedicatedFeatureFlag(): void
    {
        $contents = $this->read('src/Ai/Infrastructure/AiModuleBootstrapper.php');
        $visualStudioBlockStart = strpos($contents, "new Item(\r\n                '/app/visual-studio'");

        if ($visualStudioBlockStart === false) {
            $visualStudioBlockStart = strpos($contents, "new Item(\n                '/app/visual-studio'");
        }

        self::assertIsInt($visualStudioBlockStart);

        $guardBlock = substr($contents, max(0, $visualStudioBlockStart - 550), 550);

        self::assertStringContainsString('option.features.visual_studio.is_enabled', $guardBlock);
        self::assertStringNotContainsString('option.features.imagine.is_enabled', $guardBlock);
        self::assertStringNotContainsString('option.features.video.is_enabled', $guardBlock);
        self::assertStringNotContainsString('option.features.composer.is_enabled', $guardBlock);
    }

    public static function coachTemplateProvider(): iterable
    {
        yield 'main navigation' => ['resources/views/snippets/navigation.twig'];
        yield 'account head menu' => ['resources/views/sections/account/head.twig'];
        yield 'dashboard coach block' => ['resources/views/sections/dashboard/progression.twig'];
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);

        self::assertIsString($contents);

        return $contents;
    }
}
