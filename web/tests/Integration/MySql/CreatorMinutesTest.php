<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\CreatorMinutes;
use Doctrine\DBAL\ParameterType;
use Psr\Http\Message\ResponseInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The minutes of each creator and the minutes in advance, as the limits per
 * seat and the usage credits of Claude Team (décision du 10/11).
 */
final class CreatorMinutesTest extends PaystackTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('minutes');
        // One minute per Creator seat; a minute in advance at 100 F.
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET video_minutes_cap = 1, extra_minute_price = 100 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $this->em()->clear();
    }

    public function testEachCreatorHasTheirOwnMinutes(): void
    {
        self::assertTrue($this->consume('creator', 60));
        self::assertFalse($this->consume('creator', 1), 'their minute is spent');
        self::assertTrue($this->consume('admin', 60), 'the minute of another is untouched');

        $used = array_column($this->overview()['minutes']['people'], 'used_seconds', 'id');
        self::assertSame(60, $used[(string) $this->c->creator->getId()]);
        self::assertSame(60, $used[(string) $this->c->admin->getId()]);
        self::assertSame(0, $used[(string) $this->c->owner->getId()]);
    }

    public function testMinutesInAdvanceTakeOverThenStopAtTheCapOfTheCompany(): void
    {
        $this->minutes()->grant($this->workspace(), 600, null);
        self::assertTrue($this->consume('creator', 60));
        self::assertFalse($this->consume('creator', 30), 'not turned on: nothing beyond the included minutes');

        $this->settings(['enabled' => true, 'limit_minutes' => 2]);
        self::assertTrue($this->consume('creator', 90), '90 s taken in advance');
        self::assertSame(510, $this->overview()['minutes']['credits']['balance_seconds']);
        self::assertFalse($this->consume('creator', 31), 'the company may not spend more than 2 minutes a month');
        self::assertTrue($this->consume('creator', 30));
        self::assertSame(120, $this->overview()['minutes']['credits']['spent_seconds']);
    }

    public function testACapPerPersonStopsTheirMinutesInAdvanceOnly(): void
    {
        $this->minutes()->grant($this->workspace(), 600, null);
        $this->settings(['enabled' => true, 'members' => [['id' => (string) $this->c->creator->getId(), 'limit_minutes' => 0]]]);
        $this->consume('creator', 60);
        $this->consume('admin', 60);

        self::assertFalse($this->consume('creator', 10), 'their cap is 0');
        self::assertTrue($this->consume('admin', 10), 'no cap of their own');
    }

    public function testAnExpiredMinuteNoLongerCounts(): void
    {
        $this->minutes()->grant($this->workspace(), 600, null);
        $this->settings(['enabled' => true]);
        $this->connection()->executeStatement("UPDATE usage_credit SET expires_at = '2020-01-01 00:00:00'");
        $this->consume('creator', 60);

        self::assertFalse($this->consume('creator', 10));
        self::assertSame(0, $this->overview()['minutes']['credits']['balance_seconds']);
    }

    public function testARefusalTakesNothing(): void
    {
        $this->minutes()->grant($this->workspace(), 30, null);
        $this->settings(['enabled' => true]);

        self::assertFalse($this->consume('creator', 91), 'the included minute and 30 s in advance do not cover 91 s');

        $creator = array_values(array_filter($this->overview()['minutes']['people'], fn(array $p): bool => $p['id'] === (string) $this->c->creator->getId()))[0];
        self::assertSame([0, 0], [$creator['used_seconds'], $creator['credit_seconds']]);
        self::assertSame(30, $this->overview()['minutes']['credits']['balance_seconds']);
    }

    public function testTheOwnerBuysMinutesInAdvancePaidThenAvailable(): void
    {
        $response = $this->asOwner('POST', '/api/billing/credits', ['minutes' => 10]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $sent = $this->requestsTo('/transaction/initialize')[0]['body'];
        self::assertSame(10 * 100 * 100, $sent['amount'], '10 minutes at 100 F, in subunits');
        self::assertSame(0, $this->overview()['minutes']['credits']['balance_seconds'], 'not paid: not there');

        $this->transaction($sent['reference'], 'success', $sent['amount']);
        self::assertSame(200, $this->webhook($this->chargeSuccess($sent['reference']))->getStatusCode());

        self::assertSame(600, $this->overview()['minutes']['credits']['balance_seconds']);
        self::assertSame((string) $this->c->subscription->getId(), $this->overview()['subscription']['id'], 'the subscription stays');
    }

    public function testOnlyTheOwnerBuysAndSetsTheMinutesInAdvance(): void
    {
        $headers = ['X-Workspace-Id' => $this->c->id()];

        self::assertSame(403, $this->request('POST', '/api/billing/credits', $this->c->admin, ['minutes' => 10], $headers)->getStatusCode());
        self::assertSame(403, $this->request('PUT', '/api/billing/credits', $this->c->admin, ['enabled' => true], $headers)->getStatusCode());
        $stranger = $this->asOwner('PUT', '/api/billing/credits', ['enabled' => true, 'members' => [['id' => '01a19beb-28f7-7291-bddd-16ed40cbc009', 'limit_minutes' => 5]]]);
        self::assertSame(404, $stranger->getStatusCode(), 'a person of another company');
        self::assertFalse($this->overview()['minutes']['credits']['enabled'], 'nothing was set');
    }

    private function consume(string $role, int $seconds): bool
    {
        $this->em()->clear();

        return $this->minutes()->consume($this->workspace(), $this->c->{$role}, $seconds);
    }

    /** @param array<string,mixed> $body */
    private function settings(array $body): void
    {
        $response = $this->asOwner('PUT', '/api/billing/credits', $body + ['enabled' => true]);
        self::assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }

    /** @return array<string,mixed> */
    private function overview(): array
    {
        $this->em()->clear();

        return $this->json($this->asOwner('GET', '/api/billing/overview'));
    }

    /** @param array<string,mixed> $body */
    private function asOwner(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->request($method, $path, $this->c->owner, $body, ['X-Workspace-Id' => $this->c->id()]);
    }

    private function workspace(): WorkspaceEntity
    {
        return $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
    }

    private function minutes(): CreatorMinutes
    {
        return $this->service(CreatorMinutes::class);
    }
}
