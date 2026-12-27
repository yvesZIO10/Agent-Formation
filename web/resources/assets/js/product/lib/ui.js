/** What the components of the screens need, without anything of the page: the editor uses them outside DemoBox too. */
import { clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';

export const cn = (...inputs) => twMerge(clsx(inputs));

/** A narrow window, where the canvas would cover the whole thread. */
export const onPhone = () => window.matchMedia('(max-width: 767px)').matches;

/** The cursor back in the message field of the page, if it has one. On a phone it would open the keyboard: only a person does. */
export const focusComposer = () => window.requestAnimationFrame(() => {
    if (!onPhone()) {
        document.querySelector('textarea[data-composer]:not(:disabled)')?.focus({ preventScroll: true });
    }
});

/** Something closed: the cursor returns where it was, else to the message field. */
export const giveFocusBack = (before) => {
    if (before && before !== document.body && before.isConnected && before.getClientRects().length > 0) {
        before.focus({ preventScroll: true });
    } else {
        focusComposer();
    }
};

const isMac = /Mac|iPhone|iPad/.test(navigator.platform);
const MAC_KEYS = { Ctrl: '⌘', Maj: '⇧', Alt: '⌥' };
/** The keys of a shortcut, as this computer names them. */
export const keysOf = (...keys) => (isMac ? keys.map((key) => MAC_KEYS[key] || key) : keys);
