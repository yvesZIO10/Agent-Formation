import * as Menu from '@radix-ui/react-dropdown-menu';
import { ChevronRight } from 'lucide-react';
import { cn } from '../lib';

export const DropdownMenu = Menu.Root;
export const DropdownMenuTrigger = Menu.Trigger;

export const DropdownMenuContent = ({ className, avoidCollisions = true, collisionPadding = 8, ...props }) => (
    <Menu.Portal>
        <Menu.Content
            sideOffset={4}
            avoidCollisions={avoidCollisions}
            // Never against the edge of the screen: 8 px of air, auto-flips below <-> above and clamps height.
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-dropdown-menu-content-available-height)] min-w-48 origin-(--radix-dropdown-menu-content-transform-origin) overflow-y-auto overscroll-contain rounded-lg border border-stroke bg-surface p-1 text-label-1 shadow-float',
                className,
            )}
            {...props}
        />
    </Menu.Portal>
);

/** A row that opens a menu beside it, on hover, as in the reference design. */
export const DropdownMenuSub = Menu.Sub;

export const DropdownMenuSubTrigger = ({ className, children, hint, ...props }) => (
    <Menu.SubTrigger
        className={cn('flex cursor-pointer select-none items-center gap-2 rounded-md px-2 h-9 text-sm outline-none data-[highlighted]:bg-fill-1 data-[state=open]:bg-fill-1 [&_svg]:size-4', className)}
        {...props}
    >
        {children}
        <span className="ml-auto flex items-center gap-1 text-label-3">{hint}<ChevronRight /></span>
    </Menu.SubTrigger>
);

export const DropdownMenuSubContent = ({ className, avoidCollisions = true, collisionPadding = 8, ...props }) => (
    <Menu.Portal>
        <Menu.SubContent
            sideOffset={6}
            avoidCollisions={avoidCollisions}
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-dropdown-menu-content-available-height)] min-w-44 origin-(--radix-dropdown-menu-content-transform-origin) overflow-y-auto overscroll-contain rounded-lg border border-stroke bg-surface p-1 text-label-1 shadow-float',
                className,
            )}
            {...props}
        />
    </Menu.Portal>
);

export const DropdownMenuItem = ({ className, destructive, ...props }) => (
    <Menu.Item
        className={cn('flex cursor-pointer select-none items-center gap-2 rounded-md px-2 h-9 text-sm outline-none data-[highlighted]:bg-fill-1 [&_svg]:size-4', destructive && 'text-destructive', className)}
        {...props}
    />
);

export const DropdownMenuLabel = ({ className, ...props }) => (
    <Menu.Label className={cn('px-2 py-1.5 text-xs text-muted-foreground', className)} {...props} />
);

export const DropdownMenuSeparator = () => <Menu.Separator className="my-1 h-px bg-border" />;
