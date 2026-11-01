<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

/**
 * The merge with version 5 took the upstream route list, which no longer has
 * documents (Writer went) nor compositions (Composer went). Avatawork keeps
 * both, and every "Documents" / "Musique" card in the library led to a 404.
 */
final class LibraryViewRouteTest extends TestCase
{
    public function testEveryLibraryTemplateAvataworkKeepsIsRouted(): void
    {
        $root = dirname(__DIR__, 3);
        $handler = (string) file_get_contents($root . '/src/Presentation/RequestHandlers/App/LibraryView.php');
        self::assertMatchesRegularExpression('~/library/\[([a-z|-]+):view\]~', $handler);
        preg_match('~/library/\[([a-z|-]+):view\]~', $handler, $m);
        $routed = explode('|', $m[1]);

        foreach (['documents', 'compositions', 'artifacts', 'images', 'videos'] as $view) {
            self::assertContains($view, $routed, "library/$view is not routed");
            self::assertFileExists($root . "/resources/views/templates/app/library/$view.twig");
        }
    }
}
