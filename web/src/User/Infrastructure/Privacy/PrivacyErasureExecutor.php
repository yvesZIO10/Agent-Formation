<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Throwable;
use User\Application\Privacy\ExternalPrivacyErasureAdapterInterface;
use User\Application\Privacy\PrivacyErasureStep;

final class PrivacyErasureExecutor
{
    public function __construct(
        private PrivacyErasureStore $store,
        private PrivacyErasureAssetStore $assets,
        private PrivacyGovernance $governance,
        private PrivacySubscriptionCanceller $subscriptions,
        private PrivacyStorageEraser $storage,
        private PrivacyDatabaseEraser $database,
        private ?ServiceCollectionInterface $externalAdapters = null,
    ) {
    }

    public function execute(
        string $requestId,
        PrivacyErasureStep $step
    ): void {
        $userId = $step === PrivacyErasureStep::FINALIZE
            ? null
            : $this->store->userId($requestId);

        match ($step) {
            PrivacyErasureStep::GOVERNANCE =>
                $this->assertGovernance($requestId),
            PrivacyErasureStep::CANCEL_SUBSCRIPTIONS =>
                $this->cancelSubscriptions($requestId, (string) $userId),
            PrivacyErasureStep::DELETE_EMBEDDINGS =>
                $this->storage->deleteEmbeddings($requestId),
            PrivacyErasureStep::DELETE_FILES =>
                $this->storage->deleteFiles($requestId),
            PrivacyErasureStep::DELETE_PRIVATE_DATA =>
                $this->deletePrivateData($requestId, (string) $userId),
            PrivacyErasureStep::ANONYMIZE_SHARED_AND_SUBJECT =>
                $this->anonymize($requestId, (string) $userId),
            PrivacyErasureStep::FINALIZE => $this->store->finalize($requestId),
        };
    }

    private function assertGovernance(string $requestId): void
    {
        $decision = $this->governance->decision(
            $this->store->subjectDigest($requestId)
        );
        if (!$decision->allowed) {
            throw new RuntimeException('Privacy governance blocks erasure.');
        }
    }

    private function cancelSubscriptions(
        string $requestId,
        string $userId
    ): void {
        $count = $this->subscriptions->cancelForUserId($userId);
        if ($count > 0) {
            $this->assets->incrementCounters(
                $requestId,
                ['subscriptions_cancelled' => $count]
            );
        }
    }

    private function deletePrivateData(
        string $requestId,
        string $userId
    ): void {
        // Subprocessors first: the local rows are what tells a retry which
        // remote credentials still have to be revoked, so they are deleted
        // only once every external system has confirmed.
        $this->eraseExternalSystems($userId);

        $this->assets->incrementCounters(
            $requestId,
            $this->database->deletePrivateData($requestId, $userId)
        );
    }

    /**
     * Asks every registered subprocessor to erase the subject.
     *
     * A system that is not configured has nothing to erase and is skipped; a
     * system that fails aborts the step, which the orchestrator retries.
     * Neither case may report an erasure that did not happen.
     */
    private function eraseExternalSystems(string $userId): void
    {
        if ($this->externalAdapters === null) {
            return;
        }

        $reference = Uuid::fromBytes($userId)->toString();

        /** @var ExternalPrivacyErasureAdapterInterface $adapter */
        foreach (
            $this->externalAdapters->ofType(
                ExternalPrivacyErasureAdapterInterface::class
            ) as $adapter
        ) {
            if (!$adapter->isReady()) {
                continue;
            }

            try {
                $adapter->erase($reference);
            } catch (Throwable $error) {
                throw new RuntimeException(
                    'External erasure failed for ' . $adapter->systemKey() . '.',
                    previous: $error,
                );
            }
        }
    }

    private function anonymize(
        string $requestId,
        string $userId
    ): void {
        $this->assets->incrementCounters(
            $requestId,
            $this->database->anonymizeSubject($requestId, $userId)
        );
    }
}
