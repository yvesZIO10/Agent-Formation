<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Performance;

use Psr\Log\LoggerInterface;
use Throwable;

final class PerformanceRecorder
{
    private ?LoggerInterface $logger = null;

    /** @var list<array<string,mixed>> */
    private array $pending = [];

    private int $sqlQueries = 0;

    private bool $sampled;

    public function __construct(
        private bool $enabled,
        private float $sampleRate,
        private string $build = 'dev',
    ) {
        $this->sampleRate = max(0.0, min(1.0, $sampleRate));
        $this->sampled = $enabled && $this->sampleRate > 0.0
            && random_int(1, 1_000_000) <= (int) round($this->sampleRate * 1_000_000);
    }

    public function isSampled(): bool
    {
        return $this->sampled;
    }

    public function attachLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;

        foreach ($this->pending as $event) {
            $this->write($event);
        }

        $this->pending = [];
    }

    public function incrementSqlQueries(): void
    {
        if ($this->sampled) {
            $this->sqlQueries++;
        }
    }

    public function sqlQueries(): int
    {
        return $this->sqlQueries;
    }

    /**
     * @template T
     * @param callable():T $operation
     * @param array<string,mixed> $context
     * @return T
     */
    public function measure(string $name, callable $operation, array $context = []): mixed
    {
        if (!$this->sampled) {
            return $operation();
        }

        $startedAt = hrtime(true);

        try {
            return $operation();
        } finally {
            $this->record($name, self::elapsedMilliseconds($startedAt), $context);
        }
    }

    /** @param array<string,mixed> $context */
    public function record(string $name, float $durationMs, array $context = []): void
    {
        if (!$this->sampled) {
            return;
        }

        $event = [
            'event' => $name,
            'duration_ms' => round(max(0.0, $durationMs), 3),
            'build' => $this->build,
        ] + $this->sanitize($context);

        if ($this->logger === null) {
            $this->pending[] = $event;
            return;
        }

        $this->write($event);
    }

    /** @param array<string,mixed> $context */
    public function recordRequest(float $durationMs, array $context): void
    {
        $this->record('http.request', $durationMs, [
            ...$context,
            'sql_queries' => $this->sqlQueries,
        ]);
    }

    /** @param array<string,mixed> $context */
    public function recordExternal(string $name, array $context): void
    {
        if (!$this->enabled) {
            return;
        }

        $event = [
            'event' => $name,
            'build' => $this->build,
        ] + $this->sanitize($context);

        if ($this->logger === null) {
            $this->pending[] = $event;
            return;
        }

        $this->write($event);
    }

    public static function normalizeRoute(string $path): string
    {
        $path = parse_url($path, PHP_URL_PATH) ?: '/';
        $path = preg_replace(
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
            ':id',
            $path,
        ) ?: $path;
        $path = preg_replace('#/(?<![A-Za-z])\d+(?=/|$)#', '/:number', $path) ?: $path;

        return '/' . trim($path, '/');
    }

    public static function elapsedMilliseconds(int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000;
    }

    /** @param array<string,mixed> $context */
    private function sanitize(array $context): array
    {
        $safe = [];

        foreach ($context as $key => $value) {
            if (!is_string($key) || preg_match('/query|token|secret|payload|content|email/i', $key)) {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $safe[$key] = is_string($value) ? substr($value, 0, 240) : $value;
            }
        }

        return $safe;
    }

    /** @param array<string,mixed> $event */
    private function write(array $event): void
    {
        try {
            $this->logger?->info('performance', $event);
        } catch (Throwable) {
            // Performance telemetry must never affect the request path.
        }
    }
}
