<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Performance\RecordVitalsRequestHandler;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Tests\Support\PerformanceTestLogger;
use User\Domain\Entities\UserEntity;

final class PerformanceVitalsRequestHandlerTest extends TestCase
{
    private Connection $connection;
    private PerformanceTestLogger $logger;
    private RecordVitalsRequestHandler $handler;
    private UserEntity $user;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->connection->executeStatement(
            'CREATE TABLE security_rate_limit ('
            . 'key_hash VARCHAR(64) PRIMARY KEY, '
            . 'attempts INTEGER NOT NULL, '
            . 'window_expires_at BIGINT NOT NULL)'
        );
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $recorder = new PerformanceRecorder(true, 1.0, 'server-build');
        $this->logger = new PerformanceTestLogger();
        $recorder->attachLogger($this->logger);
        $this->handler = new RecordVitalsRequestHandler(
            $recorder,
            new PersistentRateLimiter($entityManager, 'performance-test-key'),
        );
        $this->user = $this->createMock(UserEntity::class);
        $this->user->method('getId')->willReturn(new Id());
    }

    public function testItAcceptsAndAnonymizesAnAllowedMetric(): void
    {
        $response = $this->handler->handle($this->request([
            'metric' => 'LCP',
            'value' => 1234.5,
            'delta' => 120.2,
            'rating' => 'good',
            'route' => '/app/work-folders/018f47ad-3e5a-7b1c-9c33-0242ac120002?token=secret',
            'navigation_type' => 'navigate',
            'build' => 'untrusted-client-build',
        ]));

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(1, $this->logger->records);
        self::assertSame('web.vital', $this->logger->records[0]['event']);
        self::assertSame('/app/work-folders/:id', $this->logger->records[0]['route']);
        self::assertSame('server-build', $this->logger->records[0]['build']);
        self::assertStringNotContainsString(
            'secret',
            json_encode($this->logger->records, JSON_THROW_ON_ERROR),
        );
    }

    public function testItAcceptsJsonPayloadDecodedAsAnObject(): void
    {
        $payload = (object) [
            'metric' => 'TTFB',
            'value' => 321.5,
            'delta' => 321.5,
            'rating' => 'unknown',
            'route' => '/app/chat/018f47ad-3e5a-7b1c-9c33-0242ac120002',
            'navigation_type' => 'navigate',
        ];
        $request = $this->request((array) $payload)->withParsedBody($payload);

        $response = $this->handler->handle($request);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('TTFB', $this->logger->records[0]['metric']);
        self::assertSame('/app/chat/:id', $this->logger->records[0]['route']);
    }

    public function testItRejectsInvalidAndOversizedPayloads(): void
    {
        $invalid = $this->handler->handle($this->request([
            'metric' => 'DOM_HTML',
            'value' => 12,
        ]));
        self::assertSame(400, $invalid->getStatusCode());

        $oversized = $this->handler->handle($this->request(
            ['metric' => 'LCP', 'value' => 1],
            8_193,
        ));
        self::assertSame(413, $oversized->getStatusCode());
        self::assertCount(0, $this->logger->records);
    }

    public function testItRequiresAuthenticationAndLimitsRequests(): void
    {
        $unauthenticated = $this->handler->handle(
            $this->request(['metric' => 'CLS', 'value' => 0.01], user: false),
        );
        self::assertSame(401, $unauthenticated->getStatusCode());

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            self::assertSame(204, $this->handler->handle($this->request([
                'metric' => 'INP',
                'value' => 100,
                'rating' => 'good',
            ]))->getStatusCode());
        }

        self::assertSame(429, $this->handler->handle($this->request([
            'metric' => 'INP',
            'value' => 100,
        ]))->getStatusCode());
    }

    /**
     * Lot E — les mesures d'une page partaient une par requête alors
     * qu'elles étaient déjà groupées à l'envoi : trois appels au chargement
     * d'un Studio, et trois jetons pris au limiteur pour la même page.
     */
    public function testItRecordsAWholePageInOneRequest(): void
    {
        $response = $this->handler->handle($this->request([
            'metrics' => [
                ['metric' => 'TTFB', 'value' => 913, 'rating' => 'unknown', 'route' => '/app/video'],
                ['metric' => 'LCP', 'value' => 2400, 'rating' => 'poor', 'route' => '/app/video'],
                ['metric' => 'LONG_TASK', 'value' => 120, 'rating' => 'poor', 'route' => '/app/video'],
            ],
        ]));

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(3, $this->logger->records);
        self::assertSame(
            ['TTFB', 'LCP', 'LONG_TASK'],
            array_column($this->logger->records, 'metric'),
        );
    }

    /** Un lot dont une mesure est invalide est refusé en entier. */
    public function testItRefusesABatchCarryingAnUnknownMetric(): void
    {
        $response = $this->handler->handle($this->request([
            'metrics' => [
                ['metric' => 'TTFB', 'value' => 913],
                ['metric' => 'INVENTED', 'value' => 1],
            ],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->logger->records, 'rien n’est écrit d’un lot refusé');
    }

    /** @param array<string,mixed> $payload */
    private function request(
        array $payload,
        ?int $contentLength = null,
        bool $user = true,
    ): ServerRequest {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $stream = new Stream('php://memory', 'rw');
        $stream->write($body);
        $stream->rewind();
        $request = (new ServerRequest(
            uri: '/api/performance/vitals',
            method: 'POST',
            body: $stream,
            headers: ['Content-Length' => (string) ($contentLength ?? strlen($body))],
        ))->withParsedBody($payload);

        return $user
            ? $request->withAttribute(UserEntity::class, $this->user)
            : $request;
    }
}
