<?php

declare(strict_types=1);

namespace Option\Infrastructure\Security;

use Doctrine\ORM\EntityManagerInterface;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\Repositories\OptionRepositoryInterface;

final class OptionSecretMigrationService
{
    public function __construct(
        private OptionRepositoryInterface $options,
        private OptionStorageCodec $codec,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function run(
        OptionSecretMigrationMode $mode,
        ?string $afterKey,
        int $limit,
    ): OptionSecretMigrationReport {
        $report = new OptionSecretMigrationReport();
        $operation = function () use (
            $mode,
            $afterKey,
            $limit,
            $report,
        ): void {
            $this->processWindow($mode, $afterKey, $limit, $report);
            if ($this->isMutationMode($mode)) {
                $this->options->flush();
            }
        };

        if ($this->isMutationMode($mode)) {
            $this->entityManager->wrapInTransaction($operation);
            return $report;
        }

        $operation();
        return $report;
    }

    private function processWindow(
        OptionSecretMigrationMode $mode,
        ?string $afterKey,
        int $limit,
        OptionSecretMigrationReport $report,
    ): void {
        $window = $this->migrationWindow($mode, $afterKey, $limit + 1);
        $lastKey = null;
        $processed = 0;
        foreach ($window as $option) {
            if ($processed >= $limit) {
                $report->remaining = true;
                $report->nextCursor = is_string($lastKey)
                    ? base64_encode($lastKey)
                    : null;
                break;
            }
            $processed++;
            if (!$option instanceof OptionEntity) {
                $report->failed++;
                continue;
            }
            $this->processOption($mode, $option, $report);
            $lastKey = $option->getKey()->value;
        }
    }

    private function processOption(
        OptionSecretMigrationMode $mode,
        OptionEntity $option,
        OptionSecretMigrationReport $report,
    ): void {
        $report->records++;
        $stored = $option->getValue();
        if ($this->codec->isEnvelope($stored)) {
            $this->processEnvelope($mode, $option, $report);
            return;
        }

        if (
            !$this->codec->containsConfiguredSecrets(
                $option->getKey(),
                $stored->value,
            )
        ) {
            return;
        }

        $report->plaintext++;
        if ($mode->value === 'migrate') {
            $option->replaceStoredValue(
                $this->codec->encode($option->getKey(), $stored),
            );
            $report->migrated++;
            return;
        }
        if ($this->rejectsPlaintext($mode)) {
            $report->failed++;
        }
    }

    private function processEnvelope(
        OptionSecretMigrationMode $mode,
        OptionEntity $option,
        OptionSecretMigrationReport $report,
    ): void {
        $stored = $option->getValue();
        $plain = $this->codec->decode($option->getKey(), $stored);
        $report->encrypted++;
        $report->verified++;

        if (
            $mode->value !== 'rekey'
            || $this->codec->keyVersion($stored)
                === $this->codec->currentVersion()
        ) {
            return;
        }

        $option->replaceStoredValue(
            $this->codec->encode($option->getKey(), $plain),
        );
        $report->rekeyed++;
    }

    private function isMutationMode(OptionSecretMigrationMode $mode): bool
    {
        return $mode->value === 'migrate'
            || $mode->value === 'rekey';
    }

    private function rejectsPlaintext(OptionSecretMigrationMode $mode): bool
    {
        return $mode->value === 'verify'
            || $mode->value === 'rekey';
    }

    /** @return iterable<OptionEntity> */
    private function migrationWindow(
        OptionSecretMigrationMode $mode,
        ?string $afterKey,
        int $limit,
    ): iterable {
        if ($this->isMutationMode($mode)) {
            return $this->options->lockedMigrationWindow($afterKey, $limit);
        }

        return $this->options->migrationWindow($afterKey, $limit);
    }
}
