<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Security\CspReportRequestHandler;
use Psr\Log\AbstractLogger;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Stringable;

final class CspReportRequestHandlerTest extends TestCase
{
    private Connection $connection;
    private PersistentRateLimiter $rateLimiter;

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
        $this->rateLimiter = new PersistentRateLimiter(
            $entityManager,
            'test-csp-hmac-key'
        );
    }

    public function testItLogsOnlyRedactedCspFields(): void
    {
        $logger = $this->logger();
        $body = json_encode([
            'csp-report' => [
                'effective-directive' => 'script-src-elem',
                'blocked-uri' => 'https://evil.test/payload.js?token=secret',
                'document-uri' => 'https://app.avatawork.test/private/customer-123',
                'source-file' => 'https://app.avatawork.test/secret-source.js',
                'disposition' => 'report',
                'status-code' => 200,
            ],
        ], JSON_THROW_ON_ERROR);

        $response = (new CspReportRequestHandler(
            $logger,
            $this->rateLimiter
        ))->handle($this->request($body));

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(1, $logger->records);
        $context = $logger->records[0]['context'];
        self::assertSame('script-src-elem', $context['directive']);
        self::assertSame('https://evil.test', $context['blocked_origin']);
        self::assertSame(
            'https://app.avatawork.test',
            $context['document_origin']
        );
        $serialized = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret', $serialized);
        self::assertStringNotContainsString('customer-123', $serialized);
    }

    public function testOversizedBodyIsRejectedBeforeJsonParsing(): void
    {
        $response = (new CspReportRequestHandler(
            $this->logger(),
            $this->rateLimiter
        ))->handle($this->request(str_repeat('x', 16_385)));

        self::assertSame(413, $response->getStatusCode());
    }

    private function request(string $body): ServerRequest
    {
        $stream = new Stream('php://memory', 'rw');
        $stream->write($body);
        $stream->rewind();

        return (new ServerRequest(
            ['REMOTE_ADDR' => '203.0.113.10'],
            uri: '/security/csp-report',
            method: 'POST',
            body: $stream,
            headers: ['Content-Length' => (string) strlen($body)]
        ))->withAttribute(ClientIpMiddleware::class, '203.0.113.10');
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var array<int, array{level: mixed, message: string, context: array}> */
            public array $records = [];

            public function log(
                $level,
                string|Stringable $message,
                array $context = [],
            ): void {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
    }
}
