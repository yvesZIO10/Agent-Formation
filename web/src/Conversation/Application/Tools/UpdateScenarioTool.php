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

/** A corrected scenario: a new version, rehearsed at once without a click (decision of lot 3). */
final class UpdateScenarioTool extends TrainingTool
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
        return 'update_scenario';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Remplace les étapes du scénario par une version corrigée, puis la fait répéter aussitôt par l'agent, sans film. "
                . 'Envoie la liste complète des étapes, pas seulement celles qui changent. Pars de la dernière version, lue avec get_job_status : le créateur la corrige aussi lui-même dans le canevas, et ses commentaires se gardent. '
                . "Chaque étape a son `commentaire`, ce que le tuto dit à ce moment. La répétition s'arrête juste avant l'étape irréversible, faite seulement au film. Si elle échoue, dis quelle étape bloque et propose une correction.",
            'input_schema' => $this->schema([
                'steps' => [
                    'type' => 'array',
                    'maxItems' => TrainingRequests::MAX_STEPS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'action' => ['type' => 'string', 'enum' => TrainingRequests::ACTIONS],
                            'cible' => ['type' => 'string', 'description' => "Libellé lisible par l'apprenant (ex. « Zone de saisie », « Bouton Envoyer »), tel qu'on le voit à l'écran ; pour left_click_drag, le point de départ. Ne mets jamais de sélecteur CSS brut ici."],
                            'selecteur' => ['type' => 'string', 'description' => "Optionnel (navigateur cloud) : sélecteur CSS exact issu de discovered_elements (ex. [data-testid=\"chat-input\"]) pour cibler l'élément de façon fiable sans le montrer dans les titres de chapitres."],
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

        // Cloud Capture Web: rehearse immediately in the cloud browser instead of waiting for a Windows PC.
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
                    'version' => $version->getNumber(),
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

            $rehearsalSteps = is_array($rehearsed['guide']['steps'] ?? null)
                ? array_values(array_filter(array_map(
                    static fn(mixed $s): ?array => is_array($s) ? [
                        'step_index' => (int) ($s['step_index'] ?? 0),
                        'action' => (string) ($s['action'] ?? ''),
                        'label' => (string) ($s['label'] ?? ''),
                    ] : null,
                    $rehearsed['guide']['steps'],
                )))
                : [];

            return [
                'version' => $version->getNumber(),
                'execution_target' => TrainingRequestEntity::EXECUTION_TARGET_CLOUD,
                'rehearsed' => $ok,
                ...($reason !== null ? ['reason' => $reason] : []),
                'rehearsal_summary' => [
                    'final_url' => is_string($rehearsed['final_url'] ?? null) ? $rehearsed['final_url'] : '',
                    'steps_played' => count($rehearsalSteps),
                    'steps' => $rehearsalSteps,
                ],
                'next' => $ok
                    ? "La version {$version->getNumber()} a été répétée avec succès dans le navigateur cloud." . self::leftToTheFilm($rehearsed) . ' Propose maintenant sa validation au créateur avec `validate_scenario`.'
                    : "Une étape a échoué pendant la répétition cloud ({$reason}). Corrige le scénario avec `update_scenario` ou propose au créateur de filmer son onglet Chrome.",
            ] + $this->requests->progress($request);
        }

        return [
            'version' => $version->getNumber(),
            'next' => "La version {$version->getNumber()} part en répétition sur un poste de l'entreprise : un message en donnera le résultat dans ce fil.",
        ] + $this->requests->progress($request);
    }
}
