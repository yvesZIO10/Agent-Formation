<?php

declare(strict_types=1);

namespace Presentation\Services;

use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Repositories\WatchReadStateRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;

final readonly class WatchCollectionSelector
{
    public function __construct(
        private WatchRunRepositoryInterface $runs,
        private WatchSignalRepositoryInterface $signals,
        private WatchAlertRepositoryInterface $alerts,
        private WatchDigestRepositoryInterface $digests,
        private WatchDocumentRepositoryInterface $documents,
        private ?WatchReadStateRepositoryInterface $readStates = null,
    ) {
    }

    /** @param array<string,mixed> $query */
    public function select(
        WatchEntity $watch,
        string $path,
        array $query,
        ?UserEntity $user,
    ): WatchCollectionSelection {
        if (str_ends_with($path, '/runs')) {
            return new WatchCollectionSelection(
                $this->runs->filterByWatch($watch),
                'Presentation\Resources\Api\WatchRunResource',
            );
        }

        if (str_ends_with($path, '/signals')) {
            return $this->signals($watch, $query, $user);
        }

        if (str_ends_with($path, '/documents')) {
            return new WatchCollectionSelection(
                $this->documents->filterByWatch($watch),
                'Presentation\Resources\Api\WatchDocumentResource',
            );
        }

        if (str_ends_with($path, '/alerts')) {
            return new WatchCollectionSelection(
                $this->alerts->filterByWatch($watch),
                'Presentation\Resources\Api\WatchAlertResource',
            );
        }

        return new WatchCollectionSelection(
            $this->digests->filterByWatch($watch),
            'Presentation\Resources\Api\WatchDigestResource',
        );
    }

    /** @param array<string,mixed> $query */
    private function signals(
        WatchEntity $watch,
        array $query,
        ?UserEntity $user,
    ): WatchCollectionSelection {
        $repository = ($query['review_only'] ?? null) === 'true'
            ? $this->signals->filterReviewQueue($watch)
            : $this->signals->filterByWatch($watch);
        $readState = $user !== null && $this->readStates !== null
            ? $this->readStates->findFor($user, $watch)
            : null;

        return new WatchCollectionSelection(
            $repository,
            'Presentation\Resources\Api\WatchSignalResource',
            [
                'unseen' => $this->signals->countUnseen(
                    $watch,
                    $readState?->getLastReadAt(),
                ),
                'last_read_at' => $readState
                    ?->getLastReadAt()
                    ->format(DATE_ATOM),
            ],
        );
    }
}
