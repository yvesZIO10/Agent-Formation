<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessRole;
use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Security\AccessSerializationContext;

class ClientPresentationCommentResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ClientPresentationCommentEntity $comment
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $comment = $this->comment;
        $viewer = AccessSerializationContext::viewer();
        $ownsComment = $viewer !== null
            && ($comment->getAuthorUser()?->getId()->equals($viewer->getId()) ?? false);
        $manager = false;
        if ($viewer !== null) {
            try {
                /** @var AccessDecisionService $access */
                $access = \Application::make(AccessDecisionService::class);
                $manager = $access->decide($viewer, $comment->getPresentation())
                    ->role?->includes(AccessRole::MANAGER) ?? false;
            } catch (\Throwable) {
                $manager = false;
            }
        }

        return [
            'object' => 'client_presentation_comment',
            'id' => $comment->getId(),
            'block_id' => $comment->getBlockId(),
            'asset_type' => $comment->getAssetType(),
            'asset_id' => $comment->getAssetId(),
            'author_name' => $comment->getAuthorName(),
            'author_email' => $comment->getAuthorEmail(),
            'message' => $comment->getMessage(),
            'annotations' => $comment->getAnnotations(),
            'status' => $comment->getStatus(),
            'created_at' => new DateTimeResource($comment->getCreatedAt()),
            'updated_at' => new DateTimeResource($comment->getUpdatedAt()),
            'resolved_at' => $comment->getResolvedAt()
                ? new DateTimeResource($comment->getResolvedAt())
                : null,
            'capabilities' => [
                'edit' => $ownsComment || $manager,
                'delete' => $ownsComment || $manager,
                'moderate' => $manager,
            ],
        ];
    }
}
