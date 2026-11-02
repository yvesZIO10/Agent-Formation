/**
 * Lexical, and the node class that depends on it, loaded on demand.
 *
 * This module is part of the `base` bundle, which every page pulls in --
 * login and admin included. Lexical is ~64kB gzipped and only three screens
 * have a composer, so importing it at module scope would make every other
 * page pay for an editor it never shows. Vite splits these dynamic imports
 * into their own chunk, fetched the first time a composer is connected.
 */
/** How long the typing has to stop before the trailing action reappears. */
const IDLE_DELAY = 1000;

/**
 * How much has to be typed before the trailing action is worth offering.
 *
 * Emptiness is not the test: a lone space or a stray keystroke is nothing to
 * enhance, and a button that offers to improve "a" is noise. Overridable per
 * composer with the min-prompt-length attribute.
 */
const MIN_PROMPT_LENGTH = 3;

let enginePromise = null;

function loadEngine() {
    if (enginePromise) {
        return enginePromise;
    }

    enginePromise = (async () => {
        const [lexical, plainText, history] = await Promise.all([
            import('lexical'),
            import('@lexical/plain-text'),
            import('@lexical/history'),
        ]);

        /**
         * A reference tag in the prompt -- @image1, @element2.
         *
         * A TextNode subclass rather than a decorator: the text *is* the tag,
         * it just has to look like one and behave atomically. Token mode
         * gives the atomic half (it cannot be edited from the middle and
         * deletes in one go); createDOM gives the class that colours it.
         */
        class TagNode extends lexical.TextNode {
            static getType() {
                return 'composer-tag';
            }

            static clone(node) {
                return new TagNode(node.__text, node.__key);
            }

            static importJSON(json) {
                return $createTagNode(json.text);
            }

            exportJSON() {
                return { ...super.exportJSON(), type: TagNode.getType() };
            }

            createDOM(config) {
                const dom = super.createDOM(config);
                dom.className = 'composer-tag';
                return dom;
            }
        }

        const $createTagNode = (text) => {
            const node = new TagNode(text);
            node.setMode('token');
            return node;
        };

        const $isTagNode = (node) => node instanceof TagNode;

        return {
            ...lexical,
            registerPlainText: plainText.registerPlainText,
            registerHistory: history.registerHistory,
            createEmptyHistoryState: history.createEmptyHistoryState,
            TagNode,
            $createTagNode,
            $isTagNode,
        };
    })();

    return enginePromise;
}

/**
 * The composer's text input.
 *
 * Presents itself to the outside world as an ordinary field -- it has a
 * `value`, it fires `input`, and `focus()` works -- so Alpine binds it the
 * same way it bound the <textarea> this replaces:
 *
 *   <x-composer-input :value="prompt" @input="prompt = $event.target.value">
 *
 * Inside, it is a Lexical editor. That buys the things a hand-rolled
 * contenteditable gets wrong: IME composition (CJK input methods, and Android
 * keyboards that compose whole words even in English), undo/redo, paste and
 * selection across browsers. It is also the ground the chat composer needs
 * for @-mentions and slash commands later -- those want a document model with
 * atomic nodes, not string surgery on innerHTML.
 *
 * Attributes:
 *   value        the text to show (setting it replaces the content)
 *   placeholder  shown while empty
 *   maxlength    hard cap on characters
 *   pattern      regex source matching inline tags, e.g. "[@#](?:image)\\d+".
 *                Omitted or empty = no tag rendering.
 *   disabled     makes the editor read-only
 */
export class ComposerInputElement extends HTMLElement {
    static get observedAttributes() {
        return [
            'value', 'placeholder', 'maxlength', 'pattern', 'disabled',
            'min-prompt-length',
        ];
    }

    constructor() {
        super();

        this._editor = null;
        this._editable = null;
        this._teardown = [];

        // The last value the outside world knows about. `:value` re-sets on
        // every keystroke, so without this the editor would be rebuilt from
        // its own output mid-typing and the caret would jump to the start.
        this._value = '';

        this._composing = false;
        this._tagPattern = null;
        this._booting = false;
        this._lex = null;
        this._overlay = null;
        this._trailing = null;
        this._idleTimer = 0;
    }

