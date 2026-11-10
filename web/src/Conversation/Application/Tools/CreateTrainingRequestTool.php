<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/** The request of the thread: the agent of a workstation explores it and proposes a scenario. */
final class CreateTrainingRequestTool extends TrainingTool
{
    public function name(): string
    {
        return 'create_training_request';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Crée la demande de tuto de ce fil. L'agent d'un poste de l'entreprise explore le logiciel, puis propose un scénario étape par étape. "
                . 'Un fil porte une seule demande en cours. Appelle cet outil quand le créateur a dit ce que le tuto doit montrer et dans quel logiciel.',
            'input_schema' => $this->schema([
                'prompt' => ['type' => 'string', 'description' => 'La tâche à montrer, en une ou deux phrases, comme le créateur la décrit.'],
                'software' => ['type' => 'string', 'enum' => array_column(TrainingSoftware::cases(), 'value')],
                'url' => ['type' => 'string', 'description' => "L'adresse de la page, seulement pour un site web."],
            ], ['prompt', 'software']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $current = $conversation->getTrainingRequest();
        $over = [TrainingRequestStatus::COMPLETED, TrainingRequestStatus::REJECTED, TrainingRequestStatus::FAILED];
        if ($current !== null && !in_array($current->getStatus(), $over, true)) {
            throw new ToolRefusal('Ce fil a déjà une demande en cours.', 'Suis-la avec get_job_status.');
        }

        $prompt = trim((string) ($input['prompt'] ?? ''));
        $software = TrainingSoftware::tryFrom((string) ($input['software'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 4000 || $software === null) {
            throw new RuntimeException('Il faut la tâche (4 000 caractères au plus) et un logiciel parmi : ' . implode(', ', array_column(TrainingSoftware::cases(), 'value')) . '.');
        }
        $url = isset($input['url']) ? trim((string) $input['url']) : null;
        if ($url !== null && $url !== '' && !preg_match('#^https?://#i', $url)) {
            throw new RuntimeException("L'adresse du site commence par http:// ou https://.");
        }

        try {
            $request = $this->requests->create($conversation->getWorkspace(), $user, $prompt, $software, $url ?: null);
        } catch (InvalidArgumentException) {
            throw new RuntimeException("Pour un site web, il faut l'adresse de la page.");
        }
        $conversation->attach($request);

        return ['created' => true, 'next' => "Un poste de l'entreprise va explorer la tâche et proposer un scénario : un message l'annoncera dans ce fil."]
            + $this->requests->progress($request);
    }
}
