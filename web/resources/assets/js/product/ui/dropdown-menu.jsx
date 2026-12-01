import * as Menu from '@radix-ui/react-dropdown-menu';
import { ChevronRight } from 'lucide-react';
import { cn } from '../lib';

export const DropdownMenu = Menu.Root;
export const DropdownMenuTrigger = Menu.Trigger;

export const DropdownMenuContent = ({ className, avoidCollisions = true, collisionPadding = 8, ...props }) => (
    <Menu.Portal>
        <Menu.Content
            sideOffset={6}
            avoidCollisions={avoidCollisions}
            // Never against the edge of the screen: 8 px of air, auto-flips below <-> above and clamps height.
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-dropdown-menu-content-available-height)] min-w-48 origin-(--radix-dropdown-menu-content-transform-origin) overflow-y-auto overscroll-contain rounded-xl border border-stroke/90 bg-surface p-1.5 text-label-1 shadow-float',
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
        className={cn('flex h-8 cursor-pointer select-none items-center gap-2.5 rounded-lg px-2.5 text-[13.5px] font-normal text-label-1 outline-none data-[highlighted]:bg-fill-1 data-[state=open]:bg-fill-1 [&_svg]:size-4 [&_svg]:text-label-2', className)}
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
                'motion-menu chat-scroll z-50 max-h-[var(--radix-dropdown-menu-content-available-height)] min-w-44 origin-(--radix-dropdown-menu-content-transform-origin) overflow-y-auto overscroll-contain rounded-xl border border-stroke/90 bg-surface p-1.5 text-label-1 shadow-float',
                className,
            )}
            {...props}
        />
    </Menu.Portal>
);

export const DropdownMenuItem = ({ className, destructive, ...props }) => (
    <Menu.Item
        className={cn('flex h-8 cursor-pointer select-none items-center gap-2.5 rounded-lg px-2.5 text-[13.5px] font-normal text-label-1 outline-none data-[highlighted]:bg-fill-1 [&_svg]:size-4 [&_svg]:text-label-2', destructive && 'text-destructive [&_svg]:text-destructive', className)}
        {...props}
    />
);

export const DropdownMenuLabel = ({ className, ...props }) => (
    <Menu.Label className={cn('px-2.5 py-1 text-xs font-medium text-label-3', className)} {...props} />
);

export const DropdownMenuSeparator = () => <Menu.Separator className="my-1 h-px bg-hairline" />;
