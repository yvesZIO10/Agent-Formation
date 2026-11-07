<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/** Where the request of the thread stands: status, current version and its steps, the step the agent is at. */
final class GetJobStatusTool extends TrainingTool
{
    public function name(): string
    {
        return 'get_job_status';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lit l'état de la demande de ce fil : statut, version en cours du scénario et ses étapes, si elle a été répétée, "
                . "l'étape où en est l'agent, et la raison du dernier échec. Appelle-le avant de présenter ou de corriger le scénario.",
            'input_schema' => $this->schema(),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if ($conversation->getTrainingRequest() === null) {
            return ['status' => 'none', 'next' => 'Aucune demande dans ce fil : crée-la avec create_training_request.'];
        }

        return $this->requests->progress($this->request($conversation));
    }
}
