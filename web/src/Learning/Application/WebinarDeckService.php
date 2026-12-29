<?php

declare(strict_types=1);

namespace Learning\Application;

use Ai\Application\LlmGateway;
use Assistant\Application\OrganizationRoles;
use Assistant\Application\SlideDeck;
use Assistant\Application\WorkspaceKnowledge;
use Assistant\Infrastructure\FileTexts;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Pdf\PdfText;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * PDF Deck preparation & streaming service for Webinar mode (Lot 2). A presentation of the Knowledge Base is a deck
 * too: the slides of its published version are printed once, and kept as they were when it was chosen.
 *
 * Reuses `WorkspaceKnowledge` (private object storage + RAG indexing) and `FileTexts::pdf()`
 * (`poppler-utils` `pdftotext` + `pdfinfo`) to:
 * 1. Extract every page of a Knowledge Base PDF (including graphic/cover slides with empty text).
 * 2. Generate an editable slide-by-slide spoken narration script via OpenAI (with crisp deterministic fallback).
 * 3. Stream the deck PDF securely to authorized live attendees & studio rehearsal rooms without exposing KB endpoints.
 */
final class WebinarDeckService
{
    public function __construct(
        private Connection $db,
        private WorkspaceKnowledge $knowledge,
        private FileTexts $fileTexts,
        private WorkspaceRepositoryInterface $workspaces,
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private StudioPdfRenderer $studioPdf,
        private OrganizationRoles $orgRoles,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private UserRepositoryInterface $users,
        #[Inject('option.openai.api_key')]
        private ?string $apiKey = null,
        private string $baseUrl = 'https://api.openai.com',
        #[Inject(LlmGateway::class)]
        private ?LlmGateway $llm = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Attaches a PDF or a published presentation of the Knowledge Base to a webinar, extracts all pages, optionally drafts AI speaker scripts,
     * and persists `deck_kb_item_id` + `webinar_config_json`.
     *
     * @return array{
     *   deck_kb_item_id:string,
     *   deck_name:string,
     *   page_count:int,
     *   ai_generated:bool,
     *   webinar_config:array<string,mixed>
     * }
     */
    public function prepareDeckFromKbItem(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $webinarId,
        string $kbItemId,
        bool $generateScripts = true,
    ): array {
        if (!Uuid::isValid($webinarId) || !Uuid::isValid($kbItemId)) {
            throw new InvalidArgumentException('Identifiant de webinaire ou de document PDF invalide.');
        }

        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $wBytes = Uuid::fromString($webinarId)->getBytes();
        $row = $this->db->fetchAssociative(
            'SELECT * FROM webinar WHERE id = ? AND workspace_id = ?',
            [$wBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            throw new InvalidArgumentException('Webinaire introuvable.');
        }

        $presentation = $this->publishedSlides($workspace, $user, $kbItemId);
        $asset = $presentation ?? $this->knowledge->readAssetBinary($workspace, $kbItemId, $user);
        $isPdf = str_contains(strtolower($asset['mime']), 'pdf')
            || str_ends_with(strtolower($asset['name']), '.pdf');
        if (!$isPdf) {
            throw new InvalidArgumentException('Sélectionnez une présentation publiée ou un document au format PDF pour la scène de présentation.');
        }

        $rawPages = $this->readPages($asset['bytes'], (string) $asset['title']);
        $totalPages = count($rawPages);

        $existingCfg = WebinarSchedule::cleanConfig($row['webinar_config_json'] ?? null);
        $existingByPage = [];
        foreach ($existingCfg['deck_pages'] as $ep) {
            $existingByPage[(int) $ep['page']] = $ep;
        }

        // The notes of the speaker are what the host says. A page made of several slides could not be told apart.
        $notes = $presentation !== null && self::onePageASlide($presentation['notes'], $totalPages) ? $presentation['notes'] : [];

        $aiGenerated = false;
        $aiScriptsByPage = [];
        $canUseAi = ($this->llm !== null && $this->llm->isConfiguredFor($workspace, LlmGateway::ROLE_FAST))
            || trim((string) $this->apiKey) !== '';
        if ($generateScripts && $canUseAi && ($notes === [] || in_array('', $notes, true))) {
            $aiScriptsByPage = $this->draftScriptsWithAi(
                $workspace,
                (string) $row['title'],
                (string) ($row['agent_name'] ?: 'Clara'),
                (string) ($row['language'] ?: 'fr'),
                (string) ($row['presenter_instructions'] ?? ''),
                $rawPages,
            );
            $aiGenerated = $aiScriptsByPage !== [];
        }

        $finalPages = [];
        foreach ($rawPages as $rp) {
            $n = $rp['page'];
            $ai = $aiScriptsByPage[$n] ?? null;
            $prev = $existingByPage[$n] ?? null;
            $title = is_array($ai) && trim($ai['title']) !== ''
                ? mb_substr(trim($ai['title']), 0, 180)
                : ($prev && !$generateScripts && trim((string) $prev['title']) !== '' ? (string) $prev['title'] : $rp['title']);

            $said = $notes[$n - 1] ?? '';
            $script = match (true) {
                !$generateScripts && $prev && trim((string) $prev['speaker_script']) !== '' => (string) $prev['speaker_script'],
                $said !== '' => mb_substr($said, 0, 3500),
                is_array($ai) && trim($ai['speaker_script']) !== '' => mb_substr(trim($ai['speaker_script']), 0, 3500),
                default => self::fallbackScript($title, $rp['extracted_text'], $n, $totalPages, (string) ($row['language'] ?: 'fr')),
            };

            $dur = is_array($ai) && $said === ''
                ? max(15, min(300, $ai['duration_sec']))
                : WebinarSchedule::estimateDurationSec($script);

            $finalPages[] = [
                'page' => $n,
                'title' => $title,
                'extracted_text' => $rp['extracted_text'],
                'speaker_script' => $script,
                'duration_sec' => $dur,
                ...(!$generateScripts && $prev && $script === $prev['speaker_script'] ? array_intersect_key($prev, ['script_hash' => 1]) : ['script_hash' => WebinarSchedule::scriptHash($script)]),
            ];
        }

        $nextCfg = $existingCfg;
        $nextCfg['deck_pages'] = $finalPages;
        $nextCfg['deck_version'] = $presentation['version'] ?? 0;
        if ($presentation !== null) {
            $this->knowledge->keepSlides((string) $workspace->getId(), $kbItemId, $presentation['version'], $asset['bytes']);
        }
        $cleanCfg = WebinarSchedule::cleanConfig($nextCfg);

        $currentStage = Webinars::cleanStageType($row['stage_type'] ?? Webinars::STAGE_PDF_DECK);
        $nextStage = $currentStage === Webinars::STAGE_HYBRID ? Webinars::STAGE_HYBRID : Webinars::STAGE_PDF_DECK;

        $this->db->update('webinar', [
            'deck_kb_item_id' => Uuid::fromString($kbItemId)->getBytes(),
            'stage_type' => $nextStage,
            'webinar_config_json' => json_encode($cleanCfg, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ], ['id' => $wBytes, 'workspace_id' => $wsBytes], [
            'deck_kb_item_id' => ParameterType::BINARY,
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
        ]);

        return [
            'deck_kb_item_id' => strtolower($kbItemId),
            'deck_name' => $asset['name'] ?: $asset['title'],
            'page_count' => count($finalPages),
            'ai_generated' => $aiGenerated,
            'webinar_config' => $cleanCfg,
        ];
    }

    /**
     * The slides of the published version of a presentation, printed (16:9), or null when the item is not one.
     *
     * @return array{bytes:string,mime:string,name:string,title:string,version:int,notes:list<string>,ids:list<string>}|null
     */
    private function publishedSlides(WorkspaceEntity $workspace, UserEntity $user, string $itemId): ?array
    {
        $row = $this->db->fetchAssociative(
            "SELECT title, extracted_text, published_deck, published_version, created_by, learner_visible FROM kb_item"
            . " WHERE id = ? AND workspace_id = ? AND kind = 'sop' AND JSON_UNQUOTE(JSON_EXTRACT(sop_meta, '$.layout')) = 'slides'",
            [Uuid::fromString($itemId)->getBytes(), $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            return null;
        }
        $version = (int) $row['published_version'];
        $access = $this->orgRoles->resolveSopAccess(
            $workspace,
            $user,
            $itemId,
            $this->memberships->roleOf($workspace, $user)?->value,
            is_string($row['created_by']) ? $row['created_by'] : null,
            (bool) $row['learner_visible'],
            $version,
        );
        if ($access === 'none') {
            throw new InvalidArgumentException('Vous n’avez pas accès à cette présentation.');
        }
        if ($version < 1) {
            throw new InvalidArgumentException('Publiez d’abord cette présentation : l’Agent Live montre sa version publiée.');
        }
        $title = PdfText::cleanPlain((string) $row['title']);

        return [
            'bytes' => $this->studioPdf->renderSlides(
                $title,
                SlideDeck::join(PdfText::decodeEntities((string) $row['extracted_text']), $row['published_deck']),
                $this->knowledge->documentImages($workspace),
            ),
            'mime' => 'application/pdf',
            'name' => $title . '.pdf',
            'title' => $title,
            'version' => $version,
            ...self::notesAndIds($row['published_deck']),
        ];
    }

    /** @return array{notes:list<string>,ids:list<string>} Of each slide of a design, in their order. */
    private static function notesAndIds(?string $deck): array
    {
        $design = $deck === null ? null : json_decode($deck, true);
        $slides = is_array($design) && is_array($design['slides'] ?? null) ? array_values($design['slides']) : [];
        $of = static fn(string $key): array => array_map(
            static fn(mixed $slide): string => is_array($slide) && is_string($slide[$key] ?? null) ? trim($slide[$key]) : '',
            $slides,
        );

        return ['notes' => $of('notes'), 'ids' => $of('id')];
    }

    /** @param list<string> $slides */
    private static function onePageASlide(array $slides, int $pages): bool
    {
        return min(WebinarSchedule::MAX_DECK_PAGES, count($slides)) === $pages;
    }

    /** @return list<array{page:int,title:string,extracted_text:string}> Every page, those without text included. */
    private function readPages(string $pdf, string $docTitle): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wbdeck_') . '.pdf';
        try {
            file_put_contents($tmp, $pdf);
            $byPage = [];
            foreach ($this->fileTexts->pdf($tmp) as $p) {
                $byPage[max(1, (int) $p['page'])] = trim((string) $p['text']);
            }
            $total = min(WebinarSchedule::MAX_DECK_PAGES, max(1, FileTexts::pageCount($tmp), ...array_keys($byPage)));
        } finally {
            @unlink($tmp);
            @unlink(substr($tmp, 0, -4));
        }

        return array_map(static fn(int $n): array => [
            'page' => $n,
            'title' => self::inferSlideTitle($byPage[$n] ?? '', $n, $docTitle),
            'extracted_text' => mb_substr($byPage[$n] ?? '', 0, 3500),
        ], range(1, $total));
    }

    /**
     * Every minute: the sessions whose presentation was published again show its new version. Never under the eyes of
     * someone: a room that was used in the last ten minutes waits. What was edited by hand in the script is kept.
     *
     * @return list<array{workspace:WorkspaceEntity,webinar_id:string}> The sessions whose recorded voice is to complete
     */
    public function followPublications(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $sql = static fn(string $ago): string => $now->modify($ago)->format('Y-m-d H:i:s');
        // Each minute at first. What could not be done in ten minutes is tried again four times an hour.
        $since = (int) $now->format('i') % 15 === 0 ? '1970-01-01 00:00:00' : $sql('-10 minutes');
        $rows = $this->db->fetchAllAssociative(
            "SELECT w.*, k.published_version, v.deck AS shown_deck
             FROM webinar w
             JOIN kb_item k ON k.id = w.deck_kb_item_id AND k.workspace_id = w.workspace_id
             LEFT JOIN kb_item_version v ON v.item_id = k.id
                 AND v.version_number = CAST(JSON_UNQUOTE(JSON_EXTRACT(w.webinar_config_json, '$.deck_version')) AS UNSIGNED)
             WHERE w.status NOT IN ('ended', 'archived')
               AND CAST(JSON_UNQUOTE(JSON_EXTRACT(w.webinar_config_json, '$.deck_version')) AS UNSIGNED) >= 1
               AND CAST(JSON_UNQUOTE(JSON_EXTRACT(w.webinar_config_json, '$.deck_version')) AS UNSIGNED) < k.published_version
               AND k.synced_at >= ?
               AND NOT EXISTS (SELECT 1 FROM webinar_registration r WHERE r.webinar_id = w.id AND GREATEST(COALESCE(r.last_seen_at, r.attended_at), COALESCE(r.attended_at, r.last_seen_at)) >= ?)
               AND NOT EXISTS (SELECT 1 FROM webinar_live_turn t WHERE t.webinar_id = w.id AND t.created_at >= ?)
             ORDER BY k.synced_at DESC
             LIMIT 5",
            [$since, $sql('-10 minutes'), $sql('-10 minutes')],
        );

        $voices = [];
        foreach ($rows as $row) {
            $id = Uuid::fromBytes($row['id'])->toString();
            try {
                $workspace = $this->workspaces->ofId(new Id(Uuid::fromBytes($row['workspace_id'])->toString()));
                if ($this->showNewVersion($workspace, $row)) {
                    $voices[] = ['workspace' => $workspace, 'webinar_id' => $id];
                }
            } catch (Throwable $error) {
                // It keeps the slides it had.
                $this->logger?->warning('A live session could not follow its presentation.', ['webinar' => $id, 'exception' => $error]);
            }
        }

        return $voices;
    }

    /**
     * @param array<string,mixed> $row
     * @return bool Whether the session had a recorded voice
     */
    private function showNewVersion(WorkspaceEntity $workspace, array $row): bool
    {
        $user = is_string($row['created_by']) ? $this->users->ofId(new Id(Uuid::fromBytes($row['created_by'])->toString())) : $workspace->getOwner();
        $itemId = Uuid::fromBytes($row['deck_kb_item_id'])->toString();
        // Refused when the one who made the session may no longer read the presentation.
        $new = $this->publishedSlides($workspace, $user, $itemId);
        if ($new === null) {
            return false;
        }
        $cfg = WebinarSchedule::cleanConfig($row['webinar_config_json']);
        $workspaceId = (string) $workspace->getId();
        $pages = $this->readPages($new['bytes'], $new['title']);
        $before = $this->readPages($this->knowledge->readSlides($workspaceId, $itemId, $cfg['deck_version']), $new['title']);
        $shown = self::notesAndIds($row['shown_deck']);
        if (!self::onePageASlide($shown['ids'], count($before))) {
            $shown = ['notes' => [], 'ids' => []];
        }
        if (!self::onePageASlide($new['ids'], count($pages))) {
            $new = ['notes' => [], 'ids' => []] + $new;
        }

        $next = self::followScripts($cfg['deck_pages'], $before, $shown, $pages, $new);
        $toWrite = array_values(array_filter($pages, static fn(array $page): bool => array_key_exists($page['page'], $next) && $next[$page['page']]['speaker_script'] === null));
        $written = $toWrite === [] ? [] : $this->draftScriptsWithAi(
            $workspace,
            (string) $row['title'],
            (string) ($row['agent_name'] ?: 'Clara'),
            (string) ($row['language'] ?: 'fr'),
            (string) ($row['presenter_instructions'] ?? ''),
            $toWrite,
        );
        foreach ($toWrite as $page) {
            $n = $page['page'];
            $script = mb_substr(trim($written[$n]['speaker_script'] ?? ''), 0, 3500)
                ?: self::fallbackScript($page['title'], $page['extracted_text'], $n, count($pages), (string) ($row['language'] ?: 'fr'));
            $next[$n] = [
                'title' => mb_substr(trim($written[$n]['title'] ?? ''), 0, 180) ?: $page['title'],
                'speaker_script' => $script,
                'duration_sec' => WebinarSchedule::estimateDurationSec($script),
                'script_hash' => WebinarSchedule::scriptHash($script),
            ] + $next[$n];
        }

        $this->knowledge->keepSlides($workspaceId, $itemId, $new['version'], $new['bytes']);
        $hadVoice = array_filter(array_column($cfg['deck_pages'], 'audio_key')) !== [];
        // Saved meanwhile by someone: their change stays, and the next minute starts from it.
        $saved = $this->db->executeStatement(
            'UPDATE webinar SET webinar_config_json = ?, updated_at = ? WHERE id = ? AND deck_kb_item_id = ? AND updated_at = ?',
            [
                json_encode(WebinarSchedule::cleanConfig(['deck_pages' => array_values($next), 'deck_version' => $new['version']] + $cfg), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                $row['id'],
                $row['deck_kb_item_id'],
                $row['updated_at'],
            ],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );

        return $saved > 0 && $hadVoice;
    }

    /**
     * The script of the new slides from the one of the slides shown until now. A slide is found again by its id, else by
     * its text. A null script is one to write; a slide taken out of the session stays out.
     *
     * @param list<array<string,mixed>> $script The pages of the session, as they were edited
     * @param list<array{page:int,title:string,extracted_text:string}> $before
     * @param array{notes:list<string>,ids:list<string>} $shown
     * @param list<array{page:int,title:string,extracted_text:string}> $pages
     * @param array{notes:list<string>,ids:list<string>,...} $new
     * @return array<int,array<string,mixed>> By page
     */
    public static function followScripts(array $script, array $before, array $shown, array $pages, array $new): array
    {
        $edited = array_column($script, null, 'page');
        $texts = array_column($before, 'extracted_text', 'page');
        $next = [];
        foreach ($pages as $page) {
            $n = $page['page'];
            $id = $new['ids'][$n - 1] ?? '';
            $at = $id === '' ? false : array_search($id, $shown['ids'], true);
            $byText = ($id === '' || array_filter($shown['ids']) === []) && $page['extracted_text'] !== '';
            $was = $at !== false ? $at + 1 : ($byText ? array_search($page['extracted_text'], $texts, true) : false);
            $note = mb_substr($new['notes'][$n - 1] ?? '', 0, 3500);
            $fresh = ['speaker_script' => $note === '' ? null : $note, 'duration_sec' => WebinarSchedule::estimateDurationSec($note), 'script_hash' => WebinarSchedule::scriptHash($note)] + $page;
            if ($was === false) {
                $next[$n] = $fresh;
                continue;
            }
            $old = $edited[$was] ?? null;
            if ($old === null) {
                continue;
            }
            $said = (string) $old['speaker_script'];
            $oldNote = mb_substr($shown['notes'][$was - 1] ?? '', 0, 3500);
            $isNote = $oldNote !== '' && $said === $oldNote;
            $byHand = !$isNote && ($old['script_hash'] ?? '') !== WebinarSchedule::scriptHash($said);
            $same = $page['extracted_text'] === ($texts[$was] ?? null);
            if ($byHand || $said === $note || ($same && $note === '' && !$isNote)) {
                $next[$n] = ['page' => $n, 'extracted_text' => $page['extracted_text'], 'title' => $same ? $old['title'] : $page['title']] + $old;
            } else {
                $next[$n] = ['title' => $same ? $old['title'] : $page['title']] + $fresh;
            }
        }

        return $next;
    }

    /**
     * Reads raw PDF bytes for an already-authorized webinar context (public token room or workspace rehearsal).
     *
     * @param int $version The version of a presentation shown when it was chosen, 0 for a PDF
     * @return array{bytes:string,name:string}|null
     */
    public function readDeckPdf(string $workspaceId, string $deckKbItemId, int $version = 0): ?array
    {
        if (!Uuid::isValid($workspaceId) || !Uuid::isValid($deckKbItemId)) {
            return null;
        }
        try {
            if ($version > 0) {
                return [
                    'bytes' => $this->knowledge->readSlides($workspaceId, $deckKbItemId, $version),
                    'name' => 'presentation.pdf',
                ];
            }
            $workspace = $this->workspaces->ofId(new Id($workspaceId));
            $asset = $this->knowledge->readAssetBinary($workspace, $deckKbItemId, null);
            if (!str_contains(strtolower($asset['mime']), 'pdf') && !str_ends_with(strtolower($asset['name']), '.pdf')) {
                return null;
            }

            return [
                'bytes' => $asset['bytes'],
                'name' => $asset['name'] ?: 'presentation.pdf',
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Generates natural, spoken slide-by-slide webinar narration via unified `LlmGateway::ROLE_FAST`
     * (Anthropic direct + OpenRouter), falling back to OpenAI Chat Completions JSON mode if configured.
     *
     * @param list<array{page:int,title:string,extracted_text:string}> $pages
     * @return array<int,array{title:string,speaker_script:string,duration_sec:int}>
     */
    private function draftScriptsWithAi(
        WorkspaceEntity $workspace,
        string $webinarTitle,
        string $agentName,
        string $language,
        string $instructions,
        array $pages,
    ): array {
        if ($pages === []) {
            return [];
        }

        $langName = match (strtolower($language)) {
            'en' => 'English',
            'es' => 'Spanish',
            'de' => 'German',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'nl' => 'Dutch',
            default => 'French',
        };

        $slideSummaries = [];
        foreach ($pages as $p) {
            $excerpt = $p['extracted_text'] !== ''
                ? mb_substr($p['extracted_text'], 0, 700)
                : '(Visuel / couverture sans texte extrait)';
            $slideSummaries[] = "Slide {$p['page']} (titre indicatif: {$p['title']}):\n{$excerpt}";
        }

        $system = <<<SYS
You are {$agentName}, an engaging live webinar presenter preparing your spoken script for a slide deck titled "{$webinarTitle}".
Write exclusively in {$langName}.
Return STRICT JSON matching:
{"slides":[{"page":1,"title":"Short crisp slide title","speaker_script":"Natural spoken commentary (2 to 4 lively sentences, easy to read aloud, smooth transition to next slide, zero markdown bullets or stage directions)","duration_sec":40}]}
Cover EVERY slide number provided. Respect these extra presenter instructions if any: {$instructions}
SYS;
        $userContent = "Voici le contenu extrait des " . count($pages) . " slides du PDF :\n\n" . implode("\n\n---\n\n", $slideSummaries);

        $parsed = null;
        if ($this->llm !== null && $this->llm->isConfiguredFor($workspace, LlmGateway::ROLE_FAST)) {
            try {
                $deckSchema = [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'slides' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'page' => ['type' => 'integer'],
                                    'title' => ['type' => 'string'],
                                    'speaker_script' => ['type' => 'string'],
                                    'duration_sec' => ['type' => 'integer'],
                                ],
                                'required' => ['page', 'title', 'speaker_script', 'duration_sec'],
                            ],
                        ],
                    ],
                    'required' => ['slides'],
                ];
                $parsed = $this->llm->completeJson(
                    [['role' => 'user', 'content' => $userContent]],
                    $deckSchema,
                    [
                        'workspace' => $workspace,
                        'role' => LlmGateway::ROLE_FAST,
                        'system' => $system,
                        'max_tokens' => 4096,
                        'thinking' => ['type' => 'disabled'],
                    ],
                );
            } catch (Throwable) {
                $parsed = null;
            }
        }

        if (!is_array($parsed) || !is_array($parsed['slides'] ?? null)) {
            $key = trim((string) $this->apiKey);
            if ($key === '') {
                return [];
            }
            $payload = [
                'model' => WebinarBroadcastService::RESCUE_MODEL,
                'temperature' => 0.5,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $userContent],
                ],
            ];
            try {
                $req = $this->requests->createRequest('POST', rtrim($this->baseUrl, '/') . '/v1/chat/completions')
                    ->withHeader('Authorization', 'Bearer ' . $key)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
                $res = $this->http->withHttpsOnly()->withMaxDuration(45)->sendRequest($req);
                if ($res->getStatusCode() !== 200) {
                    return [];
                }
                $data = json_decode((string) $res->getBody(), true);
                $content = $data['choices'][0]['message']['content'] ?? null;
                $parsed = is_string($content) ? json_decode($content, true) : null;
            } catch (Throwable) {
                return [];
            }
        }

        if (!is_array($parsed) || !is_array($parsed['slides'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($parsed['slides'] as $s) {
            if (!is_array($s) || !isset($s['page']) || !is_numeric($s['page'])) {
                continue;
            }
            $pageNum = (int) $s['page'];
            $script = trim((string) ($s['speaker_script'] ?? ''));
            $title = trim((string) ($s['title'] ?? ''));
            if ($pageNum > 0 && $script !== '') {
                $out[$pageNum] = [
                    'title' => $title,
                    'speaker_script' => $script,
                    'duration_sec' => isset($s['duration_sec']) && is_numeric($s['duration_sec'])
                        ? (int) $s['duration_sec']
                        : WebinarSchedule::estimateDurationSec($script),
                ];
            }
        }

        return $out;
    }

    private static function inferSlideTitle(string $text, int $page, string $docTitle): string
    {
        if ($text !== '') {
            foreach (explode("\n", $text) as $line) {
                $clean = trim($line);
                if (mb_strlen($clean) >= 3) {
                    return mb_substr($clean, 0, 100);
                }
            }
        }

        return $page === 1 && trim($docTitle) !== ''
            ? mb_substr(trim($docTitle), 0, 100)
            : "Slide {$page}";
    }

    private static function fallbackScript(string $title, string $text, int $page, int $total, string $language): string
    {
        $isEn = strtolower($language) === 'en';
        $excerpt = '';
        if ($text !== '') {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn(string $l): bool => $l !== ''));
            $bodyLines = count($lines) > 1 ? array_slice($lines, 1, 4) : $lines;
            $excerpt = mb_substr(implode('. ', $bodyLines), 0, 420);
        }

        if ($page === 1) {
            return $isEn
                ? "Welcome everyone! Today we are walking through \"{$title}\". " . ($excerpt !== '' ? $excerpt : 'Feel free to drop your questions anytime in the Q&A panel.')
                : "Bienvenue à toutes et à tous ! Nous démarrons cette présentation sur « {$title} ». " . ($excerpt !== '' ? $excerpt : 'N’hésitez pas à poser vos questions au fil de la session.');
        }
        if ($page === $total) {
            return $isEn
                ? "To wrap up on \"{$title}\": " . ($excerpt !== '' ? $excerpt . ' ' : '') . 'Let us now open the floor for your live questions!'
                : "Pour conclure sur « {$title} » : " . ($excerpt !== '' ? $excerpt . ' ' : '') . 'Passons maintenant à vos questions en direct !';
        }

        return $isEn
            ? "Let us now look at \"{$title}\". " . ($excerpt !== '' ? $excerpt : 'Here are the key takeaways on this slide.')
            : "Passons maintenant à « {$title} ». " . ($excerpt !== '' ? $excerpt : 'Voici les points clés illustrés sur cette slide.');
    }
}
