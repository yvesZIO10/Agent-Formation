import * as SelectPrimitive from '@radix-ui/react-select';
import { IconCheck, IconChevronDown } from '@tabler/icons-react';
import { cn } from '../lib';

export function Select({ options, className, placeholder, id, 'aria-label': label, ...props }) {
    return (
        <div className={cn('relative w-full min-w-0', className)}>
            <SelectPrimitive.Root {...props}>
                <SelectPrimitive.Trigger
                    id={id}
                    aria-label={label}
                    className="hit flex h-9 w-full items-center justify-between gap-2 whitespace-nowrap rounded-[var(--ds-radius-base)] border border-[var(--ds-border)] bg-[var(--ds-surface-2)] px-3 text-sm text-[var(--ds-text-primary)] transition-colors duration-[var(--ds-dur-hover)] hover:border-[var(--ds-border-strong)] focus:outline-none focus-visible:border-[var(--ds-border-strong)] disabled:cursor-not-allowed disabled:opacity-50 data-[placeholder]:text-[var(--ds-text-muted)]"
                >
                    <span className="min-w-0 flex-1 truncate text-left"><SelectPrimitive.Value placeholder={placeholder} /></span>
                    <SelectPrimitive.Icon className="shrink-0 text-[var(--ds-text-secondary)]">
                        <IconChevronDown size={15} stroke={1.5} aria-hidden="true" />
                    </SelectPrimitive.Icon>
                </SelectPrimitive.Trigger>
                <SelectPrimitive.Portal>
                    <SelectPrimitive.Content
                        position="popper"
                        sideOffset={6}
                        avoidCollisions
                        collisionPadding={12}
                        className="motion-menu z-50 max-h-[min(18rem,var(--radix-select-content-available-height))] min-w-(--radix-select-trigger-width) origin-(--radix-select-content-transform-origin) overflow-hidden rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]"
                    >
                        <SelectPrimitive.Viewport className="chat-scroll max-h-[min(17.5rem,calc(var(--radix-select-content-available-height)-12px))] overflow-y-auto overscroll-contain">
                            {options.map((option) => (
                                <SelectPrimitive.Item
                                    key={option.value}
                                    value={option.value}
                                    className="relative flex h-[34px] cursor-pointer select-none items-center rounded-[var(--ds-radius-base)] pl-8 pr-3 text-[14px] outline-none transition-colors duration-100 data-[highlighted]:bg-[var(--ds-fill-ghost-selected)]"
                                >
                                    <SelectPrimitive.ItemIndicator className="absolute left-2.5 text-[var(--ds-text-primary)]">
                                        <IconCheck size={15} stroke={1.5} aria-hidden="true" />
                                    </SelectPrimitive.ItemIndicator>
                                    <SelectPrimitive.ItemText>{option.label}</SelectPrimitive.ItemText>
                                </SelectPrimitive.Item>
                            ))}
                        </SelectPrimitive.Viewport>
                    </SelectPrimitive.Content>
                </SelectPrimitive.Portal>
            </SelectPrimitive.Root>
        </div>
    );
}
