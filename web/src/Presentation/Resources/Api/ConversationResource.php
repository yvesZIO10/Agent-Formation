<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Conversation\Application\Tools\UpdateProgressTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationFolderEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use DateTimeInterface;

/**
 * A thread as the page shows it. Exposes text, Extended Thinking, web citations,
 * persisted server tools (web_search, web_fetch, code_execution), live progress steps,
 * client tool calls and files — identically on live SSE and full reload.
 */
final class ConversationResource
{
    /** @return array<string,mixed> */
    public static function summary(ConversationEntity $conversation): array
    {
        return [
            'id' => (string) $conversation->getId(),
            'title' => $conversation->getTitle(),
            'model' => $conversation->getModel(),
            'effort' => $conversation->getEffort(),
            'creation_mode' => $conversation->getCreationMode(),
            'execution_target' => $conversation->getExecutionTarget(),
            'aspect_ratio' => $conversation->getAspectRatio(),
            'target_duration_s' => $conversation->getTargetDurationS(),
            'folder_id' => $conversation->getFolder() === null ? null : (string) $conversation->getFolder()->getId(),
            'pinned' => $conversation->getPinnedAt() !== null,
            'created_at' => $conversation->getCreatedAt()->format(DateTimeInterface::ATOM),
            'updated_at' => $conversation->getUpdatedAt()->format(DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string,mixed> */
    public static function folder(ConversationFolderEntity $folder): array
    {
        return [
            'id' => (string) $folder->getId(),
            'name' => $folder->getName(),
            'description' => $folder->getDescription(),
            'instructions' => $folder->getInstructions(),
            'kb_item_ids' => $folder->getKbItemIds(),
            'pinned' => $folder->getPinnedAt() !== null,
            'created_at' => $folder->getCreatedAt()->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param list<ConversationMessageEntity> $messages
     * @param list<ConversationToolCallEntity> $calls
     * @param callable(ConversationToolCallEntity):array<string,mixed> $callView
     * @param callable(string):string $textSoFar The text written so far of an answer still streaming.
     * @param array<string,list<array<string,mixed>>> $files The files of each message, by its id.
     * @param (callable(string):string)|null $thinkingSoFar The thinking written so far while streaming.
     * @return array<string,mixed>
     */
    public static function thread(
        ConversationEntity $conversation,
        array $messages,
        array $calls,
        int $lastEvent,
        callable $callView,
        callable $textSoFar,
        array $files = [],
        ?callable $thinkingSoFar = null,
    ): array {
        $byMessage = [];
        foreach ($calls as $call) {
            $byMessage[(string) $call->getMessage()->getId()][] = $callView($call);
        }

        $visible = array_values(array_filter($messages, static fn(ConversationMessageEntity $m): bool => !$m->isToolResults()));
        $workspaceId = (string) $conversation->getWorkspace()->getId();
        $conversationId = (string) $conversation->getId();

        return [
            ...self::summary($conversation),
            'running' => $conversation->getTurnStartedAt() !== null,
            // A tab reads the events after this one: nothing shown twice, nothing missed.
            'last_event' => $lastEvent,
            'messages' => array_map(static function (ConversationMessageEntity $m) use ($byMessage, $files, $textSoFar, $thinkingSoFar, $workspaceId, $conversationId): array {
                $id = (string) $m->getId();
                $streaming = $m->getStatus() === MessageStatus::STREAMING;
                $blocks = $m->getContent();
                $meta = self::extractMetadata($blocks);
                $toolCalls = $byMessage[$id] ?? [];

                // Extract latest Antigravity-style progress snapshot from update_progress calls if any.
                $progress = null;
                foreach ($toolCalls as $tc) {
                    if (($tc['name'] ?? '') === 'update_progress' && is_array($tc['input'] ?? null)) {
                        $sanitized = UpdateProgressTool::sanitize($tc['input']);
                        if ($sanitized !== []) {
                            $progress = ($progress ?? []) + $sanitized;
                            if (isset($sanitized['focus'])) {
                                $progress['focus'] = $sanitized['focus'];
                            }
                            if (isset($sanitized['steps'])) {
                                $progress['steps'] = $sanitized['steps'];
                            }
                        }
                    }
                }

                // Append persisted Anthropic server tools (web_search, web_fetch, code_execution) to tool_calls for reload parity.
                if ($meta['server_tools'] !== []) {
                    $existingIds = array_column($toolCalls, 'tool_use_id');
                    foreach ($meta['server_tools'] as $st) {
                        if (!in_array($st['tool_use_id'], $existingIds, true)) {
                            $toolCalls[] = $st;
                        }
                    }
                }

                return [
                    'id' => $id,
                    'role' => $m->getRole()->value,
                    'status' => $m->getStatus()->value,
                    'model' => $m->getModel(),
                    'text' => $streaming
                        ? $textSoFar($id)
                        : implode('', array_map(
                            static fn(array $block): string => ($block['type'] ?? '') === 'text' ? (string) ($block['text'] ?? '') : '',
                            $blocks,
                        )),
                    'thinking' => $streaming
                        ? ($thinkingSoFar !== null ? $thinkingSoFar($id) : '')
                        : $meta['thinking'],
                    'citations' => $meta['citations'],
                    'compacted' => $meta['compacted'],
                    'generated_files' => self::generatedFileViews($workspaceId, $conversationId, $meta['generated_files']),
                    'progress' => $progress,
                    'tool_calls' => $toolCalls,
                    'files' => $files[$id] ?? [],
                    'feedback' => $m->getFeedback(),
                    // Written by the platform when the agent finishes (ConversationTurns::note): no model wrote it.
                    'note' => $m->getRole() === MessageRole::ASSISTANT && $m->getModel() === null && $m->getStatus() === MessageStatus::COMPLETE,
                    'created_at' => $m->getCreatedAt()->format(DateTimeInterface::ATOM),
                    'duration_s' => $m->getDuration(),
                ];
            }, $visible),
        ];
    }

    /**
     * Extracts thinking, web citations, persisted server tools, sandbox generated files and compaction marker.
     * Shared by ConversationResource::thread() and ConversationTurns (live SSE `message-meta`).
     *
     * @param list<array<string,mixed>> $blocks
     * @return array{thinking: string, citations: list<array{url: string, title: string, domain: string, cited_text: string}>, server_tools: list<array<string,mixed>>, generated_files: list<array{file_id: string, filename: string, mime_type: string}>, compacted: bool}
     */
    public static function extractMetadata(array $blocks): array
    {
        $thinkingParts = [];
        $citationsByUrl = [];
        $serverToolsById = [];
        $generatedFilesById = [];
        $compacted = false;

        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'thinking' && is_string($block['thinking'] ?? null) && trim($block['thinking']) !== '') {
                $thinkingParts[] = trim($block['thinking']);
            } elseif ($type === 'compaction') {
                $compacted = true;
            } elseif ($type === 'text' && is_array($block['citations'] ?? null)) {
                foreach ($block['citations'] as $cit) {
                    if (!is_array($cit)) {
                        continue;
                    }
                    $url = trim((string) ($cit['url'] ?? ''));
                    if ($url === '' || !preg_match('#^https?://#i', $url)) {
                        continue;
                    }
                    if (!isset($citationsByUrl[$url])) {
                        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
                        $domain = preg_replace('/^www\./i', '', $host) ?: $host;
                        $citationsByUrl[$url] = [
                            'url' => $url,
                            'title' => trim((string) ($cit['title'] ?? '')) ?: $domain,
                            'domain' => $domain,
                            'cited_text' => mb_substr(trim((string) ($cit['cited_text'] ?? '')), 0, 220),
                        ];
                    }
                }
            } elseif ($type === 'server_tool_use') {
                $id = (string) ($block['id'] ?? '');
                $name = (string) ($block['name'] ?? '');
                if ($id !== '' && $name !== '') {
                    $serverToolsById[$id] = [
                        'tool_use_id' => $id,
                        'name' => $name,
                        'input' => is_array($block['input'] ?? null) ? $block['input'] : [],
                        'status' => 'done',
                        'result' => [],
                        'confirm' => false,
                        'server' => true,
                    ];
                }
            } elseif (str_ends_with($type, '_tool_result') && isset($block['tool_use_id'])) {
                $id = (string) $block['tool_use_id'];
                $summary = self::summarizeServerToolResult($type, $block['content'] ?? null);
                if (isset($serverToolsById[$id])) {
                    $serverToolsById[$id]['result'] = $summary;
                }
                if (str_contains($type, 'code_execution') && is_array($block['content'] ?? null)) {
                    $items = is_array($block['content']['content'] ?? null) ? $block['content']['content'] : [];
                    foreach ($items as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $fid = is_string($entry['file_id'] ?? null) ? trim($entry['file_id']) : '';
                        if ($fid !== '' && preg_match('/\Afile_[A-Za-z0-9_-]{8,96}\z/', $fid) === 1 && !isset($generatedFilesById[$fid])) {
                            $generatedFilesById[$fid] = [
                                'file_id' => $fid,
                                'filename' => is_string($entry['filename'] ?? null) ? trim($entry['filename']) : '',
                                'mime_type' => is_string($entry['mime_type'] ?? null) ? trim($entry['mime_type']) : '',
                            ];
                        }
                    }
                }
                // Also harvest web_search result links if no explicit inline citations were emitted.
                if ($type === 'web_search_tool_result' && is_array($block['content'] ?? null)) {
                    foreach ($block['content'] as $entry) {
                        if (!is_array($entry) || ($entry['type'] ?? '') !== 'web_search_result') {
                            continue;
                        }
                        $url = trim((string) ($entry['url'] ?? ''));
                        if ($url !== '' && preg_match('#^https?://#i', $url) && !isset($citationsByUrl[$url])) {
                            $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
                            $domain = preg_replace('/^www\./i', '', $host) ?: $host;
                            $citationsByUrl[$url] = [
                                'url' => $url,
                                'title' => trim((string) ($entry['title'] ?? '')) ?: $domain,
                                'domain' => $domain,
                                'cited_text' => '',
                            ];
                        }
                    }
                }
            }
        }

        return [
            'thinking' => implode("\n\n", $thinkingParts),
            'citations' => array_slice(array_values($citationsByUrl), 0, 12),
            'server_tools' => array_values($serverToolsById),
            'generated_files' => array_slice(array_values($generatedFilesById), 0, 12),
            'compacted' => $compacted,
        ];
    }

    /**
     * Maps extracted Anthropic sandbox `file_id` entries to workspace-scoped proxy URLs.
     *
     * @param list<array{file_id: string, filename: string, mime_type: string}> $files
     * @return list<array{file_id: string, filename: string, mime_type: string, url: string, download_url: string}>
     */
    public static function generatedFileViews(string $workspaceId, string $conversationId, array $files): array
    {
        return array_map(
            static fn(array $f): array => [
                'file_id' => $f['file_id'],
                'filename' => $f['filename'],
                'mime_type' => $f['mime_type'],
                'url' => "/api/workspaces/{$workspaceId}/conversations/{$conversationId}/generated-files/{$f['file_id']}",
                'download_url' => "/api/workspaces/{$workspaceId}/conversations/{$conversationId}/generated-files/{$f['file_id']}?download=1",
            ],
            $files,
        );
    }

    /** @return array<string,mixed> */
    private static function summarizeServerToolResult(string $type, mixed $content): array
    {
        if ($type === 'web_search_tool_result' && is_array($content)) {
            $results = [];
            foreach ($content as $entry) {
                if (is_array($entry) && ($entry['type'] ?? '') === 'web_search_result' && is_string($entry['url'] ?? null)) {
                    $results[] = [
                        'title' => (string) ($entry['title'] ?? ''),
                        'url' => (string) $entry['url'],
                    ];
                }
            }

            return ['count' => count($results), 'results' => array_slice($results, 0, 6)];
        }
        if ($type === 'web_fetch_tool_result' && is_array($content)) {
            $url = (string) ($content['url'] ?? '');

            return $url !== '' ? ['url' => $url] : [];
        }
        if (str_contains($type, 'code_execution') && is_array($content)) {
            $stdout = is_string($content['stdout'] ?? null) ? mb_substr($content['stdout'], 0, 1200) : '';
            $stderr = is_string($content['stderr'] ?? null) ? mb_substr($content['stderr'], 0, 400) : '';
            $code = $content['return_code'] ?? null;

            return array_filter([
                'return_code' => $code,
                'stdout' => $stdout !== '' ? $stdout : null,
                'stderr' => $stderr !== '' ? $stderr : null,
            ], static fn($v): bool => $v !== null);
        }

        return [];
    }
}
