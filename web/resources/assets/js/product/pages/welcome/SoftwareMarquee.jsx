import { useEffect, useRef } from 'react';
import { __ } from '../../../base/translate';

const kinds = () => [
    [__('ERP'), __('CRM'), __('Payroll'), __('Accounting'), __('Sales management'), __('Point of sale')],
    [__('Spreadsheet'), __('Word processor'), __('HR software'), __('Web business apps'), __('In-house software'), __('Older desktop software')],
];

/**
 * Section 2 — The kinds of software the agent works in, on two rows that drift with the scroll in opposite
 * directions. Kinds, not brands: the agent opens any installed software.
 */
export function SoftwareMarquee() {
    const band = useRef(null);

    useEffect(() => {
        const el = band.current;
        if (!el || (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false)) {
            return undefined;
        }
        let frame = 0;
        const place = () => {
            frame = 0;
            const box = el.getBoundingClientRect();
            // From 0 when the band enters at the bottom of the window to 1 when it leaves at the top.
            const progress = Math.max(0, Math.min(1, (window.innerHeight - box.top) / (window.innerHeight + box.height)));
            el.style.setProperty('--drift', `${Math.round(progress * 220)}px`);
        };
        const onScroll = () => {
            frame = frame || window.requestAnimationFrame(place);
        };
        place();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll, { passive: true });
        return () => {
            window.removeEventListener('scroll', onScroll);
            window.removeEventListener('resize', onScroll);
            window.cancelAnimationFrame(frame);
        };
    }, []);

    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" data-testid="landing-software">
            <div ref={band} className="mx-auto flex max-w-6xl flex-col gap-5 overflow-hidden border-x border-[var(--ds-border-divider)] py-10 dark:border-white/[0.08]">
                <p className="px-4 text-center font-mono text-[11px] uppercase tracking-[0.1em] text-[var(--ds-text-secondary)] sm:px-8 dark:text-[var(--ds-text-secondary)]">
                    {__('Works in the software your teams already use, on the desktop and on the web')}
                </p>
                {kinds().map((row, i) => (
                    <ul
                        key={row[0]}
                        className="landing-marquee-row flex w-max gap-3 px-4"
                        style={{ '--shift': i === 0 ? 'calc(var(--drift, 0px) * -1)' : 'calc(var(--drift, 0px) - 220px)' }}
                    >
                        {[...row, ...row].map((kind, n) => (
                            <li
                                key={`${kind}-${n}`}
                                aria-hidden={n >= row.length}
                                className="inline-flex items-center gap-2.5 whitespace-nowrap border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2.5 text-sm font-medium text-[var(--ds-text-primary)] dark:border-white/[0.1] dark:bg-[var(--ds-surface-1)] dark:text-[var(--ds-text-primary)]"
                            >
                                <span className="size-1.5 bg-[var(--ds-brand)]" aria-hidden="true" />
                                {kind}
                            </li>
                        ))}
                    </ul>
                ))}
            </div>
        </section>
    );
}
