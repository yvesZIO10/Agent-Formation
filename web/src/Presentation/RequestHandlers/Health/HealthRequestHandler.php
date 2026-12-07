<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Agent\Application\MediaJobs;
use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\MediaWorkerHeartbeat;
use Cron\Application\Services\SchedulerHealthProbe;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Learning\Application\DemoBrowserClient;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Overall health for monitoring and humans: liveness, every readiness
 * component, and what runs beside the requests (mise en service pilote, PR 4):
 * the scheduled tasks, the storage of the videos, the media worker and, on the
 * server, the backup of the night. The outside monitor watches this address.
 * 200 when everything is fine, 503 otherwise, JSON per component, nothing
 * sensitive (no version, path, host or raw error).
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health', method: RequestMethod::GET)]
#[Route(path: '/healthz', method: RequestMethod::GET)]
final class HealthRequestHandler implements RequestHandlerInterface
{
    /** Written by scripts/backup.sh when a backup is in its bucket. */
    public const BACKUP_FILE = 'backup.ok';
    /** One backup a night: a day and two hours of margin. */
    public const BACKUP_MAX_AGE = 26 * 3600;

    private const CACHE_KEY = 'health.services';

    public function __construct(
        private ReadinessRequestHandler $readiness,
        private SchedulerHealthProbe $scheduler,
        private MediaStore $store,
        private MediaWorkerHeartbeat $worker,
        #[Inject('config.dirs.private')]
        private string $privateDir,
        private ?CacheInterface $cache = null,
        private ?DemoBrowserClient $demoBrowser = null,
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter) the request is imposed by the PSR-15 interface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $checks = ['live' => true, ...$this->readiness->checks(), ...$this->services()];
        $healthy = !in_array(false, $checks, true);

        return new JsonResponse(
            [
                'status' => $healthy ? 'healthy' : 'degraded',
                'checks' => $checks,
            ],
            $healthy ? StatusCode::OK : StatusCode::SERVICE_UNAVAILABLE,
            [
                'Cache-Control' => 'no-store',
                ...($healthy ? [] : ['Retry-After' => '10']),
            ]
        );
    }

    /**
     * The storage costs one request: kept a few seconds, as the readiness, against a flood of this public address.
     *
     * @return array<string,bool>
     */
    private function services(): array
    {
        try {
            $cached = $this->cache?->get(self::CACHE_KEY);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return $cached;
        }
        $seen = $this->worker->last();
        $checks = [
            'scheduled_tasks' => $this->scheduler->status()['health'] === 'healthy',
            'video_storage' => $this->store->reachable(),
            // Silent while it prepares a video, never more than 30 minutes (MediaJobs::STALE_MINUTES).
            'video_worker' => $seen !== null && time() - $seen <= MediaJobs::STALE_MINUTES * 60,
        ];
        if (env('ENVIRONMENT') === 'prod') {
            $backup = self::lastBackup($this->privateDir);
            $checks['backup'] = $backup !== null && time() - $backup <= self::BACKUP_MAX_AGE;
        }
        $checkDemoBrowser = filter_var(env('DEMO_BROWSER_HEALTH_CHECK', false), FILTER_VALIDATE_BOOLEAN);
        if ($checkDemoBrowser && $this->demoBrowser !== null) {
            $checks['demo_browser'] = $this->isDemoBrowserHealthy();
        }
        try {
            $this->cache?->set(self::CACHE_KEY, $checks, ReadinessRequestHandler::CACHE_SECONDS);
        } catch (Throwable) {
            // A cache that cannot be written only costs the next probe.
        }

        return $checks;
    }

    /** The time of the last backup in its bucket, or null. */
    public static function lastBackup(string $privateDir): ?int
    {
        $file = rtrim($privateDir, '/') . '/' . self::BACKUP_FILE;
        clearstatcache(true, $file);
        $time = @filemtime($file);

        return $time === false ? null : $time;
    }

    private function isDemoBrowserHealthy(): bool
    {
        try {
            $res = $this->demoBrowser?->health();

            return is_array($res) && (($res['ok'] ?? false) === true || ($res['status'] ?? '') === 'ok');
        } catch (Throwable) {
            return false;
        }
    }
}
