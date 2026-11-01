'use strict';

import Alpine from 'alpinejs';
import { __ } from '../base/translate';

/**
 * Numbers for the details panel's Insights section.
 *
 * Everything here is derived from payloads the client already holds — a
 * library item carries `cost`, `model`, `params` and timestamps, and each
 * message from MessageResource carries its own `model` and `cost`. Nothing in
 * the panel needs a request of its own.
 *
 * Kept as pure functions so they can be read straight from Twig expressions
 * through the `$insights` magic, the way `$itemState` is used.
 */

/** Sum a numeric field over a list, tolerating nulls from in-flight items. */
function sum(items, field) {
    return items.reduce((total, item) => total + (Number(item?.[field]) || 0), 0);
}

/**
 * Credits are fractional and float addition shows it — 5.159999999999999 is
 * not something to put on screen. Two decimals matches <x-credit>.
 */
export function round(value, precision = 2) {
    const factor = 10 ** precision;
    return Math.round((Number(value) || 0) * factor) / factor;
}

export function totalCredits(messages = []) {
    return round(sum(messages, 'cost'));
}

/** Assistant turns only: a user message costs nothing, and would skew the mean. */
export function replies(messages = []) {
    return messages.filter(m => m?.role === 'assistant');
}

export function avgCreditsPerReply(messages = []) {
    const answers = replies(messages);

    if (answers.length === 0) {
        return 0;
    }

    return round(sum(answers, 'cost') / answers.length);
}

export function fileCount(messages = []) {
    return messages.reduce((total, m) => total + (m?.files?.length || 0), 0);
}

/**
 * Credit spend grouped by the model that earned it, biggest first.
 *
 * `percent` is of total spend, not of message count — the design's bars are
 * about where the credits went. When nothing has cost anything yet (a thread
 * of free-tier replies) the bars would all be NaN, so they fall back to an
 * even split rather than disappearing.
 */
export function byModel(messages = []) {
    const answers = replies(messages);
    const groups = new Map();

    for (const message of answers) {
        const model = message.model || null;

        if (!model) {
            continue;
        }

        const group = groups.get(model) || { model: model, count: 0, cost: 0 };

        group.count += 1;
        group.cost += Number(message.cost) || 0;

        groups.set(model, group);
    }

    const rows = [...groups.values()];
    const total = rows.reduce((t, row) => t + row.cost, 0);

    return rows
        .map(row => ({
            ...row,
            cost: round(row.cost),
            percent: total > 0
                ? Math.round((row.cost / total) * 100)
                : Math.round(100 / rows.length),
        }))
        .sort((a, b) => b.cost - a.cost);
}

/** Rough but honest: whitespace-separated runs, HTML stripped first. */
export function wordCount(content) {
    const text = String(content || '')
        .replace(/<[^>]*>/g, ' ')
        .trim();

    return text ? text.split(/\s+/).length : 0;
}

export function charCount(content) {
    return String(content || '').replace(/<[^>]*>/g, '').length;
}

export function lineCount(content) {
    const text = String(content || '');
    return text ? text.split(/\r\n|\r|\n/).length : 0;
}

/**
 * Seconds as m:ss (or h:mm:ss past an hour). Transcriptions report a float,
 * which is not something to put in front of a reader.
 */
export function duration(seconds) {
    const total = Math.round(Number(seconds) || 0);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    const pad = n => String(n).padStart(2, '0');

    return h > 0 ? `${h}:${pad(m)}:${pad(s)}` : `${m}:${pad(s)}`;
}

/**
 * Keys that have no place in the settings list. The prompt and its negative
 * get sections of their own, input media renders as thumbnails, `model` is
 * already a row further down, and `preset` is provenance rather than a
 * setting. `callback_url` only shows up on older records, where a provider
 * stored its own request body -- it is plumbing, not something anyone chose.
 */
const HIDDEN_PARAMS = [
    'prompt',
    'negative_prompt',
    'images',
    'frames',
    'preset',
    'model',
    'callback_url',
];

/** `generate_audio` reads better as "Generate audio" than as itself. */
function humanise(key) {
    return String(key)
        .replace(/[_-]+/g, ' ')
        .replace(/^./, char => char.toUpperCase());
}

/**
 * A value as the user chose it, not as it went over the wire. The model card
 * knows that `1024x1792` was labelled "Portrait", so prefer its label.
 *
 * Multipart form data has no types, so booleans arrive as the strings 'true'
 * and 'false' and are translated back.
 */
function formatParam(value, card) {
    if (typeof value === 'boolean') {
        return value ? __('Yes') : __('No');
    }

    if (value === 'true') {
        return __('Yes');
    }

    if (value === 'false') {
        return __('No');
    }

    const option = (card?.options || []).find(o => o.value == value);

    if (option) {
        return option.label;
    }

    return Array.isArray(value) ? value.join(', ') : String(value);
}

/**
 * Every setting a generation was submitted with, ready to render.
 *
 * Driven by the selected model's card rather than a list in the template: the
 * card supplies the human label and the option labels, and anything it does
 * not declare still shows up under a humanised key. A new model with a new
 * param therefore needs no change here or in Twig.
 *
 * `adapter` is passed in rather than looked up so this stays a pure function --
 * Imagine and Video already hold the whole registry, so `findAdapter(item.model)`
 * costs them nothing.
 */
export function generationParams(item, adapter = null) {
    const params = item?.params || {};
    const cards = adapter?.model?.config?.params || [];

    // Card order first, so the panel reads in the same order as the composer.
    const keys = [
        ...cards.map(card => card.key).filter(key => key in params),
        ...Object.keys(params).filter(key => !cards.some(c => c.key === key)),
    ];

    return keys
        .filter(key => !HIDDEN_PARAMS.includes(key))
        .map(key => {
            const value = params[key];

            // Nothing to say, or nothing a row can say: objects only turn up
            // on older records that stored a provider's request body.
            if (
                value === null
                || value === undefined
                || value === ''
                || (typeof value === 'object' && !Array.isArray(value))
            ) {
                return null;
            }

            const card = cards.find(c => c.key === key);

            return {
                key,
                label: card?.label || humanise(key),
                value: formatParam(value, card),
            };
        })
        .filter(Boolean);
}

/**
 * Exposes the helpers to Twig expressions as `$insights`, e.g.
 * `x-text="$insights.avgCreditsPerReply(messages)"`.
 */
export function initInsights() {
    Alpine.magic('insights', () => ({
        round,
        totalCredits,
        replies,
        avgCreditsPerReply,
        fileCount,
        byModel,
        wordCount,
        charCount,
        lineCount,
        duration,
        generationParams,
    }));
}
