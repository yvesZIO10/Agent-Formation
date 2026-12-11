<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\TutorialEntity;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Unified Media Bridge into the active 2D/3D Studio video project (Chantier 3).
 *
 * Imports authentic assets from ANY workspace source into `assets/` of the active 2D project:
 *  - `tutorial`: recorded desktop/browser tutorial captures (`avant_K.jpg`, `poster.jpg`),
 *    rendered per-step clips (`r{v}_clip_K.mp4`), or full recorded MP4 (`source.mp4` / mounted `mp4`)
 *  - `attachment`: images, videos, or audio files uploaded by the creator in the chat thread
 *  - `knowledge`: company images, videos, or audio assets from the Knowledge Base (wiring audio
 *    into `narration.music` when `use_as_music` is true so `mix-audio.mjs` mixes it automatically!)
 */
final class ImportMediaToProjectTool implements ConversationTool, AgentToolInterface
{
    public const MAX_ITEMS = 16;

    public function __construct(
        private MediaPlayback $playback,
        private MediaStore $store,
        private PrivateStorageInterface $privateStorage,
        private WorkspaceKnowledge $knowledge,
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ?ConversationAttachments $attachments = null,
    ) {
    }

    public function name(): string
    {
        return 'import_media_to_project';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Importe de vrais médias de l'entreprise directement dans le dossier `assets/` du projet vidéo 2D/3D actif : "
                . "(1) `source: \"tutorial\"` : importe les captures d'écran réelles d'un tutoriel filmé (par étapes, poster, clips d'étapes MP4 ou vidéo MP4) ; "
                . "(2) `source: \"attachment\"` : importe une image, vidéo ou piste audio déposée par le créateur dans la conversation ; "
                . "(3) `source: \"knowledge\"` : importe un visuel, une vidéo ou un audio de la Base de connaissances (avec `use_as_music: true` pour l'utiliser comme bande-son musicale mixée). "
                . "Les images importées sont renvoyées en Vision pour que tu puisses les cadrer précisément dans tes scènes. "
                . "VIDÉO DE RÉFÉRENCE : quand le créateur veut que le film S'INSPIRE d'une vidéo jointe (son style, son rythme, son montage) sans la montrer, importe-la avec `as_reference: true` : l'atelier reçoit la vidéo et sa fiche (plans, textes, son, palette, typographie) pour l'imiter, jamais pour l'incruster.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'source' => [
                        'type' => 'string',
                        'enum' => ['tutorial', 'attachment', 'knowledge'],
                        'description' => 'Origine des médias à importer.',
                    ],
                    'tutorial_id' => ['type' => 'string', 'description' => 'Pour source=tutorial : UUID du tutoriel (sinon le tutoriel filmé lié au fil).'],
                    'asset_id' => ['type' => 'string', 'description' => 'Pour source=tutorial : UUID direct du MediaAsset enregistré.'],
                    'include' => [
                        'type' => 'array',
                        'items' => ['type' => 'string', 'enum' => ['steps', 'step_clips', 'poster', 'video']],
                        'description' => 'Pour source=tutorial : quoi importer (défaut `["steps"]` : captures nettes de chaque étape ; `step_clips` : clips MP4 par étape ; `video` : vidéo MP4 complète).',
                    ],
                    'steps' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => 'Pour source=tutorial : numéros d\'étapes spécifiques à importer (sinon toutes jusqu\'à 8).',
                    ],
                    'attachment_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Pour source=attachment : UUIDs des pièces jointes du fil (si vide, importe toutes les images/vidéos/audios du fil).',
                    ],
                    'item_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Pour source=knowledge : UUIDs des éléments de la Base de connaissances.',
                    ],
                    'as_reference' => [
                        'type' => 'boolean',
                        'description' => "Pour source=attachment : les vidéos importées sont des modèles à imiter (style, rythme, montage), pas des plans à montrer dans le film.",
                    ],
                    'use_as_music' => [
                        'type' => 'boolean',
                        'description' => 'Si un fichier audio est importé, l\'attacher comme piste musicale mixée dans la vidéo (`narration.music`).',
                    ],
                    'title' => ['type' => 'string', 'description' => 'Titre optionnel du film 2D si le projet doit être initialisé.'],
                ],
                'required' => ['source'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->import($conversation->getWorkspace(), $user, $conversation, $input);
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Seul un créateur authentifié peut importer des médias dans un projet vidéo.');
        }

        return $this->import($context->workspace, $context->user, $context->conversation, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function import(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        array $input,
    ): array {
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut importer des médias dans un projet vidéo.');
        }
        if (!$this->store->isConfigured()) {
            throw new RuntimeException("Le stockage média n'est pas configuré sur cette plateforme.");
        }

        $source = is_string($input['source'] ?? null) ? strtolower(trim($input['source'])) : '';
        if (!in_array($source, ['tutorial', 'attachment', 'knowledge'], true)) {
            throw new RuntimeException('Source invalide : utilise `tutorial`, `attachment` ou `knowledge`.');
        }

        $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
            ? mb_substr(trim($input['title']), 0, Draft2dVideoTool::TITLE_MAX)
            : 'Film animé';

        // Capture any currently attached filmed tutorial BEFORE Studio2dProjects::ensure() creates the 2D request!
        $resolved = Studio2dProjects::ensure($this->em, $this->playback, $workspace, $user, $conversation, $title);
        $project = $resolved['asset'];
        $linkedFilmed = $resolved['linked_filmed'];
        $this->em->flush();

        $narration = $project->getNarration() ?? [];
        $storedAssets = is_array($narration['assets'] ?? null) ? $narration['assets'] : [];
        $assetUrlBase = sprintf('/api/workspaces/%s/media/%s/assets/', $workspace->getId(), $project->getId());
        $useAsMusic = ($input['use_as_music'] ?? false) === true;
        $asReference = ($input['as_reference'] ?? false) === true;

        $imported = [];
        $previewKeys = [];
        $musicWired = false;

        if ($source === 'tutorial') {
            $srcAsset = $this->resolveTutorialAsset($workspace, $input, $linkedFilmed);
            $include = is_array($input['include'] ?? null) && $input['include'] !== []
                ? array_values(array_filter($input['include'], 'is_string'))
                : ['steps'];
            $wantedSteps = is_array($input['steps'] ?? null)
                ? array_values(array_map('intval', array_filter($input['steps'], 'is_numeric')))
                : [];

            $stepsMeta = is_array($srcAsset->getSteps()) ? $srcAsset->getSteps() : [];
            $output = $srcAsset->getOutput();
            $guideImgs = is_array($output['guide'] ?? null) ? $output['guide'] : [];
            $thumbs = is_array($output['thumbnails'] ?? null) ? $output['thumbnails'] : [];
            $clipsMp4 = is_array($srcAsset->getPresentation()['documents']['clips_mp4'] ?? null)
                ? $srcAsset->getPresentation()['documents']['clips_mp4']
                : [];

            $chapters = $srcAsset->getNarration()['filmed'] ?? $srcAsset->getChapters();
            if (in_array('steps', $include, true)) {
                $count = 0;
                foreach ($chapters as $ch) {
                    $stepNo = (int) ($ch['step'] ?? 0);
                    if ($stepNo <= 0 || ($wantedSteps !== [] && !in_array($stepNo, $wantedSteps, true))) {
                        continue;
                    }
                    $meta = is_array($stepsMeta[(string) $stepNo] ?? null) ? $stepsMeta[(string) $stepNo] : [];
                    $srcFile = null;
                    if (is_string($meta['before'] ?? null) && $meta['before'] !== '') {
                        $srcFile = $meta['before'];
                    } elseif (is_string($guideImgs[(string) $stepNo] ?? null) && $guideImgs[(string) $stepNo] !== '') {
                        $srcFile = $guideImgs[(string) $stepNo];
                    } elseif (is_string($thumbs[(string) $stepNo] ?? null) && $thumbs[(string) $stepNo] !== '') {
                        $srcFile = $thumbs[(string) $stepNo];
                    }
                    if ($srcFile === null) {
                        continue;
                    }
                    $bytes = $this->store->read($srcAsset->prefix() . 'hls/' . $srcFile);
                    if ($bytes === '') {
                        continue;
                    }
                    $ext = strtolower(pathinfo($srcFile, PATHINFO_EXTENSION)) ?: 'jpg';
                    $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
                    $dstName = sprintf('tuto_step_%02d.%s', $stepNo, $ext);
                    $dstKey = $project->prefix() . 'assets/' . $dstName;
                    $this->store->put($dstKey, $bytes, $mime);
                    $storedAssets[$dstName] = [
                        'key' => $dstKey,
                        'hash' => hash('sha256', $bytes),
                        'kind' => 'image',
                        'source' => 'tutorial',
                        'source_asset_id' => (string) $srcAsset->getId(),
                        'step' => $stepNo,
                    ];
                    $imported[] = [
                        'kind' => 'image',
                        'step' => $stepNo,
                        'asset_path' => 'assets/' . $dstName,
                        'preview_url' => $assetUrlBase . $dstName,
                    ];
                    if (count($previewKeys) < 6) {
                        $previewKeys[] = ['scene' => $stepNo, 'key' => $dstKey];
                    }
                    if (++$count >= 8) {
                        break;
                    }
                }
            }

            if (in_array('poster', $include, true) && is_string($output['poster'] ?? null) && $output['poster'] !== '') {
                $bytes = $this->store->read($srcAsset->prefix() . 'hls/' . $output['poster']);
                if ($bytes !== '') {
                    $ext = strtolower(pathinfo($output['poster'], PATHINFO_EXTENSION)) ?: 'jpg';
                    $dstName = 'tuto_poster.' . $ext;
                    $dstKey = $project->prefix() . 'assets/' . $dstName;
                    $this->store->put($dstKey, $bytes, $ext === 'png' ? 'image/png' : 'image/jpeg');
                    $storedAssets[$dstName] = [
                        'key' => $dstKey,
                        'hash' => hash('sha256', $bytes),
                        'kind' => 'image',
                        'source' => 'tutorial',
                        'source_asset_id' => (string) $srcAsset->getId(),
                    ];
                    $imported[] = [
                        'kind' => 'image',
                        'asset_path' => 'assets/' . $dstName,
                        'preview_url' => $assetUrlBase . $dstName,
                    ];
                    if (count($previewKeys) < 6) {
                        $previewKeys[] = ['scene' => 1, 'key' => $dstKey];
                    }
                }
            }

            if (in_array('step_clips', $include, true)) {
                foreach ($clipsMp4 as $stepKey => $clipFile) {
                    $stepNo = (int) $stepKey;
                    if (!is_string($clipFile) || ($wantedSteps !== [] && !in_array($stepNo, $wantedSteps, true))) {
                        continue;
                    }
                    $bytes = $this->store->read($srcAsset->prefix() . 'hls/' . $clipFile);
                    if ($bytes === '') {
                        continue;
                    }
                    $dstName = sprintf('tuto_clip_%02d.mp4', $stepNo);
                    $dstKey = $project->prefix() . 'assets/' . $dstName;
                    $this->store->put($dstKey, $bytes, 'video/mp4');
                    $storedAssets[$dstName] = [
                        'key' => $dstKey,
                        'hash' => hash('sha256', $bytes),
                        'kind' => 'video',
                        'source' => 'tutorial',
                        'source_asset_id' => (string) $srcAsset->getId(),
                        'step' => $stepNo,
                    ];
                    $imported[] = [
                        'kind' => 'video',
                        'step' => $stepNo,
                        'asset_path' => 'assets/' . $dstName,
                        'preview_url' => $assetUrlBase . $dstName,
                    ];
                    if (count($imported) >= self::MAX_ITEMS) {
                        break;
                    }
                }
            }

            if (in_array('video', $include, true)) {
                $srcKey = is_string($output['mp4'] ?? null) && $output['mp4'] !== ''
                    ? $srcAsset->prefix() . 'hls/' . $output['mp4']
                    : $srcAsset->sourceKey();
                $bytes = $this->store->read($srcKey);
                if ($bytes !== '') {
                    $dstName = 'tuto_recording.mp4';
                    $dstKey = $project->prefix() . 'assets/' . $dstName;
                    $this->store->put($dstKey, $bytes, 'video/mp4');
                    $storedAssets[$dstName] = [
                        'key' => $dstKey,
                        'hash' => hash('sha256', $bytes),
                        'kind' => 'video',
                        'source' => 'tutorial',
                        'source_asset_id' => (string) $srcAsset->getId(),
                    ];
                    $imported[] = [
                        'kind' => 'video',
                        'asset_path' => 'assets/' . $dstName,
                        'preview_url' => $assetUrlBase . $dstName,
                    ];
                }
            }
        } elseif ($source === 'attachment') {
            if ($conversation === null) {
                throw new RuntimeException("Aucune conversation active pour importer des pièces jointes.");
            }
            $wantedIds = is_array($input['attachment_ids'] ?? null)
                ? array_values(array_filter($input['attachment_ids'], 'is_string'))
                : [];
            $attachments = $this->em->getRepository(ConversationAttachmentEntity::class)->findBy(
                ['conversation' => $conversation],
                ['createdAt' => 'ASC'],
            );
            foreach ($attachments as $idx => $att) {
                if (!in_array($att->getKind(), ['image', 'video', 'audio'], true)) {
                    continue;
                }
                if ($wantedIds !== [] && !in_array((string) $att->getId(), $wantedIds, true)) {
                    continue;
                }
                $key = (string) $att->getFile()->getObjectKey()->value;
                $bytes = $this->privateStorage->read($key);
                if ($bytes === '') {
                    continue;
                }
                $ext = $this->extensionFor($att->getName(), $att->getMediaType());
                $slug = $this->slug(pathinfo($att->getName(), PATHINFO_FILENAME) ?: sprintf('upload_%02d', $idx + 1));
                $dstName = sprintf('upload_%s.%s', $slug, $ext);
                $dstKey = $project->prefix() . 'assets/' . $dstName;
                $this->store->put($dstKey, $bytes, $att->getMediaType());
                $storedAssets[$dstName] = [
                    'key' => $dstKey,
                    'hash' => hash('sha256', $bytes),
                    'kind' => $att->getKind(),
                    'source' => 'attachment',
                    'attachment_id' => (string) $att->getId(),
                ];
                if ($asReference && $att->getKind() === 'video') {
                    // What the video reading model saw and heard (or its transcript), kept beside it for the studio.
                    try {
                        $sheet = trim((string) $this->attachments?->textOf($att));
                    } catch (\Throwable) {
                        $sheet = '';
                    }
                    $storedAssets[$dstName]['reference'] = true;
                    if ($sheet !== '') {
                        $this->store->put($dstKey . '.reference.md', $sheet, 'text/markdown; charset=utf-8');
                        $storedAssets[$dstName]['sheet_key'] = $dstKey . '.reference.md';
                    }
                }
                if ($att->getKind() === 'audio' && $useAsMusic) {
                    $narration['music'] = [
                        'key' => $dstKey,
                        'offset_s' => 0.0,
                        'bpm' => 120.0,
                        'drop_s' => 0.0,
                        'duration_s' => 60.0,
                    ];
                    $musicWired = true;
                }
                $imported[] = [
                    'attachment_id' => (string) $att->getId(),
                    'name' => $att->getName(),
                    'kind' => $att->getKind(),
                    'reference' => $storedAssets[$dstName]['reference'] ?? false,
                    'asset_path' => 'assets/' . $dstName,
                    'preview_url' => $assetUrlBase . $dstName,
                ];
                if ($att->getKind() === 'image' && count($previewKeys) < 6) {
                    $previewKeys[] = ['scene' => count($previewKeys) + 1, 'key' => $dstKey];
                }
                if (count($imported) >= self::MAX_ITEMS) {
                    break;
                }
            }
        } elseif ($source === 'knowledge') {
            $ids = is_array($input['item_ids'] ?? null)
                ? array_slice(array_values(array_unique(array_filter($input['item_ids'], 'is_string'))), 0, self::MAX_ITEMS)
                : [];
            if ($ids === []) {
                throw new RuntimeException('Fournis au moins un identifiant dans `item_ids` pour source=knowledge.');
            }
            foreach ($ids as $idx => $itemId) {
                $bin = $this->knowledge->readAssetBinary($workspace, $itemId);
                if (!in_array($bin['kind'], ['image', 'audio', 'video'], true)) {
                    continue;
                }
                $ext = $this->extensionFor($bin['name'], $bin['mime']);
                $slug = $this->slug(pathinfo($bin['name'], PATHINFO_FILENAME) ?: $bin['title'] ?: sprintf('kb_%02d', $idx + 1));
                $dstName = sprintf('kb_%s.%s', $slug, $ext);
                $dstKey = $project->prefix() . 'assets/' . $dstName;
                $this->store->put($dstKey, $bin['bytes'], $bin['mime']);
                $storedAssets[$dstName] = [
                    'key' => $dstKey,
                    'hash' => hash('sha256', $bin['bytes']),
                    'kind' => $bin['kind'],
                    'source' => 'knowledge_base',
                    'kb_item_id' => $itemId,
                ];
                if ($bin['kind'] === 'audio' && $useAsMusic) {
                    $narration['music'] = [
                        'key' => $dstKey,
                        'offset_s' => 0.0,
                        'bpm' => 120.0,
                        'drop_s' => 0.0,
                        'duration_s' => 60.0,
                    ];
                    $musicWired = true;
                }
                $imported[] = [
                    'item_id' => $itemId,
                    'title' => $bin['title'],
                    'kind' => $bin['kind'],
                    'asset_path' => 'assets/' . $dstName,
                    'preview_url' => $assetUrlBase . $dstName,
                ];
                if ($bin['kind'] === 'image' && count($previewKeys) < 6) {
                    $previewKeys[] = ['scene' => count($previewKeys) + 1, 'key' => $dstKey];
                }
            }
        }

        if ($imported === []) {
            throw new RuntimeException('Aucun média exploitable trouvé pour cette importation.');
        }

        $narration['assets'] = $storedAssets;
        $project->narrate($narration);
        $this->em->flush();

        return [
            'project_asset_id' => (string) $project->getId(),
            'imported_count' => count($imported),
            'music_wired' => $musicWired,
            'assets' => $imported,
            'preview_keys' => $previewKeys,
            'next' => $asReference
                ? "Ces vidéos sont réunies comme références : l'atelier les recevra avec leur fiche avec `make_film`, pour en imiter le style, le rythme et le montage, sans les montrer. Dis dans son `brief` ce qu'il faut en reprendre."
                : "Ces médias sont réunis pour le film : l'atelier les recevra tous avec `make_film` et les montrera tels quels. Dis dans son `brief` où chacun doit servir, en le nommant par son fichier.",
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @param ?array<string,mixed> $linkedFilmed
     */
    private function resolveTutorialAsset(WorkspaceEntity $workspace, array $input, ?array $linkedFilmed): MediaAssetEntity
    {
        $assetId = is_string($input['asset_id'] ?? null) ? trim($input['asset_id']) : '';
        if ($assetId === '' && is_string($linkedFilmed['asset_id'] ?? null)) {
            $assetId = trim($linkedFilmed['asset_id']);
        }
        if ($assetId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $assetId) === 1) {
            $asset = $this->em->find(MediaAssetEntity::class, new Id($assetId));
            if ($asset instanceof MediaAssetEntity && $asset->getWorkspace()->getId()->equals($workspace->getId())) {
                return $asset;
            }
        }

        $tutorialId = is_string($input['tutorial_id'] ?? null) ? trim($input['tutorial_id']) : '';
        if ($tutorialId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $tutorialId) === 1) {
            $tutorial = $this->em->find(TutorialEntity::class, new Id($tutorialId));
            if ($tutorial instanceof TutorialEntity && $tutorial->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($tutorial->getTrainingRequest());
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
            // `find_tutorials` names a tutorial by the id of its request: found by that id too.
            $asked = $this->em->find(\Agent\Domain\Entities\TrainingRequestEntity::class, new Id($tutorialId));
            if ($asked instanceof \Agent\Domain\Entities\TrainingRequestEntity && $asked->getWorkspace()->getId()->equals($workspace->getId())) {
                $asset = $this->playback->ofRequest($asked);
                if ($asset instanceof MediaAssetEntity) {
                    return $asset;
                }
            }
        }

        throw new RuntimeException('Tutoriel ou vidéo enregistrée introuvable : précise `tutorial_id` (via `find_tutorials`) ou `asset_id`.');
    }

    private function extensionFor(string $name, string $mime): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '' && preg_match('/\A[a-z0-9]{2,5}\z/', $ext) === 1) {
            return $ext;
        }

        return match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            'image/gif' => 'gif',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
            'video/quicktime' => 'mov',
            'audio/mpeg' => 'mp3',
            'audio/wav', 'audio/x-wav' => 'wav',
            default => 'jpg',
        };
    }

    private function slug(string $raw): string
    {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $raw) ?: 'media');
        $clean = trim($clean, '_');

        return mb_substr($clean !== '' ? $clean : 'media', 0, 32);
    }
}
