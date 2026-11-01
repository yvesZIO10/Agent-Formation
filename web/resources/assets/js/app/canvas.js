'use strict';

import Alpine from 'alpinejs';
import { __ } from '../base/translate.js';
import { toast } from '../base/toast';
import sidebar from '../base/sidebar.js';
import { markdownToHtml } from './markdown';

/**
 * Canvas — the side panel holding documents the assistant wrote.
 *
 * State lives in a store rather than in the pane's own scope because two
 * unrelated parts of the page need it: the pane renders the open document, and
 * the composer renders the comments staged against it. A store is how the rest
 * of the app shares state across components (see initState/itemState).
 *
 * The pane itself is registered as `Alpine.data('canvas')` and holds only what
 * is local to it — which view is showing, whether the download menu is open,
 * and the in-flight comment.
 */

const WIDTH_KEY = 'sidebar-width';

/** Narrowest the panel may be dragged. */
const MIN_PANEL = 360;

/**
 * Floor for the conversation column. Below this the messages, the composer and
 * the model picker all crowd, so the panel yields space rather than the thread.
 */
const MIN_CHAT = 520;

/** The left nav's own width (w-64 in sections/aside.twig). */
const NAV_WIDTH = 256;

/** Formats that render as a page rather than as prose. */
const RENDERABLE = ['html', 'svg'];

const EXTENSIONS = {
    markdown: 'md',
    html: 'html',
    svg: 'svg',
};

/** Best-effort file extension for a code document. */
const CODE_EXTENSIONS = {
    javascript: 'js',
    typescript: 'ts',
    python: 'py',
    ruby: 'rb',
    rust: 'rs',
    csharp: 'cs',
    kotlin: 'kt',
    markdown: 'md',
    shell: 'sh',
    bash: 'sh',
    yaml: 'yml',
};

/**
 * How long a compose URL each provider will actually carry. Past these the
 * body is silently truncated, which would hand the user a half-written email
 * — so the provider is offered only while it can take the whole thing.
 */
const MAIL_LIMITS = {
    gmail: 8000,
    outlook: 2000,
    mailto: 1800,
};

/**
 * Where an email document can be opened, given its length. Every entry is a
 * plain compose URL: the provider opens with the draft filled in and the user
 * sends it themselves. Nothing here sends anything.
 *
 * Three links rather than a share sheet, so the behaviour is the same on every
 * OS and the user picks their own provider instead of taking the machine's.
 *
 * @return {{key: string, label: string, url: string}[]}
 */
export function mailTargetsFor(subject, body) {
    const su = encodeURIComponent(subject || '');
    const bo = encodeURIComponent(body || '');

    return [
        {
            key: 'gmail',
            label: __('Gmail'),
            url: `https://mail.google.com/mail/?view=cm&fs=1&su=${su}&body=${bo}`,
        },
        {
            key: 'outlook',
            label: __('Outlook'),
            url: `https://outlook.live.com/mail/0/deeplink/compose?subject=${su}&body=${bo}`,
        },
        {
            key: 'mailto',
            label: __('Default mail app'),
            url: `mailto:?subject=${su}&body=${bo}`,
        },
    ].filter((t) => t.url.length <= MAIL_LIMITS[t.key]);
}

/** Best-effort file extension for a document. */
function extensionFor(artifact) {
    if (!artifact) {
        return 'txt';
    }

    if (artifact.format === 'code') {
        const lang = (artifact.language || '').toLowerCase();
        return CODE_EXTENSIONS[lang] || lang || 'txt';
    }

    return EXTENSIONS[artifact.format] || 'txt';
}

export function copyContent(text) {
    navigator.clipboard.writeText(text || '');
    toast.success(__('Copied to clipboard'));
}

/**
 * The export formats prose can be saved as — the set the Writer offered
 * before it moved into chat, restored now that its output is a document
 * again. Only for prose: a code file, a page or a graphic is saved as
 * itself.
 *
 * @return {{key: string, label: string}[]}
 */
export function downloadFormatsFor(artifact, templates = []) {
    if (artifact?.format !== 'markdown') {
        return [{ key: 'source', label: __('Download') }];
    }

    return [
        { key: 'word', label: __('Word (.doc)') },
        { key: 'html', label: __('HTML') },
        { key: 'markdown', label: __('Markdown') },
        { key: 'text', label: __('Plain text') },

        // The PromptKit's output templates, once the document is saved: the
        // server fills the layout from the document and the wizard's answers.
        ...(artifact.id ? templates : []).map((t) => ({
            key: `template:${t.id}`,
            label: `${String(t.format || '').toUpperCase()} · ${t.title || t.file?.name || ''}`,
        })),
    ];
}

/** The file name the server gave a download, if it gave one. */
function filenameOf(response) {
    const disposition = response.headers.get('Content-Disposition') || '';
    const utf8 = disposition.match(/filename\*=UTF-8''([^;]+)/i)?.[1];

    if (utf8) {
        try {
            return decodeURIComponent(utf8);
        } catch (err) {
            return utf8;
        }
    }

    return disposition.match(/filename="([^"]+)"/i)?.[1] || null;
}

