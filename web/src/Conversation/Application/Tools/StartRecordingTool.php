<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\CloudBrowserSessions;
use Agent\Application\CloudCaptureRunner;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** The second click: films the validated version on a Windows workstation or in Cloud Capture Web. Runs only on the click of the card. */
final class StartRecordingTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private ?CloudCaptureRunner $cloudRunner = null,
        private ?CloudBrowserSessions $cloudSessions = null,
        private ?EntityManagerInterface $em = null,
    ) {
        parent::__construct($requests, $memberships);
    }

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

        $requestedTarget = isset($input['execution_target']) && is_string($input['execution_target'])
            ? strtolower(trim($input['execution_target']))
            : $request->getExecutionTarget();
        $isCloud = $requestedTarget === TrainingRequestEntity::EXECUTION_TARGET_CLOUD;

        if ($isCloud) {
            return $this->runInCloud($conversation, $request, $user);
        }

        $this->requests->record($request, $user);

        return ['recording' => 'queued', 'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_WORKSTATION, 'next' => "Un poste de l'entreprise va filmer le scénario : un message l'annoncera dans ce fil à la fin."]
            + $this->requests->progress($request);
    }

    /** @return array<string,mixed> */
    private function runInCloud(ConversationEntity $conversation, TrainingRequestEntity $request, UserEntity $user): array
    {
        if ($request->getStatus() !== TrainingRequestStatus::VALIDATED || !$request->isRehearsed()) {
            throw new ToolRefusal(
                'Le scénario doit être répété et validé avant de lancer l’enregistrement cloud.',
                'Demande au créateur de valider le scénario d’abord.',
            );
        }
        if ($this->cloudRunner === null || $this->cloudSessions === null) {
            throw new RuntimeException('Le moteur de capture web cloud n’est pas disponible sur cette instance.');
        }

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
            $session = $this->cloudSessions->findActiveForDomain($workspace, $domain);
        }
        if ($session === null) {
            throw new ToolRefusal(
                'Aucune session web cloud active n’est connectée pour ce site.',
                'Invite le créateur à connecter son site dans Postes › Sessions web cloud puis à relancer l’enregistrement.',
            );
        }

        $request->setExecutionTarget(TrainingRequestEntity::EXECUTION_TARGET_CLOUD);
        $request->useCloudSession($session);

        try {
            $result = $this->cloudRunner->run(
                $workspace,
                $session,
                CloudCaptureRunner::MODE_RECORD,
                [],
                $request,
                $user,
            );
        } catch (FeatureNotIncludedException | InsufficientCreditsException $e) {
            throw new ToolRefusal(
                self::cloudLimitMessage($e),
                'Explique calmement cette limite au créateur et propose-lui de recharger ou d’ajuster son forfait.',
            );
        } catch (RuntimeException $e) {
            throw new RuntimeException(ProviderNames::hide($e->getMessage()), 0, $e);
        }

        if (($result['auth_required'] ?? false) === true) {
            return [
                'recording' => 'paused',
                'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_CLOUD,
                'auth_required' => true,
                'reason' => $result['reason'] ?? 'La session web cloud a expiré.',
                'next' => 'La session web cloud a expiré : invite le créateur à se reconnecter dans Postes › Sessions web cloud pour reprendre.',
            ] + $this->requests->progress($request);
        }

        if (($result['ok'] ?? false) !== true) {
            return [
                'recording' => 'failed',
                'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_CLOUD,
                'failed_step_index' => $result['failed_step_index'] ?? null,
                'failed_step_label' => $result['failed_step_label'] ?? null,
                'reason' => $result['reason'] ?? 'L’enregistrement dans le navigateur cloud a échoué.',
                'next' => 'Explique l’étape qui a échoué au créateur et propose d’ajuster le scénario.',
            ] + $this->requests->progress($request);
        }

        $request->markServerRendered();
        $this->em?->flush();

        $processing = ($result['processing'] ?? false) === true;

        return [
            'recording' => 'completed',
            'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_CLOUD,
            'asset_id' => $result['asset_id'] ?? null,
            'video_key' => $result['video_key'] ?? null,
            'poster_key' => $result['poster_key'] ?? null,
            'processing' => $processing,
            'credits_charged' => $result['credits_charged'] ?? 0.0,
            'next' => $processing
                ? 'L’enregistrement dans le navigateur cloud est terminé. Le lecteur vidéo (HLS, vignette, voix off initiale) se prépare en quelques secondes en arrière-plan : un message « La vidéo est prête » arrivera automatiquement dans ce fil. Tu peux déjà inspecter les captures des étapes avec `inspect_recorded_video`, mais attends que la vidéo soit prête avant d’appeler `edit_video` ou `mount_video`.'
                : 'L’enregistrement dans le navigateur cloud est terminé et prêt.',
        ] + $this->requests->progress($request);
    }
}
