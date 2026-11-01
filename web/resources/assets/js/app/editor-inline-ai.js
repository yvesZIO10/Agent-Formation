'use strict';

/**
 * Normalize legacy Chunk events and the structured stream-part protocol used
 * by current completion providers.
 */
export function inlineAiStreamDelta(event, rawData = '') {
    if (!['token', 'reasoning-token', 'text-delta', 'reasoning-delta'].includes(event)) {
        return '';
    }

    let payload;
    try {
        payload = JSON.parse(rawData || '{}');
    } catch {
        return '';
    }

    if (event === 'token' || event === 'reasoning-token') {
        return typeof payload?.data === 'string' ? payload.data : '';
    }

    return typeof payload?.delta === 'string' ? payload.delta : '';
}

/** The model's answer without the fences and "Here is…" it sometimes wraps it in. */
export function normalizeInlineAiOutput(value = '') {
    let text = String(value || '').replace(/\r\n/g, '\n').trim();

    text = text.replace(/^```(?:markdown|md|text)?\s*\n([\s\S]*?)\n```$/i, '$1').trim();
    text = text.replace(/^(?:contenu|content|result|résultat|reponse|réponse|texte|output)\s*:\s*/i, '').trimStart();
    text = text.replace(/^(?:voici|here is|here's)\s+(?:le\s+)?(?:texte|contenu|résultat|result|content)\s*:?\s*/i, '').trimStart();
    text = text.replace(/^(?:voici|here is|here's)[^\n:]{0,120}:\s*/i, '').trimStart();

    if (/^(?:contenu|content|result|résultat|reponse|réponse|texte|output)\s*:?\s*$/i.test(text)) {
        return '';
    }

    return text;
}
