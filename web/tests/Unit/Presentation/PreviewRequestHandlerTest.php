<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use Plugin\Infrastructure\ThemePreviewResolver;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\PreviewRequestHandler;
use PHPUnit\Framework\TestCase;

final class PreviewRequestHandlerTest extends TestCase
{
    public function testItSetsASecureCookieForARegisteredTheme(): void
    {
        $handler = new PreviewRequestHandler($this->resolver());
        $request = (new ServerRequest())->withQueryParams([
            'theme' => 'avatawork/default',
        ]);

        $response = $handler->handle($request);
        $cookie = $response->getHeaderLine('Set-Cookie');

        self::assertSame('/', $response->getHeaderLine('Location'));
        self::assertStringContainsString('preview=avatawork%2Fdefault', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=lax', $cookie);
    }

    /** @dataProvider invalidThemeProvider */
    public function testItRejectsAnUnregisteredOrUnsafeTheme(string $theme): void
    {
        $handler = new PreviewRequestHandler($this->resolver());
        $request = (new ServerRequest())->withQueryParams(['theme' => $theme]);

        try {
            $handler->handle($request);
            self::fail('An unsafe preview theme was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::BAD_REQUEST, $exception->statusCode);
            self::assertSame('theme', $exception->param);
            self::assertSame('Invalid theme preview.', $exception->getMessage());
        }
    }

    public static function invalidThemeProvider(): array
    {
        return [
            'traversal' => ['../../packages/avatawork/default'],
            'encoded traversal' => ['%2e%2e/%2e%2e/packages'],
            'plugin' => ['avatawork/loops'],
            'missing' => ['avatawork/missing'],
        ];
    }

    private function resolver(): ThemePreviewResolver
    {
        return new ThemePreviewResolver(
            dirname(__DIR__, 3) . '/extra/extensions'
        );
    }
}
