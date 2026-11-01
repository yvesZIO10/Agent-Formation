<?php

declare(strict_types=1);

namespace Presentation\Services;

use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchReadStateEntity;
use Watch\Domain\Repositories\WatchReadStateRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;

final readonly class WatchReadMarker
{
    public function __construct(
        private WatchReadStateRepositoryInterface $readStates,
        private WatchSignalRepositoryInterface $signals,
    ) {
    }

    /** @return array<string,mixed> */
    public function mark(UserEntity $user, WatchEntity $watch): array
    {
        $state = $this->readStates->findFor($user, $watch);
        $isNew = $state === null;
        if ($state !== null) {
            $state->markRead();
        }

        $state ??= new WatchReadStateEntity($user, $watch);
        if ($isNew) {
            $this->readStates->add($state);
        }

        $this->readStates->flush();

        return [
            'object' => 'watch_read_state',
            'watch_id' => (string) $watch->getId(),
            'last_read_at' => $state->getLastReadAt()->format(DATE_ATOM),
            'unseen' => $this->signals->countUnseen(
                $watch,
                $state->getLastReadAt(),
            ),
        ];
    }
}
