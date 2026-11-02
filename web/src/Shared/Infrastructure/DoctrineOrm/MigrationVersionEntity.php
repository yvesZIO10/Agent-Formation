<?php

declare(strict_types=1);

namespace Shared\Infrastructure\DoctrineOrm;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'migration')]
class MigrationVersionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 191, name: 'version')]
    private string $version;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'executed_at', nullable: true)]
    private ?DateTimeInterface $executedAt = null;

    #[ORM\Column(type: Types::INTEGER, name: 'execution_time', nullable: true)]
    private ?int $executionTime = null;
}
