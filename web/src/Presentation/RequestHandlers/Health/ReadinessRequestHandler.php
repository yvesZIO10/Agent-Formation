<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Readiness: can this instance serve traffic right now? 503 tells a load
 * balancer to take it out of the pool. Every component is a boolean.
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health/ready', method: RequestMethod::GET)]
final class ReadinessRequestHandler implements RequestHandlerInterface
{
    /**
     * The probes cost one query and one storage request: their result is
     * kept for a few seconds, so a flood of health requests, public and
     * unauthenticated, cannot multiply them (C2-20).
     */
    public const CACHE_SECONDS = 5;

    private const CACHE_KEY = 'health.readiness.checks';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private StorageProbe $storage,
        private ConfigurationProbe $configuration,
        private ?LumaSweeperHeartbeat $lumaSweeperHeartbeat = null,
        #[Inject('config.security.provider_remote_assets_enabled')]
        private bool $providerRemoteAssetsEnabled = false,
        #[Inject('config.security.luma_temp_input_sweeper_enabled')]
        private bool $lumaSweeperEnabled = false,
        #[Inject('config.security.luma_temp_input_sweeper_max_staleness')]
        private int $lumaSweeperMaxStaleness = 7_200,
        private ?\AgentWork\Application\MissionObservability $missions = null,
        private ?CacheInterface $cache = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $checks = $this->checks();
        $ready = !in_array(false, $checks, true);

        return new JsonResponse(
            [
                'status' => $ready ? 'ready' : 'not_ready',
                'checks' => $checks,
            ],
            $ready ? StatusCode::OK : StatusCode::SERVICE_UNAVAILABLE,
            [
                'Cache-Control' => 'no-store',
                ...($ready ? [] : ['Retry-After' => '10']),
            ]
        );
    }

    /**
     * One boolean per component, shared with the /health summary.
     *
     * @return array<string, bool>
     */
    public function checks(): array
    {
        $cached = $this->cachedChecks();
        if ($cached !== null) {
            return $cached;
        }

        $checks = $this->probe();
        $this->remember($checks);

        return $checks;
    }

    /** @return array<string, bool> */
    private function probe(): array
    {
        $checks = [
            'database' => $this->databaseIsReady(),
            'configuration' => $this->configuration->isConfigured(),
            ...$this->storage->checks(),
            // V5.1, 04/10: a stale metadata cache answered "ready" while every page failed.
            'doctrine_mapping' => $this->mappingIsReady(),
        ];

        if ($this->missions !== null) {
            $checks['mission_dispatcher'] = $this->missions->isFresh();
        }

        if ($this->providerRemoteAssetsEnabled) {
            $checks['luma_input_sweeper'] = $this->lumaSweeperEnabled
                && $this->lumaSweeperHeartbeat !== null
                && $this->lumaSweeperHeartbeat->isFresh(
                    $this->lumaSweeperMaxStaleness
                );
        }

        return $checks;
    }

    /** @return array<string, bool>|null */
    private function cachedChecks(): ?array
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            $cached = $this->cache->get(self::CACHE_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($cached) ? $cached : null;
    }

    /** @param array<string, bool> $checks */
    private function remember(array $checks): void
    {
        try {
            $this->cache?->set(self::CACHE_KEY, $checks, self::CACHE_SECONDS);
        } catch (Throwable) {
            // A cache that cannot be written only costs the next probe.
        }
    }

    private function databaseIsReady(): bool
    {
        try {
            return (string) $this->entityManager
                ->getConnection()
                ->fetchOne('SELECT 1') === '1';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 04/10: after a deploy the metadata cache held « id_id », « title_title »…
     * for every embedded column; the site answered « ready » while each page
     * failed. Reading a row through the mapping of three core entities fails on
     * such a cache (an empty table still runs the query).
     */
    private function mappingIsReady(): bool
    {
        try {
            foreach ([\Billing\Domain\Entities\PlanEntity::class, \User\Domain\Entities\UserEntity::class, \Workspace\Domain\Entities\WorkspaceEntity::class] as $class) {
                $this->entityManager->getRepository($class)->createQueryBuilder('e')
                    ->select('e')->setMaxResults(1)->getQuery()->getResult();
            }
            $this->entityManager->clear();
            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
