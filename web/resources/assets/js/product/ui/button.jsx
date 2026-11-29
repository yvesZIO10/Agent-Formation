import { forwardRef } from 'react';
import { Slot } from '@radix-ui/react-slot';
import { cva } from 'class-variance-authority';
import { LoaderCircle } from 'lucide-react';
import { cn } from '../lib';
import { Tooltip } from './tooltip';

export const buttonVariants = cva(
    'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium transition-[color,background-color,box-shadow,transform] duration-150 disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-4 [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                default: 'bg-primary text-primary-foreground shadow-[0_1px_2px_rgb(0_0_0/0.12)] ring-1 ring-inset ring-white/15 dark:ring-black/15 hover:bg-primary/90 active:bg-primary/85 active:translate-y-px',
                destructive: 'bg-destructive text-white shadow-[0_1px_2px_rgb(0_0_0/0.12)] ring-1 ring-inset ring-white/15 hover:bg-destructive/90 active:translate-y-px',
                outline: 'border border-separator bg-surface shadow-[0_1px_1px_rgb(0_0_0/0.03)] hover:bg-surface-hover active:bg-fill-2',
                secondary: 'bg-fill-2 text-label-1 hover:bg-fill-2-hover',
                ghost: 'text-label-2 hover:bg-fill-1 hover:text-label-1 active:bg-fill-1-hover',
                link: 'text-primary underline-offset-4 hover:underline',
            },
            size: {
                default: 'h-9 px-4',
                sm: 'h-8 px-3',
                icon: 'size-9',
            },
        },
        defaultVariants: { variant: 'default', size: 'default' },
    },
);

export const Button = forwardRef(function Button(
    { className, variant, size, asChild, busy, children, disabled, ...props },
    ref,
) {
    const Component = asChild ? Slot : 'button';
    // An icon alone says what it does in a tooltip, everywhere in the app.
    const tooltip = size === 'icon' && !asChild ? props['aria-label'] : null;
    return (
        <Tooltip label={tooltip}>
            <Component
                ref={ref}
                className={cn(buttonVariants({ variant, size }), className)}
                disabled={busy || disabled}
                {...props}
            >
                {asChild ? children : <>{busy && <LoaderCircle className="animate-spin" />}{children}</>}
            </Component>
        </Tooltip>
    );
});
