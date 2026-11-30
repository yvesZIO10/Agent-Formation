import { Link } from 'react-router-dom';
import { cn } from '../../lib';

/**
 * Exact 4-corner architectural bracket motif from Converse, adapted to Firecrawl/Hyper
 * light/dark architectural contrast with crisp #FA5D19 flame-orange accent support.
 */
export function CornerBrackets({ dark = false, accent = false }) {
    const color = accent
        ? 'border-[#FA5D19]'
        : dark
            ? 'border-white/75'
            : 'border-[#111111]/70 dark:border-white/70';

    return (
        <>
            <span aria-hidden="true" className={cn('pointer-events-none absolute left-0 top-0 size-2 border-l border-t', color)} />
            <span aria-hidden="true" className={cn('pointer-events-none absolute right-0 top-0 size-2 border-r border-t', color)} />
            <span aria-hidden="true" className={cn('pointer-events-none absolute bottom-0 left-0 size-2 border-b border-l', color)} />
            <span aria-hidden="true" className={cn('pointer-events-none absolute bottom-0 right-0 size-2 border-b border-r', color)} />
        </>
    );
}

/** Bracketed section eyebrow badge from Converse + Firecrawl/Hyper orange square punctuation. */
export function BracketBadge({ children, dark = false, className }) {
    return (
        <div
            className={cn(
                'relative inline-flex w-fit max-w-full items-center gap-2 border px-2.5 py-1.5 font-mono text-[10px] font-medium uppercase tracking-[0.06em] sm:px-3.5 sm:text-[11px] sm:tracking-[0.12em]',
                dark
                    ? 'border-white/15 bg-white/[0.04] text-white/85'
                    : 'border-[#E5E4DF] bg-white text-[#111111] dark:border-white/15 dark:bg-white/[0.04] dark:text-white/90',
                className,
            )}
        >
            <CornerBrackets dark={dark} accent />
            <span className="size-1.5 shrink-0 bg-[#FA5D19]" aria-hidden="true" />
            <span>{children}</span>
        </div>
    );
}

/** Bracketed icon well from Converse FeatureCard. */
export function BracketIcon({ children, dark = false }) {
    return (
        <div
            className={cn(
                'relative flex size-11 items-center justify-center border',
                dark
                    ? 'border-white/15 bg-white/[0.05] text-[#FA5D19]'
                    : 'border-[#E5E4DF] bg-[#F8F7F4] text-[#FA5D19] dark:border-white/15 dark:bg-white/[0.05]',
            )}
        >
            <CornerBrackets dark={dark} />
            {children}
        </div>
    );
}

/** Bracketed architectural action button/link from Converse GradientButton. */
export function BracketAction({ children, to, href, onClick, dark = false, className }) {
    const cls = cn(
        'group relative inline-flex items-center gap-2 border px-4 py-2.5 font-mono text-xs font-medium uppercase tracking-[0.08em] transition-colors duration-150',
        dark
            ? 'border-white/20 bg-white/[0.06] text-white hover:border-[#FA5D19] hover:bg-[#FA5D19] hover:text-white'
            : 'border-[#111111]/15 bg-[#F8F7F4] text-[#111111] hover:border-[#111111] hover:bg-[#111111] hover:text-white dark:border-white/20 dark:bg-white/[0.06] dark:text-white dark:hover:border-[#FA5D19] dark:hover:bg-[#FA5D19]',
        className,
    );

    const inner = (
        <>
            <CornerBrackets dark={dark} accent />
            <span className="relative z-10 inline-flex items-center gap-2">{children}</span>
        </>
    );

    if (to) {
        return <Link to={to} className={cls}>{inner}</Link>;
    }
    if (href) {
        return <a href={href} className={cls}>{inner}</a>;
    }
    return <button type="button" onClick={onClick} className={cls}>{inner}</button>;
}

/** 45-degree diagonal architectural hatch separator from gethyper.ai. */
export function HatchDivider() {
    return (
        <div className="border-y border-[#E5E4DF] bg-[#F8F7F4] dark:border-white/[0.08] dark:bg-[#0A0A0B]" aria-hidden="true">
            <div className="landing-hatch mx-auto h-7 max-w-6xl border-x border-[#E5E4DF] dark:border-white/[0.08]" />
        </div>
    );
}
