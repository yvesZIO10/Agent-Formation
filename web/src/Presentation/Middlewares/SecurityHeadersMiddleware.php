<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Presentation\Security\TrustedProxies;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /**
     * One year, subdomains included. No "preload" until the acquirer decides
     * (US-032): preload is close to irreversible.
     */
    private const HSTS = 'max-age=31536000; includeSubDomains';

    private const CSP_ENFORCED = [
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self'",
    ];

    private const CSP_REPORT_ONLY = [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self'",
        "script-src 'self' 'unsafe-inline' 'unsafe-eval' https:",
        "style-src 'self' 'unsafe-inline' https:",
        "img-src 'self' data: blob: https:",
        "font-src 'self' data: https:",
        "connect-src 'self' blob: https: wss:",
        "media-src 'self' data: blob: https:",
        "worker-src 'self' blob:",
        "frame-src 'self' https:",
        'report-uri /security/csp-report',
        'report-to csp-endpoint',
    ];

    public function __construct(
        private ?TrustedProxies $proxies = null,
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $response = $handler->handle($request);

        // Browsers ignore HSTS received over plain HTTP, and sending it there
        // would only advertise a misconfiguration: emit it on HTTPS only,
        // as seen directly or through a trusted reverse proxy (US-031).
        if ($this->isHttps($request)) {
            $response = $response->withHeader('Strict-Transport-Security', self::HSTS);
        }

        $path = $request->getUri()->getPath();
        $isEmbeddableDemo = str_starts_with($path, '/w/')
            && (($request->getQueryParams()['embed'] ?? '') === '1');

        $cspReportOnly = self::CSP_REPORT_ONLY;
        $cspEnforced = self::CSP_ENFORCED;
        if ($isEmbeddableDemo) {
            $cspReportOnly = array_map(
                static fn(string $d): string => $d === "frame-ancestors 'self'" ? 'frame-ancestors *' : $d,
                $cspReportOnly,
            );
            $cspEnforced = array_map(
                static fn(string $d): string => $d === "frame-ancestors 'self'" ? 'frame-ancestors *' : $d,
                $cspEnforced,
            );
        }

        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader(
                'Permissions-Policy',
                'camera=(self), display-capture=(self), geolocation=(), microphone=(self), payment=(self), usb=()'
            )
            ->withHeader(
                'Content-Security-Policy-Report-Only',
                implode('; ', $cspReportOnly)
            )
            ->withHeader(
                'Reporting-Endpoints',
                'csp-endpoint="/security/csp-report"'
            );

        if (!$isEmbeddableDemo) {
            $response = $response->withHeader('X-Frame-Options', 'SAMEORIGIN');
        }

        if (!$response->hasHeader('Referrer-Policy')) {
            $response = $response->withHeader(
                'Referrer-Policy',
                'strict-origin-when-cross-origin'
            );
        }

        if (!$response->hasHeader('Content-Security-Policy')) {
            $response = $response->withHeader(
                'Content-Security-Policy',
                implode('; ', $cspEnforced)
            );
        }

        return $response;
    }

    /**
     * HTTPS as terminated here (HTTPS server variable) or by a proxy listed
     * in TRUSTED_PROXY_IPS announcing it. The request URI scheme is not used:
     * it may have been derived from forwarding headers under a looser policy.
     */
    private function isHttps(ServerRequestInterface $request): bool
    {
        $server = $request->getServerParams();
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }

        $peer = (string) ($server['REMOTE_ADDR'] ?? '');
        if ($peer === '' || !($this->proxies ??= new TrustedProxies())->trusts($peer)) {
            return false;
        }

        return $this->forwardedProtocol($request) === 'https';
    }

    /**
     * The protocol as the trusted proxy saw it. Each proxy appends its own
     * token, so the trusted proxy's is the rightmost one; the leftmost may
     * have been written by the client (C2-17).
     */
    private function forwardedProtocol(ServerRequestInterface $request): ?string
    {
        $forwardedProto = trim($request->getHeaderLine('X-Forwarded-Proto'));
        if ($forwardedProto !== '') {
            $tokens = explode(',', $forwardedProto);

            return strtolower(trim((string) end($tokens)));
        }

        // RFC 7239: Forwarded: for=203.0.113.60;proto=https;by=203.0.113.43
        $elements = explode(',', $request->getHeaderLine('Forwarded'));
        $forwarded = strtolower(trim((string) end($elements)));
        if ($forwarded === '') {
            return null;
        }
        foreach (explode(';', $forwarded) as $directive) {
            [$name, $value] = array_pad(explode('=', trim($directive), 2), 2, '');
            if ($name === 'proto') {
                return trim($value, '"');
            }
        }

        return null;
    }
}
