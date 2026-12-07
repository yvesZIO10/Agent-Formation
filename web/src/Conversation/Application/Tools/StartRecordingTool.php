<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/** The second click: a workstation films the validated version. Runs only on the click of the card. */
final class StartRecordingTool extends TrainingTool
{
    public function name(): string
    {
        return 'start_recording';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Propose au créateur de lancer l'enregistrement de la version validée. Une carte apparaît dans le fil : seul son clic lance le film, "
                . "étape irréversible comprise. Ne dis jamais que l'enregistrement a commencé avant le résultat de cet outil.",
            'input_schema' => $this->schema([
                'version' => ['type' => 'integer', 'description' => 'Le numéro de la version validée.'],
                'execution_target' => ['type' => 'string', 'enum' => ['workstation', 'cloud'], 'description' => "Cible d'enregistrement ('workstation' ou 'cloud')."],
            ], ['version']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $request = $this->request($conversation);
        $this->sameVersion($request, $input['version'] ?? null);
        $this->requests->record($request, $user);

        return ['recording' => 'queued', 'next' => "Un poste de l'entreprise va filmer le scénario : un message l'annoncera dans ce fil à la fin."]
            + $this->requests->progress($request);
    }
}
