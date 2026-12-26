<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\CloudBrowserSessions;
use Agent\Application\CloudCaptureRunner;
use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Application\OutgoingAddress;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** The request of the thread (or standalone from SOP Studio): the agent of a workstation explores it and proposes a scenario. */
final class CreateTrainingRequestTool extends TrainingTool implements AgentToolInterface
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
        private OutgoingAddress $addresses,
        private ?CloudBrowserSessions $cloudSessions = null,
        private ?CloudCaptureRunner $cloudRunner = null,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'create_training_request';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lance un tutoriel filmé dans un vrai logiciel ou un vrai site : l'agent, sur le PC du créateur ou dans le navigateur cloud, explore le logiciel, puis propose un scénario étape par étape. "
                . "Sers-t'en dès que tu sais ce que le tuto doit montrer et dans quel logiciel. "
                . "Un tuto déjà demandé se corrige avec update_scenario ; un fil n'en porte qu'un à la fois, open_conversation en ouvre un autre pour le suivant. "
                . 'Une vidéo qui ne filme pas un logiciel se demande avec make_film.',
            'input_schema' => $this->schema([
                'prompt' => ['type' => 'string', 'description' => 'La tâche à montrer, en une ou deux phrases, comme le créateur la décrit.'],
                'software' => ['type' => 'string', 'enum' => array_values(array_map(
                    static fn(TrainingSoftware $s): string => $s->value,
                    array_filter(TrainingSoftware::cases(), static fn(TrainingSoftware $s): bool => !in_array($s, [TrainingSoftware::ANIMATION_2D, TrainingSoftware::INGESTED_VIDEO], true)),
                ))],
                'url' => ['type' => 'string', 'description' => "L'adresse de la page, seulement pour un site web."],
                'fichier' => ['type' => 'string', 'description' => "Le nom d'un fichier joint à ce fil, si la tâche demande de choisir un fichier "
                    . "(joindre, importer, envoyer une pièce) : l'agent prend celui-là, jamais un fichier du poste. Sans fichier joint, ne le mets pas."],
                'application' => ['type' => 'string', 'description' => "Seulement pour software=application, tout logiciel autre que Word, Excel, PowerPoint, Access ou un site : "
                    . "son nom tel que le créateur le dit (« Sage 100 Comptabilité »), ou son emplacement sur le poste (C:\\...\\logiciel.exe). "
                    . "L'agent le cherche parmi les logiciels installés du poste ; s'il ne le trouve pas, demande cet emplacement au créateur et recrée la demande avec."],
                'execution_target' => ['type' => 'string', 'enum' => ['workstation', 'cloud'], 'description' => "Cible d'exécution : 'workstation' (PC Windows appairé, par défaut) ou 'cloud' (navigateur cloud sans installation, uniquement pour software=web)."],
            ], ['prompt', 'software']),
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut lancer un enregistrement tutoriel.');
        }

        return $this->createRequest($context->workspace, $context->user, $context->conversation, $input, (array) ($context->metadata['said'] ?? []));
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->createRequest($conversation->getWorkspace(), $user, $conversation, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string> $said What the creator wrote, on a screen that has no thread.
     * @return array<string,mixed>
     */
    private function createRequest(WorkspaceEntity $workspace, UserEntity $user, ?ConversationEntity $conversation, array $input, array $said = []): array
    {
        if ($conversation !== null) {
            self::oneAtATime($this->playback, $conversation);
        }

        $prompt = trim((string) ($input['prompt'] ?? ''));
        $software = TrainingSoftware::tryFrom((string) ($input['software'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 4000 || $software === null || in_array($software, [TrainingSoftware::ANIMATION_2D, TrainingSoftware::INGESTED_VIDEO], true)) {
            $allowed = array_map(
                static fn(TrainingSoftware $s): string => $s->value,
                array_filter(TrainingSoftware::cases(), static fn(TrainingSoftware $s): bool => !in_array($s, [TrainingSoftware::ANIMATION_2D, TrainingSoftware::INGESTED_VIDEO], true)),
            );
            throw new RuntimeException('Il faut la tâche (4 000 caractères au plus) et un logiciel parmi : ' . implode(', ', $allowed) . '.');
        }
        $url = isset($input['url']) ? trim((string) $input['url']) : null;
        if ($url !== null && $url !== '' && !preg_match('#^https?://#i', $url)) {
            throw new RuntimeException("L'adresse du site commence par http:// ou https://.");
        }
        $this->addresses->refuseMadeUp($conversation, [$url], $said);

        // Checked before anything is created: a wrong name leaves no request behind.
        $name = trim((string) ($input['fichier'] ?? ''));
        $sample = ($name === '' || $conversation === null) ? null : $this->sample($conversation, $name);
        $application = isset($input['application']) ? trim((string) $input['application']) : null;

        $requestedTarget = isset($input['execution_target']) && is_string($input['execution_target'])
            ? strtolower(trim($input['execution_target']))
            : ($conversation?->getExecutionTarget() ?? TrainingRequestEntity::EXECUTION_TARGET_WORKSTATION);
        $executionTarget = ($requestedTarget === TrainingRequestEntity::EXECUTION_TARGET_CLOUD && $software === TrainingSoftware::WEB)
            ? TrainingRequestEntity::EXECUTION_TARGET_CLOUD
            : TrainingRequestEntity::EXECUTION_TARGET_WORKSTATION;

        $cloudSession = null;
        if ($executionTarget === TrainingRequestEntity::EXECUTION_TARGET_CLOUD && $this->cloudSessions !== null) {
            if ($url !== null && $url !== '') {
                try {
                    $domain = CloudBrowserSessions::extractDomain($url);
                    $cloudSession = $this->cloudSessions->findActiveForDomain($workspace, $domain);
                } catch (InvalidArgumentException) {
                    $cloudSession = null;
                }
            }
            if ($cloudSession === null) {
                throw new ToolRefusal(
                    'Aucune session web cloud active n’est connectée pour ce site.',
                    'Explique simplement au créateur qu’il peut soit connecter ce site dans Postes › Navigateur cloud, soit utiliser « Filmer un onglet maintenant » ou son navigateur Chrome déjà connecté.',
                );
            }
        }

        try {
            $request = $this->requests->create(
                $workspace,
                $user,
                $prompt,
                $software,
                $url ?: null,
                $application ?: null,
                $executionTarget,
                $cloudSession,
            );
        } catch (InvalidArgumentException) {
            throw new RuntimeException($software === TrainingSoftware::APPLICATION
                ? 'Pour un autre logiciel, il faut son nom (255 caractères au plus) ou son emplacement sur le poste.'
                : "Pour un site web, il faut l'adresse de la page.");
        }
        if ($sample !== null) {
            $request->useSample($sample);
        }
        $conversation?->attach($request);

        // Cloud Capture Web: execute live exploration immediately instead of waiting forever for a Windows PC.
        if ($executionTarget === TrainingRequestEntity::EXECUTION_TARGET_CLOUD && $cloudSession !== null && $this->cloudRunner !== null) {
            try {
                $explored = $this->cloudRunner->run(
                    $workspace,
                    $cloudSession,
                    CloudCaptureRunner::MODE_EXPLORE,
                    ['url' => $url ?: $cloudSession->getTargetUrl()],
                    $request,
                    $user,
                );
            } catch (FeatureNotIncludedException | InsufficientCreditsException $e) {
                $msg = self::cloudLimitMessage($e);
                $request->failCloudRun($msg);
                $this->em->flush();
                throw new ToolRefusal(
                    $msg,
                    'Explique calmement cette limite au créateur et propose-lui de recharger ou d’ajuster son forfait.',
                );
            } catch (RuntimeException $e) {
                $safeMsg = ProviderNames::hide($e->getMessage());
                $request->failCloudRun($safeMsg);
                $this->em->flush();
                throw new RuntimeException($safeMsg, 0, $e);
            }

            if (($explored['auth_required'] ?? false) === true) {
                $reason = (string) ($explored['reason'] ?? 'La session web cloud a expiré ou demande une vérification.');

                return [
                    'created' => true,
                    'execution_target' => $executionTarget,
                    'cloud_session_ready' => false,
                    'auth_required' => true,
                    'reason' => $reason,
                    'next' => "Le navigateur cloud a rencontré un mur d’authentification ou une vérification anti-bot ({$reason}). "
                        . 'Explique-le franchement au créateur et propose-lui soit de reconnecter le site dans Postes › Navigateur cloud, soit d’utiliser son propre Chrome (Filmer un onglet maintenant ou Agent dans Chrome).',
                ] + $this->requests->progress($request);
            }

            if (($explored['ok'] ?? false) === false) {
                $reason = (string) ($explored['reason'] ?? 'Impossible d’explorer la page dans le navigateur cloud.');
                $request->failCloudRun($reason);
                $this->em->flush();

                return [
                    'created' => true,
                    'execution_target' => $executionTarget,
                    'cloud_session_ready' => true,
                    'explored' => false,
                    'reason' => $reason,
                    'next' => "L’exploration dans le navigateur cloud a échoué ({$reason}). Explique-le clairement au créateur et propose-lui de vérifier l’adresse ou de filmer son onglet Chrome.",
                ] + $this->requests->progress($request);
            }

            // Transition immediately to PROPOSED so Claude can refine & rehearse the real steps via update_scenario.
            $guide = is_array($explored['guide'] ?? null) ? $explored['guide'] : [];
            $finalUrl = is_string($explored['final_url'] ?? null) && $explored['final_url'] !== ''
                ? $explored['final_url']
                : (is_string($explored['url'] ?? null) && $explored['url'] !== '' ? $explored['url'] : ($url ?: $cloudSession->getTargetUrl()));
            $title = is_string($explored['title'] ?? null) && $explored['title'] !== ''
                ? $explored['title']
                : (string) ($guide['title'] ?? $cloudSession->getDomain());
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
                'introduction' => $prompt,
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
            $this->em->flush();

            return [
                'created' => true,
                'execution_target' => $executionTarget,
                'cloud_session_ready' => true,
                'explored' => true,
                'final_url' => $finalUrl,
                'title' => $title,
                'discovered_elements' => $compactElements,
                'guide' => $guide,
                'next' => 'Le navigateur cloud a exploré la page avec succès et listé les éléments interactifs dans `discovered_elements`. '
                    . 'Rédige maintenant le scénario concret étape par étape avec `update_scenario` : mets un libellé français clair et lisible dans `cible` (ex. « Zone de saisie », « Bouton Envoyer »), et place le sélecteur CSS exact issu de `discovered_elements` dans `selecteur` (et `action="key"` avec `valeur="Enter"` si tu valides au clavier). `update_scenario` répétera aussitôt le scénario dans le navigateur cloud.',
            ] + $this->requests->progress($request);
        }

        $next = $executionTarget === TrainingRequestEntity::EXECUTION_TARGET_CLOUD
            ? 'Le moteur de capture web cloud est indisponible sur cette instance.'
            : "Le PC du créateur va explorer la tâche et proposer un scénario. Si `workstation.state` n'est pas `online`, dis-le au créateur avec `workstation.hint`.";

        return ['created' => true, 'execution_target' => $executionTarget, 'cloud_session_ready' => $cloudSession !== null, 'next' => $next]
            + $this->requests->progress($request);
    }

    /** A file joined to this thread, by its name: the most recent of that name. */
    private function sample(ConversationEntity $conversation, string $name): ConversationAttachmentEntity
    {
        $files = array_filter(
            $this->em->getRepository(ConversationAttachmentEntity::class)->findBy(['conversation' => $conversation], ['createdAt' => 'DESC']),
            static fn(ConversationAttachmentEntity $f): bool => !$f->isInternal(),
        );
        foreach ($files as $file) {
            if (mb_strtolower($file->getName()) === mb_strtolower($name)) {
                return $file;
            }
        }

        throw new RuntimeException($files === []
            ? "Aucun fichier n'est joint à ce fil : demande au créateur de joindre le fichier d'exemple."
            : 'Ce fichier n\'est pas joint à ce fil. Fichiers joints : ' . implode(', ', array_map(fn($f) => $f->getName(), $files)) . '.');
    }
}
