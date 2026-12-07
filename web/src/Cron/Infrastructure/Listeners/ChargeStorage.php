<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\CreditRates;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;
use Ramsey\Uuid\Uuid;

/**
 * Crédit unifié: once a day, each company pays a day of the files it keeps, at the line « Stockage des fichiers »
 * (gigabytes a month). The day is the reference of its entry: a second run that day finds it and takes nothing.
 */
class ChargeStorage
{
    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private CreditMeter $meter,
        private CreditRates $rates,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        // No price set yet (no credits a dollar): nothing to take, and no need to look at every company each minute.
        if ($this->rates->creditsFor('storage:gb_month', 1) === null) {
            return;
        }
        $day = 'storage:' . date('Y-m-d');
        $rows = $this->db->fetchAllAssociative(
            "SELECT u.workspace_id, u.storage_bytes FROM workspace_usage u WHERE u.storage_bytes > 0"
                . " AND NOT EXISTS (SELECT 1 FROM credit_entry e WHERE e.workspace_id = u.workspace_id AND e.kind = 'storage' AND e.reference = ?)",
            [$day],
        );
        foreach ($rows as $row) {
            $workspace = $this->em->find(WorkspaceEntity::class, new Id(Uuid::fromBytes($row['workspace_id'])->toString()));
            if ($workspace !== null) {
                $this->meter->charge('storage', ['storage:gb_month' => (int) $row['storage_bytes'] / 1e9 / 30], $day, $workspace);
            }
        }
    }
}
