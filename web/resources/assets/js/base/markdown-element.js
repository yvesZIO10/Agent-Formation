import '../../css/markdown-content.css';
'use strict';

import '../../css/code.css';
import '../../css/markdown-links.css';
import { markdownToHtml } from "../app/markdown";
import { renderCitations, stripTrailingSourceList } from "../app/citations";
import morphdom from 'morphdom';

/**
 * Stable per-element footnote namespace.
 *
 * Assigned once and kept for the element's lifetime: render() runs on every
 * streamed chunk and morphdom diffs the result, so an id that changed between
 * passes would be rewritten continuously.
 */
let markdownScopeCounter = 0;

export class MarkdownElement extends HTMLElement {
    static get observedAttributes() {
        return ['content', 'animate'];
    }

    constructor() {
        super();

        this.footnoteScope = 'm' + (++markdownScopeCounter);

        /** Source parts of the message this block belongs to, if any. */
        this.sources = [];

        const initialContent = this.textContent?.trim() || '';
        this.textContent = '';

        // Create a container element
        this.container = document.createElement('div');
        this.appendChild(this.container);

        this.content = '';

        if (initialContent) {
            this.setContent(initialContent);
        }
    }

    setContent(content) {
        // Callers are x-effect bindings, which re-run on any tracked change
        // and hand back the same string: identical content is a no-op.
        // `animate` is part of the identity (V5) because it changes what
        // render() produces — dropping it when a stream ends must repaint.
        if (
            content === this.content
            && this.hasAttribute('animate') === this.renderedAnimate
        ) {
            return;
        }

        this.content = content;
        this.scheduleRender();
    }

    /**
     * Coalesce streamed updates into one render per frame.
     *
     * render() re-parses the whole message and diffs the whole subtree, so
     * rendering per token costs O(n) in the text so far — O(n²) across an
     * answer. Real-user telemetry caught single tasks blocking the main thread
     * for two seconds on /app/chat/:id, which is the streaming cursor freezing
     * under its own output. Superseded frames are simply dropped: only the
     * latest content is ever painted, and the last chunk always gets a frame.
     */
    scheduleRender() {
        // The first paint stays synchronous so a non-streaming message is on
        // screen immediately rather than one frame late.
        if (!this.hasRendered) {
            this.renderNow();
            return;
        }

        if (this.pendingFrame !== undefined) {
            return;
        }

        const schedule = typeof requestAnimationFrame === 'function'
            ? requestAnimationFrame
            : ((cb) => setTimeout(cb, 16));

        this.pendingFrame = schedule(() => {
            this.pendingFrame = undefined;
            this.renderNow();
        });
    }

    renderNow() {
        this.hasRendered = true;
        this.render();
    }

    disconnectedCallback() {
        if (this.pendingFrame === undefined) {
            return;
        }

        if (typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(this.pendingFrame);
        } else {
            clearTimeout(this.pendingFrame);
        }

        this.pendingFrame = undefined;
    }

    /**
     * The pages the answer rests on, so its [S1] markers become chips.
     *
     * Re-rendering on every call would fight the streaming diff, so this only
     * does so when the list actually changed.
     */
    setSources(sources) {
        const next = Array.isArray(sources) ? sources : [];
        const signature = next
            .map((s) => `${s?.citation_id}|${s?.url}`)
            .join('~');

        if (signature === this.sourcesSignature) {
            return;
        }

        this.sourcesSignature = signature;
        this.sources = next;
        this.scheduleRender();
    }

    connectedCallback() {
        this.renderNow();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (name == 'content') {
            this.setContent(newValue);
        }
    }

    render() {
        this.renderedAnimate = this.hasAttribute('animate');

        // Only when the real source list exists: without it, the model's own
        // list is the reader's only attribution and must stay.
        const body = this.sources.length > 0
            ? stripTrailingSourceList(this.content)
            : this.content;

        let content = markdownToHtml(
            body,
            this.hasAttribute('animate'),
            this.footnoteScope
        );
        // Create a temporary element to hold the new HTML
        const temp = document.createElement('div');
        temp.innerHTML = content;

        // After parsing, before morphing: the chips are part of the content the
        // diff compares, so they must exist on both sides.
        renderCitations(temp, this.sources);

        // Morph the container to match the new content.
        //
        // Self-rendering custom elements (e.g. <x-code>) own their internal
        // DOM. morphdom must not diff their children, otherwise it would
        // replace the rendered (syntax-highlighted) markup with the raw text
        // node from the freshly parsed template and the element would never
        // re-render (connectedCallback only fires once). Instead, update them
        // through their own setContent() API and skip their subtree.
        morphdom(this.container, temp, {
            onBeforeElUpdated(fromEl, toEl) {
                if (fromEl.tagName === 'X-CODE') {
                    const newLang = toEl.getAttribute('language') || 'text';
                    const newCode = (toEl.textContent || '').trim();

                    if (fromEl.code !== newCode || fromEl.language !== newLang) {
                        fromEl.setAttribute('language', newLang);
                        fromEl.setContent(newCode);
                    }

                    // Preserve the element's self-rendered subtree.
                    return false;
                }

                return true;
            }
        });
    }
}
