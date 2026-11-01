<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class StoredXssContractTest extends TestCase
{
    public function testTwigTemplatesDoNotInterpretReactiveDataAsHtml(): void
    {
        foreach ($this->twigFiles() as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'x-html',
                $contents,
                $this->relativePath($path) . ' contains an unaudited HTML sink.'
            );
        }
    }

    /** @dataProvider textualBindingProvider */
    public function testUserControlledFieldsUseTextBindings(
        string $relativePath,
        string $binding,
    ): void {
        $contents = file_get_contents($this->root() . '/' . $relativePath);
        self::assertIsString($contents);
        self::assertStringContainsString('x-text="' . $binding, $contents);
    }

    public static function textualBindingProvider(): array
    {
        return [
            'document title' => [
                'resources/views/templates/app/library/documents.twig',
                'doc.title',
            ],
            'conversation title' => [
                'resources/views/templates/app/library/conversations.twig',
                'doc.title',
            ],
            'source title' => [
                'resources/views/templates/app/sources.twig',
                'item.title',
            ],
            'account memory' => [
                'resources/views/templates/app/settings/memories.twig',
                'memory.content',
            ],
            'affiliate bank requisites' => [
                'resources/views/templates/admin/affiliates/payout.twig',
                'payout.affiliate.bank_requisites',
            ],
        ];
    }

    /** @return list<string> */
    private function twigFiles(): array
    {
        $files = [];

        foreach (['resources/views', 'packages/avatawork/default'] as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $this->root() . '/' . $directory,
                    FilesystemIterator::SKIP_DOTS
                )
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'twig') {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }

    private function relativePath(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen($this->root()) + 1));
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
