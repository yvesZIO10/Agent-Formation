<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class InstallationErrorSanitizationTest extends TestCase
{
    /**
     * @dataProvider installationHandlers
     */
    public function testInstallationHandlersNeverExposeThrowableMessages(
        string $file,
    ): void {
        $source = file_get_contents(
            dirname(__DIR__, 3)
                . '/src/Presentation/RequestHandlers/Installation/'
                . $file,
        );

        self::assertIsString($source);
        self::assertStringNotContainsString('->getMessage()', $source);
        self::assertStringNotContainsString(
            'new UnprocessableEntityException($',
            $source,
        );
    }

    /** @return iterable<string,array{string}> */
    public function installationHandlers(): iterable
    {
        foreach (
            [
            'DatabaseApi.php',
            'EnvApi.php',
            'SchemeApi.php',
            'UsersApi.php',
            'FinalizeApi.php',
            'ImportSeedsApi.php',
            'SeedsApi.php',
            'ListRequirementsApi.php',
            ] as $file
        ) {
            yield $file => [$file];
        }
    }
}
