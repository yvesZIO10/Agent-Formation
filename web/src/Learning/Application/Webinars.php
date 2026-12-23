<?php

declare(strict_types=1);

namespace Learning\Application;

use Conversation\Infrastructure\LiveSessions;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Webinar & Webinar Funnel studio service (Lot 10, PR 1).
 *
 * Manages company-scoped webinars, their ordered Run-of-Show slide decks
 * (editorial slides, embedded library tutorials, live polls, CTA cards),
 * schedule modes (fixed / evergreen / both), presenter persona and Composio MCP policy.
 */
final class Webinars
{
    public const DRAFT = 'draft';
    public const SCHEDULED = 'scheduled';
    public const LIVE = 'live';
    public const ENDED = 'ended';
    public const ARCHIVED = 'archived';
    public const STATUSES = [self::DRAFT, self::SCHEDULED, self::LIVE, self::ENDED, self::ARCHIVED];

    public const SCHEDULE_FIXED = 'fixed';
    public const SCHEDULE_EVERGREEN = 'evergreen';
    public const SCHEDULE_BOTH = 'both';
    public const SCHEDULE_MODES = [self::SCHEDULE_FIXED, self::SCHEDULE_EVERGREEN, self::SCHEDULE_BOTH];

    public const SLIDE_EDITORIAL = 'slide';
    public const SLIDE_VIDEO = 'tutorial_video';
    public const SLIDE_POLL = 'poll';
    public const SLIDE_CTA = 'cta';
    public const SLIDE_KINDS = [self::SLIDE_EDITORIAL, self::SLIDE_VIDEO, self::SLIDE_POLL, self::SLIDE_CTA];

    public const MODE_LIVE_DEMO = 'live_demo';
    public const DEMO_MODES = [self::MODE_LIVE_DEMO];

    public const AGENT_SALES = 'sales';
    public const AGENT_ONBOARDING = 'onboarding';
    public const AGENT_WEBINAR = 'webinar';
    public const AGENT_MODES = [self::AGENT_SALES, self::AGENT_ONBOARDING, self::AGENT_WEBINAR];

    public const STAGE_LIVE_APP = 'live_app';
    public const STAGE_PDF_DECK = 'pdf_deck';
    public const STAGE_HYBRID = 'hybrid';
    public const STAGE_TYPES = [self::STAGE_LIVE_APP, self::STAGE_PDF_DECK, self::STAGE_HYBRID];

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_WORKSPACE = 'workspace';
    public const VISIBILITY_BOTH = 'both';
    public const VISIBILITIES = [self::VISIBILITY_PUBLIC, self::VISIBILITY_WORKSPACE, self::VISIBILITY_BOTH];

    public const SLIDE_THEMES = ['editorial_light', 'executive_dark', 'brand_gradient', 'split_contrast', 'bento_soft', 'minimal_paper'];
    public const SLIDE_LAYOUTS = ['hero', 'split_media', 'kpi_grid', 'cards_grid', 'full_media', 'comparison', 'freeform'];
    public const SLIDE_BLOCK_TYPES = ['heading', 'text', 'bullets', 'metrics', 'library_video', 'image', 'quote', 'poll', 'cta'];

    /** @var list<string> */
    public const DEFAULT_FORBIDDEN_ACTIONS = [
        'Ne jamais supprimer de données, d’utilisateurs ou de projets existants',
        'Ne pas modifier la facturation, les moyens de paiement ou les paramètres de sécurité',
        'Ne pas soumettre de formulaires irréversibles ou envoyer d’e-mails externes',
    ];

    /** @var list<string> */
    public const DEFAULT_ONBOARDING_FORBIDDEN_ACTIONS = [
        'Ne jamais saisir de mot de passe, d’e-mail personnel, de téléphone ou de coordonnées bancaires',
        'Ne jamais supprimer de données, annuler un abonnement ou valider un paiement à la place de l’utilisateur',
        'Toujours passer la main à l’utilisateur sur les étapes marquées "Utilisateur"',
    ];

    public const SLIDES_MAX = 40;
    public const TITLE_MAX = 160;
    public const SUBTITLE_MAX = 260;
    public const DEFAULT_AGENT_NAME = 'Aria';
    public const DEFAULT_ONBOARDING_AGENT_NAME = 'Alex';
    public const DEFAULT_WEBINAR_AGENT_NAME = 'Clara';
    public const DEFAULT_LANGUAGE = 'fr';
    public const DEFAULT_HOT_THRESHOLD = 70;
    public const LANGUAGES = ['fr', 'en', 'es', 'de', 'it', 'pt', 'nl', 'ar', 'ja', 'zh'];
    /** @var list<array{id:string,key:string,label:string,required:bool}> */
    public const DEFAULT_QUALIFICATION_QUESTIONS = [
        ['id' => 'team_size', 'key' => 'team_size', 'label' => 'Quelle est la taille de votre équipe ?', 'required' => true],
        ['id' => 'use_case', 'key' => 'use_case', 'label' => 'Quel problème principal cherchez-vous à résoudre ?', 'required' => true],
        ['id' => 'budget', 'key' => 'budget', 'label' => 'Avez-vous déjà un budget ou un outil actuel à remplacer ?', 'required' => false],
        ['id' => 'timeline', 'key' => 'timeline', 'label' => 'Dans quel délai souhaitez-vous lancer ce projet ?', 'required' => true],
    ];
    /** @var list<array{id:string,key:string,label:string,required:bool}> */
    public const DEFAULT_ONBOARDING_QUESTIONS = [
        ['id' => 'role_goal', 'key' => 'role_goal', 'label' => 'Quel est votre rôle et votre objectif principal avec cet outil ?', 'required' => true],
        ['id' => 'priority_workflow', 'key' => 'priority_workflow', 'label' => 'Quelle action souhaitez-vous maîtriser en priorité aujourd’hui ?', 'required' => true],
        ['id' => 'confidence_check', 'key' => 'confidence_check', 'label' => 'Vous sentez-vous autonome sur les étapes parcourues ou souhaitez-vous revoir un point ?', 'required' => false],
    ];
    /** OpenAI GPT-Live WebRTC & signed video URL ceiling (60 min). */
    public const DURATION_MIN = 5;
    public const DURATION_MAX = 60;
    public const DURATION_PRESETS = [10, 15, 20, 30, 45, 60];

    public function __construct(
        private Connection $db,
        private CanonicalPublicUrl $urls,
        private SecurityAuditTrail $audit,
        #[Inject('option.webinar.default_voice')]
        private ?string $platformVoice = null,
        #[Inject('option.webinar.default_duration_min')]
        private ?int $platformDurationMin = null,
        #[Inject('option.webinar.default_timezone')]
        private ?string $platformTimezone = null,
    ) {
    }

