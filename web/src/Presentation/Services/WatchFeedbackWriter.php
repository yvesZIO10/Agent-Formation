<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Validation\WatchRequestValues;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchFeedbackEntity;
use Watch\Domain\Repositories\WatchFeedbackRepositoryInterface;

final readonly class WatchFeedbackWriter
{
    public function __construct(
        private WatchFeedbackRepositoryInterface $feedback,
        private WatchRequestValues $values,
    ) {
    }

    /**
     * @return array{payload:array<string,mixed>,created:bool}
     */
    public function record(
        WatchAlertEntity $alert,
        UserEntity $user,
        string $type,
        ?string $comment,
    ): array {
        $existing = $this->feedback->findForSignalAndUser(
            $alert->getSignal(),
            $user,
        );
        if ($existing !== null) {
            return [
                'payload' => $this->payload($existing),
                'created' => false,
            ];
        }

        $item = new WatchFeedbackEntity(
            $alert->getWatch(),
            $alert->getSignal(),
            $alert,
            $user,
            $this->values->feedbackType($type),
            $comment,
        );
        $this->feedback->add($item)->flush();

        return [
            'payload' => $this->payload($item),
            'created' => true,
        ];
    }

    /** @return array<string,mixed> */
    private function payload(WatchFeedbackEntity $feedback): array
    {
        return [
            'object' => 'watch_feedback',
            'id' => (string) $feedback->getId(),
            'signal_id' => (string) $feedback->getSignal()->getId(),
            'alert_id' => $feedback->getAlert()
                ? (string) $feedback->getAlert()->getId()
                : null,
            'type' => $feedback->getType()->value,
            'comment' => $feedback->getComment(),
            'created_at' => $feedback->getCreatedAt()->format(DATE_ATOM),
        ];
    }
}
