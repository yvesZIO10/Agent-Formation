<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/** The creator approves the rehearsed version. Runs only on the click of the card (ConversationToolbox::CONFIRMED). */
final class ValidateScenarioTool extends TrainingTool
{
    public function name(): string
    {
        return 'validate_scenario';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Propose au créateur de valider la version répétée du scénario. Une carte apparaît dans le fil : seul son clic valide, '
                . "jamais une réponse écrite. Valider n'enregistre rien : l'enregistrement est une autre décision (start_recording).",
            'input_schema' => $this->schema([
                'version' => ['type' => 'integer', 'description' => 'Le numéro de la version à valider, tel que get_job_status le donne.'],
            ], ['version']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $request = $this->request($conversation);
        $this->sameVersion($request, $input['version'] ?? null);
        $this->requests->decide($request, $user, true);

        return ['validated' => true, 'next' => "Le scénario est validé. Propose de lancer l'enregistrement quand le créateur est prêt."]
            + $this->requests->progress($request);
    }
}
