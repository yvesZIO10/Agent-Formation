<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConversationTool;
use Conversation\Application\OutgoingAddress;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\DemoBrowserClient;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Bidirectional Product Visual Capture Bridge (Chantier 3):
 *
 * Lets ANY creator agent (Video 2D/3D Studio, Creator Chat, SOP Studio) autonomously
 * capture authentic live product visuals — PNG screenshots OR H.264 MP4 interaction clips —
 * directly from a web product via the SSRF-guarded `demo-browser` Playwright runner, OR
 * check available desktop captures / Windows workstations for local desktop software.
 *
 * Captured visuals are stored cleanly in S3, registered into the active 2D/3D video
 * project's `assets/` folder (when `attach_to_video` is true), AND returned with
 * `preview_keys` so Claude Vision immediately sees the real captured product screen.
 */
final class CaptureProductVisualTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private DemoBrowserClient $browser,
        private MediaStore $store,
        private MediaPlayback $playback,
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private OutgoingAddress $addresses,
    ) {
    }

    public function name(): string
    {
        return 'capture_product_visual';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Prend une vraie image d'un site ou d'un logiciel, pour un film, un document ou une procédure. "
                . "`web_screenshot` : photo d'une page web publique, après des clics ou un défilement si besoin. `web_clip` : court film (2 à 15 secondes) d'une manipulation sur un site. `desktop_guide` : pour un logiciel du PC (Word, Excel, ERP), dit quelles captures existent déjà dans la bibliothèque et quels postes peuvent filmer. "
                . "Tu vois l'image captée dans la réponse. Elle remplit un formulaire pour le montrer, sans jamais l'envoyer. Un site qui demande la connexion du créateur s'ouvre plutôt dans son Chrome (chrome_browser).",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'mode' => [
                        'type' => 'string',
                        'enum' => ['web_screenshot', 'web_clip', 'desktop_guide'],
                        'description' => 'Mode de capture souhaité.',
                    ],
                    'url' => [
                        'type' => 'string',
                        'description' => 'URL publique http(s) du produit web à capturer (requis pour web_screenshot et web_clip).',
                    ],
                    'name' => [
                        'type' => 'string',
                        'description' => 'Nom court de l\'asset (ex. "dashboard_hero", "workflow_demo"), utilisé comme `assets/cap_<name>.(png|mp4)`.',
                    ],
                    'width' => ['type' => 'integer', 'minimum' => 360, 'maximum' => 1920, 'description' => 'Largeur viewport (1280 par défaut).'],
                    'height' => ['type' => 'integer', 'minimum' => 360, 'maximum' => 1920, 'description' => 'Hauteur viewport (720 par défaut).'],
                    'full_page' => ['type' => 'boolean', 'description' => 'Pour web_screenshot : capturer toute la hauteur de page (false par défaut).'],
                    'selector' => ['type' => 'string', 'description' => 'Pour web_screenshot : sélecteur CSS d\'un composant précis à cadrer.'],
                    'wait_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 5000, 'description' => 'Attente supplémentaire après chargement en ms (600 par défaut).'],
                    'duration_ms' => ['type' => 'integer', 'minimum' => 1500, 'maximum' => 15000, 'description' => 'Pour web_clip : durée du clip MP4 en ms (5000 par défaut).'],
                    'actions' => [
                        'type' => 'array',
                        'maxItems' => 12,
                        'description' => 'Actions facultatives à jouer avant la capture ou pendant le clip (scroll, click, hover, fill, wait, press_key, navigate).',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string', 'enum' => ['wait', 'scroll', 'click', 'hover', 'fill', 'press_key', 'navigate']],
                                'selector' => ['type' => 'string'],
                                'text' => ['type' => 'string'],
                                'value' => ['type' => 'string'],
                                'key' => ['type' => 'string'],
                                'url' => ['type' => 'string'],
                                'dy' => ['type' => 'integer'],
                                'ms' => ['type' => 'integer'],
                                'x' => ['type' => 'number'],
                                'y' => ['type' => 'number'],
                            ],
                            'required' => ['type'],
                        ],
                    ],
                    'attach_to_video' => [
                        'type' => 'boolean',
                        'description' => 'true (défaut dans le chat vidéo) : enregistre directement dans `assets/` du projet vidéo 2D actif ; false : capture autonome (ex. pour un SOP).',
                    ],
                    'title' => ['type' => 'string', 'description' => 'Titre du film 2D si un nouveau projet vidéo doit être initialisé.'],
                    'software_name' => ['type' => 'string', 'description' => 'Pour desktop_guide : nom du logiciel poste (ex. "Word", "Odoo", "SAP").'],
                ],
                'required' => ['mode'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->capture($conversation->getWorkspace(), $user, $conversation, $input, true);
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Seul un créateur authentifié peut capturer un visuel produit.');
        }
        $defaultAttach = $context->surface === AgentContext::SURFACE_CHAT && $context->conversation !== null;

        return $this->capture($context->workspace, $context->user, $context->conversation, $input, $defaultAttach, (array) ($context->metadata['said'] ?? []));
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string> $said What the creator wrote, on a screen that has no thread.
     * @return array<string,mixed>
     */
    private function capture(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        array $input,
        bool $defaultAttach,
        array $said = [],
    ): array {
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut capturer des visuels produit.');
        }

        $mode = is_string($input['mode'] ?? null) ? strtolower(trim($input['mode'])) : '';
        if ($mode === 'desktop_guide') {
            return $this->desktopGuide($workspace, is_string($input['software_name'] ?? null) ? trim($input['software_name']) : '');
        }
        if (!in_array($mode, ['web_screenshot', 'web_clip'], true)) {
            throw new RuntimeException('Mode invalide : utilise `web_screenshot`, `web_clip` ou `desktop_guide`.');
        }
        if (!$this->store->isConfigured()) {
            throw new RuntimeException("Le stockage média n'est pas configuré sur cette plateforme.");
        }

        $url = is_string($input['url'] ?? null) ? trim($input['url']) : '';
        if ($url === '' || !preg_match('/\Ahttps?:\/\//i', $url)) {
            throw new RuntimeException('Indique une URL http:// ou https:// valide à capturer.');
        }
        $this->addresses->refuseMadeUp($conversation, [$url, ...array_column(array_filter((array) ($input['actions'] ?? []), 'is_array'), 'url')], $said);

        $slug = $this->slug(is_string($input['name'] ?? null) ? $input['name'] : (parse_url($url, PHP_URL_HOST) ?: 'capture'));
        $attachToVideo = array_key_exists('attach_to_video', $input) ? (bool) $input['attach_to_video'] : $defaultAttach;

        $payload = [
            'url' => $url,
            'width' => isset($input['width']) && is_int($input['width']) ? max(360, min(1920, $input['width'])) : 1280,
            'height' => isset($input['height']) && is_int($input['height']) ? max(360, min(1920, $input['height'])) : 720,
            'actions' => is_array($input['actions'] ?? null) ? array_slice($input['actions'], 0, 12) : [],
        ];

        $media = null;
        if ($attachToVideo && $conversation !== null) {
            $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
                ? mb_substr(trim($input['title']), 0, MakeFilmTool::TITLE_MAX)
                : 'Film produit';
            $resolved = Studio2dProjects::ensure($this->em, $this->playback, $workspace, $user, $conversation, $title);
            $media = $resolved['asset'];
            $this->em->flush();
        }

        if ($mode === 'web_screenshot') {
            if (isset($input['full_page'])) {
                $payload['full_page'] = (bool) $input['full_page'];
            }
            if (is_string($input['selector'] ?? null) && trim($input['selector']) !== '') {
                $payload['selector'] = trim($input['selector']);
            }
            if (isset($input['wait_ms']) && is_int($input['wait_ms'])) {
                $payload['wait_ms'] = max(0, min(5000, $input['wait_ms']));
            }

            $resp = $this->browser->captureScreenshot($payload);
            $png = base64_decode((string) ($resp['png_base64'] ?? ''), true);
            if (!is_string($png) || strlen($png) < 100) {
                throw new RuntimeException('La capture web est vide ou illisible.');
            }

            $fileName = sprintf('cap_%s.png', $slug);
            if ($media instanceof MediaAssetEntity) {
                $s3Key = $media->prefix() . 'assets/' . $fileName;
                $this->store->put($s3Key, $png, 'image/png');
                $this->registerProjectAsset($media, $fileName, [
                    'key' => $s3Key,
                    'hash' => hash('sha256', $png),
                    'kind' => 'image',
                    'source' => 'demo_browser',
                    'url' => (string) ($resp['final_url'] ?? $url),
                ]);
                $publicUrl = sprintf('/api/workspaces/%s/media/%s/assets/%s', $workspace->getId(), $media->getId(), $fileName);
            } else {
                $captureName = sprintf('%s_%s', bin2hex(random_bytes(6)), $fileName);
                $s3Key = sprintf('workspaces/%s/captures/%s', $workspace->getId(), $captureName);
                $this->store->put($s3Key, $png, 'image/png');
                $publicUrl = sprintf('/api/workspaces/%s/knowledge/captures/%s', $workspace->getId(), $captureName);
            }

            return [
                'mode' => 'web_screenshot',
                'title' => (string) ($resp['title'] ?? ''),
                'final_url' => (string) ($resp['final_url'] ?? $url),
                'width' => (int) ($resp['width'] ?? $payload['width']),
                'height' => (int) ($resp['height'] ?? $payload['height']),
                'size_bytes' => strlen($png),
                'asset_path' => $media instanceof MediaAssetEntity ? 'assets/' . $fileName : null,
                'storage_key' => $s3Key,
                'url' => $publicUrl,
                'preview_keys' => [['scene' => 1, 'key' => $s3Key]],
                ...self::notSent($resp),
                'next' => $media instanceof MediaAssetEntity
                    ? "Capture produit réelle prête dans `assets/{$fileName}` : vérifie l'image reçue en Vision puis intègre-la dans ta scène (`<img src=\"assets/{$fileName}\">` ou `<canvas>`)."
                    : "Capture produit réelle enregistrée (`url`: {$publicUrl}) : appelle immédiatement `insert_sop_visual` avec `image_url: \"{$publicUrl}\"` pour l'insérer dans le SOP.",
            ];
        }

        // mode === 'web_clip'
        $payload['duration_ms'] = isset($input['duration_ms']) && is_int($input['duration_ms'])
            ? max(1500, min(15000, $input['duration_ms']))
            : 5000;

        $resp = $this->browser->captureClip($payload);
        $mp4 = base64_decode((string) ($resp['mp4_base64'] ?? ''), true);
        if (!is_string($mp4) || strlen($mp4) < 500) {
            throw new RuntimeException('Le clip vidéo produit capturé est vide ou invalide.');
        }
        $poster = base64_decode((string) ($resp['poster_png_base64'] ?? ''), true);

        $fileName = sprintf('cap_%s.mp4', $slug);
        $posterKey = null;
        if ($media instanceof MediaAssetEntity) {
            $s3Key = $media->prefix() . 'assets/' . $fileName;
            $this->store->put($s3Key, $mp4, 'video/mp4');
            if (is_string($poster) && strlen($poster) > 100) {
                $posterKey = $media->prefix() . 'assets/' . $fileName . '.poster.png';
                $this->store->put($posterKey, $poster, 'image/png');
            }
            $this->registerProjectAsset($media, $fileName, [
                'key' => $s3Key,
                'hash' => hash('sha256', $mp4),
                'kind' => 'video',
                'source' => 'demo_browser',
                'url' => (string) ($resp['final_url'] ?? $url),
                'duration_ms' => (int) ($resp['duration_ms'] ?? $payload['duration_ms']),
            ]);
            $publicUrl = sprintf('/api/workspaces/%s/media/%s/assets/%s', $workspace->getId(), $media->getId(), $fileName);
        } else {
            $captureName = sprintf('%s_%s', bin2hex(random_bytes(6)), $fileName);
            $s3Key = sprintf('workspaces/%s/captures/%s', $workspace->getId(), $captureName);
            $this->store->put($s3Key, $mp4, 'video/mp4');
            if (is_string($poster) && strlen($poster) > 100) {
                $posterKey = $s3Key . '.poster.png';
                $this->store->put($posterKey, $poster, 'image/png');
            }
            $publicUrl = sprintf('/api/workspaces/%s/knowledge/captures/%s', $workspace->getId(), $captureName);
        }

        return [
            'mode' => 'web_clip',
            'title' => (string) ($resp['title'] ?? ''),
            'final_url' => (string) ($resp['final_url'] ?? $url),
            'width' => (int) ($resp['width'] ?? $payload['width']),
            'height' => (int) ($resp['height'] ?? $payload['height']),
            'duration_ms' => (int) ($resp['duration_ms'] ?? $payload['duration_ms']),
            'size_bytes' => strlen($mp4),
            'asset_path' => $media instanceof MediaAssetEntity ? 'assets/' . $fileName : null,
            'storage_key' => $s3Key,
            'url' => $publicUrl,
            'preview_keys' => $posterKey !== null ? [['scene' => 1, 'key' => $posterKey]] : [],
            ...self::notSent($resp),
            'next' => $media instanceof MediaAssetEntity
                ? "Clip réel du produit prêt (`assets/{$fileName}`). " . "Ces médias sont réunis pour le film : l'atelier les recevra tous avec `make_film` et les montrera tels quels. Dis dans son `brief` où chacun doit servir, en le nommant par son fichier."
                : "Clip produit H.264 enregistré (`storage_key`: {$s3Key}).",
        ];
    }

    /**
     * @param array<string,mixed> $resp
     * @return array<string,string>
     */
    private static function notSent(array $resp): array
    {
        return ($resp['not_sent'] ?? false) === true
            ? ['note' => 'Le formulaire rempli pour la capture n\'a pas été envoyé : l\'image montre la page juste avant. Pour l\'envoyer vraiment, il faut l\'accord du créateur (cloud_browser).']
            : [];
    }

    /** @return array<string,mixed> */
    private function desktopGuide(WorkspaceEntity $workspace, string $softwareName): array
    {
        $workstations = $this->em->getRepository(WorkstationEntity::class)->findBy(['workspace' => $workspace]);
        $online = [];
        foreach ($workstations as $ws) {
            if ($ws->isOnline()) {
                $online[] = $ws->getName()->value;
            }
        }

        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT a.id, r.title, r.prompt, r.software, r.application, a.chapters
             FROM media_asset a
             JOIN training_request r ON r.id = a.training_request_id
             WHERE a.workspace_id = ? AND a.status = 'ready' AND r.software <> 'animation_2d'
             ORDER BY a.created_at DESC
             LIMIT 40",
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $needle = mb_strtolower($softwareName);
        $matching = [];
        foreach ($rows as $row) {
            $title = trim((string) ($row['title'] ?: $row['prompt'] ?: 'Tutoriel'));
            $software = (string) ($row['application'] ?: $row['software'] ?: '');
            $haystack = mb_strtolower($title . ' ' . $software . ' ' . ((string) ($row['software'] ?? '')));
            if ($needle !== '' && !str_contains($haystack, $needle)) {
                continue;
            }
            $chapters = json_decode((string) ($row['chapters'] ?? '[]'), true);
            $matching[] = [
                'asset_id' => Uuid::fromBytes((string) $row['id'])->toString(),
                'title' => $title,
                'software' => $software,
                'chapters' => is_array($chapters) ? count($chapters) : 0,
            ];
            if (count($matching) >= 8) {
                break;
            }
        }

        return [
            'mode' => 'desktop_guide',
            'software_query' => $softwareName,
            'online_workstations' => $online,
            'existing_recorded_tutorials' => $matching,
            'next' => $matching !== []
                ? 'Des tutoriels enregistrés existent déjà dans la bibliothèque : tu peux importer immédiatement leurs vraies captures d’écran ou clips via `import_media_to_project(source="tutorial", tutorial_id="...")`, ou lancer un nouvel enregistrement desktop via `create_training_request`.'
                : ($online !== []
                    ? 'Aucun tutoriel enregistré correspondant n\'est en bibliothèque, mais ' . count($online) . ' poste(s) Agent Desktop sont en ligne : propose au créateur de capturer le logiciel avec `create_training_request` puis d\'importer les captures dans l\'animation.'
                    : 'Aucun poste Agent Desktop n\'est connecté en ce moment. Tu peux demander au créateur de déposer une capture dans le chat (puis `import_media_to_project(source="attachment")`), importer un asset de la Base de connaissances, ou capturer une version web via `mode="web_screenshot"`.'),
        ];
    }

    /** @param array<string,mixed> $meta */
    private function registerProjectAsset(MediaAssetEntity $media, string $fileName, array $meta): void
    {
        $narration = $media->getNarration() ?? [];
        $stored = is_array($narration['assets'] ?? null) ? $narration['assets'] : [];
        $stored[$fileName] = $meta;
        $narration['assets'] = $stored;
        $media->narrate($narration);
        $this->em->flush();
    }

    private function slug(string $raw): string
    {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $raw) ?: 'visual');
        $clean = trim($clean, '_');

        return mb_substr($clean !== '' ? $clean : 'visual', 0, 32);
    }
}
