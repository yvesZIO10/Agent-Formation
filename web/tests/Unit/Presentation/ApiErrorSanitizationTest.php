<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\HttpException;
use RuntimeException;

final class ApiErrorSanitizationTest extends TestCase
{
    public function testRequestHandlersNeverExposeCaughtExceptionMessages(): void
    {
        $root = dirname(__DIR__, 3)
            . '/src/Presentation/RequestHandlers';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $root,
                \FilesystemIterator::SKIP_DOTS,
            ),
        );
        $checked = 0;

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace(
                '\\',
                '/',
                substr($file->getPathname(), strlen($root)),
            );
            // The 5.1 connector failures: every exception it unwraps carries a
            // message written for the user (OAuth, sync, crypto, disabled),
            // never text the remote server chose.
            if (in_array($relative, ['/Api/Connectors/ConnectionFailures.php', '/App/Connectors/ConnectorCallbackRequestHandler.php'], true)) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            self::assertIsString($source, $relative);
            $source = preg_replace(
                '/\$this->logger(?:\?->|->)'
                    . '(?:debug|info|notice|warning|error|critical|alert|emergency)'
                    . '\s*\([^;]*\);/s',
                '',
                $source,
            );
            self::assertIsString($source, $relative);
            self::assertStringNotContainsString(
                '->getMessage()',
                $source,
                $relative . ' exposes an exception message outside a logger.',
            );
            ++$checked;
        }

        self::assertGreaterThan(100, $checked);
    }

    public function testAiProviderExceptionHasAStablePublicContract(): void
    {
        $providerError = new RuntimeException(
            'secret provider payload and internal URL',
        );
        $exception = new AiProviderException($providerError);

        self::assertSame(
            'The AI provider could not complete this request.',
            $exception->getMessage(),
        );
        self::assertSame('ai_provider_error', $exception->errorCode);
        self::assertSame(
            StatusCode::UNPROCESSABLE_ENTITY,
            $exception->statusCode,
        );
        self::assertSame($providerError, $exception->getPrevious());
        self::assertStringNotContainsString(
            'secret provider payload',
            $exception->getMessage(),
        );
    }

    public function testCheckoutNeverUsesAnExceptionAsItsPublicMessage(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
                . '/src/Presentation/RequestHandlers/Api/Billing/'
                . 'CheckoutRequestHandler.php',
        );

        self::assertIsString($source);
        self::assertStringContainsString(
            "errorCode: 'payment_gateway_error'",
            $source,
        );
        self::assertStringContainsString(
            "message: 'Payment could not be started.'",
            $source,
        );
        self::assertStringNotContainsString(
            "new UnprocessableEntityException(\n"
                . '                    previous:',
            $source,
        );
    }

    public function testHttpExceptionNeverInheritsItsPublicMessage(): void
    {
        $internal = new RuntimeException('internal database connection string');

        $unprocessable = new HttpException(previous: $internal);
        $notFound = new HttpException(
            statusCode: StatusCode::NOT_FOUND,
            previous: $internal,
        );

        self::assertSame(
            'Request could not be processed.',
            $unprocessable->getMessage(),
        );
        self::assertSame('Resource not found.', $notFound->getMessage());
        self::assertStringNotContainsString(
            $internal->getMessage(),
            $unprocessable->getMessage(),
        );
        self::assertStringNotContainsString(
            $internal->getMessage(),
            $notFound->getMessage(),
        );
    }
}
