<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Dataset\Domain\Entities\FileUnitEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class FileUnitResource implements JsonSerializable
{
    use Traits\SerializesResourceAccess;

    public function __construct(
        private FileUnitEntity $unit,
        private array $extend = []
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $u = $this->unit;

        $data = [
            'object' => 'file_unit',
            'id' => $u->getId(),
            'title' => $u->getTitle(),
            'cost' => $u->getCost(),
            'created_at' => new DateTimeResource($u->getCreatedAt()),
            // Une source sans vecteur reste utilisable, mais la recherche
            // sémantique ne la retrouvera pas : l'écran doit pouvoir le dire.
            'indexed' => $u->isIndexed(),
            'updated_at' => new DateTimeResource($u->getUpdatedAt()),
            'author' => $u->getUser()
                ? new AuthorResource($u->getUser())
                : null,
            'visibility' => $u->getVisibility(),
            'file' => new FileResource(
                $u->getFile(),
                '/api/sources/' . $u->getId() . '/content',
            ),
            ...$this->resourceAccessEnvelope($u),
        ];

        return $data;
    }
}
