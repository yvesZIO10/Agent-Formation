<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A person reached by an assignment: enrolled, and told once, by the bell and an e-mail. */
#[ORM\Entity]
#[ORM\Table(name: 'assignment_notice')]
#[ORM\UniqueConstraint(columns: ['assignment_id', 'user_id'])]
class AssignmentNoticeEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: AssignmentEntity::class)]
    #[ORM\JoinColumn(name: 'assignment_id', nullable: false, onDelete: 'CASCADE')]
    private AssignmentEntity $assignment;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(AssignmentEntity $assignment, UserEntity $user)
    {
        $this->id = new Id();
        $this->workspace = $assignment->getWorkspace();
        $this->assignment = $assignment;
        $this->user = $user;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    /** When the person was reached: the start of their time to finish. */
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getAssignment(): AssignmentEntity
    {
        return $this->assignment;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }
}
