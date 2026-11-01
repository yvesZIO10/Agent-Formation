<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Application\Services\ReasoningSummaryFormatter;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MessageRole;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class MessageResource implements JsonSerializable
{
    private const WORKSPACE_KNOWLEDGE_TOOL = 'search_workspace_knowledge';

    use Traits\TwigResource;

    public function __construct(
        private MessageEntity $message,
        private array $extend = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $res = $this->message;
        $items = [];
        $files = iterator_to_array($res->getFiles());
        $fileIds = array_map(
            static fn($file): string => (string) $file->getId(),
            $files
        );

        // Every kind the chat can generate, so a turn's output survives a
        // reload whatever it was. An unmapped kind is skipped rather than
        // fatal -- a message referencing something the client cannot draw is
        // not a reason to fail the whole response.
        foreach ($res->getLibraryItems() as $item) {
            match (true) {
                $item instanceof ImageEntity
                    && !$this->isAttachedImageItem($item, $fileIds) =>
                $items[] = new ImageResource($item),

                $item instanceof VideoEntity =>
                $items[] = new VideoResource($item),

                $item instanceof SpeechEntity =>
                $items[] = new SpeechResource($item),

                $item instanceof TranscriptionEntity =>
                $items[] = new TranscriptionResource($item),

                $item instanceof CompositionEntity =>
                $items[] = new CompositionResource($item),

                $item instanceof DocumentEntity =>
                $items[] = new DocumentResource($item),

                default => null,
            };
        }

        $parts = $res->getParts()->toArray();
        $parts = array_values(array_filter(
            $parts,
            static fn(array $part): bool => ($part['type'] ?? null) !== 'text'
                || trim((string) ($part['text'] ?? $part['content'] ?? '')) !== ''
        ));
        if ($parts === []) {
            $parts = $this->parseContentParts($res->getContent());
        }

        // Historical rows or alternate producers may retain the internal tool
        // payload. The browser only needs the trace; approved answer text and
        // independently generated source cards remain separate parts.
        $hasWorkspaceKnowledgeTool = false;
        foreach ($parts as &$part) {
            if (($part['type'] ?? null) === 'tool'
                && ($part['name'] ?? null) === self::WORKSPACE_KNOWLEDGE_TOOL
            ) {
                $hasWorkspaceKnowledgeTool = true;
                $part['params'] = [];
                $part['result'] = null;
            }
        }
        unset($part);
        $parts = $this->withGeneratedFileNarrative($res, $parts);
        // A tool-only legacy message must not fall back to its raw <tool> JSON.
        $textOnly = $this->extractTextContent($parts)
            ?? ($hasWorkspaceKnowledgeTool ? null : $res->getText());

        $data = [
            'object' => 'message',
            'id' => $res->getId(),
            'model' => $res->getModel(),
            'role' => $res->getRole(),
            'content' => $textOnly,
            'parts' => $parts,
            'quote' => $res->getQuote(),
            'comments' => $res->getComments(),
            'cost' => $res->getCost(),
            'created_at' => new DateTimeResource($res->getCreatedAt()),

            'assistant' => $res->getAssistant()
                ? new AssistantResource($res->getAssistant()) : null,

            // Les réponses des anciens assistants en mode agent gardent leur
            // travail affiché ; aucune nouvelle ne porte cette méta.
            'agent' => self::agentView($res->getMeta('agent')),
            'input_labels' => array_values(array_filter((array) $res->getMeta('agent_input_labels'), 'is_string')),

            'parent_id' => $res->getParent()
                ? $res->getParent()->getId() : null,

            'user' => $res->getUser()
                ? new UserResource($res->getUser()) : null,

            'files' => array_map(
                fn($f) => match (true) {
                    $f instanceof ImageFileEntity =>
                    new ImageFileResource(
                        $f,
                        '/api/library/conversations/'
                            . $res->getConversation()->getId()
                            . '/files/' . $f->getId() . '/content'
                    ),

                    default => new FileResource(
                        $f,
                        '/api/library/conversations/'
                            . $res->getConversation()->getId()
                            . '/files/' . $f->getId() . '/content'
                    ),
                },
                $files
            ),

            'speech' => $res->getSpeechFile()
                ? new FileResource(
                    $res->getSpeechFile(),
                    '/api/library/conversations/'
                        . $res->getConversation()->getId()
                        . '/files/' . $res->getSpeechFile()->getId() . '/content'
                ) : null,

            'items' => $items,
            'conversation' => $res->getConversation()->getId(),
        ];

        if (in_array('conversation', $this->extend)) {
            $data['conversation'] = new ConversationResource(
                $res->getConversation()
            );
        }

        if (in_array('meta', $this->extend, true)) {
            $data['meta'] = $res->getMeta();
        }

        return $data;
    }

    /** Ce que le navigateur voit du travail d'un ancien tour agent : jamais les sources ni un montant. */
    private static function agentView(mixed $agent): ?array
    {
        if (!is_array($agent) || !isset($agent['state'])) {
            return null;
        }

        $view = ['state' => (string) $agent['state']];
        // Une suite ne porte pas d'identifiant : son panneau n'ouvre pas une
        // seconde vue du même travail.
        if (isset($agent['mission_id']) && $view['state'] !== 'continued') {
            $view['mission_id'] = (string) $agent['mission_id'];
        }
        $view['documents'] = array_values(array_filter(
            is_array($agent['document_labels'] ?? null) ? $agent['document_labels'] : [],
            static fn(mixed $label): bool => is_string($label) && $label !== ''
        ));
        if (isset($agent['running_before']) && is_string($agent['running_before'])) {
            $view['running_before'] = $agent['running_before'];
        }
        if (isset($agent['reason'])) {
            $view['reason'] = (string) $agent['reason'];
            $view['message'] = __('This work couldn’t be completed.');
        }

        return $view;
    }

    /**
     * When generate_media produces the image synchronously, the output file is
     * attached to the message. Hide the matching Studio library item in chat so
     * the user sees the actual image, not a link that looks like generation.
     *
     * @param string[] $fileIds
     */
    private function isAttachedImageItem(ImageEntity $item, array $fileIds): bool
    {
        $output = $item->getOutputFile();

        return $output !== null && in_array((string) $output->getId(), $fileIds, true);
    }

    /**
     * Parse content with <think> and <tool> tags into a structured parts array.
     *
     * Tool params are intentionally matched greedily because legacy messages can
     * contain apostrophes inside the JSON payload (for example French text such
     * as l'action), while the attribute itself is wrapped in single quotes.
     *
     * @return array<int,array<string,mixed>>
     */
    private function parseContentParts(Content $content): array
    {
        $raw = $content->value;

        if ($raw === null || trim($raw) === '') {
            return [];
        }

        if (strpos($raw, '<think') === false && strpos($raw, '<tool') === false) {
            return [['type' => 'text', 'text' => $raw]];
        }

        $parts = [];
        $pattern = '/<(think|tool)\b([^>]*)>(.*?)<\/\1>/su';
        $offset = 0;

        if (preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $matchStart = $match[0][1];
                $matchLength = strlen($match[0][0]);

                if ($matchStart > $offset) {
                    $textBefore = substr($raw, $offset, $matchStart - $offset);
                    $this->appendResidualParts($parts, $textBefore);
                }

                $tagType = $match[1][0];
                $attributes = trim($match[2][0]);
                $innerContent = $match[3][0];

                if ($tagType === 'think') {
                    $explicitSummary = $this->extractAttribute($attributes, 'summary');

                    if (trim($innerContent) !== '') {
                        $summary = ReasoningSummaryFormatter::summarize(
                            $explicitSummary ?: $innerContent
                        );

                        $parts[] = [
                            'type' => 'reasoning',
                            'text' => $innerContent,
                            'sections' => [[
                                'title' => $summary,
                                'text' => $innerContent,
                            ]],
                        ];
                    }
                } elseif ($tagType === 'tool') {
                    $name = $this->extractAttribute($attributes, 'name') ?? '';
                    $params = $this->extractToolParams($attributes);

                        $parts[] = [
                            'type' => 'tool',
                            'id' => 'legacy-tool-' . count($parts),
                            'name' => $name,
                            'params' => $params,
                            'state' => 'result',
                            'result' => $innerContent,
                        ];
                }

                $offset = $matchStart + $matchLength;
            }
        }

        if ($offset < strlen($raw)) {
            $remaining = substr($raw, $offset);
            $this->appendResidualParts($parts, $remaining);
        }

        return $parts;
    }

    /**
     * @param array<int,array<string,mixed>> $parts
     */
    private function appendResidualParts(array &$parts, string $text): void
    {
        $text = $this->cleanResidualToolMarkup($text);

        if (trim($text) === '') {
            return;
        }

        if (
            !preg_match(
                '/<(think|tool)\b([^>]*)>(.*)$/su',
                $text,
                $match,
                PREG_OFFSET_CAPTURE
            )
        ) {
            $parts[] = ['type' => 'text', 'text' => $text];
            return;
        }

        $matchStart = $match[0][1];
        if ($matchStart > 0) {
            $before = substr($text, 0, $matchStart);
            $before = $this->cleanResidualToolMarkup($before);
            if (trim($before) !== '') {
                $parts[] = ['type' => 'text', 'text' => $before];
            }
        }

        $tagType = $match[1][0];
        $attributes = trim($match[2][0]);
        $innerContent = $match[3][0] ?? '';

        if ($tagType === 'think' && trim($innerContent) !== '') {
            $summary = $this->extractAttribute($attributes, 'summary')
                ?: $innerContent;
            $summary = ReasoningSummaryFormatter::summarize($summary);

            $parts[] = [
                'type' => 'reasoning',
                'text' => $innerContent,
                'sections' => [[
                    'title' => $summary,
                    'text' => $innerContent,
                ]],
            ];
            return;
        }

        if ($tagType === 'tool') {
            $parts[] = [
                'type' => 'tool',
                'id' => 'legacy-tool-' . count($parts),
                'name' => $this->extractAttribute($attributes, 'name') ?? '',
                'params' => $this->extractToolParams($attributes),
                'state' => 'call',
                'result' => null,
            ];
        }
    }

    private function cleanResidualToolMarkup(string $text): string
    {
        return preg_replace('/<\/(?:tool|think)>/iu', '', $text) ?? $text;
    }

    private function extractAttribute(string $attributes, string $name): ?string
    {
        $pattern = sprintf('/\b%s="([^"]*)"/su', preg_quote($name, '/'));
        if (preg_match($pattern, $attributes, $matches)) {
            return $matches[1];
        }

        $pattern = sprintf("/\b%s='([^']*)'/su", preg_quote($name, '/'));
        if (preg_match($pattern, $attributes, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Legacy tool tags store params as the last attribute in the opening tag.
     * We keep the regex greedy so embedded apostrophes stay inside the JSON.
     *
     * @return array<string,mixed>
     */
    private function extractToolParams(string $attributes): array
    {
        $attributes = trim($attributes);
        $json = null;

        if (preg_match("/\bparams='(.*)'\s*$/su", $attributes, $matches)) {
            $json = $matches[1];
        } elseif (preg_match('/\bparams="(.*)"\s*$/su', $attributes, $matches)) {
            $json = $matches[1];
        }

        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode(
            html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            true
        );

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Concatenate only the text parts (excluding thinking) for backward compat.
     */
    private function extractTextContent(array $parts): ?string
    {
        $textParts = array_filter(
            $parts,
            fn(array $part): bool => ($part['type'] ?? null) === 'text'
        );

        if (empty($textParts)) {
            return null;
        }

        $content = implode('', array_map(
            fn(array $part): string => (string) ($part['text'] ?? $part['content'] ?? ''),
            $textParts
        ));

        return trim($content) !== '' ? $content : null;
    }

    /**
     * Provide a friendly fallback when the assistant only produced a file.
     *
     * @param array<int,array<string,mixed>> $parts
     * @return array<int,array<string,mixed>>
     */
    private function withGeneratedFileNarrative(
        MessageEntity $message,
        array $parts
    ): array {
        if ($message->getRole() !== MessageRole::ASSISTANT) {
            return $parts;
        }

        if ($this->extractTextContent($parts) !== null) {
            return $parts;
        }

        $files = array_values(array_filter(
            iterator_to_array($message->getFiles()),
            fn($file) => $file instanceof FileEntity && !$file instanceof ImageFileEntity
        ));

        if ($files === []) {
            return $parts;
        }

        $parts[] = [
            'type' => 'text',
            'text' => $this->buildGeneratedFileNarrative($files),
        ];

        return $parts;
    }

    /**
     * @param array<int,FileEntity> $files
     */
    private function buildGeneratedFileNarrative(array $files): string
    {
        if (count($files) > 1) {
            return 'Your files are ready. They are attached to this message and available to download.';
        }

        $file = $files[0];

        $intro = match (strtolower($file->getExtension())) {
            'pdf' => 'Your PDF is ready.',
            'docx' => 'Your Word document is ready.',
            'xlsx' => 'Your spreadsheet is ready.',
            'csv' => 'Your CSV export is ready.',
            'json' => 'Your JSON file is ready.',
            'xml' => 'Your XML file is ready.',
            'md', 'markdown' => 'Your Markdown document is ready.',
            'html' => 'Your HTML document is ready.',
            default => 'Your file is ready.',
        };

        return $intro . ' It is attached to this message and available to download.';
    }
}
