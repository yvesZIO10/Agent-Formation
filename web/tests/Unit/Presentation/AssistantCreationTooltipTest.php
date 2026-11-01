<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class AssistantCreationTooltipTest extends TestCase
{
    private string $template;

    protected function setUp(): void
    {
        $contents = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/app/assistant.twig'
        );

        self::assertIsString($contents);
        $this->template = $contents;
    }

    /**
     * V5 writes the guidance under each field as a `ul.info` list; the
     * Avatawork info-icon tooltips it replaced hid it behind a hover.
     */
    public function testSecondaryGuidanceUsesTheV5InfoList(): void
    {
        self::assertGreaterThanOrEqual(4, substr_count($this->template, '<ul class="info mt-2">'));
        self::assertStringContainsString('The description will be visible to anyone who uses this assistant.', $this->template);
        self::assertStringContainsString('Provide clear instructions for the assistant.', $this->template);
        self::assertStringContainsString('<template x-if="model.visibility == 2">', $this->template);
        self::assertStringContainsString('Users can always switch to a different model through the chat settings.', $this->template);
        self::assertStringNotContainsString('ti-info-square-rounded-filled', $this->template);
    }

    public function testAvatarUploadUsesTheV5BrowseButton(): void
    {
        // The avatar block is shared by the user, admin and agent editors.
        $avatar = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/snippets/forms/assistant-avatar.twig'
        );
        self::assertIsString($avatar);

        self::assertStringContainsString("{% include 'snippets/forms/assistant-avatar.twig'", $this->template);
        self::assertStringContainsString('avatar_ref: \'file\'', $this->template);
        self::assertStringContainsString(
            '<button type="button" class="w-full button button-sm button-dimmed sm:w-auto shrink-0" @click="$refs.{{ avatar_ref }}.click()">{{ p__(\'button\', \'Browse files\') }}</button>',
            $avatar
        );
        self::assertStringNotContainsString('icon-only', $this->template);
        self::assertStringNotContainsString('icon-only', $avatar);
    }

    public function testCriticalWarningsRemainVisible(): void
    {
        self::assertStringContainsString(
            '<strong class="text-content">{{ __(\'Important\') }}:</strong>',
            $this->template
        );
        self::assertStringContainsString(
            'Conversations with this assistant can potentially include part or all of the instructions you provide.',
            $this->template
        );
        self::assertStringContainsString(
            '<ul class="info mt-2" x-cloak x-show="unavailableRecommendedModel">',
            $this->template
        );
        self::assertStringContainsString(
            "The saved recommended model is no longer available in this workspace.",
            $this->template
        );
    }
}
