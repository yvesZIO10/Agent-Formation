import * as PopoverPrimitive from '@radix-ui/react-popover';
import { cn } from '../lib';

/** A bubble anchored to what opens it: a calendar, a colour. The look of the menus, 8 px from the edge of the screen. */
export const Popover = PopoverPrimitive.Root;
export const PopoverTrigger = PopoverPrimitive.Trigger;

export const PopoverContent = ({ className, align = 'start', avoidCollisions = true, collisionPadding = 8, ...props }) => (
    <PopoverPrimitive.Portal>
        <PopoverPrimitive.Content
            align={align}
            sideOffset={4}
            avoidCollisions={avoidCollisions}
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-popover-content-available-height)] origin-(--radix-popover-content-transform-origin) overflow-y-auto overscroll-contain rounded-lg border border-stroke bg-surface p-3 text-label-1 shadow-float focus:outline-none',
                className,
            )}
            {...props}
        />
    </PopoverPrimitive.Portal>
);
