<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use Ai\Domain\Services\RetiredModelPolicy;
use Billing\Domain\ValueObjects\PlanConfig\ChatConfig;
use Billing\Domain\ValueObjects\PlanConfig\ClassifierConfig;
use Billing\Domain\ValueObjects\PlanConfig\CoachConfig;
use Billing\Domain\ValueObjects\PlanConfig\ComposerConfig;
use Billing\Domain\ValueObjects\PlanConfig\ConnectorsConfig;
use Billing\Domain\ValueObjects\PlanConfig\ImagineConfig;
use Billing\Domain\ValueObjects\PlanConfig\MemoryConfig;
use Billing\Domain\ValueObjects\PlanConfig\TranscriberConfig;
use Billing\Domain\ValueObjects\PlanConfig\StylesConfig;
use Billing\Domain\ValueObjects\PlanConfig\VideoConfig;
use Billing\Domain\ValueObjects\PlanConfig\VisualStudioConfig;
use Billing\Domain\ValueObjects\PlanConfig\VoiceIsolatorConfig;
use Billing\Domain\ValueObjects\PlanConfig\VoiceOverConfig;
use Billing\Domain\ValueObjects\PlanConfig\WriterConfig;
use Billing\Domain\ValueObjects\PlanConfig\WatchConfig;
use Billing\Domain\ValueObjects\PlanConfig\RoutineConfig;
use JsonSerializable;
use Override;

class PlanConfig implements JsonSerializable
{
    public readonly WriterConfig $writer;
    public readonly ImagineConfig $imagine;
    public readonly TranscriberConfig $transcriber;
    public readonly VoiceOverConfig $voiceover;
    public readonly ChatConfig $chat;
    public readonly VoiceIsolatorConfig $voiceIsolator;
    public readonly ClassifierConfig $classifier;
    public readonly ComposerConfig $composer;
    public readonly VideoConfig $video;
    public readonly StylesConfig $styles;
    public readonly VisualStudioConfig $visualStudio;
    public readonly CoachConfig $coach;
    public readonly WatchConfig $watch;
    public readonly RoutineConfig $routines;

    public readonly MemoryConfig $memory;
    public readonly ConnectorsConfig $connectors;

    /** Whether private mode — temporary, session-scoped generations — is allowed */
    public readonly bool $privateMode;

    /** @var null|array<string,bool> null = all models allowed */
    public readonly ?array $models;

    /** @var array<string,bool> */
    public readonly array $tools;

    /** @var null|array<string> */
    public readonly ?array $assistants;

    /** @var null|array<string> */
    public readonly ?array $presets;

    /** @var array<string, array> */
    public readonly array $extensions;

