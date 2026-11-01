<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class PromptKitWorkFolderErrorSanitizationTest extends TestCase
{
    /**
     * @dataProvider sanitizedHandlers
     */
    public function testHandlersNeverExposeCaughtExceptionMessages(
        string $relativePath,
    ): void {
        $source = file_get_contents(
            dirname(__DIR__, 3)
                . '/src/Presentation/RequestHandlers/Api/'
                . $relativePath,
        );

        self::assertIsString($source);
        self::assertStringNotContainsString('->getMessage()', $source);
        self::assertStringNotContainsString('catch (Throwable', $source);
        self::assertStringNotContainsString('catch (\Throwable', $source);
    }

    /** @return iterable<string,array{string}> */
    public function sanitizedHandlers(): iterable
    {
        foreach (
            [
                'PromptKit/Templates/ComposeTemplatePromptRequestHandler.php',
                'WorkFolders/Links/CreateWorkFolderLinkRequestHandler.php',
                'WorkFolders/Links/UpdateWorkFolderLinkRequestHandler.php',
                'WorkFolders/Links/PreviewWorkFolderLinkAccessRequestHandler.php',
                'WorkFolders/Tasks/CreateWorkFolderTaskLinkRequestHandler.php',
            ] as $file
        ) {
            yield $file => [$file];
        }
    }
}