    async connectedCallback() {
        if (this._editor || this._booting) {
            return;
        }

        this._booting = true;

        this._editable = document.createElement('div');
        this._editable.contentEditable = 'true';
        this._editable.setAttribute('role', 'textbox');
        this._editable.setAttribute('aria-multiline', 'true');
        this._editable.spellcheck = true;
        this._editable.className = 'composer-input-editable';

        // A host may supply its own placeholder row -- a flex line holding the
        // placeholder text and, after it, something of its own like the
        // composer's "Surprise me" chip. When one is present the element
        // writes its placeholder into that row instead of drawing its own,
        // so the text and the chip lay out together and wrap together.
        this._overlay = this.querySelector('[data-placeholder-overlay]') || null;
        this.toggleAttribute('data-has-overlay', !!this._overlay);

        // An action the host wants parked at the end of whatever is typed --
        // the composer's Enhance button. It is the same slot the placeholder
        // row's button occupies while the field is empty; the two are never
        // wanted at once.
        this._trailing = this.querySelector('[data-trailing-action]') || null;

        this.appendChild(this._editable);

        // Show the placeholder immediately: the engine is a network fetch
        // away, and an empty box in the meantime would look broken.
        this._applyPlaceholder();
        this._syncEmptyState();

        let lex;
        try {
            lex = await loadEngine();
        } catch (error) {
            console.error('[composer-input] could not load the editor', error);
            this._booting = false;
            return;
        }

        this._booting = false;

        // Disconnected while the chunk was in flight.
        if (!this.isConnected) {
            return;
        }

        this._lex = lex;

        this._editor = lex.createEditor({
            namespace: 'composer',
            nodes: [lex.TagNode],
            // Never let an editor fault take the page down with it: the
            // composer is one control on an otherwise working screen.
            onError: (error) => console.error('[composer-input]', error),
            theme: { paragraph: 'composer-input-paragraph' },
        });

        this._editor.setRootElement(this._editable);

        this._teardown.push(lex.registerPlainText(this._editor));
        this._teardown.push(
            lex.registerHistory(this._editor, lex.createEmptyHistoryState(), 300)
        );
        this._teardown.push(this._registerTagTransform());
        this._teardown.push(this._registerChangeListener());
        this._teardown.push(this._registerEnter());

        // An IME holds provisional text in the DOM between these two events.
        // Re-reading or rewriting in that window is what loses its anchor.
        this._editable.addEventListener('compositionstart', this._onCompositionStart);
        this._editable.addEventListener('compositionend', this._onCompositionEnd);

        this._applyDisabled();
        this._applyPattern();

        // Whatever was set while the engine was loading, plus anything the
        // host bound before then.
        //
        // Nothing has been typed yet, so the field starts settled -- but the
        // trailing action is placed only once Lexical has the text on screen.
        // Measuring straight after update() returns measured an editable that
        // was still empty, and parked the button at the origin, on top of the
        // first words. It stayed there until the next keystroke moved it,
        // which is what made a remixed prompt look broken.
        this._setText(
            this._value || this.getAttribute('value') || '',
            false,
            () => {
                clearTimeout(this._idleTimer);
                this.setAttribute('data-idle', '');
                this._positionTrailing();
            }
        );

        this.dispatchEvent(new Event('ready', { bubbles: false }));
    }

    disconnectedCallback() {
        this._teardown.forEach((fn) => {
            try {
                fn();
            } catch (e) {
                /* already torn down */
            }
        });
        this._teardown = [];

        if (this._editor) {
            this._editor.setRootElement(null);
            this._editor = null;
        }

        // Take the editable with us. The composers sit inside
        // <template x-if="form">, so Alpine can pull this element out of the
        // DOM and put it back; leaving the old div behind would have
        // connectedCallback append a second one on top of it.
        if (this._editable) {
            this._editable.removeEventListener('compositionstart', this._onCompositionStart);
            this._editable.removeEventListener('compositionend', this._onCompositionEnd);
            this._editable.remove();
            this._editable = null;
        }

        clearTimeout(this._idleTimer);
        this._idleTimer = 0;
        this._lex = null;
        this._composing = false;
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) {
            return;
        }

