<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Performance;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Throwable;
use User\Domain\Entities\UserEntity;

#[Route(path: '/vitals', method: RequestMethod::POST)]
final class RecordVitalsRequestHandler extends PerformanceApi implements RequestHandlerInterface
{
    private const MAX_BODY_BYTES = 8_192;
    private const METRICS = ['LCP', 'INP', 'CLS', 'TTFB', 'LONG_TASK'];
    private const MAX_METRICS = 10;
    private const RATINGS = ['good', 'needs-improvement', 'poor', 'unknown'];
    private const NAVIGATION_TYPES = ['navigate', 'reload', 'back_forward', 'prerender', 'unknown'];

    public function __construct(
        private PerformanceRecorder $performance,
        private PersistentRateLimiter $rateLimiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->isOversized($request)) {
            return new EmptyResponse(StatusCode::PAYLOAD_TOO_LARGE);
        }

        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            return new EmptyResponse(StatusCode::UNAUTHORIZED);
        }

        try {
            $decision = $this->rateLimiter->consume(
                'performance-vitals',
                (string) $user->getId(),
                30,
                60,
            );
        } catch (Throwable) {
            return new EmptyResponse();
        }

        if (!$decision->allowed) {
            return new EmptyResponse(
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $decision->retryAfter],
            );
        }

        $payload = $this->normalizePayload($request->getParsedBody());
        if ($payload === null) {
            return new EmptyResponse(StatusCode::BAD_REQUEST);
        }

        $safe = $this->sanitizeBatch($this->metricsIn($payload));

        if ($safe === []) {
            return new EmptyResponse(StatusCode::BAD_REQUEST);
        }

        foreach ($safe as $metric) {
            $this->performance->recordExternal('web.vital', $metric);
        }

        return new EmptyResponse();
    }

    /**
     * Tout le lot est validé avant d'en écrire la moindre ligne : un envoi
     * refusé ne laisse pas la moitié de ses mesures derrière lui. Une seule
     * mesure fausse rend le lot vide, donc refusé.
     *
     * @param list<array<string,mixed>> $metrics
     * @return list<array<string,mixed>>
     */
    private function sanitizeBatch(array $metrics): array
    {
        $safe = [];

        foreach ($metrics as $metric) {
            $sanitized = $this->sanitizeMetric($metric);

            if ($sanitized === null) {
                return [];
            }

            $safe[] = $sanitized;
        }

        return $safe;
    }

    /** Un corps plus lourd que ce qu'un lot de mesures peut peser. */
    private function isOversized(ServerRequestInterface $request): bool
    {
        $contentLength = trim($request->getHeaderLine('Content-Length'));
        $bodySize = $request->getBody()->getSize();

        if ($contentLength !== '' && (!ctype_digit($contentLength) || (int) $contentLength > self::MAX_BODY_BYTES)) {
            return true;
        }

        return $bodySize !== null && $bodySize > self::MAX_BODY_BYTES;
    }

    /**
     * Les mesures d'un envoi : le lot d'une page, ou la mesure seule que
     * postait la version précédente du script, encore en cache chez qui n'a
     * pas rechargé.
     *
     * @param array<string,mixed> $payload
     * @return list<array<string,mixed>>
     */
    private function metricsIn(array $payload): array
    {
        $batch = $payload['metrics'] ?? null;

        if (!is_array($batch)) {
            return [$payload];
        }

        $metrics = [];
        foreach (array_slice($batch, 0, self::MAX_METRICS) as $metric) {
            $normalized = $this->normalizePayload($metric);

            if ($normalized === null) {
                return [];
            }

            $metrics[] = $normalized;
        }

        return $metrics;
    }

    /** @return null|array<string,mixed> */
    private function normalizePayload(mixed $payload): ?array
    {
        if (is_object($payload)) {
            return get_object_vars($payload);
        }

        return is_array($payload) ? $payload : null;
    }

    /** @param array<string,mixed> $metric @return null|array<string,mixed> */
    private function sanitizeMetric(array $metric): ?array
    {
        $name = strtoupper(trim((string) ($metric['metric'] ?? '')));
        $value = filter_var($metric['value'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!in_array($name, self::METRICS, true) || $value === false || $value < 0 || $value > 3_600_000) {
            return null;
        }

        $rating = (string) ($metric['rating'] ?? 'unknown');
        $navigationType = (string) ($metric['navigation_type'] ?? 'unknown');

        return [
            'metric' => $name,
            'value' => round((float) $value, 3),
            'delta' => round(max(0.0, (float) ($metric['delta'] ?? 0)), 3),
            'rating' => in_array($rating, self::RATINGS, true) ? $rating : 'unknown',
            'route' => PerformanceRecorder::normalizeRoute((string) ($metric['route'] ?? '/')),
            'navigation_type' => in_array($navigationType, self::NAVIGATION_TYPES, true)
                ? $navigationType
                : 'unknown',
        ];
    }
}
