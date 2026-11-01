<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ConversationEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ConversationResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private ConversationEntity $conversation,
        private array $extend = []
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $conv = $this->conversation;
        $lastMessage = $conv->getLastMessage();
        $preview = trim((string) ($lastMessage?->getText() ?? ''));
        if (mb_strlen($preview) > 240) {
            $preview = rtrim(mb_substr($preview, 0, 237)) . '...';
        }

        $messageCount = iterator_count($conv->getMessages());

        $data = [
            'object' => 'conversation',
            'id' => $conv->getId(),
            'visibility' => $conv->getVisibility(),
            'is_temporary' => $conv->isTemporary(),
            'expires_at' => new DateTimeResource($conv->getExpiresAt()),
            'cost' => $conv->getCost(),
            'created_at' => new DateTimeResource($conv->getCreatedAt()),
            'updated_at' => new DateTimeResource($conv->getUpdatedAt()),
            'title' => $conv->getTitle(),
            'state' => $conv->getState(),
            'user' => new UserResource($conv->getUser()),
            'meta' => $conv->getMeta(),
            'is_pinned' => $conv->isPinned(),
            'pinned_at' => new DateTimeResource($conv->getPinnedAt()),
            'message_count' => $messageCount,
            'preview' => $preview,

            // Present when the conversation was started from a Writer preset,
            // which the chat page renders as a heading above the first message.
            // PresetResource deliberately omits `template` — that omission is
            // load-bearing here, since the preset's prompt is the one thing the
            // user must never see.
            'preset' => $conv->getPreset()
                ? new PresetResource($conv->getPreset()) : null,
        ];

        if (in_array('messages', $this->extend)) {
            $messages = [];
            foreach ($conv->getMessages() as $msg) {
                $messages[] = new MessageResource($msg);
            }

            $data['messages'] = $messages;
        }

        $data += $this->resourceAccessEnvelope($conv);

        return $data;
    }
}
