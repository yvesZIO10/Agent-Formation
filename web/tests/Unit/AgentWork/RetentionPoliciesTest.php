<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\{MissionAccountingArchive, MissionRetentionPolicies};
use AgentWork\Infrastructure\{RuntimeProfile};
use AgentWork\Infrastructure\Persistence\{MissionStore, AgentWorkSchema};
use AgentWork\Domain\MissionException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;

final class RetentionPoliciesTest extends TestCase
{
    private function fixture(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]); $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db); $profile = new RuntimeProfile(['retention' => ['platform' => ['accounting' => ['minimum_days' => 2]]]], $store);
        [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        return [$store, $profile, new MissionRetentionPolicies($store, $profile), $admin];
    }
    public function testPublicationIsImmutableIdempotentAndRejectsAStaleReview(): void
    {
        [$store, $profile, $service, $admin] = $this->fixture();
        $input = ['reviewed' => true, 'policy' => ['version' => 'v1', 'platform' => ['accounting' => ['days' => 3, 'minimum_days' => 2]]]];
        $first = $service->publish($admin, $input, 'publish');
        self::assertSame($first['id'], $service->publish($admin, $input, 'publish')['id']);
        self::assertSame('v1', $profile->get('retention')['version']);
        $input['policy']['version'] = 'v2';
        try { $service->publish($admin, $input, 'stale'); self::fail('Stale publication accepted'); }
        catch (MissionException $e) { self::assertSame('retention_policy_review_stale', $e->reason); }
        self::assertCount(1, $store->list('retention_policy', 'platform'));
        $input['previous_version'] = 'v1'; $input['policy']['platform']['accounting']['minimum_days'] = 0;
        $this->expectException(MissionException::class); $service->publish($admin, $input, 'invalid-constraint');
    }
    public function testExplicitAdoptionResumesAnArchiveWithoutChangingKnownMissionDurations(): void
    {
        [$store, $profile, $service, $admin] = $this->fixture();
        $service->publish($admin, ['reviewed' => true, 'policy' => ['version' => 'v1', 'platform' => ['accounting' => ['days' => 3, 'minimum_days' => 2], 'traces' => ['days' => 5]]]], 'publish');
        $archive = $store->create('accounting', 'ws', MissionAccountingArchive::OWNER, 'old', ['charged_credits' => 20]);
        MissionAccountingArchive::scheduleExpiry($store, $archive);
        $command = ['resource_id' => $archive['id'], 'version' => 'v1', 'reviewed' => true];
        $first = $service->adopt($admin, $command, 'adopt');
        self::assertSame($first['id'], $service->adopt($admin, $command, 'adopt')['id']);
        self::assertSame('pending', $store->list('accounting_retention', 'ws', $archive['id'])[0]['status']);
        self::assertSame(3, $store->get($archive['id'])['payload']['accounting_retention']['rule']['days']);
        $mission = $store->create('mission', 'ws', 'owner', 'old-mission', ['retention' => ['version' => 'old', 'categories' => ['traces' => ['days' => 2]]]]);
        $service->adopt($admin, ['resource_id' => $mission['id'], 'version' => 'v1', 'reviewed' => true], 'adopt-mission');
        self::assertSame(2, $store->get($mission['id'])['payload']['retention']['categories']['traces']['days']);
        [$member] = Fixtures::userAndWorkspace();
        $this->expectException(MissionException::class); $service->current($member);
    }
}
