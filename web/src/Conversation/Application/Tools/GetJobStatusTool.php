<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\CloudBrowserSessions;
use Agent\Application\CloudCaptureRunner;
use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Where the request of the thread stands: status, current version and its
 * steps, the step the agent is at; once filmed, what its voice says (lot 5, E).
 */
final class GetJobStatusTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private Narrations $narrations,
        private ?CloudCaptureRunner $cloudRunner = null,
        private ?CloudBrowserSessions $cloudSessions = null,
        private ?EntityManagerInterface $em = null,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'get_job_status';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lit l'état de la demande de ce fil : où elle en est (state), version en cours du scénario et ses étapes, si elle a été répétée, "
                . "l'étape où en est l'agent, et la raison du dernier échec ; une fois la vidéo prête, ce que sa voix dit (voice_over) ; "
                . "pour un film, ce qui a été demandé à l'atelier et le scénario qu'il a écrit (film). "
                . 'Appelle-le avant de présenter ou de corriger le scénario ou la vidéo.',
            'input_schema' => $this->schema(),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if ($conversation->getTrainingRequest() === null) {
            return ['status' => 'none', 'next' => 'Aucune demande dans ce fil : crée-la avec create_training_request.'];
        }

        $request = $this->request($conversation);

        // Auto-recover any cloud request still sitting in SUBMITTED (e.g. created before the synchronous cloud pipeline).
        if (
            $request->getExecutionTarget() === TrainingRequestEntity::EXECUTION_TARGET_CLOUD
            && $request->getStatus() === TrainingRequestStatus::SUBMITTED
            && $this->cloudRunner !== null
            && $this->cloudSessions !== null
        ) {
            return $this->exploreSubmittedCloudRequest($conversation, $request, $user);
        }

        $asset = $this->playback->ofRequest($request);
        $extra = $asset?->getStatus() === MediaAssetEntity::READY ? ['voice_over' => $this->narrations->summary($asset)] : [];
        if ($asset?->is2d()) {
            $comp = is_array($asset->getNarration()['composition'] ?? null) ? $asset->getNarration()['composition'] : [];
            $extra['composition_2d'] = [
                'title' => $this->playback->tutorialTitle($asset),
                'duration_ms' => $asset->getDurationMs(),
                'scenes' => $comp['scenes'] ?? [],
                'html' => $comp['html'] ?? '',
            ];
        }

        $film = $asset?->getNarration()['film'] ?? null;
        if (is_array($film)) {
            // What was asked of the studio and the scenario it wrote: one is checked against the other.
            $extra['film'] = array_filter(['brief' => $film['brief'] ?? null, 'scenario' => $film['plan']['text'] ?? null]);
        }

        $seen = $this->requests->progress($request);
        // The status of a film is the one of a request no workstation makes: it says nothing of the film.
        $codes = $asset?->is2d() ? array_diff_key($seen, ['status' => 1]) : $seen;

        return ['state' => MediaPlayback::inWords($seen['status'], $seen['video'], $seen['reason'])] + $codes + $extra;
    }

    /**
     * Runs immediate Cloud Capture exploration for a stuck `submitted` cloud request so the thread never stalls.
     *
     * @return array<string,mixed>
     */
    private function exploreSubmittedCloudRequest(
        ConversationEntity $conversation,
        TrainingRequestEntity $request,
        UserEntity $user,
    ): array {
        $workspace = $conversation->getWorkspace();
        $session = $request->getCloudSession();
        if ($session === null || !$session->isUsable()) {
            $domain = null;
            if ($request->getUrl() !== null && $request->getUrl() !== '') {
                try {
                    $domain = CloudBrowserSessions::extractDomain($request->getUrl());
                } catch (InvalidArgumentException) {
                    $domain = null;
                }
            }
            $session = $this->cloudSessions?->findActiveForDomain($workspace, $domain);
        }
        if ($session === null || $this->cloudRunner === null) {
            $request->failCloudRun('Aucune session web cloud active n’est connectée pour ce site.');
            $this->em?->flush();

            return [
                'explored' => false,
                'reason' => 'Aucune session web cloud active n’est connectée pour ce site.',
                'next' => 'Invite le créateur à reconnecter le site dans Postes › Navigateur cloud ou à filmer son onglet Chrome.',
            ] + $this->requests->progress($request);
        }

        try {
            $explored = $this->cloudRunner->run(
                $workspace,
                $session,
                CloudCaptureRunner::MODE_EXPLORE,
                ['url' => $request->getUrl() ?: $session->getTargetUrl()],
                $request,
                $user,
            );
        } catch (FeatureNotIncludedException | InsufficientCreditsException $e) {
            $reason = self::cloudLimitMessage($e);
            $request->failCloudRun($reason);
            $this->em?->flush();

            return [
                'explored' => false,
                'reason' => $reason,
                'next' => "L’exploration dans le navigateur cloud n’a pas pu aboutir ({$reason}). Explique-le clairement au créateur.",
            ] + $this->requests->progress($request);
        } catch (RuntimeException $e) {
            $reason = ProviderNames::hide($e->getMessage());
            $request->failCloudRun($reason);
            $this->em?->flush();

            return [
                'explored' => false,
                'reason' => $reason,
                'next' => "L’exploration dans le navigateur cloud n’a pas pu aboutir ({$reason}). Explique-le clairement au créateur.",
            ] + $this->requests->progress($request);
        }

        if (($explored['auth_required'] ?? false) === true) {
            $reason = (string) ($explored['reason'] ?? 'La session web cloud demande une reconnexion.');

            return [
                'explored' => false,
                'auth_required' => true,
                'reason' => $reason,
                'next' => "Le navigateur cloud a rencontré une page de connexion ou une vérification anti-bot ({$reason}). Propose au créateur de reconnecter le site dans Postes › Navigateur cloud ou d’utiliser son Chrome.",
            ] + $this->requests->progress($request);
        }

        if (($explored['ok'] ?? false) === false) {
            $reason = (string) ($explored['reason'] ?? 'Impossible d’explorer la page dans le navigateur cloud.');
            $request->failCloudRun($reason);
            $this->em?->flush();

            return [
                'explored' => false,
                'reason' => $reason,
                'next' => "L’exploration dans le navigateur cloud a échoué ({$reason}). Explique-le clairement au créateur.",
            ] + $this->requests->progress($request);
        }

        $guide = is_array($explored['guide'] ?? null) ? $explored['guide'] : [];
        $finalUrl = is_string($explored['final_url'] ?? null) && $explored['final_url'] !== ''
            ? $explored['final_url']
            : ($request->getUrl() ?: $session->getTargetUrl());
        $title = is_string($explored['title'] ?? null) && $explored['title'] !== ''
            ? $explored['title']
            : (string) ($guide['title'] ?? $session->getDomain());
        $elements = is_array($explored['discovered_elements'] ?? null)
            ? array_slice($explored['discovered_elements'], 0, 40)
            : [];
        $compactElements = array_values(array_filter(array_map(
            static fn(mixed $el): ?array => is_array($el) ? [
                'tag' => (string) ($el['tag'] ?? ''),
                'type' => (string) ($el['type'] ?? ''),
                'selector' => (string) ($el['selector'] ?? ''),
                'label' => (string) ($el['label'] ?? ''),
            ] : null,
            $elements,
        )));

        $request->proposeFromCloud([
            'introduction' => $request->getPrompt(),
            'etapes' => [
                [
                    'action' => 'left_click',
                    'cible' => $title,
                    'valeur' => '',
                    'avant' => "Page ouverte : {$finalUrl}",
                    'attendu' => 'Écran principal prêt pour la démonstration.',
                    'facultative' => false,
                    'irreversible' => false,
                    'commentaire' => 'Ouverture de l’application.',
                ],
            ],
            'conclusion' => '',
        ], false);
        $this->em?->flush();

        return [
            'explored' => true,
            'final_url' => $finalUrl,
            'title' => $title,
            'discovered_elements' => $compactElements,
            'guide' => $guide,
            'next' => 'Le navigateur cloud a exploré la page avec succès et listé les éléments interactifs dans `discovered_elements`. '
                . 'Rédige maintenant le scénario concret étape par étape avec `update_scenario` : mets un libellé français clair et lisible dans `cible` (ex. « Zone de saisie », « Bouton Envoyer »), et place le sélecteur CSS exact issu de `discovered_elements` dans `selecteur` (et `action="key"` avec `valeur="Enter"` si tu valides au clavier). `update_scenario` répétera aussitôt le scénario dans le navigateur cloud.',
        ] + $this->requests->progress($request);
    }
}
