<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\ByokCreditEligibility;
use Billing\Domain\Services\UsageWindowService;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * C2-31: two requests that change the credits of the same workspace at the
 * same time both count. Each request is a separate database connection, as
 * two PHP processes would be.
 */
final class WorkspaceCreditLedgerTest extends MySqlTestCase
{
    private const EMAIL = 'credit-ledger@example.test';

    /** @var list<Connection> */
    private array $connections = [];

    private string $workspaceId = '';
    private string $userId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixture();

        $entityManager = $this->request();
        $user = new UserEntity(new Email(self::EMAIL), new FirstName('Credit'), new LastName('Ledger'));
        $workspace = $user->getCurrentWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        $this->workspaceId = (string) $workspace->getId()->getValue();
        $this->userId = (string) $user->getId()->getValue();
    }

    protected function tearDown(): void
    {
        $this->removeFixture();
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];

        parent::tearDown();
    }

    public function testTwoSimultaneousDebitsBothCount(): void
    {
        // Both requests load the workspace before either one writes.
        $first = $this->request();
        $second = $this->request();
        $workspaceOfFirst = $this->workspace($first);
        $workspaceOfSecond = $this->workspace($second);
        self::assertSame(100.0, (float) $workspaceOfSecond->getCreditCount()->value);

        $this->billing($first)->consume($workspaceOfFirst, new CreditCount(10));
        $this->billing($second)->consume($workspaceOfSecond, new CreditCount(10));

        self::assertSame(80.0, $this->storedBalance(), 'one of the two debits was lost');
        self::assertSame(80.0, (float) $workspaceOfSecond->getCreditCount()->value);
    }

    public function testCreditAndDebitInterleavedKeepAnExactBalance(): void
    {
        $first = $this->request();
        $second = $this->request();
        $workspaceOfFirst = $this->workspace($first);
        $workspaceOfSecond = $this->workspace($second);

        (new WorkspaceCreditLedger($first))->credit($workspaceOfFirst, new CreditCount(50));
        $this->billing($second)->consume($workspaceOfSecond, new CreditCount(30));
        $this->billing($first)->consume($workspaceOfFirst, new CreditCount(20));

        self::assertSame(100.0, $this->storedBalance());
    }

    public function testReservationCannotOverspendFromTwoRequests(): void
    {
        $first = $this->request();
        $second = $this->request();
        $workspaceOfFirst = $this->workspace($first);
        $workspaceOfSecond = $this->workspace($second);

        $this->billing($first)->reserve($workspaceOfFirst, new CreditCount(60));

        // Both requests saw 100 available; only 40 are left once the first
        // reservation is written.
        $this->expectException(\Ai\Domain\Exceptions\InsufficientCreditsException::class);
        $this->billing($second)->reserve($workspaceOfSecond, new CreditCount(60));
    }

    public function testChangeWaitsForTheRowLockHeldByAnotherRequest(): void
    {
        $holder = $this->newConnection();
        $holder->beginTransaction();
        $holder->executeQuery(
            'SELECT credit_count FROM workspace WHERE id = ? FOR UPDATE',
            [$this->bytes($this->workspaceId)],
            [ParameterType::BINARY],
        );

        $waiting = $this->request();
        $waiting->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $workspace = $this->workspace($waiting);
        $ledger = new WorkspaceCreditLedger($waiting);

        try {
            $ledger->credit($workspace, new CreditCount(5));
            self::fail('The change went through while another request held the row.');
        } catch (LockWaitTimeoutException) {
            // The lock is real: the change waited, then gave up.
        }
        $holder->rollBack();

        // The failed request is over; the next one applies the change.
        $retry = $this->request();
        (new WorkspaceCreditLedger($retry))->credit($this->workspace($retry), new CreditCount(5));
        self::assertSame(105.0, $this->storedBalance());
    }

    private function billing(EntityManagerInterface $entityManager): BillingService
    {
        $byok = $this->createStub(ByokCreditEligibility::class);
        $byok->method('willDeductCredits')->willReturn(true);

        return new BillingService(
            new UsageWindowService(6),
            $byok,
            $this->createStub(EventDispatcherInterface::class),
            'unpaced',
            false,
            new WorkspaceCreditLedger($entityManager),
        );
    }

    private function workspace(EntityManagerInterface $entityManager): WorkspaceEntity
    {
        $workspace = $entityManager->find(WorkspaceEntity::class, $this->workspaceId);
        self::assertInstanceOf(WorkspaceEntity::class, $workspace);

        return $workspace;
    }

    private function storedBalance(): float
    {
        return (float) $this->newConnection()->fetchOne(
            'SELECT credit_count FROM workspace WHERE id = ?',
            [$this->bytes($this->workspaceId)],
            [ParameterType::BINARY],
        );
    }

    /** An entity manager on its own connection: what a separate request has. */
    private function request(): EntityManagerInterface
    {
        $application = $this->service(EntityManagerInterface::class);

        return new EntityManager(
            $this->newConnection(),
            $application->getConfiguration(),
            $application->getEventManager(),
        );
    }

    private function newConnection(): Connection
    {
        $connection = DriverManager::getConnection($this->connection()->getParams());
        $this->connections[] = $connection;

        return $connection;
    }

    private function removeFixture(): void
    {
        $connection = $this->newConnection();
        $userId = $connection->fetchOne('SELECT id FROM user WHERE email = ?', [self::EMAIL]);
        if (!is_string($userId)) {
            return;
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $owned = ['affiliate' => 'user_id', 'workspace_user' => 'user_id', 'workspace' => 'owner_id', 'user' => 'id'];
        foreach ($owned as $table => $column) {
            $connection->executeStatement(
                'DELETE FROM `' . $table . '` WHERE `' . $column . '` = ?',
                [$userId],
                [ParameterType::BINARY],
            );
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function bytes(string $uuid): string
    {
        return \Ramsey\Uuid\Uuid::fromString($uuid)->getBytes();
    }
}
