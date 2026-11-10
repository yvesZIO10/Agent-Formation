<?php

declare(strict_types=1);

/**
 * One separate process with its own MySQL connection, for QuotaConcurrencyTest:
 * says it is ready, waits for the go, consumes, prints the outcome.
 *
 *   php tests/quota-worker.php <workspace id> <quota> <amount>
 */

use Billing\Application\Services\CreatorMinutes;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Workspace\Domain\Entities\WorkspaceEntity;

$container = require dirname(__DIR__) . '/bootstrap/app.php';
$container->get(WorkspaceScope::class)->disable();

$workspace = $container->get(EntityManagerInterface::class)->find(WorkspaceEntity::class, new Id($argv[1]));
$quotas = $container->get(QuotaService::class);

echo "ready\n";
fgets(STDIN);

// The minutes of a creator (décision du 10/11): those of the owner here.
$taken = $argv[2] === 'creator_video'
    ? $container->get(CreatorMinutes::class)->consume($workspace, $workspace->getOwner(), (int) $argv[3])
    : $quotas->consume($workspace, Quota::from($argv[2]), (int) $argv[3]);

echo $taken ? "taken\n" : "refused\n";
