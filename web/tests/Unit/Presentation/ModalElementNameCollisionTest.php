<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

/**
 * `window.modal.open(name)` resolves a `<modal-element name="…">` through a
 * single global `document.querySelector`, so two elements sharing a name always
 * silently pick the first one in DOM order.
 *
 * The chat component now runs twice on one page — the Chat itself plus the
 * floating side-discussion panel — and both render the same modal set. Every
 * name in that set therefore goes through `modalName()`, which prefixes it per
 * instance. A modal added later with a bare `name="…"` would reintroduce the
 * bug that made "Changer de modèle" open the host studio's generation
 * parameters, so this fails on the declaration rather than on a screenshot.
 */
final class ModalElementNameCollisionTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../resources/views';

    /**
     * Deliberately page-level rather than per-instance: it carries its own
     * x-data, edits the user's tool preferences, and models.twig opens it
     * without a chat scope to call modalName() from.
     */
    private const PAGE_LEVEL = ['supercharged'];

    /**
     * @return list<array{string,string}>
     */
    public static function chatSurfaces(): array
    {
        return [
            'shared modal set' => ['shared modal set', self::ROOT . '/snippets/chat/modals.twig'],
            'chat page' => ['chat page', self::ROOT . '/templates/app/chat.twig'],
            'floating panel' => ['floating panel', self::ROOT . '/snippets/chat/floating-widget.twig'],
            'composer' => ['composer', self::ROOT . '/snippets/chat/composer.twig'],
            'attachment stack' => ['attachment stack', self::ROOT . '/snippets/chat/attachment-stack.twig'],
            'memory modal' => ['memory modal', self::ROOT . '/snippets/chat/save-memory-output-modal.twig'],
        ];
    }

    /**
     * @dataProvider chatSurfaces
     */
    public function testEveryChatModalIsScopedToItsInstance(string $label, string $path): void
    {
        self::assertFileExists($path);

        $source = (string) file_get_contents($path);

        preg_match_all('/<modal-element\s+name="([^"]+)"/', $source, $matches);
        $static = array_values(array_diff($matches[1], self::PAGE_LEVEL));

        self::assertSame(
            [],
            $static,
            sprintf(
                '%s declares %s with a literal name. Two chat instances would '
                    . 'answer to it and window.modal.open() would resolve to '
                    . 'whichever renders first. Use :name="modalName(\'…\')".',
                $label,
                implode(', ', $static),
            ),
        );
    }

    /**
     * @dataProvider chatSurfaces
     */
    public function testEveryChatModalIsOpenedThroughTheSameHelper(
        string $label,
        string $path,
    ): void {
        $source = (string) file_get_contents($path);

        preg_match_all("/modal\.open\('([^']+)'\)/", $source, $matches);
        $bare = array_values(array_diff(
            $matches[1],
            self::PAGE_LEVEL,
            // Owned by the layout, not by any chat instance.
            ['usage-credits'],
        ));

        self::assertSame(
            [],
            $bare,
            sprintf(
                '%s opens %s by literal name while its declaration is scoped, '
                    . 'so the two can never match.',
                $label,
                implode(', ', $bare),
            ),
        );
    }

    public function testTheSharedSetStillDeclaresTheModalsTheChatNeeds(): void
    {
        $source = (string) file_get_contents(
            self::ROOT . '/snippets/chat/modals.twig'
        );

        preg_match_all("/modalName\('([^']+)'\)/", $source, $matches);
        $declared = array_unique($matches[1]);

        foreach (
            [
            // V5 has no attachments modal (the pile opens in place) and the
            // Chat page's delete confirmation is V5's page-level delete-modal.
            'models',
            'chat-options',
            'assistant-list-modal',
            'work-folder-context',
            ] as $name
        ) {
            self::assertContains(
                $name,
                $declared,
                $name . ' disappeared from the chat modal set.',
            );
        }
    }

    /**
     * The Chat page renders Supercharged itself, so the panel hosted on it must
     * not render a second one under the same unprefixed name.
     */
    public function testTheFloatingPanelDefersSuperchargedToItsHost(): void
    {
        $panel = (string) file_get_contents(
            self::ROOT . '/snippets/chat/floating-widget.twig'
        );

        self::assertStringContainsString('chat_skip_supercharged', $panel);

        $shared = (string) file_get_contents(
            self::ROOT . '/snippets/chat/modals.twig'
        );

        self::assertStringContainsString(
            '{% if not (chat_skip_supercharged|default(false)) %}',
            $shared,
        );
    }
}
