<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\SpeechEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class SpeechResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(private SpeechEntity $speech)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $i = $this->speech;

        return [
            'object' => 'speech',
            'id' => $i->getId(),
            'model' => $i->getModel(),
            'visibility' => $i->getVisibility(),
            'is_temporary' => $i->isTemporary(),
            'expires_at' => new DateTimeResource($i->getExpiresAt()),
            'cost' => $i->getCost(),
            'created_at' => new DateTimeResource($i->getCreatedAt()),
            'updated_at' => new DateTimeResource($i->getUpdatedAt()),
            'params' => $i->getRequestParams(),
            'output_file' => new FileResource($i->getOutputFile()),
            'title' => $i->getTitle(),
            'state' => $i->getState(),
            'content' => $i->getContent(),
            'voice' => $i->getVoice() ? new VoiceResource($i->getVoice()) : null,
            'user' => new UserResource($i->getUser()),
            // The viewer's rights, for the Library's menu (r14), as the other items carry them.
            ...$this->resourceAccessEnvelope($i),
        ];
    }
}
