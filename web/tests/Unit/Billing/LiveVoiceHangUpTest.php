<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Ai\Application\Agent\CapabilityRegistry;
use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\Credits;
use Billing\Application\Services\LiveVoices;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\LiveSessions;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\TextResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Tests\Support\FakeGuardedClient;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Audit sécurité du 11/12: a live voice was paid only on the screen's word. A screen that posted « ended » at once, or
 * never signalled, kept the provider's audio for free. The server now keeps the provider's call and hangs it up itself.
 */
final class LiveVoiceHangUpTest extends TestCase
{
    private const CALL = 'realtime/calls/rtc_u1_9c6574da8b8a';

    /** @var list<string> What the provider was asked to hang up. */
    private array $hungUp = [];
    /** @var list<string> */
    private array $statements = [];
    /** @var list<string> The calls still open, as the database lists them (binary ids). */
    private array $open = [];

    public function testTheDictationKeepsTheProvidersCallAndTheServerHangsItUp(): void
    {
        $http = new FakeGuardedClient([
            new JsonResponse(['value' => 'ek_only_for_this_test']),
            new TextResponse("v=0\r\n", 201, ['Location' => '/v1/realtime/calls/rtc_u1_9c6574da8b8a']),
            new EmptyResponse(200),
        ]);
        $sessions = $this->sessions($http);

        $session = $sessions->openDictation("v=0\r\n");
        self::assertSame(self::CALL, $session['call']);
        self::assertArrayNotHasKey('call', LiveSessions::toClientPayload($session + ['provider' => 'openai']), 'never for the screen');

        $sessions->hangUp($session['call']);
        self::assertSame('https://api.openai.com/v1/' . self::CALL . '/hangup', (string) $http->requests[2]->getUri());
        self::assertSame('Bearer sk-only-for-this-test', $http->requests[2]->getHeaderLine('Authorization'));

        $sessions->hangUp('realtime/calls/../../files');
        self::assertCount(3, $http->requests, 'a handle that is not a call goes nowhere');
    }

    public function testTheScreensEndHangsTheCallUpAndAHeartbeatDoesNot(): void
    {
        $voices = $this->voices();

        $voices->signal(Uuid::uuid4()->toString(), false);
        self::assertSame([], $this->hungUp);

        $voices->signal(Uuid::uuid4()->toString(), true);
        self::assertSame([self::CALL], $this->hungUp);
    }

    public function testACallWhoseCreditRunsOutEndsOnTheServerWhateverTheScreenDoes(): void
    {
        $voices = $this->voices(new InsufficientCreditsException());

        try {
            $voices->signal(Uuid::uuid4()->toString(), false);
            self::fail('402 to the screen');
        } catch (InsufficientCreditsException) {
            self::assertSame([self::CALL], $this->hungUp);
            self::assertContains('UPDATE live_voice SET ended_at = NOW(3) WHERE id = ? AND ended_at IS NULL', $this->statements);
        }
    }

    public function testTheCronHangsUpACallWhoseScreenWentSilent(): void
    {
        $this->open = [Uuid::uuid4()->getBytes()];

        $this->voices()(new CronEvent());

        self::assertSame([self::CALL], $this->hungUp);
    }

    public function testAPersonHasOneCallAtATime(): void
    {
        $this->open = [Uuid::uuid4()->getBytes()];
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $this->voices()->open($workspace, $user, 'gpt-live-1.1', call: 'live/sessions/sess_new');

        self::assertSame([self::CALL], $this->hungUp, 'the call left open ends, paid up to now');
    }

    public function testARefusedCallIsHungUpAtOnce(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $this->expectException(InsufficientCreditsException::class);
        try {
            $this->voices(new InsufficientCreditsException())->open($workspace, $user, 'gpt-live-1.1', call: 'live/sessions/sess_new');
        } finally {
            self::assertSame(['live/sessions/sess_new'], $this->hungUp);
        }
    }

    /** The voices, on a call already open whose handle is self::CALL; `$refusal`: the credit runs out. */
    private function voices(?InsufficientCreditsException $refusal = null): LiveVoices
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn(\Closure $work): mixed => $work($db));
        $db->method('fetchFirstColumn')->willReturnCallback(fn(): array => $this->open);
        $db->method('fetchAssociative')->willReturn([
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'user_id' => $user->getId()->getValue()->getBytes(),
            'model' => 'gpt-4o-mini-transcribe',
            'max_minutes' => 180,
            'provider_call' => self::CALL,
            'minutes' => '0.5',
            'cap_reached' => 0,
        ]);
        $db->method('executeStatement')->willReturnCallback(function (string $sql): int {
            $this->statements[] = $sql;

            return 1;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $em->method('find')->willReturnCallback(static fn(string $class): object => $class === WorkspaceEntity::class ? $workspace : $user);

        $credits = $this->createMock(Credits::class);
        if ($refusal !== null) {
            $credits->method('assertCanConsume')->willThrowException($refusal);
        }
        $scope = $this->createMock(WorkspaceScope::class);
        $scope->method('within')->willReturnCallback(static fn(mixed $workspace, callable $access): mixed => $access());
        $sessions = $this->createMock(LiveSessions::class);
        $sessions->method('hangUp')->willReturnCallback(function (string $call): void {
            $this->hungUp[] = $call;
        });
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(LiveSessions::class)->willReturn($sessions);

        return new LiveVoices($em, $this->createMock(CreditMeter::class), $credits, $scope, $container);
    }

    private function sessions(FakeGuardedClient $http): LiveSessions
    {
        return new LiveSessions(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            $this->createMock(ConversationToolbox::class),
            $this->createMock(ConversationTurns::class),
            $this->createMock(CapabilityRegistry::class),
            sys_get_temp_dir(),
            'sk-only-for-this-test',
        );
    }
}
