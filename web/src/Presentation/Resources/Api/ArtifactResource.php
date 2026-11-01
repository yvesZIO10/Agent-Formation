<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ArtifactEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ArtifactResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    /**
     * @param array $extend `versions` embeds every revision, so a client that
     *                      needs an older one can open it — and step through
     *                      the rest — without a second request.
     */
    public function __construct(
        private ArtifactEntity $artifact,
        private array $extend = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $artifact = $this->artifact;
        $content = $artifact->getContent()->value;
        $conversation = $artifact->getConversation();

        $data = [
            'object' => 'artifact',
            'id' => $artifact->getId(),
            'model' => $artifact->getModel(),
            'visibility' => $artifact->getVisibility(),
            'is_temporary' => $artifact->isTemporary(),
            'expires_at' => new DateTimeResource($artifact->getExpiresAt()),
            'cost' => $artifact->getCost(),
            'created_at' => new DateTimeResource($artifact->getCreatedAt()),
            'updated_at' => new DateTimeResource($artifact->getUpdatedAt()),

            'identifier' => $artifact->getIdentifier(),
            'title' => $artifact->getTitle(),
            'format' => $artifact->getFormat(),
            'kind' => $artifact->getKind(),
            'language' => $artifact->getLanguage(),
            'version' => $artifact->getVersion(),
            'content' => $artifact->getContent(),
            'size' => $content === null ? 0 : strlen($content),

            'conversation_id' => $conversation?->getId(),
            'user' => new UserResource($artifact->getUser()),
        ];

        if (in_array('versions', $this->extend)) {
            $data['versions'] = array_map(
                fn($v) => new ArtifactVersionResource($v),
                iterator_to_array($artifact->getVersions())
            );
        }

        $data += $this->resourceAccessEnvelope($artifact);

        return $data;
    }
}
