'use strict';

import '../../css/code.css';
import { highlightCode, normalizeHighlightLanguage } from './highlight.js';

export class CodeElement extends HTMLElement {
    static get observedAttributes() {
        return ['language'];
    }

    /**
     * `bare` drops the header row and the frame, for hosts that provide their
     * own chrome — the Canvas panel puts copy and download in its head bar and
     * wants the listing to fill the pane.
     */
    get isBare() {
        return this.hasAttribute('bare');
    }

    /** `numbered` adds the gutter the Canvas source view shows. */
    get isNumbered() {
        return this.hasAttribute('numbered');
    }

    constructor() {
        super();
        this.code = '';
    }

    connectedCallback() {
        // Get initial content from text content
        this.code = this.textContent.trim();
        this.textContent = '';
        if (this.code) {
            this.render();
        }
    }

    setContent(code) {
        // See the note in markdown-element: x-effect hands the same content
        // back repeatedly, and re-highlighting a whole document is expensive.
        // The language is part of the identity — markdown-element changes it
        // and calls back with unchanged code when a fence's language changes.
        const language = this.language;

        if (code === this.code && language === this._renderedLanguage && this._rendered) {
            return;
        }

        this.code = code;
        this._renderedLanguage = language;
        this._rendered = true;
        this.render();
    }

    get language() {
        return this.getAttribute('language') || 'text';
    }

    async render() {
        const lang = normalizeHighlightLanguage(this.language);
        const code = this.code;
        const highlighted = await highlightCode(code, lang);

        if (code !== this.code) {
            return;
        }

        // The gutter is a sibling column rather than a number per line: the
        // highlighter emits spans that run across line breaks, so splitting its
        // output to inject numbers would tear them open. Two <pre> columns with
        // the same line-height stay in step without touching the markup.
        const gutter = this.isNumbered
            ? `<pre class="gutter" aria-hidden="true">${this.lineNumbers()}</pre>`
            : '';

        const actions = this.isBare
            ? ''
            : `<div class="actions"><span class="lang">${lang}</span><x-copy class="copy" data-copy="${this.escapeAttr(this.code)}"><i class="ti ti-copy"></i></x-copy></div>`;

        // Note: No indentation in template to avoid whitespace in <pre>
        this.innerHTML = `<pre>${actions}<div class="code-wrapper">${gutter}<code class="language-${lang} hljs">${highlighted}</code></div></pre>`;
    }

    lineNumbers() {
        const count = this.code.split('\n').length;
        let out = '';

        for (let i = 1; i <= count; i++) {
            out += i + (i < count ? '\n' : '');
        }

        return out;
    }

    escapeAttr(str) {
        return str.replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/'/g, '&#39;');
    }
}
