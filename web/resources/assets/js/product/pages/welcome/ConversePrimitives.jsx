import { Link } from 'react-router-dom';
import { ArrowRight } from 'lucide-react';
import { cn } from '../../lib';

/** Kept as a no-op export for any legacy callers while aligning with Claude Pure White surfaces. */
export function CornerBrackets() {
    return null;
}

/** Clean Claude-style editorial section eyebrow pill. */
export function BracketBadge({ children, className }) {
    return (
        <div
            className={cn(
                'inline-flex w-fit max-w-full items-center gap-2 rounded-full border border-hairline bg-surface-2/80 px-3 py-1 text-xs font-medium text-label-2',
                className,
            )}
        >
            <span className="size-1.5 shrink-0 rounded-full bg-primary" aria-hidden="true" />
            <span>{children}</span>
        </div>
    );
}

/** Crisp rounded icon container matching Claude Pure White cards. */
export function BracketIcon({ children }) {
    return (
        <div className="flex size-11 items-center justify-center rounded-xl border border-hairline bg-surface-2/80 text-primary">
            {children}
        </div>
    );
}

/** Clean Claude-style secondary action button/link. */
export function BracketAction({ children, to, href, onClick, className }) {
    const cls = cn(
        'group inline-flex h-10 items-center gap-2 rounded-xl border border-hairline bg-surface px-4 text-sm font-medium text-label-1 shadow-[0_1px_2px_rgba(17,17,19,0.04)] transition-colors duration-150 hover:border-stroke hover:bg-surface-2',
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
    return <div className="border-t border-hairline" aria-hidden="true" />;
}

/** The page's single call to action ({ label, href, spa }, see landingCta in welcome.jsx), the same on every section. */
export function CtaButton({ cta, small = false, className }) {
    const cls = cn(
        'inline-flex items-center gap-2 rounded-xl bg-[#FA5D19] font-medium text-white transition-colors hover:bg-[#E54E0D]',
        small ? 'h-9 px-4 text-[13px]' : 'h-11 px-6 text-sm',
        className,
    );
    const body = <><span>{cta.label}</span><ArrowRight className="size-4" aria-hidden /></>;
    return cta.spa ? <Link to={cta.href} className={cls}>{body}</Link> : <a href={cta.href} data-demo-trigger={cta.demo} className={cls}>{body}</a>;
}
