<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Security;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use JsonException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Shared\Infrastructure\Security\RateLimitDecision;
use Throwable;

#[Middleware(ClientIpMiddleware::class)]
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/security/csp-report', method: RequestMethod::POST)]
final class CspReportRequestHandler implements RequestHandlerInterface
{
    private const MAX_BODY_BYTES = 16_384;
    private const MAX_REPORTS_PER_REQUEST = 10;

    public function __construct(
        private LoggerInterface $logger,
        private PersistentRateLimiter $rateLimiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $decision = $this->consumeRateLimit($request);
        if ($decision === null) {
            return $this->emptyResponse();
        }
        if (!$decision->allowed) {
            return $this->emptyResponse(
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $decision->retryAfter]
            );
        }

        $body = $this->readBody($request);
        if ($body === null) {
            return $this->emptyResponse(StatusCode::PAYLOAD_TOO_LARGE);
        }

        try {
            $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->emptyResponse(StatusCode::BAD_REQUEST);
        }

        $reports = $this->extractReports($payload);
        foreach (array_slice($reports, 0, self::MAX_REPORTS_PER_REQUEST) as $report) {
            $this->logger->notice('CSP violation report', [
                'event' => 'csp_violation',
                'directive' => $this->safeDirective(
                    $report['effective-directive']
                        ?? $report['violated-directive']
                        ?? null
                ),
                'blocked_origin' => $this->safeOrigin(
                    $report['blocked-uri'] ?? $report['blockedURL'] ?? null
                ),
                'document_origin' => $this->safeOrigin(
                    $report['document-uri'] ?? $report['documentURL'] ?? null
                ),
                'disposition' => $this->safeDisposition(
                    $report['disposition'] ?? null
                ),
                'status_code' => $this->safeStatusCode(
                    $report['status-code'] ?? $report['statusCode'] ?? null
                ),
            ]);
        }

        return $this->emptyResponse();
    }

    private function consumeRateLimit(
        ServerRequestInterface $request
    ): ?RateLimitDecision {
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $identifier = is_string($ip) && $ip !== '' ? $ip : 'unknown';

        try {
            return $this->rateLimiter->consume(
                'csp-report',
                $identifier,
                60,
                60
            );
        } catch (Throwable) {
            // A reporting endpoint must not become a new log-flood path when
            // the persistent limiter is unavailable.
            return null;
        }
    }

    private function readBody(ServerRequestInterface $request): ?string
    {
        $contentLength = trim($request->getHeaderLine('Content-Length'));
        if ($contentLength !== '') {
            if (!ctype_digit($contentLength) || (int) $contentLength > self::MAX_BODY_BYTES) {
                return null;
            }
        }

        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $this->readBounded($stream);
    }

    private function readBounded(StreamInterface $stream): ?string
    {
        $body = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_BODY_BYTES + 1 - strlen($body);
            if ($remaining <= 0) {
                return null;
            }

            $body .= $stream->read(min(4096, $remaining));
        }

        return strlen($body) <= self::MAX_BODY_BYTES ? $body : null;
    }

    /** @return array<int, array<string, mixed>> */
    private function extractReports(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        if (isset($payload['csp-report']) && is_array($payload['csp-report'])) {
            return [$payload['csp-report']];
        }

        $reports = [];
        foreach ($payload as $candidate) {
            if (
                is_array($candidate)
                && ($candidate['type'] ?? null) === 'csp-violation'
                && isset($candidate['body'])
                && is_array($candidate['body'])
            ) {
                $reports[] = $candidate['body'];
            }
        }

        return $reports;
    }

    private function safeDirective(mixed $value): string
    {
        return is_string($value)
            && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/i', $value) === 1
                ? strtolower($value)
                : 'unknown';
    }

    private function safeOrigin(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            return 'unknown';
        }

        $category = strtolower($value);
        if (in_array($category, ['inline', 'eval', 'data', 'blob'], true)) {
            return $category;
        }

        $parts = parse_url($value);
        if (!is_array($parts)) {
            return 'redacted';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'redacted';
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return $scheme . '://' . $host . $port;
    }

    private function safeDisposition(mixed $value): string
    {
        return in_array($value, ['enforce', 'report'], true)
            ? $value
            : 'unknown';
    }

    private function safeStatusCode(mixed $value): int
    {
        $status = filter_var($value, FILTER_VALIDATE_INT);
        return $status !== false && $status >= 100 && $status <= 599
            ? $status
            : 0;
    }

    /** @param array<string, string> $headers */
    private function emptyResponse(
        StatusCode $status = StatusCode::NO_CONTENT,
        array $headers = [],
    ): ResponseInterface {
        return new EmptyResponse(
            $status,
            ['Cache-Control' => 'no-store', ...$headers]
        );
    }
}
