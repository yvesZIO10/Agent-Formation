<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionMandates;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
final class ConcurrentAdmissionTest extends TestCase
{
    public function testTwoProcessesCannotSpendTheSameMandateEnvelope(): void
    {
        $directory = sys_get_temp_dir() . '/avatawork-admission-' . bin2hex(random_bytes(8)); mkdir($directory);
        $database = $directory . '/test.sqlite'; $barrier = $directory . '/go'; $processes = [];
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $database]);
        try {
            $schema = new Schema(); AgentWorkSchema::addTo($schema);
            foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
            $store = new MissionStore($db);
            $mandate = (new MissionMandates($store))->create('qa', 'owner', ['accepted' => true, 'per_mission_cap' => 5, 'total_cap' => 5,
                'expires_at' => time() + 60, 'mission' => ['credit_cap' => 5]], 'consent');
            foreach (['first', 'second'] as $key) {
                $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/scripts/qa-mission-admission-worker.php', $database, $mandate['id'], $barrier, $key]);
                $process->setTimeout(15); $process->start(); $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while (!is_file($barrier . '.first') || !is_file($barrier . '.second')) {
                foreach ($processes as $process) { if (!$process->isRunning()) self::fail($process->getErrorOutput() . $process->getOutput()); }
                if (microtime(true) > $deadline) { self::fail('Both PHP processes must reach the admission barrier.'); }
                usleep(10000);
            }
            file_put_contents($barrier, 'start'); $outcomes = [];
            foreach ($processes as $process) { $process->wait(); self::assertTrue($process->isSuccessful(), $process->getErrorOutput()); $outcomes[] = $process->getOutput(); }
            sort($outcomes); self::assertSame(['admitted', 'budget_blocked'], $outcomes);
            self::assertCount(1, $store->list('mission', 'qa')); self::assertCount(1, $store->list('mandate_use', 'qa'));
            self::assertEquals(5, $store->get($mandate['id'])['payload']['committed']);
        } finally {
            foreach ($processes as $process) { if ($process->isRunning()) $process->stop(); }
            $db->close(); \Tests\Support\TemporaryDirectory::remove($directory);
        }
    }
}
