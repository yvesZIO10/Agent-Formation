'use strict';

import '../../css/editor.css';
import '../../css/chat-narrow.css';
import '../../css/code.css';
import Alpine from 'alpinejs';
import { EventSourceParserStream } from 'eventsource-parser/stream';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { BlockEditor } from './block-editor';
import { AssetNode, ASSET_BLOCK, assetBlockData, assetMarkdown, assetStoredData, nativeBlocksForAsset } from './editor-asset-block';
import { libraryAttachmentsMethods } from './library-attachments';
import { isFailed, isInFlight } from './item-state';
import { InstructionsNode, INSTRUCTIONS_BLOCK } from './editor-instructions-block';
import { ActionNode, ACTION_BLOCK } from './editor-action-block';
import { ChartNode, CHART_BLOCK, chartStoredData } from './editor-chart-block';
import { blockChanges, wordDiff, wordDiffFragment } from './editor-word-diff';
import { assetIcon } from './asset-card';
import { inlineAiStreamDelta, normalizeInlineAiOutput } from './editor-inline-ai';
import { resizablePanel } from '../base/panel-resize.js';
import { applyStudioAnnotations } from './studio-handoff.js';

const AUTOSAVE_DELAY = 900;
const AUTOSAVE_MAX_DELAY = 30000;

const EDITOR_AI_ACTIONS = [
    { id: 'improve', label: __('Improve writing'), icon: 'ti-sparkles' },
    { id: 'longer', label: __('Make longer'), icon: 'ti-text-plus' },
    { id: 'shorter', label: __('Make shorter'), icon: 'ti-text-size' },
    { id: 'fix', label: __('Fix spelling & grammar'), icon: 'ti-check' },
    { id: 'simplify', label: __('Simplify language'), icon: 'ti-feather' },
    { id: 'translate', label: __('Translate'), icon: 'ti-language' },
    { id: 'continue', label: __('Continue writing'), icon: 'ti-arrow-forward-up' },
];

const EDITOR_TRANSLATE_LANGUAGES = [
    { code: 'fr', name: __('French'), native: 'Francais' },
    { code: 'en', name: __('English'), native: 'English' },
    { code: 'es', name: __('Spanish'), native: 'Espanol' },
    { code: 'de', name: __('German'), native: 'Deutsch' },
    { code: 'it', name: __('Italian'), native: 'Italiano' },
    { code: 'pt', name: __('Portuguese'), native: 'Portugues' },
    { code: 'nl', name: __('Dutch'), native: 'Nederlands' },
    { code: 'ar', name: __('Arabic'), native: 'Arabic' },
    { code: 'zh-Hans', name: __('Chinese Simplified'), native: 'Chinese Simplified' },
    { code: 'zh-Hant', name: __('Chinese Traditional'), native: 'Chinese Traditional' },
    { code: 'ja', name: __('Japanese'), native: 'Japanese' },
    { code: 'ko', name: __('Korean'), native: 'Korean' },
    { code: 'ru', name: __('Russian'), native: 'Russian' },
    { code: 'uk', name: __('Ukrainian'), native: 'Ukrainian' },
    { code: 'pl', name: __('Polish'), native: 'Polski' },
    { code: 'tr', name: __('Turkish'), native: 'Turkce' },
    { code: 'ro', name: __('Romanian'), native: 'Romana' },
    { code: 'cs', name: __('Czech'), native: 'Cestina' },
    { code: 'hu', name: __('Hungarian'), native: 'Magyar' },
    { code: 'el', name: __('Greek'), native: 'Greek' },
    { code: 'he', name: __('Hebrew'), native: 'Hebrew' },
    { code: 'hi', name: __('Hindi'), native: 'Hindi' },
    { code: 'id', name: __('Indonesian'), native: 'Bahasa Indonesia' },
    { code: 'vi', name: __('Vietnamese'), native: 'Tieng Viet' },
    { code: 'th', name: __('Thai'), native: 'Thai' },
    { code: 'sv', name: __('Swedish'), native: 'Svenska' },
    { code: 'da', name: __('Danish'), native: 'Dansk' },
    { code: 'no', name: __('Norwegian'), native: 'Norsk' },
    { code: 'fi', name: __('Finnish'), native: 'Suomi' },
    { code: 'bg', name: __('Bulgarian'), native: 'Bulgarian' },
    { code: 'hr', name: __('Croatian'), native: 'Hrvatski' },
    { code: 'sr', name: __('Serbian'), native: 'Srpski' },
    { code: 'sk', name: __('Slovak'), native: 'Slovencina' },
    { code: 'sl', name: __('Slovenian'), native: 'Slovenscina' },
    { code: 'lt', name: __('Lithuanian'), native: 'Lietuviu' },
    { code: 'lv', name: __('Latvian'), native: 'Latviesu' },
    { code: 'et', name: __('Estonian'), native: 'Eesti' },
    { code: 'fa', name: __('Persian'), native: 'Persian' },
    { code: 'ur', name: __('Urdu'), native: 'Urdu' },
    { code: 'sw', name: __('Swahili'), native: 'Kiswahili' },
];

function stripTags(value = '') {
    const div = document.createElement('div');
    div.innerHTML = String(value);
    return div.textContent || div.innerText || '';
}

function normalizeString(value = '') {
    return String(value)
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim();
}

function htmlToMarkdown(value = '') {
    let text = String(value);
    text = text.replace(/<\s*(strong|b)\s*>(.*?)<\s*\/\s*\1\s*>/gis, '**$2**');
    text = text.replace(/<\s*(em|i)\s*>(.*?)<\s*\/\s*\1\s*>/gis, '*$2*');
    text = text.replace(/<\s*(s|strike|del)\s*>(.*?)<\s*\/\s*\1\s*>/gis, '~~$2~~');
    text = text.replace(/<\s*code\s*>(.*?)<\s*\/\s*code\s*>/gis, '`$1`');
    text = text.replace(/<\s*mark\b[^>]*>(.*?)<\s*\/\s*mark\s*>/gis, '==$1==');
    text = text.replace(/<\s*a\b[^>]*href=["']([^"']+)["'][^>]*>(.*?)<\s*\/\s*a\s*>/gis, '[$2]($1)');
    text = text.replace(/<br\s*\/?>/gi, '\n');
    // Underline has no Markdown: it stays as <u>, which the import reads back (r09).
    text = text.replace(/<\s*u\s*>(.*?)<\s*\/\s*u\s*>/gis, '\u0001$1\u0002');
    return stripTags(text).replace(/\u0001/g, '<u>').replace(/\u0002/g, '</u>').trim();
}

function markdownInlineToHtml(value = '') {
    const div = document.createElement('div');
    div.textContent = String(value);
    let text = div.innerHTML;
    text = text.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
    text = text.replace(/\*(.+?)\*/g, '<i>$1</i>');
    text = text.replace(/`(.+?)`/g, '<code>$1</code>');
    text = text.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2">$1</a>');
    // What the export writes, read back (r09): strike, highlight, underline.
    text = text.replace(/~~(.+?)~~/g, '<s>$1</s>');
    text = text.replace(/==(.+?)==/g, '<mark>$1</mark>');
    text = text.replace(/&lt;u&gt;(.+?)&lt;\/u&gt;/g, '<u>$1</u>');
    return text;
}

function listToMarkdown(items, style, depth = 0) {
    return (Array.isArray(items) ? items : []).flatMap((item, index) => {
        const content = typeof item === 'object' && item !== null
            ? (item.content || item.text || '')
            : item;
        const marker = style === 'ordered' ? `${index + 1}.` : '-';
        const box = style === 'checklist'
            ? `[${(item?.meta?.checked ?? item?.checked) ? 'x' : ' '}] `
            : '';

        return [
            `${'    '.repeat(depth)}${marker} ${box}${htmlToMarkdown(content)}`,
            ...listToMarkdown(item?.items, style, depth + 1),
        ];
    });
}

function editorDataToMarkdown(data = {}) {
    const blocks = Array.isArray(data.blocks) ? data.blocks : [];
    const parts = [];

    blocks.forEach((block) => {
        const type = block?.type || '';
        const data = block?.data || {};
        let markdown = '';

        if (type === 'header') {
            const level = Math.max(1, Math.min(3, Number(data.level || 2)));
            const text = htmlToMarkdown(data.text || '');
            // A template's heading not written yet.
            markdown = text.trim() ? `${'#'.repeat(level)} ${text}` : '';
        } else if (type === 'list') {
            markdown = listToMarkdown(data.items, data.style).join('\n');
        } else if (type === 'checklist') {
            const items = Array.isArray(data.items) ? data.items : [];
            markdown = items.map((item) => {
                const checked = item?.checked ? 'x' : ' ';
                return `- [${checked}] ${htmlToMarkdown(item?.text || '')}`;
            }).join('\n');
        } else if (type === 'quote') {
            const lines = htmlToMarkdown(data.text || '').split('\n').map(line => `> ${line}`);
            if (data.caption) {
                lines.push(`> - ${htmlToMarkdown(data.caption)}`);
            }
            markdown = lines.join('\n');
        } else if (type === 'avataworkAsset') {
            markdown = assetMarkdown(data);
        } else if (type === 'instructions' || type === 'action' || type === 'chart') {
            // For the AI, not the page's content (e13, e14).
            markdown = '';
        } else if (type === 'code') {
            markdown = `\`\`\`\n${String(data.code || '').trimEnd()}\n\`\`\``;
        } else if (type === 'table') {
            const rows = Array.isArray(data.content) ? data.content : [];
            const width = Math.max(0, ...rows.map(row => (Array.isArray(row) ? row.length : 0)));
            if (width > 0) {
                const clean = (cell) => htmlToMarkdown(cell || '').replace(/\|/g, '\\|');
                const line = row => `| ${Array.from({ length: width }, (_, index) => clean(row?.[index] || '')).join(' | ')} |`;
                // Markdown needs a header row: a table without headings gets an empty one (r09).
                const [header, ...body] = data.withHeadings ? rows : [[], ...rows];
                markdown = [line(header), `| ${Array(width).fill('---').join(' | ')} |`, ...body.map(line)].join('\n');
            }
        } else if (type === 'delimiter') {
            markdown = '---';
        } else {
            markdown = htmlToMarkdown(data.text || '');
        }

        if (markdown.trim() !== '') {
            parts.push(markdown.trim());
        }
    });

    return parts.join('\n\n').trim();
}

