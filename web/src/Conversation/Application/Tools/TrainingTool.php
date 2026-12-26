<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequestConflict;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * A tool on the request of its thread, and only that one: in the company of
 * the thread, by its creator, never by a learner. A refusal is a French
 * sentence Claude reads back.
 */
abstract class TrainingTool implements ConversationTool
{
    public function __construct(
        protected TrainingRequests $requests,
        private WorkspaceMembershipRepositoryInterface $memberships,
    ) {
    }

    /** @param array<string,mixed> $input */
    abstract protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array;

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if (!$conversation->isOwnedBy($user) || $role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul le créateur de ce fil peut agir sur sa demande.');
        }

        try {
            return $this->run($conversation, $user, $input);
        } catch (TrainingRequestConflict $conflict) {
            if ($conflict->reason === TrainingRequestConflict::FINISHED) {
                throw new ToolRefusal('Cette demande est terminée : son scénario ne change plus.', 'Si sa vidéo est prête, corrige-la avec edit_video '
                    . "(le titre, ce que dit la voix, la voix et son rythme, une pause, une étape retirée, les sous-titres), puis mount_video. "
                    . 'Pour changer les gestes, crée une nouvelle demande avec create_training_request.');
            }
            throw new RuntimeException(match ($conflict->reason) {
                TrainingRequestConflict::NOT_PROPOSED => "Il n'y a pas de scénario en attente de validation.",
                TrainingRequestConflict::NOT_REHEARSED => "Cette version n'a pas été répétée avec succès : corrigez-la ou relancez la répétition.",
                TrainingRequestConflict::NOT_VALIDATED => "Le scénario doit d'abord être validé.",
                default => "L'agent travaille sur cette demande : attendez qu'il ait fini.",
            }, previous: $conflict);
        }
    }

    /**
     * A thread carries one production: its card, its canvas and the messages of the platform follow that one. Another in
     * its place would leave it to go on alone, paid for and out of sight.
     */
    public static function oneAtATime(MediaPlayback $playback, ConversationEntity $conversation): void
    {
        $current = $conversation->getTrainingRequest();
        if ($current !== null && $playback->outcome($current) === null) {
            throw new ToolRefusal(
                'Ce fil a déjà une production en cours.',
                'Suis-la avec get_job_status ; le scénario d\'un tutoriel se corrige avec update_scenario, celui d\'un film avec make_film et `revise_plan`. '
                    . 'Pour en faire une autre en même temps, ouvre-lui sa conversation avec open_conversation.',
            );
        }
    }

    protected function request(ConversationEntity $conversation): TrainingRequestEntity
    {
        $request = $conversation->getTrainingRequest();
        if ($request === null || !$request->getWorkspace()->getId()->equals($conversation->getWorkspace()->getId())) {
            throw new ToolRefusal("Ce fil n'a pas encore de demande de tuto.", "Crée-la d'abord avec create_training_request.");
        }

        return $request;
    }

    /** The version Claude names is the one shown: never validate or film an older one by mistake. */
    protected function sameVersion(TrainingRequestEntity $request, mixed $version): void
    {
        $current = $request->getCurrentScenario()?->getNumber();
        if ($current !== null && (int) $version !== $current) {
            throw new ToolRefusal("La version en cours est la {$current}, pas la {$version}.", 'Relis-la avec get_job_status.');
        }
    }

    /** @return array<string,mixed> */
    protected function schema(array $properties = [], array $required = []): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => $required];
    }

    /**
     * What a rehearsal in the cloud browser leaves to the film; the creator hears it before they validate.
     *
     * @param array<string,mixed> $rehearsed
     */
    protected static function leftToTheFilm(array $rehearsed): string
    {
        $stop = $rehearsed['stopped_before'] ?? null;
        if (!is_array($stop)) {
            return '';
        }

        return " Elle s'est arrêtée avant l'étape {$stop['step']} (« {$stop['label']} »), qui engage pour de bon : seul le film la fera, une fois le scénario validé. "
            . 'Dis-le au créateur' . ($stop['steps_after'] > 0 ? ", avec les {$stop['steps_after']} étapes d'après qui n'ont donc pas été répétées." : '.');
    }

    /** Returns a clear French limit/credit message for creator-facing tool refusals. */
    protected static function cloudLimitMessage(FeatureNotIncludedException|InsufficientCreditsException $e): string
    {
        if ($e instanceof InsufficientCreditsException) {
            return $e->member
                ? 'Votre plafond de crédits sur 30 jours est atteint.'
                : 'Le crédit de l’entreprise est épuisé.';
        }

        return $e->getMessage();
    }
}
