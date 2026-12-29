/** Apart from `visual-dark-adapt.js`, which a server without React also reads. */
import { useEffect, useState } from 'react';
import { themeElement } from '../../product/ui/layer.js';

/** Read current DemoBox app dark mode (`<html data-mode="dark">`). */
export function isAppDarkMode() {
    if (typeof document === 'undefined') return false;
    return themeElement().getAttribute('data-mode') === 'dark';
}

/** React hook that reactively tracks DemoBox's light/dark theme (`data-mode="dark"`). */
export function useAppDarkMode() {
    const [dark, setDark] = useState(() => isAppDarkMode());
    useEffect(() => {
        if (typeof document === 'undefined' || typeof MutationObserver === 'undefined') return undefined;
        const sync = () => setDark(isAppDarkMode());
        sync();
        const mo = new MutationObserver(sync);
        mo.observe(themeElement(), { attributes: true, attributeFilter: ['data-mode'] });
        return () => mo.disconnect();
    }, []);
    return dark;
}
