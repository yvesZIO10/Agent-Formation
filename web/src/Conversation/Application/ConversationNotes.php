<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ProviderNames;
use Throwable;

/**
 * What the agent did, written by the platform in the thread of the request: the creator who comes back finds it there.
 * When there is something to check, to mend or to go on with, the agent of the thread is woken too
 * (ConversationTurns::report); a step whose result is still on its way does not wake it.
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
            . ". Relisez-le, demandez une correction, ou validez-le quand il vous convient." . $this->leftBehind($request), true);
    }

    /**
     * Word, Excel, PowerPoint and Access work on a fresh copy, a website on what it shows: only another software
     * keeps what the exploration and the rehearsal entered (decided on 10/11: say it until the agent undoes it).
     */
    private function leftBehind(TrainingRequestEntity $request): string
    {
        if ($request->getSoftware() !== TrainingSoftware::APPLICATION) {
            return '';
        }

        return " Attention : ce que l'agent a saisi pendant l'exploration et la répétition reste dans « {$request->getApplication()} ». "
            . 'Vérifiez-le avant le film, et travaillez de préférence dans un environnement de test.';
    }

    public function runEnded(AgentRunEntity $run, ?string $reason): void
    {
        $request = $run->getTrainingRequest();
        $version = $request->getCurrentScenario()?->getNumber();
        $of = $version === null ? '' : " de la version {$version}";
        // The agent opens its reason with the same words as the note (main.rs, raison()): said once is enough.
        $reason = preg_replace("/^L'agent n'a pas pu faire la tâche : /u", '', trim((string) $reason));
        $why = $reason === null || $reason === '' ? '' : ' : ' . rtrim(ProviderNames::hide($reason), '.');

        $kind = $run->getKind();
        $status = $run->getStatus();
        // What the request became says more than the run: an exploration
        // "succeeded" without a scenario has failed all the same.
        $failed = $request->getStatus() === TrainingRequestStatus::FAILED;

        // Each with whether the agent has something to do with it now. Stopped by hand, it is not to start again by itself.
        [$text, $wakes] = match (true) {
            $status === AgentRunStatus::STOPPED => ["L'agent a été arrêté sur le poste (Ctrl+Alt+Q).", false],
            $status === AgentRunStatus::POSTPONED => ["Reportée sur le poste « {$run->getWorkstation()->getName()->value} » : la demande attend. "
                . 'Ce poste la reprendra dans 10 minutes, ou un autre poste libre la prendra avant.', false],
            $kind === AgentRunKind::EXPLORATION && $failed
                => ["L'agent n'a pas pu préparer le scénario" . ($why ?: " : il n'en a proposé aucun") . '.', true],
            $kind === AgentRunKind::REHEARSAL && $status === AgentRunStatus::SUCCEEDED
                => ["Répétition réussie{$of} : le scénario peut être validé." . $this->leftBehind($request), true],
            $kind === AgentRunKind::REHEARSAL => ["La répétition{$of} a échoué{$why}. Dites ce qu'il faut corriger.", true],
            $kind === AgentRunKind::RECORDING && !$failed => [$this->recorded($run), false],
            $kind === AgentRunKind::RECORDING => ["L'enregistrement a échoué{$why}.", true],
            $kind === AgentRunKind::RETOUCH && $status === AgentRunStatus::SUCCEEDED
                => ['La retouche est faite sur le poste : la vidéo retouchée arrive, avec sa voix off.', false],
            $kind === AgentRunKind::RETOUCH => ["La retouche sur le poste a échoué{$why}. La vidéo reste telle qu'elle était.", true],
            $kind === AgentRunKind::REPLAY_CHECK && $status === AgentRunStatus::SUCCEEDED
                => ['Vérification du logiciel terminée : le détail des chapitres modifiés est disponible pour décision.', true],
            $kind === AgentRunKind::REPLAY_CHECK => ["La vérification du logiciel a échoué{$why}. Les formations publiées restent intactes.", true],
            $kind === AgentRunKind::REPLAY_CHAPTERS && $status === AgentRunStatus::SUCCEEDED
                => ['Les chapitres modifiés ont été refilmés : assemblage partiel en cours avant validation.', false],
            $kind === AgentRunKind::REPLAY_CHAPTERS => ["Le ré-enregistrement partiel a échoué{$why}. Les formations publiées restent intactes.", true],
            // A finished exploration already said its scenario is ready.
            default => [null, false],
        };
        if ($text !== null) {
            $this->write($request, $text, $wakes);
        }
    }

    /** The end of a film, in words: what was filmed, how long it lasted, where the video is. */
    private function recorded(AgentRunEntity $run): string
    {
        $request = $run->getTrainingRequest();
        $steps = count($request->getScenario()['etapes'] ?? []);
        $seconds = $run->getDurationSeconds();
        $text = 'Enregistrement terminé';
        $version = $request->getCurrentScenario()?->getNumber();
        if ($version !== null) {
            $text .= " : la version {$version}, {$steps} étape" . ($steps > 1 ? 's' : '');
        }
        if ($seconds !== null) {
            $text .= sprintf(', filmée en %d min %02d s', intdiv($seconds, 60), $seconds % 60);
        }

        return $text . ". La vidéo est en cours d'envoi : un message dira quand elle sera prête à regarder. Les aperçus de la répétition ont été effacés.";
    }

    /** The media worker has made the video: the thread shows its player under this note. */
    public function videoReady(TrainingRequestEntity $request, bool $voiceComing = false): void
    {
        $this->write($request, 'La vidéo est prête : vous pouvez la regarder ici, avec ses chapitres et ses sous-titres.'
            . ($voiceComing ? ' La voix off est en cours de montage : un message dira quand elle sera ajoutée.' : ''), !$voiceComing);
    }

    /** The voice-over is in the video. Same opening words as above: the thread shows the player under it too. */
    public function montageReady(TrainingRequestEntity $request): void
    {
        $this->write($request, 'La vidéo est prête avec sa voix off : vous pouvez la regarder ici, les sous-titres suivent la voix.', true);
    }

    public function montageFailed(TrainingRequestEntity $request, string $reason): void
    {
        $this->write($request, "La voix off n'a pas pu être ajoutée : " . rtrim(ProviderNames::hide($reason), '.') . '. La vidéo reste lisible sans voix.', true);
    }

    /** The scenario of a film is written: its creator reads it in the canvas, and a click starts the film. */
    public function filmPlanned(TrainingRequestEntity $request, bool $again = false): void
    {
        $this->write($request, ($again ? 'Le scénario du film est corrigé' : 'Le scénario du film est prêt')
            . ' : relisez-le dans le canevas. Validez-le pour lancer la fabrication, ou dites ici ce qu’il faut changer.', true);
    }

    /** The film studio gave up after its last try. */
    public function filmFailed(TrainingRequestEntity $request, string $reason): void
    {
        $this->write($request, "Le film n'a pas pu être fabriqué : " . rtrim(ProviderNames::hide($reason), '.') . '. Redemandez-le pour le refaire.', true);
    }

    public function videoFailed(TrainingRequestEntity $request, string $reason): void
    {
        $this->write($request, "La vidéo n'a pas pu être préparée : " . rtrim(ProviderNames::hide($reason), '.') . ". Relancez l'enregistrement pour la refaire.", true);
    }

    /** @param list<int> $steps */
    public function replayReadyForValidation(TrainingRequestEntity $request, array $steps): void
    {
        $count = count($steps);
        $label = $count === 1 ? "le chapitre {$steps[0]}" : ($count > 1 ? "{$count} chapitres (" . implode(', ', $steps) . ')' : 'les chapitres modifiés');
        $this->write(
            $request,
            "La nouvelle version est prête à valider ({$label} mis à jour). Comparez avant/après et validez pour mettre à jour vos formations publiées.",
            true,
        );
    }

    /** @param bool $wakes Whether the agent has something to do with it. */
    private function write(TrainingRequestEntity $request, string $text, bool $wakes = false): void
    {
        try {
            $thread = $this->em->getRepository(ConversationEntity::class)->findOneBy(['trainingRequest' => $request]);
            if ($thread instanceof ConversationEntity) {
                $wakes ? $this->turns->report($thread, $text) : $this->turns->note($thread, $text);
            }
        } catch (Throwable) {
            // The agent's call succeeds even if the thread cannot be written: the request page shows the same.
        }
    }
}
