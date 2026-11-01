import { describe, expect, it, vi } from 'vitest';
import {
    appendReasoningToFormData,
    conversationPath,
    createIdempotencyKey,
    initialReasoningForModel,
    isTemporaryConversation,
    mergeById,
    mergeConversationState,
    normalizeFinishPayload,
    pageCursor,
    reasoningEffortIndex,
    reasoningEffortProgress,
    reasoningEffortValue,
    reasoningEffortValues,
    recordedAudioFileSpec,
    selectMediaRecorderMimeType,
    sourceRetryDelay,
    upsertToolPart,
} from '../../resources/assets/js/app/chat-utils.js';

describe('chat pagination', () => {
    it('keeps the raw server cursor while deduplicating overlapping pages', () => {
        const first = [{ id: 'b', title: 'B' }, { id: 'a', title: 'A' }];
        const second = [{ id: 'a', title: 'A2' }, { id: 'c', title: 'C' }];

        expect(pageCursor(first)).toBe('a');
        expect(mergeById(first, second)).toEqual([
            { id: 'b', title: 'B' },
            { id: 'a', title: 'A2' },
            { id: 'c', title: 'C' },
        ]);
    });
});

describe('conversation history merging', () => {
    it('keeps loaded messages when a streamed update only carries metadata', () => {
        const messages = [{ id: 'message-1', parent_id: null }];
        const target = {
            id: 'conversation-1',
            title: 'Old title',
            messages,
            messages_loaded: true,
        };

        const merged = mergeConversationState(target, {
            id: 'conversation-1',
            title: 'Updated title',
            messages: [],
            messages_loaded: false,
        });

        expect(merged).toBe(target);
        expect(merged.title).toBe('Updated title');
        expect(merged.messages).toBe(messages);
        expect(merged.messages_loaded).toBe(true);
    });

    it('replaces messages when the incoming conversation is fully loaded', () => {
        const incomingMessages = [{ id: 'message-2', parent_id: null }];
        const target = {
            id: 'conversation-1',
            messages: [{ id: 'message-1', parent_id: null }],
            messages_loaded: true,
        };

        mergeConversationState(target, {
            id: 'conversation-1',
            messages: incomingMessages,
            messages_loaded: true,
        });

        expect(target.messages).toBe(incomingMessages);
        expect(target.messages_loaded).toBe(true);
    });
});

describe('chat reasoning defaults', () => {
    it('enables only intrinsic and legacy always-on profiles by default', () => {
        expect(initialReasoningForModel({
            capabilities: { reasoning: { mode: 'intrinsic' } },
        })).toBe(true);
        expect(initialReasoningForModel({
            capabilities: { reasoning: true },
        })).toBe(true);
        expect(initialReasoningForModel({
            capabilities: { reasoning: { mode: 'extended' } },
        })).toBe(false);
        expect(initialReasoningForModel({
            capabilities: { reasoning: { mode: 'optional' } },
        })).toBe(false);
        expect(initialReasoningForModel({ capabilities: {} })).toBe(false);
    });

    it('serializes the selected reasoning control for every message flow', () => {
        const effort = appendReasoningToFormData(new FormData(), 'high');
        const optional = appendReasoningToFormData(new FormData(), true);
        const disabled = appendReasoningToFormData(new FormData(), false);

        expect(effort.get('reasoning')).toBe('high');
        expect(optional.get('reasoning')).toBe('true');
        expect(disabled.has('reasoning')).toBe(false);
    });

    it('maps configured effort tiers to stable slider stops without changing backend values', () => {
        const model = {
            capabilities: {
                reasoning: {
                    mode: 'extended',
                    effort: {
                        options: ['minimal', 'low', 'medium', 'high', 'xhigh', 'max', 'high', 'none'],
                    },
                },
            },
        };

        expect(reasoningEffortValues(model)).toEqual([
            false,
            'minimal',
            'low',
            'medium',
            'high',
            'xhigh',
            'max',
        ]);
        expect(reasoningEffortIndex(model, 'high')).toBe(4);
        expect(reasoningEffortProgress(model, 'high')).toBeCloseTo(66.67, 1);
        expect(reasoningEffortValue(model, 5)).toBe('xhigh');
        expect(reasoningEffortValue(model, 99)).toBe('max');
        expect(reasoningEffortValue(model, -1)).toBe(false);
    });
});

