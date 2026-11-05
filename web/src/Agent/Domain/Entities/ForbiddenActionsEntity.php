<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\TrainingSoftware;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the agent must never do in one software, as a company wrote it. The
 * guard of the agent checks every gesture against it before it is made.
 * Without a row, the list of the brief applies: never none.
 */
#[ORM\Entity]
#[ORM\Table(name: 'agent_forbidden_actions')]
#[ORM\UniqueConstraint(columns: ['workspace_id', 'software'])]
class ForbiddenActionsEntity implements WorkspaceScoped
{
    /** The same list as the agent, which applies it when the platform sends none. */
    public const DEFAULTS = [
        'valider un paiement, un virement ou une commande',
        'supprimer un élément, un fichier ou un compte',
        'envoyer un message, un courriel ou un document à quelqu\'un',
        'clôturer ou valider définitivement une période, un exercice, une écriture ou un dossier',
    ];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, enumType: TrainingSoftware::class, length: 16)]
    private TrainingSoftware $software;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $actions;

    /** @param list<string> $actions */
    public function __construct(WorkspaceEntity $workspace, TrainingSoftware $software, array $actions)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->software = $software;
        $this->actions = $actions;
    }

    public function getSoftware(): TrainingSoftware
    {
        return $this->software;
    }

    /** @return list<string> */
    public function getActions(): array
    {
        return $this->actions;
    }

    /** @param list<string> $actions */
    public function replace(array $actions): void
    {
        $this->actions = $actions;
    }
}
