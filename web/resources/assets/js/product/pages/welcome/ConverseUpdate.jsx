import { useEffect, useRef, useState } from 'react';
import { IconCheck as Check } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge, CornerBrackets } from './ConversePrimitives';
import { Bar, paper } from './ProductionVignettes';

/** The five chapters of a tutorial; a new version of the software changed the third and the fifth. */
const chapters = [['0:00', '62%', false], ['0:18', '48%', false], ['0:41', '70%', true], ['1:12', '54%', false], ['1:36', '40%', true]];

/**
 * Section 6 — Update by chapter: a line scans the chapters of a tutorial against the new version of the software;
 * the ones whose screen changed are filmed again, the others stay.
 */
export function ConverseUpdate() {
    const stage = useRef(null);
    const [seen, setSeen] = useState(true);

    useEffect(() => {
        const io = new IntersectionObserver(([entry]) => setSeen(entry.isIntersecting), { threshold: 0.05 });
        io.observe(stage.current);
        return () => io.disconnect();
    }, []);

    const tick = (text) => (
        <li className="grid grid-cols-[18px_minmax(0,1fr)] gap-3 text-sm leading-6 text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]">
            <Check className="mt-1 size-4 text-[var(--ds-brand)]" aria-hidden />
            <span>{text}</span>
        </li>
    );

    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" data-testid="landing-update">
            <div className="mx-auto grid max-w-6xl items-center gap-10 px-4 py-16 sm:px-8 sm:py-24 lg:grid-cols-2 lg:gap-12">
                <div className="flex flex-col gap-5">
                    <BracketBadge>{__('Always up to date')}</BracketBadge>
                    <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl">
                        {__('Your software changes?')}{' '}
                        <span className="text-[var(--ds-brand)]">{__('Your tutorials follow, on their own.')}</span>
                    </h2>
                    <p className="max-w-xl text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base dark:text-[var(--ds-text-secondary)]">
                        {__('At each new version, the agent replays your scenarios, finds the chapters whose screen changed and films only those again. Your teams keep the previous video until you validate.')}
                    </p>
                    <ul className="grid gap-2">
                        {tick(__('No tutorial left wrong after an update.'))}
                        {tick(__('Nothing is published without you: every chapter filmed again waits for your review.'))}
                        {tick(__('Delta recertification: teams only retake the lessons that changed, with a 1-click audit dossier.'))}
                    </ul>
                </div>

                <div ref={stage} aria-hidden="true" className={cn('landing-dots select-none rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] p-4 sm:p-8 dark:border-white/[0.08] dark:bg-black/20', !seen && 'mini-paused')}>
                    <div className="relative mx-auto max-w-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-5 sm:p-6 dark:border-white/[0.1] dark:bg-[var(--ds-surface-1)]">
                        <CornerBrackets />
                        <div className="mb-4 flex items-center justify-between gap-3 font-mono text-[10px] uppercase tracking-[0.1em] text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]">
                            <Bar w="38%" />
                            <span>v12.1 <span className="text-[var(--ds-brand)]">→ v12.2</span></span>
                        </div>
                        <div className="relative grid gap-2">
                            {chapters.map(([time, w, changed], i) => (
                                <div key={time} className={cn('relative flex h-10 items-center gap-3 overflow-hidden rounded-md border px-3', paper)}>
                                    {changed && <span className="mini-late absolute inset-0 border-l-2 border-[var(--ds-brand)] bg-[var(--ds-brand)]/10" style={{ animationDelay: `${0.5 + i * 0.75}s` }} />}
                                    <span className="relative w-8 font-mono text-[10px] text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]">{time}</span>
                                    <span className="relative flex-1"><Bar w={w} /></span>
                                    <span
                                        className={cn('mini-late relative font-mono text-[10px] uppercase tracking-[0.06em]', changed ? 'font-medium text-[var(--ds-brand)]' : 'text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]')}
                                        style={{ animationDelay: `${0.5 + i * 0.75}s` }}
                                    >
                                        {changed ? __('Filmed again') : __('Identical')}
                                    </span>
                                </div>
                            ))}
                            <span className="mini-scan pointer-events-none absolute inset-x-0 h-px bg-[var(--ds-brand)] shadow-[0_0_12px_2px_rgba(250,93,25,0.55)]" />
                        </div>
                        <div className="mini-late mt-4 border-t border-[var(--ds-border-divider)] pt-3 font-mono text-[10px] uppercase tracking-[0.08em] text-[var(--ds-text-primary)] dark:border-white/[0.1] dark:text-white/90" style={{ animationDelay: '4.4s' }}>
                            <span className="mr-2 inline-block size-1.5 bg-[var(--ds-brand)]" />{__('2 chapters out of 5 filmed again')}
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