    /**
     * Lists all webinars of a workspace, newest updated first.
     *
     * @return list<array<string,mixed>>
     */
    public function list(WorkspaceEntity $workspace): array
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            "SELECT w.*,
                    (SELECT COUNT(*) FROM webinar_slide s WHERE s.webinar_id = w.id) AS slides_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run') AS registrations_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.attended_at IS NOT NULL) AS attendees_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.qualification_score IS NOT NULL AND r.qualification_score >= w.hot_score_threshold) AS hot_leads_count,
                    (SELECT ROUND(AVG(r.qualification_score), 0) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.qualification_score IS NOT NULL) AS avg_score
             FROM webinar w
             WHERE w.workspace_id = ?
             ORDER BY w.updated_at DESC",
            [$wsBytes],
            [ParameterType::BINARY],
        );

        return array_map(fn(array $row): array => $this->summaryView($row), $rows);
    }

    /**
     * Full studio detail of one webinar (metadata + ordered slides + funnel summary).
     *
     * @return array<string,mixed>|null
     */
    public function find(WorkspaceEntity $workspace, string $id): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            "SELECT w.*,
                    (SELECT COUNT(*) FROM webinar_slide s WHERE s.webinar_id = w.id) AS slides_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run') AS registrations_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.attended_at IS NOT NULL) AS attendees_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.cta_clicked_at IS NOT NULL) AS cta_clicks_count,
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.qualification_score IS NOT NULL AND r.qualification_score >= w.hot_score_threshold) AS hot_leads_count,
                    (SELECT ROUND(AVG(r.qualification_score), 0) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.qualification_score IS NOT NULL) AS avg_score
             FROM webinar w
             WHERE w.workspace_id = ? AND w.id = ?",
            [$workspace->getId()->getValue()->getBytes(), Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            return null;
        }

        return $this->detailView($row);
    }

    /**
     * Creates a new webinar (and optional initial Run-of-Show slides).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(WorkspaceEntity $workspace, UserEntity $actor, array $input): array
    {
        $defaults = $workspace->getWebinarDefaults();
        $fallbackDuration = $defaults['duration_min'] ?? $this->platformDurationMin ?? 30;
        $fallbackTimezone = $defaults['timezone'] ?? $this->platformTimezone ?? 'Europe/Paris';
        $fallbackVoice = $defaults['voice'] ?? $this->platformVoice ?? LiveSessions::DEFAULT_VOICE;

        $title = self::requireTitle($input['title'] ?? null);
        $subtitle = self::optionalText($input['subtitle'] ?? null, self::SUBTITLE_MAX);
        $description = self::optionalText($input['description'] ?? null, 8000);
        $agentMode = self::cleanAgentMode($input['agent_mode'] ?? self::AGENT_SALES);
        $defaultStage = $agentMode === self::AGENT_WEBINAR ? self::STAGE_PDF_DECK : self::STAGE_LIVE_APP;
        $stageType = self::cleanStageType($input['stage_type'] ?? $defaultStage);
        $defaultVisibility = $agentMode === self::AGENT_ONBOARDING ? self::VISIBILITY_WORKSPACE : self::VISIBILITY_PUBLIC;
        $visibility = self::cleanVisibility($input['visibility'] ?? $defaultVisibility);
        $defaultSchedule = $agentMode === self::AGENT_WEBINAR ? self::SCHEDULE_FIXED : self::SCHEDULE_EVERGREEN;
        $scheduleMode = self::scheduleMode($input['schedule_mode'] ?? $defaultSchedule);
        $startsAt = self::parseSqlDate($input['starts_at'] ?? null);
        $durationMin = self::durationMin($input['duration_min'] ?? $fallbackDuration);
        $timezone = self::timezone($input['timezone'] ?? $fallbackTimezone);
        $maxSeats = self::maxSeats($input['max_seats'] ?? null);
        $voice = self::voice($input['voice'] ?? $fallbackVoice);
        $instructions = self::optionalText(
            array_key_exists('presenter_instructions', $input) ? $input['presenter_instructions'] : $defaults['presenter_instructions'],
            6000,
        );
        $defaultCta = ($agentMode !== self::AGENT_ONBOARDING && ($defaults['cta_label'] || $defaults['cta_url']))
            ? ['label' => $defaults['cta_label'] ?? '', 'url' => $defaults['cta_url'] ?? '']
            : null;
        $cta = self::cleanCta(array_key_exists('cta', $input) ? $input['cta'] : $defaultCta);
        $mcpPolicy = self::cleanMcpPolicy($input['mcp_policy'] ?? null);
        $courseIdBytes = $this->resolveWorkspaceCourseId($workspace, $input['course_id'] ?? null);
        $defaultAgentName = match ($agentMode) {
            self::AGENT_ONBOARDING => self::DEFAULT_ONBOARDING_AGENT_NAME,
            self::AGENT_WEBINAR => self::DEFAULT_WEBINAR_AGENT_NAME,
            default => self::DEFAULT_AGENT_NAME,
        };
        $agentName = self::cleanAgentName($input['agent_name'] ?? $defaultAgentName);
        $language = self::cleanLanguage($input['language'] ?? self::DEFAULT_LANGUAGE);
        $productUrl = self::cleanProductUrl($input['product_url'] ?? null);
        $liveDemoConfig = self::cleanLiveDemoConfig($input['live_demo_config'] ?? null, $productUrl, null, $agentMode);
        if ($productUrl === null && !empty($liveDemoConfig['target_url'])) {
            $productUrl = (string) $liveDemoConfig['target_url'];
        }
        $demoMode = self::MODE_LIVE_DEMO;
        $livePolls = self::cleanLivePolls($input['live_polls'] ?? null);
        $demoPlan = self::optionalText($input['demo_plan'] ?? null, 8000);
        $defaultQuestions = $agentMode === self::AGENT_ONBOARDING
            ? self::DEFAULT_ONBOARDING_QUESTIONS
            : ($agentMode === self::AGENT_WEBINAR ? [] : self::DEFAULT_QUALIFICATION_QUESTIONS);
        $qualificationQuestions = array_key_exists('qualification_questions', $input)
            ? self::cleanQualificationQuestions($input['qualification_questions'])
            : $defaultQuestions;
        $smartLinks = self::cleanSmartLinks($input['smart_links'] ?? null);
        $hotThreshold = self::cleanHotThreshold($input['hot_score_threshold'] ?? self::DEFAULT_HOT_THRESHOLD);
        $kbFolderIdBytes = $this->resolveWorkspaceKbFolderId($workspace, $input['kb_folder_id'] ?? null);
        $kbItemIds = array_key_exists('kb_item_ids', $input)
            ? $this->resolveWorkspaceKbItemIds($workspace, $input['kb_item_ids'])
            : null;
        $deckKbItemIdBytes = $this->resolveWorkspaceKbItemId($workspace, $input['deck_kb_item_id'] ?? null);
        $webinarConfig = WebinarSchedule::cleanConfig($input['webinar_config'] ?? null);
        $embedConfig = self::cleanEmbedConfig($input['embed_config'] ?? null);

        $id = Uuid::uuid7();
        $slug = $this->uniqueSlug(is_string($input['slug'] ?? null) && trim($input['slug']) !== '' ? $input['slug'] : $title);
        $now = self::nowSql();

        $this->db->insert('webinar', [
            'id' => $id->getBytes(),
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'created_by' => $actor->getId()->getValue()->getBytes(),
            'slug' => $slug,
            'title' => $title,
            'subtitle' => $subtitle,
            'description' => $description,
            'status' => self::DRAFT,
            'schedule_mode' => $scheduleMode,
            'starts_at' => $startsAt,
            'duration_min' => $durationMin,
            'timezone' => $timezone,
            'max_seats' => $maxSeats,
            'voice' => $voice,
            'agent_name' => $agentName,
            'language' => $language,
            'demo_mode' => $demoMode,
            'agent_mode' => $agentMode,
            'stage_type' => $stageType,
            'visibility' => $visibility,
            'product_url' => $productUrl,
            'live_demo_config_json' => json_encode($liveDemoConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'webinar_config_json' => json_encode($webinarConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'live_polls_json' => json_encode($livePolls, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'demo_plan' => $demoPlan,
            'qualification_questions_json' => json_encode($qualificationQuestions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'smart_links_json' => json_encode($smartLinks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'hot_score_threshold' => $hotThreshold,
            'kb_folder_id' => $kbFolderIdBytes,
            'kb_item_ids_json' => $kbItemIds === null ? null : json_encode($kbItemIds, JSON_THROW_ON_ERROR),
            'deck_kb_item_id' => $deckKbItemIdBytes,
            'embed_config_json' => $embedConfig === [] ? null : json_encode($embedConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'presenter_instructions' => $instructions,
            'cta_json' => $cta === null ? null : json_encode($cta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'mcp_policy_json' => json_encode($mcpPolicy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'replay_json' => null,
            'course_id' => $courseIdBytes,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'created_by' => ParameterType::BINARY,
            'course_id' => ParameterType::BINARY,
            'kb_folder_id' => ParameterType::BINARY,
            'deck_kb_item_id' => ParameterType::BINARY,
        ]);

        if (isset($input['slides']) && is_array($input['slides']) && $input['slides'] !== []) {
            $this->writeSlides($workspace, $id->getBytes(), $input['slides']);
        }

        $this->audit->recordBestEffort(
            'learning.webinar.created',
            'success',
            'user',
            (string) $actor->getId(),
            'webinar',
            $id->toString(),
            (string) $workspace->getId(),
            ['slug' => $slug, 'schedule_mode' => $scheduleMode],
        );

        return $this->find($workspace, $id->toString()) ?? throw new InvalidArgumentException('Webinaire introuvable.');
    }

    /**
     * Updates metadata, schedule, CTA, MCP policy or status of a webinar.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>|null
     */
    public function update(WorkspaceEntity $workspace, UserEntity $actor, string $id, array $changes): ?array
    {
        $current = $this->find($workspace, $id);
        if ($current === null) {
            return null;
        }

        $updates = [];
        $types = ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY];

        if (array_key_exists('title', $changes)) {
            $updates['title'] = self::requireTitle($changes['title']);
        }
        if (array_key_exists('subtitle', $changes)) {
            $updates['subtitle'] = self::optionalText($changes['subtitle'], self::SUBTITLE_MAX);
        }
        if (array_key_exists('description', $changes)) {
            $updates['description'] = self::optionalText($changes['description'], 8000);
        }
        if (array_key_exists('slug', $changes) && is_string($changes['slug']) && trim($changes['slug']) !== '') {
            $candidate = self::slugify($changes['slug']);
            if ($candidate !== $current['slug']) {
                $updates['slug'] = $this->uniqueSlug($candidate, $id);
            }
        }
        if (array_key_exists('schedule_mode', $changes)) {
            $updates['schedule_mode'] = self::scheduleMode($changes['schedule_mode']);
        }
        if (array_key_exists('starts_at', $changes)) {
            $updates['starts_at'] = self::parseSqlDate($changes['starts_at']);
        }
        if (array_key_exists('duration_min', $changes)) {
            $updates['duration_min'] = self::durationMin($changes['duration_min']);
        }
        if (array_key_exists('timezone', $changes)) {
            $updates['timezone'] = self::timezone($changes['timezone']);
        }
        if (array_key_exists('max_seats', $changes)) {
            $updates['max_seats'] = self::maxSeats($changes['max_seats']);
        }
        if (array_key_exists('voice', $changes)) {
            $updates['voice'] = self::voice($changes['voice']);
        }
        if (array_key_exists('agent_name', $changes)) {
            $updates['agent_name'] = self::cleanAgentName($changes['agent_name']);
        }
        if (array_key_exists('language', $changes)) {
            $updates['language'] = self::cleanLanguage($changes['language']);
        }
        if (array_key_exists('demo_mode', $changes)) {
            $updates['demo_mode'] = self::MODE_LIVE_DEMO;
        }
        if (array_key_exists('agent_mode', $changes)) {
            $updates['agent_mode'] = self::cleanAgentMode($changes['agent_mode']);
        }
        if (array_key_exists('stage_type', $changes)) {
            $updates['stage_type'] = self::cleanStageType($changes['stage_type']);
        }
        if (array_key_exists('visibility', $changes)) {
            $updates['visibility'] = self::cleanVisibility($changes['visibility']);
        }
        // the public list of the site (/webinaires) is the platform's: only the super-admin puts a webinar in it
        if (array_key_exists('listed', $changes) && $actor->getRole() === Role::ADMIN) {
            $updates['listed'] = (bool) $changes['listed'] ? 1 : 0;
        }
        if (array_key_exists('product_url', $changes)) {
            $updates['product_url'] = self::cleanProductUrl($changes['product_url']);
        }
        if (array_key_exists('live_demo_config', $changes) || array_key_exists('product_url', $changes)) {
            $rawRowCfg = $this->db->fetchOne(
                'SELECT live_demo_config_json FROM webinar WHERE id = ? AND workspace_id = ?',
                [Uuid::fromString($id)->getBytes(), $workspace->getId()->getValue()->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $existingRawCfg = is_string($rawRowCfg) ? json_decode($rawRowCfg, true) : null;
            $fallbackUrl = array_key_exists('product_url', $updates) ? $updates['product_url'] : ($current['product_url'] ?? null);
            $incomingCfg = array_key_exists('live_demo_config', $changes)
                ? $changes['live_demo_config']
                : (is_array($existingRawCfg) ? $existingRawCfg : []);
            $effectiveAgentMode = (string) ($updates['agent_mode'] ?? $current['agent_mode'] ?? self::AGENT_SALES);
            $cleanedCfg = self::cleanLiveDemoConfig(
                $incomingCfg,
                is_string($fallbackUrl) ? $fallbackUrl : null,
                is_array($existingRawCfg) ? $existingRawCfg : null,
                $effectiveAgentMode,
            );
            $updates['live_demo_config_json'] = json_encode($cleanedCfg, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!array_key_exists('product_url', $updates) && !empty($cleanedCfg['target_url'])) {
                $updates['product_url'] = (string) $cleanedCfg['target_url'];
            }
        }
        if (array_key_exists('live_polls', $changes)) {
            $lp = self::cleanLivePolls($changes['live_polls']);
            $updates['live_polls_json'] = json_encode($lp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('demo_plan', $changes)) {
            $updates['demo_plan'] = self::optionalText($changes['demo_plan'], 8000);
        }
        if (array_key_exists('qualification_questions', $changes)) {
            $qq = self::cleanQualificationQuestions($changes['qualification_questions']);
            $updates['qualification_questions_json'] = json_encode($qq, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('smart_links', $changes)) {
            $sl = self::cleanSmartLinks($changes['smart_links']);
            $updates['smart_links_json'] = json_encode($sl, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('hot_score_threshold', $changes)) {
            $updates['hot_score_threshold'] = self::cleanHotThreshold($changes['hot_score_threshold']);
        }
        if (array_key_exists('kb_folder_id', $changes)) {
            $updates['kb_folder_id'] = $this->resolveWorkspaceKbFolderId($workspace, $changes['kb_folder_id']);
            $types['kb_folder_id'] = ParameterType::BINARY;
        }
        if (array_key_exists('kb_item_ids', $changes)) {
            $kbItemIds = $this->resolveWorkspaceKbItemIds($workspace, $changes['kb_item_ids']);
            $updates['kb_item_ids_json'] = $kbItemIds === null ? null : json_encode($kbItemIds, JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('deck_kb_item_id', $changes)) {
            $updates['deck_kb_item_id'] = $this->resolveWorkspaceKbItemId($workspace, $changes['deck_kb_item_id']);
            $types['deck_kb_item_id'] = ParameterType::BINARY;
        }
        if (array_key_exists('webinar_config', $changes)) {
            // What is not sent stays: a change of the questions time alone would lose the slides.
            $wc = WebinarSchedule::cleanConfig((is_array($changes['webinar_config']) ? $changes['webinar_config'] : []) + ($current['webinar_config'] ?? []));
            $updates['webinar_config_json'] = json_encode($wc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('embed_config', $changes)) {
            $ec = self::cleanEmbedConfig($changes['embed_config']);
            $updates['embed_config_json'] = $ec === [] ? null : json_encode($ec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('presenter_instructions', $changes)) {
            $updates['presenter_instructions'] = self::optionalText($changes['presenter_instructions'], 6000);
        }
        if (array_key_exists('cta', $changes)) {
            $cta = self::cleanCta($changes['cta']);
            $updates['cta_json'] = $cta === null ? null : json_encode($cta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('mcp_policy', $changes)) {
            $policy = self::cleanMcpPolicy($changes['mcp_policy']);
            $updates['mcp_policy_json'] = json_encode($policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('course_id', $changes)) {
            $updates['course_id'] = $this->resolveWorkspaceCourseId($workspace, $changes['course_id']);
            $types['course_id'] = ParameterType::BINARY;
        }
        if (array_key_exists('status', $changes)) {
            $status = is_string($changes['status']) ? strtolower(trim($changes['status'])) : '';
            if (!in_array($status, self::STATUSES, true)) {
                throw new InvalidArgumentException('Statut invalide (draft, scheduled, live, ended ou archived).');
            }
            $effectiveDemoPlan = array_key_exists('demo_plan', $updates) ? $updates['demo_plan'] : ($current['demo_plan'] ?? null);
            $effectiveProductUrl = array_key_exists('product_url', $updates) ? $updates['product_url'] : ($current['product_url'] ?? null);
            $effectiveDeckId = array_key_exists('deck_kb_item_id', $updates) ? $updates['deck_kb_item_id'] : ($current['deck_kb_item_id'] ?? null);
            $effectiveWebinarCfg = array_key_exists('webinar_config_json', $updates)
                ? WebinarSchedule::cleanConfig($updates['webinar_config_json'])
                : WebinarSchedule::cleanConfig($current['webinar_config'] ?? null);
            $hasContent = count($current['slides']) > 0
                || count($effectiveWebinarCfg['deck_pages']) > 0
                || (is_string($effectiveDemoPlan) && trim($effectiveDemoPlan) !== '')
                || (is_string($effectiveProductUrl) && trim($effectiveProductUrl) !== '')
                || ($effectiveDeckId !== null && $effectiveDeckId !== '');
            if (in_array($status, [self::SCHEDULED, self::LIVE], true) && !$hasContent) {
                throw new InvalidArgumentException('Configurez l’URL de votre application, un document PDF ou un plan avant d’activer cet agent.');
            }
            $effectiveMode = $updates['schedule_mode'] ?? $current['schedule_mode'];
            $effectiveStart = array_key_exists('starts_at', $updates) ? $updates['starts_at'] : ($current['starts_at'] ? gmdate('Y-m-d H:i:s', (int) $current['starts_at']) : null);
            $isWeeklyRecurring = $effectiveWebinarCfg['recurrence']['type'] === 'weekly'
                && $effectiveWebinarCfg['recurrence']['days'] !== [];
            if ($status === self::SCHEDULED && $effectiveMode === self::SCHEDULE_FIXED && $effectiveStart === null && !$isWeeklyRecurring) {
                throw new InvalidArgumentException('Définissez une date de début ou une récurrence hebdomadaire pour un webinaire programmé, ou passez en mode Evergreen.');
            }
            $updates['status'] = $status;
        }

        if ($updates !== []) {
            $updates['updated_at'] = self::nowSql();
            $this->db->update(
                'webinar',
                $updates,
                ['id' => Uuid::fromString($id)->getBytes(), 'workspace_id' => $workspace->getId()->getValue()->getBytes()],
                $types,
            );
            $this->audit->recordBestEffort(
                'learning.webinar.updated',
                'success',
                'user',
                (string) $actor->getId(),
                'webinar',
                $id,
                (string) $workspace->getId(),
                ['fields' => substr(implode(',', array_keys($updates)), 0, 256)],
            );
            // Automatically build & index the chaptered replay when transitioning to `ended` for the first time.
            if (($updates['status'] ?? null) === self::ENDED && !$current['has_replay']) {
                return $this->publishReplay($workspace, $actor, $id);
            }
        }

        return $this->find($workspace, $id);
    }

    /**
     * Replaces the entire ordered Run-of-Show slide deck atomically.
     *
     * @param array<mixed> $slides
     * @return array<string,mixed>|null
     */
    public function replaceSlides(WorkspaceEntity $workspace, UserEntity $actor, string $id, array $slides): ?array
    {
        if ($this->find($workspace, $id) === null) {
            return null;
        }
        $webinarBytes = Uuid::fromString($id)->getBytes();
        $this->writeSlides($workspace, $webinarBytes, $slides);
        $this->db->update(
            'webinar',
            ['updated_at' => self::nowSql()],
            ['id' => $webinarBytes, 'workspace_id' => $workspace->getId()->getValue()->getBytes()],
            ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY],
        );

        $this->audit->recordBestEffort(
            'learning.webinar.slides_updated',
            'success',
            'user',
            (string) $actor->getId(),
            'webinar',
            $id,
            (string) $workspace->getId(),
            ['slides_count' => count($slides)],
        );

        return $this->find($workspace, $id);
    }

    /** Duplicates a webinar and all its slides as a fresh draft with a new slug. */
    /** @return array<string,mixed>|null */
    public function duplicate(WorkspaceEntity $workspace, UserEntity $actor, string $id): ?array
    {
        $source = $this->find($workspace, $id);
        if ($source === null) {
            return null;
        }

        return $this->create($workspace, $actor, [
            'title' => mb_substr($source['title'] . ' (copie)', 0, self::TITLE_MAX),
            'subtitle' => $source['subtitle'],
            'description' => $source['description'],
            'schedule_mode' => $source['schedule_mode'],
            'starts_at' => null,
            'duration_min' => $source['duration_min'],
            'timezone' => $source['timezone'],
            'max_seats' => $source['max_seats'],
            'voice' => $source['voice'],
            'agent_name' => $source['agent_name'],
            'language' => $source['language'],
            'demo_mode' => self::MODE_LIVE_DEMO,
            'agent_mode' => $source['agent_mode'] ?? self::AGENT_SALES,
            'stage_type' => $source['stage_type'] ?? self::STAGE_LIVE_APP,
            'visibility' => $source['visibility'] ?? self::VISIBILITY_PUBLIC,
            'deck_kb_item_id' => $source['deck_kb_item_id'] ?? null,
            'webinar_config' => $source['webinar_config'] ?? null,
            'product_url' => $source['product_url'],
            'live_demo_config' => $source['live_demo_config'] ?? null,
            'live_polls' => $source['live_polls'] ?? [],
            'demo_plan' => $source['demo_plan'],
            'qualification_questions' => $source['qualification_questions'],
            'smart_links' => $source['smart_links'],
            'hot_score_threshold' => $source['hot_score_threshold'],
            'kb_folder_id' => $source['kb_folder_id'],
            'kb_item_ids' => $source['kb_item_ids'] ?? null,
            'embed_config' => $source['embed_config'],
            'presenter_instructions' => $source['presenter_instructions'],
            'cta' => $source['cta'],
            'mcp_policy' => $source['mcp_policy'],
            'slides' => array_map(static fn(array $s): array => [
                'kind' => $s['kind'],
                'title' => $s['title'],
                'content' => $s['content'],
                'speaker_notes' => $s['speaker_notes'],
                'media_asset_id' => $s['media_asset_id'],
                'duration_sec' => $s['duration_sec'],
            ], $source['slides']),
        ]);
    }

    public function delete(WorkspaceEntity $workspace, UserEntity $actor, string $id): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $deleted = $this->db->executeStatement(
            'DELETE FROM webinar WHERE id = ? AND workspace_id = ?',
            [Uuid::fromString($id)->getBytes(), $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($deleted > 0) {
            $this->db->executeStatement(
                'UPDATE lesson SET webinar_id = NULL WHERE workspace_id = ? AND webinar_id = ?',
                [$wsBytes, strtolower($id)],
                [ParameterType::BINARY, ParameterType::STRING],
            );
            $this->audit->recordBestEffort(
                'learning.webinar.deleted',
                'success',
                'user',
                (string) $actor->getId(),
                'webinar',
                $id,
                (string) $workspace->getId(),
            );
        }

        return $deleted > 0;
    }

    /**
     * Permanently deletes a single registrant/lead/test session of a live agent,
     * along with its transcript turns, funnel events, browser sessions and questions.
     */
    public function deleteRegistration(WorkspaceEntity $workspace, string $webinarId, string $registrationId): bool
    {
        if (!Uuid::isValid($webinarId) || !Uuid::isValid($registrationId)) {
            return false;
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $wBytes = Uuid::fromString($webinarId)->getBytes();
        $rBytes = Uuid::fromString($registrationId)->getBytes();

        $exists = $this->db->fetchOne(
            'SELECT 1 FROM webinar_registration WHERE id = ? AND webinar_id = ? AND workspace_id = ?',
            [$rBytes, $wBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($exists === false) {
            return false;
        }

        $this->db->executeStatement('DELETE FROM webinar_turn WHERE registration_id = ? AND webinar_id = ?', [$rBytes, $wBytes], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM webinar_funnel_event WHERE registration_id = ? AND webinar_id = ?', [$rBytes, $wBytes], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM webinar_browser_session WHERE registration_id = ? AND webinar_id = ?', [$rBytes, $wBytes], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM webinar_question WHERE registration_id = ? AND webinar_id = ?', [$rBytes, $wBytes], [ParameterType::BINARY, ParameterType::BINARY]);
        $deleted = $this->db->executeStatement(
            'DELETE FROM webinar_registration WHERE id = ? AND webinar_id = ? AND workspace_id = ?',
            [$rBytes, $wBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );

        return $deleted > 0;
    }

    /**
     * Compiles and publishes the structured chaptered replay + Q&A synthesis + poll tallies
     * of a webinar, marks it `ended` (if not archived) and invalidates Qdrant indexing for
     * every course referencing this webinar (Lot 10, PR 4).
     *
     * @return array<string,mixed>|null
     */
    public function publishReplay(WorkspaceEntity $workspace, UserEntity $actor, string $id): ?array
    {
        $detail = $this->find($workspace, $id);
        if ($detail === null) {
            return null;
        }

        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $widBytes = Uuid::fromString($id)->getBytes();

        $chapters = array_map(static function (array $slide): array {
            $content = is_array($slide['content'] ?? null) ? $slide['content'] : [];

            return [
                'position' => (int) $slide['position'],
                'kind' => (string) $slide['kind'],
                'title' => (string) $slide['title'],
                'duration_sec' => (int) $slide['duration_sec'],
                'heading' => is_string($content['heading'] ?? null) ? $content['heading'] : '',
                'bullets' => is_array($content['bullets'] ?? null) ? array_values($content['bullets']) : [],
                'highlight' => is_string($content['highlight'] ?? null) ? $content['highlight'] : '',
                'question' => is_string($content['question'] ?? null) ? $content['question'] : '',
                'options' => is_array($content['options'] ?? null) ? array_values($content['options']) : [],
                'media_asset_id' => $slide['media_asset_id'] ?? null,
            ];
        }, $detail['slides']);

        $turnRows = $this->db->fetchAllAssociative(
            "SELECT kind, author_name, slide_position, content, created_at
             FROM webinar_live_turn
             WHERE webinar_id = ? AND workspace_id = ? AND is_dry_run = 0 AND kind IN ('participant_q', 'presenter_a')
             ORDER BY created_at ASC, id ASC
             LIMIT 300",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $qa = [];
        $pendingQuestion = null;
        foreach ($turnRows as $turn) {
            $kind = (string) $turn['kind'];
            $text = trim((string) $turn['content']);
            if ($text === '') {
                continue;
            }
            if ($kind === 'participant_q') {
                if ($pendingQuestion !== null) {
                    $qa[] = $pendingQuestion;
                }
                $pendingQuestion = [
                    'question' => mb_substr($text, 0, 1200),
                    'answer' => '',
                    'speaker_name' => is_string($turn['author_name']) ? $turn['author_name'] : 'Participant',
                    'slide_index' => (int) ($turn['slide_position'] ?? 0),
                    'asked_at' => self::ts($turn['created_at']),
                ];
            } elseif ($kind === 'presenter_a' && $pendingQuestion !== null) {
                $pendingQuestion['answer'] = mb_substr($text, 0, 2400);
                $qa[] = $pendingQuestion;
                $pendingQuestion = null;
            }
        }
        if ($pendingQuestion !== null) {
            $qa[] = $pendingQuestion;
        }
        $qa = array_slice($qa, 0, 100);

        $polls = $this->pollSummary($widBytes, $wsBytes);
        $summary = trim((string) ($detail['subtitle'] ?: $detail['description'] ?: $detail['title']));
        $replay = [
            'generated_at' => time(),
            'summary' => mb_substr($summary, 0, 1200),
            'chapters' => $chapters,
            'qa' => $qa,
            'polls' => $polls,
        ];

        $nextStatus = $detail['status'] === self::ARCHIVED ? self::ARCHIVED : self::ENDED;
        $now = self::nowSql();
        $this->db->update(
            'webinar',
            [
                'status' => $nextStatus,
                'replay_json' => json_encode($replay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
            ],
            ['id' => $widBytes, 'workspace_id' => $wsBytes],
            ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY],
        );

        // Invalidate Qdrant indexing on every course referencing this webinar so its replay is indexed.
        $linkedCourses = $this->db->fetchFirstColumn(
            'SELECT DISTINCT cs.course_id
             FROM lesson l
             JOIN course_section cs ON cs.id = l.course_section_id
             WHERE l.workspace_id = ? AND l.webinar_id = ?',
            [$wsBytes, strtolower($id)],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        foreach ($linkedCourses as $courseBytes) {
            $this->db->executeStatement(
                'UPDATE course SET updated_at = ? WHERE id = ? AND workspace_id = ?',
                [$now, $courseBytes, $wsBytes],
                [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
            );
            $this->db->executeStatement(
                'DELETE FROM knowledge_course WHERE course_id = ? AND workspace_id = ?',
                [$courseBytes, $wsBytes],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
        }

        $this->audit->recordBestEffort(
            'learning.webinar.replay_published',
            'success',
            'user',
            (string) $actor->getId(),
            'webinar',
            $id,
            (string) $workspace->getId(),
            ['chapters' => count($chapters), 'qa' => count($qa), 'linked_courses' => count($linkedCourses)],
        );

        return $this->find($workspace, $id);
    }

    /**
     * Full funnel analytics & registrant ledger for one company webinar (Lot 10, PR 4).
     *
     * @return array<string,mixed>|null
     */
    public function analytics(WorkspaceEntity $workspace, string $id): ?array
    {
        $detail = $this->find($workspace, $id);
        if ($detail === null) {
            return null;
        }

        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $widBytes = Uuid::fromString($id)->getBytes();

        $rows = $this->db->fetchAllAssociative(
            "SELECT id, email, first_name, last_name, company_name, source, registered_at, attended_at, left_at, last_seen_at,
                    watch_seconds, max_slide_seen, stayed_for_qa, cta_clicked_at,
                    qualification_score, qualification_tier, qualification_answers_json, completed_steps_json, ai_summary_json, shared_links_json, recording_url
             FROM webinar_registration
             WHERE webinar_id = ? AND workspace_id = ? AND source <> 'dry_run'
             ORDER BY registered_at DESC
             LIMIT 500",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        // Group non-dry-run live conversation turns per registration so Lead Detail Cards display transcripts.
        $turnRows = $this->db->fetchAllAssociative(
            "SELECT registration_id, kind, author_name, content, created_at
             FROM webinar_live_turn
             WHERE webinar_id = ? AND workspace_id = ? AND is_dry_run = 0 AND registration_id IS NOT NULL
               AND kind IN ('participant_q', 'presenter_a', 'qualification', 'link_shared')
             ORDER BY created_at ASC, id ASC
             LIMIT 2000",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $turnsByReg = [];
        foreach ($turnRows as $tr) {
            $rid = Uuid::fromBytes($tr['registration_id'])->toString();
            $turnsByReg[$rid][] = [
                'kind' => (string) $tr['kind'],
                'author_name' => is_string($tr['author_name']) ? $tr['author_name'] : null,
                'content' => (string) $tr['content'],
                'created_at' => self::ts($tr['created_at']),
            ];
        }

        $hotThreshold = (int) ($detail['hot_score_threshold'] ?? self::DEFAULT_HOT_THRESHOLD);
        $registrations = count($rows);
        $attendees = 0;
        $stayedForQaCount = 0;
        $engagedDemos = 0;
        $ctaClicks = 0;
        $linksSharedLeads = 0;
        $linksOpenedLeads = 0;
        $durationSum = 0;
        $durationSamples = 0;
        $hotCount = 0;
        $warmCount = 0;
        $coldCount = 0;
        $unscoredCount = 0;
        $scoreSum = 0;
        $scoreCount = 0;
        $registrants = [];
        $objectionCounts = [];
        $questionSamples = [];
        $deckPages = is_array($detail['webinar_config']['deck_pages'] ?? null)
            ? array_values($detail['webinar_config']['deck_pages'])
            : [];
        $deckPageCount = count($deckPages);
        $expectedWatchSec = max(60, (int) ($detail['duration_min'] ?? 15) * 60);
        if ($deckPageCount > 0) {
            $sumDeck = 0;
            foreach ($deckPages as $dp) {
                $sumDeck += max(10, (int) ($dp['duration_sec'] ?? 35));
            }
            $expectedWatchSec = $sumDeck;
        }
        $slideViewCounts = [];
        foreach ($deckPages as $dp) {
            $slideViewCounts[(int) ($dp['page'] ?? 1)] = 0;
        }
        $guideSteps = is_array($detail['live_demo_config']['guide_steps'] ?? null)
            ? array_values($detail['live_demo_config']['guide_steps'])
            : [];
        $stepCompletedCounts = [];
        foreach ($guideSteps as $gs) {
            if (is_array($gs) && !empty($gs['id'])) {
                $stepCompletedCounts[(string) $gs['id']] = 0;
            }
        }

        foreach ($rows as $r) {
            $rid = Uuid::fromBytes($r['id'])->toString();
            $attendedAt = self::ts($r['attended_at']);
            $leftAt = self::ts($r['left_at']);
            $ctaAt = self::ts($r['cta_clicked_at']);
            $durFromBounds = ($attendedAt !== null && $leftAt !== null && $leftAt > $attendedAt) ? ($leftAt - $attendedAt) : 0;
            $watchSec = max(0, (int) ($r['watch_seconds'] ?? 0));
            $dur = max($durFromBounds, $watchSec);
            $maxSlideSeen = (int) ($r['max_slide_seen'] ?? 0);
            $stayedQa = !empty($r['stayed_for_qa']);
            if ($attendedAt !== null && $maxSlideSeen === 0 && $deckPageCount > 0) {
                $maxSlideSeen = 1;
            }
            if ($stayedQa) {
                $stayedForQaCount++;
            }
            foreach (array_keys($slideViewCounts) as $pNum) {
                if ($maxSlideSeen >= $pNum) {
                    $slideViewCounts[$pNum]++;
                }
            }
            $watchPct = $attendedAt !== null
                ? ($deckPageCount > 0
                    ? min(100, (int) round(($maxSlideSeen / $deckPageCount) * 100))
                    : min(100, (int) round(($watchSec / $expectedWatchSec) * 100)))
                : 0;
            $regTurns = $turnsByReg[$rid] ?? [];
            $dialogTurns = count(array_filter($regTurns, static fn(array $t): bool => in_array($t['kind'], ['participant_q', 'presenter_a'], true)));
            foreach ($regTurns as $rt) {
                if ($rt['kind'] === 'participant_q') {
                    $qNorm = trim((string) $rt['content']);
                    if (mb_strlen($qNorm) >= 8 && count($questionSamples) < 40) {
                        $questionSamples[] = mb_substr($qNorm, 0, 180);
                    }
                }
            }

            if ($attendedAt !== null) {
                $attendees++;
                if ($dur >= 120 || $dialogTurns >= 2) {
                    $engagedDemos++;
                }
                if ($dur > 0) {
                    $durationSum += $dur;
                    $durationSamples++;
                }
            }
            if ($ctaAt !== null) {
                $ctaClicks++;
            }

            $qAnswers = is_string($r['qualification_answers_json'] ?? null)
                ? json_decode($r['qualification_answers_json'], true)
                : [];
            $completedSteps = is_string($r['completed_steps_json'] ?? null)
                ? json_decode($r['completed_steps_json'], true)
                : [];
            $completedSteps = is_array($completedSteps) ? array_values($completedSteps) : [];
            $doneStepIds = [];
            foreach ($completedSteps as $cs) {
                if (is_array($cs) && !empty($cs['step_id']) && (($cs['status'] ?? 'completed') === 'completed')) {
                    $doneStepIds[(string) $cs['step_id']] = true;
                }
            }
            foreach (array_keys($doneStepIds) as $sid) {
                if (array_key_exists($sid, $stepCompletedCounts)) {
                    $stepCompletedCounts[$sid]++;
                }
            }
            $aiSummary = is_string($r['ai_summary_json'] ?? null)
                ? json_decode($r['ai_summary_json'], true)
                : null;
            if (is_array($aiSummary) && is_array($aiSummary['objections'] ?? null)) {
                foreach ($aiSummary['objections'] as $obj) {
                    if (is_string($obj) && trim($obj) !== '') {
                        $cleanObj = mb_substr(trim($obj), 0, 140);
                        $keyObj = mb_strtolower($cleanObj);
                        if (!isset($objectionCounts[$keyObj])) {
                            $objectionCounts[$keyObj] = ['label' => $cleanObj, 'count' => 0];
                        }
                        $objectionCounts[$keyObj]['count']++;
                    }
                }
            }
            $sharedLinks = is_string($r['shared_links_json'] ?? null)
                ? json_decode($r['shared_links_json'], true)
                : [];
            $sharedLinks = is_array($sharedLinks) ? array_values($sharedLinks) : [];

            $hasShared = $sharedLinks !== [];
            $hasOpened = $ctaAt !== null;
            foreach ($sharedLinks as $sl) {
                if (is_array($sl) && !empty($sl['opened_at'])) {
                    $hasOpened = true;
                }
            }
            if ($hasShared) {
                $linksSharedLeads++;
            }
            if ($hasOpened) {
                $linksOpenedLeads++;
            }

            $score = $r['qualification_score'] === null ? null : (int) $r['qualification_score'];
            $tier = is_string($r['qualification_tier'] ?? null) && $r['qualification_tier'] !== ''
                ? (string) $r['qualification_tier']
                : ($score !== null ? self::tierForScore($score, $hotThreshold) : null);

            if ($score === null) {
                $unscoredCount++;
            } else {
                $scoreSum += $score;
                $scoreCount++;
                if ($score >= $hotThreshold) {
                    $hotCount++;
                } elseif ($score >= 50) {
                    $warmCount++;
                } else {
                    $coldCount++;
                }
            }

            $registrants[] = [
                'id' => $rid,
                'email' => (string) $r['email'],
                'first_name' => (string) $r['first_name'],
                'last_name' => (string) $r['last_name'],
                'company_name' => is_string($r['company_name']) ? $r['company_name'] : null,
                'source' => (string) $r['source'],
                'registered_at' => self::ts($r['registered_at']),
                'attended_at' => $attendedAt,
                'left_at' => $leftAt,
                'duration_sec' => $dur,
                'watch_seconds' => $watchSec,
                'watch_pct' => $watchPct,
                'max_slide_seen' => $maxSlideSeen,
                'stayed_for_qa' => $stayedQa,
                'cta_clicked_at' => $ctaAt,
                'qualification_score' => $score,
                'qualification_tier' => $tier,
                'qualification_answers' => is_array($qAnswers) ? $qAnswers : [],
                'completed_steps' => $completedSteps,
                'ai_summary' => is_array($aiSummary) ? $aiSummary : null,
                'shared_links' => $sharedLinks,
                'recording_url' => is_string($r['recording_url'] ?? null) ? $r['recording_url'] : null,
                'turns' => $regTurns,
            ];
        }

        $questionsCount = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM webinar_live_turn WHERE webinar_id = ? AND workspace_id = ? AND is_dry_run = 0 AND kind = 'participant_q'",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $funnelRows = $this->db->fetchAllAssociative(
            'SELECT event_type, COUNT(DISTINCT visitor_hash) AS uniq_visitors, COUNT(*) AS total_events
             FROM webinar_funnel_event
             WHERE webinar_id = ? AND workspace_id = ?
             GROUP BY event_type',
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $eventMap = [];
        foreach ($funnelRows as $fr) {
            $eventMap[(string) $fr['event_type']] = [
                'uniq' => (int) $fr['uniq_visitors'],
                'total' => (int) $fr['total_events'],
            ];
        }

        $formStarted = max($registrations, $eventMap['form_started']['uniq'] ?? 0);
        $pageVisits = max($formStarted, $eventMap['page_visit']['uniq'] ?? 0);
        $linksShared = max($linksSharedLeads, $eventMap['link_shared']['uniq'] ?? 0);
        $linksOpened = max($linksOpenedLeads, $eventMap['link_opened']['uniq'] ?? 0);

        $showUpRate = $registrations > 0 ? round(($attendees / $registrations) * 100, 1) : 0.0;
        $visitToDemoRate = $pageVisits > 0 ? round(($attendees / $pageVisits) * 100, 1) : 0.0;
        $ctaDenominator = $attendees > 0 ? $attendees : $registrations;
        $ctaRate = $ctaDenominator > 0 ? round(($ctaClicks / $ctaDenominator) * 100, 1) : 0.0;
        $avgDurationMin = $durationSamples > 0 ? round(($durationSum / $durationSamples) / 60, 1) : 0.0;
        $avgScore = $scoreCount > 0 ? (int) round($scoreSum / $scoreCount) : null;

        usort($objectionCounts, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        $topObjections = array_map(
            static fn(array $item): array => [
                'label' => $item['label'],
                'count' => $item['count'],
                'pct' => $attendees > 0 ? (int) round(($item['count'] / $attendees) * 100) : 0,
            ],
            array_slice(array_values($objectionCounts), 0, 6),
        );

        $stepDropoff = [];
        $prevStepCount = $attendees;
        foreach ($guideSteps as $idx => $gs) {
            if (!is_array($gs)) {
                continue;
            }
            $sid = (string) ($gs['id'] ?? ('step_' . ($idx + 1)));
            $completed = $stepCompletedCounts[$sid] ?? 0;
            $completionPct = $attendees > 0 ? (int) round(($completed / $attendees) * 100) : 0;
            $dropFromPrev = $prevStepCount > 0 ? max(0, (int) round((($prevStepCount - $completed) / $prevStepCount) * 100)) : 0;
            $stepDropoff[] = [
                'id' => $sid,
                'position' => $idx + 1,
                'title' => (string) ($gs['title'] ?? ('Étape ' . ($idx + 1))),
                'actor' => ($gs['actor'] ?? 'agent') === 'user' ? 'user' : 'agent',
                'completed_count' => $completed,
                'completion_rate' => $completionPct,
                'dropoff_rate' => $dropFromPrev,
            ];
            $prevStepCount = $completed;
        }

        $activationRate = $attendees > 0 ? round(($hotCount / $attendees) * 100, 1) : 0.0;
        $qaRetentionRate = $attendees > 0 ? round(($stayedForQaCount / $attendees) * 100, 1) : 0.0;

        $slideRetention = [];
        $prevViewers = $attendees;
        foreach ($deckPages as $dp) {
            $pNum = (int) ($dp['page'] ?? 1);
            $viewers = $slideViewCounts[$pNum] ?? 0;
            $pct = $attendees > 0 ? (int) round(($viewers / $attendees) * 100) : 0;
            $drop = $prevViewers > 0 ? max(0, (int) round((($prevViewers - $viewers) / $prevViewers) * 100)) : 0;
            $slideRetention[] = [
                'page' => $pNum,
                'title' => (string) ($dp['title'] ?? "Slide {$pNum}"),
                'viewers' => $viewers,
                'pct' => $pct,
                'dropoff_pct' => $drop,
            ];
            $prevViewers = $viewers;
        }

        $qaRows = $this->db->fetchAllAssociative(
            "SELECT id, author_name, question, status, upvotes, answer_text, answered_at, created_at
             FROM webinar_question
             WHERE webinar_id = ? AND workspace_id = ? AND is_dry_run = 0 AND status IN ('pending', 'answering', 'answered')
             ORDER BY upvotes DESC, created_at ASC
             LIMIT 50",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $webinarQuestions = array_map(static fn(array $qr): array => [
            'id' => Uuid::fromBytes($qr['id'])->toString(),
            'author_name' => (string) $qr['author_name'],
            'question' => (string) $qr['question'],
            'status' => (string) $qr['status'],
            'upvotes' => (int) $qr['upvotes'],
            'answer_text' => is_string($qr['answer_text'] ?? null) ? $qr['answer_text'] : null,
            'answered_at' => self::ts($qr['answered_at'] ?? null),
            'created_at' => self::ts($qr['created_at']),
        ], $qaRows);
        $totalQuestions = max($questionsCount, count($webinarQuestions));

        return [
            'webinar_id' => $detail['id'],
            'agent_mode' => $detail['agent_mode'] ?? self::AGENT_SALES,
            'status' => $detail['status'],
            'has_replay' => $detail['has_replay'],
            'metrics' => [
                'registrations' => $registrations,
                'attendees' => $attendees,
                'show_up_rate' => $showUpRate,
                'visit_to_demo_rate' => $visitToDemoRate,
                'stayed_for_qa' => $stayedForQaCount,
                'qa_retention_rate' => $qaRetentionRate,
                'cta_clicks' => $ctaClicks,
                'cta_rate' => $ctaRate,
                'avg_duration_min' => $avgDurationMin,
                'questions_count' => $totalQuestions,
                'hot_leads' => $hotCount,
                'activated_count' => $hotCount,
                'activation_rate' => $activationRate,
                'engaged_demos' => $engagedDemos,
                'links_opened' => $linksOpened,
                'avg_score' => $avgScore,
            ],
            'funnel' => [
                'page_visits' => $pageVisits,
                'form_started' => $formStarted,
                'leads_captured' => $registrations,
                'demos' => $attendees,
                'stayed_for_qa' => $stayedForQaCount,
                'engaged_demos' => $engagedDemos,
                'links_shared' => $linksShared,
                'links_opened' => $linksOpened,
            ],
            'score_mix' => [
                'hot' => $hotCount,
                'warm' => $warmCount,
                'cold' => $coldCount,
                'unscored' => $unscoredCount,
                'scored' => $scoreCount,
                'avg_score' => $avgScore,
                'hot_threshold' => $hotThreshold,
            ],
            'top_objections' => $topObjections,
            'top_questions' => array_slice(array_values(array_unique($questionSamples)), 0, 8),
            'step_dropoff' => $stepDropoff,
            'slide_retention' => $slideRetention,
            'webinar_questions' => $webinarQuestions,
            'polls' => $this->pollSummary($widBytes, $wsBytes),
            'registrants' => $registrants,
        ];
    }

    /**
     * Generates a formula-safe UTF-8 CSV export of non-dry-run registrants for a workspace webinar.
     */
    public function exportRegistrantsCsv(WorkspaceEntity $workspace, string $id): ?string
    {
        $report = $this->analytics($workspace, $id);
        if ($report === null) {
            return null;
        }

        $fh = fopen('php://temp', 'wb+');
        if ($fh === false) {
            return null;
        }
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['Email', 'Prénom', 'Nom', 'Entreprise', 'Source', 'Inscrit le', 'Présent le', 'Durée (min)', 'Clic CTA', 'Score (/100)', 'Niveau', 'Résumé IA', 'Qualification'], ',', '"', '');
        foreach ($report['registrants'] as $r) {
            $summaryText = is_array($r['ai_summary'] ?? null) ? (string) ($r['ai_summary']['overview'] ?? '') : '';
            $qParts = [];
            if (is_array($r['qualification_answers'] ?? null)) {
                foreach ($r['qualification_answers'] as $k => $v) {
                    if (is_scalar($v) && trim((string) $v) !== '') {
                        $qParts[] = "{$k}: " . trim((string) $v);
                    }
                }
            }
            fputcsv($fh, [
                self::csvSafe((string) $r['email']),
                self::csvSafe((string) $r['first_name']),
                self::csvSafe((string) $r['last_name']),
                self::csvSafe((string) ($r['company_name'] ?? '')),
                self::csvSafe((string) $r['source']),
                $r['registered_at'] ? gmdate('Y-m-d H:i:s', (int) $r['registered_at']) : '',
                $r['attended_at'] ? gmdate('Y-m-d H:i:s', (int) $r['attended_at']) : '',
                $r['duration_sec'] > 0 ? (string) round(((int) $r['duration_sec']) / 60, 1) : '0',
                $r['cta_clicked_at'] ? gmdate('Y-m-d H:i:s', (int) $r['cta_clicked_at']) : '',
                $r['qualification_score'] !== null ? (string) $r['qualification_score'] : '',
                self::csvSafe((string) ($r['qualification_tier'] ?? '')),
                self::csvSafe($summaryText),
                self::csvSafe(implode(' | ', $qParts)),
            ], ',', '"', '');
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        return $csv;
    }

    /**
     * Learner-safe summary of a webinar embedded inside a course lesson (never exposes private `speaker_notes`).
     *
     * @return array<string,mixed>|null
     */
    public function lmsSummary(WorkspaceEntity $workspace, ?string $id, ?UserEntity $learner = null): ?array
    {
        if (!is_string($id) || !Uuid::isValid($id)) {
            return null;
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $widBytes = Uuid::fromString($id)->getBytes();
        $row = $this->db->fetchAssociative(
            'SELECT id, slug, title, subtitle, description, status, schedule_mode, starts_at, duration_min, timezone,
                    agent_name, agent_mode, stage_type, visibility, product_url, live_demo_config_json, cta_json, replay_json
             FROM webinar
             WHERE id = ? AND workspace_id = ?',
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            return null;
        }

        $slides = $this->db->fetchAllAssociative(
            'SELECT position, kind, title, content_json, duration_sec
             FROM webinar_slide
             WHERE webinar_id = ? AND workspace_id = ?
             ORDER BY position ASC',
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $cta = is_string($row['cta_json']) ? json_decode($row['cta_json'], true) : null;
        $replay = is_string($row['replay_json']) ? json_decode($row['replay_json'], true) : null;
        $rawLiveCfg = is_string($row['live_demo_config_json'] ?? null) ? json_decode($row['live_demo_config_json'], true) : [];
        $onboardingSteps = is_array($rawLiveCfg['guide_steps'] ?? null) ? array_values($rawLiveCfg['guide_steps']) : [];
        $agentMode = self::cleanAgentMode($row['agent_mode'] ?? self::AGENT_SALES);
        $autoComplete = array_key_exists('auto_complete_lesson', is_array($rawLiveCfg) ? $rawLiveCfg : [])
            ? (bool) $rawLiveCfg['auto_complete_lesson']
            : ($agentMode === self::AGENT_ONBOARDING);
        $slug = (string) $row['slug'];

        $registered = false;
        $attended = false;
        $score = null;
        $completedSteps = [];
        if ($learner !== null) {
            $reg = $this->db->fetchAssociative(
                "SELECT attended_at, qualification_score, completed_steps_json FROM webinar_registration WHERE webinar_id = ? AND workspace_id = ? AND (user_id = ? OR email = ?) AND source <> 'dry_run' LIMIT 1",
                [$widBytes, $wsBytes, $learner->getId()->getValue()->getBytes(), strtolower(trim($learner->getEmail()->value))],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
            );
            if ($reg !== false) {
                $registered = true;
                $attended = $reg['attended_at'] !== null;
                $score = $reg['qualification_score'] === null ? null : (int) $reg['qualification_score'];
                $decodedSteps = is_string($reg['completed_steps_json'] ?? null) ? json_decode($reg['completed_steps_json'], true) : [];
                $completedSteps = is_array($decodedSteps) ? array_values($decodedSteps) : [];
            }
        }

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'slug' => $slug,
            'public_path' => "/w/{$slug}",
            'title' => (string) $row['title'],
            'subtitle' => is_string($row['subtitle']) ? $row['subtitle'] : null,
            'description' => is_string($row['description']) ? $row['description'] : '',
            'status' => (string) $row['status'],
            'agent_name' => is_string($row['agent_name'] ?? null) && trim($row['agent_name']) !== ''
                ? trim($row['agent_name'])
                : ($agentMode === self::AGENT_ONBOARDING ? self::DEFAULT_ONBOARDING_AGENT_NAME : self::DEFAULT_AGENT_NAME),
            'agent_mode' => $agentMode,
            'stage_type' => self::cleanStageType($row['stage_type'] ?? self::STAGE_LIVE_APP),
            'visibility' => self::cleanVisibility($row['visibility'] ?? self::VISIBILITY_PUBLIC),
            'product_url' => is_string($row['product_url'] ?? null) ? $row['product_url'] : null,
            'onboarding_steps' => $onboardingSteps,
            'auto_complete_lesson' => $autoComplete,
            'schedule_mode' => (string) $row['schedule_mode'],
            'starts_at' => self::ts($row['starts_at']),
            'duration_min' => (int) $row['duration_min'],
            'timezone' => (string) $row['timezone'],
            'cta' => is_array($cta) ? $cta : null,
            'has_replay' => is_array($replay) && $replay !== [],
            'replay' => is_array($replay) ? $replay : null,
            'registered' => $registered,
            'attended' => $attended,
            'qualification_score' => $score,
            'completed_steps' => $completedSteps,
            'agenda' => array_map(static function (array $s): array {
                $content = is_array($decoded = is_string($s['content_json']) ? json_decode($s['content_json'], true) : []) ? $decoded : [];

                return [
                    'position' => (int) $s['position'],
                    'kind' => (string) $s['kind'],
                    'title' => (string) $s['title'],
                    'duration_sec' => (int) $s['duration_sec'],
                    'heading' => is_string($content['heading'] ?? null) ? $content['heading'] : '',
                    'bullets' => is_array($content['bullets'] ?? null) ? array_values($content['bullets']) : [],
                ];
            }, $slides),
        ];
    }

    /**
     * Active internal onboarding agents exposed directly in the employee E-learning Catalogue.
     *
     * @return list<array<string,mixed>>
     */
    /**
     * The public list of the site (/webinaires): the webinars the super-admin listed, public, scheduled or active, the
     * next session first; those on demand come last. A webinar with only a date leaves the list once it is over.
     *
     * @return list<array{slug:string,path:string,title:string,subtitle:?string,status:string,schedule_mode:string,next_starts_at:?int,duration_min:int,agent_name:string}>
     */
    public function listedPublic(): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT slug, title, subtitle, status, schedule_mode, starts_at, duration_min, timezone, agent_name, webinar_config_json
             FROM webinar
             WHERE listed = 1 AND visibility IN ('public', 'both') AND status IN ('scheduled', 'live')",
        );
        $now = time();
        $items = [];
        foreach ($rows as $row) {
            $mode = (string) $row['schedule_mode'];
            $next = $mode === self::SCHEDULE_EVERGREEN ? null : WebinarSchedule::effectiveStartsAt($row);
            if ($next !== null && $next + (int) $row['duration_min'] * 60 < $now) {
                $next = null;
            }
            // without a session to come, only a webinar also open on demand stays in the list
            if ($next === null && $mode === self::SCHEDULE_FIXED) {
                continue;
            }
            $items[] = [
                'slug' => (string) $row['slug'],
                'path' => '/w/' . $row['slug'],
                'title' => (string) $row['title'],
                'subtitle' => is_string($row['subtitle']) && $row['subtitle'] !== '' ? $row['subtitle'] : null,
                'status' => (string) $row['status'],
                'schedule_mode' => $mode,
                'next_starts_at' => $next,
                'duration_min' => (int) $row['duration_min'],
                'agent_name' => is_string($row['agent_name']) && trim($row['agent_name']) !== '' ? trim($row['agent_name']) : self::DEFAULT_AGENT_NAME,
            ];
        }
        usort($items, static fn (array $a, array $b): int => [$a['next_starts_at'] === null, $a['next_starts_at']] <=> [$b['next_starts_at'] === null, $b['next_starts_at']]);

        return $items;
    }

    /**
     * Granular internal sharing rules stored in `live_demo_config.share_rules`.
     *
     * @param list<array<string,mixed>> $rules
     * @return array<string,mixed>|null
     */
    public function updateAccess(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $id,
        array $rules,
        ?string $visibility = null,
        ?bool $showInCatalogue = null,
    ): ?array {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $idBytes = Uuid::fromString($id)->getBytes();
        $row = $this->db->fetchAssociative(
            'SELECT id, agent_mode, visibility, live_demo_config_json FROM webinar WHERE id = ? AND workspace_id = ?',
            [$idBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            return null;
        }

        $agentMode = self::cleanAgentMode($row['agent_mode'] ?? self::AGENT_SALES);
        $currentVis = self::cleanVisibility($row['visibility'] ?? self::VISIBILITY_PUBLIC);
        $rawCfg = is_string($row['live_demo_config_json'] ?? null) ? json_decode($row['live_demo_config_json'], true) : [];
        $cfg = is_array($rawCfg) ? $rawCfg : [];
        $cleanRules = self::cleanShareRules($rules);

        $cfg['share_rules'] = $cleanRules;
        if ($showInCatalogue !== null) {
            $cfg['show_in_catalogue'] = $showInCatalogue;
        } elseif ($cleanRules !== []) {
            $cfg['show_in_catalogue'] = true;
        }

        $nextVis = $visibility !== null ? self::cleanVisibility($visibility) : $currentVis;
        if ($visibility === null && $cleanRules !== [] && $nextVis === self::VISIBILITY_PUBLIC) {
            $nextVis = self::VISIBILITY_BOTH;
        }

        $this->db->update(
            'webinar',
            [
                'visibility' => $nextVis,
                'live_demo_config_json' => json_encode($cfg, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => self::nowSql(),
            ],
            ['id' => $idBytes, 'workspace_id' => $wsBytes],
            ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY],
        );

        return $this->find($workspace, $id);
    }

    /**
     * Checks whether a workspace member is allowed to launch an internally shared Live Agent directly.
     */
    public function canMemberLaunch(
        WorkspaceEntity $workspace,
        string $webinarId,
        UserEntity $learner,
        string $workspaceRole = 'learner',
    ): bool {
        if (!Uuid::isValid($webinarId)) {
            return false;
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $widBytes = Uuid::fromString($webinarId)->getBytes();
        $row = $this->db->fetchAssociative(
            "SELECT id, agent_mode, status, visibility, live_demo_config_json
             FROM webinar
             WHERE id = ? AND workspace_id = ? AND status IN ('scheduled', 'live')",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            return false;
        }
        if (in_array($workspaceRole, ['owner', 'admin', 'creator'], true)) {
            return true;
        }
        $rawCfg = is_string($row['live_demo_config_json'] ?? null) ? json_decode($row['live_demo_config_json'], true) : [];
        $cfg = is_array($rawCfg) ? $rawCfg : [];
        $agentMode = self::cleanAgentMode($row['agent_mode'] ?? self::AGENT_SALES);
        $visibility = self::cleanVisibility($row['visibility'] ?? self::VISIBILITY_PUBLIC);

        return $this->memberMatchesShareRules($workspace, $learner, $agentMode, $visibility, $cfg, $workspaceRole);
    }

    /**
     * Evaluates whether a workspace member can see & launch a Live Agent internally.
     *
     * @param array<string,mixed> $cfg
     */
    private function memberMatchesShareRules(
        WorkspaceEntity $workspace,
        UserEntity $learner,
        string $agentMode,
        string $visibility,
        array $cfg,
        string $workspaceRole = 'learner',
    ): bool {
        if (!in_array($visibility, [self::VISIBILITY_WORKSPACE, self::VISIBILITY_BOTH], true)) {
            return false;
        }
        if (array_key_exists('show_in_catalogue', $cfg) && !$cfg['show_in_catalogue']) {
            return false;
        }

        $rules = self::cleanShareRules($cfg['share_rules'] ?? []);
        if ($rules === []) {
            // Backwards compatibility: onboarding agents with internal visibility and no explicit
            // restrictions stay visible to the entire organization.
            return $agentMode === self::AGENT_ONBOARDING;
        }

        // Creators/admins previewing the Learner Catalogue see every internally shared agent.
        if (in_array($workspaceRole, ['owner', 'admin', 'creator'], true)) {
            return true;
        }

        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $userBytes = $learner->getId()->getValue()->getBytes();
        $userIdStr = strtolower($learner->getId()->getValue()->toString());

        $userTeams = null;
        $userRoles = null;

        foreach ($rules as $rule) {
            $type = $rule['grantee_type'];
            $gid = $rule['grantee_id'];
            if ($type === 'workspace') {
                return true;
            }
            if ($type === 'user' && is_string($gid) && strtolower($gid) === $userIdStr) {
                return true;
            }
            if ($type === 'team' && is_string($gid)) {
                if ($userTeams === null) {
                    $bins = $this->db->fetchFirstColumn(
                        'SELECT team_id FROM team_membership WHERE workspace_id = ? AND user_id = ?',
                        [$wsBytes, $userBytes],
                        [ParameterType::BINARY, ParameterType::BINARY],
                    );
                    $userTeams = array_map(
                        static fn(mixed $b): string => is_string($b) && strlen($b) === 16 ? strtolower(Uuid::fromBytes($b)->toString()) : '',
                        $bins,
                    );
                }
                if (in_array(strtolower($gid), $userTeams, true)) {
                    return true;
                }
            }
            if ($type === 'role' && is_string($gid)) {
                if ($userRoles === null) {
                    $bins = $this->db->fetchFirstColumn(
                        'SELECT rm.role_id FROM org_role_member rm INNER JOIN org_role r ON r.id = rm.role_id WHERE r.workspace_id = ? AND rm.user_id = ?',
                        [$wsBytes, $userBytes],
                        [ParameterType::BINARY, ParameterType::BINARY],
                    );
                    $userRoles = array_map(
                        static fn(mixed $b): string => is_string($b) && strlen($b) === 16 ? strtolower(Uuid::fromBytes($b)->toString()) : '',
                        $bins,
                    );
                }
                if (in_array(strtolower($gid), $userRoles, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function catalogueOnboardingAgents(
        WorkspaceEntity $workspace,
        UserEntity $learner,
        string $workspaceRole = 'learner',
    ): array {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, slug, title, subtitle, description, status, agent_mode, duration_min, agent_name, language, product_url, visibility, live_demo_config_json, hot_score_threshold
             FROM webinar
             WHERE workspace_id = ?
               AND status IN ('scheduled', 'live')
               AND visibility IN ('workspace', 'both')
             ORDER BY updated_at DESC",
            [$wsBytes],
            [ParameterType::BINARY],
        );

        $learnerBytes = $learner->getId()->getValue()->getBytes();
        $learnerEmail = strtolower(trim($learner->getEmail()->value));
        $out = [];

        foreach ($rows as $row) {
            $rawCfg = is_string($row['live_demo_config_json'] ?? null) ? json_decode($row['live_demo_config_json'], true) : [];
            $cfg = is_array($rawCfg) ? $rawCfg : [];
            $agentMode = self::cleanAgentMode($row['agent_mode'] ?? self::AGENT_ONBOARDING);
            $visibility = self::cleanVisibility($row['visibility'] ?? self::VISIBILITY_WORKSPACE);
            if (!$this->memberMatchesShareRules($workspace, $learner, $agentMode, $visibility, $cfg, $workspaceRole)) {
                continue;
            }
            $rules = self::cleanShareRules($cfg['share_rules'] ?? []);
            $steps = is_array($cfg['guide_steps'] ?? null) ? array_values($cfg['guide_steps']) : [];
            $reg = $this->db->fetchAssociative(
                "SELECT attended_at, left_at, qualification_score, completed_steps_json
                 FROM webinar_registration
                 WHERE webinar_id = ? AND workspace_id = ? AND (user_id = ? OR email = ?) AND source <> 'dry_run'
                 ORDER BY registered_at DESC
                 LIMIT 1",
                [$row['id'], $wsBytes, $learnerBytes, $learnerEmail],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
            );
            $doneSteps = 0;
            $score = null;
            $attended = false;
            $completed = false;
            if ($reg !== false) {
                $attended = $reg['attended_at'] !== null;
                $score = $reg['qualification_score'] === null ? null : (int) $reg['qualification_score'];
                $decoded = is_string($reg['completed_steps_json'] ?? null) ? json_decode($reg['completed_steps_json'], true) : [];
                if (is_array($decoded)) {
                    foreach ($decoded as $st) {
                        if (is_array($st) && (($st['status'] ?? 'completed') === 'completed')) {
                            $doneSteps++;
                        }
                    }
                }
                $threshold = isset($row['hot_score_threshold']) ? (int) $row['hot_score_threshold'] : self::DEFAULT_HOT_THRESHOLD;
                $completed = $reg['left_at'] !== null && ($score === null || $score >= $threshold || (count($steps) > 0 && $doneSteps >= count($steps)));
            }

            $defaultName = $agentMode === self::AGENT_ONBOARDING
                ? self::DEFAULT_ONBOARDING_AGENT_NAME
                : ($agentMode === self::AGENT_WEBINAR ? self::DEFAULT_WEBINAR_AGENT_NAME : self::DEFAULT_AGENT_NAME);

            $out[] = [
                'id' => Uuid::fromBytes($row['id'])->toString(),
                'slug' => (string) $row['slug'],
                'title' => (string) $row['title'],
                'subtitle' => is_string($row['subtitle']) ? $row['subtitle'] : null,
                'description' => is_string($row['description']) ? $row['description'] : '',
                'agent_mode' => $agentMode,
                'agent_name' => is_string($row['agent_name'] ?? null) && trim($row['agent_name']) !== '' ? trim($row['agent_name']) : $defaultName,
                'language' => is_string($row['language'] ?? null) ? (string) $row['language'] : self::DEFAULT_LANGUAGE,
                'duration_min' => (int) $row['duration_min'],
                'product_url' => is_string($row['product_url'] ?? null) ? $row['product_url'] : null,
                'steps_count' => count($steps),
                'steps_done' => min(count($steps), $doneSteps),
                'attended' => $attended,
                'completed' => $completed,
                'score' => $score,
                'share_scope' => $rules === [] || array_filter($rules, static fn(array $r): bool => $r['grantee_type'] === 'workspace') !== []
                    ? 'organization'
                    : 'targeted',
            ];
        }

        return $out;
    }

    /**
     * Public learner-visible knowledge chunks extracted from a webinar's agenda and replay Q&A
     * for Qdrant indexing (`KnowledgeSources`). Never exposes private `speaker_notes`.
     *
     * @return list<array{kind:string,subtitle:string,body:string}>
     */
    public function knowledgeChunks(WorkspaceEntity $workspace, string $id): array
    {
        $summary = $this->lmsSummary($workspace, $id);
        if ($summary === null) {
            return [];
        }

        $chunks = [];
        $introParts = array_filter([
            $summary['title'],
            (string) ($summary['subtitle'] ?? ''),
            (string) ($summary['description'] ?? ''),
        ], static fn(string $p): bool => trim($p) !== '');
        if ($introParts !== []) {
            $chunks[] = ['kind' => 'webinar', 'subtitle' => 'Présentation', 'body' => implode("\n", $introParts)];
        }

        $chapters = is_array($summary['replay']['chapters'] ?? null) && $summary['replay']['chapters'] !== []
            ? $summary['replay']['chapters']
            : $summary['agenda'];
        foreach ($chapters as $ch) {
            $lines = array_filter([
                (string) ($ch['title'] ?? ''),
                (string) ($ch['heading'] ?? ''),
                implode("\n", array_map('strval', is_array($ch['bullets'] ?? null) ? $ch['bullets'] : [])),
                (string) ($ch['highlight'] ?? ''),
                (string) ($ch['question'] ?? ''),
            ], static fn(string $p): bool => trim($p) !== '');
            if ($lines !== []) {
                $chunks[] = [
                    'kind' => 'webinar',
                    'subtitle' => (string) ($ch['title'] ?? 'Chapitre'),
                    'body' => implode("\n", $lines),
                ];
            }
        }

        if (is_array($summary['replay']['qa'] ?? null)) {
            foreach ($summary['replay']['qa'] as $item) {
                $q = trim((string) ($item['question'] ?? ''));
                $a = trim((string) ($item['answer'] ?? ''));
                if ($q === '' && $a === '') {
                    continue;
                }
                $body = trim(($q !== '' ? "Question : {$q}\n" : '') . ($a !== '' ? "Réponse : {$a}" : ''));
                $chunks[] = [
                    'kind' => 'webinar_qa',
                    'subtitle' => 'Q&A',
                    'body' => $body,
                ];
            }
        }

        return $chunks;
    }

    /** @return list<array<string,mixed>> */
    private function pollSummary(string $webinarBytes, string $workspaceBytes): array
    {
        $slides = $this->db->fetchAllAssociative(
            "SELECT id, title, content_json FROM webinar_slide WHERE webinar_id = ? AND workspace_id = ? AND kind = 'poll' ORDER BY position ASC",
            [$webinarBytes, $workspaceBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $polls = [];
        foreach ($slides as $s) {
            $content = is_string($s['content_json']) ? json_decode($s['content_json'], true) : [];
            $options = is_array($content['options'] ?? null) ? array_values($content['options']) : [];
            $counts = [];
            $voteRows = $this->db->fetchAllAssociative(
                'SELECT option_index, COUNT(*) AS n FROM webinar_poll_vote WHERE webinar_id = ? AND slide_id = ? GROUP BY option_index',
                [$webinarBytes, $s['id']],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $total = 0;
            foreach ($voteRows as $vr) {
                $idx = (int) $vr['option_index'];
                $n = (int) $vr['n'];
                $counts[$idx] = $n;
                $total += $n;
            }
            $polls[] = [
                'slide_id' => Uuid::fromBytes($s['id'])->toString(),
                'title' => (string) $s['title'],
                'question' => is_string($content['question'] ?? null) ? $content['question'] : (string) $s['title'],
                'total_votes' => $total,
                'options' => array_map(static fn(int $i, mixed $label): array => [
                    'index' => $i,
                    'label' => (string) $label,
                    'votes' => $counts[$i] ?? 0,
                ], array_keys($options), $options),
            ];
        }

        return $polls;
    }

    /** Neutralizes spreadsheet formula injection in exported CSV cells. */
    private static function csvSafe(string $value): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /** @param array<mixed> $slides */
    private function writeSlides(WorkspaceEntity $workspace, string $webinarBytes, array $slides): void
    {
        if (count($slides) > self::SLIDES_MAX) {
            throw new InvalidArgumentException('Un webinaire peut contenir au plus ' . self::SLIDES_MAX . ' diapositives.');
        }

        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $cleaned = [];
        foreach (array_values($slides) as $pos => $raw) {
            if (!is_array($raw)) {
                throw new InvalidArgumentException('Chaque diapositive doit être un objet valide.');
            }
            $kind = is_string($raw['kind'] ?? null) ? strtolower(trim($raw['kind'])) : self::SLIDE_EDITORIAL;
            if (!in_array($kind, self::SLIDE_KINDS, true)) {
                throw new InvalidArgumentException('Type de scène invalide (slide, tutorial_video, poll ou cta).');
            }
            $title = self::requireTitle($raw['title'] ?? null, 'Chaque diapositive doit avoir un titre.');
            $content = is_array($raw['content'] ?? null) ? self::cleanSlideContent($kind, $raw['content']) : self::cleanSlideContent($kind, []);
            $notes = self::optionalText($raw['speaker_notes'] ?? null, 4000);
            $duration = isset($raw['duration_sec']) && is_numeric($raw['duration_sec'])
                ? max(15, min(3600, (int) $raw['duration_sec']))
                : 120;

            $mediaBytes = null;
            if (isset($raw['media_asset_id']) && is_string($raw['media_asset_id']) && trim($raw['media_asset_id']) !== '') {
                $mid = trim($raw['media_asset_id']);
                if (!Uuid::isValid($mid)) {
                    throw new InvalidArgumentException('Identifiant de vidéo de bibliothèque invalide.');
                }
                $found = (bool) $this->db->fetchOne(
                    'SELECT 1 FROM media_asset WHERE id = ? AND workspace_id = ?',
                    [Uuid::fromString($mid)->getBytes(), $wsBytes],
                    [ParameterType::BINARY, ParameterType::BINARY],
                );
                if (!$found) {
                    throw new InvalidArgumentException('La vidéo sélectionnée n’appartient pas à cette entreprise.');
                }
                $mediaBytes = Uuid::fromString($mid)->getBytes();
            }

            // Validate any embedded library_video blocks inside rich slides against workspace ownership.
            if (is_array($content['blocks'] ?? null)) {
                foreach ($content['blocks'] as $blk) {
                    if (!is_array($blk) || ($blk['type'] ?? '') !== 'library_video') {
                        continue;
                    }
                    $bMid = is_string($blk['media_asset_id'] ?? null) ? trim($blk['media_asset_id']) : '';
                    if ($bMid === '') {
                        continue;
                    }
                    if (!Uuid::isValid($bMid)) {
                        throw new InvalidArgumentException('Identifiant de vidéo de bibliothèque invalide dans la diapositive.');
                    }
                    $found = (bool) $this->db->fetchOne(
                        'SELECT 1 FROM media_asset WHERE id = ? AND workspace_id = ?',
                        [Uuid::fromString($bMid)->getBytes(), $wsBytes],
                        [ParameterType::BINARY, ParameterType::BINARY],
                    );
                    if (!$found) {
                        throw new InvalidArgumentException('La vidéo sélectionnée dans la diapositive n’appartient pas à cette entreprise.');
                    }
                    if ($mediaBytes === null) {
                        $mediaBytes = Uuid::fromString($bMid)->getBytes();
                    }
                }
            }

            $cleaned[] = [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $wsBytes,
                'webinar_id' => $webinarBytes,
                'position' => $pos,
                'kind' => $kind,
                'title' => $title,
                'content_json' => json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'speaker_notes' => $notes,
                'media_asset_id' => $mediaBytes,
                'duration_sec' => $duration,
                'created_at' => self::nowSql(),
            ];
        }

        $this->db->executeStatement(
            'DELETE FROM webinar_slide WHERE webinar_id = ? AND workspace_id = ?',
            [$webinarBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        foreach ($cleaned as $row) {
            $this->db->insert('webinar_slide', $row, [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'webinar_id' => ParameterType::BINARY,
                'media_asset_id' => ParameterType::BINARY,
            ]);
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function summaryView(array $row): array
    {
        $slug = (string) $row['slug'];
        $webinarCfg = WebinarSchedule::cleanConfig($row['webinar_config_json'] ?? null);
        $nextStartsAt = WebinarSchedule::effectiveStartsAt($row);
        $agentMode = self::cleanAgentMode($row['agent_mode'] ?? self::AGENT_SALES);
        $rawLiveCfg = is_string($row['live_demo_config_json'] ?? null)
            ? json_decode($row['live_demo_config_json'], true)
            : null;
        $liveCfg = is_array($rawLiveCfg) ? $rawLiveCfg : [];

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'slug' => $slug,
            'public_path' => "/w/{$slug}",
            'public_url' => $this->urls->forPath("/w/{$slug}"),
            'title' => (string) $row['title'],
            'subtitle' => is_string($row['subtitle']) ? $row['subtitle'] : null,
            'status' => (string) $row['status'],
            'schedule_mode' => (string) $row['schedule_mode'],
            'starts_at' => self::ts($row['starts_at']),
            'next_starts_at' => $nextStartsAt,
            'recurrence' => $webinarCfg['recurrence'],
            'deck_page_count' => count($webinarCfg['deck_pages']),
            'duration_min' => (int) $row['duration_min'],
            'timezone' => (string) $row['timezone'],
            'max_seats' => $row['max_seats'] === null ? null : (int) $row['max_seats'],
            'voice' => (string) $row['voice'],
            'agent_name' => is_string($row['agent_name'] ?? null) && trim($row['agent_name']) !== ''
                ? trim($row['agent_name'])
                : self::DEFAULT_AGENT_NAME,
            'language' => is_string($row['language'] ?? null) && trim($row['language']) !== ''
                ? trim($row['language'])
                : self::DEFAULT_LANGUAGE,
            'demo_mode' => self::MODE_LIVE_DEMO,
            'agent_mode' => $agentMode,
            'stage_type' => self::cleanStageType($row['stage_type'] ?? self::STAGE_LIVE_APP),
            'visibility' => self::cleanVisibility($row['visibility'] ?? self::VISIBILITY_PUBLIC),
            'listed' => (bool) ($row['listed'] ?? false),
            'live_demo_config' => self::publicLiveDemoConfig(
                $liveCfg,
                is_string($row['product_url'] ?? null) ? $row['product_url'] : null,
                $agentMode,
            ),
            'deck_kb_item_id' => is_string($row['deck_kb_item_id'] ?? null) ? Uuid::fromBytes($row['deck_kb_item_id'])->toString() : null,
            'product_url' => is_string($row['product_url'] ?? null) && trim($row['product_url']) !== ''
                ? trim($row['product_url'])
                : null,
            'hot_score_threshold' => isset($row['hot_score_threshold']) ? (int) $row['hot_score_threshold'] : self::DEFAULT_HOT_THRESHOLD,
            'slides_count' => (int) ($row['slides_count'] ?? 0),
            'registrations_count' => (int) ($row['registrations_count'] ?? 0),
            'attendees_count' => (int) ($row['attendees_count'] ?? 0),
            'hot_leads_count' => (int) ($row['hot_leads_count'] ?? 0),
            'avg_score' => isset($row['avg_score']) && $row['avg_score'] !== null ? (int) $row['avg_score'] : null,
            'has_replay' => is_string($row['replay_json']) && $row['replay_json'] !== '',
            'created_at' => self::ts($row['created_at']),
            'updated_at' => self::ts($row['updated_at']),
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function detailView(array $row): array
    {
        $slidesRows = $this->db->fetchAllAssociative(
            'SELECT s.id, s.position, s.kind, s.title, s.content_json, s.speaker_notes, s.media_asset_id, s.duration_sec,
                    m.duration_ms AS media_duration_ms, m.status AS media_status
             FROM webinar_slide s
             LEFT JOIN media_asset m ON m.id = s.media_asset_id
             WHERE s.webinar_id = ?
             ORDER BY s.position ASC',
            [$row['id']],
            [ParameterType::BINARY],
        );

        $slides = array_map(static function (array $s): array {
            $content = is_string($s['content_json']) ? json_decode($s['content_json'], true) : [];

            return [
                'id' => Uuid::fromBytes($s['id'])->toString(),
                'position' => (int) $s['position'],
                'kind' => (string) $s['kind'],
                'title' => (string) $s['title'],
                'content' => is_array($content) ? $content : [],
                'speaker_notes' => is_string($s['speaker_notes']) ? $s['speaker_notes'] : '',
                'media_asset_id' => is_string($s['media_asset_id']) ? Uuid::fromBytes($s['media_asset_id'])->toString() : null,
                'media_status' => is_string($s['media_status']) ? $s['media_status'] : null,
                'media_duration_ms' => $s['media_duration_ms'] === null ? null : (int) $s['media_duration_ms'],
                'duration_sec' => (int) $s['duration_sec'],
            ];
        }, $slidesRows);

        $cta = is_string($row['cta_json']) ? json_decode($row['cta_json'], true) : null;
        $mcp = is_string($row['mcp_policy_json']) ? json_decode($row['mcp_policy_json'], true) : null;
        $replay = is_string($row['replay_json']) ? json_decode($row['replay_json'], true) : null;

        $connRows = $this->db->fetchAllAssociative(
            "SELECT toolkit, status, meta_json FROM composio_connection WHERE workspace_id = ? AND status IN ('active', 'pending') ORDER BY updated_at DESC",
            [$row['workspace_id']],
            [ParameterType::BINARY],
        );
        $connectedToolkits = array_map(static function (array $c): array {
            $slug = (string) $c['toolkit'];
            $meta = is_string($c['meta_json'] ?? null) ? json_decode($c['meta_json'], true) : null;
            $name = is_array($meta) && is_string($meta['name'] ?? null) && trim($meta['name']) !== ''
                ? trim($meta['name'])
                : (ComposioConnector::TOOLKITS[$slug]['name'] ?? ucwords(str_replace(['_', '-'], ' ', $slug)));

            return [
                'toolkit' => $slug,
                'name' => $name,
                'status' => (string) $c['status'],
            ];
        }, $connRows);

        $qualificationQuestions = is_string($row['qualification_questions_json'] ?? null)
            ? json_decode($row['qualification_questions_json'], true)
            : null;
        $smartLinks = is_string($row['smart_links_json'] ?? null)
            ? json_decode($row['smart_links_json'], true)
            : null;
        $embedConfig = is_string($row['embed_config_json'] ?? null)
            ? json_decode($row['embed_config_json'], true)
            : null;
        $rawLiveDemoConfig = is_string($row['live_demo_config_json'] ?? null)
            ? json_decode($row['live_demo_config_json'], true)
            : null;
        $livePolls = is_string($row['live_polls_json'] ?? null)
            ? json_decode($row['live_polls_json'], true)
            : null;
        $kbItemIds = is_string($row['kb_item_ids_json'] ?? null)
            ? json_decode($row['kb_item_ids_json'], true)
            : null;

        $agentMode = self::cleanAgentMode($row['agent_mode'] ?? self::AGENT_SALES);
        $defaultQuestions = $agentMode === self::AGENT_ONBOARDING
            ? self::DEFAULT_ONBOARDING_QUESTIONS
            : ($agentMode === self::AGENT_WEBINAR ? [] : self::DEFAULT_QUALIFICATION_QUESTIONS);
        $webinarConfig = WebinarSchedule::cleanConfig($row['webinar_config_json'] ?? null);
        $deckInfo = null;
        if (is_string($row['deck_kb_item_id'] ?? null) && $row['deck_kb_item_id'] !== '') {
            $kbRow = $this->db->fetchAssociative(
                'SELECT id, title, original_name, mime_type, size_bytes FROM kb_item WHERE id = ? AND workspace_id = ?',
                [$row['deck_kb_item_id'], $row['workspace_id']],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($kbRow !== false) {
                $deckInfo = [
                    'id' => Uuid::fromBytes($kbRow['id'])->toString(),
                    'title' => (string) $kbRow['title'],
                    'original_name' => is_string($kbRow['original_name']) ? $kbRow['original_name'] : '',
                    'mime_type' => is_string($kbRow['mime_type']) ? $kbRow['mime_type'] : 'application/pdf',
                    'size_bytes' => (int) ($kbRow['size_bytes'] ?? 0),
                    'page_count' => count($webinarConfig['deck_pages']),
                ];
            }
        }

        return $this->summaryView($row) + [
            'description' => is_string($row['description']) ? $row['description'] : '',
            'demo_plan' => is_string($row['demo_plan'] ?? null) ? $row['demo_plan'] : '',
            'webinar_config' => $webinarConfig,
            'deck_info' => $deckInfo,
            'upcoming_occurrences' => WebinarSchedule::upcomingOccurrences($row, 4),
            'live_demo_config' => self::publicLiveDemoConfig(
                is_array($rawLiveDemoConfig) ? $rawLiveDemoConfig : null,
                is_string($row['product_url'] ?? null) ? $row['product_url'] : null,
                $agentMode,
            ),
            'live_polls' => is_array($livePolls) ? array_values($livePolls) : [],
            'qualification_questions' => is_array($qualificationQuestions) ? array_values($qualificationQuestions) : $defaultQuestions,
            'smart_links' => is_array($smartLinks) ? array_values($smartLinks) : [],
            'kb_folder_id' => is_string($row['kb_folder_id'] ?? null) ? Uuid::fromBytes($row['kb_folder_id'])->toString() : null,
            'kb_item_ids' => is_array($kbItemIds) ? array_values(array_filter($kbItemIds, 'is_string')) : null,
            'embed_config' => is_array($embedConfig) ? $embedConfig : [],
            'embed_script_url' => $this->urls->forPath('/embed/demo.js'),
            'presenter_instructions' => is_string($row['presenter_instructions']) ? $row['presenter_instructions'] : '',
            'cta' => is_array($cta) ? $cta : null,
            'mcp_policy' => is_array($mcp) ? $mcp : ['funnel_actions' => [], 'live_tools' => []],
            'connected_toolkits' => $connectedToolkits,
            'replay' => is_array($replay) ? $replay : null,
            'course_id' => is_string($row['course_id']) ? Uuid::fromBytes($row['course_id'])->toString() : null,
            'cta_clicks_count' => (int) ($row['cta_clicks_count'] ?? 0),
            'slides' => $slides,
        ];
    }

    private function resolveWorkspaceKbFolderId(WorkspaceEntity $workspace, mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === 'all') {
            return null;
        }
        if (!is_string($raw) || !Uuid::isValid(trim($raw))) {
            throw new InvalidArgumentException('Identifiant de dossier de base de connaissances invalide.');
        }
        $bytes = Uuid::fromString(trim($raw))->getBytes();
        $exists = (bool) $this->db->fetchOne(
            'SELECT 1 FROM kb_folder WHERE id = ? AND workspace_id = ?',
            [$bytes, $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$exists) {
            throw new InvalidArgumentException('Dossier introuvable dans la base de connaissances de cette entreprise.');
        }

        return $bytes;
    }

    /**
     * Validates an explicit list of `kb_item` UUIDs owned by the workspace (`null` = not restricted by item list).
     *
     * @return list<string>|null
     */
    private function resolveWorkspaceKbItemIds(WorkspaceEntity $workspace, mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw new InvalidArgumentException('La liste des sources de connaissances est invalide.');
        }

        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $cleanIds = [];
        $seen = [];
        foreach (array_slice($raw, 0, 100) as $id) {
            if (!is_string($id)) {
                continue;
            }
            $trimmed = strtolower(trim($id));
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }
            if (!Uuid::isValid($trimmed)) {
                throw new InvalidArgumentException('Identifiant de source de connaissances invalide.');
            }
            $exists = (bool) $this->db->fetchOne(
                'SELECT 1 FROM kb_item WHERE id = ? AND workspace_id = ?',
                [Uuid::fromString($trimmed)->getBytes(), $wsBytes],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if (!$exists) {
                throw new InvalidArgumentException('Une source sélectionnée n’appartient pas à la base de connaissances de cette entreprise.');
            }
            $seen[$trimmed] = true;
            $cleanIds[] = $trimmed;
        }

        return $cleanIds;
    }

    private function resolveWorkspaceKbItemId(WorkspaceEntity $workspace, mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) || !Uuid::isValid(trim($raw))) {
            throw new InvalidArgumentException('Identifiant de document de présentation invalide.');
        }
        $bytes = Uuid::fromString(trim($raw))->getBytes();
        $exists = (bool) $this->db->fetchOne(
            'SELECT 1 FROM kb_item WHERE id = ? AND workspace_id = ?',
            [$bytes, $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$exists) {
            throw new InvalidArgumentException('Document introuvable dans la base de connaissances de cette entreprise.');
        }

        return $bytes;
    }

    private function resolveWorkspaceCourseId(WorkspaceEntity $workspace, mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) || !Uuid::isValid(trim($raw))) {
            throw new InvalidArgumentException('Identifiant de formation invalide.');
        }
        $bytes = Uuid::fromString(trim($raw))->getBytes();
        $exists = (bool) $this->db->fetchOne(
            'SELECT 1 FROM course WHERE id = ? AND workspace_id = ?',
            [$bytes, $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$exists) {
            throw new InvalidArgumentException('Formation introuvable dans cette entreprise.');
        }

        return $bytes;
    }

    private function uniqueSlug(string $source, ?string $ignoreId = null): string
    {
        $base = self::slugify($source);
        $slug = $base;
        for ($i = 0; $i < 10; $i++) {
            $sql = 'SELECT id FROM webinar WHERE slug = ?';
            $existing = $this->db->fetchOne($sql, [$slug]);
            if ($existing === false) {
                return $slug;
            }
            if ($ignoreId !== null && Uuid::fromBytes((string) $existing)->toString() === $ignoreId) {
                return $slug;
            }
            $slug = mb_substr($base, 0, 108) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }

        return mb_substr($base, 0, 100) . '-' . substr(bin2hex(random_bytes(5)), 0, 10);
    }

    public static function slugify(string $value): string
    {
        $s = mb_strtolower(trim($value));
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if (is_string($trans) && $trans !== '') {
            $s = $trans;
        }
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');

        return $s !== '' ? mb_substr($s, 0, 110) : 'webinaire-' . substr(bin2hex(random_bytes(3)), 0, 6);
    }

    /** @param array<string,mixed> $raw @return array<string,mixed> */
    private static function cleanSlideContent(string $kind, array $raw): array
    {
        if ($kind === self::SLIDE_POLL) {
            $question = is_string($raw['question'] ?? null) ? mb_substr(trim($raw['question']), 0, 300) : '';
            $options = [];
            if (isset($raw['options']) && is_array($raw['options'])) {
                foreach (array_slice($raw['options'], 0, 6) as $opt) {
                    if (is_string($opt) && trim($opt) !== '') {
                        $options[] = mb_substr(trim($opt), 0, 160);
                    }
                }
            }

            return ['question' => $question, 'options' => $options];
        }
        if ($kind === self::SLIDE_CTA) {
            return [
                'heading' => is_string($raw['heading'] ?? null) ? mb_substr(trim($raw['heading']), 0, 200) : '',
                'body' => is_string($raw['body'] ?? null) ? mb_substr(trim($raw['body']), 0, 1200) : '',
                'button_label' => is_string($raw['button_label'] ?? null) ? mb_substr(trim($raw['button_label']), 0, 80) : '',
                'button_url' => is_string($raw['button_url'] ?? null) ? mb_substr(trim($raw['button_url']), 0, 500) : '',
            ];
        }

        $bullets = [];
        if (isset($raw['bullets']) && is_array($raw['bullets'])) {
            foreach (array_slice($raw['bullets'], 0, 8) as $b) {
                if (is_string($b) && trim($b) !== '') {
                    $bullets[] = mb_substr(trim($b), 0, 260);
                }
            }
        }

        $theme = is_string($raw['theme'] ?? null) && in_array($raw['theme'], self::SLIDE_THEMES, true)
            ? $raw['theme']
            : 'editorial_light';
        $layout = is_string($raw['layout'] ?? null) && in_array($raw['layout'], self::SLIDE_LAYOUTS, true)
            ? $raw['layout']
            : 'split_media';
        $accent = is_string($raw['accent'] ?? null) && preg_match('/\A#[0-9a-fA-F]{6}\z/', trim($raw['accent'])) === 1
            ? strtolower(trim($raw['accent']))
            : null;
        $eyebrow = is_string($raw['eyebrow'] ?? null) ? mb_substr(trim($raw['eyebrow']), 0, 60) : '';
        $subheading = is_string($raw['subheading'] ?? null) ? mb_substr(trim($raw['subheading']), 0, 320) : '';

        $blocks = [];
        if (isset($raw['blocks']) && is_array($raw['blocks'])) {
            foreach (array_slice($raw['blocks'], 0, 12) as $idx => $blk) {
                if (!is_array($blk)) {
                    continue;
                }
                $type = is_string($blk['type'] ?? null) ? strtolower(trim($blk['type'])) : '';
                if (!in_array($type, self::SLIDE_BLOCK_TYPES, true)) {
                    continue;
                }
                $bid = is_string($blk['id'] ?? null) && trim($blk['id']) !== ''
                    ? mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', trim($blk['id'])) ?: ('blk_' . ($idx + 1)), 0, 48)
                    : ('blk_' . ($idx + 1));
                $slot = is_string($blk['slot'] ?? null) && in_array($blk['slot'], ['main', 'media', 'full'], true)
                    ? $blk['slot']
                    : (in_array($type, ['library_video', 'image'], true) ? 'media' : 'main');

                $cleanedBlock = ['id' => $bid, 'type' => $type, 'slot' => $slot];
                if ($type === 'heading') {
                    $cleanedBlock['text'] = is_string($blk['text'] ?? null) ? mb_substr(trim($blk['text']), 0, 200) : '';
                    $cleanedBlock['size'] = in_array($blk['size'] ?? 'md', ['sm', 'md', 'lg'], true) ? $blk['size'] : 'md';
                } elseif ($type === 'text') {
                    $cleanedBlock['text'] = is_string($blk['text'] ?? null) ? mb_substr(trim($blk['text']), 0, 1400) : '';
                } elseif ($type === 'bullets') {
                    $items = [];
                    if (is_array($blk['items'] ?? null)) {
                        foreach (array_slice($blk['items'], 0, 8) as $it) {
                            if (is_string($it) && trim($it) !== '') {
                                $items[] = mb_substr(trim($it), 0, 260);
                            }
                        }
                    }
                    $cleanedBlock['items'] = $items;
                } elseif ($type === 'metrics') {
                    $items = [];
                    if (is_array($blk['items'] ?? null)) {
                        foreach (array_slice($blk['items'], 0, 4) as $it) {
                            if (!is_array($it)) {
                                continue;
                            }
                            $val = is_string($it['value'] ?? null) ? mb_substr(trim($it['value']), 0, 32) : '';
                            $lbl = is_string($it['label'] ?? null) ? mb_substr(trim($it['label']), 0, 80) : '';
                            if ($val !== '' || $lbl !== '') {
                                $items[] = ['value' => $val, 'label' => $lbl];
                            }
                        }
                    }
                    $cleanedBlock['items'] = $items;
                } elseif ($type === 'library_video') {
                    $mid = is_string($blk['media_asset_id'] ?? null) && Uuid::isValid(trim($blk['media_asset_id']))
                        ? trim($blk['media_asset_id'])
                        : null;
                    $cleanedBlock['media_asset_id'] = $mid;
                    $cleanedBlock['title'] = is_string($blk['title'] ?? null) ? mb_substr(trim($blk['title']), 0, 160) : '';
                    $cleanedBlock['caption'] = is_string($blk['caption'] ?? null) ? mb_substr(trim($blk['caption']), 0, 220) : '';
                    $cleanedBlock['autoplay'] = (bool) ($blk['autoplay'] ?? false);
                } elseif ($type === 'image') {
                    $imgUrl = is_string($blk['url'] ?? null) ? trim($blk['url']) : '';
                    if ($imgUrl !== '' && !preg_match('#\Ahttps?://#i', $imgUrl) && !str_starts_with($imgUrl, '/')) {
                        $imgUrl = '';
                    }
                    $cleanedBlock['url'] = mb_substr($imgUrl, 0, 600);
                    $cleanedBlock['caption'] = is_string($blk['caption'] ?? null) ? mb_substr(trim($blk['caption']), 0, 220) : '';
                    $cleanedBlock['fit'] = in_array($blk['fit'] ?? 'cover', ['cover', 'contain'], true) ? $blk['fit'] : 'cover';
                } elseif ($type === 'quote') {
                    $cleanedBlock['text'] = is_string($blk['text'] ?? null) ? mb_substr(trim($blk['text']), 0, 500) : '';
                    $cleanedBlock['author'] = is_string($blk['author'] ?? null) ? mb_substr(trim($blk['author']), 0, 120) : '';
                } elseif ($type === 'poll') {
                    $opts = [];
                    if (is_array($blk['options'] ?? null)) {
                        foreach (array_slice($blk['options'], 0, 6) as $opt) {
                            if (is_string($opt) && trim($opt) !== '') {
                                $opts[] = mb_substr(trim($opt), 0, 140);
                            }
                        }
                    }
                    $cleanedBlock['question'] = is_string($blk['question'] ?? null) ? mb_substr(trim($blk['question']), 0, 260) : '';
                    $cleanedBlock['options'] = $opts;
                } elseif ($type === 'cta') {
                    $ctaUrl = is_string($blk['url'] ?? null) ? trim($blk['url']) : '';
                    if ($ctaUrl !== '' && !preg_match('#\Ahttps?://#i', $ctaUrl) && !str_starts_with($ctaUrl, '/')) {
                        $ctaUrl = '';
                    }
                    $cleanedBlock['label'] = is_string($blk['label'] ?? null) ? mb_substr(trim($blk['label']), 0, 80) : '';
                    $cleanedBlock['url'] = mb_substr($ctaUrl, 0, 500);
                    $cleanedBlock['description'] = is_string($blk['description'] ?? null) ? mb_substr(trim($blk['description']), 0, 260) : '';
                }
                $blocks[] = $cleanedBlock;
            }
        }

        $out = [
            'heading' => is_string($raw['heading'] ?? null) ? mb_substr(trim($raw['heading']), 0, 200) : '',
            'bullets' => $bullets,
            'highlight' => is_string($raw['highlight'] ?? null) ? mb_substr(trim($raw['highlight']), 0, 300) : '',
        ];
        if (isset($raw['theme']) || isset($raw['layout']) || isset($raw['blocks']) || $eyebrow !== '' || $subheading !== '' || $accent !== null) {
            $out['theme'] = $theme;
            $out['layout'] = $layout;
            $out['accent'] = $accent;
            $out['eyebrow'] = $eyebrow;
            $out['subheading'] = $subheading;
            $out['blocks'] = $blocks;
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function cleanCta(mixed $raw): ?array
    {
        if ($raw === null || $raw === [] || $raw === '') {
            return null;
        }
        if (!is_array($raw)) {
            throw new InvalidArgumentException('Le CTA doit être un objet.');
        }
        $label = is_string($raw['label'] ?? null) ? mb_substr(trim($raw['label']), 0, 80) : '';
        $url = is_string($raw['url'] ?? null) ? trim($raw['url']) : '';
        $description = is_string($raw['description'] ?? null) ? mb_substr(trim($raw['description']), 0, 400) : '';
        $courseId = is_string($raw['course_id'] ?? null) && Uuid::isValid(trim($raw['course_id'])) ? trim($raw['course_id']) : null;
        if ($url !== '' && !preg_match('#\Ahttps?://#i', $url) && !str_starts_with($url, '/')) {
            throw new InvalidArgumentException('Le lien CTA doit commencer par https://, http:// ou /.');
        }
        if ($label === '' && $url === '' && $courseId === null) {
            return null;
        }

        return [
            'label' => $label !== '' ? $label : 'Continuer',
            'url' => mb_substr($url, 0, 500),
            'description' => $description,
            'course_id' => $courseId,
        ];
    }

    /** @return array{funnel_actions:list<array<string,mixed>>,live_tools:list<array{toolkit:string,tool:string}>} */
    private static function cleanMcpPolicy(mixed $raw): array
    {
        $funnel = [];
        $live = [];
        if (is_array($raw)) {
            if (isset($raw['funnel_actions']) && is_array($raw['funnel_actions'])) {
                foreach (array_slice($raw['funnel_actions'], 0, 20) as $action) {
                    if (!is_array($action)) {
                        continue;
                    }
                    $trigger = is_string($action['trigger'] ?? null) ? trim($action['trigger']) : '';
                    $toolkit = is_string($action['toolkit'] ?? null) ? strtolower(trim($action['toolkit'])) : '';
                    $tool = is_string($action['tool'] ?? null) ? trim($action['tool']) : '';
                    if ($trigger !== '' && $toolkit !== '' && $tool !== '') {
                        $funnel[] = [
                            'trigger' => mb_substr($trigger, 0, 32),
                            'toolkit' => mb_substr($toolkit, 0, 64),
                            'tool' => mb_substr($tool, 0, 128),
                            'only_hot' => (bool) ($action['only_hot'] ?? false),
                            'params' => is_array($action['params'] ?? null) ? $action['params'] : [],
                        ];
                    }
                }
            }
            if (isset($raw['live_tools']) && is_array($raw['live_tools'])) {
                foreach (array_slice($raw['live_tools'], 0, 15) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $toolkit = is_string($item['toolkit'] ?? null) ? strtolower(trim($item['toolkit'])) : '';
                    $tool = is_string($item['tool'] ?? null) ? trim($item['tool']) : '';
                    if ($toolkit !== '' && $tool !== '') {
                        $live[] = ['toolkit' => mb_substr($toolkit, 0, 64), 'tool' => mb_substr($tool, 0, 128)];
                    }
                }
            }
        }

        return ['funnel_actions' => $funnel, 'live_tools' => $live];
    }

    private static function requireTitle(mixed $raw, string $error = 'Le titre du webinaire est requis.'): string
    {
        $title = is_string($raw) ? trim((string) preg_replace('/\s+/u', ' ', $raw)) : '';
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException($error);
        }

        return $title;
    }

    private static function optionalText(mixed $raw, int $max): ?string
    {
        if ($raw === null) {
            return null;
        }
        $text = is_string($raw) ? trim($raw) : '';

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private static function scheduleMode(mixed $raw): string
    {
        $mode = is_string($raw) ? strtolower(trim($raw)) : self::SCHEDULE_FIXED;
        if (!in_array($mode, self::SCHEDULE_MODES, true)) {
            throw new InvalidArgumentException('Le mode de planification doit être fixed, evergreen ou both.');
        }

        return $mode;
    }

    private static function durationMin(mixed $raw): int
    {
        $min = is_numeric($raw) ? (int) $raw : 30;
        if ($min < self::DURATION_MIN || $min > self::DURATION_MAX) {
            throw new InvalidArgumentException('La durée doit être comprise entre 5 et 60 minutes (limite de session live).');
        }

        return $min;
    }

    private static function timezone(mixed $raw): string
    {
        $tz = is_string($raw) && trim($raw) !== '' ? trim($raw) : 'Europe/Paris';
        try {
            new DateTimeZone($tz);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Fuseau horaire invalide.');
        }

        return $tz;
    }

    private static function maxSeats(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_numeric($raw) || (int) $raw < 1 || (int) $raw > 100000) {
            throw new InvalidArgumentException('Le nombre de places doit être compris entre 1 et 100 000.');
        }

        return (int) $raw;
    }

    private static function voice(mixed $raw): string
    {
        $v = is_string($raw) ? strtolower(trim($raw)) : LiveSessions::DEFAULT_VOICE;

        return in_array($v, LiveSessions::VOICES, true) ? $v : LiveSessions::DEFAULT_VOICE;
    }

    private static function cleanAgentName(mixed $raw): string
    {
        $name = is_string($raw) ? trim((string) preg_replace('/\s+/u', ' ', $raw)) : '';

        return $name !== '' ? mb_substr($name, 0, 80) : self::DEFAULT_AGENT_NAME;
    }

    private static function cleanLanguage(mixed $raw): string
    {
        $lang = is_string($raw) ? strtolower(trim($raw)) : self::DEFAULT_LANGUAGE;
        $lang = preg_replace('/[^a-z-]/', '', $lang) ?? self::DEFAULT_LANGUAGE;
        if ($lang === '') {
            return self::DEFAULT_LANGUAGE;
        }

        return mb_substr($lang, 0, 16);
    }

    public static function cleanAgentMode(mixed $raw): string
    {
        $m = is_string($raw) ? strtolower(trim($raw)) : self::AGENT_SALES;

        return in_array($m, self::AGENT_MODES, true) ? $m : self::AGENT_SALES;
    }

    public static function cleanStageType(mixed $raw): string
    {
        $s = is_string($raw) ? strtolower(trim($raw)) : self::STAGE_LIVE_APP;

        return in_array($s, self::STAGE_TYPES, true) ? $s : self::STAGE_LIVE_APP;
    }

    public static function cleanVisibility(mixed $raw): string
    {
        $v = is_string($raw) ? strtolower(trim($raw)) : self::VISIBILITY_PUBLIC;

        return in_array($v, self::VISIBILITIES, true) ? $v : self::VISIBILITY_PUBLIC;
    }

    /**
     * Validates and sanitizes live software piloting configuration, encrypting any newly provided sandbox password.
     *
     * @param array<string,mixed>|null $existingRaw
     * @return array<string,mixed>
     */
    private static function cleanLiveDemoConfig(
        mixed $raw,
        ?string $fallbackProductUrl,
        ?array $existingRaw,
        string $agentMode = self::AGENT_SALES,
    ): array {
        $in = is_array($raw) ? $raw : [];
        $targetUrl = array_key_exists('target_url', $in)
            ? self::cleanProductUrl($in['target_url'])
            : ($fallbackProductUrl ?: (is_string($existingRaw['target_url'] ?? null) ? $existingRaw['target_url'] : null));

        $allowed = [];
        if (is_array($in['allowed_domains'] ?? null)) {
            foreach (array_slice($in['allowed_domains'], 0, 12) as $d) {
                if (!is_string($d)) {
                    continue;
                }
                $clean = strtolower(trim((string) preg_replace('#\Ahttps?://#i', '', $d)));
                $clean = explode('/', $clean)[0];
                $clean = explode(':', $clean)[0];
                if ($clean !== '' && preg_match('/\A[a-z0-9.-]+\z/', $clean) === 1) {
                    $allowed[] = mb_substr($clean, 0, 160);
                }
            }
        } elseif (is_array($existingRaw['allowed_domains'] ?? null) && !array_key_exists('allowed_domains', $in)) {
            $allowed = array_values(array_filter($existingRaw['allowed_domains'], 'is_string'));
        }
        if ($targetUrl !== null) {
            $host = strtolower((string) parse_url($targetUrl, PHP_URL_HOST));
            if ($host !== '' && !in_array($host, $allowed, true)) {
                array_unshift($allowed, $host);
            }
        }
        $allowed = array_values(array_unique($allowed));

        $guideSteps = [];
        if (isset($in['guide_steps']) && is_array($in['guide_steps'])) {
            foreach (array_slice($in['guide_steps'], 0, 15) as $idx => $st) {
                if (!is_array($st)) {
                    continue;
                }
                $title = is_string($st['title'] ?? null) ? mb_substr(trim($st['title']), 0, 140) : '';
                $goal = is_string($st['goal'] ?? null) ? mb_substr(trim($st['goal']), 0, 400) : '';
                $urlHint = is_string($st['url_hint'] ?? null) ? mb_substr(trim($st['url_hint']), 0, 260) : '';
                $actor = ($st['actor'] ?? 'agent') === 'user' ? 'user' : 'agent';
                if ($title === '' && $goal === '') {
                    continue;
                }
                $sid = is_string($st['id'] ?? null) && trim($st['id']) !== ''
                    ? mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', trim($st['id'])) ?: ('step_' . ($idx + 1)), 0, 48)
                    : ('step_' . ($idx + 1));
                $guideSteps[] = ['id' => $sid, 'title' => $title ?: ('Étape ' . ($idx + 1)), 'goal' => $goal, 'url_hint' => $urlHint, 'actor' => $actor];
            }
        } elseif (is_array($existingRaw['guide_steps'] ?? null) && !array_key_exists('guide_steps', $in)) {
            $guideSteps = $existingRaw['guide_steps'];
        }

        $defaultForbidden = $agentMode === self::AGENT_ONBOARDING
            ? self::DEFAULT_ONBOARDING_FORBIDDEN_ACTIONS
            : self::DEFAULT_FORBIDDEN_ACTIONS;
        $forbidden = [];
        if (isset($in['forbidden_actions']) && is_array($in['forbidden_actions'])) {
            foreach (array_slice($in['forbidden_actions'], 0, 15) as $fa) {
                if (is_string($fa) && trim($fa) !== '') {
                    $forbidden[] = mb_substr(trim($fa), 0, 240);
                }
            }
        } elseif (is_array($existingRaw['forbidden_actions'] ?? null) && !array_key_exists('forbidden_actions', $in)) {
            $forbidden = $existingRaw['forbidden_actions'];
        } else {
            $forbidden = $defaultForbidden;
        }

        $loginUrl = array_key_exists('login_url', $in)
            ? self::cleanProductUrl($in['login_url'])
            : (is_string($existingRaw['login_url'] ?? null) ? $existingRaw['login_url'] : null);
        $demoUser = array_key_exists('demo_username', $in)
            ? mb_substr(trim((string) ($in['demo_username'] ?? '')), 0, 180)
            : (is_string($existingRaw['demo_username'] ?? null) ? $existingRaw['demo_username'] : '');

        $passwordEnc = is_string($existingRaw['demo_password_enc'] ?? null) ? $existingRaw['demo_password_enc'] : null;
        if (!empty($in['clear_demo_password'])) {
            $passwordEnc = null;
        } elseif (is_string($in['demo_password'] ?? null) && trim($in['demo_password']) !== '') {
            $passwordEnc = DemoBrowserClient::encryptSecret(mb_substr($in['demo_password'], 0, 200));
        }

        $scoringCriteria = array_key_exists('scoring_criteria', $in)
            ? mb_substr(trim((string) ($in['scoring_criteria'] ?? '')), 0, 600)
            : (is_string($existingRaw['scoring_criteria'] ?? null) ? $existingRaw['scoring_criteria'] : '');

        $autoCompleteLesson = array_key_exists('auto_complete_lesson', $in)
            ? (bool) $in['auto_complete_lesson']
            : (array_key_exists('auto_complete_lesson', is_array($existingRaw) ? $existingRaw : [])
                ? (bool) $existingRaw['auto_complete_lesson']
                : ($agentMode === self::AGENT_ONBOARDING));

        $showInCatalogue = array_key_exists('show_in_catalogue', $in)
            ? (bool) $in['show_in_catalogue']
            : (array_key_exists('show_in_catalogue', is_array($existingRaw) ? $existingRaw : [])
                ? (bool) $existingRaw['show_in_catalogue']
                : ($agentMode === self::AGENT_ONBOARDING));

        $shareRules = array_key_exists('share_rules', $in)
            ? self::cleanShareRules($in['share_rules'])
            : self::cleanShareRules(is_array($existingRaw) ? ($existingRaw['share_rules'] ?? []) : []);

        return [
            'target_url' => $targetUrl,
            'allowed_domains' => $allowed,
            'allow_improvisation' => array_key_exists('allow_improvisation', $in)
                ? (bool) $in['allow_improvisation']
                : (bool) ($existingRaw['allow_improvisation'] ?? true),
            'auto_login' => array_key_exists('auto_login', $in)
                ? (bool) $in['auto_login']
                : (bool) ($existingRaw['auto_login'] ?? false),
            'login_url' => $loginUrl,
            'demo_username' => $demoUser,
            'demo_password_enc' => $passwordEnc,
            'guide_steps' => $guideSteps,
            'forbidden_actions' => $forbidden,
            'scoring_criteria' => $scoringCriteria,
            'auto_complete_lesson' => $autoCompleteLesson,
            'show_in_catalogue' => $showInCatalogue,
            'share_rules' => $shareRules,
        ];
    }

    /**
     * @return list<array{grantee_type:string,grantee_id:?string}>
     */
    public static function cleanShareRules(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach (array_slice($raw, 0, 50) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = (string) ($item['grantee_type'] ?? '');
            if (!in_array($type, ['workspace', 'role', 'team', 'user'], true)) {
                continue;
            }
            $gid = $type === 'workspace' ? null : trim((string) ($item['grantee_id'] ?? ''));
            if ($type !== 'workspace' && ($gid === '' || !Uuid::isValid($gid))) {
                continue;
            }
            $key = $type . ':' . ($gid ?? 'all');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'grantee_type' => $type,
                'grantee_id' => $gid,
            ];
        }

        return $out;
    }

    /**
     * Public/Studio-safe view of `live_demo_config`: never returns `demo_password_enc`.
     *
     * @param array<string,mixed>|null $raw
     * @return array<string,mixed>
     */
    public static function publicLiveDemoConfig(?array $raw, ?string $fallbackProductUrl = null, string $agentMode = self::AGENT_SALES): array
    {
        $cfg = is_array($raw) ? $raw : [];
        $target = is_string($cfg['target_url'] ?? null) && trim($cfg['target_url']) !== ''
            ? trim($cfg['target_url'])
            : ($fallbackProductUrl ?: null);
        $allowed = is_array($cfg['allowed_domains'] ?? null) ? array_values($cfg['allowed_domains']) : [];
        if ($target !== null && $allowed === []) {
            $host = strtolower((string) parse_url($target, PHP_URL_HOST));
            if ($host !== '') {
                $allowed = [$host];
            }
        }
        $steps = [];
        if (is_array($cfg['guide_steps'] ?? null)) {
            foreach (array_values($cfg['guide_steps']) as $st) {
                if (is_array($st)) {
                    $steps[] = $st + ['actor' => 'agent'];
                }
            }
        }
        $defaultForbidden = $agentMode === self::AGENT_ONBOARDING
            ? self::DEFAULT_ONBOARDING_FORBIDDEN_ACTIONS
            : self::DEFAULT_FORBIDDEN_ACTIONS;

        return [
            'target_url' => $target,
            'allowed_domains' => $allowed,
            'allow_improvisation' => (bool) ($cfg['allow_improvisation'] ?? true),
            'auto_login' => (bool) ($cfg['auto_login'] ?? false),
            'login_url' => is_string($cfg['login_url'] ?? null) ? $cfg['login_url'] : null,
            'demo_username' => is_string($cfg['demo_username'] ?? null) ? $cfg['demo_username'] : '',
            'has_demo_password' => is_string($cfg['demo_password_enc'] ?? null) && $cfg['demo_password_enc'] !== '',
            'guide_steps' => $steps,
            'forbidden_actions' => is_array($cfg['forbidden_actions'] ?? null)
                ? array_values($cfg['forbidden_actions'])
                : $defaultForbidden,
            'scoring_criteria' => is_string($cfg['scoring_criteria'] ?? null) ? $cfg['scoring_criteria'] : '',
            'auto_complete_lesson' => array_key_exists('auto_complete_lesson', $cfg)
                ? (bool) $cfg['auto_complete_lesson']
                : ($agentMode === self::AGENT_ONBOARDING),
            'show_in_catalogue' => array_key_exists('show_in_catalogue', $cfg)
                ? (bool) $cfg['show_in_catalogue']
                : ($agentMode === self::AGENT_ONBOARDING),
            'share_rules' => self::cleanShareRules($cfg['share_rules'] ?? []),
        ];
    }

    /** @return list<array{id:string,question:string,options:list<string>}> */
    private static function cleanLivePolls(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 10) as $idx => $p) {
            if (!is_array($p)) {
                continue;
            }
            $question = is_string($p['question'] ?? null) ? mb_substr(trim($p['question']), 0, 260) : '';
            $options = [];
            if (is_array($p['options'] ?? null)) {
                foreach (array_slice($p['options'], 0, 6) as $opt) {
                    if (is_string($opt) && trim($opt) !== '') {
                        $options[] = mb_substr(trim($opt), 0, 140);
                    }
                }
            }
            if ($question === '' || count($options) < 2) {
                continue;
            }
            $pid = is_string($p['id'] ?? null) && trim($p['id']) !== ''
                ? mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', trim($p['id'])) ?: ('poll_' . ($idx + 1)), 0, 48)
                : ('poll_' . ($idx + 1));
            $out[] = ['id' => $pid, 'question' => $question, 'options' => $options];
        }

        return $out;
    }

    private static function cleanProductUrl(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $url = is_string($raw) ? trim($raw) : '';
        if ($url === '') {
            return null;
        }
        if (!preg_match('#\Ahttps?://#i', $url)) {
            $url = 'https://' . $url;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Saisissez une URL produit valide (ex. https://app.monproduit.com).');
        }

        return mb_substr($url, 0, 500);
    }

    /** @return list<array{id:string,key:string,label:string,required:bool}> */
    private static function cleanQualificationQuestions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach (array_slice($raw, 0, 12) as $idx => $item) {
            if (is_string($item)) {
                $label = trim($item);
                if ($label === '') {
                    continue;
                }
                $key = 'q_' . ($idx + 1);
                $out[] = ['id' => $key, 'key' => $key, 'label' => mb_substr($label, 0, 220), 'required' => true];
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $label = is_string($item['label'] ?? null) ? trim($item['label']) : '';
            if ($label === '') {
                continue;
            }
            $rawKey = is_string($item['key'] ?? null) && trim($item['key']) !== ''
                ? trim($item['key'])
                : (is_string($item['id'] ?? null) && trim($item['id']) !== '' ? trim($item['id']) : ('q_' . ($idx + 1)));
            $key = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($rawKey)), '_');
            if ($key === '' || isset($seen[$key])) {
                $key = 'q_' . ($idx + 1);
            }
            $seen[$key] = true;
            $out[] = [
                'id' => mb_substr($key, 0, 48),
                'key' => mb_substr($key, 0, 48),
                'label' => mb_substr($label, 0, 220),
                'required' => (bool) ($item['required'] ?? true),
            ];
        }

        return $out;
    }

    /** @return list<array{id:string,label:string,url:string,description:string}> */
    private static function cleanSmartLinks(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 10) as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = is_string($item['label'] ?? null) ? trim($item['label']) : '';
            $url = is_string($item['url'] ?? null) ? trim($item['url']) : '';
            $desc = is_string($item['description'] ?? null) ? trim($item['description']) : '';
            if ($label === '' || $url === '') {
                continue;
            }
            if (!preg_match('#\Ahttps?://#i', $url) && !str_starts_with($url, '/')) {
                throw new InvalidArgumentException('Chaque lien intelligent doit commencer par https://, http:// ou /.');
            }
            $id = is_string($item['id'] ?? null) && trim($item['id']) !== ''
                ? mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', trim($item['id'])) ?: ('link_' . ($idx + 1)), 0, 48)
                : ('link_' . ($idx + 1));
            $out[] = [
                'id' => $id,
                'label' => mb_substr($label, 0, 100),
                'url' => mb_substr($url, 0, 500),
                'description' => mb_substr($desc, 0, 240),
            ];
        }

        return $out;
    }

    private static function cleanHotThreshold(mixed $raw): int
    {
        $n = is_numeric($raw) ? (int) $raw : self::DEFAULT_HOT_THRESHOLD;

        return max(10, min(100, $n));
    }

    /** @return array<string,mixed> */
    private static function cleanEmbedConfig(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        if (is_string($raw['button_label'] ?? null) && trim($raw['button_label']) !== '') {
            $out['button_label'] = mb_substr(trim($raw['button_label']), 0, 60);
        }
        if (isset($raw['floating'])) {
            $out['floating'] = (bool) $raw['floating'];
        }
        if (is_string($raw['position'] ?? null) && in_array($raw['position'], ['bottom-right', 'bottom-left'], true)) {
            $out['position'] = $raw['position'];
        }
        if (is_string($raw['accent'] ?? null) && preg_match('/\A#[0-9a-fA-F]{6}\z/', trim($raw['accent'])) === 1) {
            $out['accent'] = trim($raw['accent']);
        }

        return $out;
    }

    public static function tierForScore(int $score, int $hotThreshold = self::DEFAULT_HOT_THRESHOLD): string
    {
        if ($score >= $hotThreshold) {
            return 'hot';
        }
        if ($score >= 50) {
            return 'warm';
        }

        return 'cold';
    }

    private static function parseSqlDate(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
                $dt = (new DateTimeImmutable('@' . (int) $raw))->setTimezone(new DateTimeZone('UTC'));
            } elseif (is_string($raw)) {
                $dt = (new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'));
            } else {
                throw new InvalidArgumentException('Date invalide.');
            }
        } catch (\Throwable) {
            throw new InvalidArgumentException('Date de début du webinaire invalide.');
        }

        return $dt->format('Y-m-d H:i:s');
    }

    private static function nowSql(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    private static function ts(mixed $sql): ?int
    {
        if (!is_string($sql) || trim($sql) === '') {
            return null;
        }

        return (new DateTimeImmutable($sql, new DateTimeZone('UTC')))->getTimestamp();
    }
}
