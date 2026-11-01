<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ClientPresentationRecipientResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ClientPresentationRecipientEntity $recipient
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $recipient = $this->recipient;

        return [
            'object' => 'client_presentation_recipient',
            'id' => $recipient->getId(),
            'name' => $recipient->getName(),
            'email' => $recipient->getEmail(),
            // Recipient capabilities are write-only secrets and cannot be
            // reconstructed from their digests. A fresh invitation issues a
            // new individual URL; this generic URL remains safe to display.
            'public_url' => '/p/' . $recipient->getPresentation()->getPublicToken(),
            'review_token_issued_at' => $recipient->getReviewTokenIssuedAt()
                ? new DateTimeResource($recipient->getReviewTokenIssuedAt())
                : null,
            'review_token_expires_at' => $recipient->getReviewTokenExpiresAt()
                ? new DateTimeResource($recipient->getReviewTokenExpiresAt())
                : null,
            'sent_at' => $recipient->getSentAt()
                ? new DateTimeResource($recipient->getSentAt())
                : null,
            'opened_at' => $recipient->getOpenedAt()
                ? new DateTimeResource($recipient->getOpenedAt())
                : null,
        ];
    }
}
