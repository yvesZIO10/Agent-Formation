<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Ai\Infrastructure\Services\Luma\LumaTemporaryInputSweeper;
use Cron\Domain\Events\CronEvent;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Config\Config;
use Throwable;

final class SweepLumaTemporaryInputs
{
    private const TTL_SECONDS = 86_400;
    private const MAX_DELETES = 200;
    private const MIN_INTERVAL_SECONDS = 3_300;

    public function __construct(
        private LumaTemporaryInputSweeper $sweeper,
        private LumaSweeperHeartbeat $heartbeat,
        private Config $config,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        unset($event);

        if (
            $this->config->get(
                'security.luma_temp_input_sweeper_enabled',
                false,
            ) !== true
            || $this->heartbeat->isFresh(self::MIN_INTERVAL_SECONDS)
        ) {
            return;
        }

        try {
            $report = $this->sweeper->sweep(
                true,
                self::TTL_SECONDS,
                self::MAX_DELETES,
            );
        } catch (Throwable $error) {
            $this->logger?->warning('Luma temporary-input sweep failed.', [
                'exception' => $error::class,
            ]);

            return;
        }

        if (
            !$report->isSuccessful()
            || !$this->heartbeat->recordSuccess($report->deleted)
        ) {
            $this->logger?->warning('Luma temporary-input sweep incomplete.', [
                'scanned' => $report->scanned,
                'candidates' => $report->candidates,
                'deleted' => $report->deleted,
                'failed' => $report->failed,
                'remaining' => $report->remaining,
            ]);

            return;
        }

        $this->logger?->info('Luma temporary-input sweep completed.', [
            'scanned' => $report->scanned,
            'deleted' => $report->deleted,
        ]);
    }
}
