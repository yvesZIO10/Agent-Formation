<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;

class ReconcileWorkspaceAllocations
{
    public function __construct(
        private EntityManagerInterface $em
    ) {}

    public function __invoke(CronEvent $event): void
    {
        $platform = $this->em
            ->getConnection()
            ->getDatabasePlatform();

        $platformClass = strtolower($platform::class);
        $isMysqlLike = str_contains($platformClass, 'mysql')
            || str_contains($platformClass, 'mariadb');

        if (!$isMysqlLike) {
            return;
        }

        $sql = <<<'SQL'
UPDATE workspace w
LEFT JOIN (
    SELECT
        workspace_id,
        COALESCE(
            SUM(
                CAST(
                    JSON_UNQUOTE(JSON_EXTRACT(meta, '$.reserved_credit'))
                    AS DECIMAL(23,11)
                )
            ),
            0
        ) AS allocated
    FROM library_item
    WHERE state IN (0, 1, 2)
        AND JSON_EXTRACT(meta, '$.reserved_credit') IS NOT NULL
    GROUP BY workspace_id
) x ON x.workspace_id = w.id
SET w.allocated_credit_count = COALESCE(x.allocated, 0)
WHERE COALESCE(w.allocated_credit_count, 0) <> COALESCE(x.allocated, 0)
SQL;

        $this->em->getConnection()->executeStatement($sql);
    }
}
