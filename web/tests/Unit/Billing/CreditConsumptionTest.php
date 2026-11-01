<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\Services\CreditConsumption;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/** t29 (06/10): where a workspace's credits went, each counted once, by folder and by member. */
final class CreditConsumptionTest extends TestCase
{
    private const WS = '019f50c7-4ab7-713a-8f0f-5938eed88492';
    private const YVES = '019f50c7-4ab0-728f-89c8-e40e3ca7cd57';
    private const AWA = '01a058f4-8674-7054-bc9c-dd77d251a5c0';
    private const CLIENT = '01a0adfd-c8d7-739e-84f8-d7ed2b0d11de';
    private const SUB = '01a0adf9-9a0a-71e6-927e-b16f849d27eb';

    public function testEachCostIsCountedOnceInTheRightFolderAndForTheRightMember(): void
    {
        $db = $this->database();
        $conversation = $this->item($db, 'conversation', self::YVES, self::CLIENT, 9999.0); // its total also holds the Agent below
        $this->message($db, $conversation, 40.0, '2026-10-01 10:00:00');
        $this->message($db, $conversation, 60.0, '2026-09-15 10:00:00'); // before the period
        $mission = Uuid::uuid7()->toString();
        $db->insert('agent_work_record', ['id' => $mission, 'kind' => 'mission', 'workspace_id' => self::WS, 'owner_id' => self::YVES, 'created_at' => strtotime('2026-10-02 09:00:00'),
            'payload' => json_encode(['charged_credits' => 500, 'conversation_id' => Uuid::fromBytes($conversation)->toString(), 'created_by_trigger' => 'chat'])]);
        $this->item($db, 'video', self::YVES, self::CLIENT, 300.0, '2026-10-02 09:30:00', ['agent_mission_id' => $mission]); // inside the 500
        $this->item($db, 'image', self::AWA, self::SUB, 55.0, '2026-10-03 11:00:00');
        $this->item($db, 'image', self::AWA, self::SUB, 20.0, '2026-10-03 12:00:00', [], true); // in the trash
        $this->item($db, 'image', self::AWA, null, 7.0, '2026-10-03 12:00:00');
        $db->insert('work_folder_closure', ['workspace_id' => Uuid::fromString(self::WS)->getBytes(), 'ancestor_folder_id' => Uuid::fromString(self::CLIENT)->getBytes(), 'descendant_folder_id' => Uuid::fromString(self::SUB)->getBytes(), 'depth' => 1], ['workspace_id' => ParameterType::BINARY, 'ancestor_folder_id' => ParameterType::BINARY, 'descendant_folder_id' => ParameterType::BINARY]);
        $db->insert('stat', ['discr' => 'usage', 'workspace_id' => Uuid::fromString(self::WS)->getBytes(), 'date' => '2026-10-02', 'metric' => 700], ['workspace_id' => ParameterType::BINARY]);

        $service = new CreditConsumption($db);
        $entries = $service->entries(self::WS, new DateTimeImmutable('2026-10-01'), new DateTimeImmutable('2026-10-31'));
        $tree = $service->folderTree(self::WS, self::CLIENT);
        $client = CreditConsumption::summary(array_values(array_filter($entries, fn ($e) => in_array($e['folder_id'], $tree, true))));

        // 40 of messages + 500 of Agent work + 55 + 20 in the sub-folder; not the conversation's 9 999, not the Agent's video.
        self::assertSame(615.0, $client['total']);
        self::assertSame(20.0, $client['trashed']);
        self::assertSame(['agent' => 500.0, 'image' => 75.0, 'conversation' => 40.0], $client['by_kind']);
        self::assertSame([self::YVES => 540.0, self::AWA => 75.0], $client['by_member']);
        self::assertSame(622.0, CreditConsumption::summary($entries)['total']);
        self::assertSame(700.0, $service->workspaceTotal(self::WS, new DateTimeImmutable('2026-10-01'), new DateTimeImmutable('2026-10-31')));
    }

    private function database(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE library_item (id BLOB, workspace_id BLOB, user_id BLOB, work_folder_id BLOB, discr TEXT, title TEXT, used_credit_count REAL, meta TEXT, deleted_at TEXT, created_at TEXT)');
        $db->executeStatement('CREATE TABLE message (id BLOB, conversation_id BLOB, used_credit_count REAL, created_at TEXT)');
        $db->executeStatement('CREATE TABLE agent_work_record (id TEXT, kind TEXT, workspace_id TEXT, owner_id TEXT, payload TEXT, created_at INTEGER)');
        $db->executeStatement('CREATE TABLE work_folder_closure (workspace_id BLOB, ancestor_folder_id BLOB, descendant_folder_id BLOB, depth INTEGER)');
        $db->executeStatement('CREATE TABLE stat (discr TEXT, workspace_id BLOB, date TEXT, metric REAL)');

        return $db;
    }

    private function item(Connection $db, string $kind, string $user, ?string $folder, float $cost, string $at = '2026-10-01 09:00:00', array $meta = [], bool $trashed = false): string
    {
        $id = Uuid::uuid7()->getBytes();
        $db->insert('library_item', ['id' => $id, 'workspace_id' => Uuid::fromString(self::WS)->getBytes(), 'user_id' => Uuid::fromString($user)->getBytes(),
            'work_folder_id' => $folder ? Uuid::fromString($folder)->getBytes() : null, 'discr' => $kind, 'title' => $kind, 'used_credit_count' => $cost,
            'meta' => json_encode((object) $meta), 'deleted_at' => $trashed ? '2026-10-04 00:00:00' : null, 'created_at' => $at], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY, 'work_folder_id' => ParameterType::BINARY]);

        return $id;
    }

    private function message(Connection $db, string $conversation, float $cost, string $at): void
    {
        $db->insert('message', ['id' => Uuid::uuid7()->getBytes(), 'conversation_id' => $conversation, 'used_credit_count' => $cost, 'created_at' => $at], ['id' => ParameterType::BINARY, 'conversation_id' => ParameterType::BINARY]);
    }
}
