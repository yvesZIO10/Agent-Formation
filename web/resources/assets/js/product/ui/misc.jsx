import * as ProgressPrimitive from '@radix-ui/react-progress';
import { cva } from 'class-variance-authority';
import { cn } from '../lib';

export const badge = cva('inline-flex max-w-full min-w-0 items-center gap-1 overflow-hidden rounded-sm px-2 py-0.5 text-xs font-medium whitespace-nowrap', {
    variants: {
        variant: {
            default: 'bg-fill-2 text-label-2',
            success: 'bg-success/15 text-success',
            warning: 'bg-warning/15 text-warning',
            destructive: 'bg-destructive/15 text-destructive',
            outline: 'border border-stroke text-label-2',
        },
    },
    defaultVariants: { variant: 'default' },
});

/**
 * An action or a link that is not a full button: a badge that clicks, never a link in bare text
 * (the founder, 14/11). For a Link, an a or a button.
 */
export const badgeLink = cn(badge({ variant: 'outline' }), 'shrink-0 bg-surface text-label-1 transition-colors duration-150 hover:bg-fill-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring');

export const Badge = ({ className, variant, ...props }) => (
    <span className={cn(badge({ variant }), className)} {...props} />
);

export const Card = ({ className, ...props }) => (
    <section className={cn('rounded-lg border border-stroke bg-surface text-label-1', className)} {...props} />
);

export const Skeleton = ({ className, ...props }) => (
    <div className={cn('animate-pulse rounded-md bg-muted', className)} {...props} />
);

export const Progress = ({ value, className, ...props }) => (
    <ProgressPrimitive.Root
        value={Math.min(value || 0, 100)}
        className={cn('h-1.5 w-full overflow-hidden rounded-full bg-muted', className)}
        {...props}
    >
        <ProgressPrimitive.Indicator
            className={cn('h-full w-full transition-transform', value >= 100 ? 'bg-destructive' : value >= 80 ? 'bg-warning' : 'bg-primary')}
            style={{ transform: `translateX(-${100 - Math.min(value || 0, 100)}%)` }}
        />
    </ProgressPrimitive.Root>
);

const alert = cva('flex gap-3 rounded-md border p-3 text-sm [&_svg]:mt-0.5 [&_svg]:size-4 [&_svg]:shrink-0', {
    variants: {
        variant: {
            default: 'border-border bg-card',
            destructive: 'border-destructive/40 bg-destructive/10 text-destructive',
            warning: 'border-warning/40 bg-warning/10',
            success: 'border-success/40 bg-success/10',
        },
    },
    defaultVariants: { variant: 'default' },
});

export const Alert = ({ className, variant, ...props }) => (
    <div role="alert" className={cn(alert({ variant }), className)} {...props} />
);
