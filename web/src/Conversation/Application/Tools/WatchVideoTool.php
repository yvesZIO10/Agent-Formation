<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Application\VideoVisionJobs;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Launches the provider-agnostic asynchronous Video Vision Engine (OpenAI `gpt-6.3-astra` with
 * native audio + temporal zoom + persistent mode by default, or OpenRouter / Anthropic).
 *
 * Designed around the creator-guided flow:
 * - When a creator drops a video without an explicit instruction, the chat agent asks via `ask_questions`
 *   what to do (`training`, `reference`, `analyze`).
 * - Once chosen (or if already explicit), `watch_video` queues an asynchronous `VideoVisionJobEntity`,
 *   immediately starts it in background (`AfterResponse`), and lets cron poll persistent jobs cleanly.
 */
final class WatchVideoTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private VideoVisionJobs $jobs,
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function name(): string
    {
        return 'watch_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lance le moteur de visionnage vidéo IA en arrière-plan sur une vidéo jointe dans ce fil "
                . "(écoute native de la piste audio — paroles, ton, hésitations, clics mécaniques, bruit moteur —, "
                . "analyse fine des gestes avec zoom temporel sur les moments clés, et mode persistant pour les vidéos longues). "
                . "En mode `training`, le moteur crée automatiquement le module vidéo DemoBox (chapitres, captures HD aux instants clés, "
                . "repères visuels pré-posés, script de narration avec mixage/ducking audio terrain, fiche de vigilance et quiz prêt pour `build_course`), "
                . "directement inspectable via `inspect_recorded_video`, retouchable via `edit_video` + `mount_video` et assemblable via `build_course`. "
                . "IMPORTANT : si le créateur vient de déposer une vidéo sans préciser son objectif, propose-lui D'ABORD le choix via `ask_questions` "
                . "(« Transformer en module de formation », « Utiliser comme référence de style », ou « Juste analyser »), puis appelle cet outil une fois son choix connu. "
                . "Le visionnage tourne en tâche de fond sans bloquer le fil : un message précisera dès qu'il sera prêt.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'attachment_id' => [
                        'type' => 'string',
                        'description' => 'UUID de la pièce jointe vidéo du fil (optionnel : prend la dernière vidéo jointe du fil si omis).',
                    ],
                    'mode' => [
                        'type' => 'string',
                        'enum' => VideoVisionJobEntity::MODES,
                        'description' => "Objectif du visionnage : `training` (découpage en étapes, gestes fins, sons clés, vigilance, captures annotées, script voix off, quiz), `reference` (fiche style/plans/rythme pour s'en inspirer dans un film), ou `analyze` (compte rendu analytique détaillé).",
                    ],
                    'instructions' => [
                        'type' => 'string',
                        'description' => 'Consigne spécifique du créateur (machine concernée, points de sécurité à vérifier, public cible, etc.).',
                    ],
                    'persistent' => [
                        'type' => 'boolean',
                        'description' => 'Optionnel : forcer le mode persistant approfondi (omis = automatique selon la durée de la vidéo et les réglages).',
                    ],
                ],
                'required' => ['mode'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->run($conversation, $user, $input);
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || $context->conversation === null) {
            throw new RuntimeException('Cet outil s’utilise depuis une conversation créateur authentifiée.');
        }

        return $this->run($context->conversation, $context->user, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        if ($this->entitlements !== null && !$this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_VIDEO_VISION)) {
            throw new ToolRefusal(
                'Le moteur de visionnage vidéo IA n’est pas inclus dans le forfait actuel.',
                'Informe le créateur que le propriétaire de l’entreprise peut activer cette capacité dans Configuration › Abonnement.',
            );
        }
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut lancer le visionnage d’une vidéo.');
        }

        $mode = is_string($input['mode'] ?? null) ? trim($input['mode']) : VideoVisionJobEntity::MODE_TRAINING;
        if (!in_array($mode, VideoVisionJobEntity::MODES, true)) {
            $mode = VideoVisionJobEntity::MODE_TRAINING;
        }

        $attachment = $this->resolveVideoAttachment($conversation, $input);
        $instructions = is_string($input['instructions'] ?? null) ? trim($input['instructions']) : null;
        $persistent = isset($input['persistent']) && is_bool($input['persistent']) ? $input['persistent'] : null;

        $job = $this->jobs->enqueue($conversation, $attachment, $user, $mode, $instructions, $persistent);

        return [
            'job_id' => (string) $job->getId(),
            'attachment_id' => (string) $attachment->getId(),
            'attachment_name' => $attachment->getName(),
            'mode' => $job->getMode(),
            'status' => $job->getStatus(),
            'persistent' => $job->isPersistent(),
            'next' => match ($mode) {
                VideoVisionJobEntity::MODE_TRAINING => "Le visionnage approfondi de « {$attachment->getName()} » est lancé en arrière-plan (audio natif, gestes fins, points de vigilance, script et quiz). Un message apparaîtra dans ce fil dès que le dossier sera prêt ; informe simplement le créateur en une phrase.",
                VideoVisionJobEntity::MODE_REFERENCE => "L’analyse de référence de « {$attachment->getName()} » (plans, son, style visuel, rythme) est lancée en arrière-plan. Un message préviendra dès qu’elle sera prête.",
                default => "L’analyse de « {$attachment->getName()} » est lancée en arrière-plan. Un message apparaîtra dans ce fil dès qu’elle sera terminée.",
            },
        ];
    }

    /** @param array<string,mixed> $input */
    private function resolveVideoAttachment(ConversationEntity $conversation, array $input): ConversationAttachmentEntity
    {
        $id = is_string($input['attachment_id'] ?? null) ? trim($input['attachment_id']) : '';
        if ($id !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $id) === 1) {
            $found = $this->em->find(ConversationAttachmentEntity::class, new Id($id));
            if ($found instanceof ConversationAttachmentEntity && $found->getConversation() === $conversation && $found->getKind() === 'video') {
                return $found;
            }
            throw new ToolRefusal(
                'La vidéo demandée est introuvable dans cette conversation.',
                'Vérifie l’attachment_id parmi les vidéos déposées dans ce fil.',
            );
        }

        $attachments = $this->em->getRepository(ConversationAttachmentEntity::class)->findBy(
            ['conversation' => $conversation, 'kind' => 'video'],
            ['createdAt' => 'DESC'],
            1,
        );
        if ($attachments !== []) {
            return $attachments[0];
        }

        throw new ToolRefusal(
            'Aucune vidéo n’a encore été déposée dans ce fil.',
            'Demande au créateur de déposer ou joindre sa vidéo dans la zone de saisie.',
        );
    }
}