async function exportWithTemplate(artifact, templateId) {
    try {
        const response = await api.post(
            `/library/artifacts/${artifact.id}/output-template-export`,
            { output_template_id: templateId }
        );

        const anchor = document.createElement('a');
        anchor.href = URL.createObjectURL(await response.blob());
        anchor.download = filenameOf(response) || (artifact.title || 'document');

        document.body.appendChild(anchor);
        anchor.click();

        URL.revokeObjectURL(anchor.href);
        anchor.remove();
    } catch (err) {
        // The API helper has already shown the error.
    }
}

/**
 * Word is HTML wearing Office's namespaces rather than a real .docx. That is
 * what the Writer shipped, it needs no library, and Word and Pages both open
 * it — a genuine .docx would mean bundling a writer for one menu item.
 */
function exportAs(artifact, content, format) {
    const title = artifact?.title || 'document';
    const body = () => markdownToHtml(content || '');

    switch (format) {
        case 'html':
            return {
                mime: 'text/html',
                ext: 'html',
                data: `<html><head><meta charset="utf-8" /><title>${title}</title></head><body>${body()}</body></html>`,
            };

        case 'word':
            return {
                mime: 'application/vnd.ms-word',
                ext: 'doc',
                data: `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8" /><title>${title}</title></head><body>${body()}</body></html>`,
            };

        case 'markdown':
            return { mime: 'text/markdown', ext: 'md', data: content || '' };

        case 'text':
            return { mime: 'text/plain', ext: 'txt', data: content || '' };

        default:
            return {
                mime: 'text/plain',
                ext: extensionFor(artifact),
                data: content || '',
            };
    }
}

