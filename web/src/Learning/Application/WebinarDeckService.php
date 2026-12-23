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
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Pdf\PdfText;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;
use Throwable;
use User\Domain\Entities\UserEntity;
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
        #[Inject('option.openai.api_key')]
        private ?string $apiKey = null,
        private string $baseUrl = 'https://api.openai.com',
        private string $pdfinfo = '/usr/bin/pdfinfo',
        #[Inject(LlmGateway::class)]
        private ?LlmGateway $llm = null,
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
        $asset = $presentation ?? $this->knowledge->readAssetBinary($workspace, $kbItemId);
        $isPdf = str_contains(strtolower($asset['mime']), 'pdf')
            || str_ends_with(strtolower($asset['name']), '.pdf');
        if (!$isPdf) {
            throw new InvalidArgumentException('Sélectionnez une présentation publiée ou un document au format PDF pour la scène de présentation.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'wbdeck_') . '.pdf';
        try {
            file_put_contents($tmp, $asset['bytes']);
            $extracted = $this->fileTexts->pdf($tmp);
            $byPage = [];
            $maxExtractedPage = 0;
            foreach ($extracted as $p) {
                $num = max(1, (int) $p['page']);
                $byPage[$num] = (string) $p['text'];
                $maxExtractedPage = max($maxExtractedPage, $num);
            }
            $totalPages = max($maxExtractedPage, $this->detectPdfPageCount($tmp));
            if ($totalPages <= 0) {
                $totalPages = 1;
            }
            $totalPages = min(WebinarSchedule::MAX_DECK_PAGES, $totalPages);
        } finally {
            @unlink($tmp);
            @unlink(substr($tmp, 0, -4));
        }

        $existingCfg = WebinarSchedule::cleanConfig($row['webinar_config_json'] ?? null);
        $existingByPage = [];
        foreach ($existingCfg['deck_pages'] as $ep) {
            $existingByPage[(int) $ep['page']] = $ep;
        }

        $rawPages = [];
        for ($n = 1; $n <= $totalPages; $n++) {
            $text = trim((string) ($byPage[$n] ?? ''));
            $fallbackTitle = self::inferSlideTitle($text, $n, (string) $asset['title']);
            $rawPages[] = [
                'page' => $n,
                'title' => $fallbackTitle,
                'extracted_text' => mb_substr($text, 0, 3500),
            ];
        }

        // The notes of the speaker are what the host says. A page made of several slides could not be told apart.
        $notes = $presentation !== null && min(WebinarSchedule::MAX_DECK_PAGES, count($presentation['notes'])) === $totalPages ? $presentation['notes'] : [];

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
     * @return array{bytes:string,mime:string,name:string,title:string,version:int,notes:list<string>}|null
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
        $design = $row['published_deck'] === null ? null : json_decode((string) $row['published_deck'], true);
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
            'notes' => array_map(
                static fn(mixed $slide): string => is_array($slide) && is_string($slide['notes'] ?? null) ? trim($slide['notes']) : '',
                is_array($design) && is_array($design['slides'] ?? null) ? array_values($design['slides']) : [],
            ),
        ];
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
            $asset = $this->knowledge->readAssetBinary($workspace, $deckKbItemId);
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

    /** Reads `Pages:` count via `pdfinfo` (poppler-utils) so image-only PDF pages are never skipped. */
    private function detectPdfPageCount(string $path): int
    {
        if (!is_executable($this->pdfinfo)) {
            return 0;
        }
        $proc = @proc_open([$this->pdfinfo, $path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return 0;
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        if (preg_match('/^Pages:\s+(\d+)/m', $stdout, $m) === 1) {
            return max(0, (int) $m[1]);
        }

        return 0;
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
                'model' => 'gpt-4o-mini',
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