        switch (name) {
            case 'value':
                // Ignore the echo of our own input event.
                if ((newValue || '') !== this._value) {
                    this._setText(newValue || '');
                }
                break;
            case 'placeholder':
                this._applyPlaceholder();
                break;
            case 'pattern':
                this._applyPattern();
                break;
            case 'disabled':
                this._applyDisabled();
                break;
            case 'min-prompt-length':
                this._syncEmptyState();
                break;
            default:
                break;
        }
    }

    /* ---------------------------------------------------------------- API */

    get value() {
        return this._value;
    }

    set value(next) {
        next = next == null ? '' : String(next);

        if (next !== this._value) {
            this._setText(next);
        }
    }

    get maxLength() {
        const raw = parseInt(this.getAttribute('maxlength') || '', 10);
        return Number.isFinite(raw) && raw > 0 ? raw : null;
    }

    get minPromptLength() {
        const raw = parseInt(this.getAttribute('min-prompt-length') || '', 10);
        return Number.isFinite(raw) && raw >= 0 ? raw : MIN_PROMPT_LENGTH;
    }

    get disabled() {
        return this.hasAttribute('disabled')
            && this.getAttribute('disabled') !== 'false';
    }

    focus() {
        if (this._editor && !this.disabled) {
            this._editor.focus();
            return;
        }

        // Still booting: remember the intent so the click that focused an
        // empty composer is not simply lost.
        if (!this.disabled) {
            this.addEventListener('ready', () => this.focus(), { once: true });
        }
    }

    blur() {
        this._editable?.blur();
    }

    /** Replace the content and leave the caret at the end. */
    setValueAndFocus(next) {
        this._setText(next == null ? '' : String(next), true);
        this.focus();
    }

    /* ----------------------------------------------------------- internals */

    _onCompositionStart = () => {
        this._composing = true;
    };

    _onCompositionEnd = () => {
        this._composing = false;
    };

    _setText(text, moveCaretToEnd = false, onRendered = null) {
        const max = this.maxLength;
        if (max && text.length > max) {
            text = text.slice(0, max);
        }

        this._value = text;

        if (!this._editor) {
            return;
        }

        this._editor.update(
            () => {
                const root = this._lex.$getRoot();
                root.clear();

                // One paragraph with line breaks inside it, not a paragraph
                // per line: root.getTextContent() joins sibling paragraphs
                // with "\n\n", so paragraphs would double every newline on
                // the way back out. Shift+Enter produces a line break too, so
                // this matches what typing produces.
                const paragraph = this._lex.$createParagraphNode();

                text.split('\n').forEach((line, index) => {
                    if (index > 0) {
                        paragraph.append(this._lex.$createLineBreakNode());
                    }

                    if (line) {
                        paragraph.append(this._lex.$createTextNode(line));
                    }
                });

                root.append(paragraph);

                if (moveCaretToEnd) {
                    root.selectEnd();
                }
            },
            {
                tag: 'history-merge',
                // Fires once Lexical has reconciled, not when update() returns.
                onUpdate: onRendered || undefined,
            }
        );

        this._syncEmptyState();
        this._touch();
    }

    _registerChangeListener() {
        return this._editor.registerUpdateListener(({ editorState }) => {
            // Mid-composition the text is provisional; reporting it would make
            // the host echo it back through :value and break the IME.
            if (this._composing) {
                return;
            }

            let text = editorState.read(() => this._lex.$getRoot().getTextContent());

            const max = this.maxLength;
            if (max && text.length > max) {
                this._setText(text.slice(0, max), true);
                return;
            }

            const changed = text !== this._value;

            // Order matters: _syncEmptyState reads _value, so syncing before
            // the assignment tested the *previous* text and left the
            // placeholder up for one keystroke too long.
            this._value = text;
            this._syncEmptyState();

            if (changed) {
                this._touch();
                this.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
    }

    /**
     * Enter submits, Shift+Enter breaks the line -- the split the <textarea>
     * had, and what the host's `@keydown.enter` still expects.
     *
     * All this does is stop the newline. The real keydown carries on bubbling
     * to <x-composer-input>, where the host's own handler decides whether to
     * submit, exactly as it did when this was a textarea. Re-dispatching a
     * synthetic event here would fire that handler twice and submit twice.
     *
     * One deliberate difference from the textarea: when the host declines to
     * submit (nothing typed yet, or a generation already running) Enter now
     * does nothing rather than inserting a newline. That is the behaviour of
     * every composer users are coming from, and the alternative -- deferring
     * the decision to a microtask to see whether the host called
     * preventDefault -- is more machinery than the case is worth.
     */
    _registerEnter() {
        return this._editor.registerCommand(
            this._lex.KEY_ENTER_COMMAND,
            (event) => {
                // Shift+Enter: let Lexical insert the line break.
                if (!event || event.shiftKey) {
                    return false;
                }

                // Never steal the key mid-composition: an IME uses Enter to
                // accept the candidate it is showing.
                if (this._composing || event.isComposing) {
                    return false;
                }

                // Stops both Lexical's line break and the browser's own
                // contenteditable handling.
                event.preventDefault();
                return true;
            },
            this._lex.COMMAND_PRIORITY_LOW
        );
    }

    _applyPattern() {
        const source = this.getAttribute('pattern');

        if (!source) {
            this._tagPattern = null;
        } else {
            try {
                this._tagPattern = new RegExp(source, 'i');
            } catch (e) {
                console.error('[composer-input] bad tag pattern', source, e);
                this._tagPattern = null;
            }
        }

        // Re-run the transform over whatever is already typed: the pattern
        // changes when the user picks a different model.
        if (this._editor && this._lex) {
            this._editor.update(() => {
                this._lex.$getRoot()
                    .getAllTextNodes()
                    .forEach((node) => node.markDirty());
            });
        }
    }

    /**
     * Promote reference tags to TagNodes, and demote them again when an edit
     * leaves them no longer matching.
     */
    _registerTagTransform() {
        const promote = this._editor.registerNodeTransform(this._lex.TextNode, (node) => {
            if (!this._lex.$isTextNode(node) || !node.isSimpleText() || this._lex.$isTagNode(node)) {
                return;
            }

            if (!this._tagPattern) {
                return;
            }

            const text = node.getTextContent();
            const match = this._tagPattern.exec(text);

            if (!match || !match[0]) {
                return;
            }

            const start = match.index;
            const end = start + match[0].length;

            // splitText hands back the pieces in order; the tag is the piece
            // that begins at the match.
            let target;
            if (start === 0 && end === text.length) {
                target = node;
            } else if (start === 0) {
                [target] = node.splitText(end);
            } else if (end === text.length) {
                [, target] = node.splitText(start);
            } else {
                [, target] = node.splitText(start, end);
            }

            if (!target) {
                return;
            }

            const tag = this._lex.$createTagNode(target.getTextContent());
            target.replace(tag);
        });

        const demote = this._editor.registerNodeTransform(this._lex.TagNode, (node) => {
            const text = node.getTextContent();

            if (this._tagPattern) {
                const match = this._tagPattern.exec(text);
                if (match && match[0] === text) {
                    return;
                }
            }

            const plain = this._lex.$createTextNode(text);
            node.replace(plain);
        });

        return () => {
            promote();
            demote();
        };
    }

    /**
     * Park the trailing action at the end of the content.
     *
     * Positioned in the element's own coordinates, so it scrolls with the
     * text rather than hovering over it -- an action anchored to the end of
     * what you wrote should leave the viewport when that text does.
     */
    _positionTrailing() {
        if (!this._trailing || !this._editable) {
            return;
        }

        const end = this._endOfContentRect();

        if (!end) {
            return;
        }

        const host = this.getBoundingClientRect();
        const gap = 8;
        const height = this._trailing.offsetHeight;

        let left = end.right - host.left + gap;

        // Centred on the line rather than sharing its top edge. The button is
        // as tall as the line itself, so aligning tops left it hanging a
        // couple of pixels below -- and an absolutely positioned child still
        // counts towards the scroll container's overflow, so those two pixels
        // were enough to raise a scrollbar over a prompt that fits.
        let top = end.top - host.top + (end.height - height) / 2;
        let wrapped = false;

        // No room left on that line: drop to the next one rather than run
        // past the edge of the field.
        if (left + this._trailing.offsetWidth > this.clientWidth) {
            left = 0;
            top = end.bottom - host.top;
            wrapped = true;
        }

        // Wrapping puts the button below the last line, where there is no
        // text to make room for it. Give the editable that room, so the
        // composer grows a line instead of growing a scrollbar.
        this._editable.style.paddingBottom = wrapped ? `${height}px` : '';

        // Otherwise keep it inside the text's own box, so it can never be
        // what makes the field scrollable.
        if (!wrapped) {
            const maxTop = Math.max(0, this._editable.offsetHeight - height);
            top = Math.min(top, maxTop);
        }

        this._trailing.style.left = `${Math.max(0, left)}px`;
        this._trailing.style.top = `${Math.max(0, top)}px`;
    }

    /** A zero-width rect sitting just after the last character. */
    _endOfContentRect() {
        const last = this._lastTextNode(this._editable);

        try {
            const range = document.createRange();

            if (last) {
                range.setStart(last, last.length);
                range.setEnd(last, last.length);
            } else {
                range.selectNodeContents(this._editable);
                range.collapse(false);
            }

            const rect = range.getBoundingClientRect();

            // A collapsed range at the end of a line can measure zero in every
            // dimension; the last character's own box stands in for it.
            if (!rect.height && last && last.length) {
                range.setStart(last, last.length - 1);
                return range.getBoundingClientRect();
            }

            return rect;
        } catch (e) {
            return null;
        }
    }

    _lastTextNode(root) {
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        let node = null;
        let next;

        while ((next = walker.nextNode())) {
            node = next;
        }

        return node;
    }

    /**
     * The field is "idle" once typing has stopped for a beat. The trailing
     * action rides on this: it would otherwise sit under the caret and chase
     * every keystroke across the line, which is exactly where the eye is.
     */
    _touch() {
        this.removeAttribute('data-idle');

        // The button is hidden while typing, so any room made for it goes
        // back until it returns.
        if (this._editable) {
            this._editable.style.paddingBottom = '';
        }

        clearTimeout(this._idleTimer);

        this._idleTimer = setTimeout(() => {
            this.setAttribute('data-idle', '');
            this._positionTrailing();
        }, IDLE_DELAY);
    }

    /**
     * Drives the placeholder, which CSS cannot detect on its own: Lexical
     * always keeps a paragraph node, so the editable is never `:empty`.
     *
     * Reflected onto the host as well, so a host-supplied placeholder row is
     * shown and hidden by the same single source of truth. Emptiness is
     * measured in characters, not trimmed -- a typed space hides the
     * placeholder, the way it does in a native field.
     */
    _syncEmptyState() {
        const empty = this._value.length === 0;

        this._editable?.classList.toggle('composer-input-empty', empty);
        this.toggleAttribute('data-empty', empty);

        // A separate, stricter test than emptiness. The placeholder has to go
        // the instant anything is typed, the way a native field behaves; an
        // action that offers to work on the prompt should wait until there is
        // a prompt to work on.
        this.toggleAttribute(
            'data-has-prompt',
            this._value.trim().length >= this.minPromptLength
        );
    }

    _applyPlaceholder() {
        const text = this.getAttribute('placeholder') || '';

        if (this._editable) {
            this._editable.dataset.placeholder = text;
            // The visible placeholder is decoration in both modes, so the
            // accessible name has to be stated outright.
            this._editable.setAttribute('aria-placeholder', text);
            // aria-placeholder is not a name: without one, screen readers
            // announce an unlabelled text box. The host's own label wins.
            this._editable.setAttribute('aria-label', this.getAttribute('aria-label') || text);
        }

        const slot = this._overlay?.querySelector('[data-placeholder-text]');

        if (slot) {
            slot.textContent = text;
        }
    }

    _applyDisabled() {
        // Reflected onto the host either way, so CSS can dim the box while
        // the engine is still loading.
        const disabled = this.disabled;
        this.toggleAttribute('data-disabled', disabled);

        if (!this._editor) {
            return;
        }

        this._editor.setEditable(!disabled);
    }
}
