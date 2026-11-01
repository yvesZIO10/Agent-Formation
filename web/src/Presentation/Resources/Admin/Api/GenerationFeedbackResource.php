<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use Ai\Domain\Entities\GenerationFeedbackEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use User\Domain\Entities\UserEntity;

final class GenerationFeedbackResource implements JsonSerializable
{
    public function __construct(private GenerationFeedbackEntity $feedback)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $feedback = $this->feedback;

        return [
            'id' => $feedback->getId(),
            'library_item_id' => $feedback->getLibraryItem()->getId(),
            'workspace' => [
                'id' => $feedback->getWorkspace()->getId(),
                'name' => $feedback->getWorkspace()->getName(),
            ],
            'author' => $this->user($feedback->getUser()),
            'assignee' => $feedback->getAssignee()
                ? $this->user($feedback->getAssignee())
                : null,
            'sentiment' => $feedback->getSentiment(),
            'category' => $feedback->getCategory(),
            'comment' => $feedback->getComment(),
            'surface' => $feedback->getSurface(),
            'result_type' => $feedback->getResultType(),
            'ui_version' => $feedback->getUiVersion(),
            'model' => $feedback->getModel(),
            'error_code' => $feedback->getErrorCode(),
            'result_state' => $feedback->getResultState(),
            'status' => $feedback->getStatus(),
            'created_at' => new DateTimeResource($feedback->getCreatedAt()),
            'updated_at' => new DateTimeResource($feedback->getUpdatedAt()),
        ];
    }

    private function user(UserEntity $user): array
    {
        return [
            'id' => $user->getId(),
            'name' => trim($user->getFirstName()->value . ' ' . $user->getLastName()->value),
            'email' => $user->getEmail(),
        ];
    }
}
