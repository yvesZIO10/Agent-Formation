import { useState } from 'react';
import * as ProgressPrimitive from '@radix-ui/react-progress';
import { IconChevronRight } from '@tabler/icons-react';
import { cva } from 'class-variance-authority';
import { cn } from '../lib';
export { Card } from '../components/ui/Surfaces';

export const badge = cva(
    'inline-flex max-w-full min-w-0 items-center gap-1 overflow-hidden rounded-[var(--ds-radius-xs)] px-2 py-0.5 text-xs font-medium leading-4 whitespace-nowrap',
    {
        variants: {
            variant: {
                default: 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)]',
                success: 'bg-[var(--ds-green-bg)] text-[var(--ds-green)]',
                warning: 'bg-[var(--ds-yellow-bg)] text-[var(--ds-yellow)]',
                destructive: 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]',
                brand: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]',
                outline: 'border border-[var(--ds-border)] text-[var(--ds-text-secondary)]',
            },
        },
        defaultVariants: { variant: 'default' },
    },
);

export const badgeLink = cn(
    badge({ variant: 'outline' }),
    'hit shrink-0 bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)]',
);

export const Badge = ({ className, variant, ...props }) => (
    <span className={cn(badge({ variant }), className)} {...props} />
);

export const Skeleton = ({ className, ...props }) => (
    <div
        className={cn('animate-pulse rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)]', className)}
        {...props}
    />
);

export const Progress = ({ value, tone = 'quota', className, ...props }) => {
    const pct = Math.min(value || 0, 100);
    const barTone = tone === 'positive'
        ? (pct >= 100 ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-brand)]')
        : tone === 'warning'
            ? 'bg-[var(--ds-yellow)]'
            : (pct >= 100 ? 'bg-[var(--ds-danger)]' : pct >= 80 ? 'bg-[var(--ds-yellow)]' : 'bg-[var(--ds-brand)]');
    return (
        <ProgressPrimitive.Root
            value={pct}
            className={cn('h-1.5 w-full overflow-hidden rounded-full bg-[var(--ds-fill-secondary)]', className)}
            {...props}
        >
            <ProgressPrimitive.Indicator
                className={cn('h-full w-full transition-transform', barTone)}
                style={{ transform: `translateX(-${100 - pct}%)` }}
            />
        </ProgressPrimitive.Root>
    );
};

const alert = cva(
    'flex gap-3 rounded-[var(--ds-radius-card)] p-3 text-sm [&_svg]:mt-0.5 [&_svg]:size-4 [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                default: 'bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]',
                destructive: 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]',
                warning: 'bg-[var(--ds-yellow-bg)] text-[var(--ds-yellow)]',
                success: 'bg-[var(--ds-green-bg)] text-[var(--ds-green)]',
            },
        },
        defaultVariants: { variant: 'default' },
    },
);

export const Alert = ({ className, variant, ...props }) => (
    <div role="alert" className={cn(alert({ variant }), className)} {...props} />
);

/** A line that opens on its detail. */
export function Disclosure({ label, className, children }) {
    const [open, setOpen] = useState(false);
    return (
        <div className={className}>
            <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className="inline-flex min-h-8 items-center gap-1 text-left text-[var(--ds-text-secondary)] transition-colors hover:text-[var(--ds-text-primary)]">
                <IconChevronRight size={14} stroke={1.5} aria-hidden="true" className={cn('shrink-0 transition-transform duration-150', open && 'rotate-90')} />
                {label}
            </button>
            {open && <div className="pb-1 pl-[18px]">{children}</div>}
        </div>
    );
}
