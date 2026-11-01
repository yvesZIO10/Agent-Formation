<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The scope trigger builds Alpine expressions by string concatenation, so a
 * template that compiles happily can still emit a handler the browser refuses.
 * These render the real thing and read the attributes back.
 */
final class AccessScopeTriggerTemplateTest extends TestCase
{
    public function testAHostWithItsOwnPanelKeepsItsOpenCallIntact(): void
    {
        $html = $this->render([
            'resource_type' => 'work_folder',
            'resource_id_expression' => 'folder.id',
            'scope_expression' => 'folder.access?.scope',
            'on_click' => 'open()',
        ]);

        // `??` binds looser than `~` in Twig: inlining the fallback beside the
        // concatenation once produced `open()work_folder', folder.id)`, which
        // threw a SyntaxError and left the button dead.
        self::assertStringContainsString('@click="open()"', $html);
        self::assertStringNotContainsString("open()work_folder", $html);
    }

    public function testAHostWithoutItsOwnPanelOpensTheGlobalOne(): void
    {
        $html = $this->render([
            'resource_type' => 'assistant',
            'resource_id_expression' => 'assistant.id',
            'scope_expression' => 'assistant.access?.scope',
        ]);

        self::assertStringContainsString(
            '@click="window.openResourceAccessPanel(\'assistant\', assistant.id)"',
            $html,
        );
    }

    public function testTheLabelFollowsAScopeChangeUntilTheHostCatchesUp(): void
    {
        $html = $this->render([
            'resource_type' => 'work_folder',
            'resource_id_expression' => 'folder.id',
            'scope_expression' => 'folder.access?.scope',
        ]);

        self::assertStringContainsString('x-data="{ scopeOverride: null }"', $html);
        self::assertStringContainsString('(scopeOverride || folder.access?.scope)', $html);
    }

    public function testAHostThatRefreshesItsOwnDataDoesNotListenTwice(): void
    {
        $html = $this->render([
            'resource_type' => 'library_item',
            'resource_id_expression' => 'item.id',
            'scope_expression' => 'item.access?.scope',
            'track_updates' => false,
        ]);

        self::assertStringNotContainsString('scopeOverride', $html);
        self::assertStringNotContainsString('@resource-access-updated', $html);
        self::assertStringContainsString('item.access?.scope', $html);
    }

    public function testEveryScopeControlIsTheSameButton(): void
    {
        $html = $this->render([
            'resource_type' => 'work_folder',
            'resource_id_expression' => 'folder.id',
            'scope_expression' => 'folder.access?.scope',
        ]);

        // V5's audience chip.
        self::assertStringContainsString('class="button button-outline button-sm"', $html);
        foreach (['Only me', 'Members invited', 'Workspace'] as $label) {
            self::assertStringContainsString($label, $html);
        }
    }

    /** @param array<string,mixed> $context */
    private function render(array $context): string
    {
        $root = dirname(__DIR__, 3);
        $twig = new Environment(new FilesystemLoader($root . '/resources/views'), [
            'strict_variables' => false,
        ]);
        $twig->addFunction(new TwigFunction(
            'p__',
            static fn(string $context, string $message): string => $message,
        ));

        // Decoded, because an attribute is what the browser reads after entity
        // decoding, not the bytes Twig emitted.
        return html_entity_decode(
            $twig->render('snippets/access/scope-trigger.twig', $context),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        );
    }
}
