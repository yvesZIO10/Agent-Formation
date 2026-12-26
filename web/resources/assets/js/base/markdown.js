'use strict';

import { Remarkable } from 'remarkable';
import { getHighlighter, normalizeHighlightLanguage } from '../base/highlight.js';
import { linkify } from 'remarkable/linkify';
import { __ } from '../base/translate.js';
import { isSameOriginUrl } from './safe-urls';

const hljs = getHighlighter();

let katexLib = null;
let katexLoader = null;

/** Lazily loads KaTeX (~270 KB) only when a rendered document actually contains math delimiters. */
export function loadKatex() {
    if (katexLib) {
        return Promise.resolve(katexLib);
    }
    if (!katexLoader) {
        katexLoader = import('katex').then((m) => {
            katexLib = m.default || m;
            return katexLib;
        });
    }
    return katexLoader;
}

const ACCENTS = { 'ˊ': '\u0301', 'ˋ': '\u0300', '¨': '\u0308', '^': '\u0302', 'ˆ': '\u0302', '~': '\u0303', '˜': '\u0303', '¸': '\u0327', '˚': '\u030a', 'ˇ': '\u030c', '¯': '\u0304', 'ˉ': '\u0304', '˘': '\u0306', '˙': '\u0307' };

/** KaTeX draws the accent of a word apart from its letter, which then slides: words keep their real letters. */
export function wholeWords(mathml) {
    return mathml
        .replace(/<mover accent="true"><mtext>(\p{L})<\/mtext><mo[^>]*>(.)<\/mo><\/mover>/gu, (all, letter, mark) => (ACCENTS[mark] ? `<mtext>${((letter === 'ı' ? 'i' : letter) + ACCENTS[mark]).normalize('NFC')}</mtext>` : all))
        .replace(/<\/mtext><mtext>/g, '');
}

