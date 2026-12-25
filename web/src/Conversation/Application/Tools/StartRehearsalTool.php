<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\CloudBrowserSessions;
use Agent\Application\CloudCaptureRunner;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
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

/** The current version played again, as it is, without a film. */
final class StartRehearsalTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private ?EntityManagerInterface $em = null,
        private ?CloudCaptureRunner $cloudRunner = null,
        private ?CloudBrowserSessions $cloudSessions = null,
    ) {
        parent::__construct($requests, $memberships);
    }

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

        if (
            $request->getExecutionTarget() === TrainingRequestEntity::EXECUTION_TARGET_CLOUD
            && $this->cloudRunner !== null
            && $this->cloudSessions !== null
        ) {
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
                    'Invite le créateur à reconnecter son site dans Postes › Navigateur cloud ou à filmer son onglet Chrome.',
                );
            }

            try {
                $rehearsed = $this->cloudRunner->run(
                    $workspace,
                    $session,
                    CloudCaptureRunner::MODE_REHEARSE,
                    [],
                    $request,
                    $user,
                );
            } catch (FeatureNotIncludedException | InsufficientCreditsException $e) {
                $msg = self::cloudLimitMessage($e);
                $request->completeCloudRehearsal(false, $msg);
                $this->em?->flush();
                throw new ToolRefusal(
                    $msg,
                    'Explique calmement cette limite au créateur et propose-lui de recharger ou d’ajuster son forfait.',
                );
            } catch (RuntimeException $e) {
                $safeMsg = ProviderNames::hide($e->getMessage());
                $request->completeCloudRehearsal(false, $safeMsg);
                $this->em?->flush();
                throw new RuntimeException($safeMsg, 0, $e);
            }

            if (($rehearsed['auth_required'] ?? false) === true) {
                return [
                    'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_CLOUD,
                    'auth_required' => true,
                    'reason' => (string) ($rehearsed['reason'] ?? 'La session cloud demande une reconnexion.'),
                    'next' => 'La répétition cloud a rencontré une page de connexion ou une vérification anti-bot. Propose au créateur de reconnecter le site ou d’utiliser son Chrome.',
                ] + $this->requests->progress($request);
            }

            $ok = ($rehearsed['ok'] ?? false) === true;
            $reason = is_string($rehearsed['reason'] ?? null) ? $rehearsed['reason'] : null;
            $request->completeCloudRehearsal($ok, $reason);
            $this->em?->flush();

            return [
                'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_CLOUD,
                'rehearsed' => $ok,
                ...($reason !== null ? ['reason' => $reason] : []),
                'next' => $ok
                    ? 'La répétition dans le navigateur cloud a réussi.' . self::leftToTheFilm($rehearsed) . ' Propose maintenant sa validation au créateur avec `validate_scenario`.'
                    : "La répétition cloud a échoué ({$reason}). Corrige le scénario ou propose de filmer son onglet Chrome.",
            ] + $this->requests->progress($request);
        }

        $this->requests->rehearse($request, $user);

        return ['next' => "La répétition part sur un poste de l'entreprise : un message en donnera le résultat dans ce fil."]
            + $this->requests->progress($request);
    }
}
