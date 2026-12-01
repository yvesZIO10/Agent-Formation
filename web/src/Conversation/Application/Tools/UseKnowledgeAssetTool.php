<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Lets the Creator AI read full Knowledge Base documents, browse active company media assets,
 * or directly import real company logos, product screenshots, photos, and audio/video clips
 * into the active 2D/hybrid Video Studio (`assets/...`) so every creation uses authentic brand assets.
 */
final class UseKnowledgeAssetTool extends TrainingTool implements AgentToolInterface
{
    public const MAX_IMPORT = 24;

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private WorkspaceKnowledge $knowledge,
        private MediaPlayback $playback,
        private MediaStore $store,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'use_knowledge_asset';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Exploite les documents et assets visuels/médias de la Base de connaissances de l'entreprise dans tes créations : "
                . "(1) `list_assets` pour lister les logos, captures produit, photos et médias disponibles ; "
                . "(2) `read` pour lire le texte complet d'un document, d'une note ou d'une URL indexée ; "
                . "(3) `import_to_video` pour copier 1 à 24 vrais assets visuels/audio/vidéo de l'entreprise directement dans le dossier `assets/` du projet vidéo en cours (`draft_2d_video` / `draft_2d_scene`).",
            'input_schema' => $this->schema([
                'action' => [
                    'type' => 'string',
                    'enum' => ['list_assets', 'read', 'import_to_video'],
                    'description' => 'Action souhaitée : list_assets, read, ou import_to_video.',
                ],
                'item_id' => [
                    'type' => 'string',
                    'description' => 'UUID de l\'élément à lire (pour action = read).',
                ],
                'item_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => self::MAX_IMPORT,
                    'description' => 'Liste d\'UUIDs d\'assets visuels/médias à importer dans le projet vidéo (pour action = import_to_video).',
                ],
                'title' => [
                    'type' => 'string',
                    'description' => 'Titre optionnel du film si le projet vidéo 2D n\'est pas encore initialisé (pour import_to_video).',
                ],
                'folder_id' => [
                    'type' => 'string',
                    'description' => 'Filtre dossier optionnel (pour list_assets).',
                ],
                'tag' => [
                    'type' => 'string',
                    'description' => 'Filtre tag optionnel, ex. "logo" ou "produit" (pour list_assets).',
                ],
                'use_as_music' => [
                    'type' => 'boolean',
                    'description' => 'Pour import_to_video avec un fichier audio : l\'attacher comme piste musicale mixée du film.',
                ],
            ], ['action']),
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Authentification requise pour accéder aux assets de la base de connaissances.');
        }
        $this->checkCreator($context->workspace, $context->user);

        return $this->runInWorkspace($context->workspace, $context->user, $context->conversation, $input);
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->runInWorkspace($conversation->getWorkspace(), $user, $conversation, $input);
    }

    /** @param array<string,mixed> $input */
    private function runInWorkspace(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        array $input,
    ): array {
        $action = (string) ($input['action'] ?? '');

        if ($action === 'list_assets') {
            $assets = $this->knowledge->listActiveAssets(
                $workspace,
                is_string($input['folder_id'] ?? null) ? $input['folder_id'] : null,
                is_string($input['tag'] ?? null) ? $input['tag'] : null,
            );

            return [
                'count' => count($assets),
                'assets' => $assets,
            ];
        }

        if ($action === 'read') {
            $itemId = trim((string) ($input['item_id'] ?? ''));
            if ($itemId === '') {
                throw new RuntimeException('Précise `item_id` pour lire un élément de la base de connaissances.');
            }
            $item = $this->knowledge->getItem($workspace, $itemId);
            $text = (string) ($item['extracted_text'] ?? '');
            $truncated = false;
            if (mb_strlen($text) > 24000) {
                $text = mb_substr($text, 0, 24000);
                $truncated = true;
            }

            return [
                'id' => $item['id'],
                'kind' => $item['kind'],
                'title' => $item['title'],
                'description' => $item['description'],
                'folder' => $item['folder_name'],
                'source_url' => $item['source_url'],
                'tags' => $item['tags'],
                'file_url' => $item['file_url'],
                'text' => $text,
                'truncated' => $truncated,
            ];
        }

        if ($action === 'import_to_video') {
            if ($conversation === null) {
                throw new RuntimeException("L'import vers le studio vidéo 2D requiert une conversation de création vidéo active. Pour illustrer un SOP, utilise `list_assets` puis `insert_sop_visual` avec son `file_url`.");
            }
            $ids = is_array($input['item_ids'] ?? null) ? array_values(array_filter($input['item_ids'], 'is_string')) : [];
            if ($ids === [] && is_string($input['item_id'] ?? null) && trim($input['item_id']) !== '') {
                $ids = [trim($input['item_id'])];
            }
            $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_IMPORT);
            if ($ids === []) {
                throw new RuntimeException('Fournis au moins un identifiant dans `item_ids` pour importer des assets.');
            }
            if (!$this->store->isConfigured()) {
                throw new RuntimeException('Le stockage média n\'est pas configuré sur cette plateforme.');
            }

            $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
                ? mb_substr(trim($input['title']), 0, Draft2dVideoTool::TITLE_MAX)
                : 'Film animé';
            $resolved = Studio2dProjects::ensure($this->em, $this->playback, $workspace, $user, $conversation, $title);
            $media = $resolved['asset'];
            $this->em->flush();

            $narration = $media->getNarration() ?? [];
            $storedAssets = is_array($narration['assets'] ?? null) ? $narration['assets'] : [];
            $assetUrlBase = sprintf('/api/workspaces/%s/media/%s/assets/', $workspace->getId(), $media->getId());
            $useAsMusic = ($input['use_as_music'] ?? false) === true;

            $imported = [];
            $previewKeys = [];
            $usedNames = [];
            foreach ($ids as $idx => $itemId) {
                $bin = $this->knowledge->readAssetBinary($workspace, $itemId);
                if (!in_array($bin['kind'], ['image', 'audio', 'video'], true)) {
                    continue;
                }
                $ext = strtolower(pathinfo($bin['name'], PATHINFO_EXTENSION)) ?: match ($bin['mime']) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/svg+xml' => 'svg',
                    'image/gif' => 'gif',
                    'video/mp4' => 'mp4',
                    'video/webm' => 'webm',
                    'audio/mpeg' => 'mp3',
                    'audio/wav', 'audio/x-wav' => 'wav',
                    default => 'jpg',
                };
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', pathinfo($bin['name'], PATHINFO_FILENAME) ?: $bin['title']) ?: 'asset');
                $slug = trim($slug, '_') ?: sprintf('asset_%02d', $idx + 1);
                $slug = mb_substr($slug, 0, 36);
                $fileName = sprintf('kb_%s.%s', $slug, $ext);
                if (isset($usedNames[$fileName])) {
                    $fileName = sprintf('kb_%s_%d.%s', $slug, $idx + 1, $ext);
                }
                $usedNames[$fileName] = true;

                $s3Key = $media->prefix() . 'assets/' . $fileName;
                $this->store->put($s3Key, $bin['bytes'], $bin['mime']);
                $storedAssets[$fileName] = [
                    'key' => $s3Key,
                    'hash' => hash('sha256', $bin['bytes']),
                    'kind' => $bin['kind'],
                    'source' => 'knowledge_base',
                    'kb_item_id' => $itemId,
                ];
                if ($bin['kind'] === 'audio' && $useAsMusic) {
                    $narration['music'] = [
                        'key' => $s3Key,
                        'offset_s' => 0.0,
                        'bpm' => 120.0,
                        'drop_s' => 0.0,
                        'duration_s' => 60.0,
                    ];
                }
                if ($bin['kind'] === 'image' && count($previewKeys) < 6) {
                    $previewKeys[] = ['scene' => count($previewKeys) + 1, 'key' => $s3Key];
                }

                $imported[] = [
                    'item_id' => $itemId,
                    'title' => $bin['title'],
                    'kind' => $bin['kind'],
                    'mime_type' => $bin['mime'],
                    'width' => $bin['width'],
                    'height' => $bin['height'],
                    'asset_path' => 'assets/' . $fileName,
                    'preview_url' => $assetUrlBase . $fileName,
                ];
            }

            if ($imported === []) {
                throw new RuntimeException('Aucun asset image, audio ou vidéo valide trouvé parmi les identifiants fournis.');
            }

            $narration['assets'] = $storedAssets;
            $media->narrate($narration);
            $this->em->flush();

            return [
                'imported_count' => count($imported),
                'assets' => $imported,
                'preview_keys' => $previewKeys,
                'next' => 'Ces vrais assets de l\'entreprise sont prêts dans `assets/...` : utilise directement leur `asset_path` (ex. `<img src="assets/kb_logo.png">` ou `new Image()`) dans `draft_2d_video` ou `draft_2d_scene`.',
            ];
        }

        throw new RuntimeException('Action invalide. Utilise `list_assets`, `read` ou `import_to_video`.');
    }
}
