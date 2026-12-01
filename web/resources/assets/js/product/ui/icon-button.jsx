import { forwardRef } from 'react';
import { cn } from '../lib';
import { Tooltip } from './tooltip';

/**
 * A square button with an icon and its tooltip (docs/DESIGN.md, Interactions):
 * transparent, fill-1 on hover.
 */
export const IconButton = forwardRef(function IconButton(
    { label, children, className, size = 'md', tooltip = 'bottom', shortcut, ...props },
    ref,
) {
    return (
        <Tooltip label={label} side={tooltip} shortcut={shortcut}>
            <button
                ref={ref}
                type="button"
                aria-label={label}
                className={cn(
                    'inline-flex shrink-0 items-center justify-center rounded-md text-label-2 transition-colors duration-300 hover:bg-fill-1 hover:text-label-1 active:bg-fill-1-hover disabled:pointer-events-none disabled:opacity-50 [&_svg]:shrink-0',
                    size === 'xs'
                        ? 'size-7 [&_svg]:size-3.5'
                        : size === 'sm'
                            ? 'size-8 [&_svg]:size-4'
                            : 'size-9 [&_svg]:size-[18px]',
                    className,
                )}
                {...props}
            >
                {children}
            </button>
        </Tooltip>
    );
});
