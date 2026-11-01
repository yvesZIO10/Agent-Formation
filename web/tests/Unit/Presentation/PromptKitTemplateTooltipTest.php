<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class PromptKitTemplateTooltipTest extends TestCase
{
    /**
     * @dataProvider promptKitTemplates
     */
    public function testAiTooltipUsesHtmlAttributeEscapingOnly(string $template): void
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $template);

        self::assertIsString($contents);
        self::assertStringContainsString(
            'x-tooltip.raw="{{ __(\'Describe the PromptKit template with AI\') }}"',
            $contents
        );
        self::assertStringContainsString(
            'aria-label="{{ __(\'Describe the PromptKit template with AI\') }}"',
            $contents
        );
        self::assertStringNotContainsString(
            "__('Describe the PromptKit template with AI')|e('js')",
            $contents
        );
    }

    /**
     * @dataProvider promptKitTemplates
     */
    public function testPromptKitGuidanceIsWrittenOutAndUploadIsAV5FileImport(string $template): void
    {
        $root = dirname(__DIR__, 3);
        $contents = file_get_contents($root . '/' . $template);
        $dropzone = file_get_contents($root . '/resources/views/snippets/promptkit/output-templates-dropzone.twig');

        self::assertIsString($contents);
        self::assertIsString($dropzone);
        self::assertStringContainsString('<li>{{ recommended_model_help }}</li>', $contents);
        self::assertStringNotContainsString('ti-info-square-rounded-filled', $contents);
        self::assertStringNotContainsString('icon-only', $contents);

        // Both pages share V5's file import: a dashed box to click and the
        // page-wide <x-dropzone>, with the guidance written out as `ul.info`.
        self::assertStringContainsString('snippets/promptkit/output-templates-dropzone.twig', $contents);
        self::assertStringContainsString('<x-dropzone>', $dropzone);
        self::assertStringContainsString('<ul class="info">', $dropzone);
        self::assertStringNotContainsString('ti-info-square-rounded-filled', $dropzone);
        self::assertStringContainsString(
            'aria-label="{{ __(\'Add PromptKit output templates\') }}"',
            $dropzone
        );
    }

    /**
     * @dataProvider promptKitTemplates
     */
    public function testIconAndPromptGuidanceRemainVisible(string $template): void
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $template);

        self::assertIsString($contents);
        self::assertStringContainsString(
            '<a href="https://tabler-icons.io/" target="_blank" rel="noreferrer"',
            $contents
        );
        self::assertStringContainsString(
            "__('Include SVG source code or name of the any icon from %s', link)|raw",
            $contents
        );
        self::assertStringContainsString(
            "__('Click the AI icon if you prefer describing the need in natural language.')",
            $contents
        );
        self::assertStringContainsString('<li>{{ prompt_source_help }}</li>', $contents);
        self::assertStringNotContainsString('x-tooltip.raw="{{ icon_help }}"', $contents);
        self::assertStringNotContainsString('x-tooltip.raw="{{ prompt_source_help }}"', $contents);
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function promptKitTemplates(): iterable
    {
        yield 'creation page' => ['resources/views/templates/app/promptkit-template-create.twig'];
        yield 'editing page' => ['resources/views/templates/app/promptkit-template.twig'];
    }

    public function testCreationPageShowsPersistentProgressFeedback(): void
    {
        $root = dirname(__DIR__, 3);
        $template = (string) file_get_contents(
            $root . '/resources/views/templates/app/promptkit-template-create.twig'
        );
        $script = (string) file_get_contents(
            $root . '/resources/assets/js/app/promptkit-template-create.js'
        );

        self::assertStringContainsString('data-testid="promptkit-creation-progress"', $template);
        self::assertStringContainsString('aria-live="polite"', $template);
        self::assertStringContainsString('creationStatusLabel()', $template);
        self::assertStringContainsString("creationStage: 'idle'", $script);
        self::assertStringContainsString("this.creationStage = 'saving'", $script);
        self::assertStringContainsString("this.creationStage = 'opening'", $script);
    }

    /**
     * The Writer now opens a conversation (preset wizard -> chat) instead of
     * generating documents, so generated text reaches the Editor from a chat
     * message. The Editor document must be created server side before opening.
     */
    public function testChatCreatesAnEditorDocumentFromGeneratedContentBeforeOpening(): void
    {
        $root = dirname(__DIR__, 3);
        $script = (string) file_get_contents(
            $root . '/resources/assets/js/app/chat.js'
        );
        $handler = (string) file_get_contents(
            $root . '/src/Presentation/RequestHandlers/Api/Editor/CreateEditorDocumentFromMessageRequestHandler.php'
        );

        self::assertStringContainsString('openMessageInEditor(message) {', $script);
        self::assertStringContainsString("api.post('/editor/documents/from-message', { message_id: message.id })", $script);
        self::assertStringContainsString('window.location.href = `/app/editor/${response.data.id}`', $script);
        self::assertStringContainsString("#[Route(path: '/from-message', method: RequestMethod::POST)]", $handler);
    }

    public function testClientPresentationUsesOneCommentControlWithAnIntegratedCount(): void
    {
        // The presentation's controls live in its V5 head bar partial.
        $template = (string) file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/snippets/head/client-presentation.twig'
        );

        self::assertStringNotContainsString("__('Commentaires ouverts')", $template);
        self::assertStringContainsString('x-text="openComments > 99 ? \'99+\' : openComments"', $template);
        self::assertStringContainsString(
            '$refs.presentationCommentsMenu.toggleAttribute(\'data-open\')',
            $template
        );
    }
}
