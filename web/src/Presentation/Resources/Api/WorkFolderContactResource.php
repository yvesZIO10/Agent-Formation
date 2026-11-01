<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;

class WorkFolderContactResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkFolderContactEntity $contact
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $contact = $this->contact;

        return [
            'object' => 'work_folder_contact',
            'id' => $contact->getId(),
            'folder' => $contact->getFolder()->getId(),
            'name' => $contact->getName(),
            'email' => $contact->getEmail(),
            'phone' => $contact->getPhone(),
            'role' => $contact->getRole(),
            'is_primary' => $contact->isPrimary(),
            'notes' => $contact->getNotes(),
            'created_at' => new DateTimeResource($contact->getCreatedAt()),
            'updated_at' => new DateTimeResource($contact->getUpdatedAt()),
        ];
    }
}
