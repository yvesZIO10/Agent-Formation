import * as PopoverPrimitive from '@radix-ui/react-popover';
import { cn } from '../lib/ui.js';

export const Popover = PopoverPrimitive.Root;
export const PopoverTrigger = PopoverPrimitive.Trigger;

export const PopoverContent = ({ className, align = 'start', avoidCollisions = true, collisionPadding = 12, ...props }) => (
    <PopoverPrimitive.Portal>
        <PopoverPrimitive.Content
            align={align}
            sideOffset={6}
            avoidCollisions={avoidCollisions}
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-popover-content-available-height)] origin-(--radix-popover-content-transform-origin) overflow-y-auto overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-3 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)] focus:outline-none',
                className,
            )}
            {...props}
        />
    </PopoverPrimitive.Portal>
);
