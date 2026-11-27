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

    public const SLIDES_MAX = 40;
    public const TITLE_MAX = 160;
    public const SUBTITLE_MAX = 260;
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
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.attended_at IS NOT NULL) AS attendees_count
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
                    (SELECT COUNT(*) FROM webinar_registration r WHERE r.webinar_id = w.id AND r.source <> 'dry_run' AND r.cta_clicked_at IS NOT NULL) AS cta_clicks_count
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
        $scheduleMode = self::scheduleMode($input['schedule_mode'] ?? self::SCHEDULE_FIXED);
        $startsAt = self::parseSqlDate($input['starts_at'] ?? null);
        $durationMin = self::durationMin($input['duration_min'] ?? $fallbackDuration);
        $timezone = self::timezone($input['timezone'] ?? $fallbackTimezone);
        $maxSeats = self::maxSeats($input['max_seats'] ?? null);
        $voice = self::voice($input['voice'] ?? $fallbackVoice);
        $instructions = self::optionalText(
            array_key_exists('presenter_instructions', $input) ? $input['presenter_instructions'] : $defaults['presenter_instructions'],
            6000,
        );
        $defaultCta = ($defaults['cta_label'] || $defaults['cta_url'])
            ? ['label' => $defaults['cta_label'] ?? '', 'url' => $defaults['cta_url'] ?? '']
            : null;
        $cta = self::cleanCta(array_key_exists('cta', $input) ? $input['cta'] : $defaultCta);
        $mcpPolicy = self::cleanMcpPolicy($input['mcp_policy'] ?? null);
        $courseIdBytes = $this->resolveWorkspaceCourseId($workspace, $input['course_id'] ?? null);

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
            if (in_array($status, [self::SCHEDULED, self::LIVE], true) && count($current['slides']) === 0) {
                throw new InvalidArgumentException('Ajoutez au moins une diapositive au conducteur avant de programmer ou lancer le webinaire.');
            }
            $effectiveMode = $updates['schedule_mode'] ?? $current['schedule_mode'];
            $effectiveStart = array_key_exists('starts_at', $updates) ? $updates['starts_at'] : ($current['starts_at'] ? gmdate('Y-m-d H:i:s', (int) $current['starts_at']) : null);
            if ($status === self::SCHEDULED && $effectiveMode === self::SCHEDULE_FIXED && $effectiveStart === null) {
                throw new InvalidArgumentException('Définissez une date de début pour un webinaire programmé à heure fixe, ou passez en mode Evergreen.');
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
                ['fields' => array_keys($updates)],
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
                $pendingQuestion['answer'] = trim($pendingQuestion['answer'] === '' ? $text : ($pendingQuestion['answer'] . "\n" . $text));
                $pendingQuestion['answer'] = mb_substr($pendingQuestion['answer'], 0, 2400);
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
            "SELECT id, email, first_name, last_name, company_name, source, registered_at, attended_at, left_at, cta_clicked_at
             FROM webinar_registration
             WHERE webinar_id = ? AND workspace_id = ? AND source <> 'dry_run'
             ORDER BY registered_at DESC
             LIMIT 500",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $registrations = count($rows);
        $attendees = 0;
        $ctaClicks = 0;
        $durationSum = 0;
        $durationSamples = 0;
        $registrants = [];

        foreach ($rows as $r) {
            $attendedAt = self::ts($r['attended_at']);
            $leftAt = self::ts($r['left_at']);
            $ctaAt = self::ts($r['cta_clicked_at']);
            $dur = ($attendedAt !== null && $leftAt !== null && $leftAt > $attendedAt) ? ($leftAt - $attendedAt) : 0;
            if ($attendedAt !== null) {
                $attendees++;
                if ($dur > 0) {
                    $durationSum += $dur;
                    $durationSamples++;
                }
            }
            if ($ctaAt !== null) {
                $ctaClicks++;
            }
            $registrants[] = [
                'id' => Uuid::fromBytes($r['id'])->toString(),
                'email' => (string) $r['email'],
                'first_name' => (string) $r['first_name'],
                'last_name' => (string) $r['last_name'],
                'company_name' => is_string($r['company_name']) ? $r['company_name'] : null,
                'source' => (string) $r['source'],
                'registered_at' => self::ts($r['registered_at']),
                'attended_at' => $attendedAt,
                'left_at' => $leftAt,
                'duration_sec' => $dur,
                'cta_clicked_at' => $ctaAt,
            ];
        }

        $questionsCount = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM webinar_live_turn WHERE webinar_id = ? AND workspace_id = ? AND is_dry_run = 0 AND kind = 'participant_q'",
            [$widBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $showUpRate = $registrations > 0 ? round(($attendees / $registrations) * 100, 1) : 0.0;
        $ctaDenominator = $attendees > 0 ? $attendees : $registrations;
        $ctaRate = $ctaDenominator > 0 ? round(($ctaClicks / $ctaDenominator) * 100, 1) : 0.0;
        $avgDurationMin = $durationSamples > 0 ? round(($durationSum / $durationSamples) / 60, 1) : 0.0;

        return [
            'webinar_id' => $detail['id'],
            'status' => $detail['status'],
            'has_replay' => $detail['has_replay'],
            'metrics' => [
                'registrations' => $registrations,
                'attendees' => $attendees,
                'show_up_rate' => $showUpRate,
                'cta_clicks' => $ctaClicks,
                'cta_rate' => $ctaRate,
                'avg_duration_min' => $avgDurationMin,
                'questions_count' => $questionsCount,
            ],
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
        fputcsv($fh, ['Email', 'Prénom', 'Nom', 'Entreprise', 'Source', 'Inscrit le', 'Présent le', 'Durée (min)', 'Clic CTA'], ',', '"', '');
        foreach ($report['registrants'] as $r) {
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
            'SELECT id, slug, title, subtitle, description, status, schedule_mode, starts_at, duration_min, timezone, cta_json, replay_json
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
        $slug = (string) $row['slug'];

        $registered = false;
        $attended = false;
        if ($learner !== null) {
            $reg = $this->db->fetchAssociative(
                "SELECT attended_at FROM webinar_registration WHERE webinar_id = ? AND workspace_id = ? AND (user_id = ? OR email = ?) AND source <> 'dry_run' LIMIT 1",
                [$widBytes, $wsBytes, $learner->getId()->getValue()->getBytes(), strtolower(trim($learner->getEmail()->value))],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
            );
            if ($reg !== false) {
                $registered = true;
                $attended = $reg['attended_at'] !== null;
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
            'schedule_mode' => (string) $row['schedule_mode'],
            'starts_at' => self::ts($row['starts_at']),
            'duration_min' => (int) $row['duration_min'],
            'timezone' => (string) $row['timezone'],
            'cta' => is_array($cta) ? $cta : null,
            'has_replay' => is_array($replay) && $replay !== [],
            'replay' => is_array($replay) ? $replay : null,
            'registered' => $registered,
            'attended' => $attended,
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
            'duration_min' => (int) $row['duration_min'],
            'timezone' => (string) $row['timezone'],
            'max_seats' => $row['max_seats'] === null ? null : (int) $row['max_seats'],
            'voice' => (string) $row['voice'],
            'slides_count' => (int) ($row['slides_count'] ?? 0),
            'registrations_count' => (int) ($row['registrations_count'] ?? 0),
            'attendees_count' => (int) ($row['attendees_count'] ?? 0),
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

        return $this->summaryView($row) + [
            'description' => is_string($row['description']) ? $row['description'] : '',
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

        return [
            'heading' => is_string($raw['heading'] ?? null) ? mb_substr(trim($raw['heading']), 0, 200) : '',
            'bullets' => $bullets,
            'highlight' => is_string($raw['highlight'] ?? null) ? mb_substr(trim($raw['highlight']), 0, 300) : '',
        ];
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