    public function __construct(?array $data = null)
    {
        $data = RetiredModelPolicy::cleanConfiguration($data ?? []);

        // Stored plans may still carry `writer.model`; it is read past. The
        // writer's model is chosen per run in the wizard now, from the same
        // list chat offers.
        $this->writer = new WriterConfig(
            $data['writer']['is_enabled'] ?? false,
            $this->nullableInt(
                $data['writer']['custom_templates_limit']
                    ?? $data['writer']['customTemplatesLimit']
                    ?? null
            ),
            (bool) (
                $data['writer']['workspace_templates_enabled']
                    ?? $data['writer']['workspaceTemplatesEnabled']
                    ?? false
            )
        );

        $this->imagine = new ImagineConfig(
            $data['imagine']['is_enabled'] ?? false
        );

        $this->transcriber = new TranscriberConfig(
            $data['transcriber']['is_enabled'] ?? false
        );

        $this->voiceover = new VoiceOverConfig(
            $data['voiceover']['is_enabled'] ?? false,
            isset($data['voiceover']['clone_cap'])
                ? (int) $data['voiceover']['clone_cap'] : null
        );

        $this->chat = new ChatConfig(
            $data['chat']['is_enabled'] ?? false,
            isset($data['chat']['custom_assistants_cap'])
                ? (int) $data['chat']['custom_assistants_cap'] : null
        );

        $this->voiceIsolator = new VoiceIsolatorConfig(
            $data['voice_isolator']['is_enabled'] ?? false
        );

        $this->classifier = new ClassifierConfig(
            $data['classifier']['is_enabled'] ?? false
        );

        $this->composer = new ComposerConfig(
            $data['composer']['is_enabled'] ?? false
        );

        $this->video = new VideoConfig(
            $data['video']['is_enabled'] ?? false
        );

        // Les styles du Studio : absents des forfaits enregistres avant leur
        // arrivee, donc ouverts par defaut, comme le Canva.
        $this->styles = new StylesConfig(
            (bool) ($data['styles']['is_enabled'] ?? true),
            $this->nullableInt($data['styles']['custom_styles_limit'] ?? null),
            (bool) ($data['styles']['workspace_styles_enabled'] ?? true)
        );

        $this->visualStudio = new VisualStudioConfig(
            $data['visual_studio']['is_enabled'] ?? true
        );

        $this->coach = new CoachConfig(
            $data['coach']['is_enabled'] ?? true,
            isset($data['coach']['monthly_cost_cap'])
                ? (float) $data['coach']['monthly_cost_cap'] : null
        );

        $this->routines = new RoutineConfig(is_array($data['routines'] ?? null) ? $data['routines'] : []);

        $watch = is_array($data['watch'] ?? null) ? $data['watch'] : [];
        $this->watch = new WatchConfig([
            'is_enabled' => (bool) ($watch['is_enabled'] ?? false),
            'active_watch_cap' => max(
                0,
                (int) ($watch['active_watch_cap'] ?? 10000)
            ),
            'monthly_provider_credit_cap' => isset($watch['monthly_provider_credit_cap'])
                ? max(0, (int) $watch['monthly_provider_credit_cap'])
                : null,
            'max_sources_per_run' => max(
                1,
                min(1000, (int) ($watch['max_sources_per_run'] ?? 100))
            ),
        ]);

        // La clef de garde reste $tools['memory'] : ce bloc n'ajoute que le
        // quota et l'enregistrement automatique. Un forfait enregistre avant
        // son existence herite donc de son propre droit `tools.memory`, sans
        // rien perdre.
        $memory = is_array($data['memory'] ?? null) ? $data['memory'] : [];
        $this->memory = new MemoryConfig([
            'is_enabled' => (bool) (
                $memory['is_enabled']
                ?? ($data['tools']['memory'] ?? false)
            ),
            'max_memories_per_user' => max(
                1,
                min(
                    MemoryConfig::HARD_CAP,
                    (int) ($memory['max_memories_per_user'] ?? 200)
                )
            ),
            'auto_save_enabled' => (bool) (
                $memory['auto_save_enabled']
                ?? false
            ),
        ]);
        $this->privateMode = (bool) ($data['private_mode'] ?? false);

        if (array_key_exists('models', $data) && $data['models'] === null) {
            $this->models = null;
        } elseif (isset($data['models']) && is_array($data['models'])) {
            $models = [];
            foreach ($data['models'] as $model => $enabled) {
                $models[$model] = (bool) $enabled;
            }
            $this->models = $models;
        } else {
            $this->models = null;
        }

        $chatToolsEnabled = $data['chat']['is_enabled'] ?? false;
        $tools = [
            'embedding_search' => false,
            'web_search' => false,
            'google_search' => false,
            'youtube' => false,
            'web_read' => false,
            'web_extract' => false,
            'web_scrap' => false,
            'site_map' => false,
            'site_crawl' => false,
            'web_monitor' => false,
            'web_import' => false,
            'generate_media' => false,
            'memory' => false,
            'canvas' => false,
            'ask_questions' => false,
            'chat_history' => false,
            'brainstorm' => false,
            'search_workspace_knowledge' => false,
            'composio' => false,
            'composio_write' => false,
            'generate_document' => $chatToolsEnabled,
            'generate_pdf' => $chatToolsEnabled,
            'connectors' => false,
        ];

        foreach ($tools as $tool => $enabled) {
            $stored = $data['tools'][$tool] ?? null;

            if (
                in_array($tool, [
                    'generate_document',
                    'generate_pdf',
                ], true)
            ) {
                $tools[$tool] = $stored === null
                    ? (bool) $chatToolsEnabled
                    : (bool) $stored;

                continue;
            }

            $tools[$tool] = (bool) ($stored ?? false);
        }

        if (!array_key_exists('web_search', $data['tools'] ?? [])) {
            $tools['web_search'] = (bool) ($data['tools']['google_search'] ?? false);
        }

        // V5 a renomme `generate_image` en `generate_media`. Un forfait
        // enregistre avant garde son droit sous l'ancienne clef.
        if (!array_key_exists('generate_media', $data['tools'] ?? [])) {
            $tools['generate_media'] = (bool) ($data['tools']['generate_image'] ?? false);
        }

        if (!array_key_exists('web_read', $data['tools'] ?? [])) {
            $tools['web_read'] = (bool) ($data['tools']['web_scrap'] ?? false);
        }

        // Le dossier de travail importait des pages web sans aucune condition
        // de forfait avant l'existence de cette cle. Un plan enregistre avant
        // elle doit donc garder la fonctionnalite : la refuser ferait
        // disparaitre, au deploiement, un service que le client utilise deja.
        // L'exploitant la retire plan par plan s'il veut la reserver.
        // L'historique de chat etait vendu sous le droit « memoire », alors que
        // ce sont deux mecanismes differents. Un forfait enregistre avant cette
        // separation doit le conserver : le refuser supprimerait au deploiement
        // une fonctionnalite deja utilisee.
        if (!array_key_exists('chat_history', $data['tools'] ?? [])) {
            $tools['chat_history'] = (bool) ($data['tools']['memory'] ?? false);
        }

        if (!array_key_exists('web_import', $data['tools'] ?? [])) {
            $tools['web_import'] = true;
        }

        $this->tools = $tools;

        $this->connectors = ConnectorsConfig::fromArray(
            isset($data['connectors']) && is_array($data['connectors']) ? $data['connectors'] : []
        );

        $this->assistants = isset($data['assistants']) && is_array($data['assistants'])
            ? array_filter(
                $data['assistants'],
                fn($assistant) =>  is_string($assistant)
            ) : null;

        $this->presets = isset($data['presets']) && is_array($data['presets'])
            ? array_filter(
                $data['presets'],
                fn($assistant) =>  is_string($assistant)
            ) : null;

        $this->extensions = isset($data['extensions']) && is_array($data['extensions'])
            ? $data['extensions']
            : [];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'writer' => $this->writer,
            'imagine' => $this->imagine,
            'transcriber' => $this->transcriber,
            'voiceover' => $this->voiceover,
            'chat' => $this->chat,
            'voice_isolator' => $this->voiceIsolator,
            'classifier' => $this->classifier,
            'composer' => $this->composer,
            'video' => $this->video,
            'styles' => $this->styles,
            'visual_studio' => $this->visualStudio,
            'coach' => $this->coach,
            'watch' => $this->watch,
            'routines' => $this->routines,
            'memory' => $this->memory,
            'private_mode' => $this->privateMode,
            'models' => $this->models,
            'tools' => $this->tools,
            'connectors' => $this->connectors,
            'assistants' => $this->assistants,
            'presets' => $this->presets,
            'extensions' => (object) $this->extensions,
        ];
    }

    public function toArray(): array
    {
        return json_decode(json_encode($this), true);
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
