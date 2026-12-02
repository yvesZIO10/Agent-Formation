/**
 * Pure helpers for real-time live dictation:
 * - Safe prefix + live transcript merging (never duplicates or drops pre-typed text)
 * - Chronological OpenAI Realtime WebRTC transcription buffer (delta + completed items)
 * - Locale normalization for Web Speech API and backend STT
 */

/** Normalize internal whitespace while preserving intentional newlines in prefix. */
export function cleanDictatedText(raw) {
    return String(raw ?? '')
        .replace(/[\r\n]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

/**
 * Joins text that was already in the composer (`prefix`) with live dictated text (`dictated`).
 * Never overwrites `prefix` and avoids double spaces or awkward spacing after newlines.
 */
export function joinDictation(prefix, dictated) {
    const base = String(prefix ?? '');
    const spoken = cleanDictatedText(dictated);
    if (!spoken) {
        return base;
    }
    if (!base.trim()) {
        return spoken;
    }
    if (/[\s\n]$/.test(base)) {
        return `${base}${spoken}`;
    }
    return `${base} ${spoken}`;
}

/** Maps document language (e.g. "fr", "fr-FR", "en") to a BCP-47 tag for Web Speech API. */
export function localeForSpeechRecognition(docLang = 'fr') {
    const raw = String(docLang || 'fr').trim();
    if (/^[a-z]{2}[-_][a-z]{2}$/i.test(raw)) {
        const [lang, region] = raw.split(/[-_]/);
        return `${lang.toLowerCase()}-${region.toUpperCase()}`;
    }
    const short = raw.slice(0, 2).toLowerCase();
    return {
        fr: 'fr-FR',
        en: 'en-US',
        es: 'es-ES',
        de: 'de-DE',
        it: 'it-IT',
        pt: 'pt-PT',
    }[short] || 'fr-FR';
}

/** Extracts ISO-639-1 2-letter code for backend Whisper / OpenAI Realtime (`fr` default). */
export function shortLanguageCode(docLang = 'fr') {
    const short = String(docLang || 'fr').trim().slice(0, 2).toLowerCase();
    return /^[a-z]{2}$/.test(short) ? short : 'fr';
}

/** Detects non-transient billing, quota, or authentication failures from Realtime STT / Live APIs. */
export function isRealtimeQuotaOrAuthError(err) {
    if (!err) {
        return false;
    }
    const hay = typeof err === 'string'
        ? err
        : `${err.type || ''} ${err.code || ''} ${err.message || ''} ${err.status || ''}`;
    return /insufficient_quota|credit_balance_exhausted|no credits|billing|rate_limit|invalid_api_key|authentication|\b401\b|\b402\b|\b429\b/i.test(hay);
}

/**
 * Chronological transcript buffer for OpenAI Realtime WebRTC transcription events.
 * Preserves exact speech order even when `item_2` emits deltas before `item_1` finalizes.
 */
export function createRealtimeBuffer() {
    const order = [];
    const items = new Map();

    const register = (itemId, previousItemId = null) => {
        if (!itemId) {
            return null;
        }
        if (!items.has(itemId)) {
            items.set(itemId, { delta: '', final: null, done: false });
            if (previousItemId && order.includes(previousItemId)) {
                const pos = order.indexOf(previousItemId) + 1;
                order.splice(pos, 0, itemId);
            } else {
                order.push(itemId);
            }
        }
        return items.get(itemId);
    };

    const text = () => order
        .map((id) => {
            const entry = items.get(id);
            if (!entry) {
                return '';
            }
            return cleanDictatedText(entry.final !== null ? entry.final : entry.delta);
        })
        .filter(Boolean)
        .join(' ');

    const applyEvent = (event) => {
        if (!event || typeof event !== 'object') {
            return { changed: false, completed: false, failed: false, error: null, text: text() };
        }
        switch (event.type) {
            case 'input_audio_buffer.committed':
                register(event.item_id, event.previous_item_id || null);
                return { changed: false, completed: false, failed: false, error: null, text: text() };

            case 'conversation.item.input_audio_transcription.delta': {
                const entry = register(event.item_id);
                if (!entry || typeof event.delta !== 'string' || !event.delta) {
                    return { changed: false, completed: false, failed: false, error: null, text: text() };
                }
                entry.delta += event.delta;
                return { changed: true, completed: false, failed: false, error: null, text: text() };
            }

            case 'conversation.item.input_audio_transcription.completed': {
                const entry = register(event.item_id);
                if (!entry) {
                    return { changed: false, completed: true, failed: false, error: null, text: text() };
                }
                entry.final = cleanDictatedText(event.transcript);
                entry.done = true;
                return { changed: true, completed: true, failed: false, error: null, text: text() };
            }

            case 'conversation.item.input_audio_transcription.failed': {
                const entry = register(event.item_id);
                if (entry) {
                    entry.done = true;
                }
                return { changed: false, completed: true, failed: true, error: event.error || { message: 'transcription_failed' }, text: text() };
            }

            case 'error':
                return { changed: false, completed: false, failed: true, error: event.error || { message: 'realtime_error' }, text: text() };

            default:
                return { changed: false, completed: false, failed: false, error: null, text: text() };
        }
    };

    const hasPending = () => order.some((id) => {
        const entry = items.get(id);
        return entry && !entry.done;
    });

    return { applyEvent, text, hasPending };
}
