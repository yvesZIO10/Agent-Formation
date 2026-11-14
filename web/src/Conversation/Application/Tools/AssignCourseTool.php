<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Assignments;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A published course or path given to follow, from the thread (lot 6,
 * palier 4, PR 2): always on the click of its card (ConversationToolbox::CONFIRMED),
 * since its people are enrolled and told at once.
 */
final class AssignCourseTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Assignments $assignments,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'assign_course';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Attribue une formation ou un parcours publié : à une personne (son e-mail), à une équipe (son nom), ou à toute l'entreprise. "
                . "Obligatoire : une échéance est requise, des relances partiront, et la personne sera « en retard » une fois passée. Conseillé : dans « À faire », sans relance. "
                . "Les personnes sont inscrites et prévenues (cloche et e-mail) ; une attribution à une équipe suit ses membres. "
                . "Une carte apparaît toujours : seul le clic du créateur attribue, jamais une réponse écrite. "
                . "Les formations viennent de find_tutorials, un parcours de build_path.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation (ou path)."],
                'path' => ['type' => 'string', 'description' => "L'identifiant du parcours (ou course)."],
                'target' => ['type' => 'string', 'enum' => ['user', 'team', 'company'], 'description' => "user : une personne ; team : une équipe ; company : toute l'entreprise."],
                'user' => ['type' => 'string', 'description' => "L'e-mail de la personne, si target vaut user."],
                'team' => ['type' => 'string', 'description' => "Le nom de l'équipe, si target vaut team."],
                'due_on' => ['type' => 'string', 'description' => "L'échéance, un jour au format AAAA-MM-JJ : requise si obligatoire."],
                'mandatory' => ['type' => 'boolean', 'description' => 'true : obligatoire ; false : conseillé.'],
            ], ['target', 'mandatory']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $done = $this->assignments->create($conversation->getWorkspace(), $user, $input);

        return [
            'assignment' => $done,
            'url' => '/app/assignments',
            'applied' => "Attribué après le clic du créateur : {$done['people']} personne(s) inscrite(s) et prévenue(s).",
        ];
    }
}