export function downloadArtifact(artifact, content, format = 'source') {
    if (format.startsWith('template:')) {
        return exportWithTemplate(artifact, format.slice('template:'.length));
    }

    const name = (artifact?.title || 'document').replace(/[\\/:*?"<>|]/g, '-');
    const out = exportAs(artifact, content, format);

    const anchor = document.createElement('a');
    anchor.href = URL.createObjectURL(
        new Blob([out.data], { type: `${out.mime};charset=utf-8` })
    );
    anchor.download = `${name}.${out.ext}`;

    document.body.appendChild(anchor);
    anchor.click();

    URL.revokeObjectURL(anchor.href);
    anchor.remove();
}

/* ---- selection highlighting ------------------------------------------- */

/**
 * The text nodes a range covers, each with the offsets the range actually
 * spans — the first and last are usually partial.
 *
 * @return {{node: Text, start: number, end: number}[]}
 */
function textNodesIn(range) {
    const root = range.commonAncestorContainer;

    if (root.nodeType === Node.TEXT_NODE) {
        return [{
            node: root,
            start: range.startOffset,
            end: range.endOffset,
        }];
    }

    const walker = document.createTreeWalker(
        root,
        NodeFilter.SHOW_TEXT,
        {
            acceptNode: (node) => range.intersectsNode(node)
                && node.nodeValue.trim() !== ''
                ? NodeFilter.FILTER_ACCEPT
                : NodeFilter.FILTER_REJECT,
        }
    );

    const found = [];
    let node;

    while ((node = walker.nextNode())) {
        const start = node === range.startContainer ? range.startOffset : 0;

        const end = node === range.endContainer
            ? range.endOffset
            : node.nodeValue.length;

        if (end > start) {
            found.push({ node, start, end });
        }
    }

    return found;
}

/**
 * Marks the passage so the user can see what they are commenting on, and what
 * they have already annotated.
 *
 * Wrapping the range in one element only works when it sits inside a single
 * node — in highlighted code, or across two paragraphs, it never does. So each
 * text node the range touches is wrapped separately and they share a comment
 * id, which is also what lets the whole passage be emphasised or unwrapped as
 * a unit.
 *
 * @return {HTMLElement[]} the marks placed, empty when none could be
 */
function highlight(range, id) {
    const marks = [];

    for (const { node, start, end } of textNodesIn(range)) {
        const piece = document.createRange();
        piece.setStart(node, start);
        piece.setEnd(node, end);

        const mark = document.createElement('mark');
        mark.className = 'canvas-highlight is-pending';
        mark.dataset.commentId = id;

        try {
            piece.surroundContents(mark);
            marks.push(mark);
        } catch (err) {
            // Skip this fragment rather than risk mangling the DOM.
        }
    }

    return marks;
}

/**
 * Offer to comment on whatever is selected inside `body`.
 *
 * Shared by the panel and by every inline card, because a comment belongs to
 * an artifact and not to the surface it was read on — the staged note carries
 * the artifact id, and the rest of the pipeline never asks where it came from.
 *
 * @param body     the element whose text is commentable
 * @param artifact the document that element is showing
 * @param store    the canvas store, which owns the popover
 */
export function captureSelection(body, artifact, store) {
    // A drag ends with a mouseup too. Ignore it, or finishing a resize would
    // offer to comment on whatever the pointer swept over.
    if (document.documentElement.dataset.sidebarResizing) {
        return;
    }

    // The popover is only on the page while Canvas is, and a comment that
    // cannot be acted on is a dead end: without the update tool the model has
    // no way to change the document it is about.
    if (!store.isAvailable) {
        return;
    }

    const selection = window.getSelection();

    if (!selection || selection.isCollapsed || !artifact?.id) {
        return;
    }

    // Only text from the document itself is commentable — not the head bar,
    // and not the version strip.
    if (!body || !body.contains(selection.anchorNode)) {
        return;
    }

    const text = selection.toString().trim();

    if (!text) {
        return;
    }

    // Selecting somewhere else abandons an unsent note: moving on is what the
    // new selection means, so it does not follow the cursor around.
    if (store.commentOpen) {
        store.cancelComment();
    }

    // Mark the passage straight away. Focusing the input clears the browser's
    // selection, so without a mark of our own the highlight would vanish the
    // instant the box appears.
    const id = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
    const range = selection.getRangeAt(0);
    const rect = range.getBoundingClientRect();
    const marks = highlight(range, id);

    selection.removeAllRanges();

    store.beginComment({
        id,
        text,
        marks,
        rect: { left: rect.left, bottom: rect.bottom },
        artifactId: artifact.id,
        title: artifact.title,
    });
}

export function canvasView() {
    Alpine.store('canvas', {
        /** The open document, as serialized by ArtifactResource. */
        artifact: null,

        /** True between the tool call starting and its result arriving. */
        isProcessing: false,

        /** Revision to show when the panel opens; null means the latest. */
        requestedVersion: null,

        /**
         * Comments staged against the open document, waiting to be sent with
         * the next message. Shape: {id, quote, comment, artifactId, title}.
         */
        comments: [],

        /** Set when Canvas collapsed the left nav, so closing can undo it. */
        collapsedNav: false,

        /**
         * Document bodies, keyed `id:version`. Inline cards render the text
         * itself, which the tool result deliberately does not carry, so it is
         * fetched once here and shared by every card and by the panel rather
         * than once per card on screen.
         */
        bodies: {},

        /** Keys with a request in flight, so two cards make one request. */
        loadingBodies: {},

        /** PromptKit output templates, keyed by preset id, fetched once. */
        templates: {},

        /**
         * The output templates of the PromptKit a chat was started from;
         * empty until they arrive, and for a chat started any other way.
         */
        templatesFor(presetId) {
            if (!presetId) {
                return [];
            }

            if (this.templates[presetId] === undefined) {
                this.templates[presetId] = [];

                api.get(`/promptkit/templates/${presetId}/output-templates`, {}, { errorHandler: false })
                    .then((res) => this.templates[presetId] = res.data?.data || [])
                    .catch(() => {});
            }

            return this.templates[presetId];
        },

        /* The selection popover. It lives in the store rather than in a
           component because two surfaces raise it — the panel and any inline
           card — and there is only ever one box on screen. */

        commentOpen: false,
        commentText: '',

        /** The selection being commented on: {id, text, marks, ...}. */
        pending: null,

        /** Where to put the box, in viewport coordinates. */
        commentRect: null,

        /**
         * Whether this page can show Canvas at all. The pane is only rendered
         * when the feature is enabled globally and included in the workspace's
         * plan, but cards keep rendering from the tool calls that wrote them —
         * so a conversation can outlive the feature being switched off.
         */
        get isAvailable() {
            return sidebar.hasPane('canvas');
        },

        /**
         * @param artifact the document, as ArtifactResource serializes it
         * @param version  the revision to show. A card in the conversation is
         *                 the document as it stood at that turn, so opening an
         *                 older card shows that revision rather than silently
         *                 jumping to the latest.
         */
        open(artifact, version = null) {
            if (!artifact) {
                return;
            }

            this.artifact = artifact;
            this.requestedVersion = version;
            this.isProcessing = false;
            this.rememberBody(artifact);
            this.collapseNav();

            sidebar.open('canvas');
        },

        /**
         * Shown while the model is still writing. The title is known from the
         * tool call before its result exists, so the panel can open straight
         * away rather than after the document lands.
         */
        openPending(title) {
            this.artifact = { title: title || '', format: 'markdown' };
            this.isProcessing = true;
            this.collapseNav();

            sidebar.open('canvas');
        },

        /** Preview an Agent image or video in the same right-hand chat pane. */
        openMedia(file) {
            if (!this.isAvailable || !['image', 'video'].includes(file?.kind) || !file?.url) return;
            this.artifact = { title: file.name || file.path?.split('/').pop() || '', format: file.kind,
                media: { kind: file.kind, url: file.previewUrl || file.url }, version: 1 };
            this.requestedVersion = null;
            this.isProcessing = false;
            this.collapseNav();
            sidebar.open('canvas');
        },

        close() {
            sidebar.close();
            this.restoreNav();
        },

        /**
         * The design gives Canvas the full width of the window, so the left nav
         * steps aside. A nav the user collapsed themselves is left alone.
         */
        collapseNav() {
            if (document.documentElement.dataset.collapsed) {
                return;
            }

            document.documentElement.dataset.collapsed = true;
            this.collapsedNav = true;
        },

        restoreNav() {
            if (!this.collapsedNav) {
                return;
            }

            delete document.documentElement.dataset.collapsed;
            this.collapsedNav = false;
        },

        /**
         * The text of a document; `null` while it is still being fetched, and
         * `false` when it could not be read.
         *
         * Three states rather than two because an empty string is a real
         * answer — an empty document — and must not be confused with either
         * "not here yet" or "could not load it".
         */
        body(card) {
            if (!card?.id) {
                return typeof card?.draft === 'string' ? card.draft : null;
            }

            const key = `${card.id}:${card.version || 1}`;

            if (this.bodies[key] !== undefined) {
                return this.bodies[key];
            }

            // During the turn that wrote it, the text is already here: it came
            // down in the call's params. The card paints from that and never
            // makes a request.
            //
            // An empty draft is not one: the call that carried it was a patch,
            // whatever else it put in `content`. Fetching is the answer, not
            // rendering a blank document over a perfectly good one.
            if (typeof card.draft === 'string' && card.draft !== '') {
                this.bodies[key] = card.draft;
                return card.draft;
            }

            this.loadBody(card, key);

            return null;
        },

        async loadBody(card, key) {
            if (this.loadingBodies[key]) {
                return;
            }

            this.loadingBodies[key] = true;

            try {
                const res = await api.get(`/library/artifacts/${card.id}`);
                this.bodies[key] = res.data?.content ?? '';
            } catch (err) {
                // Say so. Rendering nothing looks exactly like a document that
                // was emptied, which is the worst thing this card could imply.
                this.bodies[key] = false;
            } finally {
                delete this.loadingBodies[key];
            }
        },

        /** Remember a document's text under its own key. */
        rememberBody(artifact) {
            if (artifact?.id && typeof artifact.content === 'string' && artifact.content !== '') {
                this.bodies[`${artifact.id}:${artifact.version || 1}`] =
                    artifact.content;
            }
        },

        beginComment(pending) {
            this.pending = pending;
            this.commentRect = pending.rect;
            this.commentText = '';
            this.commentOpen = true;
        },

        stageComment() {
            const text = this.commentText.trim();

            if (!text || !this.pending) {
                return;
            }

            const pending = this.pending;

            // The marks placed at selection time become the staged highlight;
            // dropping the pending class is the only change.
            for (const mark of pending.marks) {
                mark.classList.remove('is-pending');
            }

            this.stage({
                id: pending.id,
                quote: pending.text,
                comment: text,
                artifactId: pending.artifactId,
                title: pending.title,
            });

            // Closed by hand rather than through cancelComment(), which would
            // unwrap the mark we have just kept.
            this.pending = null;
            this.commentOpen = false;
            this.commentText = '';
        },

        cancelComment() {
            for (const mark of this.pending?.marks || []) {
                mark.replaceWith(...mark.childNodes);
            }

            this.commentOpen = false;
            this.commentText = '';
            this.pending = null;
        },

        stage(comment) {
            this.comments.push(comment);
        },

        unstage(id) {
            this.comments = this.comments.filter((c) => c.id !== id);
        },

        clearComments() {
            this.comments = [];
        },

        /** The document the staged comments belong to. */
        get commentTitle() {
            return this.comments.length ? this.comments[0].title : '';
        },

        /** The payload sent alongside the next message. */
        toPayload() {
            return this.comments.map((c) => ({
                text: c.quote,
                comment: c.comment,
                artifact_id: c.artifactId,
                artifact_title: c.title,
            }));
        },
    });

    Alpine.data('canvas', () => ({
        mode: 'preview',
        drafts: {},
        saving: false,

        get canEdit() {
            return !!this.artifact?.id && !this.isProcessing && !this.resolvingVersion
                && !this.viewingVersion
                && (this.artifact.access?.capabilities?.edit
                    ?? (this.artifact.user?.id === this.$store.user?.id));
        },


        /**
         * A Markdown document is edited in the document editor itself (02/10): its page of the
         * Library, embedded here, with the AI, the comment threads and the media of any document.
         * The page keeps what is written there; « Save » makes it a new version of the document,
         * « Cancel » brings the page back to it. Code and pages keep their source.
         */
        get richEditing() {
            return this.artifact?.format === 'markdown';
        },

        /** The document's page is open in the panel: the head carries its Cancel and Save. */
        get pageOpen() {
            return this.mode === 'edit' && this.richEditing && !!this.pageUrl;
        },

        // The page's address while it is open in the panel, and the document it is for.
        pageUrl: null,
        pageFor: null,
        editorLoading: false,

        async startEditing() {
            if (!this.canEdit || this.editorLoading) return;
            if (!this.richEditing) {
                this.drafts[this.artifact.id] ??= this.content;
                this.mode = 'edit';
                return;
            }

            const id = this.artifact.id;
            this.editorLoading = true;
            try {
                const res = await api.post(`/library/artifacts/${id}/page`);
                if (this.artifact?.id !== id) return;
                this.pageFor = id;
                this.pageUrl = res.data.url;
                this.mode = 'edit';
            } catch {
                toast.error(__('The editor couldn’t open.'));
            } finally {
                this.editorLoading = false;
            }
        },

        /** The page's editor, inside the frame (same origin). */
        pageEditor() {
            const frame = this.$refs.page;
            const root = frame?.contentDocument?.querySelector('[x-data^="editorView"]');
            return root && frame.contentWindow.Alpine ? frame.contentWindow.Alpine.$data(root) : null;
        },

        /** Takes the page off the panel; what was written there stays on it. */
        closeEditor() {
            this.pageUrl = null;
            this.pageFor = null;
        },

        async cancelEditing() {
            const id = this.pageFor;
            this.closeEditor();
            delete this.drafts[this.artifact.id];
            this.mode = 'preview';
            if (id) await api.post(`/library/artifacts/${id}/page/discard`).catch(() => {});
        },

        async saveEditing() {
            if (!this.canEdit || this.saving) return;
            const id = this.artifact.id;
            this.saving = true;
            try {
                let response;
                if (this.pageFor === id) {
                    // What is still being typed is saved on the page first; the server reads the page.
                    const page = this.pageEditor();
                    await page?.save?.();
                    if (page && ['conflict', 'error', 'offline'].includes(page.saveState)) throw new Error(page.saveState);
                    response = await api.post(`/library/artifacts/${id}/page/save`);
                    this.closeEditor();
                } else {
                    response = await api.patch(`/library/artifacts/${id}`, { content: this.drafts[id] });
                }
                delete this.drafts[id];
                this.$store.canvas.rememberBody(response.data);
                if (this.artifact?.id === id) {
                    this.$store.canvas.requestedVersion = null;
                    this.$store.canvas.artifact = response.data;
                    this.viewLatest();
                    this.mode = 'preview';
                }
                toast.success(__('Changes saved'));
            } catch (error) {
                toast.error(__('Couldn’t save. Your draft has been kept.'));
            } finally {
                this.saving = false;
            }
        },

        menuOpen: false,
        expanded: false,

        /** Non-null while an older revision is on screen. */
        viewingVersion: null,

        /**
         * True while an older revision is being fetched. The document arrives
         * before its revisions do, so without this the panel would paint the
         * latest content and then swap it out.
         */
        resolvingVersion: false,

        /** The revision being resolved, so the label can name it right away. */
        pendingVersion: null,

        /** True while a restore is in flight. */
        restoring: false,

        /** The revision on screen, whether settled or still arriving. */
        get shownVersion() {
            return this.viewingVersion
                ?? this.pendingVersion
                ?? this.artifact?.version;
        },
        versionContent: null,
        versions: [],

        /**
         * The width the user has asked for, before clamping. Kept separate from
         * the rendered width so that temporarily having less room — the left nav
         * reopening, a smaller window — narrows the panel without overwriting
         * the preference.
         */
        width: 0,

        init() {
            const stored = localStorage.getItem(WIDTH_KEY);

            // The variable belongs to the pane on screen: a meeting's panel keeps its width.
            if (stored && (!sidebar.isOpen() || sidebar.isOpen('canvas'))) {
                document.documentElement.style.setProperty(
                    '--sidebar-width',
                    stored
                );
            }

            // The panel host restores whichever pane was last open, but Canvas
            // has nothing to restore — the document is not part of that state.
            // Rather than showing an empty panel, close it and let the card in
            // the conversation open it again.
            if (sidebar.isOpen('canvas') && !this.$store.canvas.artifact) {
                sidebar.close();
            }

            this.width = parseInt(stored, 10) || 0;

            // Reopening the left nav must not squeeze the conversation: the
            // chat column keeps its floor and the panel gives up the space.

            this.navObserver = new MutationObserver(() => this.reclamp());
            this.navObserver.observe(document.documentElement, {
                attributes: true,
                attributeFilter: ['data-collapsed'],
            });

            this._onResize = () => this.reclamp();
            window.addEventListener('resize', this._onResize);

            this._onSidebarChange = () => this.reclamp();
            window.addEventListener('sidebar-change', this._onSidebarChange);

            // The drag handle is part of the panel host, not of this pane, so
            // it is wired up here instead of through directives in the markup.
            const resizer = document.getElementById('sidebar-resizer');

            resizer?.addEventListener('mousedown', (e) => {
                if (!sidebar.isOpen('canvas')) return;
                e.preventDefault();
                this.startResize(e);
            });

            resizer?.addEventListener('touchstart', (e) => {
                if (!sidebar.isOpen('canvas')) return;
                e.preventDefault();
                this.startResize(e);
            }, { passive: false });

            resizer?.addEventListener('keydown', (e) => {
                if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && sidebar.isOpen('canvas')) {
                    e.preventDefault();
                    this.nudge(e.key === 'ArrowLeft' ? -32 : 32);
                }
            });

            // A document that only renders as a page has nothing useful to show
            // in prose form, and code is more useful as source than as a
            // rendered blob — so the default view follows the format.
            this.$watch('artifact', () => {
                // Another document, or this one written again: the editor's changes wait as a draft.
                this.closeEditor();
                this.mode = this.artifact?.format === 'code'
                    ? 'source'
                    : 'preview';

                this.viewLatest();

                // Revisions belong to the document that was open, so drop them
                // when a different one arrives.
                this.versions = [];

                const wanted = this.$store.canvas.requestedVersion;

                if (wanted && wanted < (this.artifact?.version || 1)) {
                    this.pendingVersion = wanted;
                    this.resolvingVersion = true;
                    this.showVersion(wanted);
                }
            });

            // Bound to the pane, not to the document body: the body lives
            // inside `x-if="artifact"` and does not exist yet at init, so
            // binding there silently attached nothing. captureSelection()
            // checks the selection is actually inside the document.
            this.$el.addEventListener('mouseup', () => {
                // Not while the document is edited: the passage is wrapped in <mark>, which the
                // editor would keep as a highlight of the text (02/10).
                if (this.mode === 'edit') return;
                captureSelection(
                    this.$refs.body,
                    this.artifact,
                    this.$store.canvas
                );
            });
        },

        get artifact() {
            return this.$store.canvas.artifact;
        },

        get isProcessing() {
            return this.$store.canvas.isProcessing;
        },

        get content() {
            if (this.versionContent !== null) {
                return this.versionContent;
            }

            return this.artifact?.content || '';
        },

        get isRenderable() {
            return RENDERABLE.includes(this.artifact?.format);
        },

        /** Code has no rendered form, so it offers no preview toggle. */
        get canPreview() {
            return !this.artifact?.media && this.artifact?.format !== 'code';
        },

        get formatLabel() {
            const artifact = this.artifact;

            if (!artifact) {
                return '';
            }

            return artifact.format === 'code'
                ? (artifact.language || 'code')
                : artifact.format;
        },

        get sourceLanguage() {
            return this.artifact?.format === 'markdown'
                ? 'markdown'
                : this.artifact?.format || 'text';
        },

        get hasVersions() {
            return (this.artifact?.version || 1) > 1;
        },

        close() {
            this.$store.canvas.close();
        },

        copy() {
            copyContent(this.content);
        },

        get downloadFormats() {
            return downloadFormatsFor(
                this.artifact,
                this.$store.canvas.templatesFor(this.$data.conversation?.preset?.id)
            );
        },

        download(format = 'source') {
            downloadArtifact(this.artifact, this.content, format);
        },

        /** The revisions of the open document, fetched once. */
        async loadVersions() {
            if (this.versions.length || !this.artifact?.id) {
                return this.versions;
            }

            // Opened from a card, the document arrives with its revisions
            // embedded — nothing to fetch.
            if (this.artifact.versions?.length) {
                this.versions = this.artifact.versions;
                return this.versions;
            }

            try {
                const res = await api.get(
                    `/library/artifacts/${this.artifact.id}/versions`
                );

                // The document itself, its revisions embedded (ListArtifactVersionsRequestHandler):
                // reading `.data` there left the list empty, and the arrows did nothing after a save.
                this.versions = res.data?.versions || res.data?.data || [];
            } catch (err) {
                this.versions = [];
            }

            return this.versions;
        },

        /** Show one revision. Anything at or past the latest returns to it. */
        async showVersion(version) {
            if (!version || version >= (this.artifact?.version || 1)) {
                this.viewLatest();
                return;
            }

            this.pendingVersion = version;
            this.resolvingVersion = true;

            try {
                const versions = await this.loadVersions();
                const match = versions.find((v) => v.version === version);

                if (!match) {
                    return;
                }

                this.viewingVersion = match.version;
                this.versionContent = match.content;
            } finally {
                this.resolvingVersion = false;
                this.pendingVersion = null;
            }
        },

        /**
         * Make the revision on screen current again. It becomes a new revision
         * rather than discarding the ones after it — restoring is an edit, and
         * the model patches against whatever is current, so it has to be the
         * newest state rather than a rewritten history.
         */
        async restoreVersion() {
            const version = this.viewingVersion;

            if (!version || !this.artifact?.id || this.restoring) {
                return;
            }

            this.restoring = true;

            try {
                const res = await api.post(
                    `/library/artifacts/${this.artifact.id}/restore`,
                    { version }
                );

                // The panel was opened at the card's revision, and that
                // request outlives the restore — without clearing it the
                // artifact watcher would send the panel straight back to the
                // revision just replaced, and the restore would look inert.
                this.$store.canvas.requestedVersion = null;

                // The response carries the restored document with every
                // revision embedded, so the watcher's loadVersions() finds
                // them without refetching. Assigning them here would be
                // pointless: the watcher clears them on the way through.
                this.$store.canvas.artifact = res.data;
                this.viewLatest();

                toast.success(__('Version restored'));
            } catch (err) {
                toast.error(__('Could not restore this version.'));
            } finally {
                this.restoring = false;
            }
        },

        /** Step one revision back or forward. */
        stepVersion(delta) {
            const current = this.viewingVersion || this.artifact?.version || 1;
            const target = current + delta;

            if (target < 1) {
                return;
            }

            this.showVersion(target);
        },

        get canStepBack() {
            return (this.viewingVersion || this.artifact?.version || 1) > 1;
        },

        viewLatest() {
            this.viewingVersion = null;
            this.versionContent = null;
        },

        toggleExpand() {
            this.expanded = !this.expanded;

            // Expanded means "as wide as the chat column can spare", which
            // setWidth clamps — not the whole window.
            this.setWidth(this.expanded
                ? this.maxWidth()
                : this.defaultWidth());
        },

        /* ---- resizing ---------------------------------------------------- */

        startResize(event) {
            // Flagged on <html>, not on the panel: the drag has to suppress
            // text selection and iframe hit-testing across the whole document,
            // not only inside the panel it is resizing.
            document.documentElement.dataset.sidebarResizing = 'true';

            const isRtl = document.documentElement.dir === 'rtl';
            let frame = null;
            let pending = null;

            // Dragging fires far faster than the screen repaints. Painting on
            // an animation frame keeps one width change per frame, and the
            // preference is written once at the end rather than on every
            // pointer move — a synchronous storage write per event is what
            // made resizing chew the main thread.
            const move = (e) => {
                const x = e.touches ? e.touches[0].clientX : e.clientX;
                pending = isRtl ? x : window.innerWidth - x;

                if (frame !== null) {
                    return;
                }

                frame = requestAnimationFrame(() => {
                    frame = null;
                    this.width = pending;
                    this.apply(pending);
                });
            };

            const stop = () => {
                delete document.documentElement.dataset.sidebarResizing;

                if (frame !== null) {
                    cancelAnimationFrame(frame);
                    frame = null;
                }

                if (pending !== null) {
                    this.setWidth(pending);
                }

                window.removeEventListener('mousemove', move);
                window.removeEventListener('mouseup', stop);
                window.removeEventListener('touchmove', move);
                window.removeEventListener('touchend', stop);
            };

            window.addEventListener('mousemove', move);
            window.addEventListener('mouseup', stop);
            window.addEventListener('touchmove', move);
            window.addEventListener('touchend', stop);
        },

        nudge(delta) {
            const current = document.getElementById('sidebar').offsetWidth;
            this.setWidth(current + delta);
        },

        /**
         * The widest the panel may be right now. The conversation keeps a
         * floor of MIN_CHAT, and the left nav — when the user opens it — takes
         * its width out of the panel's budget rather than out of the thread.
         */
        maxWidth() {
            const navOpen = !document.documentElement.dataset.collapsed
                && window.innerWidth >= 1024;

            return Math.max(
                MIN_PANEL,
                window.innerWidth - MIN_CHAT - (navOpen ? NAV_WIDTH : 0)
            );
        },

        /**
         * Half the window, or whatever is left once the conversation has its
         * floor — whichever is smaller. Used when the user has no saved width.
         */
        defaultWidth() {
            return Math.max(
                MIN_PANEL,
                Math.min(window.innerWidth / 2, this.maxWidth())
            );
        },

        /**
         * Re-apply the clamp after something else changed the space available.
         * Only while Canvas is the pane on screen — otherwise the width read
         * back belongs to a different pane.
         */
        reclamp() {
            if (!sidebar.isOpen('canvas')) {
                return;
            }

            // apply(), not setWidth(): having less room right now is not the
            // user changing their preference, and resize fires in bursts.
            this.apply(this.width || this.defaultWidth());
        },

        /** Clamp and paint, without touching the stored preference. */
        apply(width) {
            const clamped = Math.min(
                Math.max(width, MIN_PANEL),
                this.maxWidth()
            );

            // Only assign when it actually changes: this runs once per frame
            // during a drag, and `expanded` is read by the header, so writing
            // it unconditionally re-renders on every frame for nothing.
            const expanded = clamped >= this.maxWidth();

            if (expanded !== this.expanded) {
                this.expanded = expanded;
            }

            document.documentElement.style.setProperty(
                '--sidebar-width',
                `${clamped}px`
            );

            return clamped;
        },

        setWidth(width) {
            this.width = width;

            localStorage.setItem(WIDTH_KEY, `${this.apply(width)}px`);
        },

        /* ---- commenting -------------------------------------------------- */

        /* The selection popover itself lives in the store and is rendered once
           for the page, because inline cards raise the same box. What is left
           here is only the panel's share of it: the pane binds mouseup to
           captureSelection() in init(), and these forward the box's controls. */

        get commentOpen() {
            return this.$store.canvas.commentOpen;
        },

        stageComment() {
            this.$store.canvas.stageComment();
        },

        cancelComment() {
            this.$store.canvas.cancelComment();
        },

    }));

    /**
     * A document rendered in the conversation rather than in the panel.
     *
     * Inline documents are always prose — ArtifactKind::forFormat sends every
     * other format to the panel — so there is one renderer here and no
     * source/preview toggle to choose between.
     */
    Alpine.data('artifactCard', (card) => ({
        card,
        expanded: false,
        overflowing: false,
        menuOpen: false,

        /**
         * Whether the panel exists on this page. Read once, because the answer
         * comes from the DOM — the pane is rendered or not by a Twig gate and
         * never appears later — and a DOM read is not something x-show can
         * track. Held as plain state so the button that depends on it is
         * bound to something reactive.
         */
        available: false,

        init() {
            this.available = this.$store.canvas.isAvailable;

            // The body is a custom element that fills itself in after the
            // fact, so its height is not known at init and cannot be measured
            // once. The clip box itself is pinned to its max height, so a
            // ResizeObserver on it only catches the column changing width —
            // growing content shows up as mutations instead.
            this.observer = new ResizeObserver(() => this.schedule());
            this.mutations = new MutationObserver(() => this.schedule());

            this.$nextTick(() => {
                const clip = this.$refs.clip;

                if (!clip) {
                    return;
                }

                this.observer.observe(clip);
                this.mutations.observe(clip, {
                    childList: true,
                    subtree: true,
                    characterData: true,
                });

                this.measure();
            });

            this.$el.addEventListener('mouseup', () => {
                captureSelection(
                    this.$refs.body,
                    this.card,
                    this.$store.canvas
                );
            });
        },

        destroy() {
            this.observer?.disconnect();
            this.mutations?.disconnect();

            if (this.frame) {
                cancelAnimationFrame(this.frame);
            }
        },

        /**
         * Measure once per frame. Rendering a document fires a burst of
         * mutations, and each one would otherwise force its own layout.
         */
        schedule() {
            if (this.frame) {
                return;
            }

            this.frame = requestAnimationFrame(() => {
                this.frame = null;
                this.measure();
            });
        },

        /** Null while the text is still on its way. */
        get content() {
            return this.$store.canvas.body(this.card);
        },

        get loading() {
            return this.content === null;
        },

        get failed() {
            return this.content === false;
        },

        get isEmail() {
            return this.card?.kind === 'email';
        },

        /** Whether the panel is still on offer for a wider read. */
        get canOpen() {
            return this.available && !this.card?.pending;
        },

        /**
         * Where this draft can be opened, once it is short enough to survive
         * the trip. Empty for anything that is not an email.
         */
        get mailTargets() {
            if (!this.isEmail || this.loading || this.failed) {
                return [];
            }

            return mailTargetsFor(this.card?.title, this.content);
        },

        /**
         * Shown while clamped, and again once expanded so the reader can put
         * it back.
         */
        get showToggle() {
            return this.overflowing || this.expanded;
        },

        measure() {
            const clip = this.$refs.clip;

            if (!clip) {
                return;
            }

            // A couple of pixels of rounding is not an overflow.
            this.overflowing = clip.scrollHeight - clip.clientHeight > 8;
        },

        copy() {
            copyContent(this.content);
        },

        get downloadFormats() {
            return downloadFormatsFor(
                this.card,
                this.$store.canvas.templatesFor(this.$data.conversation?.preset?.id)
            );
        },

        download(format = 'source') {
            downloadArtifact(this.card, this.content, format);
        },

        openMail(url) {
            window.open(url, '_blank', 'noopener');
            this.menuOpen = false;
        },
    }));

    /**
     * The selection popover, rendered once for the page.
     *
     * It is fixed-positioned and raised by whichever surface the reader
     * selected text on — the panel or any inline card — so it belongs to
     * neither of them and reads its state from the store.
     */
    Alpine.data('canvasCommentBox', () => ({
        get open() {
            return this.$store.canvas.commentOpen;
        },

        init() {
            this.$watch('open', (open) => {
                if (!open) {
                    return;
                }

                this.$nextTick(() => {
                    this.position();
                    this.$refs.commentInput?.focus();
                });
            });
        },

        position() {
            const box = this.$refs.commentBox;
            const rect = this.$store.canvas.commentRect;

            if (!box || !rect) {
                return;
            }

            const width = box.offsetWidth;
            const left = Math.min(
                Math.max(8, rect.left),
                window.innerWidth - width - 8
            );

            box.style.top = `${rect.bottom + 8}px`;
            box.style.left = `${left}px`;
        },

        stage() {
            this.$store.canvas.stageComment();
        },

        cancel() {
            this.$store.canvas.cancelComment();
        },
    }));
}
