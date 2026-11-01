<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class QuotaTest extends HttpTestCase
{
    private Company $a;
    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->company('alpha', memberCap: 4);
        $this->b = $this->company('beta');
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET storage_cap_bytes = 100, video_minutes_cap = 2'
        );
        $this->em()->clear();
    }

    public function testAQuotaStopsAtItsCapAndARefusalTakesNothing(): void
    {
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 70));
        self::assertFalse($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 31));
        self::assertSame(70, $this->used($this->a, 'storage_bytes'));
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 30));
        self::assertSame(100, $this->used($this->a, 'storage_bytes'));
    }

    public function testMinutesAreCappedInSeconds(): void
    {
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::VIDEO_SECONDS, 120));
        self::assertFalse($this->quotas()->consume($this->workspace($this->a), Quota::VIDEO_SECONDS, 1));
    }

    public function testNullCapsAreUnlimited(): void
    {
        $this->connection()->executeStatement('UPDATE plan_snapshot SET storage_cap_bytes = NULL');
        $this->em()->clear();

        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, PHP_INT_MAX >> 8));
    }

    public function testAFailureOnOurSideCostsNothing(): void
    {
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::VIDEO_SECONDS, 120));

        $this->quotas()->release($this->workspace($this->a), Quota::VIDEO_SECONDS, 120);

        self::assertSame(0, $this->used($this->a, 'video_seconds'));
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::VIDEO_SECONDS, 120));
    }

    public function testAReleaseNeverGoesBelowZero(): void
    {
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 10));

        $this->quotas()->release($this->workspace($this->a), Quota::STORAGE_BYTES, 50);

        self::assertSame(0, $this->used($this->a, 'storage_bytes'));
    }

    public function testAnEmptyAmountIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 0);
    }

    public function testOneCompanyNeverTouchesTheCountersOfAnother(): void
    {
        self::assertTrue($this->quotas()->consume($this->workspace($this->b), Quota::STORAGE_BYTES, 100));
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 100));
        $this->quotas()->release($this->workspace($this->a), Quota::STORAGE_BYTES, 100);

        self::assertSame(100, $this->used($this->b, 'storage_bytes'));
        self::assertSame(0, $this->used($this->a, 'storage_bytes'));
    }

    public function testStoredBytesAndMembersSurviveAChangeOfSubscription(): void
    {
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 60));

        $workspace = $this->workspace($this->a);
        $next = new \Billing\Domain\Entities\SubscriptionEntity($workspace, $workspace->getSubscription()->getPlan());
        $next->grantPeriod();
        $workspace->subscribe($next);
        $this->em()->persist($next);
        $this->em()->flush();

        self::assertFalse($this->quotas()->consume($this->workspace($this->a), Quota::STORAGE_BYTES, 41));
    }

    public function testASeatIsTakenAtAcceptanceAndGivenBackAtDeparture(): void
    {
        $guest = $this->guest('guest@alpha.test');
        $accept = fn(): int => $this->request(
            'POST',
            '/api/workspaces/invitations/accept',
            $guest,
            ['token' => $this->a->invitationToken],
        )->getStatusCode();

        self::assertSame(200, $accept());
        self::assertSame(4, $this->used($this->a, 'members'), 'Three members, then the guest.');

        $response = $this->request('DELETE', "/api/workspaces/{$this->a->id()}/users/{$guest->getId()}", $this->a->owner);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $this->used($this->a, 'members'));
    }

    public function testTheCounterRefusesTheSeatEvenIfTheEntitySawRoom(): void
    {
        $guest = $this->guest('guest@alpha.test');
        // Three real members, cap 4: the seat left goes elsewhere, the entity does not know.
        self::assertTrue($this->quotas()->consume($this->workspace($this->a), Quota::MEMBERS, 1));

        $response = $this->request('POST', '/api/workspaces/invitations/accept', $guest, ['token' => $this->a->invitationToken]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(4, $this->used($this->a, 'members'), 'The transaction took nothing.');
        self::assertFalse($this->workspace($this->a)->hasUser($guest));
    }

    public function testAFileBelongsToItsCompany(): void
    {
        $this->insertFile($this->b->workspace);
        $this->scope()->reset();
        $this->scope()->enter($this->workspace($this->a), $this->a->owner);

        $seen = $this->em()->getRepository(\File\Domain\Entities\FileEntity::class)->findAll();
        self::assertSame([], $seen);

        $this->scope()->disable();
        self::assertCount(1, $this->em()->getRepository(\File\Domain\Entities\FileEntity::class)->findAll());
    }

    private function insertFile(WorkspaceEntity $workspace): void
    {
        $file = new \File\Domain\Entities\FileEntity(
            $this->workspace($this->b),
            new \File\Domain\ValueObjects\Storage('cdn'),
            new \File\Domain\ValueObjects\ObjectKey('a/video.mp4'),
            new \File\Domain\ValueObjects\Url(),
            new \File\Domain\ValueObjects\Size(5_000_000_000),
        );
        $this->em()->persist($file);
        $this->em()->flush();
        $this->em()->clear();
    }

    private function guest(string $email): UserEntity
    {
        $guest = $this->user($email);
        $this->em()->flush();

        return $guest;
    }

    private function workspace(Company $company): WorkspaceEntity
    {
        $this->em()->clear();

        return $this->em()->find(WorkspaceEntity::class, $company->workspace->getId());
    }

    private function quotas(): QuotaService
    {
        return $this->service(QuotaService::class);
    }

    private function used(Company $company, string $column): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT $column FROM workspace_usage WHERE workspace_id = ?",
            [$company->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }
}
