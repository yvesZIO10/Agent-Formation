<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore, OperationBackfill};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
final class OperationBackfillTest extends TestCase
{
    public function testDryRunIsReadOnlyAndConfirmedResultSurvivesBackfill(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db); $connections = ['write' => ['connection_id' => 'account']];
        $attempt = $store->create('attempt', 'workspace', 'owner', 'first', ['configuration' => ['connections' => $connections]], 'mission');
        $payload = ['name' => 'write', 'arguments' => ['text' => 'hello'], 'context' => ['target' => 'folder'], 'result' => ['output' => 'confirmed', 'credits' => 3]];
        $payload['fingerprint'] = MissionStore::fingerprint(['write', $payload['arguments'], $connections, $payload['context']]);
        $op = $store->create('operation', 'workspace', 'owner', 'write', $payload, 'mission', 'done');
        $sql = iterator_to_array(OperationBackfill::statements($db), false);
        self::assertSame($op, $store->get($op['id']));
        foreach ($sql as [$statement, $parameters]) { $db->executeStatement($statement, $parameters); }
        $updated = $store->get($op['id']);
        self::assertSame('done', $updated['status']); self::assertSame($payload['result'], $updated['payload']['result']);
        self::assertSame($attempt['id'], $updated['payload']['attempt_id']);
        self::assertSame(MissionStore::fingerprint(['write', $payload['arguments'], $connections]), $updated['payload']['intent_fingerprint']);
        self::assertSame([], iterator_to_array(OperationBackfill::statements($db), false));
    }
}
