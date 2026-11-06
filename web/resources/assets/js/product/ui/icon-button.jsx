import { cn } from '../lib';

/**
 * A square button with an icon and a tooltip that fades in below it
 * (docs/DESIGN.md, Interactions): transparent, fill-1 on hover.
 */
export function IconButton({ label, children, className, size = 'md', tooltip = 'bottom', ...props }) {
    return (
        <button
            type="button"
            aria-label={label}
            className={cn(
                'group/icon relative inline-flex shrink-0 items-center justify-center rounded-md text-label-2 transition-colors duration-300 hover:bg-fill-1 hover:text-label-1 active:bg-fill-1-hover disabled:pointer-events-none disabled:opacity-50 [&_svg]:shrink-0',
                size === 'sm' ? 'size-7 [&_svg]:size-4' : 'size-9 [&_svg]:size-[18px]',
                className,
            )}
            {...props}
        >
            {children}
            <span
                role="presentation"
                className={cn(
                    'pointer-events-none absolute left-1/2 z-50 -translate-x-1/2 whitespace-nowrap rounded-sm bg-label-1 px-2 py-1 text-xs text-surface opacity-0 transition-opacity duration-300 group-hover/icon:opacity-100',
                    tooltip === 'top' ? 'bottom-[calc(100%+8px)]' : 'top-[calc(100%+8px)]',
                )}
            >
                {label}
            </span>
        </button>
    );
}
