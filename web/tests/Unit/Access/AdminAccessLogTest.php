<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\AdminAccessLog;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName, Role};
use Workspace\Domain\Entities\WorkspaceEntity;

/** Trou n°6 : le propriétaire relit, avec les noms, ce que les administrateurs ont ouvert dans son espace. */
final class AdminAccessLogTest extends TestCase
{
    private const CONTRACTS = '0b7e2a4c-6c1f-4d7e-9a51-2f3c8d9e1a10';
    private const PAYROLL = '1c8f3b5d-7d2a-4e8f-8b62-3a4d9e0f2b21';
    private const PAYSLIP = '2d9a4c6e-8e3b-4f9a-9c73-4b5e0f1a3c32';

    private Connection $db;
    private SecurityAuditTrail $audit;
    private UserEntity $admin;
    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE security_audit_head (id INTEGER PRIMARY KEY, last_hash VARCHAR(64), updated_at VARCHAR(27))');
        $this->db->executeStatement("INSERT INTO security_audit_head VALUES (1, '" . str_repeat('0', 64) . "', '1970-01-01T00:00:00.000000Z')");
        $this->db->executeStatement('CREATE TABLE security_audit_log (sequence_id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' event_id VARCHAR(32), occurred_at VARCHAR(27), event_type VARCHAR(80), outcome VARCHAR(24),'
            . ' actor_type VARCHAR(32), actor_ref VARCHAR(64), subject_type VARCHAR(64), subject_ref VARCHAR(64),'
            . ' workspace_ref VARCHAR(64), metadata CLOB, build_sha VARCHAR(64), key_version INTEGER,'
            . ' previous_hash VARCHAR(64), entry_hash VARCHAR(64))');
        $this->audit = new SecurityAuditTrail($this->db, 'test', [1 => str_repeat('k', 32)], 1);

        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $this->workspace = $owner->getCurrentWorkspace();
        $this->admin = new UserEntity(new Email('admin@example.test'), new FirstName('Paul'), new LastName('Admin'));
        $this->admin->setRole(Role::ADMIN);
    }

    public function testTheOwnerReadsWhoOpenedWhatWithNamesAndCanFilterOnAFolder(): void
    {
        $ws = (string) $this->workspace->getId();
        $this->opened('work_folder', self::CONTRACTS, $ws);
        $this->opened('library_item', self::PAYSLIP, $ws, 'read');
        $this->opened('work_folder', self::PAYROLL, '9e8d7c6b-5a49-4382-9716-0a1b2c3d4e5f');

        $entries = $this->log()->entries($this->workspace);
        self::assertCount(2, $entries, 'another workspace stays out');
        self::assertSame(['Paul Admin', 'library_item', 'Fiche de paie', 'Paie', 'read'],
            [$entries[0]['admin'], $entries[0]['kind'], $entries[0]['item'], $entries[0]['folder'], $entries[0]['action']]);
        self::assertSame('Contrats', $entries[1]['item']);

        self::assertSame(['Fiche de paie'], array_column($this->log()->entries($this->workspace, self::PAYROLL), 'item'));
    }

    /** 27/10: a presentation or an Agent's work is named and found under its folder, not a blank line. */
    public function testOtherKindsAreNamedAndFiledUnderTheirFolder(): void
    {
        $ws = (string) $this->workspace->getId();
        $deck = '7c1e2d3f-4a5b-4c6d-8e7f-901234567890';
        $work = '6b0d1c2e-3f4a-4b5c-9d6e-7f8091a2b3c4';
        $this->db->executeStatement('CREATE TABLE agent_work_record (id VARCHAR(36), workspace_id VARCHAR(36), kind VARCHAR(32), payload CLOB)');
        $this->db->insert('agent_work_record', ['id' => $work, 'workspace_id' => $ws, 'kind' => 'mission',
            'payload' => json_encode(['prompt' => 'Relis les bulletins', 'sources' => [['type' => 'work_folder', 'id' => self::PAYROLL]]])]);
        $this->opened('client_presentation', $deck, $ws);
        $this->opened('agent_mission', $work, $ws);

        $entries = $this->log([['id' => $deck, 'name' => 'Bilan RH', 'folder' => self::PAYROLL]])->entries($this->workspace, self::PAYROLL);

        self::assertSame(['Relis les bulletins', 'Bilan RH'], array_column($entries, 'item'));
        self::assertSame(['Paie', 'Paie'], array_column($entries, 'folder'));
    }

    private function opened(string $type, string $id, string $workspaceId, string $capability = 'inspect'): void
    {
        $this->audit->record('access.admin_override', 'success', 'user', (string) $this->admin->getId(),
            $type, $id, $workspaceId, ['capability' => $capability, 'scope' => 'private']);
    }

    private function log(array $presentations = []): AdminAccessLog
    {
        if (!$this->db->createSchemaManager()->tablesExist(['agent_work_record'])) {
            $this->db->executeStatement('CREATE TABLE agent_work_record (id VARCHAR(36), workspace_id VARCHAR(36), kind VARCHAR(32), payload CLOB)');
        }
        $query = $this->createMock(Query::class);
        $query->method('setParameter')->willReturnSelf();
        // Folders, documents, then the other kinds in AdminAccessLog's order: presentations first.
        $query->method('getArrayResult')->willReturnOnConsecutiveCalls(
            [['id' => self::CONTRACTS, 'name' => 'Contrats'], ['id' => self::PAYROLL, 'name' => 'Paie']],
            [['id' => self::PAYSLIP, 'name' => 'Fiche de paie', 'folder' => self::PAYROLL]],
            $presentations, [], [], [], [], [],
        );
        $users = $this->createMock(EntityRepository::class);
        $users->method('findBy')->willReturn([$this->admin]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->db);
        $em->method('createQuery')->willReturn($query);
        $em->method('getRepository')->willReturn($users);

        return new AdminAccessLog($em, $this->audit);
    }
}