describe('chat generation protocol', () => {
    it('normalizes only explicit terminal events', () => {
        expect(normalizeFinishPayload({
            status: 'completed',
            run_id: 'run-1',
            conversation_id: 'conversation-1',
            message_id: 'message-1',
            persisted: true,
        })).toEqual({
            status: 'completed',
            runId: 'run-1',
            conversationId: 'conversation-1',
            messageId: 'message-1',
            persisted: true,
            retryable: false,
            message: null,
        });
        expect(normalizeFinishPayload({ status: 'unknown' })).toBeNull();
        expect(normalizeFinishPayload(null)).toBeNull();
    });

    it('uses a UUID as the idempotency key when available', () => {
        const randomUUID = vi.fn(() => 'generation-uuid');
        expect(createIdempotencyKey({ randomUUID })).toBe('generation-uuid');
        expect(randomUUID).toHaveBeenCalledOnce();
    });

    it('keeps the fallback compatible with the backend UUID validator', () => {
        const getRandomValues = vi.fn(bytes => bytes.fill(0x2a));
        const key = createIdempotencyKey({ getRandomValues });

        expect(key).toMatch(
            /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
        );
        expect(getRandomValues).toHaveBeenCalledOnce();
    });

    it('recognizes both temporary resource fields', () => {
        expect(isTemporaryConversation({ is_temporary: true })).toBe(true);
        expect(isTemporaryConversation({ temporary: true })).toBe(true);
        expect(isTemporaryConversation({ id: 'tmp-conversation-1' })).toBe(true);
        expect(isTemporaryConversation({ id: 'persisted' })).toBe(false);
    });

    it('never exposes a temporary conversation id in the browser path', () => {
        expect(conversationPath({ id: 'temporary-id', is_temporary: true })).toBe('/app/chat');
        expect(conversationPath({ id: 'permanent-id', is_temporary: false })).toBe('/app/chat/permanent-id');
    });
});

describe('tool stream reducer', () => {
    it('correlates parallel calls only by backend id', () => {
        const parts = [];
        upsertToolPart(parts, { id: 'call-a', name: 'search', params: { q: 'same' } });
        upsertToolPart(parts, { id: 'call-b', name: 'search', params: { q: 'same' } });
        upsertToolPart(parts, { id: 'call-b', name: 'search', result: 'B' });

        expect(parts).toHaveLength(2);
        expect(parts[0].result).toBeNull();
        expect(parts[1].result).toBe('B');
        expect(upsertToolPart(parts, { name: 'search', result: 'ambiguous' }).part).toBeNull();
    });
});

describe('browser capability and queue helpers', () => {
    it('selects the first supported recorder MIME type', () => {
        const Recorder = {
            isTypeSupported: type => type === 'audio/ogg;codecs=opus',
        };
        expect(selectMediaRecorderMimeType(Recorder)).toBe('audio/ogg;codecs=opus');
        expect(selectMediaRecorderMimeType(null)).toBeNull();
    });

    it('uploads OpenAI-supported recorder formats without lossy browser transcoding', () => {
        expect(recordedAudioFileSpec('audio/webm;codecs=opus')).toEqual({
            extension: 'webm',
            mimeType: 'audio/webm',
            needsTranscoding: false,
        });
        expect(recordedAudioFileSpec('audio/mp4')).toEqual({
            extension: 'mp4',
            mimeType: 'audio/mp4',
            needsTranscoding: false,
        });
        expect(recordedAudioFileSpec('audio/ogg;codecs=opus')).toEqual({
            extension: 'wav',
            mimeType: 'audio/wav',
            needsTranscoding: true,
        });
    });

    it('bounds source retry backoff to three attempts', () => {
        expect(sourceRetryDelay(1)).toBe(250);
        expect(sourceRetryDelay(2)).toBe(500);
        expect(sourceRetryDelay(3)).toBe(1000);
        expect(sourceRetryDelay(99)).toBe(1000);
    });
});
