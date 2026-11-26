<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class BrowserSessionContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
    }

    public function testRuntimeFrontendNeverPersistsOrReceivesJwt(): void
    {
        $paths = [
            $this->root . '/resources/assets/js',
            $this->root . '/resources/views',
        ];

        foreach ($this->files($paths) as $file) {
            $contents = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(
                '/localStorage\s*\.\s*setItem\s*\(\s*[\'\"]jwt[\'\"]|'
                . 'searchParams\s*\.\s*get\s*\(\s*[\'\"]jwt[\'\"]|'
                . '[?&]jwt=|response\.data\.jwt/i',
                $contents,
                $file . ' exposes a browser JWT.'
            );
        }

        $response = $this->read(
            'src/Presentation/Response/Api/Auth/AuthResponse.php'
        );
        self::assertStringNotContainsString("['jwt'", $response);
        self::assertStringContainsString("'Cache-Control' => 'no-store'", $response);
    }

    public function testBrowserApiUsesCookieCsrfInsteadOfBearerStorage(): void
    {
        $api = $this->read('resources/assets/js/product/lib.js');

        self::assertStringContainsString('getCsrfToken()', $api);
        self::assertStringContainsString("'X-CSRF-Token'", $api);
        self::assertStringContainsString("credentials: 'same-origin'", $api);
        self::assertStringNotContainsString("headers['Authorization']", $api);
    }

    public function testLogoutIsPostOnly(): void
    {
        $handler = $this->read(
            'src/Presentation/RequestHandlers/LogoutRequestHandler.php'
        );

        self::assertStringContainsString('RequestMethod::POST', $handler);
        self::assertStringNotContainsString('RequestMethod::GET', $handler);
        self::assertStringContainsString('revokeSessions()', $handler);
    }

    /** @param string[] $roots @return \Generator<int, string> */
    private function files(array $roots): \Generator
    {
        foreach ($roots as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $root,
                    \FilesystemIterator::SKIP_DOTS
                )
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && preg_match('/\.(?:js|jsx|twig)$/', $file->getFilename())) {
                    yield $file->getPathname();
                }
            }
        }
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->root . '/' . $path);
    }
}
