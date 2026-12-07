<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\MediaWorkerHeartbeat;
use Cron\Application\Services\SchedulerHealthProbe;
use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\DemoBrowserClient;
use Presentation\RequestHandlers\Health\HealthRequestHandler;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * Lot 11, PR 11.2 : Verifies the inter-node `demo_browser` health probe on `/health`
 * through the real router and DI container.
 */
final class HealthInterNodeTest extends HttpTestCase
{
    private ?string $previousFlag = null;

    protected function setUp(): void
    {
        parent::setUp();
        $val = getenv('DEMO_BROWSER_HEALTH_CHECK');
        $this->previousFlag = $val === false ? null : $val;
    }

    protected function tearDown(): void
    {
        if ($this->previousFlag === null) {
            putenv('DEMO_BROWSER_HEALTH_CHECK');
            unset($_ENV['DEMO_BROWSER_HEALTH_CHECK']);
        } else {
            putenv('DEMO_BROWSER_HEALTH_CHECK=' . $this->previousFlag);
            $_ENV['DEMO_BROWSER_HEALTH_CHECK'] = $this->previousFlag;
        }
        parent::tearDown();
    }

    public function testDemoBrowserProbeFollowsFlagAndWorkerAvailability(): void
    {
        $handler = $this->service(HealthRequestHandler::class);
        // Disable response cache between probes in this test.
        (new ReflectionProperty(HealthRequestHandler::class, 'cache'))->setValue($handler, null);

        // 1. Flag disabled (default local single-node): `demo_browser` key is omitted.
        putenv('DEMO_BROWSER_HEALTH_CHECK=false');
        $_ENV['DEMO_BROWSER_HEALTH_CHECK'] = 'false';
        $resOff = $this->request('GET', '/health', null);
        $checksOff = $this->json($resOff)['checks'];
        self::assertArrayNotHasKey('demo_browser', $checksOff);

        // 2. Flag enabled + worker healthy: `demo_browser` is true.
        putenv('DEMO_BROWSER_HEALTH_CHECK=true');
        $_ENV['DEMO_BROWSER_HEALTH_CHECK'] = 'true';
        $this->swapDemoBrowserHttp(static fn(): ResponseInterface => new DiactorosJsonResponse(['ok' => true]));
        $resOk = $this->request('GET', '/health', null);
        $checksOk = $this->json($resOk)['checks'];
        self::assertArrayHasKey('demo_browser', $checksOk);
        self::assertTrue($checksOk['demo_browser']);

        // 3. Flag enabled + worker unreachable: `demo_browser` is false and `/health` returns 503 degraded.
        $this->swapDemoBrowserHttp(static function (): ResponseInterface {
            throw new RuntimeException('Worker node unreachable');
        });
        $resDown = $this->request('GET', '/health', null);
        $bodyDown = $this->json($resDown);
        self::assertSame(503, $resDown->getStatusCode());
        self::assertSame('degraded', $bodyDown['status']);
        self::assertFalse($bodyDown['checks']['demo_browser']);
    }

    /** @param callable(RequestInterface): ResponseInterface $responder */
    private function swapDemoBrowserHttp(callable $responder): void
    {
        $client = $this->service(DemoBrowserClient::class);
        $fake = new class ($responder) implements ClientInterface {
            /** @var callable(RequestInterface): ResponseInterface */
            private $responder;

            public function __construct(callable $responder)
            {
                $this->responder = $responder;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return ($this->responder)($request);
            }
        };
        (new ReflectionProperty(DemoBrowserClient::class, 'http'))->setValue($client, $fake);
    }
}
