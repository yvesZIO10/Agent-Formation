`use strict`;

import { p__ } from './translate.js';

/**
 * Every keyboard shortcut the app knows about, defined once.
 *
 * Shortcuts are a client concern end to end: the combination, the scope it
 * applies in, the label the settings page shows and the glyphs the chips
 * render all come from here. The server's only involvement is storing the ids
 * the user has switched off (`user.preferences.disabled_shortcuts`), which it
 * treats as opaque strings.
 *
 * Fields:
 *   keys        the combination, platform-neutral. `mod` resolves to ⌘ on
 *               Apple and Ctrl everywhere else, at match and at display time.
 *   group       which block of the settings page and the cheat sheet it sits
 *               in. See GROUPS below.
 *   scope       'global' is dispatched by the controller's own listener.
 *               'item' is dispatched by itemActions() instead, because the
 *               condition — an item menu being open — is per-component Alpine
 *               state the singleton cannot see. See app/item-actions.js.
 *   toggleable  false for entries that are documentation only: they appear in
 *               the lists so the keys are discoverable, but they are handled
 *               elsewhere and must not be switchable. Escape is the reason
 *               this exists — letting someone disable "Escape closes the
 *               modal" would be a trap.
 *   label       lazy so it resolves after window.locale is in place.
 *
 * On translation: the key tokens themselves — R, D, ⌘, ⇧, Ctrl, Esc — are
 * universal and are never run through gettext. Only these labels are, and only
 * the settings page and the cheat sheet need them: every other surface renders
 * a chip beside text the template already translated.
 *
 * Ids are short because they are also what lands in the stored opt-out list.
 */

/** Ordered, so the settings page and the cheat sheet group the same way. */
export const GROUPS = [
    { key: 'general', label: () => p__('shortcut-group', 'General') },
    { key: 'navigation', label: () => p__('shortcut-group', 'Navigation') },
    { key: 'item', label: () => p__('shortcut-group', 'Item menu') },
    { key: 'composer', label: () => p__('shortcut-group', 'Composer') },
    { key: 'editor', label: () => p__('shortcut-group', 'Document editor') },
];

export const CATALOG = {
    // ── General ──────────────────────────────────────────────────────────
    new: {
        keys: 'mod+shift+o',
        group: 'general',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'New'),
    },

    create: {
        keys: 'n',
        group: 'general',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Create on this page'),
    },

    search: {
        keys: 'mod+k',
        group: 'general',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Search'),
    },

    // Id kept from when this was chat's incognito toggle, so a user who
    // switched the shortcut off keeps it off.
    incognito: {
        keys: 'mod+shift+x',
        group: 'general',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Private mode'),
    },

    help: {
        keys: 'mod+slash',
        group: 'general',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Keyboard shortcuts'),
    },

    // X because every mnemonic letter is spoken for by the browser: ⇧⌘I and
    // Ctrl+Shift+I open devtools, ⇧⌘N is Chrome's own incognito window, ⇧⌘T
    // reopens a closed tab, ⇧⌘P is Firefox's private window, and ⇧⌘G is find
    // previous. A shortcut that decides whether a conversation is kept is the
    // wrong place to accept a misfire, so this trades the mnemonic for a
    // combination no major browser claims. Read it as "exclude from history".

    // ── Navigation ───────────────────────────────────────────────────────
    toggle_sidebar: {
        keys: 'mod+shift+s',
        group: 'navigation',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Toggle sidebar'),
    },

    toggle_panel: {
        keys: 'mod+shift+d',
        group: 'navigation',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Toggle details panel'),
    },

    settings: {
        keys: 'mod+shift+comma',
        group: 'navigation',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Open settings'),
    },

    // Only admins have a link to switch to, so for everyone else this does
    // nothing. U because ⇧⌘A is Chrome's tab search and ⇧⌘M its profile menu.
    switch_area: {
        keys: 'mod+shift+u',
        group: 'navigation',
        scope: 'global',
        toggleable: true,
        label: () => p__('shortcut', 'Switch between admin and app'),
    },

    // ── Item menu ────────────────────────────────────────────────────────
    // Bare letters, each the initial of the action it runs. Live only while a
    // row's "…" menu is open, so they cost nothing the rest of the time.
    item_read: {
        keys: 'u',
        group: 'item',
        scope: 'item',
        toggleable: true,
        label: () => p__('shortcut', 'Mark as read or unread'),
    },

    item_share: {
        keys: 's',
        group: 'item',
        scope: 'item',
        toggleable: true,
        label: () => p__('shortcut', 'Share'),
    },

    item_rename: {
        keys: 'r',
        group: 'item',
        scope: 'item',
        toggleable: true,
        label: () => p__('shortcut', 'Rename'),
    },

    item_delete: {
        keys: 'd',
        group: 'item',
        scope: 'item',
        toggleable: true,
        label: () => p__('shortcut', 'Delete'),
    },

    item_new_tab: {
        keys: 'o',
        group: 'item',
        scope: 'item',
        toggleable: true,
        label: () => p__('shortcut', 'Open in new tab'),
    },

    // ── Composer ─────────────────────────────────────────────────────────
    // Documentation only. These already work — Enter and Shift+Enter are
    // handled by the Lexical composer, Escape by ModalController and
    // PreviewController — and are listed so they are discoverable. They carry
    // no handler and cannot be switched off.
    composer_send: {
        keys: 'enter',
        group: 'composer',
        scope: 'global',
        toggleable: false,
        label: () => p__('shortcut', 'Send message'),
    },

    composer_newline: {
        keys: 'shift+enter',
        group: 'composer',
        scope: 'global',
        toggleable: false,
        label: () => p__('shortcut', 'New line'),
    },

    dismiss: {
        keys: 'escape',
        group: 'composer',
        scope: 'global',
        toggleable: false,
        label: () => p__('shortcut', 'Close dialog or menu'),
    },

    // ── Document editor ──────────────────────────────────────────────────
    // Documentation only, handled by the editor itself (app/editor.js,
    // onEditorKeydown): listed so they are discoverable (r29).
    editor_ai: {
        keys: 'mod+j',
        group: 'editor',
        scope: 'editor',
        toggleable: false,
        label: () => p__('shortcut', 'Ask the AI'),
    },

    editor_comment: {
        keys: 'mod+shift+m',
        group: 'editor',
        scope: 'editor',
        toggleable: false,
        label: () => p__('shortcut', 'Comment the selection'),
    },

    editor_undo: {
        keys: 'mod+z',
        group: 'editor',
        scope: 'editor',
        toggleable: false,
        label: () => p__('shortcut', 'Undo'),
    },

    editor_redo: {
        keys: 'mod+y',
        group: 'editor',
        scope: 'editor',
        toggleable: false,
        label: () => p__('shortcut', 'Redo'),
    },
};
