<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/** The current version played again, as it is, without a film. */
final class StartRehearsalTool extends TrainingTool
{
    public function name(): string
    {
        return 'start_rehearsal';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Fait rejouer la version en cours du scénario par l'agent, sans film, jusqu'avant l'étape irréversible. "
                . "Utile après un échec dû au poste plutôt qu'au scénario. Une correction par update_scenario lance déjà sa répétition.",
            'input_schema' => $this->schema(),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $request = $this->request($conversation);
        $this->requests->rehearse($request, $user);

        return ['next' => "La répétition part sur un poste de l'entreprise : un message en donnera le résultat dans ce fil."]
            + $this->requests->progress($request);
    }
}
