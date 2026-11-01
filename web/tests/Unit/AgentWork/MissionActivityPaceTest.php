<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Infrastructure\Temporal\MissionActivity;
use PHPUnit\Framework\TestCase;
final class MissionActivityPaceTest extends TestCase
{
    public function testAParkedJobIsPolledLessOftenThanOneThatWorks(): void
    {
        self::assertSame(5, MissionActivity::delayFor('running', 5));
        self::assertSame(10, MissionActivity::delayFor('waiting_user', 5));
        self::assertSame(10, MissionActivity::delayFor('waiting_approval', 5));
        self::assertSame(60, MissionActivity::delayFor('waiting_budget', 5));
        self::assertSame(1, MissionActivity::delayFor('queued', 0));
    }

    public function testATickNeverStartsOnATransactionLeftOpen(): void
    {
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->beginTransaction();
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $activity = (new \ReflectionClass(MissionActivity::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($activity, 'em'))->setValue($activity, $em);
        (new \ReflectionMethod($activity, 'freshConnection'))->invoke($activity);
        self::assertFalse($db->isTransactionActive());
        // The next transaction works again, savepoints included.
        $db->beginTransaction();
        $db->beginTransaction();
        $db->rollBack();
        $db->commit();
        self::assertSame('1', (string) $db->fetchOne('SELECT 1'));
    }
}
