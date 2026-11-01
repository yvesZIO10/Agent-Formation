'use strict';

/**
 * Return a stable cursor from the server page before client-side sorting.
 */
export function pageCursor(items = []) {
    const last = Array.isArray(items) ? items[items.length - 1] : null;
    return last?.id || null;
}

/**
 * Merge API pages without allowing retries or overlapping pages to duplicate rows.
 */
export function mergeById(current = [], incoming = []) {
    const result = [];
    const indexes = new Map();

    for (const item of [...(current || []), ...(incoming || [])]) {
        if (!item?.id) {
            continue;
        }

        const index = indexes.get(item.id);
        if (index === undefined) {
            indexes.set(item.id, result.length);
            result.push(item);
        } else {
            result[index] = { ...result[index], ...item };
        }
    }

    return result;
}

export function isTemporaryConversation(conversation) {
    const id = String(conversation?.id || '');

    return Boolean(conversation?.temporary || conversation?.is_temporary)
        || id.startsWith('tmp-')
        || /^conversation-\d+/.test(id);
}

/**
 * Temporary conversation identifiers must never be written to browser history.
 */
export function conversationPath(conversation, basePath = '/app/chat') {
    return isTemporaryConversation(conversation)
        ? basePath
        : `${basePath}/${conversation.id}`;
}

export function initialReasoningForModel(model) {
    const profile = model?.capabilities?.reasoning;

    return profile === true || profile?.mode === 'intrinsic';
}

export function reasoningEffortValues(model) {
    const configured = model?.capabilities?.reasoning?.effort?.options;
    const values = Array.isArray(configured)
        ? configured.filter(value => typeof value === 'string' && value.trim() !== '' && value !== 'none')
        : [];

    return [false, ...new Set(values)];
}

export function reasoningEffortIndex(model, reasoning) {
    const values = reasoningEffortValues(model);
    const index = values.findIndex(value => value === reasoning);

    return index >= 0 ? index : 0;
}

export function reasoningEffortProgress(model, reasoning) {
    const maximum = reasoningEffortValues(model).length - 1;

    return maximum > 0 ? (reasoningEffortIndex(model, reasoning) / maximum) * 100 : 0;
}

export function reasoningEffortValue(model, index) {
    const values = reasoningEffortValues(model);
    const normalized = Math.max(0, Math.min(Number(index) || 0, values.length - 1));

    return values[normalized] ?? false;
}

export function appendReasoningToFormData(data, reasoning) {
    if (reasoning) {
        data.append('reasoning', typeof reasoning === 'string' ? reasoning : true);
    }

    return data;
}

export function mergeConversationState(target, source) {
    if (!target || !source) {
        return target;
    }

    const existingMessages = target.messages || [];
    const existingMessagesLoaded = Boolean(target.messages_loaded);
    Object.assign(target, source);

    if (!source.messages_loaded && existingMessagesLoaded) {
        target.messages = existingMessages;
        target.messages_loaded = true;
    }

    return target;
}

export function createIdempotencyKey(cryptoApi = globalThis.crypto) {
    if (typeof cryptoApi?.randomUUID === 'function') {
        return cryptoApi.randomUUID();
    }

    const bytes = new Uint8Array(16);
    if (typeof cryptoApi?.getRandomValues === 'function') {
        cryptoApi.getRandomValues(bytes);
    } else {
        for (let index = 0; index < bytes.length; index++) {
            bytes[index] = Math.floor(Math.random() * 256);
        }
    }

    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, value => value.toString(16).padStart(2, '0'));

    return [
        hex.slice(0, 4).join(''),
        hex.slice(4, 6).join(''),
        hex.slice(6, 8).join(''),
        hex.slice(8, 10).join(''),
        hex.slice(10).join(''),
    ].join('-');
}

export function normalizeFinishPayload(payload) {
    if (!payload || typeof payload !== 'object') {
        return null;
    }

    const status = ['completed', 'failed', 'cancelled'].includes(payload.status)
        ? payload.status
        : null;

    if (!status) {
        return null;
    }

    return {
        status,
        runId: payload.run_id || null,
        conversationId: payload.conversation_id || null,
        messageId: payload.message_id || null,
        persisted: payload.persisted === true,
        retryable: payload.retryable === true,
        message: typeof payload.message === 'string' ? payload.message : null,
    };
}

export function selectMediaRecorderMimeType(MediaRecorderApi = globalThis.MediaRecorder) {
    if (!MediaRecorderApi) {
        return null;
    }

    const candidates = [
        'audio/webm;codecs=opus',
        'audio/webm',
        'audio/mp4',
        'audio/ogg;codecs=opus',
    ];

    if (typeof MediaRecorderApi.isTypeSupported !== 'function') {
        return '';
    }

    return candidates.find(type => MediaRecorderApi.isTypeSupported(type)) ?? '';
}

/**
 * Keep browser recordings in an OpenAI-supported upload format whenever
 * possible. Ogg is accepted by some MediaRecorder implementations but not by
 * the file transcription endpoint, so it still needs a WAV fallback.
 */
export function recordedAudioFileSpec(mimeType = '') {
    const normalized = String(mimeType || '').toLowerCase();

    if (normalized.startsWith('audio/webm') || normalized.startsWith('video/webm')) {
        return { extension: 'webm', mimeType: 'audio/webm', needsTranscoding: false };
    }

    if (normalized.startsWith('audio/mp4') || normalized.startsWith('video/mp4')) {
        return { extension: 'mp4', mimeType: 'audio/mp4', needsTranscoding: false };
    }

    return { extension: 'wav', mimeType: 'audio/wav', needsTranscoding: true };
}

export function sourceRetryDelay(attempt, baseDelay = 250) {
    const safeAttempt = Math.max(1, Math.min(Number(attempt) || 1, 3));
    return baseDelay * (2 ** (safeAttempt - 1));
}

/**
 * Tool calls/results are correlated only by the provider/backend call id.
 */
export function upsertToolPart(parts = [], data = {}) {
    const id = data.id ? String(data.id) : null;
    if (!id) {
        return { parts, part: null };
    }

    const index = parts.findIndex(part =>
        ['tool', 'tool_call'].includes(part?.type) && String(part.id || '') === id
    );

    const next = {
        type: 'tool_call',
        id,
        name: data.name || (index >= 0 ? parts[index].name : ''),
        params: data.params || (index >= 0 ? parts[index].params : {}),
        result: Object.prototype.hasOwnProperty.call(data, 'result')
            ? data.result
            : (index >= 0 ? parts[index].result : null),
    };
    next.state = next.result === null ? 'call' : 'result';

    if (index >= 0) {
        parts.splice(index, 1, { ...parts[index], ...next });
        return { parts, part: parts[index] };
    }

    parts.push(next);
    return { parts, part: next };
}
