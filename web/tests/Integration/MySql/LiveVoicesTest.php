<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\LiveVoices;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 3d: a live voice is paid by the minute, from its opening to the screen's signals, at the line
 * « openai/gpt-live-1.1:minute » (here 0.1 $ a minute at 20 % of margin: 125 credits a minute).
 */
final class LiveVoicesTest extends HttpTestCase
{
    private Company $c;
    private LiveVoices $voices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('voix');
        $meter = $this->meter();
        (new \ReflectionClass($meter))->getProperty('rates')->getValue($meter)->change('openai/gpt-live-1.1:minute', ['cost_usd' => 0.1], null);
        $this->voices = new LiveVoices($this->em(), $meter, $this->service(\Billing\Application\Services\Credits::class), $this->scope());
    }

    public function testEachSignalPaysTheMinutesSinceTheLastOneAndTheEndClosesTheCall(): void
    {
        $id = $this->voices->open($this->workspace(), $this->c->creator, 'gpt-live-1.1');
        $this->ago($id, 2);
        $this->voices->signal($id, false);
        $this->ago($id, 1);
        $this->voices->signal($id, true);
        $this->voices->signal($id, true);

        $entries = $this->entries();
        self::assertCount(2, $entries, 'once each minute signalled, nothing after the end');
        self::assertEqualsWithDelta(-250.0, $entries[0], 1.0);
        self::assertEqualsWithDelta(-125.0, $entries[1], 1.0);
    }

    public function testACallNeverEndedIsPaidAtMostItsCap(): void
    {
        $id = $this->voices->open($this->workspace(), null, 'gpt-live-1.1');
        $this->connection()->executeStatement(
            'UPDATE live_voice SET started_at = NOW(3) - INTERVAL 1 DAY, paid_until = NOW(3) - INTERVAL 1 DAY WHERE id = ?',
            [Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY],
        );
        $this->voices->signal($id, true);

        self::assertEqualsWithDelta(-125.0 * LiveVoices::MAX_MINUTES, $this->entries()[0], 1.0);
    }

    public function testTheScreenIsToldToHangUpWhenTheCreditRunsOut(): void
    {
        $id = $this->voices->open($this->workspace(), null, 'gpt-live-1.1');
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = 0 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        $signal = $this->request('POST', "/api/voice/$id", null, []);
        self::assertSame(402, $signal->getStatusCode(), (string) $signal->getBody());
        self::assertSame('credits_exhausted', $this->json($signal)['code']);

        $refused = $this->request('POST', "/api/workspaces/{$this->c->id()}/dictation/session", $this->c->creator, ['sdp' => "v=0\r\n"]);
        self::assertSame(402, $refused->getStatusCode(), 'no new call either');
    }

    public function testTheCronPaysUpToNowAndEndsACallWhoseScreenWentSilent(): void
    {
        // Audit sécurité du 11/12: a screen that never signals no longer talks for free.
        $id = $this->voices->open($this->workspace(), $this->c->creator, 'gpt-live-1.1', call: 'live/sessions/sess_silent');
        $this->ago($id, 5);

        ($this->voices)(new CronEvent());

        self::assertEqualsWithDelta(-125.0 * 5, $this->entries()[0], 2.0);
        self::assertTrue($this->voices->signal($id, false), 'ended');
    }

    public function testAPersonHasOneCallAtATimeAmongThoseTheServerCanHangUp(): void
    {
        $socket = $this->voices->open($this->workspace(), $this->c->creator, 'gpt-live-1.1');
        $first = $this->voices->open($this->workspace(), $this->c->creator, 'gpt-live-1.1', call: 'realtime/calls/rtc_first');
        $this->voices->open($this->workspace(), $this->c->creator, 'gpt-live-1.1');

        self::assertTrue($this->voices->signal($first, false), 'ended by the next one');
        self::assertFalse($this->voices->signal($socket, false), 'no handle: ending it would only stop paying for it');
    }

    private function workspace(): WorkspaceEntity
    {
        return $this->scope()->global(fn() => $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId()));
    }

    /** Moves the last payment of the call back by some minutes, as if they had passed. */
    private function ago(string $id, int $minutes): void
    {
        $this->connection()->executeStatement(
            "UPDATE live_voice SET started_at = started_at - INTERVAL $minutes MINUTE, paid_until = paid_until - INTERVAL $minutes MINUTE WHERE id = ?",
            [Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY],
        );
    }

    /** @return list<float> */
    private function entries(): array
    {
        return array_map('floatval', $this->connection()->fetchFirstColumn(
            "SELECT amount FROM credit_entry WHERE workspace_id = ? AND kind = 'voice' ORDER BY amount",
            [$this->c->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        ));
    }
}
