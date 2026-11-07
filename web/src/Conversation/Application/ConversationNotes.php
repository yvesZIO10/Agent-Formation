<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * What the agent did, written by the platform in the thread of the request:
 * the creator who comes back finds it there. No call to Claude.
 */
final class ConversationNotes
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
    ) {
    }

    public function proposed(TrainingRequestEntity $request): void
    {
        $steps = count($request->getScenario()['etapes'] ?? []);
        $this->write($request, "Le scénario est prêt : {$steps} étape" . ($steps > 1 ? 's' : '')
            . ". Relisez-le, demandez une correction, ou validez-le quand il vous convient.");
    }

    public function runEnded(AgentRunEntity $run, ?string $reason): void
    {
        $request = $run->getTrainingRequest();
        $version = $request->getCurrentScenario()?->getNumber();
        $of = $version === null ? '' : " de la version {$version}";
        $why = $reason === null || trim($reason) === '' ? '' : ' : ' . rtrim(trim($reason), '.');

        $text = match ([$run->getKind(), $run->getStatus()]) {
            [AgentRunKind::EXPLORATION, AgentRunStatus::FAILED] => "L'agent n'a pas pu préparer le scénario{$why}.",
            [AgentRunKind::REHEARSAL, AgentRunStatus::SUCCEEDED] => "Répétition réussie{$of} : le scénario peut être validé.",
            [AgentRunKind::REHEARSAL, AgentRunStatus::FAILED] => "La répétition{$of} a échoué{$why}. Dites ce qu'il faut corriger.",
            [AgentRunKind::RECORDING, AgentRunStatus::SUCCEEDED] => 'Enregistrement terminé.',
            [AgentRunKind::RECORDING, AgentRunStatus::FAILED] => "L'enregistrement a échoué{$why}.",
            [AgentRunKind::EXPLORATION, AgentRunStatus::STOPPED],
            [AgentRunKind::REHEARSAL, AgentRunStatus::STOPPED],
            [AgentRunKind::RECORDING, AgentRunStatus::STOPPED] => "L'agent a été arrêté sur le poste (Ctrl+Alt+Q).",
            // A finished exploration already said its scenario is ready.
            default => null,
        };
        if ($text !== null) {
            $this->write($request, $text);
        }
    }

    private function write(TrainingRequestEntity $request, string $text): void
    {
        try {
            $thread = $this->em->getRepository(ConversationEntity::class)->findOneBy(['trainingRequest' => $request]);
            if ($thread instanceof ConversationEntity) {
                $this->turns->note($thread, $text);
            }
        } catch (Throwable) {
            // The agent's call succeeds even if the thread cannot be written: the request page shows the same.
        }
    }
}
