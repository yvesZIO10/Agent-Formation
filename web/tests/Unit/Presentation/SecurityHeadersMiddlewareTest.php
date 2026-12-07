<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Security\TrustedProxies;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    public function testItAddsBrowserSecurityHeadersWithoutReplacingTheResponse(): void
    {
        $expected = (new Response())->withHeader('X-Application-Test', 'preserved');
        $handler = new class ($expected) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = (new SecurityHeadersMiddleware())->process(
            new ServerRequest(),
            $handler
        );

        self::assertSame('preserved', $response->getHeaderLine('X-Application-Test'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame(
            'strict-origin-when-cross-origin',
            $response->getHeaderLine('Referrer-Policy')
        );
        self::assertStringContainsString(
            'camera=(self)',
            $response->getHeaderLine('Permissions-Policy')
        );
        self::assertStringContainsString(
            'display-capture=(self)',
            $response->getHeaderLine('Permissions-Policy')
        );

        self::assertFalse($response->hasHeader('Content-Security-Policy-Report-Only'));
        $enforced = $response->getHeaderLine('Content-Security-Policy');
        self::assertStringContainsString("default-src 'self'", $enforced);
        self::assertStringContainsString("base-uri 'self'", $enforced);
        self::assertStringContainsString("object-src 'none'", $enforced);
        self::assertStringContainsString("frame-ancestors 'self'", $enforced);
        self::assertStringContainsString("form-action 'self'", $enforced);
        self::assertStringContainsString("connect-src 'self' blob: https: wss:", $enforced);
        self::assertStringContainsString(
            'report-uri /security/csp-report',
            $enforced
        );
        self::assertSame(
            'csp-endpoint="/security/csp-report"',
            $response->getHeaderLine('Reporting-Endpoints')
        );
        self::assertTrue($response->hasHeader('Content-Security-Policy'));
    }

    public function testHttpsEnforcedCspNeverAllowsCleartextWsOrLocalHttpMediaOrigin(): void
    {
        $middleware = new SecurityHeadersMiddleware(null, 'http://127.0.0.1:8333');
        $request = (new ServerRequest(['HTTPS' => 'on']))
            ->withUri(new \Laminas\Diactoros\Uri('https://app.demobox.example/app'));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        $response = $middleware->process($request, $handler);
        $csp = $response->getHeaderLine('Content-Security-Policy');

        self::assertStringNotContainsString(' ws:', $csp);
        self::assertStringNotContainsString('http://127.0.0.1:8333', $csp);
    }

    public function testLocalHttpAllowsConfiguredLocalMediaOriginAndWs(): void
    {
        $middleware = new SecurityHeadersMiddleware(null, 'http://127.0.0.1:8333');
        $request = (new ServerRequest())
            ->withUri(new \Laminas\Diactoros\Uri('http://127.0.0.1:8000/app'));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        $response = $middleware->process($request, $handler);
        $csp = $response->getHeaderLine('Content-Security-Policy');

        self::assertStringContainsString("connect-src 'self' blob: https: wss: ws: http://127.0.0.1:8333", $csp);
        self::assertStringContainsString("media-src 'self' data: blob: https: http://127.0.0.1:8333", $csp);
    }

    public function testEmbeddablePublicWebinarRelaxesFrameAncestorsOnly(): void
    {
        $middleware = new SecurityHeadersMiddleware();
        $request = (new ServerRequest(['HTTPS' => 'on']))
            ->withUri(new \Laminas\Diactoros\Uri('https://app.demobox.example/w/demo?embed=1'))
            ->withQueryParams(['embed' => '1']);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        $response = $middleware->process($request, $handler);

        self::assertFalse($response->hasHeader('X-Frame-Options'));
        self::assertStringContainsString('frame-ancestors *', $response->getHeaderLine('Content-Security-Policy'));
    }

    public function testItPreservesStricterHandlerPolicies(): void
    {
        $expected = (new Response())
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'none'; frame-ancestors 'none'",
            );
        $handler = new class ($expected) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = (new SecurityHeadersMiddleware())->process(
            new ServerRequest(),
            $handler,
        );

        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame(
            "default-src 'none'; frame-ancestors 'none'",
            $response->getHeaderLine('Content-Security-Policy'),
        );
    }

    public function testApachePolicyMatchesApplicationCapturePermissions(): void
    {
        $htaccess = file_get_contents(
            dirname(__DIR__, 3) . '/public/.htaccess',
        );

        self::assertIsString($htaccess);
        self::assertStringContainsString('camera=(self)', $htaccess);
        self::assertStringContainsString('display-capture=(self)', $htaccess);
        self::assertStringContainsString('microphone=(self)', $htaccess);
        self::assertStringNotContainsString('camera=()', $htaccess);
    }

    private const HSTS = 'max-age=31536000; includeSubDomains';

    public function testHstsIsNotSentOverPlainHttp(): void
    {
        $response = $this->respond(['REMOTE_ADDR' => '198.51.100.7']);

        self::assertFalse($response->hasHeader('Strict-Transport-Security'));
    }

    public function testHstsIsSentWhenTlsIsTerminatedHere(): void
    {
        $response = $this->respond(['REMOTE_ADDR' => '198.51.100.7', 'HTTPS' => 'on']);

        self::assertSame(self::HSTS, $response->getHeaderLine('Strict-Transport-Security'));
    }

    public function testHttpsOffIsPlainHttp(): void
    {
        $response = $this->respond(['REMOTE_ADDR' => '198.51.100.7', 'HTTPS' => 'off']);

        self::assertFalse($response->hasHeader('Strict-Transport-Security'));
    }

    public function testForwardedProtocolIsHonouredFromATrustedProxyOnly(): void
    {
        $trusted = new TrustedProxies(['10.0.0.0/8']);
        $headers = ['X-Forwarded-Proto' => 'https'];

        self::assertSame(
            self::HSTS,
            $this->respond(['REMOTE_ADDR' => '10.1.2.3'], $headers, $trusted)
                ->getHeaderLine('Strict-Transport-Security'),
        );
        self::assertFalse(
            $this->respond(['REMOTE_ADDR' => '198.51.100.7'], $headers, $trusted)
                ->hasHeader('Strict-Transport-Security'),
            'an untrusted peer cannot claim HTTPS',
        );
        self::assertFalse(
            $this->respond(['REMOTE_ADDR' => '10.1.2.3'], $headers, new TrustedProxies([]))
                ->hasHeader('Strict-Transport-Security'),
            'without TRUSTED_PROXY_IPS nobody is trusted, not even private addresses',
        );
        self::assertFalse(
            $this->respond(['REMOTE_ADDR' => '10.1.2.3'], ['X-Forwarded-Proto' => 'http'], $trusted)
                ->hasHeader('Strict-Transport-Security'),
        );
    }

    /**
     * C2-17: the trusted proxy appends its token, so the rightmost one is
     * read. Before this correction the leftmost token, which the client can
     * write, decided.
     */
    public function testTheProtocolOfTheTrustedProxyIsTheRightmostToken(): void
    {
        $trusted = new TrustedProxies(['10.0.0.0/8']);
        $peer = ['REMOTE_ADDR' => '10.1.2.3'];

        self::assertFalse(
            $this->respond($peer, ['X-Forwarded-Proto' => 'https, http'], $trusted)
                ->hasHeader('Strict-Transport-Security'),
            'a client claiming https ahead of the proxy gains nothing',
        );
        self::assertSame(
            self::HSTS,
            $this->respond($peer, ['X-Forwarded-Proto' => 'http, https'], $trusted)
                ->getHeaderLine('Strict-Transport-Security'),
        );
        self::assertSame(
            self::HSTS,
            $this->respond($peer, ['X-Forwarded-Proto' => 'HTTP , HTTPS '], $trusted)
                ->getHeaderLine('Strict-Transport-Security'),
        );
        self::assertFalse(
            $this->respond($peer, ['Forwarded' => 'proto=https;for=198.51.100.17, proto=http;by=10.1.2.3'], $trusted)
                ->hasHeader('Strict-Transport-Security'),
            'the same rule applies to the RFC 7239 header',
        );
    }

    public function testRfc7239ForwardedHeaderIsHonouredFromATrustedProxy(): void
    {
        $trusted = new TrustedProxies(['10.0.0.0/8']);

        self::assertSame(
            self::HSTS,
            $this->respond(
                ['REMOTE_ADDR' => '10.1.2.3'],
                ['Forwarded' => 'for=198.51.100.17, for=203.0.113.60;proto=https;by=10.1.2.3'],
                $trusted,
            )->getHeaderLine('Strict-Transport-Security'),
        );
        self::assertFalse(
            $this->respond(['REMOTE_ADDR' => '10.1.2.3'], ['Forwarded' => 'for=203.0.113.60;proto=http'], $trusted)
                ->hasHeader('Strict-Transport-Security'),
        );
    }

    public function testHstsCarriesNoPreloadDirectiveUntilDecided(): void
    {
        $response = $this->respond(['HTTPS' => 'on']);

        self::assertStringNotContainsString('preload', $response->getHeaderLine('Strict-Transport-Security'));
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $headers
     */
    private function respond(array $server, array $headers = [], ?TrustedProxies $proxies = null): ResponseInterface
    {
        $request = new ServerRequest($server, [], null, 'GET', 'php://memory', $headers);
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        return (new SecurityHeadersMiddleware($proxies ?? new TrustedProxies([])))->process($request, $handler);
    }
}
