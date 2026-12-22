import { useEffect, useState } from 'react';
import { __ } from '../../base/translate';
import { boot } from '../lib';
import { Button } from './button';
import { badgeLink } from './misc';

const KEY = 'consent.tracking';

const read = () => {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
};

/**
 * The audience tools set in Settings › Script tags wait, inert, in the <template id="tracking"> of product.twig; once
 * accepted, their scripts are written into the page (a script copied from a template would not run).
 */
function startTracking() {
    const template = document.getElementById('tracking');
    if (!template || template.dataset.started) return;
    template.dataset.started = '1';
    template.content.childNodes.forEach((node) => {
        if (node.nodeName !== 'SCRIPT') {
            document.head.appendChild(node.cloneNode(true));
            return;
        }
        const script = document.createElement('script');
        [...node.attributes].forEach((a) => script.setAttribute(a.name, a.value));
        script.text = node.textContent;
        document.head.appendChild(script);
    });
}

/**
 * Cookies: asked only when an audience tool is set. « Decline » weighs as much as « Accept », and the choice is kept
 * in this browser.
 */
export function ConsentBanner() {
    const [choice, setChoice] = useState(read);
    const asked = Boolean(document.getElementById('tracking'));
    useEffect(() => {
        if (choice === 'yes') startTracking();
    }, [choice]);

    if (!asked || choice) return null;
    const choose = (value) => {
        try {
            localStorage.setItem(KEY, value);
        } catch {
            // Asked again on the next page.
        }
        setChoice(value);
    };

    return (
        <div
            role="dialog"
            aria-label={__('Cookies')}
            className="fixed inset-x-3 bottom-3 z-50 grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-4 shadow-[var(--ds-shadow-popover)] sm:left-auto sm:right-4 sm:max-w-sm dark:border-white/[0.08]"
        >
            <p className="text-sm leading-5 text-[var(--ds-text-secondary)]">
                {__('We would like to measure the audience of the site to improve it. Nothing is measured without your agreement.')}
            </p>
            <div className="flex flex-wrap items-center gap-2">
                <Button variant="outline" size="sm" onClick={() => choose('no')}>{__('Decline')}</Button>
                <Button variant="outline" size="sm" onClick={() => choose('yes')}>{__('Accept')}</Button>
                {boot.policies?.privacy && <a href="/policies/privacy" className={badgeLink}>{__('Privacy policy')}</a>}
            </div>
        </div>
    );
}
