import * as PopoverPrimitive from '@radix-ui/react-popover';
import { cn } from '../lib';

/** A bubble anchored to what opens it: a calendar, a colour. The look of the menus, 8 px from the edge of the screen. */
export const Popover = PopoverPrimitive.Root;
export const PopoverTrigger = PopoverPrimitive.Trigger;

export const PopoverContent = ({ className, align = 'start', ...props }) => (
    <PopoverPrimitive.Portal>
        <PopoverPrimitive.Content
            align={align}
            sideOffset={4}
            collisionPadding={8}
            className={cn('motion-menu z-50 rounded-lg border border-stroke bg-surface p-3 text-label-1 shadow-float focus:outline-none', className)}
            {...props}
        />
    </PopoverPrimitive.Portal>
);
