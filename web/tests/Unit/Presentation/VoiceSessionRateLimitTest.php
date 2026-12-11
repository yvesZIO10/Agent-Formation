<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Billing\Application\Services\Credits;
use Billing\Application\Services\LiveVoices;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Conversation\Infrastructure\LiveSessions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Workspaces\DictationSessionRequestHandler;
use Presentation\Validation\Validator;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;

/**
 * Audit sécurité du 11/12: a buyer of the market place opens voices on the seller's credit, with no cap of their own.
 * A person opens a few calls in ten minutes, not a script's hundreds; past that, refused before the provider is asked.
 */
final class VoiceSessionRateLimitTest extends TestCase
{
    public function testOpeningCallsPastTheLimitIsRefusedBeforeTheProvider(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Plan'), new Price(0), BillingCycle::MONTHLY);
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
        $ac = $this->createMock(WorkspaceAccessControl::class);
        $ac->method('getLearningWorkspace')->willReturn($workspace);
        $sessions = $this->createMock(LiveSessions::class);
        $sessions->expects(self::exactly(LiveVoices::OPENS_LIMIT))->method('openDictation')
            ->willReturn(['sdp' => "v=0\r\n", 'model' => 'gpt-4o-mini-transcribe', 'call' => 'realtime/calls/rtc_1']);
        $handler = new DictationSessionRequestHandler(
            $ac,
            $this->createMock(Validator::class),
            $sessions,
            $this->createMock(Credits::class),
            $this->createMock(LiveVoices::class),
            $this->limiter(),
        );
        $request = (new ServerRequest(method: 'POST', uri: 'https://demobox.test/api/workspaces/w/dictation/session'))
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $workspace->getId()->getValue())
            ->withParsedBody(['sdp' => "v=0\r\n"]);

        for ($i = 0; $i < LiveVoices::OPENS_LIMIT; $i++) {
            $answer = json_decode((string) $handler->handle($request)->getBody(), true);
            self::assertArrayNotHasKey('call', $answer, "the server's handle to hang up, never the screen's");
        }
        try {
            $handler->handle($request);
            self::fail('refused past the limit');
        } catch (HttpException $refused) {
            self::assertSame(StatusCode::TOO_MANY_REQUESTS, $refused->statusCode);
            self::assertSame('too_many_voice_sessions', $refused->errorCode);
        }
    }

    /** The limiter of the platform, on counters kept in memory instead of `security_rate_limit`. */
    private function limiter(): PersistentRateLimiter
    {
        $attempts = [];
        $db = $this->createMock(Connection::class);
        $count = static function (string $sql, array $params) use (&$attempts): int {
            $attempts[$params['key_hash']] = ($attempts[$params['key_hash']] ?? 0) + 1;

            return 1;
        };
        $db->method('executeStatement')->willReturnCallback($count);
        // A closure, not an arrow function: the counters are read as they are now, by reference.
        $db->method('fetchOne')->willReturnCallback(static function (string $sql, array $params) use (&$attempts): int {
            return $attempts[$params['key_hash']] ?? 0;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);

        return new PersistentRateLimiter($em, 'test-voice-hmac-key');
    }
}
