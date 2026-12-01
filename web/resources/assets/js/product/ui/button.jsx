import { forwardRef } from 'react';
import { Slot } from '@radix-ui/react-slot';
import { cva } from 'class-variance-authority';
import { LoaderCircle } from 'lucide-react';
import { cn } from '../lib';
import { Tooltip } from './tooltip';

export const buttonVariants = cva(
    'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-[13.5px] font-medium transition-[color,background-color,box-shadow,transform] duration-150 disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-4 [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                default: 'bg-label-1 text-surface shadow-[0_1px_1px_rgb(0_0_0/0.08)] hover:bg-label-1/90 active:bg-label-1/85',
                brand: 'bg-primary text-primary-foreground shadow-[0_1px_2px_rgb(0_0_0/0.12)] ring-1 ring-inset ring-white/15 dark:ring-black/15 hover:bg-primary/90 active:bg-primary/85',
                destructive: 'bg-destructive text-white shadow-[0_1px_2px_rgb(0_0_0/0.12)] ring-1 ring-inset ring-white/15 hover:bg-destructive/90',
                outline: 'border border-stroke bg-surface text-label-1 hover:bg-fill-1 active:bg-fill-2',
                secondary: 'bg-fill-2 text-label-1 hover:bg-fill-2-hover',
                ghost: 'text-label-2 hover:bg-fill-1 hover:text-label-1 active:bg-fill-1-hover',
                link: 'text-primary underline-offset-4 hover:underline',
            },
            size: {
                xs: 'h-7 px-2.5 text-xs [&_svg]:size-3.5',
                sm: 'h-8 px-3 text-[13px]',
                default: 'h-9 px-3.5',
                lg: 'h-10 px-5',
                icon: 'size-9',
                'icon-sm': 'size-8',
                'icon-xs': 'size-7 [&_svg]:size-3.5',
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
    const isIconSize = size === 'icon' || size === 'icon-sm' || size === 'icon-xs';
    const tooltip = isIconSize && !asChild ? props['aria-label'] : null;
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
