import * as Menu from '@radix-ui/react-dropdown-menu';
import { IconChevronRight } from '@tabler/icons-react';
import { cn } from '../lib/ui.js';
import { layerElement } from './layer.js';

export {
    MenuPanel,
    MenuRowItem,
    MenuDivider,
    MenuFooter,
    AdaptiveContextMenu,
    ClickOutsidePopover,
    createContextAnchor,
} from '../components/ui/Overlays';

export const DropdownMenu = Menu.Root;
export const DropdownMenuTrigger = Menu.Trigger;

/**
 * Unifié sur la grammaire Suite Design System :
 * MenuPanel (rayon 14 px, padding 6 px, shadowPopover, marge viewport >= 12 px, bascule auto).
 */
export const DropdownMenuContent = ({ className, avoidCollisions = true, collisionPadding = 12, ...props }) => (
    <Menu.Portal container={layerElement()}>
        <Menu.Content
            sideOffset={6}
            avoidCollisions={avoidCollisions}
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-dropdown-menu-content-available-height)] min-w-[196px] origin-(--radix-dropdown-menu-content-transform-origin) overflow-y-auto overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]',
                className,
            )}
            {...props}
        />
    </Menu.Portal>
);

export const DropdownMenuSub = Menu.Sub;

export const DropdownMenuSubTrigger = ({ className, children, hint, ...props }) => (
    <Menu.SubTrigger
        className={cn(
            'flex h-[34px] cursor-pointer select-none items-center gap-2.5 rounded-[var(--ds-radius-base)] px-2.5 text-[14px] font-normal text-[var(--ds-text-primary)] outline-none transition-colors duration-100 data-[highlighted]:bg-[var(--ds-fill-ghost-selected)] data-[state=open]:bg-[var(--ds-fill-ghost-selected)] [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-[var(--ds-text-secondary)]',
            className,
        )}
        {...props}
    >
        {children}
        <span className="ml-auto flex items-center gap-1 text-xs text-[var(--ds-text-secondary)]">
            {hint}
            <IconChevronRight size={14} stroke={1.5} aria-hidden="true" />
        </span>
    </Menu.SubTrigger>
);

export const DropdownMenuSubContent = ({ className, avoidCollisions = true, collisionPadding = 12, ...props }) => (
    <Menu.Portal container={layerElement()}>
        <Menu.SubContent
            sideOffset={6}
            avoidCollisions={avoidCollisions}
            collisionPadding={collisionPadding}
            className={cn(
                'motion-menu chat-scroll z-50 max-h-[var(--radix-dropdown-menu-content-available-height)] min-w-[196px] origin-(--radix-dropdown-menu-content-transform-origin) overflow-y-auto overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]',
                className,
            )}
            {...props}
        />
    </Menu.Portal>
);

export const DropdownMenuItem = ({ className, destructive, ...props }) => (
    <Menu.Item
        className={cn(
            'flex h-[34px] cursor-pointer select-none items-center gap-2.5 rounded-[var(--ds-radius-base)] px-2.5 text-[14px] font-normal text-[var(--ds-text-primary)] outline-none transition-colors duration-100 data-[highlighted]:bg-[var(--ds-fill-ghost-selected)] [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-[var(--ds-text-secondary)]',
            destructive && 'text-[var(--ds-danger)] data-[highlighted]:bg-[var(--ds-danger)] data-[highlighted]:text-[var(--ds-on-brand)] [&_svg]:text-[var(--ds-danger)] data-[highlighted]:[&_svg]:text-[var(--ds-on-brand)]',
            className,
        )}
        {...props}
    />
);

export const DropdownMenuLabel = ({ className, ...props }) => (
    <Menu.Label className={cn('px-2.5 py-1 text-xs font-medium text-[var(--ds-text-muted)]', className)} {...props} />
);

export const DropdownMenuSeparator = () => (
    <Menu.Separator className="mx-2.5 my-1 h-px bg-[var(--ds-border-divider)]" />
);
