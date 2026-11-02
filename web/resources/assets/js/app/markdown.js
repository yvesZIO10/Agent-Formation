'use strict';

import { Remarkable } from 'remarkable';
import { getHighlighter, normalizeHighlightLanguage } from '../base/highlight.js';
import { linkify } from 'remarkable/linkify';
import katex from 'katex';
import { __ } from '../base/translate.js';

const hljs = getHighlighter();


const rkatex = (md) => {
    const inlineStart = '\\(';
    const inlineEnd = '\\)';
    const blockStart = '\\[';
    const blockEnd = '\\]';

    /**
     * Render the contents as KaTeX
     */
    const renderKatex = (source, displayMode) => katex.renderToString(source, {
        displayMode: displayMode,
        throwOnError: false,
        output: 'mathml'
    });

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
                block: false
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
            block: false
        });
        return true;
    };

    /**
     * Parse inline KaTeX delimited by \( and \)
     */
    const parseInlineKatex = (state, silent) => {
        const start = state.pos;
        const max = state.posMax;

        if (state.src.slice(start, start + inlineStart.length) !== inlineStart) { return false; }

        let end = state.src.indexOf(inlineEnd, start + inlineStart.length);
        if (end === -1) { return false; }

        if (!silent) {
            const content = state.src.slice(start + inlineStart.length, end).trim();
            state.push({
                type: 'katex',
                content: content,
                block: false,
                level: state.level
            });
        }

        state.pos = end + inlineEnd.length;
        return true;
    };

    md.inline.ruler.before('escape', 'katex_inline', parseInlineKatex);
    md.block.ruler.before('blockquote', 'katex_block', parseBlockKatex, {
        alt: ['paragraph', 'reference', 'blockquote', 'list']
    });

    md.renderer.rules.katex = (tokens, idx) => renderKatex(tokens[idx].content, tokens[idx].block);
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

export function markdownToHtml(text, animate = false, scope = '') {
    // Preprocess the text to handle KaTeX blocks
    text = preprocessKaTeX(text);

    let html = md.render(text);

    // Parse HTML into a DOM tree
    let elem = document.createElement('div');
    elem.innerHTML = html;
    sanitizeRenderedMarkdown(elem);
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

    elem.querySelectorAll('pre code').forEach((el) => {
        const text = el.innerText.trim();
        const match = el.className.match(/language-(\w+)/);
        const lang = match ? match[1] : 'text';

        // Create x-code element with code as textContent
        // Don't call setContent() - let connectedCallback handle it when attached to document
        const codeEl = document.createElement('x-code');
        codeEl.setAttribute('language', lang);
        codeEl.textContent = text;

        el.closest('pre').replaceWith(codeEl);
    });

    return elem.innerHTML;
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

function sanitizeRenderedMarkdown(root) {
    root.querySelectorAll(
        'script,style,iframe,object,embed,form,input,button,textarea,select,meta,link,base'
    ).forEach((element) => element.remove());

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
    if (trimmed === '' || trimmed.startsWith('#') || trimmed.startsWith('/')) {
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
