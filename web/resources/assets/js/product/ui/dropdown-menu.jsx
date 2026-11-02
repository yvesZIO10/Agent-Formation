import * as Menu from '@radix-ui/react-dropdown-menu';
import { cn } from '../lib';

export const DropdownMenu = Menu.Root;
export const DropdownMenuTrigger = Menu.Trigger;

export const DropdownMenuContent = ({ className, ...props }) => (
    <Menu.Portal>
        <Menu.Content
            sideOffset={4}
            className={cn('z-50 min-w-48 rounded-md border border-border bg-popover p-1 text-popover-foreground shadow-md', className)}
            {...props}
        />
    </Menu.Portal>
);

export const DropdownMenuItem = ({ className, destructive, ...props }) => (
    <Menu.Item
        className={cn('flex cursor-pointer select-none items-center gap-2 rounded-sm px-2 py-2 text-sm outline-none data-[highlighted]:bg-accent [&_svg]:size-4', destructive && 'text-destructive', className)}
        {...props}
    />
);

export const DropdownMenuLabel = ({ className, ...props }) => (
    <Menu.Label className={cn('px-2 py-1.5 text-xs text-muted-foreground', className)} {...props} />
);

export const DropdownMenuSeparator = () => <Menu.Separator className="my-1 h-px bg-border" />;