function markdownToEditorData(markdown = '') {
    const lines = String(markdown || '').split(/\r?\n/);
    const blocks = [];
    let paragraph = [];
    let code = [];
    let inCode = false;
    let table = [];

    // A run of « | a | b | » lines is a table (r09); an empty header row means no headings.
    const pushTable = () => {
        if (table.length === 0) return;
        const cells = line => line.replace(/^\|/, '').replace(/\|$/, '').split(/(?<!\\)\|/).map(cell => markdownInlineToHtml(cell.trim().replace(/\\\|/g, '|')));
        const separator = /^\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?$/;
        const rows = table.filter((line, index) => !(index === 1 && separator.test(line))).map(cells);
        const hasSeparator = table.length > 1 && separator.test(table[1]);
        const withHeadings = hasSeparator && rows[0].some(cell => cell !== '');
        const content = hasSeparator && !withHeadings ? rows.slice(1) : rows;
        if (content.length) blocks.push({ type: 'table', data: { withHeadings, content } });
        table = [];
    };

    const pushParagraph = () => {
        if (paragraph.length === 0) return;
        blocks.push({
            type: 'paragraph',
            data: { text: markdownInlineToHtml(paragraph.join(' ')) },
        });
        paragraph = [];
    };

    lines.forEach((line) => {
        const trimmed = line.trim();

        if (!inCode && trimmed.length > 1 && trimmed.startsWith('|') && trimmed.endsWith('|')) {
            pushParagraph();
            table.push(trimmed);
            return;
        }
        pushTable();

        if (trimmed.startsWith('```')) {
            if (inCode) {
                blocks.push({ type: 'code', data: { code: code.join('\n') } });
                code = [];
                inCode = false;
                return;
            }

            pushParagraph();
            inCode = true;
            return;
        }

        if (inCode) {
            code.push(line);
            return;
        }

        if (!trimmed) {
            pushParagraph();
            return;
        }

        const header = trimmed.match(/^(#{1,3})\s+(.+)$/);
        if (header) {
            pushParagraph();
            blocks.push({
                type: 'header',
                data: {
                    level: header[1].length,
                    text: markdownInlineToHtml(header[2]),
                },
            });
            return;
        }

        const quote = trimmed.match(/^>\s?(.+)$/);
        if (quote) {
            pushParagraph();
            blocks.push({
                type: 'quote',
                data: { text: markdownInlineToHtml(quote[1]), caption: '', alignment: 'left' },
            });
            return;
        }

        const checklist = trimmed.match(/^- \[( |x|X)\]\s+(.+)$/);
        if (checklist) {
            pushParagraph();
            blocks.push({
                type: 'checklist',
                data: {
                    items: [{
                        text: markdownInlineToHtml(checklist[2]),
                        checked: checklist[1].toLowerCase() === 'x',
                    }],
                },
            });
            return;
        }

        const bullet = trimmed.match(/^[-*]\s+(.+)$/);
        if (bullet) {
            pushParagraph();
            blocks.push({ type: 'list', data: { style: 'unordered', items: [markdownInlineToHtml(bullet[1])] } });
            return;
        }

        const ordered = trimmed.match(/^\d+\.\s+(.+)$/);
        if (ordered) {
            pushParagraph();
            blocks.push({ type: 'list', data: { style: 'ordered', items: [markdownInlineToHtml(ordered[1])] } });
            return;
        }

        paragraph.push(trimmed);
    });

    if (inCode) {
        blocks.push({ type: 'code', data: { code: code.join('\n') } });
    }
    pushTable();
    pushParagraph();

    // One list per run of list lines, not one per line.
    return compactListBlocks({
        time: Date.now(),
        blocks,
        version: '2.0.0',
    });
}

// For the import and export round trip's test (r09).
export { markdownToEditorData, editorDataToMarkdown };

function blankEditorData() {
    return {
        time: Date.now(),
        blocks: [],
        version: '2.0.0',
    };
}

function hasInlineContent(value = '') {
    return stripTags(value).trim() !== '';
}

function plainClone(value, fallback = null) {
    if (value === undefined) {
        return fallback;
    }

    try {
        return JSON.parse(JSON.stringify(value));
    } catch {
        return fallback;
    }
}

function normalizeListMeta(meta, style = 'unordered') {
    const cloned = plainClone(meta, {});
    const value = cloned && typeof cloned === 'object' && !Array.isArray(cloned) ? cloned : {};

    if (style === 'ordered') {
        return {
            start: Number.isFinite(Number(value.start)) ? Number(value.start) : 1,
            counterType: typeof value.counterType === 'string' ? value.counterType : 'numeric',
        };
    }

    return value;
}

function normalizeListItem(item, style = 'unordered') {
    if (typeof item !== 'object' || item === null) {
        const content = String(item || '');
        return hasInlineContent(content)
            ? { content, meta: style === 'checklist' ? { checked: false } : {}, items: [] }
            : null;
    }

    const plainItem = plainClone(item, {}) || {};
    const content = String(plainItem.content ?? plainItem.text ?? '');
    const children = Array.isArray(plainItem.items)
        ? plainItem.items.map(child => normalizeListItem(child, style)).filter(Boolean)
        : [];

    if (!hasInlineContent(content) && children.length === 0) {
        return null;
    }

    const meta = normalizeListMeta(plainItem.meta);
    if (style === 'checklist') {
        meta.checked = Boolean(plainItem.checked ?? plainItem.meta?.checked);
    }

    return {
        content,
        meta,
        items: children,
    };
}

function sanitizeEditorBlock(block) {
    if (!block || typeof block !== 'object') {
        return null;
    }

    const type = String(block.type || '');
    const data = block.data && typeof block.data === 'object' ? block.data : {};

    if (type === 'paragraph') {
        const text = String(data.text || '');
        // A template's empty line stays, with its grey hint.
        return hasInlineContent(text) || data.hint
            ? { ...block, data: { ...data, text } }
            : null;
    }

    if (type === 'header') {
        const text = String(data.text || '');
        const level = Math.max(1, Math.min(3, Number(data.level || 2)));
        return hasInlineContent(text) || data.hint
            ? { ...block, data: { ...data, text, level } }
            : null;
    }

    if (type === 'list' && data.style === 'checklist') {
        return sanitizeEditorBlock({ ...block, type: 'checklist' });
    }

    if (type === 'list') {
        const style = data.style === 'ordered' ? 'ordered' : 'unordered';
        const items = Array.isArray(data.items)
            ? data.items.map(item => normalizeListItem(item, style)).filter(Boolean)
            : [];
        if (items.length === 0) {
            return null;
        }

        const normalized = {
            type: 'list',
            data: {
                style,
                meta: normalizeListMeta(data.meta, style),
                items,
            },
        };

        if (block.id) {
            normalized.id = block.id;
        }

        return normalized;
    }

    if (type === 'checklist') {
        // One flat shape, the server's: `{ text, checked }`.
        const items = (Array.isArray(data.items) ? data.items : [])
            .map(item => ({
                text: String(item?.text ?? item?.content ?? (typeof item === 'string' ? item : '')),
                checked: Boolean(item?.checked ?? item?.meta?.checked),
            }))
            .filter(item => hasInlineContent(item.text));

        if (items.length === 0) {
            return null;
        }

        const normalized = { type: 'checklist', data: { items } };

        if (block.id) {
            normalized.id = block.id;
        }

        return normalized;
    }

    if (type === 'quote') {
        const text = String(data.text || '');
        const caption = String(data.caption || '');
        return hasInlineContent(text) || hasInlineContent(caption)
            ? { ...block, data: { ...data, text, caption, alignment: data.alignment || 'left' } }
            : null;
    }

    if (type === 'code') {
        const code = String(data.code || '');
        return code.trim() !== '' ? { ...block, data: { ...data, code } } : null;
    }

    if (type === 'table') {
        const content = Array.isArray(data.content)
            ? data.content
                .filter(Array.isArray)
                .map((row) => row.map((cell) => String(cell || '')))
            : [];
        return content.length > 0 ? { ...block, data: { ...data, content } } : null;
    }

    if (type === 'delimiter') {
        return { ...block, data };
    }

    if (type === 'avataworkAsset') {
        const stored = assetStoredData(data);
        return stored ? { ...(block.id ? { id: block.id } : {}), type, data: stored } : null;
    }

    // A chart of a table of the page (e11): which table, the kind, the columns shown.
    if (type === 'chart') {
        const stored = chartStoredData(data);
        return stored ? { ...(block.id ? { id: block.id } : {}), type, data: stored } : null;
    }

    // An action of the page (e14): the request it sends.
    // Kept while empty: a block just placed, not yet written, vanished on the next save (r29).
    if (type === 'action') {
        const text = String(data.text || '');
        return { ...(block.id ? { id: block.id } : {}), type, data: { text } };
    }

    // The page's instructions for the AI (e13): its text, and whether it is folded.
    if (type === 'instructions') {
        const text = String(data.text || '');
        return { ...(block.id ? { id: block.id } : {}), type, data: { text, ...(data.collapsed ? { collapsed: true } : {}) } };
    }

    return null;
}

function sanitizeEditorData(data = {}) {
    data = plainClone(data, {}) || {};
    const blocks = Array.isArray(data)
        ? data
        : (Array.isArray(data?.blocks) ? data.blocks : []);

    return {
        time: Number(data?.time || Date.now()),
        blocks: blocks.map(sanitizeEditorBlock).filter(Boolean),
        version: data?.version || '2.0.0',
    };
}

function compactListBlocks(data) {
    data = plainClone(data, {}) || {};
    const blocks = Array.isArray(data.blocks) ? data.blocks : [];
    const compacted = [];

    blocks.forEach((block) => {
        const previous = compacted[compacted.length - 1];
        const sameList = previous && previous.type === block?.type && (
            block.type === 'checklist'
            || (block.type === 'list' && previous.data?.style === block.data?.style)
        );

        if (sameList) {
            previous.data.items = [
                ...(previous.data.items || []),
                ...(block.data.items || []),
            ];
            return;
        }

        compacted.push(plainClone(block, block));
    });

    return { ...data, blocks: compacted };
}

/** The text of the heading a document opens with, or ''. */
function openingHeading(data) {
    const first = data?.blocks?.[0];

    return first?.type === 'header' ? stripTags(first.data?.text || '').trim().slice(0, 255) : '';
}

/** "Marie Dupont" → "MD". */
function initials(name) {
    return String(name || '?').trim().split(/\s+/).slice(0, 2)
        .map(word => Array.from(word)[0] || '')
        .join('')
        .toUpperCase();
}

/** "5 minutes ago", in the page's language. */
function relativeTime(value) {
    const seconds = (new Date(value).getTime() - Date.now()) / 1000;

    if (!Number.isFinite(seconds)) {
        return '';
    }

    const format = new Intl.RelativeTimeFormat(document.documentElement.lang || undefined, { numeric: 'auto' });
    const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
    const [unit, size] = units.find(([, length]) => Math.abs(seconds) >= length) || ['second', 1];

    return format.format(Math.round(seconds / size), unit);
}

/** A stored document as the editor takes it: known blocks only, one list per run of items. */
function editorValue(value) {
    return sanitizeEditorData(compactListBlocks(value || blankEditorData()));
}

function editorStorageKey(documentId, suffix) {
    return `avatawork:editor:${documentId}:${suffix}`;
}

function currentTabId() {
    const key = 'avatawork:editor:tab-id';
    let value = sessionStorage.getItem(key);

    if (!value) {
        value = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        sessionStorage.setItem(key, value);
    }

    return value;
}

function isRetriableSaveError(error) {
    if (!error?.response) {
        return true;
    }

    return [408, 425, 429, 500, 502, 503, 504].includes(error.response.status);
}

function saveRetryDelay(attempt = 0) {
    return Math.min(AUTOSAVE_MAX_DELAY, 1200 * (2 ** Math.max(0, attempt)));
}

function getSelectionNode(node) {
    if (!node) return null;

    return node.nodeType === Node.TEXT_NODE
        ? node.parentElement
        : node;
}

function normalizeCommentText(value = '') {
    return String(value || '').replace(/\s+/g, ' ').trim();
}

/**
 * A block's text as comments address it: a run of whitespace counts once, and
 * every character keeps its position in the document.
 */
function blockTextMap(block) {
    const positions = [];
    let normalized = '';
    let lastWasSpace = true;

    block.node.descendants((node, offset) => {
        if (!node.isText) {
            return true;
        }

        const start = block.pos + 1 + offset;

        for (let index = 0; index < node.text.length; index += 1) {
            const char = node.text[index];

            if (/\s/.test(char)) {
                if (!lastWasSpace) {
                    normalized += ' ';
                    positions.push(start + index);
                    lastWasSpace = true;
                }
                continue;
            }

            normalized += char;
            positions.push(start + index);
            lastWasSpace = false;
        }

        return false;
    });

    if (normalized.endsWith(' ')) {
        normalized = normalized.slice(0, -1);
        positions.pop();
    }

    return { normalized, positions };
}

/** Where a comment's excerpt sits in a block now, as document positions. */
function locateCommentRange(block, comment = {}) {
    const { normalized, positions } = blockTextMap(block);
    const excerpt = normalizeCommentText(comment.excerpt);

    if (!excerpt || positions.length === 0) {
        return null;
    }

    const at = (start, end) => (
        end > start && positions[start] !== undefined && positions[end - 1] !== undefined
            ? { from: positions[start], to: positions[end - 1] + 1 }
            : null
    );
    const start = Math.floor(Number(comment.range?.start));
    const end = Math.floor(Number(comment.range?.end));

    // The stored offsets hold as long as the text before them has not moved.
    if (
        Number.isFinite(start)
        && Number.isFinite(end)
        && start >= 0
        && end > start
        && normalized.slice(start, end) === excerpt.slice(0, end - start)
    ) {
        return at(start, Math.min(end, positions.length));
    }

    const candidates = [
        excerpt,
        excerpt.slice(0, 160).trim(),
        excerpt.slice(0, 96).trim(),
    ].filter((candidate, index, list) => candidate.length > 2 && list.indexOf(candidate) === index);

    for (const candidate of candidates) {
        let index = normalized.indexOf(candidate);

        if (index < 0) {
            index = normalized.toLocaleLowerCase().indexOf(candidate.toLocaleLowerCase());
        }

        if (index >= 0) {
            return at(index, index + candidate.length);
        }
    }

    return null;
}

/** A selection inside one block, as offsets in that block's comment text. */
function commentRangeMeta(block, range) {
    const { positions } = blockTextMap(block);
    const start = positions.findIndex(position => position >= range.from);
    const stop = positions.findIndex(position => position >= range.to);
    const end = stop < 0 ? positions.length : stop;

    return start >= 0 && end > start ? { start, end } : null;
}

function commentBlockIndex(comment = {}) {
    const value = Number(comment.block_index ?? comment.target?.block_index);

    return Number.isFinite(value) && value >= 0 ? Math.floor(value) : null;
}

function commentBlockId(comment = {}) {
    return String(comment.block_id ?? comment.target?.block_id ?? '').trim();
}

/**
 * The block a comment is anchored to, and its excerpt's range while the text
 * still holds it. A block merged away or rewritten is found again by the
 * excerpt, the stored place first.
 */
function locateComment(blocks, comment) {
    const id = commentBlockId(comment);
    const own = id ? blocks.find(block => block.node.attrs.blockId === id) : null;

    if (own) {
        return { block: own, range: locateCommentRange(own, comment) };
    }

    const stored = blocks[commentBlockIndex(comment) ?? -1] || null;

    for (const block of [stored, ...blocks]) {
        const range = block ? locateCommentRange(block, comment) : null;

        if (range) {
            return { block, range };
        }
    }

    return stored ? { block: stored, range: null } : null;
}

const EMPTY_SELECTION = Object.freeze({
    range: null,
    text: '',
    blockIndex: -1,
    blockStart: -1,
    blockEnd: -1,
    isMultiBlock: false,
    rect: null,
});

export function editorView() {
    Alpine.data('editorView', (initialDocument = null, services = [], model = null, options = {}) => ({
        document: initialDocument,
        services,
        model,
        // The server's rule for resolving a thread (r10): a manager, when access is enforced.
        canModerateComments: options.canModerateComments !== false,
        editingCommentId: null,
        commentEditDraft: '',
        commentDeleteArmed: null,
        editor: null,
        conversation: null,
        conversationLoading: null,
        conversationLoadFailed: false,
        contextEnabled: true,
        isCreating: false,
        isSaving: false,
        saveState: 'saved',
        characterCount: String(initialDocument?.content || '').length,
        saveTimer: null,
        retryTimer: null,
        retryAttempt: 0,
        commentMarkerClicksBound: false,
        commentPanelDismissalBound: false,
        // Rail markers beside the text, placed by renderCommentBubbles().
        commentBubbles: [],
        presenceBadges: [],
        overlayFrame: null,
        agentFlashTimer: null,
        historyTick: 0,
        // The heading the title was last taken from (see titleFromHeading).
        headingTitle: '',
        // Below 1024px the side chat is a sheet the person opens.
        chatOpen: false,
        saveAgain: false,
        isOnline: navigator.onLine,
        conflict: null,
        isApplyingRemote: false,
        tabId: null,
        documentChannel: null,
        queueKey: null,
        lastBroadcastVersion: 0,
        lastSavedContent: '',
        lastSavedEditorValue: sanitizeEditorData(initialDocument?.editor?.value || blankEditorData()),
        collaborationSessions: [],
        collaborationTimer: null,
        collaborationPollTimer: null,
        collaborationFingerprint: '',
        collaborationErrorCount: 0,
        reviewState: { comments: [], suggestions: [] },
        reviewVersion: 0,
        reviewLoaded: false,
        reviewLoading: null,
        pendingRevision: null,
        restoringRevision: false,
        revisionsLoading: false,
        revisions: [],
        revisionsNextOffset: null,
        // The Activity pane (e20): a page a Routine wrote, and the version being compared.
        revisionsRoutine: null,
        activityRevision: null,
        activityComparison: null,
        activityComparing: false,
        folderPages: [],
        folderPagesLoading: false,
        presenting: false,
        // A render being annotated (e26): its card, and the numbered points with their remarks.
        annotation: null,
        // The Routines that keep this page up to date (e18).
        pageRoutines: [],
        routineStarting: null,
        // « Edit the film » (e24): the page's shots, voices and music, in its order.
        filmMedia: [],
        filmMounting: false,
        // « @ » in a comment (e21): who may be named, and the list under the field.
        mentionPeople: null,
        commentMention: null,
        commentComposerOpen: false,
        commentDraft: '',
        commentTarget: null,
        commentPanelAnchor: null,
        commentPanelPosition: { top: 160, left: 24 },
        commentOpenedAt: 0,
        commentPanelActionAt: 0,
        commentOpenRequestId: 0,
        activeCommentId: null,
        replyDrafts: {},
        aiActions: EDITOR_AI_ACTIONS,
        aiTranslateLanguages: EDITOR_TRANSLATE_LANGUAGES,
        aiTranslateMenuOpen: false,
        aiTranslateQuery: '',
        aiTranslateLanguage: null,
        aiPopoverOpen: false,
        aiPrompt: '',
        aiResult: '',
        aiAction: 'custom',
        aiStatus: 'idle',
        aiError: '',
        aiTarget: null,
        aiDraft: null,
        aiPopoverPosition: { top: 160, left: 24 },
        aiAbortController: null,
        aiOpenedAt: 0,
        importingFile: false,
        floatingListenersBound: false,
        // The Library picker of « / From the Library » (media-library-picker-modal.twig).
        libraryPicker: { label: '', kind: 'images', multiple: true, remaining: 12, items: [], selected: [], loading: false, loaded: false },
        libraryTargetBlock: null,
        folderAssets: null,
        // « / Create an image | a video »: the Studio's box at the foot of the page (e06, e07).
        docStudio: { kind: null, services: {}, loading: false, blockId: null, blockIndex: null, prompt: '', frame: null, workflow: null, source: null, replace: false },
        libraryReplace: false,
        // The folder's instructions, shown in the page (e13); the AI reads them on the server.
        folderInstructions: null,
        followingMedia: null,
        floatingRepositionFrame: null,

        async init() {
            this.tabId = currentTabId();

            window.addEventListener('editor-insert-assistant', (event) => {
                this.insertMarkdown(event.detail?.content || '');
            });
            window.addEventListener('editor-replace-selection', (event) => {
                this.replaceSelection(event.detail?.content || '');
            });
            window.addEventListener('editor-document-agent-edit', (event) => {
                this.applyAgentEdit(event.detail || {});
            });
            window.addEventListener('editor-ask-chat', () => {
                this.chatOpen = true;
            });
            window.addEventListener('avatawork:embedded-chat-model-selected', (event) => {
                const selectedModel = event.detail?.model;
                if (this.isAvailableEditorModel(selectedModel)) {
                    this.model = selectedModel;
                }
            });
            document.addEventListener('keydown', (event) => this.handleEditorShortcut(event));
            window.addEventListener('online', () => this.handleOnline());
            window.addEventListener('offline', () => this.handleOffline());
            window.addEventListener('storage', (event) => this.handleStorageEvent(event));
            window.addEventListener('pagehide', () => {
                // Writing still waiting for its save would die with the page:
                // it goes in the queue the next page takes back.
                // ponytail: it waits in this browser until the document is
                // opened again; a keepalive save would deliver it now, for
                // bodies under 64 KB.
                if (this.saveState === 'dirty') {
                    this.queueSave(this.buildSavePayload());
                }
                this.stopCollaboration();
            });
            window.addEventListener('avatawork:bfcache-restored', () => {
                this.startCollaboration();
                this.flushQueuedSave();
            });
            // Either sidebar opening or closing resizes the content column;
            // re-lay out once the slide has settled.
            let layoutTimer = null;
            new ResizeObserver(() => {
                clearTimeout(layoutTimer);
                layoutTimer = setTimeout(() => this.handleEditorLayoutChanged(), 150);
            }).observe(document.getElementById('content') || document.body);
            this._onVisibilityChange = () => {
                if (document.hidden) {
                    this.pauseCollaboration();
                } else {
                    this.startCollaboration();
                }
            };
            document.addEventListener('visibilitychange', this._onVisibilityChange);
            this.$watch('activeCommentId', () => this.renderCommentBubbles());
            // The chat is sized with the handle on its edge, as the montage editor's panel (02/10).
            resizablePanel({ handle: this.$refs.chatResizer, property: '--editor-chat-width', key: 'avatawork:editor:chat-width', min: 320, free: 560 });

            if (!this.document?.id) {
                await this.createDocument();
            }

            this.model = this.resolveEditorModel(this.model);
            this.primeReviewFromDocument();
            this.updateCharacterCount(this.document?.content || '');
            this.preparePersistence();
            await this.$nextTick();
            this.bindCommentMarkerClicks();
            this.bindCommentPanelDismissal();
            this.bindFloatingPanelReposition();
            this.mountEditor();
            void this.loadConversation();
            this.startCollaboration();
            this.restoreQueuedSave();
        },

        handleEditorLayoutChanged() {
            this.repositionFloatingPanels();
            this.queueCommentBubbleRender();
        },

        primeReviewFromDocument() {
            const review = this.document?.review || null;

            if (!review) {
                return;
            }

            this.reviewState = {
                comments: [],
                suggestions: [],
                ...(review.state || {}),
            };
            this.reviewVersion = review.version || 0;
            this.reviewLoaded = true;
        },

        handleEditorShortcut(event) {
            if (!this.editor) return;

            // Before the check below: ProseMirror claims Escape for itself.
            if (event.key === 'Escape' && (this.commentComposerOpen || this.activeComment)) {
                event.preventDefault();
                this.closeCommentPanels();
                return;
            }

            // The AI panel closes with Escape too (02/10: only a click elsewhere did); a draft waiting stays.
            if (event.key === 'Escape' && this.aiPopoverOpen && !this.aiIsGenerating && !this.aiDraftActive) {
                event.preventDefault();
                this.closeAiPopover();
                this.editor.tiptap.commands.focus();
                return;
            }

            if (event.defaultPrevented) return;

            const target = event.target;
            const selection = window.getSelection();
            const selectedNode = selection?.rangeCount ? getSelectionNode(selection.anchorNode) : null;
            const isEditorTarget = this.$refs.holder?.contains(target)
                || this.$refs.holder?.contains(selectedNode);

            if (!isEditorTarget && !this.aiPopoverOpen) {
                return;
            }

            const mod = event.metaKey || event.ctrlKey;
            const key = String(event.key || '').toLowerCase();
            const isOutsideEditable = !this.$refs.holder?.contains(target)
                && (target?.matches?.('input, textarea') || target?.isContentEditable);

            if (mod && !isOutsideEditable && (key === 'z' || key === 'y')) {
                event.preventDefault();
                const direction = key === 'y' || event.shiftKey ? 'redo' : 'undo';
                this.stepEditorHistory(direction);
                return;
            }

            if (mod && key === 'j') {
                event.preventDefault();
                this.runEditorCommand('ask_ai', { source: 'shortcut' });
                return;
            }

            if (mod && event.shiftKey && key === 'm') {
                event.preventDefault();
                this.runEditorCommand('comment', { source: 'shortcut' });
            }
        },

        get canUndo() {
            // Read so the head bar looks again after every edit.
            void this.historyTick;
            return Boolean(this.canEditDocument && this.editor?.canUndo());
        },

        get canRedo() {
            void this.historyTick;
            return Boolean(this.canEditDocument && this.editor?.canRedo());
        },

        get canEditDocument() {
            return this.document?.access?.capabilities?.edit !== false;
        },

        get canCommentDocument() {
            return this.document?.access?.capabilities?.comment !== false;
        },

        get canShareDocument() {
            return this.document?.access?.capabilities?.share !== false;
        },

        undo() {
            return this.stepEditorHistory('undo');
        },

        redo() {
            return this.stepEditorHistory('redo');
        },

        stepEditorHistory(direction = 'undo') {
            if (!this.editor || !this.canEditDocument) {
                return;
            }

            if (direction === 'redo') {
                this.editor.redo();
            } else {
                this.editor.undo();
            }
        },

        get title() {
            return this.document?.title || '';
        },

        set title(value) {
            if (!this.document) return;
            this.document.title = value;
            this.scheduleSave();
        },

        get statusLabel() {
            if (this.isSaving || this.saveState === 'saving') return __('Saving...');
            if (this.saveState === 'retrying') return __('Retrying save...');
            if (this.saveState === 'queued') return __('Save queued');
            if (this.saveState === 'offline') return __('Offline');
            if (this.saveState === 'conflict') return __('Conflict detected');
            if (this.saveState === 'error') return __('Save error');
            if (this.saveState === 'dirty') return __('Unsaved changes');
            return __('Saved');
        },

        get comments() {
            return Array.isArray(this.reviewState?.comments)
                ? this.reviewState.comments
                : [];
        },

        get unresolvedComments() {
            return this.comments.filter(comment => !comment.resolved_at);
        },

        get resolvedComments() {
            return this.comments.filter(comment => comment.resolved_at);
        },

        /** The thread's author: the one who can edit or delete it (r10), as the server checks. */
        commentIsMine(comment) {
            const author = comment?.messages?.[0]?.author?.id;
            return Boolean(author) && author === this.currentUserSnapshot().id;
        },

        get activeComment() {
            return this.comments.find(comment => comment.id === this.activeCommentId) || null;
        },

        get activeCollaborators() {
            const byUser = new Map();

            this.collaborationSessions
                .filter(session => session.tab_id !== this.tabId)
                .forEach(session => {
                    const key = session.user?.id || session.tab_id;
                    if (!byUser.has(key)) {
                        byUser.set(key, session);
                    }
                });

            return Array.from(byUser.values()).slice(0, 5);
        },

        get remoteEditingSessions() {
            return this.collaborationSessions.filter(session => (
                session.tab_id !== this.tabId
                && session.mode === 'editing'
                && session.focused_block_id
            ));
        },

        get aiPopoverStyle() {
            return {
                top: `${this.aiPopoverPosition.top}px`,
                left: `${this.aiPopoverPosition.left}px`,
            };
        },

        get commentPanelStyle() {
            return {
                top: `${this.commentPanelPosition.top}px`,
                left: `${this.commentPanelPosition.left}px`,
            };
        },

        get aiIsGenerating() {
            return this.aiStatus === 'generating';
        },

        get aiDraftActive() {
            return Boolean(this.aiDraft);
        },

        get availableEditorModels() {
            return (this.services || [])
                .flatMap(service => service.models || [])
                .filter(model => model?.key && model.granted !== false);
        },

        get editorModelName() {
            return this.availableEditorModels.find(model => model.key === this.model)?.name || '';
        },

        isAvailableEditorModel(key) {
            if (!key) {
                return false;
            }

            return this.availableEditorModels.some(model => model.key === key);
        },

        resolveEditorModel(preferred = null) {
            if (this.isAvailableEditorModel(preferred)) {
                return preferred;
            }

            return this.availableEditorModels[0]?.key || preferred || null;
        },

        get filteredTranslateLanguages() {
            const query = normalizeString(this.aiTranslateQuery || '');

            if (!query) {
                return this.aiTranslateLanguages;
            }

            return this.aiTranslateLanguages.filter(language => {
                const haystack = normalizeString(`${language.name} ${language.native} ${language.code}`);
                return haystack.includes(query);
            });
        },

        currentUserSnapshot() {
            const user = Alpine.store('user') || window.state?.user || {};
            const name = [user.first_name, user.last_name].filter(Boolean).join(' ').trim()
                || user.name
                || user.email
                || __('You');

            return {
                id: user.id || null,
                name,
                avatar: user.avatar || null,
            };
        },

        commentAuthorName(message = {}) {
            return message.author?.name
                || (message.role === 'assistant' ? (this.conversation?.assistant?.name || __('Assistant')) : this.currentUserSnapshot().name);
        },

        collaboratorName(session = {}) {
            const user = session.user || {};
            return [user.first_name, user.last_name].filter(Boolean).join(' ').trim()
                || user.name
                || user.email
                || __('Collaborator');
        },

        collaboratorInitials(session = {}) {
            const source = String(this.collaboratorName(session)).split('@')[0] || '';
            return source
                .split(/[\s._-]+/)
                .filter(Boolean)
                .slice(0, 2)
                .map(part => part[0]?.toUpperCase())
                .join('') || 'U';
        },

        commentInitials(message = {}) {
            const name = String(this.commentAuthorName(message) || '');
            const source = name.includes('@') ? name.split('@')[0] : name;
            return source
                ? source
                .split(/[\s._-]+/)
                .filter(Boolean)
                .slice(0, 2)
                .map(part => part[0]?.toUpperCase())
                .join('')
                : 'U';
        },

        commentHasAvatar(message = {}) {
            return false;
        },

        commentAvatarStyle(message = {}, index = 0) {
            const gradients = [
                'linear-gradient(135deg, #ffc2a3 0%, #ff9d66 100%)',
                'linear-gradient(135deg, #b6a3ff 0%, #7057ff 100%)',
                'linear-gradient(135deg, #7ee7ff 0%, #26b6d9 100%)',
                'linear-gradient(135deg, #f8d87a 0%, #f09b2d 100%)',
            ];

            return `background: ${gradients[index % gradients.length]};`;
        },

        commentAge(value) {
            if (!value) return '';

            const elapsed = Date.now() - new Date(value).getTime();
            if (!Number.isFinite(elapsed)) return '';

            const minute = 60 * 1000;
            const hour = 60 * minute;
            const day = 24 * hour;

            // In the page's language (r10): « <1m », « 2d » were written in English.
            const format = new Intl.RelativeTimeFormat(globalThis.document?.documentElement.lang || undefined, { numeric: 'auto', style: 'short' });
            if (elapsed < minute) return format.format(0, 'minute');
            if (elapsed < hour) return format.format(-Math.floor(elapsed / minute), 'minute');
            if (elapsed < day) return format.format(-Math.floor(elapsed / hour), 'hour');
            return format.format(-Math.floor(elapsed / day), 'day');
        },

        bindCommentMarkerClicks() {
            if (this.commentMarkerClicksBound || !this.$refs.holder) {
                return;
            }

            this.commentMarkerClicksBound = true;
            this.$refs.holder.addEventListener('click', (event) => {
                const marker = event.target.closest?.('.avata-editor-comment-marker');
                const commentId = marker?.dataset.commentId;

                // A click reads the thread; a drag across commented text is a selection.
                if (!commentId || !window.getSelection()?.isCollapsed) {
                    return;
                }

                this.openActiveComment(commentId, {
                    rect: marker.getBoundingClientRect(),
                });
            });
        },

        bindCommentPanelDismissal() {
            if (this.commentPanelDismissalBound) {
                return;
            }

            this.commentPanelDismissalBound = true;
            const dismiss = (event) => {
                this.dismissCommentPanelFromPointer(event);
            };

            document.addEventListener('pointerdown', dismiss, true);
            document.addEventListener('click', (event) => {
                this.dismissCommentPanelFromPointer(event);
            }, true);
        },

        dismissCommentPanelFromPointer(event) {
            if (!this.commentComposerOpen && !this.activeComment) {
                return;
            }

            if (Date.now() - this.commentOpenedAt <= 250) {
                return;
            }

            const target = event.target;

            if (!(target instanceof Element)) {
                return;
            }

            if (target.closest('[data-editor-comment-close]')) {
                if (Date.now() - this.commentPanelActionAt < 200) {
                    return;
                }

                this.commentPanelActionAt = Date.now();
                event.preventDefault();
                event.stopPropagation();
                this.closeCommentPanels();
                return;
            }

            if (target.closest('[data-editor-comment-resolve]')) {
                if (Date.now() - this.commentPanelActionAt < 200) {
                    return;
                }

                this.commentPanelActionAt = Date.now();
                event.preventDefault();
                event.stopPropagation();
                this.resolveComment(this.activeComment);
                return;
            }

            if (target.closest([
                '[data-editor-comment-panel]',
                '[data-editor-comment-trigger]',
                '.avata-editor-comment-bubble',
                '.avata-editor-comment-marker',
                '.avata-editor-chrome',
                '.modal',
                'modal-element',
            ].join(','))) {
                return;
            }

            this.closeCommentPanels();
        },

        bindFloatingPanelReposition() {
            if (this.floatingListenersBound) {
                return;
            }

            this.floatingListenersBound = true;
            const queue = () => this.queueFloatingPanelReposition();

            window.addEventListener('resize', queue, { passive: true });
            window.addEventListener('scroll', queue, { passive: true, capture: true });
        },

        queueFloatingPanelReposition() {
            if (!this.aiPopoverOpen && !this.commentComposerOpen && !this.activeComment) {
                return;
            }

            if (this.floatingRepositionFrame) {
                return;
            }

            this.floatingRepositionFrame = window.requestAnimationFrame(() => {
                this.floatingRepositionFrame = null;
                this.repositionFloatingPanels();
            });
        },

        repositionFloatingPanels() {
            if (this.aiPopoverOpen) {
                this.positionAiPopover();
            }

            if (this.commentComposerOpen || this.activeComment) {
                this.positionCommentPanel();
            }
        },

        async createDocument() {
            if (this.isCreating) return;
            this.isCreating = true;

            try {
                // « New document » on a folder's page creates the page in that folder (e19).
                const folder = new URLSearchParams(window.location.search).get('folder');
                const response = await api.post('/editor/documents', {
                    title: null,
                    content: '',
                    editor_value: blankEditorData(),
                    ...(folder ? { work_folder_id: folder } : {}),
                });
                this.document = response.data;
                this.updateCharacterCount(this.document.content || '');
                const url = new URL(window.location.href);
                url.pathname = `/app/editor/${this.document.id}`;
                url.searchParams.delete('folder');
                window.history.replaceState({}, '', url);
                this.preparePersistence();
            } finally {
                this.isCreating = false;
            }
        },

        preparePersistence() {
            if (!this.document?.id) return;

            this.queueKey = editorStorageKey(this.document.id, 'save-queue');
            this.lastBroadcastVersion = Number(this.document.editor?.version || 0);
            this.lastSavedEditorValue = sanitizeEditorData(this.document.editor?.value || blankEditorData());

            if (this.documentChannel) {
                this.documentChannel.close();
                this.documentChannel = null;
            }

            if ('BroadcastChannel' in window) {
                this.documentChannel = new BroadcastChannel(editorStorageKey(this.document.id, 'broadcast'));
                this.documentChannel.onmessage = (event) => this.handleDocumentBroadcast(event.data);
            }
        },

        startCollaboration() {
            if (!this.document?.id || document.hidden) return;

            this.pauseCollaboration();
            this.sendPresence();
            this.loadCollaboration();
            this.collaborationTimer = setInterval(() => this.sendPresence(), 15000);
        },

        pauseCollaboration() {
            clearInterval(this.collaborationTimer);
            clearTimeout(this.collaborationPollTimer);
            this.collaborationTimer = null;
            this.collaborationPollTimer = null;
        },

        stopCollaboration() {
            this.pauseCollaboration();

            if (!this.document?.id || !this.tabId) {
                return;
            }

            try {
                fetch(`/api/editor/documents/${this.document.id}/presence/${encodeURIComponent(this.tabId)}`, {
                    method: 'DELETE',
                    keepalive: true,
                    credentials: 'same-origin',
                });
            } catch (error) {
                // Best effort on page unload.
            }
        },

        async loadCollaboration() {
            if (!this.document?.id || document.hidden) return;

            let nextDelay = 10000;

            try {
                const response = await api.get(`/editor/documents/${this.document.id}/collaboration`);
                const fingerprint = JSON.stringify(response.data?.sessions || []);
                if (fingerprint === this.collaborationFingerprint) {
                    nextDelay = 30000;
                }
                this.collaborationFingerprint = fingerprint;
                this.collaborationErrorCount = 0;
                this.applyCollaborationState(response.data);
            } catch (error) {
                console.error(error);
                this.collaborationErrorCount += 1;
                nextDelay = 60000;
            } finally {
                if (!document.hidden && this.document?.id) {
                    clearTimeout(this.collaborationPollTimer);
                    this.collaborationPollTimer = setTimeout(() => this.loadCollaboration(), nextDelay);
                }
            }
        },

        async sendPresence() {
            if (!this.document?.id || !this.tabId) return;

            try {
                const payload = await this.presencePayload();
                const response = await api.post(`/editor/documents/${this.document.id}/presence`, payload);
                this.applyCollaborationState(response.data);
            } catch (error) {
                console.error(error);
            }
        },

        async presencePayload() {
            const payload = {
                tab_id: this.tabId,
                mode: 'viewing',
                focused_block_id: null,
                selection_excerpt: '',
            };

            if (!this.editor) {
                return payload;
            }

            const index = this.editor.currentBlockIndex();
            const block = this.editor.blockAt(index);

            if (!block) {
                return payload;
            }

            const range = this.editor.selectionRange();

            payload.mode = this.editor.hasFocus() ? 'editing' : 'viewing';
            payload.focused_block_id = block.node.attrs.blockId || `block-${index}`;
            payload.selection_excerpt = (
                (range && range.to > range.from ? this.editor.textBetween(range.from, range.to) : '')
                || block.node.textContent
            ).slice(0, 220);

            return payload;
        },

        applyCollaborationState(data = {}) {
            this.collaborationSessions = Array.isArray(data.sessions) ? data.sessions : [];
            this.renderCollaborationBubbles();
        },

        mountEditor() {
            if (!this.$refs.holder || this.editor || !this.document) return;

            const value = editorValue(this.document.editor?.value);

            this.editor = new BlockEditor({
                holder: this.$refs.holder,
                data: value,
                autofocus: this.canEditDocument,
                readOnly: !this.canEditDocument,
                placeholder: ({ editor }) => (
                    editor.isEmpty ? __('Start writing...') : __('Type / to insert a block')
                ),
                commands: this.editorCommandItems(),
                // The media block of the Presenter: the same card, the same stored shape.
                customBlocks: { avataworkAsset: ASSET_BLOCK, instructions: INSTRUCTIONS_BLOCK, action: ACTION_BLOCK, chart: CHART_BLOCK },
                extensions: [AssetNode, InstructionsNode, ActionNode, ChartNode],
                describeBlock: index => this.blockAuthorLabel(this.editor?.blockId(index)),
                markBlock: index => this.blockAuthorMark(this.editor?.blockId(index)),
                // "@" in the text (e19): a page, put in as a link to it.
                mention: query => this.pageChoices(query).then(pages => pages.map(page => ({
                    title: page.title || __('Untitled document'),
                    href: `/app/editor/${page.id}`,
                }))),
                onChange: () => {
                    if (!this.canEditDocument || this.isApplyingRemote) {
                        return;
                    }

                    this.refreshCharacterCountFromDom();
                    this.saveState = 'dirty';
                    this.scheduleSave();
                },
                onTransaction: ({ docChanged }) => {
                    // The first transactions run inside the constructor.
                    if (!this.editor || !docChanged) {
                        return;
                    }

                    this.historyTick += 1;
                    this.queueOverlayRefresh();
                },
            });
            this.lastSavedContent = this.document.content || '';
            this.updateCharacterCount(this.document.content || editorDataToMarkdown(value));
            this.headingTitle = openingHeading(value);
            this.renderCommentBubbles();
            // A picture or a shot still being made when the page was left.
            if (this.canEditDocument) this.followMedia();
            this.loadFolderInstructions();
            this.loadPageRoutines();
            // A link to a block (e19) or to a comment's thread (e21): the page opens on it.
            this.$nextTick(() => this.openFromAddress());
            window.addEventListener('hashchange', () => this.openFromAddress());
            // « + › Image » (e23) and the like: in a document, the Studio opens in the page as a block.
            window.addEventListener('avata-new', (event) => {
                const kind = { image: 'image', video: 'video', music: 'music', voiceover: 'voice', meeting: 'meeting' }[event.detail?.kind];
                if (!kind || !this.canEditDocument || !this.editor) return;
                event.preventDefault();
                this.openDocumentStudio(kind, this.editor.currentBlockIndex());
            });
            // An action of the page sent to its chat; the answer is written under it (e14).
            this.$refs.holder.addEventListener('avata-action-run', (event) => {
                const { text, blockId } = event.detail || {};
                if (!this.canEditDocument) return;
                this.chatOpen = true;
                window.dispatchEvent(new CustomEvent('editor-ask-chat', {
                    detail: {
                        prompt: blockId
                            ? `${text}\n\n${__('Add the result to the page right after this action (block :id), without replacing it.').replace(':id', blockId)}`
                            : text,
                        send: true,
                    },
                }));
            });
            this.$refs.holder.addEventListener('avata-asset-action', (event) => {
                const card = event.target.closest?.('.avata-presentation-asset');
                const index = card ? this.editor.state.doc.resolve(this.editor.view.posAtDOM(card, 0)).index(0) : null;
                const { action, data } = event.detail || {};
                if (!Number.isInteger(index)) return;
                if (action === 'animate') {
                    this.openDocumentStudio('video', index, { frame: data?.library_item_id });
                } else if (action === 'edit' || action === 'remix') {
                    // The Studio's own Edit (brush included) or Remix (its recipe again), on this media (e10).
                    // An edit takes the card's place; a remix goes under it, as a variant.
                    this.openDocumentStudio(data.asset_type === 'video' ? 'video' : 'image', index, {
                        source: { id: data.library_item_id, gesture: action },
                        replace: action === 'edit',
                    });
                } else if (action === 'annotate') {
                    this.annotation = { index, data, notes: [] };
                    window.modal.open('editor-annotate-modal');
                } else if (action === 'replace') {
                    this.openDocumentLibraryPicker(index, { replace: true });
                } else if (action === 'isolate') {
                    this.isolateVoice(index, data);
                } else if (action === 'version-previous' || action === 'version-next') {
                    const versions = data.versions || [];
                    const target = versions[versions.indexOf(data.library_item_id) + (action === 'version-next' ? 1 : -1)];
                    if (target) this.showVersion(index, target);
                }
            });
        },

        /** Nothing written yet: the page offers the AI, a file or a template. */
        get documentIsBlank() {
            void this.historyTick;
            const doc = this.editor?.state.doc;

            return Boolean(this.canEditDocument && doc)
                && doc.childCount === 1
                && doc.firstChild.type.name === 'paragraph'
                && doc.firstChild.content.size === 0
                && !doc.firstChild.attrs.hint;
        },

        // The catalogue the page came with (e15): the platform's templates and the admin's.
        get documentTemplates() {
            if (!this._templates) {
                try {
                    this._templates = JSON.parse(window.document.getElementById('editor-document-templates')?.textContent || '[]');
                } catch {
                    this._templates = [];
                }
            }
            return this._templates;
        },

        templateToFill: null,

        /** A template that can fill itself first says what the AI will do and its price (e15). */
        async chooseDocumentTemplate(template) {
            if (!template.instruction) {
                this.applyDocumentTemplate(template);
                return;
            }

            this.templateToFill = { ...template, estimate: null };
            window.modal.open('editor-template-fill');
            const response = await api.get('/editor/documents/templates', { model: this.model || '' }).catch(() => null);
            const priced = (response?.data?.data || []).find(item => item.key === template.key);
            if (this.templateToFill?.key === template.key) {
                this.templateToFill = { ...this.templateToFill, estimate: priced?.estimate || null };
            }
        },

        writeWithAi() {
            this.openAiPopover('custom', { source: 'start', blockIndex: 0 });
        },

        /** The whole template, as one step undo takes back; the caret in its title. */
        applyDocumentTemplate(template, { fill = false } = {}) {
            if (!this.editor || !this.canEditDocument) return;

            window.modal?.close?.();
            this.templateToFill = null;
            this.editor.replaceBlocks(0, this.editor.blocks.getBlocksCount() - 1, template.blocks);
            this.editor.tiptap.commands.focus('start');

            // « Fill with AI »: the document's agent writes the parts from the folder, in the page.
            if (fill && template.instruction) {
                this.chatOpen = true;
                window.dispatchEvent(new CustomEvent('editor-ask-chat', {
                    detail: { prompt: `${template.instruction}\n\n${__('Write it in the page, part by part.')}`, send: true },
                }));
            }
        },

        async importDocumentFile(event) {
            const file = event.target.files?.[0];
            event.target.value = '';

            if (!file || !this.editor || !this.canEditDocument) return;

            this.importingFile = true;
            try {
                const form = new FormData();
                form.append('file', file);
                const response = await api.post(`/editor/documents/${this.document.id}/import`, form);
                const blocks = markdownToEditorData(response.data?.markdown || '').blocks;

                this.editor.replaceBlocks(0, this.editor.blocks.getBlocksCount() - 1, blocks);
                this.editor.tiptap.commands.focus('start');
                // Cut at 200,000 characters (r09): said, not left to be found at the end.
                if (response.data?.truncated) toast.error(__('The file was long: only its first 200,000 characters were imported.'));
            } catch {
                // The server says why; the api helper has shown it.
            } finally {
                this.importingFile = false;
            }
        },

        /**
         * An untitled document takes the name of the heading it opens with,
         * and keeps following it until the person renames it.
         */
        titleFromHeading(data) {
            const heading = openingHeading(data);
            const current = String(this.document.title || '').trim();

            if (heading && heading !== current && (current === '' || current === this.headingTitle)) {
                this.document.title = heading;
            }

            this.headingTitle = heading;
        },

        /** What the editor offers on a selection, in a block's menu and after "/". */
        editorCommandItems() {
            const mod = /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘' : 'Ctrl+';
            const run = command => context => this.runEditorCommand(command, context);
            const commands = [{
                id: 'ask_ai',
                icon: 'ti-sparkles',
                label: __('Ask AI'),
                shortcut: `${mod}J`,
                contexts: ['selection', 'block', 'slash'],
                prominent: true,
                run: run('ask_ai'),
            }];

            if (this.canCommentDocument) {
                commands.push({
                    id: 'comment',
                    icon: 'ti-message-plus',
                    label: __('Comment'),
                    shortcut: `${mod}⇧M`,
                    contexts: ['selection', 'block'],
                    run: run('comment'),
                });
            }

            if (this.canEditDocument) {
                commands.push({
                    id: 'folder_asset',
                    icon: 'ti-folder',
                    label: __('Folder asset'),
                    contexts: ['slash'],
                    emptyLabel: __('No assets available.'),
                    run: ({ blockIndex }) => this.folderAssetEntries(blockIndex),
                }, {
                    id: 'library_asset',
                    icon: 'ti-photo',
                    label: __('From the Library'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => this.openDocumentLibraryPicker(blockIndex),
                }, {
                    id: 'create_image',
                    icon: 'ti-photo-plus',
                    label: __('Create an image'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => { this.openDocumentStudio('image', blockIndex); },
                }, {
                    id: 'create_video',
                    icon: 'ti-video-plus',
                    label: __('Create a video'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => { this.openDocumentStudio('video', blockIndex); },
                }, {
                    id: 'create_music',
                    icon: 'ti-music',
                    label: __('Create a music'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => { this.openDocumentStudio('music', blockIndex); },
                }, {
                    id: 'create_sound_effect',
                    icon: 'ti-wave-sine',
                    label: __('Create a sound effect'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => { this.openDocumentStudio('music', blockIndex, { workflow: 'audio.sound-effect' }); },
                }, {
                    id: 'instructions',
                    icon: 'ti-sparkles',
                    label: __('Instructions for the AI'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => {
                        // Only one: the page's instructions are one text.
                        const existing = this.editor.saveSync().blocks.findIndex(block => block.type === 'instructions');
                        if (existing >= 0) {
                            toast.show(__('This page already has its instructions: write in them.'), 'ti ti-sparkles');
                            return;
                        }
                        this.placeBlocks([{ type: 'instructions', data: { text: '' } }], blockIndex);
                    },
                }, {
                    id: 'action',
                    icon: 'ti-bolt',
                    label: __('Action'),
                    contexts: ['slash'],
                    // A request kept in the page, run with one click (e14).
                    run: ({ blockIndex }) => {
                        this.placeBlocks([{ type: 'action', data: { text: '' } }], blockIndex);
                    },
                }, {
                    id: 'chart',
                    icon: 'ti-chart-bar',
                    label: __('Chart'),
                    contexts: ['slash'],
                    // The table above (or the page's first one) drawn as bars, under the line (e11).
                    run: ({ blockIndex }) => {
                        const tables = [];
                        this.editor.state.doc.forEach((node, offset, index) => {
                            if (node.type.name === 'table') tables.push(index);
                        });
                        const table = [...tables].reverse().find(index => index <= blockIndex) ?? tables[0];
                        const source = table !== undefined ? this.editor.blockId(table) : null;
                        if (!source) {
                            toast.show(__('Add a table first: the chart draws its numbers.'), 'ti ti-table');
                            return;
                        }
                        this.placeBlocks([{ type: 'chart', data: { source, kind: 'bar' } }], blockIndex);
                    },
                }, {
                    id: 'page_link',
                    icon: 'ti-file-symlink',
                    label: __('Link to a page'),
                    contexts: ['slash'],
                    emptyLabel: __('No page found'),
                    // A card naming another page, its title kept current by the server (e19).
                    run: ({ blockIndex }) => this.pageChoices().then(pages => pages.map(page => ({
                        icon: 'ti-file-text',
                        label: page.title || __('Untitled document'),
                        run: () => this.placeBlocks([{
                            type: 'avataworkAsset',
                            data: assetStoredData({
                                asset_id: `library:${page.id}`,
                                library_item_id: page.id,
                                asset_type: 'document',
                                presentation_mode: 'attachment',
                                layout: 'card',
                                title: page.title || __('Untitled document'),
                                source: 'library_item',
                            }),
                        }], blockIndex),
                    }))),
                }, {
                    id: 'record_meeting',
                    icon: 'ti-users',
                    label: __('Record a meeting'),
                    contexts: ['slash'],
                    run: ({ blockIndex }) => { this.openDocumentStudio('meeting', blockIndex); },
                }, {
                    id: 'create_voice',
                    icon: 'ti-microphone',
                    label: __('Create a voice-over'),
                    contexts: ['slash', 'selection'],
                    // On a selection, its words are read; the sound goes under the paragraph.
                    run: ({ blockIndex }) => {
                        const range = this.editor.selectionRange();
                        const text = range && range.to > range.from ? this.editor.textBetween(range.from, range.to).trim() : '';
                        this.openDocumentStudio('voice', blockIndex ?? this.editor.currentBlockIndex(), { prompt: text || null });
                    },
                });
            }

            commands.push({
                id: 'copy_block_link',
                icon: 'ti-link',
                label: __('Copy block link'),
                contexts: ['block'],
                run: ({ blockIndex }) => this.copyBlockLink(blockIndex),
            }, {
                id: 'copy_selection',
                icon: 'ti-copy',
                label: __('Copy'),
                contexts: ['selection'],
                run: run('copy_selection'),
            });

            return commands;
        },

        // The page's text when it is open, never its Markdown: the « Characters »
        // tile counted the text while typing and the Markdown signs after a save (r29).
        updateCharacterCount(content = '') {
            this.characterCount = (this.editor ? this.editor.text().trim() : String(content || '')).length;
        },

        refreshCharacterCountFromDom() {
            this.updateCharacterCount(
                this.editor ? this.editor.text().trim() : this.document?.content || ''
            );
        },

        /** The items of the document's folder, as the « / » menu's list (asked once). */
        async folderAssetEntries(blockIndex) {
            if (this.folderAssets === null) {
                try {
                    const response = await api.get(`/editor/documents/${this.document.id}/assets`);
                    this.folderAssets = response.data?.data || [];
                } catch {
                    return [];
                }
            }

            return this.folderAssets.map(asset => ({
                icon: assetIcon(asset.type),
                label: asset.title,
                run: () => this.insertAssets([asset], blockIndex),
            }));
        },

        openDocumentLibraryPicker(blockIndex, { replace = false } = {}) {
            this.libraryTargetBlock = blockIndex;
            // « Replace… » on a media of the page: what is picked takes its place (e10).
            this.libraryReplace = replace;
            this.libraryPicker.label = __('Images, videos and sounds to place in the document');
            this.libraryPicker.selected = [];
            window.modal.open('editor-library');
            if (!this.libraryPicker.loaded) {
                this.fetchReferenceLibrary();
            }
        },

        // The picker's lists, tabs and selection are the chat's (library-attachments.js).
        fetchReferenceLibrary: libraryAttachmentsMethods.fetchReferenceLibrary,
        switchLibraryKind: libraryAttachmentsMethods.switchLibraryKind,
        isReferenceLibrarySelected: libraryAttachmentsMethods.isReferenceLibrarySelected,
        toggleReferenceLibraryItem: libraryAttachmentsMethods.toggleReferenceLibraryItem,

        async confirmReferenceLibrary() {
            const ids = this.libraryPicker.selected.map(item => item.id);
            this.libraryPicker.selected = [];
            window.modal.close();

            if (ids.length === 0) return;

            const response = await api.get(`/editor/documents/${this.document.id}/assets`, { items: ids.join(',') });
            // In the order they were picked.
            const assets = response.data?.data || [];
            const byId = new Map(assets.map(asset => [asset.metadata?.library_item_id, asset]));
            this.insertAssets(ids.map(id => byId.get(id)).filter(Boolean), this.libraryTargetBlock, { replace: this.libraryReplace });
            this.libraryReplace = false;
        },

        /**
         * Place assets where the person was writing: a media block each, or a
         * text item as its content (as in the Presenter). An empty line gives
         * its place; otherwise they go under the block.
         */
        insertAssets(assets, blockIndex = null, { replace = false } = {}) {
            if (!this.editor || !this.canEditDocument || assets.length === 0) return;

            const blocks = assets.flatMap((asset) => {
                const native = nativeBlocksForAsset(asset);
                if (native.length > 0) return native;

                const data = assetStoredData({
                    ...assetBlockData(asset),
                    // A folder's link names a Library item only when it is one.
                    library_item_id: asset.metadata?.library_item_id
                        || (asset.source === 'library_item' ? asset.metadata?.resource_id : '')
                        || '',
                });
                return data ? [{ type: 'avataworkAsset', data }] : [];
            });
            this.placeBlocks(blocks, blockIndex, { replace });
        },

        /** Blocks where the person was writing: an empty line gives its place, otherwise under the block. */
        placeBlocks(blocks, blockIndex = null, { replace = false } = {}) {
            if (!this.editor || blocks.length === 0) return;

            const count = this.editor.blocks.getBlocksCount();
            const index = Number.isInteger(blockIndex) && blockIndex >= 0 ? Math.min(blockIndex, count - 1) : count - 1;
            const current = this.editor.blockAt(index);

            if (replace || (current?.node.type.name === 'paragraph' && current.node.content.size === 0)) {
                this.editor.replaceBlocks(index, index, blocks, { focus: true });
            } else {
                this.editor.insertBlocks(index + 1, blocks, { focus: true });
            }
        },

        /**
         * « / Create an image » and « / Create a video » (e06, e07): the Studio's
         * own box (media-composer.twig: its models, styles, settings and price)
         * at the foot of the page, as in the Studio. The Studio sends it; what it
         * makes lands where « / » was typed, joins the document's folder and
         * stays in the Library and the Studio.
         */
        async openDocumentStudio(kind, blockIndex = null, { frame = null, prompt = null, workflow = null, source = null, replace = false } = {}) {
            if (!this.editor || !this.canEditDocument) return;

            const index = Number.isInteger(blockIndex) ? blockIndex : this.editor.currentBlockIndex();
            const textOf = i => (this.editor.blockAt(i)?.node.textContent || '').trim();
            // The line itself, or the paragraph above it: what the shot is.
            this.docStudio = {
                ...this.docStudio,
                kind,
                blockId: this.editor.blockId(index),
                blockIndex: index,
                // A media retouched brings its own recipe: no prompt from the page.
                prompt: source ? '' : (prompt || textOf(index) || textOf(index - 1)),
                frame,
                workflow,
                source,
                replace,
            };

            if (!this.docStudio.services[kind]) {
                this.docStudio.loading = true;
                try {
                    const [services] = await Promise.all([
                        // The voice-over box picks its voice itself; the meeting capture needs no model.
                        ['voice', 'meeting'].includes(kind) ? true : api.get(`/studio-models/${kind}`).then(response => response.data?.data || []),
                        {
                            image: () => import('./imagine.js').then(({ imagineView }) => imagineView()),
                            video: () => import('./video.js').then(({ videoView }) => videoView()),
                            music: () => import('./composer.js').then(({ composerView }) => composerView()),
                            voice: () => import('./voiceover.js').then(({ voiceover }) => voiceover()),
                            meeting: () => import('./transcriber.js').then(({ transcriberView }) => transcriberView()),
                        }[kind](),
                    ]);
                    // The Music studio reads its models in the shape its page builds (as the edit editor does).
                    this.docStudio.services = { ...this.docStudio.services, [kind]: kind === 'music'
                        ? services.map(s => ({ ...s, is_available: true, models: s.models.map(m => ({ ...m, is_available: true, is_enabled: m.granted })) }))
                        : services };
                } catch {
                    toast.error(__('The Studio could not open here.'));
                    this.docStudio.kind = null;
                    return;
                } finally {
                    this.docStudio.loading = false;
                }
            }

            this.$nextTick(() => this.$nextTick(() => this.prepareDocumentStudio()));
        },

        /** The box handed what the line says, and its creation handed back to the page. */
        prepareDocumentStudio() {
            const el = this.$root.querySelector('[data-doc-studio-island]');
            const island = el ? Alpine.$data(el) : null;
            if (!island) return;

            if (this.docStudio.workflow && typeof island.selectWorkflow === 'function') {
                island.selectWorkflow(this.docStudio.workflow);
            }
            if (this.docStudio.prompt) {
                island.prompt = this.docStudio.prompt;
            }
            // Edit or Remix of a media of the page: the Studio's own gestures on it.
            if (this.docStudio.source) {
                const { id, gesture, notes } = this.docStudio.source;
                const kind = this.docStudio.kind;
                api.get(`/library/${kind === 'video' ? 'videos' : 'images'}/${id}`)
                    .then((response) => {
                        island.preview = response.data;
                        island[gesture === 'edit' ? 'actionEdit' : 'actionRemix']?.();
                        if (notes?.length) this.$nextTick(() => this.applyAnnotations(island, notes, kind));
                    })
                    .catch(() => toast.error(__('This media cannot be found or is no longer accessible.')));
            }
            // « Animate into video » on an image of the page: the Studio's own image → video handoff.
            if (this.docStudio.frame && typeof island.attachHandoffImage === 'function') {
                island.attachHandoffImage(this.docStudio.frame);
            }
            island.onGenerated = item => this.documentStudioCreated(item);
            this.$nextTick(() => el.querySelector('[contenteditable]')?.focus());
        },

        closeDocumentStudio() {
            this.docStudio.kind = null;
        },

        /** The Studio accepted the job: its block takes the line now, the picture follows when made. */
        documentStudioCreated(item) {
            if (item.object === 'transcription') {
                this.writeMeetingNotes(item);
                return;
            }

            // A music, a sound effect or a voice-over is a sound.
            const kind = { image: 'image', video: 'video' }[item.object] || 'audio';
            const found = this.docStudio.blockId ? this.editor.blockIndexById(this.docStudio.blockId) : -1;
            const data = assetStoredData({
                asset_id: `library:${item.id}`,
                library_item_id: item.id,
                asset_type: kind,
                presentation_mode: 'media',
                title: String(item.title || item.params?.prompt || this.docStudio.prompt || '').slice(0, 120)
                    || { video: __('Video'), image: __('Image') }[kind] || __('Audio'),
            });

            const replace = this.docStudio.replace;
            const target = found >= 0 ? found : this.docStudio.blockIndex;
            // An edit is a new version of the card: the ones before stay one step back (e10).
            if (replace && data) {
                const before = this.editor.blockAt(target)?.node.attrs.data || {};
                data.versions = [...new Set([...(before.versions || [before.library_item_id]), item.id].filter(Boolean))].slice(-12);
            }
            this.closeDocumentStudio();
            this.placeBlocks([{ type: 'avataworkAsset', data }], target, { replace });
            this.fileInDocumentFolder(item);
            // A music or a voice-over comes back made: its file at once.
            this.followMedia(isInFlight(item.state) ? 5000 : 0);
        },

        /**
         * A meeting recorded or imported from the page (e09): its notes (the
         * Meetings action « meeting notes », same prompt and price) are written
         * at the line, and the transcription, kept in the Library, is linked
         * under them.
         */
        async writeMeetingNotes(transcription) {
            const found = this.docStudio.blockId ? this.editor.blockIndexById(this.docStudio.blockId) : -1;
            const index = found >= 0 ? found : this.docStudio.blockIndex;
            const link = {
                type: 'avataworkAsset',
                data: assetStoredData({
                    asset_id: `library:${transcription.id}`,
                    library_item_id: transcription.id,
                    asset_type: 'transcription',
                    presentation_mode: 'attachment',
                    title: String(transcription.title || '').slice(0, 120) || __('Meeting'),
                    preview_url: `/app/transcriber/${transcription.id}`,
                }),
            };

            this.closeDocumentStudio();
            this.fileInDocumentFolder(transcription);
            toast.show(__('Writing the meeting notes…'), 'ti ti-users');

            try {
                const response = await api.post(`/library/transcriptions/${transcription.id}/actions`, {
                    action: 'meeting_notes',
                    into_page: true,
                }, { errorHandler: false });
                // A section of the page, not a page: its headings go one level down.
                const notes = (response.data?.editor_value?.blocks || []).map(block => (block.type === 'header'
                    ? { ...block, data: { ...block.data, level: Math.min(3, Number(block.data?.level || 2) + 1) } }
                    : block));
                this.placeBlocks([...notes, link], index);
            } catch {
                toast.error(__('The notes could not be written; the transcription is in your Library.'));
                this.placeBlocks([link], index);
            }
        },

        /** The client folder's instructions and kit, as the AI reads them with this page (e13). */
        async loadFolderInstructions() {
            const folderId = this.document?.work_folder?.id;
            if (!folderId) return;

            const folder = await api.get(`/work-folders/${folderId}`, {}, { errorHandler: false }).then(r => r.data).catch(() => null);
            const kit = folder?.client_profile?.brand_kit || {};
            const lines = [
                kit.instructions,
                kit.tone && `${__('Tone')} : ${kit.tone}`,
                kit.tagline && `${__('Signature')} : « ${kit.tagline} »`,
                kit.legal && `${__('Legal lines')} : ${kit.legal}`,
            ].filter(Boolean);
            this.folderInstructions = lines.length ? { name: folder.name, href: `/app/work-folders/${folderId}`, text: lines.join('\n') } : null;
        },

        /** What is made from the page joins the document's folder, as the Studio's « Link to a folder ». */
        fileInDocumentFolder(item) {
            const folderId = this.document?.work_folder?.id;
            if (!folderId) return;

            api.post(`/work-folders/${folderId}/links`, {
                type: 'library_item',
                resource_id: item.id,
                title: String(item.title || item.params?.prompt || '').slice(0, 120) || undefined,
            }, { errorHandler: false }).catch(() => {});
        },

        /**
         * Media still being made (made here, or before a reload) are read again
         * every five seconds, as the Studio does, until ready: the block then
         * takes its file. A failed one leaves the page, and says so.
         */
        followMedia(delay = 5000) {
            if (this.followingMedia || !this.editor) return;

            const pending = () => {
                const found = [];
                this.editor.state.doc.forEach((node) => {
                    const data = node.type.name === 'avataworkAsset' ? node.attrs.data || {} : null;
                    if (data?.library_item_id && ['image', 'video', 'audio'].includes(data.asset_type) && !data.preview_url) {
                        found.push(data);
                    }
                });
                return found;
            };

            const tick = async () => {
                const waiting = pending();
                if (waiting.length === 0 || !this.editor) {
                    this.followingMedia = null;
                    return;
                }

                // Those made: their file, in one read.
                const response = await api.get(`/editor/documents/${this.document.id}/assets`, {
                    items: waiting.map(data => data.library_item_id).join(','),
                }).catch(() => null);
                const ready = new Map((response?.data?.data || [])
                    .filter(asset => asset.preview_url || asset.thumbnail_url)
                    .map(asset => [asset.metadata?.library_item_id, asset]));

                for (const data of waiting) {
                    const asset = ready.get(data.library_item_id);
                    if (asset) {
                        this.updateMediaBlock(data.library_item_id, assetBlockData(asset));
                        continue;
                    }

                    // A picture or a shot may fail at the provider: it says so in its state.
                    if (data.asset_type === 'audio') continue;
                    const kind = data.asset_type === 'video' ? 'videos' : 'images';
                    const item = await api.get(`/library/${kind}/${data.library_item_id}`)
                        .then(result => result.data)
                        .catch(() => null);
                    if (item && isFailed(item.state)) {
                        this.retryMedia(data, item);
                    }
                }

                this.followingMedia = setTimeout(tick, 5000);
            };

            this.followingMedia = setTimeout(tick, delay);
        },

        /** The block of a Library item, given its file: its card is drawn again. */
        updateMediaBlock(itemId, fields) {
            const tr = this.editor.state.tr;
            this.editor.state.doc.forEach((node, offset) => {
                if (node.type.name === 'avataworkAsset' && node.attrs.data?.library_item_id === itemId) {
                    // Its title and caption stay the person's; the file is the item's.
                    const { preview_url, thumbnail_url, width, height, file_id, cover_file_id } = fields;
                    tr.setNodeAttribute(offset, 'data', assetStoredData({ ...node.attrs.data, preview_url, thumbnail_url, width, height, file_id, cover_file_id }));
                }
            });
            if (tr.docChanged) this.editor.view.dispatch(tr);
        },

        /** One of the card's versions, read again with the reader's rights; its title and caption stay the person's. */
        async showVersion(index, itemId) {
            const response = await api.get(`/editor/documents/${this.document.id}/assets`, { items: itemId }).catch(() => null);
            const asset = response?.data?.data?.[0];
            const block = this.editor.blockAt(index);
            if (!asset || !block) {
                toast.error(__('This media cannot be found or is no longer accessible.'));
                return;
            }

            const fields = assetBlockData(asset);
            const { preview_url, thumbnail_url, width, height, file_id, cover_file_id } = fields;
            this.editor.view.dispatch(this.editor.state.tr.setNodeAttribute(block.pos, 'data', assetStoredData({
                ...block.node.attrs.data,
                asset_id: `library:${itemId}`,
                library_item_id: itemId,
                preview_url, thumbnail_url, width, height, file_id, cover_file_id,
            })));
        },

        /**
         * « Isolate the voice » on a sound or a video of the
         * page (e10): the Voice isolator's engine on the item where it is stored.
         * A sound gets it as its new version; a video gets it as a sound under it.
         */
        async isolateVoice(index, data) {
            if (!Alpine.store('workspace')?.subscription?.plan?.config?.voice_isolator?.is_enabled) {
                toast.show(__('Upgrade your plan'), 'ti ti-lock');
                return;
            }

            toast.show(__('Isolating the voice…'), 'ti ti-wave-sine');
            try {
                const form = new FormData();
                form.append('library_item_id', data.library_item_id);
                const voice = (await api.post('/ai/isolated-voices', form, { errorHandler: false })).data;
                const response = await api.get(`/editor/documents/${this.document.id}/assets`, { items: voice.id });
                const asset = response.data?.data?.[0];
                if (!asset) throw new Error();

                const block = this.editor.blockAt(index);
                if (data.asset_type === 'audio' && block) {
                    const versions = [...new Set([...(data.versions || [data.library_item_id]), voice.id])].slice(-12);
                    const { preview_url, thumbnail_url, file_id } = assetBlockData(asset);
                    this.editor.view.dispatch(this.editor.state.tr.setNodeAttribute(block.pos, 'data', assetStoredData({
                        ...block.node.attrs.data, asset_id: `library:${voice.id}`, library_item_id: voice.id, preview_url, thumbnail_url, file_id, versions,
                    })));
                } else {
                    this.placeBlocks([{ type: 'avataworkAsset', data: assetStoredData({ ...assetBlockData(asset), library_item_id: voice.id }) }], index);
                }
                this.fileInDocumentFolder(voice);
            } catch (error) {
                toast.error(error?.response?.data?.message || __('The voice could not be isolated.'));
            }
        },

        /** A failed creation leaves its line, and the box comes back there with the same prompt: « Retry ». */
        retryMedia(data, item) {
            let index = -1;
            this.editor.state.doc.forEach((node, _offset, i) => {
                if (index < 0 && node.type.name === 'avataworkAsset' && node.attrs.data?.library_item_id === data.library_item_id) {
                    index = i;
                }
            });
            this.removeMediaBlock(data.library_item_id);
            toast.error(__('The creation did not work out; no credits were used.'));

            if (index >= 0 && !this.docStudio.kind) {
                this.editor.insertBlocks(index, [{ type: 'paragraph', data: { text: '' } }]);
                this.openDocumentStudio(data.asset_type === 'video' ? 'video' : 'image', index, { prompt: item.params?.prompt || null });
            }
        },

        /** An image of the page dropped on the video box: the start frame, then the end frame (e07). */
        async dropPageImage(event) {
            if (this.docStudio.kind !== 'video') return;

            const html = event.dataTransfer?.getData('text/html') || '';
            const template = document.createElement('template');
            template.innerHTML = html;
            const card = template.content.querySelector('[data-library-item-id][data-asset-type="image"]');
            if (!card) return;

            event.preventDefault();
            event.stopPropagation();

            const el = this.$root.querySelector('[data-doc-studio-island]');
            const island = el ? Alpine.$data(el) : null;
            const id = card.dataset.libraryItemId;
            if (!island) return;

            // The first, by the Studio's own handoff (it picks a model that takes a frame).
            if ((island.frameItems || []).length === 0) {
                island.attachHandoffImage(id);
                return;
            }

            const resource = await api.get(`/library/images/${id}`).then(response => response.data).catch(() => null);
            if (resource?.output_file?.url) {
                island.frameItems = [...island.frameItems.filter(entry => entry.resource?.id !== id), { source: 'library', resource }];
            }
        },

        removeMediaBlock(itemId) {
            const tr = this.editor.state.tr;
            const found = [];
            this.editor.state.doc.forEach((node, offset) => {
                if (node.type.name === 'avataworkAsset' && node.attrs.data?.library_item_id === itemId) {
                    found.push([offset, offset + node.nodeSize]);
                }
            });
            found.reverse().forEach(([from, to]) => tr.delete(from, to));
            if (tr.docChanged) this.editor.view.dispatch(tr);
        },

        currentEditorData() {
            return sanitizeEditorData(compactListBlocks(this.editor.saveSync()));
        },

        blockMarkdown(block) {
            return editorDataToMarkdown({ blocks: block ? [block] : [] });
        },

        async runEditorCommand(command, context = {}) {
            if (!this.editor) return;
            await this.editor.isReady;

            if (command === 'comment') {
                if (!this.canCommentDocument) {
                    toast.error(__('You can read this document, not comment on it.'));
                    return;
                }
                await this.openCommentComposer(context);
                return;
            }

            if (command === 'ask_ai') {
                // Its answer is written in the page, which a reader can't change.
                if (!this.canEditDocument) {
                    toast.error(__('You can read this document, not edit it: ask the chat instead.'));
                    return;
                }
                await this.openAiPopover('custom', context);
                return;
            }

            if (command === 'copy') {
                await this.copyMarkdown();
                return;
            }

            if (command === 'copy_selection') {
                await this.copySelection(context);
                return;
            }

            if (command === 'download') {
                await this.downloadMarkdown();
            }
        },

        /**
         * The selected text and the blocks it spans. A command run from a
         * block's menu is about that block, whatever is selected elsewhere.
         */
        selectionSnapshot(context = {}) {
            if (context.selectionSnapshot) {
                return context.selectionSnapshot;
            }

            if (!this.editor || context.source === 'block') {
                return EMPTY_SELECTION;
            }

            const range = context.range || this.editor.selectionRange();

            if (!range || range.to <= range.from) {
                return EMPTY_SELECTION;
            }

            const text = this.editor.textBetween(range.from, range.to);

            if (!text.trim()) {
                return EMPTY_SELECTION;
            }

            const blocks = this.editor.blockRange(range.from, range.to);

            return {
                range: { from: range.from, to: range.to },
                text,
                blockIndex: blocks.start,
                blockStart: blocks.start,
                blockEnd: blocks.end,
                isMultiBlock: blocks.end > blocks.start,
                rect: this.editor.rangeRect(range),
            };
        },

        /** The block a command is about: the selection's first, the menu's, or the caret's. */
        commandBlockIndex(snapshot, context = {}) {
            const index = snapshot.blockIndex >= 0
                ? snapshot.blockIndex
                : (Number.isInteger(context.blockIndex) ? context.blockIndex : this.editor.currentBlockIndex());

            return Math.max(0, Math.min(index, this.editor.blocks.getBlocksCount() - 1));
        },

        blockElementFromIndex(index = 0) {
            return this.editor?.blockElement(index) || null;
        },

        visibleRangeRect(range) {
            return range && this.editor ? this.editor.rangeRect(range) : null;
        },

        normalizeFloatingRect(rect) {
            if (!rect) {
                return null;
            }

            const left = Number(rect.left);
            const top = Number(rect.top);
            const width = Number(rect.width || 0);
            const height = Number(rect.height || 0);

            if (!Number.isFinite(left) || !Number.isFinite(top)) {
                return null;
            }

            return {
                left,
                top,
                right: Number.isFinite(Number(rect.right)) ? Number(rect.right) : left + width,
                bottom: Number.isFinite(Number(rect.bottom)) ? Number(rect.bottom) : top + height,
                width,
                height,
            };
        },

        pointFloatingRect(event) {
            const x = Number(event?.clientX);
            const y = Number(event?.clientY);

            if (!Number.isFinite(x) || !Number.isFinite(y)) {
                return null;
            }

            return {
                left: x,
                right: x,
                top: y,
                bottom: y,
                width: 0,
                height: 0,
            };
        },

        floatingPanelBounds() {
            const margin = 12;
            const editorRect = document.querySelector('.avata-editor-document-scroll')?.getBoundingClientRect?.()
                || document.querySelector('.avata-editor')?.getBoundingClientRect?.()
                || null;
            const chat = document.querySelector('.avata-editor-chat');
            const chatRect = chat?.getBoundingClientRect?.() || null;
            const chatVisible = chat
                && window.getComputedStyle(chat).display !== 'none'
                && chatRect?.width > 120
                && chatRect.left > 0
                && chatRect.left < window.innerWidth;

            let left = Math.max(margin, editorRect?.left ?? margin);
            let right = Math.min(window.innerWidth - margin, editorRect?.right ?? window.innerWidth - margin);
            let top = Math.max(margin, editorRect?.top ?? margin);
            let bottom = Math.min(window.innerHeight - margin, editorRect?.bottom ?? window.innerHeight - margin);

            if (chatVisible && chatRect.left > left) {
                right = Math.min(right, chatRect.left - margin);
            }

            if (right - left < 320) {
                left = margin;
                right = window.innerWidth - margin;
            }

            if (bottom - top < 240) {
                top = margin;
                bottom = window.innerHeight - margin;
            }

            return { left, right, top, bottom };
        },

        floatingPanelSize(selector, fallbackWidth = 432, fallbackHeight = 360) {
            const panel = selector ? document.querySelector(selector) : null;
            // The size it is laid out at, not the one on screen: while it opens, the panel is
            // scaled down (x-transition), and placed by that smaller size it ended past the
            // screen's edge on a phone (02/10).
            const width = panel?.offsetWidth || 0;
            const height = panel?.offsetHeight || 0;

            return {
                width: width > 0 ? width : fallbackWidth,
                height: height > 0 ? height : fallbackHeight,
            };
        },

        placeFloatingPanel(anchorRect = null, options = {}) {
            const {
                width = 432,
                height = 360,
                gap = 10,
                preferred = 'below',
            } = options;
            const bounds = this.floatingPanelBounds();
            const panelWidth = Math.max(280, Math.min(width, bounds.right - bounds.left));
            const panelHeight = Math.max(180, Math.min(height, bounds.bottom - bounds.top));
            const fallback = {
                left: bounds.left,
                right: bounds.left,
                top: bounds.top,
                bottom: bounds.top,
                width: 0,
                height: 0,
            };
            const anchor = this.normalizeFloatingRect(anchorRect) || fallback;
            const clampLeft = value => Math.max(bounds.left, Math.min(value, bounds.right - panelWidth));
            const clampTop = value => Math.max(bounds.top, Math.min(value, bounds.bottom - panelHeight));

            if (preferred === 'right') {
                const sideTop = clampTop(anchor.top - 16);

                if (anchor.right + gap + panelWidth <= bounds.right) {
                    return {
                        top: Math.round(sideTop),
                        left: Math.round(anchor.right + gap),
                    };
                }

                // Left of the passage, within the edges too: on a phone the passage can reach the
                // right edge, and the card ended past it (02/10: 29..380 px on a 375 px screen).
                if (anchor.left - gap - panelWidth >= bounds.left) {
                    return {
                        top: Math.round(sideTop),
                        left: Math.round(clampLeft(anchor.left - gap - panelWidth)),
                    };
                }

                return {
                    top: Math.round(sideTop),
                    left: Math.round(clampLeft(anchor.right + gap)),
                };
            }

            const belowTop = anchor.bottom + gap;
            const aboveTop = anchor.top - gap - panelHeight;
            const hasRoomBelow = belowTop + panelHeight <= bounds.bottom;
            const hasRoomAbove = aboveTop >= bounds.top;
            const anchorCenter = anchor.left + ((anchor.width || 0) / 2);
            const left = preferred === 'center'
                ? clampLeft(anchorCenter - (panelWidth / 2))
                : clampLeft(anchor.left);
            const top = preferred === 'above'
                ? (hasRoomAbove || !hasRoomBelow ? clampTop(aboveTop) : clampTop(belowTop))
                : (hasRoomBelow || !hasRoomAbove ? clampTop(belowTop) : clampTop(aboveTop));

            return {
                top: Math.round(top),
                left: Math.round(left),
            };
        },

        resolveFloatingAnchorRect(anchor = {}) {
            if (anchor?.rect) {
                return this.normalizeFloatingRect(anchor.rect);
            }

            if (anchor?.event) {
                return this.pointFloatingRect(anchor.event);
            }

            if (anchor?.range) {
                return this.normalizeFloatingRect(this.visibleRangeRect(anchor.range));
            }

            if (anchor?.selector) {
                return this.normalizeFloatingRect(document.querySelector(anchor.selector)?.getBoundingClientRect?.());
            }

            const commentId = anchor?.commentId || this.activeCommentId || null;

            if (commentId) {
                const safeCommentId = window.CSS?.escape
                    ? CSS.escape(commentId)
                    : String(commentId).replace(/"/g, '\\"');
                const marker = this.$refs.holder?.querySelector?.(`.avata-editor-comment-marker[data-comment-id="${safeCommentId}"]`);
                const bubble = document.querySelector(`.avata-editor-comment-bubble[data-comment-id="${safeCommentId}"]`);
                const rect = marker?.getBoundingClientRect?.() || bubble?.getBoundingClientRect?.() || null;

                if (rect) {
                    return this.normalizeFloatingRect(rect);
                }
            }

            const index = Number.isFinite(Number(anchor?.blockIndex))
                ? Number(anchor.blockIndex)
                : Number.isFinite(Number(this.commentTarget?.block_index))
                    ? Number(this.commentTarget.block_index)
                    : -1;
            const blockElement = index >= 0 ? this.blockElementFromIndex(index) : null;

            if (blockElement) {
                return this.normalizeFloatingRect(blockElement.getBoundingClientRect());
            }

            return null;
        },

        clampAiPopoverPosition(top = 160, left = 24) {
            return this.placeFloatingPanel({
                top,
                bottom: top,
                left,
                right: left,
                width: 0,
                height: 0,
            }, {
                ...this.floatingPanelSize('.avata-editor-ai-popover', 432, this.aiDraftActive ? 260 : 420),
                preferred: 'below',
            });
        },

        positionAiPopover(context = {}) {
            const size = this.floatingPanelSize('.avata-editor-ai-popover', 432, this.aiDraftActive ? 260 : 420);

            if (this.aiDraftActive) {
                const draftRect = this.aiDraft.element.getBoundingClientRect();
                this.aiPopoverPosition = this.placeFloatingPanel(draftRect, {
                    ...size,
                    gap: 10,
                    preferred: 'below',
                });
                return;
            }

            const snapshot = context.selectionSnapshot || this.selectionSnapshot(context);
            const index = context.blockIndex ?? snapshot.blockIndex ?? this.editor?.blocks?.getCurrentBlockIndex?.() ?? 0;
            const blockElement = this.blockElementFromIndex(Math.max(0, index));
            const blockRect = blockElement?.getBoundingClientRect?.() || null;
            const rect = context.rect
                || this.pointFloatingRect(context.event)
                || (snapshot.rect && snapshot.rect.width !== 0
                ? snapshot.rect
                    : blockRect);

            if (!rect) {
                this.aiPopoverPosition = this.clampAiPopoverPosition();
                return;
            }

            this.aiPopoverPosition = this.placeFloatingPanel(rect, {
                ...size,
                gap: 10,
                preferred: 'below',
            });
        },

        positionCommentPanel(anchor = {}) {
            const nextAnchor = Object.keys(anchor || {}).length > 0
                ? anchor
                : this.commentPanelAnchor || {};
            const size = this.floatingPanelSize('.avata-editor-comment-card:not([style*="display: none"])', 512, 320);
            const rect = this.resolveFloatingAnchorRect(nextAnchor);

            if (Object.keys(anchor || {}).length > 0) {
                this.commentPanelAnchor = {
                    commentId: anchor.commentId,
                    blockIndex: anchor.blockIndex,
                };
            }

            this.commentPanelPosition = this.placeFloatingPanel(rect, {
                ...size,
                gap: 12,
                preferred: 'right',
            });
        },

        async openAiPopover(action = 'custom', context = {}) {
            if (!this.editor) return;

            await Promise.all([this.editor.isReady, this.loadConversation()]);
            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            const snapshot = this.selectionSnapshot(context);
            const index = this.commandBlockIndex(snapshot, context);
            const block = this.editor.blockData(index);

            this.aiTarget = {
                source: context.source || 'editor',
                action,
                blockIndex: index,
                blockId: block?.id || null,
                selection: snapshot.text,
                range: snapshot.range,
                isMultiBlock: snapshot.isMultiBlock,
                blockStart: snapshot.blockStart >= 0 ? snapshot.blockStart : index,
                blockEnd: snapshot.blockEnd >= 0 ? snapshot.blockEnd : index,
                blockMarkdown: this.blockMarkdown(block),
                documentMarkdown: editorDataToMarkdown(this.currentEditorData()),
            };
            this.aiAction = action;
            this.aiPrompt = '';
            this.aiResult = '';
            this.aiError = '';
            this.aiStatus = 'idle';
            this.aiTranslateMenuOpen = false;
            this.aiTranslateQuery = '';
            this.aiTranslateLanguage = null;
            this.commentComposerOpen = false;
            this.aiOpenedAt = Date.now();
            this.aiPopoverOpen = true;
            // Painted over the text, and carried along by later edits: the
            // selection itself is lost once the prompt takes the focus.
            this.editor.setOverlay('ai-selection', snapshot.range
                ? [{ ...snapshot.range, class: 'avata-editor-ai-selection' }]
                : null);
            this.positionAiPopover({ ...context, selectionSnapshot: snapshot, blockIndex: index });

            this.$nextTick(() => {
                this.positionAiPopover({ ...context, selectionSnapshot: snapshot, blockIndex: index });
                this.$refs.aiPrompt?.focus?.();
            });
        },

        closeAiPopover() {
            this.stopInlineAi(false);
            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            this.aiPopoverOpen = false;
            this.editor?.setOverlay('ai-selection', null);
            this.aiPrompt = '';
            this.aiError = '';
            this.aiStatus = 'idle';
            this.aiTarget = null;
            this.aiTranslateMenuOpen = false;
            this.aiTranslateQuery = '';
            this.aiTranslateLanguage = null;
        },

        stopInlineAi(showToast = true) {
            if (!this.aiAbortController) return;

            this.aiAbortController.abort();
            this.aiAbortController = null;
            this.aiStatus = this.aiResult ? 'done' : 'idle';

            if (showToast) {
                toast.success(__('Generation stopped.'));
            }
        },

        /**
         * Where the AI's text goes and what it replaces, read from the document
         * as it is now: the target was chosen before the text came back.
         */
        aiDraftPlan(markdown = '') {
            const target = this.aiTarget;
            const blocks = markdownToEditorData(markdown).blocks;

            if (!this.editor || !target || blocks.length === 0) {
                return null;
            }

            const selection = target.range ? this.editor.overlayRange('ai-selection') : null;
            const block = this.editor.blockAt(selection
                ? this.editor.blockRange(selection.from, selection.to).end
                : (target.blockId ? this.editor.blockIndexById(target.blockId) : target.blockIndex));

            if (!block || (target.range && !selection)) {
                return null;
            }

            // One paragraph reads as a sentence: it stays in the block it lands in.
            const inline = blocks.length === 1 && blocks[0].type === 'paragraph';
            const end = block.pos + block.node.nodeSize;

            if (this.aiAction === 'continue') {
                if (inline && block.node.isTextblock) {
                    const spaced = block.node.textContent && !/\s$/.test(block.node.textContent);
                    const tail = [{ type: 'paragraph', data: { text: `${spaced ? ' ' : ''}${blocks[0].data.text}` } }];

                    return {
                        inline,
                        blocks: tail,
                        at: end - 1,
                        apply: () => this.editor.replaceRange({ from: end - 1, to: end - 1 }, tail),
                    };
                }

                return {
                    inline: false,
                    blocks,
                    at: end,
                    apply: () => this.editor.insertBlocks(block.index + 1, blocks, { focus: true }),
                };
            }

            const range = selection
                || (inline && block.node.isTextblock ? { from: block.pos + 1, to: end - 1 } : null);

            if (range) {
                if (inline) {
                    // The model trims its answer: the spaces that framed the
                    // selection stay, or two words would run together.
                    const original = this.editor.textBetween(range.from, range.to);
                    const text = blocks[0].data.text;
                    blocks[0] = {
                        ...blocks[0],
                        data: {
                            ...blocks[0].data,
                            text: `${/^\s/.test(original) && !/^\s/.test(text) ? ' ' : ''}${text}${/\s$/.test(original) && !/\s$/.test(text) ? ' ' : ''}`,
                        },
                    };
                }

                return {
                    inline,
                    blocks,
                    at: range.from,
                    hidden: { from: range.from, to: range.to },
                    apply: () => this.editor.replaceRange(range, blocks),
                };
            }

            return {
                inline: false,
                blocks,
                at: block.pos,
                hidden: { node: block.pos },
                apply: () => this.editor.replaceBlocks(block.index, block.index, blocks, { focus: true }),
            };
        },

        /**
         * Show the AI's text where it would go, over the document and not in
         * it: nothing is written, saved or undoable until it is accepted.
         */
        renderAiDraft(markdown = '') {
            const plan = this.aiDraftPlan(markdown);

            if (!plan) {
                return false;
            }

            const tag = plan.inline ? 'SPAN' : 'DIV';
            const element = this.aiDraft?.element?.tagName === tag
                ? this.aiDraft.element
                : Object.assign(document.createElement(tag), {
                    className: `avata-editor-ai-draft${plan.inline ? '' : ' is-block'}`,
                });

            element.replaceChildren(this.editor.renderBlocks(plan.blocks, { inline: plan.inline }));

            // What the retouch changes, word by word, until the person asks for the result (e17).
            const before = plan.hidden ? this.editor.textBetween(plan.hidden.from, plan.hidden.to) : '';
            const parts = before.trim() ? wordDiff(before, element.textContent) : null;
            this.aiDraftHasChanges = Boolean(parts?.some(part => part.type !== 'same'));
            if (this.aiDraftHasChanges && this.aiShowChanges) {
                const holder = document.createElement(plan.inline ? 'span' : 'p');
                holder.append(wordDiffFragment(parts));
                element.replaceChildren(holder);
            }

            this.editor.setOverlay('ai-draft', [
                ...(plan.hidden ? [{ ...plan.hidden, class: 'avata-editor-ai-replaced' }] : []),
                { widget: plan.at, dom: element, side: plan.hidden ? -1 : 1, key: `ai-draft-${tag}` },
            ]);
            this.aiDraft = { element, markdown };
            this.positionAiPopover();
            // Once more when the popover has shrunk to its draft menu.
            this.$nextTick?.(() => this.positionAiPopover());
            return true;
        },

        // A retouch is shown as its changes first; « See the result » shows the text as it will read (e17).
        aiShowChanges: true,
        aiDraftHasChanges: false,

        toggleAiChanges() {
            this.aiShowChanges = !this.aiShowChanges;
            if (this.aiDraft) this.renderAiDraft(this.aiDraft.markdown);
        },

        discardAiDraft({ keepPopover = false, keepResult = false } = {}) {
            if (this.aiDraft) {
                this.editor?.setOverlay('ai-draft', null);
                this.aiDraft = null;
            }

            if (!keepResult) {
                this.aiResult = '';
            }

            if (!keepPopover) {
                this.closeAiPopover();
            }
        },

        /** Write the draft into the document, as one step that undo takes back. */
        acceptAiDraft() {
            const plan = this.aiDraftPlan(this.aiDraft?.markdown || this.aiResult);

            this.discardAiDraft({ keepPopover: true, keepResult: true });
            plan?.apply();
            this.closeAiPopover();
        },

        insertAiDraftBelow() {
            const markdown = String(this.aiResult || this.aiDraft?.markdown || '').trim();
            const target = this.aiTarget;

            if (!markdown || !this.editor || !target) return;

            const selection = target.range ? this.editor.overlayRange('ai-selection') : null;
            const index = selection
                ? this.editor.blockRange(selection.from, selection.to).end
                : (target.blockId ? this.editor.blockIndexById(target.blockId) : target.blockIndex);

            this.discardAiDraft({ keepPopover: true, keepResult: true });
            this.insertMarkdownAt(index >= 0 ? index : null, markdown);
            this.closeAiPopover();
        },

        async retryAiDraft() {
            const action = this.aiAction || this.aiTarget?.action || 'custom';

            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            await this.generateInlineAi(action);
        },

        runInlineAiAction(action) {
            if (!action || this.aiIsGenerating) {
                return;
            }

            if (action.id === 'translate') {
                this.aiTranslateMenuOpen = !this.aiTranslateMenuOpen;
                this.$nextTick(() => {
                    this.positionAiPopover();
                    this.focusTranslateSearch();
                    window.setTimeout(() => this.focusTranslateSearch(), 80);
                });
                return;
            }

            this.aiTranslateMenuOpen = false;
            this.generateInlineAi(action.id);
        },

        focusTranslateSearch() {
            const input = Array.from(document.querySelectorAll('.avata-editor-ai-language-search input'))
                .find(element => {
                    const menu = element.closest('.avata-editor-ai-language-menu');
                    return menu && window.getComputedStyle(menu).display !== 'none';
                });

            input?.focus?.();
        },

        translateLanguageLabel(language = null) {
            if (!language) {
                return '';
            }

            return language.native && language.native !== language.name
                ? `${language.name} (${language.native})`
                : language.name;
        },

        selectTranslateLanguage(language) {
            if (!language || this.aiIsGenerating) {
                return;
            }

            this.aiTranslateLanguage = language;
            this.aiTranslateMenuOpen = false;
            this.aiTranslateQuery = '';
            this.generateInlineAi('translate');
        },

        inlineAiInstruction(action = 'custom') {
            if (action === 'custom') {
                return this.aiPrompt.trim();
            }

            if (action === 'translate') {
                const language = this.aiTranslateLanguage?.name || '';
                const extra = this.aiPrompt.trim();
                const instruction = language
                    ? `Translate to ${language}.`
                    : '';

                return [instruction, extra].filter(Boolean).join('\n');
            }

            const label = EDITOR_AI_ACTIONS.find(item => item.id === action)?.label || action;
            const extra = this.aiPrompt.trim();
            return extra ? `${label}\n${extra}` : label;
        },

        async generateInlineAi(action = null) {
            if (!this.document?.id || !this.aiTarget || this.aiIsGenerating) return;

            const nextAction = action || this.aiAction || 'custom';
            const instruction = this.inlineAiInstruction(nextAction);

            if (nextAction === 'translate' && !this.aiTranslateLanguage) {
                this.aiTranslateMenuOpen = true;
                this.$nextTick(() => {
                    this.positionAiPopover();
                    this.focusTranslateSearch();
                    window.setTimeout(() => this.focusTranslateSearch(), 80);
                });
                return;
            }

            if (nextAction === 'custom' && !instruction) {
                this.$refs.aiPrompt?.focus?.();
                return;
            }

            this.aiAction = nextAction;
            this.aiTranslateMenuOpen = false;
            this.aiStatus = 'generating';
            this.aiError = '';
            this.aiResult = '';
            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            this.aiAbortController = new AbortController();
            let rawResult = '';

            try {
                const response = await api.post(`/editor/documents/${this.document.id}/inline-ai`, {
                    action: nextAction,
                    instruction,
                    selection: this.aiTarget.selection || '',
                    block_markdown: this.aiTarget.blockMarkdown || '',
                    document_context: this.aiTarget.documentMarkdown || this.document.content || '',
                    model: this.model,
                }, {
                    signal: this.aiAbortController.signal,
                });

                const stream = response.body
                    .pipeThrough(new TextDecoderStream())
                    .pipeThrough(new EventSourceParserStream());
                const reader = stream.getReader();

                while (true) {
                    const { value, done } = await reader.read();

                    if (done) {
                        break;
                    }

                    const delta = inlineAiStreamDelta(value.event, value.data);
                    if (delta) {
                        rawResult += delta;
                        this.aiResult = normalizeInlineAiOutput(rawResult);
                        this.renderAiDraft(this.aiResult);
                    }

                    if (value.event === 'error') {
                        throw new Error(value.data || __('Generation failed.'));
                    }
                }

                this.aiResult = normalizeInlineAiOutput(rawResult);

                if (!this.aiResult.trim()) {
                    this.aiError = __('AI returned no usable text. Try selecting text or using a custom instruction.');
                    this.aiStatus = 'error';
                    return;
                }

                this.aiStatus = 'done';
                this.renderAiDraft(this.aiResult);
            } catch (error) {
                if (error?.name === 'AbortError') {
                    return;
                }

                console.error(error);
                this.aiError = error?.message || __('Generation failed.');
                this.aiStatus = 'error';
            } finally {
                this.aiAbortController = null;
            }
        },

        insertMarkdownAt(index = null, markdown = '') {
            if (!this.editor || !this.canEditDocument || !markdown.trim()) return;

            const count = this.editor.blocks.getBlocksCount();
            const base = Number.isFinite(Number(index)) && index !== null
                ? Number(index)
                : this.editor.currentBlockIndex();

            this.editor.insertBlocks(
                Math.max(-1, Math.min(base, count - 1)) + 1,
                markdownToEditorData(markdown).blocks,
                { focus: true }
            );
        },

        /** The footer of a result that could not be shown in place. */
        applyAiResult(mode = null) {
            if (!String(this.aiResult || '').trim() || !this.aiTarget) return;

            if (mode === 'insert') {
                this.insertAiDraftBelow();
                return;
            }

            this.acceptAiDraft();
        },

        async copyAiResult() {
            const result = String(this.aiResult || '');
            if (!result.trim()) return;

            await navigator.clipboard.writeText(result);
            toast.success(__('Copied to clipboard.'));
        },

        askAiInChat() {
            if (!this.aiTarget) return;

            const actionLabel = EDITOR_AI_ACTIONS.find(item => item.id === this.aiAction)?.label || __('Ask AI');
            const parts = [
                `${actionLabel}: ${this.inlineAiInstruction(this.aiAction || 'custom') || __('Review this document excerpt.')}`,
                this.aiTarget.selection ? `Selection:\n${this.aiTarget.selection}` : null,
                !this.aiTarget.selection && this.aiTarget.blockMarkdown ? `Block:\n${this.aiTarget.blockMarkdown}` : null,
                this.aiResult ? `Preview:\n${this.aiResult}` : null,
            ].filter(Boolean);

            window.dispatchEvent(new CustomEvent('editor-ask-chat', {
                detail: {
                    prompt: parts.join('\n\n'),
                    quote: this.aiTarget.selection || this.aiTarget.blockMarkdown || '',
                },
            }));

            this.closeAiPopover();
        },

        scheduleSave() {
            if (this.conflict) {
                this.saveState = 'conflict';
                return;
            }

            clearTimeout(this.saveTimer);
            this.saveState = 'dirty';
            this.saveTimer = setTimeout(() => this.save(), AUTOSAVE_DELAY);
        },

        async save() {
            if (!this.canEditDocument || !this.editor || !this.document?.id) return;

            if (this.conflict) {
                this.saveState = 'conflict';
                return;
            }

            if (this.isSaving) {
                this.saveAgain = true;
                return;
            }

            this.isSaving = true;
            this.saveState = 'saving';

            try {
                const payload = await this.buildSavePayload();

                if (!navigator.onLine) {
                    this.queueSave(payload, 0);
                    this.saveState = 'offline';
                    return;
                }

                const response = await api.patch(`/editor/documents/${this.document.id}`, payload);
                await this.applySaveResponse(response.data);
            } catch (error) {
                await this.handleSaveError(error);
            } finally {
                this.isSaving = false;

                if (this.saveAgain) {
                    this.saveAgain = false;
                    this.scheduleSave();
                }
            }
        },

        // Synchronous: the page that is being left builds one too (pagehide).
        buildSavePayload() {
            const compacted = this.currentEditorData();
            this.titleFromHeading(compacted);
            const markdown = editorDataToMarkdown(compacted);
            this.updateCharacterCount(markdown);

            return {
                // The server refuses more than 255 characters (422, never retried): a long
                // pasted title or opening heading left the page « Save error » (r29).
                title: String(this.document.title || '').slice(0, 255) || null,
                content: markdown,
                editor_value: compacted,
                base_editor_value: this.lastSavedEditorValue || this.document.editor?.value || blankEditorData(),
                editor_version: this.document.editor?.version || 0,
                tab_id: this.tabId,
            };
        },

        async applySaveResponse(document) {
            if (!document) {
                return;
            }

            const wasMerged = document.collaboration?.status === 'merged';

            if (wasMerged) {
                await this.applyRemoteDocument(document);
                toast.success(document.collaboration.message || __('Remote changes were merged with your edits.'));
            } else {
                this.document = document;
                this.lastSavedContent = document.content || '';
                this.lastSavedEditorValue = sanitizeEditorData(document.editor?.value || blankEditorData());
                this.updateCharacterCount(this.lastSavedContent);
                this.saveState = 'saved';
                this.renderCommentBubbles();
            }

            this.clearQueuedSave();
            this.retryAttempt = 0;
            this.broadcastDocumentSaved(document);
        },

        async handleSaveError(error) {
            // The server merges whatever it can; what it refuses, the person
            // settles. Sending this page's text again on the newer version
            // would undo what the server has had since.
            if (error?.response?.status === 409) {
                this.handleConflict(error.response.data?.document || null, error.response.data?.conflicts || []);
                return;
            }

            if (isRetriableSaveError(error)) {
                const payload = await this.buildSavePayload();
                this.queueSave(payload, this.retryAttempt + 1);
                this.saveState = navigator.onLine ? 'queued' : 'offline';
                this.scheduleQueuedRetry();
                return;
            }

            console.error(error);
            this.saveState = 'error';
        },

        queueSave(payload, attempt = 0) {
            if (!this.queueKey) return;

            const queued = {
                payload,
                attempt,
                queued_at: new Date().toISOString(),
                source_tab_id: this.tabId,
            };

            this.retryAttempt = attempt;
            localStorage.setItem(this.queueKey, JSON.stringify(queued));
        },

        readQueuedSave() {
            if (!this.queueKey) return null;

            try {
                return JSON.parse(localStorage.getItem(this.queueKey) || 'null');
            } catch (error) {
                localStorage.removeItem(this.queueKey);
                return null;
            }
        },

        isQueuedSaveStale(queued) {
            const queuedVersion = Number(queued?.payload?.editor_version);
            const currentVersion = Number(this.document?.editor?.version || 0);

            return Number.isFinite(queuedVersion)
                && Number.isFinite(currentVersion)
                && currentVersion > queuedVersion;
        },

        clearQueuedSave() {
            if (!this.queueKey) return;

            localStorage.removeItem(this.queueKey);
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        },

        scheduleQueuedRetry() {
            clearTimeout(this.retryTimer);

            if (!navigator.onLine || this.conflict) {
                return;
            }

            this.retryTimer = setTimeout(() => this.flushQueuedSave(), saveRetryDelay(this.retryAttempt));
        },

        /**
         * A save an earlier page could not finish (left with the save on its
         * way, or cut off by the network) waits in the queue. This page takes
         * that writing back as its own unsaved change, on the version it was
         * written from, and saves it as usual: the server merges it with what
         * it has had since, and the page shows what is kept.
         */
        restoreQueuedSave() {
            const payload = this.readQueuedSave()?.payload;

            if (!payload?.editor_value || !this.editor || !this.canEditDocument) {
                return;
            }

            // Already shown: the server had it when this page was made.
            if (!this.editor.syncBlocks(editorValue(payload.editor_value).blocks)) {
                this.clearQueuedSave();
                return;
            }

            // The change above has scheduled its save, which reads these.
            this.document.editor = { ...this.document.editor, version: Number(payload.editor_version) || 0 };
            this.lastSavedEditorValue = sanitizeEditorData(payload.base_editor_value);
        },

        async flushQueuedSave() {
            const queued = this.readQueuedSave();

            if (!queued || !this.document?.id || this.isSaving) {
                return;
            }

            if (this.isQueuedSaveStale(queued) && !queued.payload?.base_editor_value) {
                this.retryAttempt = 0;
                this.clearQueuedSave();
                this.saveState = 'saved';
                return;
            }

            if (!navigator.onLine) {
                this.saveState = 'offline';
                return;
            }

            this.isSaving = true;
            this.saveState = queued.attempt > 0 ? 'retrying' : 'queued';

            try {
                const response = await api.patch(`/editor/documents/${this.document.id}`, queued.payload);
                await this.applySaveResponse(response.data);
            } catch (error) {
                if (error?.response?.status === 409) {
                    this.handleConflict(error.response.data?.document || null, error.response.data?.conflicts || []);
                    return;
                }

                if (isRetriableSaveError(error)) {
                    this.queueSave(queued.payload, Number(queued.attempt || 0) + 1);
                    this.saveState = navigator.onLine ? 'queued' : 'offline';
                    this.scheduleQueuedRetry();
                    return;
                }

                console.error(error);
                this.saveState = 'error';
            } finally {
                this.isSaving = false;
            }
        },

        handleOnline() {
            this.isOnline = true;
            this.flushQueuedSave();
        },

        handleOffline() {
            this.isOnline = false;

            if (this.saveState !== 'saved') {
                this.saveState = 'offline';
            }
        },

        broadcastDocumentSaved(document) {
            if (!document?.id) return;

            const message = {
                type: 'saved',
                tabId: this.tabId,
                document,
                version: Number(document.editor?.version || 0),
                updatedAt: document.editor?.updated_at || null,
            };

            this.lastBroadcastVersion = message.version;
            localStorage.setItem(editorStorageKey(document.id, 'last-save'), JSON.stringify(message));
            this.documentChannel?.postMessage(message);
        },

        handleStorageEvent(event) {
            if (!this.document?.id) return;

            if (event.key === editorStorageKey(this.document.id, 'last-save') && event.newValue) {
                try {
                    this.handleDocumentBroadcast(JSON.parse(event.newValue));
                } catch (error) {
                    // Ignore malformed storage events.
                }
            }
        },

        handleDocumentBroadcast(message) {
            if (!message || message.type !== 'saved' || message.tabId === this.tabId) {
                return;
            }

            const remoteVersion = Number(message.version || 0);
            const currentVersion = Number(this.document?.editor?.version || 0);

            if (remoteVersion <= currentVersion || remoteVersion <= this.lastBroadcastVersion) {
                return;
            }

            if (['dirty', 'saving', 'queued', 'retrying', 'offline', 'error'].includes(this.saveState)) {
                this.handleConflict(message.document);
                return;
            }

            this.applyRemoteDocument(message.document);
        },

        /**
         * The side chat's assistant wrote in this document on the server.
         * The page takes its text as one step undo takes back, and shows
         * which blocks moved.
         */
        async applyAgentEdit(edit = {}) {
            if (!this.editor || !edit.success || String(edit.document_id) !== String(this.document?.id)) {
                return;
            }

            if (this.saveState !== 'saved' || this.isSaving) {
                // Unsaved writing goes through the save, which merges it with
                // the assistant's change block by block.
                await this.save();
            } else {
                const response = await api.get(`/editor/documents/${this.document.id}`);
                const remote = response.data;

                this.document = remote;
                this.lastSavedContent = remote.content || '';
                this.lastSavedEditorValue = sanitizeEditorData(remote.editor?.value || blankEditorData());
                this.lastBroadcastVersion = Number(remote.editor?.version || 0);
                this.editor.quietly(() => this.editor.syncBlocks(editorValue(remote.editor?.value).blocks));
                this.historyTick += 1;
                this.updateCharacterCount(this.lastSavedContent);
                this.saveState = 'saved';
                this.broadcastDocumentSaved(remote);
            }

            this.flashAgentBlocks(edit.changed_block_ids);
            // A media the assistant placed while it is still being made gets its file when ready (e12).
            this.followMedia();
            toast.success(edit.summary || __('The assistant edited the document.'));
        },

        /** A glow on what the assistant just wrote, and the first of it in view. */
        flashAgentBlocks(ids = [], { block: where = 'nearest' } = {}) {
            const blocks = (Array.isArray(ids) ? ids : [])
                .map(id => this.editor.blockAt(this.editor.blockIndexById(id)))
                .filter(Boolean);

            if (blocks.length === 0) {
                return;
            }

            this.editor.setOverlay('agent', blocks.map(block => ({
                node: block.pos,
                class: 'avata-editor-agent-written',
            })));
            this.editor.blockElement(blocks[0].index)?.scrollIntoView({ block: where, behavior: 'smooth' });
            clearTimeout(this.agentFlashTimer);
            this.agentFlashTimer = setTimeout(() => this.editor?.setOverlay('agent', null), 2800);
        },

        async applyRemoteDocument(document) {
            if (!document) return;

            this.document = document;
            this.lastSavedContent = document.content || '';
            this.lastSavedEditorValue = sanitizeEditorData(document.editor?.value || blankEditorData());
            this.updateCharacterCount(this.lastSavedContent);
            this.lastBroadcastVersion = Number(document.editor?.version || 0);

            if (this.editor && document.editor?.value) {
                await this.editor.isReady;
                this.isApplyingRemote = true;

                try {
                    // The inline AI's target points into the text being replaced.
                    if (this.aiPopoverOpen) {
                        this.closeAiPopover();
                    }

                    await this.editor.render(editorValue(document.editor.value));
                    this.historyTick += 1;
                } finally {
                    this.isApplyingRemote = false;
                }
            }

            this.saveState = 'saved';
            this.renderCommentBubbles();
        },

        handleConflict(remoteDocument, conflicts = []) {
            this.conflict = {
                document: remoteDocument,
                version: remoteDocument?.editor?.version || null,
                updated_at: remoteDocument?.editor?.updated_at || null,
                conflicts,
            };
            this.saveState = 'conflict';
            this.clearQueuedSave();
        },

        async reloadRemoteVersion() {
            if (!this.conflict?.document) return;

            const remoteDocument = this.conflict.document;
            this.conflict = null;
            await this.applyRemoteDocument(remoteDocument);
            toast.success(__('Latest version loaded.'));
        },

        keepLocalVersion() {
            if (!this.conflict?.document) return;

            const remoteVersion = this.conflict.document.editor?.version || this.document.editor?.version || 0;
            this.document.editor = {
                ...(this.document.editor || {}),
                version: remoteVersion,
            };
            this.conflict = null;
            this.saveAgain = false;
            this.scheduleSave();
        },

        async loadConversation() {
            if (!this.document?.id) return;
            if (this.conversation || this.conversationLoading) {
                return this.conversationLoading;
            }

            this.conversationLoadFailed = false;

            this.conversationLoading = api.post(
                    `/editor/documents/${this.document.id}/conversation`,
                    {},
                    { errorHandler: false }
                )
                .then((response) => {
                    this.conversation = response.data;
                    this.contextEnabled = this.conversation?.meta?.editor_document_context_enabled !== false;
                    return this.conversation;
                })
                .catch((error) => {
                    this.conversationLoadFailed = true;
                    console.error(error);
                    return null;
                })
                .finally(() => {
                    this.conversationLoading = null;
                });

            return this.conversationLoading;
        },

        async loadReview() {
            if (!this.document?.id) return;
            if (this.reviewLoaded || this.reviewLoading) {
                return this.reviewLoading;
            }

            this.reviewLoading = api.get(`/editor/documents/${this.document.id}/review`)
                .then((response) => {
                    this.reviewState = {
                        comments: [],
                        suggestions: [],
                        ...(response.data.state || {}),
                    };
                    this.reviewVersion = response.data.version || 0;
                    this.reviewLoaded = true;
                    this.queueCommentBubbleRender();
                    return this.reviewState;
                })
                .catch((error) => {
                    console.error(error);
                    return null;
                })
                .finally(() => {
                    this.reviewLoading = null;
                });

            return this.reviewLoading;
        },

        queueCommentBubbleRender() {
            this.renderCommentBubbles();
            // Once more when fonts and the sidebars have settled.
            window.setTimeout(() => this.renderCommentBubbles(), 250);
        },

        /** After an edit: markers and rail follow the text, once per frame. */
        queueOverlayRefresh() {
            if (this.overlayFrame) {
                return;
            }

            this.overlayFrame = window.requestAnimationFrame(() => {
                this.overlayFrame = null;
                this.renderCommentBubbles();
                this.queueFloatingPanelReposition();
            });
        },

        async saveReviewState() {
            if (!this.document?.id) return;

            try {
                const response = await api.patch(`/editor/documents/${this.document.id}/review`, {
                    state: this.reviewState,
                    version: this.reviewVersion || 0,
                });

                this.reviewState = {
                    comments: [],
                    suggestions: [],
                    ...(response.data.state || {}),
                };
                this.reviewVersion = response.data.version || 0;
                this.queueCommentBubbleRender();
                return true;
            } catch (error) {
                if (error?.response?.status === 409) {
                    this.reviewState = {
                        comments: [],
                        suggestions: [],
                        ...(error.response.data.state || {}),
                    };
                    this.reviewVersion = error.response.data.version || 0;
                    this.queueCommentBubbleRender();
                    toast.error(__('Comments were reloaded from another tab.'));
                    return false;
                }

                throw error;
            }
        },

        applyReviewResponse(data = {}) {
            this.reviewState = {
                comments: [],
                suggestions: Array.isArray(this.reviewState?.suggestions) ? this.reviewState.suggestions : [],
                ...(data.state || {}),
            };
            this.reviewVersion = data.version || this.reviewVersion || 0;
            this.reviewLoaded = true;
            this.queueCommentBubbleRender();
        },

        async toggleContext() {
            if (!this.document?.id || !this.conversation?.id) return;

            this.contextEnabled = !this.contextEnabled;
            try {
                const response = await api.patch(
                    `/editor/documents/${this.document.id}/conversation/${this.conversation.id}/context`,
                    { enabled: this.contextEnabled }
                );
                this.conversation = response.data;
            } catch (error) {
                this.contextEnabled = !this.contextEnabled;
            }
        },

        /**
         * « Present to the client » (e25): the page, saved, becomes a presentation
         * of its folder, and the client's view opens in a new tab — opened on the
         * click, or the browser would take it for a pop-up.
         */
        async presentDocument(mode = 'new') {
            if (!this.document?.id || this.presenting) return;

            const tab = window.open('', '_blank');
            this.presenting = true;
            try {
                if (this.saveState === 'dirty') {
                    clearTimeout(this.saveTimer);
                    await this.save();
                }
                const response = await api.post(`/editor/documents/${this.document.id}/present`, { mode });
                window.modal.close();
                toast.success(mode === 'append' && !response.data.appended
                    ? __('This folder had no presentation yet: a new one was made with this page.')
                    : __('The presentation is ready: here is what the client will see.'));
                // No new tab (blocked): the preview takes this one, the page is saved.
                if (tab) tab.location.href = response.data.preview_url;
                else window.location.href = response.data.preview_url;
            } catch {
                tab?.close();
                toast.error(__('Could not make the presentation.'));
            } finally {
                this.presenting = false;
            }
        },

        /** The Routines that write in this page (e18): theirs, set on the Routines page. */
        async loadPageRoutines() {
            if (!this.document?.id) return;
            try {
                const response = await api.get('/missions/triggers', {}, { errorHandler: false });
                this.pageRoutines = (response.data?.data || [])
                    .filter(trigger => trigger.payload?.mission?.document_id === this.document.id && trigger.status !== 'deleted');
            } catch {
                this.pageRoutines = [];
            }
        },

        pageRoutineWhen(routine) {
            if (routine.status !== 'active') return __('Paused');
            const next = Number(routine.next_at || routine.payload?.next_at);
            return next && next < 4102444800 ? __('Next run :when').replace(':when', relativeTime(next * 1000)) : '';
        },

        /** « Run now »: the run writes in the page, which shows it when it lands. */
        async runPageRoutine(routine) {
            // Starting takes a few seconds: the button turns while it does, and a second
            // click does not pay for a second run.
            if (this.routineStarting) return;
            this.routineStarting = routine.id;
            try {
                await api.post(`/missions/triggers/${routine.id}/run`, {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                toast.show(__('The Routine is running: the page updates when it writes.'), 'ti ti-clock-play');
            } catch {
                toast.error(__('Could not run the Routine.'));
            } finally {
                this.routineStarting = null;
            }
        },

        async togglePageRoutine(routine) {
            const action = routine.status === 'active' ? 'pause' : 'resume';
            try {
                await api.post(`/missions/triggers/${routine.id}/${action}`, {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                await this.loadPageRoutines();
            } catch {
                toast.error(__('Could not change the Routine.'));
            }
        },

        /** A point on the render being annotated (e26), where it was clicked, its remark to write. */
        addAnnotation(event) {
            if (!this.annotation || this.annotation.notes.length >= 8) return;
            const box = event.currentTarget.getBoundingClientRect();
            const clamp = value => Math.min(1, Math.max(0, value));
            this.annotation.notes.push({
                key: Date.now(),
                x: clamp((event.clientX - box.left) / box.width),
                y: clamp((event.clientY - box.top) / box.height),
                text: '',
            });
            this.$nextTick(() => this.$root.querySelector('[data-annotation-note]:last-of-type input')?.focus());
        },

        /** The remarks go to the Studio as a retouch: the image's own Edit (brush), or a new take of the video. */
        sendAnnotations() {
            const { index, data } = this.annotation || {};
            const notes = (this.annotation?.notes || [])
                .filter(note => note.text.trim())
                .map(({ x, y, text }) => ({ x, y, text: text.trim() }));
            if (!data || notes.length === 0) return;

            window.modal.close();
            this.annotation = null;
            const image = data.asset_type !== 'video';
            this.openDocumentStudio(image ? 'image' : 'video', index, {
                source: { id: data.library_item_id, gesture: image ? 'edit' : 'remix', notes },
                replace: image,
            });
        },

        /** The annotation in the Studio box (e26), as the Image studio does it for a client's points. */
        applyAnnotations(island, notes, kind) {
            applyStudioAnnotations(island, notes, kind);
        },

        /** « Edit the film » (e24): the page's finished media, in the page's order, all ticked. */
        openMountFilm() {
            const kinds = { video: __('Video'), audio: __('Sound'), image: __('Image') };
            this.filmMedia = (this.editor?.saveSync().blocks || [])
                .filter(block => block.type === 'avataworkAsset' && block.data?.library_item_id && kinds[block.data.asset_type] && block.data.preview_url)
                .map(block => ({
                    id: block.data.library_item_id,
                    title: block.data.title || kinds[block.data.asset_type],
                    kind: block.data.asset_type,
                    label: kinds[block.data.asset_type],
                    url: block.data.preview_url,
                    thumb: block.data.thumbnail_url || '',
                    checked: true,
                }));
            window.modal.open('editor-mount-modal');
            // A film already edited (by the page, an Agent or the chat) is not a shot of the next one: the server knows them.
            if (this.filmMedia.some(media => media.kind === 'video')) {
                api.get(`/editor/documents/${this.document.id}/assets`, { items: this.filmMedia.map(media => media.id).join(',') })
                    .then(({ data }) => {
                        const films = new Set((data?.data || []).filter(asset => asset.edited_film).map(asset => asset.metadata?.library_item_id));
                        this.filmMedia.forEach((media) => { if (films.has(media.id)) media.checked = false; });
                    })
                    .catch(() => {});
            }
        },

        /**
         * The film without an Agent (e24): edited by the server in the page's order,
         * placed at the end of the page with the way to its edit in the montage editor.
         */
        async mountFilm() {
            const items = this.filmMedia.filter(media => media.checked).map(media => media.id);
            if (items.length === 0 || this.filmMounting) return;

            this.filmMounting = true;
            try {
                const response = await api.post(`/editor/documents/${this.document.id}/film`, { items });
                const { block, edit_url: editUrl } = response.data || {};
                const link = document.createElement('a');
                link.href = editUrl;
                link.textContent = __('Open the film in the montage editor');
                const blocks = [
                    ...(block ? [{ type: 'avataworkAsset', data: assetStoredData(block) }] : []),
                    ...(editUrl ? [{ type: 'paragraph', data: { text: link.outerHTML } }] : []),
                ];
                window.modal.close();
                this.placeBlocks(blocks, this.editor.state.doc.childCount - 1);
                toast.success(__('The film is edited and placed at the end of the page.'));
            } catch (error) {
                console.error(error);
            } finally {
                this.filmMounting = false;
            }
        },

        /**
         * The request goes to the page's chat with its media attached, in order:
         * the chat hands it to an Agent (call_agent), whose card says the price
         * before anything runs. It waits there to be sent, not sent for the person.
         */
        askToMountFilm() {
            const chosen = this.filmMedia.filter(media => media.checked).slice(0, 10);
            if (chosen.length === 0) return;

            const text = editorDataToMarkdown({
                blocks: this.editor.saveSync().blocks.filter(block => ['paragraph', 'header', 'list', 'quote'].includes(block.type)),
            }).trim().slice(0, 3000);
            const prompt = [
                __('Edit a film from the attached media, in this order, without generating anything:'),
                ...chosen.map((media, index) => `${index + 1}. « ${media.title} » (${media.label})`),
                text ? `${__('What the page says, to follow:')}\n${text}` : '',
                __('Once the film is rendered, put it at the end of this document.'),
            ].filter(Boolean).join('\n');

            window.modal.close();
            this.chatOpen = true;
            window.dispatchEvent(new CustomEvent('editor-ask-chat', {
                detail: { prompt, library: chosen.map(({ id, url, title, kind }) => ({ id, url, title, kind })) },
            }));
            toast.show(__('The request is ready in the chat: send it to hand the edit to an Agent.'), 'ti ti-movie');
        },

        /** Pages to link to (e19): the folder's first, then the latest worked on; never this one. */
        async pageChoices(query = '') {
            const ask = params => api.get('/library/documents', { sort: 'updated_at:desc', limit: 8, ...(query ? { query } : {}), ...params })
                .then(response => response.data?.data || [])
                .catch(() => []);
            const folderId = this.document?.work_folder?.id;
            const [inFolder, others] = await Promise.all([folderId ? ask({ work_folder: folderId }) : [], ask({})]);
            const seen = new Set([this.document?.id]);

            return [...inFolder, ...others].filter(page => !seen.has(page.id) && seen.add(page.id)).slice(0, 10);
        },

        /** The block's address (e19): the page opens on it. */
        async copyBlockLink(index) {
            const id = this.editor?.blockId(index);
            if (!id || !this.document?.id) return;

            const url = new URL(`/app/editor/${this.document.id}`, window.location.origin);
            url.hash = `block-${id}`;
            try {
                await navigator.clipboard.writeText(url.href);
                toast.show(__('Link to the block copied.'), 'ti ti-link');
            } catch {
                toast.error(__('Could not copy the link.'));
            }
        },

        // The pages of the document's folder (e19), for the « Folder › » menu of the head bar.
        async loadFolderPages() {
            const folderId = this.document?.work_folder?.id;
            if (!folderId || this.folderPagesLoading) return;

            this.folderPagesLoading = true;
            try {
                const response = await api.get('/library/documents', { work_folder: folderId, sort: 'updated_at:desc', limit: 50 });
                this.folderPages = Array.isArray(response.data?.data) ? response.data.data : [];
            } catch {
                this.folderPages = [];
            } finally {
                this.folderPagesLoading = false;
            }
        },

        /** `more`: the next, older page (r29), after the one shown. */
        async loadRevisions(more = false) {
            if (!this.document?.id || this.revisionsLoading) return;
            if (more && this.revisionsNextOffset === null) return;

            this.revisionsLoading = true;
            try {
                const response = await api.get(`/editor/documents/${this.document.id}/revisions`, more ? { offset: this.revisionsNextOffset } : {});
                const page = Array.isArray(response.data?.data) ? response.data.data : [];
                this.revisions = more ? this.revisions.concat(page) : page;
                this.revisionsNextOffset = response.data?.next_offset ?? null;
                this.revisionsRoutine = response.data?.routine || null;
            } catch (error) {
                console.error(error);
                toast.error(__('Could not load history.'));
            } finally {
                this.revisionsLoading = false;
            }
        },

        // Confirmed in a V5 modal (editor-restore-revision-modal), not window.confirm.
        /**
         * Delete from the head bar's "…" menu (head.twig `remove_fn`). The
         * open document is gone, so stop saving it and leave for the place it
         * came from.
         */
        removeDocument(item) {
            if (!item?.id) return;

            this.isRemoving = true;
            clearTimeout(this.saveTimer);
            this.stopCollaboration();

            api.delete(`/library/documents/${item.id}`)
                .then(() => {
                    this.clearQueuedSave();
                    toast.defer(__('Item has been deleted successfully.'));
                    window.location.href = item.work_folder?.href || '/app/library/documents';
                })
                .catch(() => {
                    this.isRemoving = false;
                    this.startCollaboration();
                });
        },

        /** The document's activity (e20), in the right panel beside its Details. */
        openActivity() {
            this.activityRevision = null;
            this.activityComparison = null;
            window.sidebar?.toggle('activity');
            if (window.sidebar?.isOpen('activity')) this.loadRevisions();
        },

        /** Who made a version: a person, the assistant on their say-so, a restore. */
        revisionOrigin(revision) {
            const name = this.collaboratorName({ user: revision?.user });

            return {
                agent: __('Assistant · authorized by :name'),
                routine: __('Routine · authorized by :name'),
                restore: __('Restored by :name'),
            }[revision?.reason]?.replace(':name', name) || name;
        },

        revisionWhen(revision) {
            return relativeTime(Number(revision?.created_at) * 1000);
        },

        revisionChangesLabel(revision) {
            const { added = 0, removed = 0, changed = 0 } = revision?.changes || {};
            const count = added + removed + changed;

            if (count === 0) return __('No change to the blocks');
            return count === 1 ? __('1 block touched') : __(':count blocks touched').replace(':count', count);
        },

        /** A version against the one before it, both as this person may see them. */
        async compareRevision(revision) {
            if (!revision?.id || this.activityComparing) return;

            this.activityRevision = revision;
            this.activityComparing = true;
            try {
                const response = await api.get(`/editor/documents/${this.document.id}/revisions/${revision.id}`);
                const data = response.data || {};
                const before = data.previous?.title ?? data.title;
                this.activityComparison = {
                    first: !data.previous,
                    rows: blockChanges(data.previous?.value?.blocks || [], data.value?.blocks || []),
                    title: (before || '') !== (data.title || '') ? { before: before || '', after: data.title || '' } : null,
                };
            } catch {
                this.activityRevision = null;
                toast.error(__('Could not load this version.'));
            } finally {
                this.activityComparing = false;
            }
        },

        /** What the version changed, block by block, the blocks left alone folded into a line. */
        renderRevisionChanges(element) {
            element.replaceChildren();
            const comparison = this.activityComparison;
            if (!comparison || !this.editor) return;

            const text = (block) => {
                const holder = document.createElement('div');
                holder.append(this.editor.renderBlocks([block]));
                // A list's items, a table's rows: one per line.
                holder.querySelectorAll('p, li, h1, h2, h3, blockquote, pre, tr').forEach(element => element.append('\n'));
                return holder.textContent.replace(/\n{2,}/g, '\n').trim();
            };
            const card = (content) => {
                const box = document.createElement('div');
                box.className = 'rounded-xl border border-line-dimmed p-3 whitespace-pre-line break-words';
                box.append(content);
                element.append(box);
            };
            let same = 0;
            const fold = () => {
                if (same === 0) return;
                const line = document.createElement('p');
                line.className = 'px-1 text-xs text-content-dimmed';
                line.textContent = same === 1 ? __('1 unchanged block') : __(':count unchanged blocks').replace(':count', same);
                element.append(line);
                same = 0;
            };

            if (comparison.title) {
                card(wordDiffFragment(wordDiff(comparison.title.before, comparison.title.after) || [{ type: 'added', text: comparison.title.after }]));
            }
            comparison.rows.forEach((row) => {
                if (row.type === 'same') {
                    same += 1;
                    return;
                }

                fold();
                const after = text(row.block);
                const parts = row.type === 'changed' ? wordDiff(text(row.before), after) : [{ type: row.type, text: after }];
                card(wordDiffFragment(parts || [{ type: 'added', text: after }]));
            });
            fold();
        },

        askRestoreRevision(revision) {
            if (!revision?.id) return;
            this.pendingRevision = revision;
            window.modal.open('editor-restore-revision-modal');
        },

        async restoreRevision(revision) {
            if (!revision?.id || this.restoringRevision) return;

            this.restoringRevision = true;
            try {
                const response = await api.post(`/editor/documents/${this.document.id}/revisions/${revision.id}/restore`);
                window.modal.close();
                this.pendingRevision = null;
                await this.applyRemoteDocument(response.data);
                toast.success(__('Version restored.'));
                this.activityRevision = null;
                this.activityComparison = null;
                if (window.sidebar?.isOpen('activity')) this.loadRevisions();
            } catch (error) {
                console.error(error);
                toast.error(__('Could not restore version.'));
            } finally {
                this.restoringRevision = false;
            }
        },

        async openCommentComposer(context = {}) {
            if (!this.editor) return;

            this.commentOpenRequestId += 1;

            const snapshot = this.selectionSnapshot(context);
            const index = this.commandBlockIndex(snapshot, context);

            // Keys typed from now on belong to the comment, never to the text
            // still selected under it.
            this.editor.view.dom.blur();

            // The card opens at once and takes the keys; waiting for the
            // thread list first let a quick typist write over the selection.
            void this.loadReview();

            const block = this.editor.blockAt(index);
            const excerpt = normalizeCommentText(snapshot.text || block?.node.textContent || '') || __('Block');

            this.commentTarget = {
                block_id: block?.node.attrs.blockId || `block-${index}`,
                block_index: index,
                excerpt: excerpt.slice(0, 240),
                range: block && snapshot.range && !snapshot.isMultiBlock
                    ? commentRangeMeta(block, snapshot.range)
                    : null,
            };
            this.commentDraft = '';
            this.activeCommentId = null;
            const anchor = {
                event: context.event,
                rect: context.rect || snapshot.rect,
                blockIndex: index,
            };
            this.commentPanelAnchor = {
                blockIndex: index,
            };
            this.commentComposerOpen = true;
            this.commentOpenedAt = Date.now();
            this.positionCommentPanel(anchor);
            this.$nextTick(() => {
                this.resizeVisibleCommentTextareas();
                this.positionCommentPanel(anchor);
                this.focusWhenShown('.avata-editor-comment-composer textarea');
            });
        },

        /** Focus a field once its panel has finished appearing (x-show transitions). */
        focusWhenShown(selector, attempts = 20) {
            const field = this.$root.querySelector(selector);

            if (!field || attempts <= 0) {
                return;
            }

            field.focus({ preventScroll: true });

            if (document.activeElement !== field) {
                window.setTimeout(() => this.focusWhenShown(selector, attempts - 1), 25);
            }
        },

        closeCommentComposer() {
            this.commentOpenRequestId += 1;
            this.commentComposerOpen = false;
            this.commentDraft = '';
            this.commentTarget = null;
            this.commentPanelAnchor = null;
        },

        closeActiveComment() {
            this.activeCommentId = null;
            this.commentPanelAnchor = null;
        },

        closeCommentPanels() {
            this.closeCommentComposer();
            this.closeActiveComment();
        },

        /** `#block-…` lights the block (e19); `#comment-…` opens its thread, as a mention's link does (e21). */
        async openFromAddress() {
            const hash = decodeURIComponent(window.location.hash.slice(1));
            if (!this.editor || !hash) return;

            if (hash.startsWith('block-')) {
                this.flashAgentBlocks([hash.slice(6)], { block: 'center' });
                return;
            }

            if (hash.startsWith('comment-')) {
                await this.loadReview();
                const comment = this.comments.find(item => item.id === hash.slice(8));
                if (!comment) return;

                const index = comment.block_id ? this.editor.blockIndexById(comment.block_id) : comment.block_index;
                this.editor.blockElement(index)?.scrollIntoView({ block: 'center' });
                this.$nextTick(() => this.openActiveComment(comment.id));
            }
        },

        /** « @ » in a comment (e21): the people who can read the page, and the Assistant (e16). */
        async updateCommentMention(event, field) {
            const element = event.target;
            const match = /(^|\s)@([^\s@]{0,24})$/u.exec(element.value.slice(0, element.selectionStart));
            if (!match) {
                this.commentMention = null;
                return;
            }

            this.mentionPeople ??= await api.get(`/editor/documents/${this.document.id}/people`)
                .then(response => response.data?.data || [])
                .catch(() => []);
            const query = match[2].toLowerCase();
            const people = [
                ...(this.canEditDocument ? [{ id: 'assistant', name: __('Assistant') }] : []),
                ...this.mentionPeople,
            ].filter(person => person.name.toLowerCase().includes(query)).slice(0, 6);

            this.commentMention = people.length > 0
                ? { field, element, start: element.selectionStart - match[2].length - 1, end: element.selectionStart, people, active: 0 }
                : null;
        },

        pickCommentMention(person) {
            const mention = this.commentMention;
            if (!mention || !person) return;

            const value = mention.element.value;
            const next = `${value.slice(0, mention.start)}@${person.name} ${value.slice(mention.end)}`;
            if (mention.field === 'comment') {
                this.commentDraft = next;
            } else {
                this.replyDrafts[mention.field] = next;
            }
            this.commentMention = null;
            this.$nextTick(() => {
                const at = mention.start + person.name.length + 2;
                mention.element.focus();
                mention.element.setSelectionRange(at, at);
            });
        },

        /** The mention list takes the arrows, Enter and Escape while it is open. */
        commentMentionKey(event) {
            const mention = this.commentMention;
            if (!mention) return false;

            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                mention.active = (mention.active + (event.key === 'ArrowDown' ? 1 : -1) + mention.people.length) % mention.people.length;
            } else if (event.key === 'Enter' || event.key === 'Tab') {
                this.pickCommentMention(mention.people[mention.active]);
            } else if (event.key === 'Escape') {
                this.commentMention = null;
            } else {
                return false;
            }

            event.preventDefault();
            event.stopPropagation();
            return true;
        },

        openActiveComment(commentId, anchor = {}) {
            const comment = this.comments.find(item => item.id === commentId) || null;

            if (!comment) {
                return;
            }

            this.activeCommentId = commentId;
            this.commentComposerOpen = false;
            this.commentOpenedAt = Date.now();
            this.commentPanelAnchor = {
                commentId,
                blockIndex: comment?.block_index,
            };
            this.positionCommentPanel({
                ...anchor,
                commentId,
                blockIndex: comment?.block_index,
            });
            this.$nextTick(() => {
                this.resizeVisibleCommentTextareas();
                this.positionCommentPanel({
                    ...anchor,
                    commentId,
                    blockIndex: comment?.block_index,
                });
            });
        },

        resizeCommentTextarea(event) {
            const textarea = event?.target;

            if (!textarea || textarea.tagName !== 'TEXTAREA') {
                return;
            }

            window.requestAnimationFrame(() => {
                textarea.style.height = 'auto';
                textarea.style.height = `${textarea.scrollHeight}px`;

                if (this.commentComposerOpen || this.activeComment) {
                    this.positionCommentPanel();
                }
            });
        },

        resizeVisibleCommentTextareas() {
            this.$nextTick(() => {
                this.$el?.querySelectorAll?.('.avata-editor-comment-input').forEach((textarea) => {
                    this.resizeCommentTextarea({ target: textarea });
                });
            });
        },

        submitCommentOnEnter(event, type = 'comment', comment = null) {
            if (this.commentMentionKey(event)) return;

            const isEnter = event.key === 'Enter'
                || event.key === 'NumpadEnter'
                || event.code === 'Enter'
                || event.code === 'NumpadEnter';

            if (isEnter && event.shiftKey) {
                this.resizeCommentTextarea(event);
                return;
            }

            if (
                !isEnter
                || event.altKey
                || event.ctrlKey
                || event.metaKey
                || event.isComposing
            ) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            this.$nextTick(() => {
                if (type === 'reply') {
                    this.addCommentReply(comment);
                    return;
                }

                this.addComment();
            });
        },

        async addComment() {
            if (!this.commentDraft.trim() || !this.commentTarget) return;
            if (!this.canCommentDocument) {
                toast.error(__('You can read this document, not comment on it.'));
                return;
            }

            const target = { ...this.commentTarget };
            const text = this.commentDraft.trim();
            this.closeCommentComposer();

            try {
                const response = await api.post(`/editor/documents/${this.document.id}/review/comments`, {
                    target,
                    text,
                });
                this.applyReviewResponse(response.data);
                const comment = response.data.comment;
                this.activeCommentId = comment?.id || null;
                this.commentPanelAnchor = {
                    commentId: comment?.id || null,
                    blockIndex: comment?.block_index ?? target.block_index,
                };
                toast.success(__('Comment added.'));
                this.$nextTick(() => this.positionCommentPanel({
                    commentId: comment?.id || null,
                    blockIndex: comment?.block_index ?? target.block_index,
                }));
                this.askAssistantInComment(target, text);
            } catch (error) {
                console.error(error);
                toast.error(__('Could not add comment.'));
            }
        },

        /**
         * « @Assistant » in a comment or a reply (e16): the remark goes to the AI
         * on the passage the thread is about, and its draft opens there, as « Ask
         * AI » does: Accept, Discard, Insert below.
         */
        async askAssistantInComment(target = {}, text = '') {
            const mention = /(^|\s)@(assistant|ia|ai)\b/iu;
            if (!mention.test(text) || !this.canEditDocument || !this.editor) return;

            const byId = target.block_id ? this.editor.blockIndexById(target.block_id) : -1;
            const block = this.editor.blockAt(byId >= 0 ? byId : Number(target.block_index));
            if (!block) return;

            // The passage commented, or the whole block.
            const { positions } = blockTextMap(block);
            const range = target.range || {};
            const from = positions[range.start] ?? block.pos + 1;
            const to = positions[range.end - 1] !== undefined ? positions[range.end - 1] + 1 : block.pos + block.node.nodeSize - 1;
            this.editor.tiptap.commands.setTextSelection({ from, to });

            // The thread steps aside for the draft; it stays in the comments.
            this.closeCommentPanels();
            await this.openAiPopover('custom', { source: 'comment' });
            this.aiPrompt = text.replace(mention, ' ').trim();
            await this.generateInlineAi('custom');
        },

        async addCommentReply(comment) {
            if (!this.canCommentDocument) return;

            const text = String(this.replyDrafts[comment.id] || '').trim();
            if (!text) return;

            this.replyDrafts[comment.id] = '';
            this.resizeVisibleCommentTextareas();
            try {
                const response = await api.post(
                    `/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}/replies`,
                    { text }
                );
                this.applyReviewResponse(response.data);
                this.activeCommentId = comment.id;
                this.askAssistantInComment(comment.target || comment, text);
            } catch (error) {
                this.replyDrafts[comment.id] = text;
                console.error(error);
                toast.error(__('Could not add reply.'));
            }
        },

        async resolveComment(comment) {
            if (!comment) return;

            try {
                const response = await api.patch(
                    `/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}`,
                    { resolved: true }
                );
                this.applyReviewResponse(response.data);
                this.activeCommentId = null;
                this.commentPanelAnchor = null;
            } catch (error) {
                console.error(error);
                toast.error(__('Could not resolve comment.'));
            }
        },

        /** A resolved thread comes back to the page (r10): the server could, no screen did. */
        async reopenComment(comment) {
            if (!comment) return;
            try {
                const response = await api.patch(`/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}`, { resolved: false });
                this.applyReviewResponse(response.data);
                toast.success(__('Comment reopened.'));
            } catch (error) {
                console.error(error);
                toast.error(__('Could not reopen the comment.'));
            }
        },

        startEditComment(comment) {
            this.editingCommentId = comment.id;
            this.commentEditDraft = comment.messages?.[0]?.text || '';
        },

        cancelEditComment() {
            this.editingCommentId = null;
            this.commentEditDraft = '';
        },

        async saveEditComment(comment) {
            const text = this.commentEditDraft.trim();
            if (!comment || !text) return;
            try {
                const response = await api.patch(`/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}`, { text });
                this.applyReviewResponse(response.data);
                this.cancelEditComment();
            } catch (error) {
                console.error(error);
                toast.error(__('Could not save the comment.'));
            }
        },

        /** Two clicks, the second on « Delete? »: a thread and its replies go for good. */
        async deleteComment(comment) {
            if (!comment) return;
            if (this.commentDeleteArmed !== comment.id) {
                this.commentDeleteArmed = comment.id;
                setTimeout(() => { if (this.commentDeleteArmed === comment.id) this.commentDeleteArmed = null; }, 6000);
                return;
            }
            this.commentDeleteArmed = null;
            try {
                const response = await api.delete(`/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}`);
                this.applyReviewResponse(response.data);
                this.activeCommentId = null;
                this.commentPanelAnchor = null;
                toast.success(__('Comment deleted.'));
            } catch (error) {
                console.error(error);
                toast.error(__('Could not delete the comment.'));
            }
        },

        /**
         * Paint the open comments over the text they quote and place their
         * rail buttons. The markers are decorations: the document, its saved
         * form and its history never contain them.
         */
        renderCommentBubbles() {
            if (!this.editor) return;

            if (this.editor.view.composing) {
                // Repainting under an input method would cancel the composition.
                window.setTimeout(() => this.queueOverlayRefresh(), 300);
                return;
            }

            this.renderAttribution();

            if (!this.reviewLoaded) return;

            const blocks = this.editor.allBlocks();
            const markers = [];
            const groups = new Map();

            this.unresolvedComments.forEach((comment) => {
                const found = locateComment(blocks, comment);

                if (!found) {
                    return;
                }

                const active = comment.id === this.activeCommentId;

                if (found.range) {
                    markers.push({
                        ...found.range,
                        class: `avata-editor-comment-marker${active ? ' is-active' : ''}`,
                        attrs: { 'data-comment-id': comment.id },
                    });
                }

                const group = groups.get(found.block.index) || {
                    id: comment.id,
                    blockIndex: found.block.index,
                    at: found.range?.from ?? null,
                    count: 0,
                    active: false,
                };

                group.count += 1;
                group.active = group.active || active;
                groups.set(found.block.index, group);
            });

            if (markers.length > 0 || this.editor.overlayRange('comments')) {
                this.editor.setOverlay('comments', markers.length > 0 ? markers : null);
            }

            this.commentBubbles = Array.from(groups.values(), group => ({
                ...group,
                top: this.railTop(group.blockIndex, group.at),
            }));
            this.renderCollaborationBubbles();
        },

        /** A thin mark in the margin of every block the assistant wrote last. */
        renderAttribution() {
            const authors = this.document?.editor?.authors || {};
            const marks = this.editor.allBlocks()
                .filter(({ node }) => ['agent', 'routine'].includes(authors[node.attrs.blockId]?.kind))
                .map(({ pos }) => ({ node: pos, class: 'avata-editor-by-agent' }));

            if (marks.length > 0 || this.editor.overlayRange('authors')) {
                this.editor.setOverlay('authors', marks.length > 0 ? marks : null);
            }
        },

        /**
         * Beside the block on hover: who wrote it last, when it is someone
         * else than the reader (initials) or the assistant (its mark).
         */
        blockAuthorMark(id) {
            const author = id ? this.document?.editor?.authors?.[id] : null;
            const mine = author?.kind === 'user' && String(author.user_id) === String(this.currentUserSnapshot().id);

            if (!author || mine) {
                return null;
            }

            return {
                icon: { agent: 'ti-sparkles', routine: 'ti-clock-play' }[author.kind] || null,
                text: initials(author.name),
                label: this.blockAuthorLabel(id),
            };
        },

        /** "Written by the assistant · 5 minutes ago", for the block's menu. */
        blockAuthorLabel(id) {
            const author = id ? this.document?.editor?.authors?.[id] : null;

            if (!author) {
                return null;
            }

            // A Routine writes for whoever signed it (e18).
            const who = {
                agent: __('Written by the assistant'),
                routine: __('Written by the Routine “:name”').replace(':name', author.name || __('Routine')),
            }[author.kind] || __('Written by :name').replace(':name', author.name || __('Collaborator'));

            return [who, relativeTime(author.at)].filter(Boolean).join(' · ');
        },

        renderCollaborationBubbles() {
            if (!this.editor) return;

            const groups = new Map();

            this.remoteEditingSessions.forEach((session) => {
                const id = String(session.focused_block_id);
                const index = /^block-\d+$/.test(id) ? Number(id.slice(6)) : this.editor.blockIndexById(id);

                if (this.editor.blockAt(index)) {
                    groups.set(index, [...(groups.get(index) || []), session]);
                }
            });

            this.presenceBadges = Array.from(groups, ([index, sessions]) => ({
                key: index,
                top: this.railTop(index),
                initials: this.collaboratorInitials(sessions[0]),
                name: this.collaboratorName(sessions[0]),
                title: sessions.length === 1
                    ? `${this.collaboratorName(sessions[0])} ${__('is editing this block')}`
                    : `${sessions.length} ${__('collaborators are editing this block')}`,
            }));
        },

        /** How far down the editor a rail marker sits: beside a position in the text, or its block. */
        railTop(blockIndex, position = null) {
            const holder = this.$refs.holder;
            const element = this.editor.blockElement(blockIndex);

            if (!holder || !element) {
                return 0;
            }

            const top = position === null
                ? element.getBoundingClientRect().top
                : this.editor.view.coordsAtPos(position).top;

            return Math.round(top - holder.getBoundingClientRect().top);
        },

        insertMarkdown(markdown) {
            if (!this.editor || !this.canEditDocument || !markdown.trim()) return;

            const range = this.editor.selectionRange();

            this.insertMarkdownAt(
                range ? this.editor.blockRange(range.from, range.to).end : this.editor.blocks.getBlocksCount() - 1,
                markdown
            );
            toast.success(__('Inserted into document.'));
        },

        replaceSelection(markdown) {
            if (!this.editor || !this.canEditDocument || !markdown.trim()) return;

            const blocks = markdownToEditorData(markdown).blocks;
            const range = this.editor.selectionRange();

            if (range && range.to > range.from) {
                this.editor.replaceRange(range, blocks);
            } else {
                // Nothing selected: the block the caret is in.
                const index = this.editor.currentBlockIndex();
                this.editor.replaceBlocks(index, index, blocks, { focus: true });
            }

            toast.success(__('Selection replaced.'));
        },

        async copySelection(context = {}) {
            const text = this.selectionSnapshot(context).text;

            if (!text.trim()) {
                return;
            }

            await navigator.clipboard.writeText(text);
            toast.success(__('Copied to clipboard.'));
        },

        async copyMarkdown() {
            if (this.editor) {
                this.document.content = editorDataToMarkdown(this.currentEditorData());
                this.updateCharacterCount(this.document.content);
            }

            await navigator.clipboard.writeText(this.document.content || '');
            toast.success(__('Document copied to clipboard!'));
        },

        async downloadMarkdown() {
            if (this.editor) {
                this.document.content = editorDataToMarkdown(this.currentEditorData());
                this.updateCharacterCount(this.document.content);
            }

            const blob = new Blob([this.document.content || ''], { type: 'text/markdown;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            const name = String(this.document.title || 'document')
                .trim()
                .replace(/[^\p{L}\p{N}._-]+/gu, '-')
                .replace(/-+/g, '-')
                .replace(/^[-._]+|[-._]+$/g, '') || 'document';

            anchor.href = url;
            anchor.download = `${name}.md`;
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            setTimeout(() => URL.revokeObjectURL(url), 250);
        },
    }));
}
