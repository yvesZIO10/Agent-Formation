<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use PHPUnit\Framework\TestCase;

final class WebIngestionErrorSanitizationTest extends TestCase
{
    /**
     * @dataProvider handlerCases
     */
    public function testHandlersDoNotExposeCaughtExceptionMessages(
        string $relativePath,
        string $errorCode,
    ): void {
        $source = file_get_contents(
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . $relativePath,
        );

        self::assertIsString($source);
        self::assertStringNotContainsString(
            '$exception->getMessage()',
            $source,
        );
        self::assertStringContainsString(
            "errorCode: '" . $errorCode . "'",
            $source,
        );
    }

    public function testMonitorCreationLetsUnexpectedFailuresReachTheGlobalMiddleware(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
                . '/src/Presentation/RequestHandlers/Api/WorkFolders/'
                . 'WebMonitors/CreateWorkFolderWebMonitorRequestHandler.php',
        );

        self::assertIsString($source);
        self::assertStringNotContainsString('catch (Throwable', $source);
        self::assertStringNotContainsString('use Throwable;', $source);
    }

    public function testUnknownCrawlAcceptanceReturnsPollableJob(): void
    {
        $root = dirname(__DIR__, 3);
        $admission = file_get_contents(
            $root . '/src/Ai/Application/Services/'
                . 'WebIngestionCrawlAdmissionService.php',
        );
        $handler = file_get_contents(
            $root . '/src/Presentation/RequestHandlers/Api/WorkFolders/'
                . 'WebImport/CrawlWorkFolderWebImportRequestHandler.php',
        );

        self::assertIsString($admission);
        self::assertIsString($handler);
        self::assertStringContainsString(
            'if ($this->isLaunchAcceptanceUnknown($job))',
            $admission,
        );
        self::assertStringContainsString(
            'return $job->isLaunching();',
            $admission,
        );
        self::assertStringContainsString(
            'StatusCode::ACCEPTED',
            $handler,
        );
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public function handlerCases(): iterable
    {
        yield 'preview' => [
            'src/Presentation/RequestHandlers/Api/WorkFolders/'
                . 'WebImport/PreviewWorkFolderWebImportRequestHandler.php',
            'web_provider_error',
        ];
        yield 'crawl' => [
            'src/Presentation/RequestHandlers/Api/WorkFolders/'
                . 'WebImport/CrawlWorkFolderWebImportRequestHandler.php',
            'web_provider_error',
        ];
        yield 'monitor' => [
            'src/Presentation/RequestHandlers/Api/WorkFolders/'
                . 'WebMonitors/CreateWorkFolderWebMonitorRequestHandler.php',
            'watch_invalid_configuration',
        ];
        yield 'monitor update' => [
            'src/Presentation/RequestHandlers/Api/WorkFolders/'
                . 'WebMonitors/UpdateWorkFolderWebMonitorRequestHandler.php',
            'watch_invalid_configuration',
        ];
    }
}
