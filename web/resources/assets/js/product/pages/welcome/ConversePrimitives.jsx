import { Link } from 'react-router-dom';
import { IconArrowRight as ArrowRight } from '@tabler/icons-react';
import { cn } from '../../lib';

/** Kept as a no-op export for any legacy callers while aligning with Claude Pure White surfaces. */
export function CornerBrackets() {
    return null;
}

/**
 * Architectural dotted-stage card tokens extracted from ConverseSteps ("You describe. The agent films, edits and writes.").
 * Replaces drop shadows on public showcase cards with a tactile dotted mat frame (`landing-dots` on `bg-[var(--ds-surface-0)]`)
 * surrounding a crisp, flat inner `bg-[var(--ds-surface-1)]` sheet with a 1px hairline border.
 */
export const DOTTED_CARD_STAGE = 'landing-dots rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] dark:border-white/[0.08] dark:bg-black/20';
export const DOTTED_CARD_INNER = 'relative rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] dark:border-white/[0.1] dark:bg-[var(--ds-surface-1)]';

const DOTTED_FRAME_PADDING = {
    sm: 'p-2 sm:p-3',
    md: 'p-3 sm:p-4',
    lg: 'p-4 sm:p-8',
};

export function DottedFrameCard({
    as: Tag = 'div',
    padding = 'md',
    className,
    innerClassName,
    children,
    ...props
}) {
    return (
        <Tag className={cn(DOTTED_CARD_STAGE, DOTTED_FRAME_PADDING[padding] || DOTTED_FRAME_PADDING.md, className)} {...props}>
            <div className={cn(DOTTED_CARD_INNER, innerClassName)}>
                {children}
            </div>
        </Tag>
    );
}

/** Clean Claude-style editorial section eyebrow pill. */
export function BracketBadge({ children, className }) {
    return (
        <div
            className={cn(
                'inline-flex w-fit max-w-full items-center gap-2 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/80 px-3 py-1 text-xs font-medium text-[var(--ds-text-secondary)]',
                className,
            )}
        >
            <span className="size-1.5 shrink-0 rounded-full bg-[var(--ds-brand)]" aria-hidden="true" />
            <span>{children}</span>
        </div>
    );
}

/** Crisp rounded icon container matching Claude Pure White cards. */
export function BracketIcon({ children }) {
    return (
        <div className="flex size-11 items-center justify-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/80 text-[var(--ds-brand)]">
            {children}
        </div>
    );
}

/** Clean Claude-style secondary action button/link. */
export function BracketAction({ children, to, href, onClick, className }) {
    const cls = cn(
        'group inline-flex h-10 items-center gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 text-sm font-medium text-[var(--ds-text-primary)] shadow-[0_1px_2px_rgba(17,17,19,0.04)] transition-colors duration-150 hover:border-[var(--ds-border)] hover:bg-[var(--ds-surface-2)]',
        className,
    );

    if (to) {
        return <Link to={to} className={cls}>{children}</Link>;
    }
    if (href) {
        return <a href={href} className={cls}>{children}</a>;
    }
    return <button type="button" onClick={onClick} className={cls}>{children}</button>;
}

/** Clean 1px hairline section separator (no Firecrawl diagonal hatch). */
export function HatchDivider() {
    return <div className="border-t border-[var(--ds-border-divider)]" aria-hidden="true" />;
}

/** The page's single call to action ({ label, href, spa }, see landingCta in welcome.jsx), the same on every section. */
export function CtaButton({ cta, small = false, className }) {
    const cls = cn(
        'inline-flex max-w-full items-center justify-center gap-2 rounded-xl bg-[var(--ds-brand)] text-center font-medium leading-snug text-white transition-colors hover:bg-[var(--ds-brand-emphasized)]',
        small ? 'min-h-9 px-4 py-2 text-[13px]' : 'min-h-11 px-5 py-2.5 text-sm sm:px-6',
        className,
    );
    const body = <><span>{cta.label}</span><ArrowRight className="size-4 shrink-0" aria-hidden /></>;
    return cta.spa ? <Link to={cta.href} className={cls}>{body}</Link> : <a href={cta.href} data-demo-trigger={cta.demo} className={cls}>{body}</a>;
}
