<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Billing\Application\Services\LiveVoices;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\LiveVoiceSignalRequestHandler;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Security\PersistentRateLimiter;

/**
 * Guards regressions uncovered during the DemoBox production-readiness closure:
 * - Legacy OpenAI `gpt-realtime-*` model values must fall back to `gpt-live-1.1` for `/v1/live/sessions`.
 * - Internal `webinar-relay` heartbeats must not trip the per-IP `/api/voice/{vid}` limiter at 19+ concurrent rooms.
 */
final class RecetteClotureReliabilityTest extends TestCase
{
    public function testResolveLiveModelFallsBackFromLegacyRealtimeNames(): void
    {
        self::assertSame('gpt-live-1.1', LiveSessions::resolveLiveModel(null));
        self::assertSame('gpt-live-1.1', LiveSessions::resolveLiveModel(''));
        self::assertSame('gpt-live-1.1', LiveSessions::resolveLiveModel('gpt-realtime-2.1'));
        self::assertSame('gpt-live-1.1', LiveSessions::resolveLiveModel('gpt-4o-realtime-preview'));
        self::assertSame('gpt-live-1.1', LiveSessions::resolveLiveModel('gpt-live-1.1'));
        self::assertSame('gpt-live-1.2', LiveSessions::resolveLiveModel('gpt-live-1.2'));
    }

    public function testTrustedWebinarRelayHeartbeatsBypassPerIpLimit(): void
    {
        $prev = $_ENV['WEBINAR_RELAY_SECRET'] ?? null;
        $_ENV['WEBINAR_RELAY_SECRET'] = 'test-relay-secret-32-chars-minimum-001';
        putenv('WEBINAR_RELAY_SECRET=test-relay-secret-32-chars-minimum-001');

        try {
            $attempts = [];
            $db = $this->createMock(Connection::class);
            $db->method('executeStatement')->willReturnCallback(static function (string $sql, array $params) use (&$attempts): int {
                $attempts[$params['key_hash']] = ($attempts[$params['key_hash']] ?? 0) + 1;

                return 1;
            });
            $db->method('fetchOne')->willReturnCallback(static function (string $sql, array $params) use (&$attempts): int {
                return $attempts[$params['key_hash']] ?? 0;
            });
            $em = $this->createMock(EntityManagerInterface::class);
            $em->method('getConnection')->willReturn($db);

            $voices = $this->createMock(LiveVoices::class);
            $voices->method('signal')->willReturn(false);

            $handler = new LiveVoiceSignalRequestHandler($voices, new PersistentRateLimiter($em, 'test-hmac'));

            // Simulate 200 distinct voice rooms heartbeating from the single webinar-relay container IP (> 180/10min).
            for ($i = 0; $i < 200; $i++) {
                $req = (new ServerRequest(method: 'POST', uri: 'http://app:8080/api/voice/' . Uuid::uuid4()->toString()))
                    ->withHeader('X-Webinar-Relay-Secret', 'test-relay-secret-32-chars-minimum-001')
                    ->withAttribute('vid', Uuid::uuid4()->toString())
                    ->withAttribute(ClientIpMiddleware::class, '172.18.0.9')
                    ->withParsedBody([]);
                $res = $handler->handle($req);
                self::assertSame(200, $res->getStatusCode());
            }

            // A forwarded request carrying the header must NEVER be trusted as internal relay.
            $forwardedCount = 0;
            $throttled = false;
            for ($i = 0; $i < 185; $i++) {
                $req = (new ServerRequest(method: 'POST', uri: 'https://demobox.test/api/voice/' . Uuid::uuid4()->toString()))
                    ->withHeader('X-Webinar-Relay-Secret', 'test-relay-secret-32-chars-minimum-001')
                    ->withHeader('X-Forwarded-For', '203.0.113.10')
                    ->withAttribute('vid', Uuid::uuid4()->toString())
                    ->withAttribute(ClientIpMiddleware::class, '203.0.113.10')
                    ->withParsedBody([]);
                $res = $handler->handle($req);
                if ($res->getStatusCode() === 429) {
                    $throttled = true;
                    break;
                }
                $forwardedCount++;
            }
            self::assertTrue($throttled, 'External/forwarded callers must remain subject to per-IP rate limiting.');
            self::assertSame(180, $forwardedCount);
        } finally {
            if ($prev === null) {
                unset($_ENV['WEBINAR_RELAY_SECRET']);
                putenv('WEBINAR_RELAY_SECRET');
            } else {
                $_ENV['WEBINAR_RELAY_SECRET'] = $prev;
                putenv('WEBINAR_RELAY_SECRET=' . $prev);
            }
        }
    }
}
