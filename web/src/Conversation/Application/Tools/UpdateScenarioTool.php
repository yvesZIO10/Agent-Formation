<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/** A corrected scenario: a new version, rehearsed at once without a click (decision of lot 3). */
final class UpdateScenarioTool extends TrainingTool
{
    public function name(): string
    {
        return 'update_scenario';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Remplace les étapes du scénario par une version corrigée, puis la fait répéter aussitôt par l'agent, sans film. "
                . 'Envoie la liste complète des étapes, pas seulement celles qui changent. Lis-les d’abord avec get_job_status.',
            'input_schema' => $this->schema([
                'steps' => [
                    'type' => 'array',
                    'maxItems' => TrainingRequests::MAX_STEPS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'action' => ['type' => 'string', 'enum' => TrainingRequests::ACTIONS],
                            'cible' => ['type' => 'string', 'description' => "Ce que le geste vise, tel qu'on le voit à l'écran ; pour left_click_drag, le point de départ du glissé."],
                            'valeur' => ['type' => 'string', 'description' => "Le texte tapé ou la touche ; pour left_click_drag, le point d'arrivée du glissé, tel qu'on le voit à l'écran ; sinon vide."],
                            'avant' => ['type' => 'string', 'description' => "Ce qu'on voit avant le geste."],
                            'attendu' => ['type' => 'string', 'description' => "Ce qu'on doit voir après."],
                            'facultative' => ['type' => 'boolean'],
                            'irreversible' => ['type' => 'boolean', 'description' => 'Seulement la dernière étape, si rien ne la défait.'],
                            'commentaire' => ['type' => 'string', 'description' => "Ce que le tuto dit à cette étape, en une ou deux phrases (Markdown). L'agent ne le lit pas."],
                        ],
                        'required' => ['action', 'cible'],
                    ],
                ],
                'introduction' => ['type' => 'string', 'description' => 'Le début du tuto : ce que la personne va apprendre (Markdown, court).'],
                'conclusion' => ['type' => 'string', 'description' => 'La fin du tuto : le résultat obtenu (Markdown, court).'],
            ], ['steps']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $request = $this->request($conversation);
        try {
            $version = $this->requests->correct(
                $request,
                $user,
                is_array($input['steps'] ?? null) ? $input['steps'] : [],
                text: array_intersect_key($input, ['introduction' => true, 'conclusion' => true]),
            );
        } catch (InvalidArgumentException $invalid) {
            throw new RuntimeException('Scénario refusé : ' . $invalid->getMessage(), previous: $invalid);
        }

        return [
            'version' => $version->getNumber(),
            'next' => "La version {$version->getNumber()} part en répétition sur un poste de l'entreprise : un message en donnera le résultat dans ce fil.",
        ] + $this->requests->progress($request);
    }
}
