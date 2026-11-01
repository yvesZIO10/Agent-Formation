import * as ProgressPrimitive from '@radix-ui/react-progress';
import { cva } from 'class-variance-authority';
import { cn } from '../lib';

const badge = cva('inline-flex items-center gap-1 rounded-sm px-2 py-0.5 text-xs font-medium whitespace-nowrap', {
    variants: {
        variant: {
            default: 'bg-secondary text-secondary-foreground',
            success: 'bg-success/15 text-success',
            warning: 'bg-warning/15 text-warning',
            destructive: 'bg-destructive/15 text-destructive',
            outline: 'border border-border text-muted-foreground',
        },
    },
    defaultVariants: { variant: 'default' },
});

export const Badge = ({ className, variant, ...props }) => (
    <span className={cn(badge({ variant }), className)} {...props} />
);

export const Card = ({ className, ...props }) => (
    <section className={cn('rounded-lg border border-border bg-card text-card-foreground', className)} {...props} />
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
