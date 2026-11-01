<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\Options\SavePwaConfig;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class PwaSourceOfTruthTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
    }

    public function testManifestHasStableIdentityAndValidIcons(): void
    {
        $manifest = json_decode(
            (string) file_get_contents($this->root . '/public/app.webmanifest'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertSame('Agent-Formation', $manifest['name']);
        self::assertSame('Agent-Formation', $manifest['short_name']);
        self::assertSame('/app', $manifest['id']);
        self::assertSame('/', $manifest['scope']);
        self::assertSame('/app', $manifest['start_url']);
        self::assertCount(3, $manifest['icons']);

        $purposes = [];
        foreach ($manifest['icons'] as $icon) {
            self::assertMatchesRegularExpression(
                '#^/assets/favicon[^/]*\.[a-f0-9]{8}\.(?:png|svg)$#',
                $icon['src']
            );
            self::assertSame('image/png', $icon['type']);
            $path = $this->root . '/resources/static' . $icon['src'];
            self::assertFileExists($path);
            preg_match('/\.([a-f0-9]{8})\.(?:png|svg)$/', $icon['src'], $hash);
            self::assertSame(
                $hash[1],
                substr((string) hash_file('sha256', $path), 0, 8)
            );
            $size = getimagesize($path);
            self::assertIsArray($size);
            self::assertSame($icon['sizes'], $size[0] . 'x' . $size[1]);
            $purposes[] = $icon['purpose'];
        }

        self::assertContains('maskable', $purposes);
    }

    public function testAdminCanToggleButCannotMutateReleaseManifest(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::exactly(2))->method('validate');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch');
        $handler = new SavePwaConfig($validator, $dispatcher);

        $response = $handler->handle(
            (new ServerRequest())->withParsedBody([
                'pwa' => ['is_enabled' => '1'],
            ])
        );
        self::assertSame(204, $response->getStatusCode());

        $this->expectException(UnprocessableEntityException::class);
        $handler->handle(
            (new ServerRequest())->withParsedBody([
                'pwa' => [
                    'is_enabled' => '1',
                    'name' => 'Historical product',
                ],
            ])
        );
    }

    public function testManifestMimetypeAndCachePolicyAreExplicit(): void
    {
        $htaccess = (string) file_get_contents($this->root . '/public/.htaccess');
        $handler = (string) file_get_contents(
            $this->root
            . '/src/Presentation/RequestHandlers/Admin/Api/Options/SavePwaConfig.php'
        );

        self::assertStringContainsString(
            'AddType application/manifest+json .webmanifest',
            $htaccess
        );
        self::assertStringContainsString('max-age=0, must-revalidate', $htaccess);
        self::assertStringContainsString('max-age=31536000, immutable', $htaccess);
        self::assertStringNotContainsString('file_put_contents', $handler);
        self::assertStringNotContainsString('CdnInterface', $handler);
    }
}
