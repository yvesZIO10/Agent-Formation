import { forwardRef } from 'react';
import { cn } from '../lib';

const VARIANT_CLASSES = {
    auto: 'chat-scroll',
    subtle: 'subtle-scroll',
    hidden: 'no-scrollbar',
};

const AXIS_CLASSES = {
    y: 'overflow-y-auto overflow-x-hidden',
    x: 'overflow-x-auto overflow-y-hidden',
    both: 'overflow-auto',
};

/**
 * Shared class builder for scrollable surfaces so every scroll container follows the
 * root scrollbar primitive (pill ends, border inset, and rounded-corner track clearance).
 */
export function scrollAreaClass({ variant = 'subtle', axis = 'y', contain = true, className } = {}) {
    return cn(
        'min-h-0',
        AXIS_CLASSES[axis] || AXIS_CLASSES.y,
        VARIANT_CLASSES[variant] || VARIANT_CLASSES.subtle,
        contain && 'overscroll-contain',
        className,
    );
}

/**
 * Reusable ScrollArea primitive for any scrollable pane, list, or popdown viewport.
 * Pass `inset` (px or CSS length) when nested inside a rounded outer shell that owns the border-radius.
 */
export const ScrollArea = forwardRef(({
    as: Component = 'div',
    variant = 'subtle',
    axis = 'y',
    contain = true,
    inset = null,
    style,
    className,
    ...props
}, ref) => (
    <Component
        ref={ref}
        className={scrollAreaClass({ variant, axis, contain, className })}
        style={inset !== null ? { '--scroll-inset': typeof inset === 'number' ? `${inset}px` : inset, ...style } : style}
        {...props}
    />
));
ScrollArea.displayName = 'ScrollArea';
