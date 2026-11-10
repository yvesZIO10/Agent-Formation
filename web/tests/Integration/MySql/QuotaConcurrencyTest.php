<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;

/**
 * Real processes on real connections, released together. The data has to be
 * committed for them to see it, so this test cleans up after itself.
 */
final class QuotaConcurrencyTest extends HttpTestCase
{
    private const WORKERS = 8;

    private ?Company $c = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection()->rollBack();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->connection()->beginTransaction();
        parent::tearDown();
    }

    /** @dataProvider quotas */
    public function testConcurrentUsesNeverPassTheCap(string $quota, int $amount, int $expected): void
    {
        $this->c = $this->company('race', memberCap: 5);
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET storage_cap_bytes = 100, video_minutes_cap = 1 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        $outcomes = $this->race($quota, $amount);

        self::assertSame($expected, count(array_keys($outcomes, 'taken', true)), implode(',', $outcomes));
        self::assertSame(self::WORKERS - $expected, count(array_keys($outcomes, 'refused', true)), implode(',', $outcomes));

        $start = $quota === 'members' ? 3 : 0;
        self::assertSame(
            $start + $expected * $amount,
            (int) $this->connection()->fetchOne(
                $quota === 'creator_video'
                    ? 'SELECT video_seconds FROM member_usage WHERE workspace_id = ?'
                    : "SELECT $quota FROM workspace_usage WHERE workspace_id = ?",
                [$this->c->workspace->getId()->getValue()->getBytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    /** @return iterable<string,array{string,int,int}> */
    public static function quotas(): iterable
    {
        yield 'stored bytes: three of 30 fit in 100' => ['storage_bytes', 30, 3];
        yield 'video seconds: two of 25 fit in 60' => ['video_seconds', 25, 2];
        yield 'members: two seats left of 5' => ['members', 1, 2];
        yield 'minutes of a creator: two of 25 fit in 60' => ['creator_video', 25, 2];
    }

    /** @return list<string> */
    private function race(string $quota, int $amount): array
    {
        $workers = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $process = proc_open(
                ['php', dirname(__DIR__, 2) . '/quota-worker.php', $this->c->id(), $quota, (string) $amount],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            $workers[] = [$process, $pipes];
        }

        foreach ($workers as [, $pipes]) {
            self::assertSame('ready', $this->line($pipes[1]));
        }

        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fflush($pipes[0]);
        }

        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $outcomes[] = $this->line($pipes[1]);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }

        return $outcomes;
    }

    /**
     * The next line that says something: the application prints blank ones at boot.
     *
     * @param resource $pipe
     */
    private function line($pipe): string
    {
        do {
            $line = fgets($pipe);
        } while ($line !== false && trim($line) === '');

        return trim((string) $line);
    }

    private function cleanUp(): void
    {
        $connection = $this->connection();
        $this->em()->clear();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['workspace_usage', 'team_membership', 'team', 'workspace_invitation', 'workspace_membership', 'subscription', '`order`'] as $table) {
            $connection->executeStatement("DELETE t FROM $table t JOIN workspace w ON w.id = t.workspace_id WHERE w.name LIKE 'Societe race'");
        }
        $connection->executeStatement("DELETE FROM workspace WHERE name = 'Societe race'");
        $connection->executeStatement("DELETE FROM user WHERE email LIKE '%@race.test'");
        $connection->executeStatement("DELETE FROM plan_snapshot WHERE title = 'Plan race'");
        $connection->executeStatement("DELETE FROM plan WHERE title = 'Plan race'");
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }
}