function escapeHtmlBasic(str) {
    return String(str || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

const rkatex = (md) => {
    const inlineStart = '\\(';
    const inlineEnd = '\\)';
    const blockStart = '\\[';
    const blockEnd = '\\]';

    /**
     * Render the contents as KaTeX when already loaded, otherwise emit a lightweight
     * placeholder hydrated asynchronously by `ChatMarkdown` once `loadKatex()` resolves.
     */
    const renderKatex = (source, displayMode) => {
        if (katexLib) {
            return wholeWords(katexLib.renderToString(source, {
                displayMode: displayMode,
                throwOnError: false,
                output: 'mathml',
            }));
        }
        return `<span class="katex-pending" data-katex="${encodeURIComponent(source)}" data-katex-display="${displayMode ? '1' : '0'}">${escapeHtmlBasic(source)}</span>`;
    };

    /**
     * Parse block KaTeX delimited by \[ and \]
     * Updated to handle \[ ... \] on the same line
     */
    const parseBlockKatex = (state, startLine, endLine) => {
        let haveEndMarker = false;
        let pos = state.bMarks[startLine] + state.tShift[startLine];
        let max = state.eMarks[startLine];

        if (pos + blockStart.length > max) { return false; }

        if (state.src.slice(pos, pos + blockStart.length) !== blockStart) { return false; }

        pos += blockStart.length;

        // Check if the block end delimiter \] is on the same line
        let endPos = state.src.indexOf(blockEnd, pos);
        if (endPos !== -1 && endPos < max) {
            // \[ and \] on the same line
            const content = state.src.slice(pos, endPos).trim();

            state.line = startLine + 1;
            state.tokens.push({
                type: 'katex',
                params: null,
                content: content,
                lines: [startLine, state.line],
                level: state.level,
                block: true
            });
            return true;
        }

        // If \] is not on the same line, search in the following lines
        let nextLine = startLine;
        for (; ;) {
            nextLine++;
            if (nextLine >= endLine) { break; }

            pos = state.bMarks[nextLine] + state.tShift[nextLine];
            max = state.eMarks[nextLine];

            if (state.src.slice(pos, pos + blockEnd.length) === blockEnd) {
                haveEndMarker = true;
                break;
            }

            if (nextLine - startLine > 100) { // Prevent infinite loops
                break;
            }
        }

        if (!haveEndMarker) { return false; }

        state.line = nextLine + 1;
        const content = state.getLines(startLine + 1, nextLine, state.tShift[startLine], false).trim();

        state.tokens.push({
            type: 'katex',
            params: null,
            content: content,
            lines: [startLine, state.line],
            level: state.level,
            block: true
        });
        return true;
    };

    /**
     * Parse block KaTeX delimited by $$ ... $$
     */
    const parseDollarBlockKatex = (state, startLine, endLine) => {
        let pos = state.bMarks[startLine] + state.tShift[startLine];
        let max = state.eMarks[startLine];
        if (pos + 2 > max || state.src.slice(pos, pos + 2) !== '$$') { return false; }
        pos += 2;

        // Single-line $$ ... $$
        const sameLineEnd = state.src.indexOf('$$', pos);
        if (sameLineEnd !== -1 && sameLineEnd < max) {
            const content = state.src.slice(pos, sameLineEnd).trim();
            if (!content) { return false; }
            state.line = startLine + 1;
            state.tokens.push({ type: 'katex', params: null, content, lines: [startLine, state.line], level: state.level, block: true });
            return true;
        }

        let nextLine = startLine;
        let found = false;
        while (++nextLine < endLine && nextLine - startLine <= 100) {
            const lPos = state.bMarks[nextLine] + state.tShift[nextLine];
            const lMax = state.eMarks[nextLine];
            if (state.src.slice(lPos, lMax).trim() === '$$') {
                found = true;
                break;
            }
        }
        if (!found) { return false; }
        state.line = nextLine + 1;
        const content = state.getLines(startLine + 1, nextLine, state.tShift[startLine], false).trim();
        state.tokens.push({ type: 'katex', params: null, content, lines: [startLine, state.line], level: state.level, block: true });
        return true;
    };

    /**
     * Parse inline KaTeX delimited by \( and \) or $ ... $
     */
    const parseInlineKatex = (state, silent) => {
        const start = state.pos;
        const max = state.posMax;

        if (state.src.slice(start, start + inlineStart.length) === inlineStart) {
            const end = state.src.indexOf(inlineEnd, start + inlineStart.length);
            if (end === -1) { return false; }
            if (!silent) {
                const content = state.src.slice(start + inlineStart.length, end).trim();
                state.push({ type: 'katex', content, block: false, level: state.level });
            }
            state.pos = end + inlineEnd.length;
            return true;
        }

        // Standard inline $...$ (avoid matching currency like "$100" or "$ 5" or "$$").
        if (state.src[start] !== '$' || state.src[start + 1] === '$') { return false; }
        if (start > 0 && state.src[start - 1] === '\\') { return false; }
        if (start + 1 >= max || /\s/.test(state.src[start + 1])) { return false; }

        let end = start + 1;
        while (end < max) {
            if (state.src[end] === '\\') { end += 2; continue; }
            if (state.src[end] === '$') { break; }
            if (state.src[end] === '\n') { return false; }
            end++;
        }
        if (end >= max || end === start + 1 || /\s/.test(state.src[end - 1])) { return false; }
        if (end + 1 < max && /\d/.test(state.src[end + 1])) { return false; }

        const content = state.src.slice(start + 1, end).trim();
        if (!content || /^\d+([.,]\d+)?$/.test(content)) { return false; }

        if (!silent) {
            state.push({ type: 'katex', content, block: false, level: state.level });
        }
        state.pos = end + 1;
        return true;
    };

    md.inline.ruler.before('escape', 'katex_inline', parseInlineKatex);
    md.block.ruler.before('blockquote', 'katex_block', parseBlockKatex, {
        alt: ['paragraph', 'reference', 'blockquote', 'list']
    });
    md.block.ruler.before('katex_block', 'katex_dollar_block', parseDollarBlockKatex, {
        alt: ['paragraph', 'reference', 'blockquote', 'list']
    });

    md.renderer.rules.katex = (tokens, idx) => {
        const rendered = renderKatex(tokens[idx].content, tokens[idx].block);
        return tokens[idx].block ? `<div class="katex-block">${rendered}</div>` : rendered;
    };
};

var md = new Remarkable({
    html: false,        // Enable HTML tags in source
    xhtmlOut: false,        // Use '/' to close single tags (<br />)
    breaks: true,        // Convert '\n' in paragraphs into <br>
    langPrefix: 'language-',  // CSS language prefix for fenced blocks

    // Enable some language-neutral replacement + quotes beautification
    typographer: false,

    // Double + single quotes replacement pairs, when typographer enabled,
    // and smartquotes on. Set doubles to '«»' for Russian, '„“' for German.
    quotes: '“”‘’',

    // Highlighter function. Should return escaped HTML,
    // or '' if the source string is not changed
    highlight: function (str, lang) {
        const normalized = normalizeHighlightLanguage(lang);
        if (normalized && hljs.getLanguage(normalized)) {
            try {
                return hljs.highlight(str, { language: normalized }).value;
            } catch (err) { }
        }

        return ''; // use external default escaping
    }
});

md.use(linkify);
md.use(rkatex);

/** Deterministic URL-safe heading anchor ID shared by markdownToProductHtml and the Table of Contents. */
export function slugifyHeading(text) {
    return String(text || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 80) || 'section';
}

/** Extracts H2 / H3 headings from Markdown (ignoring fenced code blocks) with deduplicated anchor IDs. */
export function extractMarkdownHeadings(markdownText) {
    const lines = String(markdownText || '').replace(/\r\n/g, '\n').split('\n');
    const seen = new Map();
    const out = [];
    let inFence = false;
    for (const line of lines) {
        if (/^\s*```/.test(line)) {
            inFence = !inFence;
            continue;
        }
        if (inFence) continue;
        const m = line.match(/^(#{2,3})\s+(.+?)\s*#*\s*$/);
        if (!m) continue;
        const level = m[1].length;
        const text = m[2]
            .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
            .replace(/[*_`~]+/g, '')
            .trim();
        if (!text) continue;
        const base = slugifyHeading(text);
        const count = (seen.get(base) || 0) + 1;
        seen.set(base, count);
        const id = count > 1 ? `${base}-${count}` : base;
        out.push({ level, text, id });
    }
    return out;
}

/**
 * Parses a video URL into a safe, privacy-enhanced embed descriptor (YouTube nocookie,
 * Vimeo, Loom, Dailymotion, or direct MP4/WebM). Returns null if unsupported/unsafe.
 */
export function parseVideoEmbed(rawUrl) {
    const trimmed = String(rawUrl || '').trim();
    if (!trimmed) return null;

    // Direct local or HTTPS video file (.mp4, .webm, .ogg)
    if ((trimmed.startsWith('/') || /^https?:\/\//i.test(trimmed)) && /\.(mp4|webm|ogg)(\?.*)?$/i.test(trimmed)) {
        return { provider: 'Vidéo', type: 'video', src: trimmed };
    }

    let url;
    try {
        url = new URL(trimmed);
    } catch {
        return null;
    }
    if (url.protocol !== 'https:' && url.protocol !== 'http:') {
        return null;
    }
    const host = url.hostname.replace(/^www\./, '').toLowerCase();

    // YouTube (watch, youtu.be, shorts, embed)
    if (host === 'youtu.be') {
        const id = url.pathname.replace(/^\/+/, '').split('/')[0];
        if (/^[a-zA-Z0-9_-]{11}$/.test(id)) {
            return { provider: 'YouTube', type: 'iframe', src: `https://www.youtube-nocookie.com/embed/${id}` };
        }
    }
    if (host === 'youtube.com' || host === 'm.youtube.com' || host === 'youtube-nocookie.com') {
        let id = url.searchParams.get('v') || '';
        if (!id) {
            const m = url.pathname.match(/^\/(?:embed|shorts|live)\/([a-zA-Z0-9_-]{11})/);
            if (m) id = m[1];
        }
        if (/^[a-zA-Z0-9_-]{11}$/.test(id)) {
            return { provider: 'YouTube', type: 'iframe', src: `https://www.youtube-nocookie.com/embed/${id}` };
        }
    }

    // Vimeo
    if (host === 'vimeo.com' || host === 'player.vimeo.com') {
        const m = url.pathname.match(/\/(?:video\/)?(\d{5,15})/);
        if (m) {
            return { provider: 'Vimeo', type: 'iframe', src: `https://player.vimeo.com/video/${m[1]}?dnt=1` };
        }
    }

    // Loom
    if (host === 'loom.com') {
        const m = url.pathname.match(/^\/(?:share|embed)\/([a-f0-9]{16,40})/i);
        if (m) {
            return { provider: 'Loom', type: 'iframe', src: `https://www.loom.com/embed/${m[1]}` };
        }
    }

    // Dailymotion
    if (host === 'dailymotion.com' || host === 'dai.ly') {
        const m = host === 'dai.ly'
            ? url.pathname.match(/^\/([a-zA-Z0-9]{5,12})/)
            : url.pathname.match(/\/video\/([a-zA-Z0-9]{5,12})/);
        if (m) {
            return { provider: 'Dailymotion', type: 'iframe', src: `https://www.dailymotion.com/embed/video/${m[1]}` };
        }
    }

    return null;
}

function buildVideoFigure(embed, caption = '') {
    const fig = document.createElement('figure');
    fig.className = 'video-embed';

    const frame = document.createElement('div');
    frame.className = 'video-embed-frame';

    if (embed.type === 'video') {
        const vid = document.createElement('video');
        vid.setAttribute('controls', '');
        vid.setAttribute('playsinline', '');
        vid.setAttribute('preload', 'metadata');
        vid.setAttribute('src', embed.src);
        frame.appendChild(vid);
    } else {
        const iframe = document.createElement('iframe');
        iframe.setAttribute('src', embed.src);
        iframe.setAttribute('title', caption || `${embed.provider} video`);
        iframe.setAttribute('loading', 'lazy');
        iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        iframe.setAttribute('allow', 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share');
        iframe.setAttribute('allowfullscreen', '');
        frame.appendChild(iframe);
    }

    fig.appendChild(frame);
    if (caption) {
        const cap = document.createElement('figcaption');
        cap.textContent = caption;
        fig.appendChild(cap);
    }
    return fig;
}

export function markdownToHtml(text, animate = false, scope = '', options = {}) {
    const nativeCode = Boolean(options?.nativeCode);
    const localImages = Boolean(options?.localImages);
    // A player that is known gets the number of a video. A file of another site would be fetched at once, whatever its
    // address carries: in the words of the assistant it stays a link.
    const embedOf = (address) => {
        const embed = parseVideoEmbed(address);
        return localImages && embed?.type === 'video' && !isSameOriginUrl(embed.src) ? null : embed;
    };
    // Strip embedded slide-deck JSON metadata if a presentation is rendered as Markdown prose.
    text = String(text || '').replace(/\n?<!--\s*slides-deck:v1\s*\n[\s\S]*?\n-->\s*/g, '');
    // Preprocess the text to handle KaTeX blocks
    text = preprocessKaTeX(text);

    let html = md.render(text);

    // Parse HTML into a DOM tree
    let elem = document.createElement('div');
    elem.innerHTML = html;
    sanitizeRenderedMarkdown(elem, localImages);
    scopeFootnotes(elem, scope);
    labelFootnoteBackrefs(elem);

    // Ensure all links have target="_blank" and utm_source parameter
    const currentDomain = window.location.hostname;
    elem.querySelectorAll('a[href]').forEach((link) => {
        const href = link.getAttribute('href');
        // Only process external links (not anchor links or relative internal links)
        if (href && !href.startsWith('#') && !href.startsWith('/')) {
            // Add target="_blank"
            if (!link.hasAttribute('target')) {
                link.setAttribute('target', '_blank');
            }
            // Add rel="noopener noreferrer" for security if not already present
            if (!link.hasAttribute('rel')) {
                link.setAttribute('rel', 'noopener noreferrer');
            }

            // Add utm_source parameter for HTTP/HTTPS external URLs
            try {
                const url = new URL(href, window.location.origin);
                // Only add utm_source if it's HTTP/HTTPS and an external domain (not the current site)
                if ((url.protocol === 'http:' || url.protocol === 'https:') &&
                    url.hostname !== currentDomain &&
                    !url.searchParams.has('utm_source')) {
                    url.searchParams.set('utm_source', currentDomain);
                    link.setAttribute('href', url.toString());
                }
            } catch (e) {
                // If URL parsing fails (e.g., invalid URL, mailto:, tel:, etc.), skip utm_source addition
                // but still keep target="_blank" if it was added above
            }
        }
    });

    // Recursively wrap words in text nodes, skipping code/math/etc
    function wrapWords(node) {
        // Skip certain tags
        const skipTags = ['CODE', 'PRE', 'KBD', 'SCRIPT', 'STYLE', 'MATH'];
        if (node.nodeType === Node.ELEMENT_NODE && skipTags.includes(node.tagName)) {
            return;
        }
        // If it's a text node, wrap each word
        if (node.nodeType === Node.TEXT_NODE) {
            // Only wrap if not just whitespace
            if (node.textContent.trim().length > 0) {
                // Split by word, keeping whitespace
                const parts = node.textContent.split(/(\s+)/);
                const frag = document.createDocumentFragment();
                for (const part of parts) {
                    if (part.trim().length === 0) {
                        frag.appendChild(document.createTextNode(part));
                    } else {
                        const span = document.createElement('span');
                        span.className = 'fade-in-word';
                        span.textContent = part;
                        frag.appendChild(span);
                    }
                }
                node.parentNode.replaceChild(frag, node);
            }
            return;
        }
        // Recurse for child nodes
        node.childNodes.forEach(wrapWords);
    }

    if (animate) {
        wrapWords(elem);
    }

    // Wrap tables so wide comparison tables scroll horizontally, with a subtle Duet copy header in product UI.
    elem.querySelectorAll('table').forEach((table) => {
        if (table.parentElement?.classList.contains('table-scroll')) {
            return;
        }
        const wrapper = document.createElement('div');
        wrapper.className = 'table-scroll';
        if (nativeCode) {
            const shell = document.createElement('div');
            shell.className = 'table-wrap';
            const bar = document.createElement('div');
            bar.className = 'table-bar';
            const label = document.createElement('span');
            label.className = 'table-label';
            label.textContent = 'Tableau';
            const copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'table-copy';
            copyBtn.textContent = __('Copy');
            bar.appendChild(label);
            bar.appendChild(copyBtn);
            table.parentNode.insertBefore(shell, table);
            shell.appendChild(bar);
            shell.appendChild(wrapper);
            wrapper.appendChild(table);
        } else {
            table.parentNode.insertBefore(wrapper, table);
            wrapper.appendChild(table);
        }
    });
    // A short cell of one word (a time range, a number, a date) stays on one line: « 0:00–0:08 », not cut at its dash.
    elem.querySelectorAll('td').forEach((cell) => {
        const text = cell.textContent.trim();
        if (text.length <= 24 && !/\s/.test(text)) {
            cell.classList.add('cell-tight');
        }
    });

    elem.querySelectorAll('pre code').forEach((el) => {
        const pre = el.closest('pre');
        const rawText = (el.textContent || '').replace(/\n$/, '');
        const match = el.className.match(/language-([\w+-]+)/);
        const lang = match ? match[1] : 'text';

        if (nativeCode) {
            if (lang.toLowerCase() === 'video') {
                const lines = rawText.split('\n').map((l) => l.trim()).filter(Boolean);
                const embed = embedOf(lines[0] || '');
                if (embed) {
                    const caption = lines.slice(1).join(' ').trim();
                    pre.replaceWith(buildVideoFigure(embed, caption));
                    return;
                }
            }

            if (lang.toLowerCase() === 'visual') {
                const box = document.createElement('div');
                box.className = 'visual-block mermaid-block';
                box.setAttribute('data-visual', encodeURIComponent(rawText));

                const head = document.createElement('div');
                head.className = 'code-header';

                const label = document.createElement('span');
                label.className = 'code-lang';
                label.textContent = __('Visual diagram');

                const actions = document.createElement('span');
                actions.className = 'inline-flex items-center gap-1.5';

                const zoomBtn = document.createElement('button');
                zoomBtn.type = 'button';
                zoomBtn.className = 'code-copy diagram-open';
                zoomBtn.textContent = 'Agrandir';

                const copyBtn = document.createElement('button');
                copyBtn.type = 'button';
                copyBtn.className = 'code-copy visual-copy-canvas';
                copyBtn.setAttribute('data-visual', encodeURIComponent(rawText));
                copyBtn.textContent = __('Copy');

                const svgBtn = document.createElement('button');
                svgBtn.type = 'button';
                svgBtn.className = 'code-copy visual-export-svg';
                svgBtn.setAttribute('data-visual', encodeURIComponent(rawText));
                svgBtn.textContent = 'SVG';

                const pngBtn = document.createElement('button');
                pngBtn.type = 'button';
                pngBtn.className = 'code-copy visual-export-png';
                pngBtn.setAttribute('data-visual', encodeURIComponent(rawText));
                pngBtn.textContent = 'PNG';

                actions.appendChild(zoomBtn);
                actions.appendChild(copyBtn);
                actions.appendChild(svgBtn);
                actions.appendChild(pngBtn);
                head.appendChild(label);
                head.appendChild(actions);

                const canvas = document.createElement('div');
                canvas.className = 'visual-canvas p-2';
                box.appendChild(head);
                box.appendChild(canvas);
                pre.replaceWith(box);
                return;
            }

            if (lang.toLowerCase() === 'mermaid') {
                const box = document.createElement('div');
                box.className = 'mermaid-block';
                box.setAttribute('data-mermaid', encodeURIComponent(rawText));

                const head = document.createElement('div');
                head.className = 'code-header';

                const label = document.createElement('span');
                label.className = 'code-lang';
                label.textContent = 'diagramme';

                const copyBtn = document.createElement('button');
                copyBtn.type = 'button';
                copyBtn.className = 'code-copy';
                copyBtn.setAttribute('data-code', encodeURIComponent(rawText));
                copyBtn.textContent = __('Copy');

                const zoomBtn = document.createElement('button');
                zoomBtn.type = 'button';
                zoomBtn.className = 'code-copy diagram-open';
                zoomBtn.textContent = 'Agrandir';
                const actions = document.createElement('span');
                actions.className = 'inline-flex items-center gap-1';
                actions.appendChild(zoomBtn);
                actions.appendChild(copyBtn);
                head.appendChild(label);
                head.appendChild(actions);

                const canvas = document.createElement('div');
                canvas.className = 'mermaid-canvas';
                const fallback = document.createElement('pre');
                fallback.className = 'mermaid-source';
                fallback.textContent = rawText;
                canvas.appendChild(fallback);

                box.appendChild(head);
                box.appendChild(canvas);
                pre.replaceWith(box);
                return;
            }

            // Product React UI: render real syntax-highlighted block with language header, Fullscreen & Copy buttons (SmartCodeBlock).
            el.classList.add('hljs');
            const box = document.createElement('div');
            box.className = 'code-block';

            const head = document.createElement('div');
            head.className = 'code-header';

            const langLabel = document.createElement('span');
            langLabel.className = 'code-lang';
            langLabel.textContent = lang;

            const actions = document.createElement('span');
            actions.className = 'inline-flex items-center gap-1';

            const expandBtn = document.createElement('button');
            expandBtn.type = 'button';
            expandBtn.className = 'code-expand';
            expandBtn.setAttribute('data-code', encodeURIComponent(rawText));
            expandBtn.setAttribute('data-lang', lang);
            expandBtn.textContent = 'Plein écran';

            const copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'code-copy';
            copyBtn.setAttribute('data-code', encodeURIComponent(rawText));
            copyBtn.textContent = __('Copy');

            actions.appendChild(expandBtn);
            actions.appendChild(copyBtn);
            head.appendChild(langLabel);
            head.appendChild(actions);
            pre.parentNode.insertBefore(box, pre);
            box.appendChild(head);
            box.appendChild(pre);
            return;
        }

        // Legacy Alpine UI: x-code custom element handles highlighting.
        const codeEl = document.createElement('x-code');
        codeEl.setAttribute('language', lang);
        codeEl.textContent = rawText.trim();

        pre.replaceWith(codeEl);
    });

    if (nativeCode) {
        // « - [x] » is a box, ticked or not: drawn by the style sheet, read by a screen reader.
        elem.querySelectorAll('li').forEach((li) => {
            const first = li.firstElementChild?.tagName === 'P' ? li.firstElementChild.firstChild : li.firstChild;
            const task = first?.nodeType === Node.TEXT_NODE && first.textContent.match(/^\s*\[([ xX])\]\s+/);
            if (!task) return;
            first.textContent = first.textContent.slice(task[0].length);
            const box = document.createElement('span');
            box.className = 'task-box';
            box.setAttribute('role', 'img');
            box.setAttribute('aria-label', task[1] === ' ' ? 'À faire' : 'Fait');
            box.setAttribute('data-done', task[1] === ' ' ? '0' : '1');
            li.classList.add('task-item');
            li.prepend(box);
        });
        // Upgrade standalone video links on their own paragraph into responsive 16:9 embeds.
        elem.querySelectorAll('p').forEach((p) => {
            if (p.children.length !== 1 || p.firstElementChild.tagName !== 'A') return;
            const otherText = [...p.childNodes]
                .filter((n) => n.nodeType === Node.TEXT_NODE)
                .map((n) => n.textContent.trim())
                .join('');
            if (otherText !== '') return;
            const a = p.firstElementChild;
            const rawHref = a.getAttribute('href') || '';
            // Strip utm_source that we appended above before parsing the video ID.
            const cleanHref = rawHref.replace(/([?&])utm_source=[^&]+(&?)/, (_, sep, trail) => (trail ? sep : ''));
            const embed = embedOf(cleanHref);
            if (!embed) return;
            const label = (a.textContent || '').trim();
            const caption = label && !/^https?:\/\//i.test(label) ? label : '';
            p.replaceWith(buildVideoFigure(embed, caption));
        });

        // Assign deterministic anchor IDs to H2 / H3 headings for sticky Table of Contents navigation.
        const seenHeadings = new Map();
        elem.querySelectorAll('h2, h3').forEach((h) => {
            if (h.getAttribute('id')) return;
            const base = slugifyHeading(h.textContent || '');
            const count = (seenHeadings.get(base) || 0) + 1;
            seenHeadings.set(base, count);
            h.setAttribute('id', count > 1 ? `${base}-${count}` : base);
        });
    }

    return elem.innerHTML;
}

/** Product React UI helper: real highlighted code blocks + copy button + scrollable tables + KaTeX. */
export function markdownToProductHtml(text, scope = '', options = {}) {
    return markdownToHtml(text || '', false, scope, { nativeCode: true, ...options });
}

/** `fn1`, `fnref1`, `fnref1:1` — everything Remarkable's footnote rule emits. */
export const FOOTNOTE_ID = /^fn(ref)?\d+(:\d+)?$/;

/**
 * The renaming rule, kept pure so it can be exercised without a DOM.
 *
 * Anything that is not a footnote id is returned untouched, so this is safe to
 * run over every id and href in the tree.
 */
export function scopedFootnoteId(id, scope) {
    if (!scope || !FOOTNOTE_ID.test(id)) {
        return id;
    }

    // The colon is legal in an id but not in a CSS selector, so
    // `querySelector('#fnref1:1')` throws. Drop it while we are here.
    return id.replace(':', '-') + '-' + scope;
}

/**
 * Make footnote anchors resolve inside their own block.
 *
 * Remarkable numbers footnotes from 1 per render and writes the result straight
 * into the document as `id="fn1"` / `id="fnref1"`. Those are document-wide, so
 * the second answer in a conversation that cites sources reuses ids the first
 * one already took — and `getElementById` always returns the first. Clicking
 * `[1]` anywhere jumped to the earliest answer's source list. Two chat
 * instances on one page, as with the floating panel, make it worse still.
 *
 * The scope must be stable across re-renders: this HTML is diffed by morphdom
 * on every streamed chunk, and ids that changed each pass would churn the DOM.
 */
function scopeFootnotes(root, scope) {
    if (!scope) {
        return;
    }

    root.querySelectorAll('[id]').forEach((element) => {
        const id = element.getAttribute('id');
        element.setAttribute('id', scopedFootnoteId(id, scope));
    });

    root.querySelectorAll('a[href^="#"]').forEach((link) => {
        const target = link.getAttribute('href').slice(1);
        link.setAttribute('href', '#' + scopedFootnoteId(target, scope));
    });
}

/**
 * Tell repeated back-references apart.
 *
 * A source cited five times got five identical `↩` in a row, so the reader
 * could neither tell them apart nor guess what they were. Numbering them makes
 * each one point somewhere nameable; a single one needs no number.
 */
function labelFootnoteBackrefs(root) {
    root.querySelectorAll('.footnote-item').forEach((item) => {
        const backrefs = item.querySelectorAll('.footnote-backref');

        backrefs.forEach((backref, index) => {
            const position = index + 1;

            backref.setAttribute(
                'aria-label',
                backrefs.length > 1
                    ? __('Back to footnote reference :position').replace(':position', position)
                    : __('Back to footnote reference')
            );

            if (backrefs.length > 1) {
                backref.textContent = '↩' + position;
            }
        });
    });
}

function sanitizeRenderedMarkdown(root, localImages = false) {
    root.querySelectorAll(
        'script,style,iframe,object,embed,form,input,button,textarea,select,meta,link,base'
    ).forEach((element) => element.remove());

    if (localImages) {
        // Text written by the assistant: an image from another site would be
        // fetched with whatever a booby-trapped document put in its address (a
        // data leak without a click). Images of this site only; the rest, its words.
        root.querySelectorAll('img').forEach((img) => {
            if (!isSameOriginUrl(img.getAttribute('src'))) {
                img.replaceWith(document.createTextNode(img.getAttribute('alt') || ''));
            }
        });
    }

    root.querySelectorAll('*').forEach((element) => {
        for (const attribute of [...element.attributes]) {
            const name = attribute.name.toLowerCase();
            if (name.startsWith('on') || ['srcdoc', 'formaction'].includes(name)) {
                element.removeAttribute(attribute.name);
            }
        }

        for (const name of ['href', 'src', 'xlink:href']) {
            const value = element.getAttribute(name);
            if (value === null || isSafeRenderedUrl(value, name === 'href')) {
                continue;
            }
            element.removeAttribute(name);
        }
    });
}

function isSafeRenderedUrl(value, allowMail = false) {
    const trimmed = String(value || '').trim();
    // A path of this site; //host and /\host are other sites, judged below.
    if (trimmed === '' || trimmed.startsWith('#') || (trimmed.startsWith('/') && !/^\/[\/\\]/.test(trimmed))) {
        return true;
    }

    try {
        const url = new URL(trimmed, window.location.origin);
        return ['http:', 'https:'].includes(url.protocol)
            || (allowMail && ['mailto:', 'tel:'].includes(url.protocol));
    } catch {
        return false;
    }
}

function preprocessKaTeX(text) {
    const lines = text.split('\n');
    const processedLines = [];
    let previousLineEmpty = true;  // Assume start of document is an "empty line"

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        const trimmedLine = line.trim();

        if (trimmedLine.startsWith('\\[') && !previousLineEmpty && i !== 0) {
            // If this line starts a KaTeX block and the previous line wasn't empty
            // (and it's not the first line of the document), insert an empty line
            processedLines.push('');
        }

        processedLines.push(line);
        previousLineEmpty = trimmedLine === '';
    }

    return processedLines.join('\n');
}
