<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConversationTool;
use Conversation\Application\OutgoingAddress;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\VideoUrlImporter;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lets the creator chat agent ingest a video URL pasted directly in the thread,
 * adapting transparently to all 3 use cases:
 * 1. Direct video links & enterprise cloud links (MP4/MOV/WebM, Google Drive, SharePoint, OneDrive, Dropbox, Loom)
 * 2. YouTube / Vimeo full import (`download` / `auto`, best-effort via yt-dlp -> `watch_video` + studio montage)
 * 3. YouTube / Vimeo / Loom chaptered embed (`embed_chapters`, zero download -> chaptered `link` lesson + summary + quiz).
 */
final class ImportVideoUrlTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private VideoUrlImporter $importer,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private OutgoingAddress $addresses,
    ) {
    }

    public function name(): string
    {
        return 'import_video_url';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Importe dans ce fil une vidéo dont le créateur donne le lien : YouTube, Vimeo, Loom, Google Drive, SharePoint, OneDrive, Dropbox ou fichier vidéo direct. '
                . "`download` récupère la vidéo, à confier ensuite à watch_video. `embed_chapters` garde le lecteur d'origine et en tire les chapitres et les sous-titres publics, pour une leçon de type lien (YouTube, Vimeo, Loom) : c'est le bon choix quand il veut seulement intégrer ou chapitrer la vidéo. `auto`, par défaut, tente la première et se replie sur la seconde si le site l'empêche.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'url' => [
                        'type' => 'string',
                        'description' => 'Adresse HTTPS complète de la vidéo (YouTube, Vimeo, Loom, Google Drive, SharePoint, OneDrive, Dropbox ou fichier vidéo direct).',
                    ],
                    'strategy' => [
                        'type' => 'string',
                        'enum' => VideoUrlImporter::STRATEGIES,
                        'description' => '`auto` (défaut : télécharge si possible, bascule en lecteur chapitré si YouTube/Vimeo restreint), `download` (force la tentative de téléchargement complet), ou `embed_chapters` (lecteur embarqué chapitré sans téléchargement pour YouTube/Vimeo/Loom).',
                    ],
                ],
                'required' => ['url'],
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
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut importer une vidéo par lien.');
        }

        $url = is_string($input['url'] ?? null) ? trim($input['url']) : '';
        if ($url === '') {
            throw new RuntimeException('Veuillez fournir une URL HTTPS valide.');
        }
        $this->addresses->refuseMadeUp($conversation, [$url]);
        $strategy = is_string($input['strategy'] ?? null) ? trim($input['strategy']) : VideoUrlImporter::STRATEGY_AUTO;

        $result = $this->importer->importToConversation($conversation, $url, $strategy);
        $attachment = $result['attachment'];

        if ($result['mode'] === 'video_file') {
            return [
                'imported' => true,
                'mode' => 'video_file',
                'source' => $result['source'],
                'attachment_id' => (string) $attachment->getId(),
                'file_name' => $attachment->getName(),
                'size_bytes' => $attachment->getSize(),
                'duration_s' => $result['duration_s'],
                'message' => $result['message'],
                'next' => "La vidéo est maintenant stockée en pièce jointe (`attachment_id=\"" . $attachment->getId() . "\"`). "
                    . "Tu peux lancer `watch_video` immédiatement si l'objectif du créateur est déjà connu (`training`, `reference`, ou `analyze`), sinon demande-lui son objectif via `ask_questions`.",
            ];
        }

        return [
            'imported' => true,
            'mode' => 'embed_chapters',
            'source' => $result['source'],
            'fallback_used' => $result['fallback_used'],
            'fallback_reason' => $result['fallback_reason'],
            'attachment_id' => (string) $attachment->getId(),
            'title' => $result['title'],
            'embed' => $result['embed'],
            'duration_s' => $result['duration_s'],
            'chapters' => $result['chapters'],
            'has_transcript' => $result['has_transcript'],
            'message' => $result['message'],
            'dossier' => mb_substr((string) ($attachment->getText() ?? ''), 0, 60000),
            'next' => "La vidéo a été importée en mode lecteur embarqué chapitré (sans téléchargement). "
                . "Utilise `dossier` pour proposer ou bâtir une formation (`build_course` / `manage_course_lessons`) avec une leçon `type=\"link\"` chapitrée (`url` + `chapters`), une fiche de synthèse (`type=\"text\"`) et un quiz (`type=\"quiz\"`).",
        ];
    }
}
