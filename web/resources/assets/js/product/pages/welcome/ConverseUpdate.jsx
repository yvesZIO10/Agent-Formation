import { useEffect, useRef, useState } from 'react';
import { Check } from 'lucide-react';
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
        <li className="grid grid-cols-[18px_minmax(0,1fr)] gap-3 text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">
            <Check className="mt-1 size-4 text-[#FA5D19]" aria-hidden />
            <span>{text}</span>
        </li>
    );

    return (
        <section className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]" data-testid="landing-update">
            <div className="mx-auto grid max-w-6xl items-center gap-10 border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-24 lg:grid-cols-2 lg:gap-12 dark:border-white/[0.08]">
                <div className="flex flex-col gap-5">
                    <BracketBadge>{__('Always up to date')}</BracketBadge>
                    <h2 className="text-3xl font-semibold leading-[1.08] tracking-[-0.035em] text-[#111111] sm:text-5xl dark:text-[#F5F5F4]">
                        {__('Your software changes.')}{' '}
                        <span className="text-[#FA5D19]">{__('Only the chapters it touched are filmed again.')}</span>
                    </h2>
                    <p className="max-w-xl text-sm leading-7 text-[#66645E] sm:text-base dark:text-[#A1A1AA]">
                        {__('At each new version, the agent replays your scenarios, finds the chapters whose screen changed and films only those again. Your teams keep the previous video until you validate.')}
                    </p>
                    <ul className="grid gap-2">
                        {tick(__('No tutorial left wrong after an update.'))}
                        {tick(__('Nothing is published without you: every chapter filmed again waits for your review.'))}
                    </ul>
                </div>

                <div ref={stage} aria-hidden="true" className={cn('landing-dots select-none rounded-xl border border-[#E5E4DF] bg-[#F8F7F4] p-4 sm:p-8 dark:border-white/[0.08] dark:bg-[#0B0B0C]', !seen && 'mini-paused')}>
                    <div className="relative mx-auto max-w-md border border-[#E5E4DF] bg-white p-5 sm:p-6 dark:border-white/[0.1] dark:bg-[#121214]">
                        <CornerBrackets />
                        <div className="mb-4 flex items-center justify-between gap-3 font-mono text-[10px] uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">
                            <Bar w="38%" />
                            <span>v12.1 <span className="text-[#FA5D19]">→ v12.2</span></span>
                        </div>
                        <div className="relative grid gap-2">
                            {chapters.map(([time, w, changed], i) => (
                                <div key={time} className={cn('relative flex h-10 items-center gap-3 overflow-hidden rounded-md border px-3', paper)}>
                                    {changed && <span className="mini-late absolute inset-0 border-l-2 border-[#FA5D19] bg-[#FA5D19]/10" style={{ animationDelay: `${0.5 + i * 0.75}s` }} />}
                                    <span className="relative w-8 font-mono text-[10px] text-[#66645E] dark:text-[#A1A1AA]">{time}</span>
                                    <span className="relative flex-1"><Bar w={w} /></span>
                                    <span
                                        className={cn('mini-late relative font-mono text-[10px] uppercase tracking-[0.06em]', changed ? 'font-medium text-[#FA5D19]' : 'text-[#66645E] dark:text-[#A1A1AA]')}
                                        style={{ animationDelay: `${0.5 + i * 0.75}s` }}
                                    >
                                        {changed ? __('Filmed again') : __('Identical')}
                                    </span>
                                </div>
                            ))}
                            <span className="mini-scan pointer-events-none absolute inset-x-0 h-px bg-[#FA5D19] shadow-[0_0_12px_2px_rgba(250,93,25,0.55)]" />
                        </div>
                        <div className="mini-late mt-4 border-t border-[#E5E4DF] pt-3 font-mono text-[10px] uppercase tracking-[0.08em] text-[#111111] dark:border-white/[0.1] dark:text-white/90" style={{ animationDelay: '4.4s' }}>
                            <span className="mr-2 inline-block size-1.5 bg-[#FA5D19]" />{__('2 chapters out of 5 filmed again')}
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
