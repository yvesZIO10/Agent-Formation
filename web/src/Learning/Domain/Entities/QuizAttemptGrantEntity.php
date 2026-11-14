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

/** One attempt more on a quiz, granted to a person by who follows them (lot 6, palier 4, PR 3): who, when. */
#[ORM\Entity]
#[ORM\Table(name: 'quiz_attempt_grant')]
#[ORM\Index(columns: ['quiz_id', 'user_id'])]
class QuizAttemptGrantEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: QuizEntity::class)]
    #[ORM\JoinColumn(name: 'quiz_id', nullable: false, onDelete: 'CASCADE')]
    private QuizEntity $quiz;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'granted_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $grantedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(QuizEntity $quiz, UserEntity $user, UserEntity $by)
    {
        $this->id = new Id();
        $this->workspace = $quiz->getWorkspace();
        $this->quiz = $quiz;
        $this->user = $user;
        $this->grantedBy = $by;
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

    public function getQuiz(): QuizEntity
    {
        return $this->quiz;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getGrantedBy(): ?UserEntity
    {
        return $this->grantedBy;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
