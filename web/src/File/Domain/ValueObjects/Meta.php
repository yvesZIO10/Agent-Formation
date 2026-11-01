<?php

declare(strict_types=1);

namespace File\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * Free-form bookkeeping attached to a file.
 *
 * Deliberately schemaless: the original client filename and the sniffed mime
 * type live here rather than in columns of their own, so the next thing a file
 * needs to remember costs no migration. Mirrors
 * Ai\Domain\ValueObjects\Meta -- kept as its own class rather than imported so
 * the two domains stay independent.
 */
#[ORM\Embeddable]
class Meta implements JsonSerializable
{
    #[ORM\Column(type: Types::JSON, name: 'meta', nullable: true)]
    public readonly ?array $data;

    public function __construct(?array $data = null)
    {
        $this->data = $data;
    }

    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->data;
    }
}
