<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class OpenApiRouteDriftTest extends TestCase
{
    public function testOpenApiDocumentsMatchRoutedOperations(): void
    {
        $root = dirname(__DIR__, 3);
        $command = escapeshellarg(PHP_BINARY)
            . ' '
            . escapeshellarg($root . '/bin/sync-openapi-routes.php')
            . ' --check 2>&1';
        exec($command, $output, $exitCode);

        self::assertSame(0, $exitCode, implode("\n", $output));
    }

    public function testOpenApiVersionsIdentifyTheRelease(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['openapi.json', 'admin-openapi.json'] as $filename) {
            $document = json_decode(
                (string) file_get_contents($root . '/docs/' . $filename),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            self::assertSame('4.1.1', $document['info']['version'] ?? null);
            self::assertIsArray(
                $document['x-avatawork-route-inventory'] ?? null
            );
        }
    }
}
