import React, { useCallback, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { createConfirmationController } from './confirmation-controller.js';

export function useConfirmation(scope, cancelLabel) {
    const [request, setRequest] = useState(null);
    const controller = useRef(null);
    if (!controller.current) controller.current = createConfirmationController(setRequest);
    const settle = useCallback((accepted) => controller.current.settle(accepted), []);
    const confirmAction = useCallback((options) => controller.current.request({
        ...options,
        opener: document.activeElement === document.body ? null : document.activeElement,
        fallbackOpener: document.activeElement?.closest('.avs-menu-root')?.querySelector('[aria-haspopup="menu"]')
            || document.querySelector('.avs-menu-root [aria-expanded="true"]'),
    }), []);
    useLayoutEffect(() => () => controller.current.settle(false), [scope]);
    return {
        confirmAction,
        confirmationDialog: request ? <ConfirmationDialog request={request} cancelLabel={cancelLabel} settle={settle} /> : null,
    };
}

export function ConfirmationDialog({ request, cancelLabel, settle }) {
    const panel = useRef(null);
    const cancel = useRef(null);
    const scrim = useRef(null);
    const [host] = useState(() => document.createElement('div'));
    useLayoutEffect(() => {
        const { opener, fallbackOpener } = request;
        document.body.appendChild(host);
        const frame = requestAnimationFrame(() => scrim.current?.classList.add('open'));
        const siblings = [...document.body.children].filter((item) => item !== host);
        const previous = siblings.map((item) => [item, item.inert]);
        previous.forEach(([item]) => { item.inert = true; });
        cancel.current?.focus();
        const onKeyDown = (event) => {
            event.stopPropagation();
            if (event.key === 'Escape') {
                event.preventDefault();
                settle(false);
            } else if (event.key === 'Tab') {
                const buttons = [...panel.current.querySelectorAll('button:not(:disabled)')];
                const first = buttons[0];
                const last = buttons[buttons.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault(); last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault(); first.focus();
                }
            }
        };
        window.addEventListener('keydown', onKeyDown, true);
        return () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('keydown', onKeyDown, true);
            previous.forEach(([item, inert]) => { item.inert = inert; });
            host.remove();
            const target = fallbackOpener?.isConnected ? fallbackOpener
                : opener?.isConnected ? opener
                    : document.querySelector('.avs-document-header button');
            // React termine le retrait du portail avant de restaurer le focus.
            queueMicrotask(() => {
                if (target?.isConnected) target.focus?.({ preventScroll: true });
            });
        };
    }, [host, settle]);
    // The V5 delete-modal (sections/delete-modal.twig): a click on the scrim
    // only bounces the card, Escape or Cancel close it.
    return createPortal(
        <modal-element ref={scrim}>
            <form
                className="flex flex-col gap-8 modal"
                ref={panel}
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="avs-confirm-title"
                aria-describedby="avs-confirm-message"
                onSubmit={(event) => { event.preventDefault(); settle(true); }}
            >
                <div className="flex flex-col gap-2">
                    <h2 className="text-xl" id="avs-confirm-title">{request.title}</h2>
                    <p className="text-content-dimmed" id="avs-confirm-message">{request.message}</p>
                </div>
                <div className="flex gap-2 items-center">
                    <button ref={cancel} type="button" className="grow button button-outline" onClick={() => settle(false)}>{cancelLabel}</button>
                    <button type="submit" className={`grow button${request.destructive ? ' button-failure' : ''}`}>{request.confirmLabel}</button>
                </div>
            </form>
        </modal-element>, host
    );
}
