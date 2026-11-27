import * as SelectPrimitive from '@radix-ui/react-select';
import { Check, ChevronDown } from 'lucide-react';
import { cn } from '../lib';

/**
 * options: [{ value, label }]. Inside a form, Radix adds a hidden native
 * select placed in absolute: the box around it keeps it there, or it lands
 * at the foot of the page and makes the whole window scroll (essai du 12/11).
 * `className` sizes the box; the trigger fills it.
 */
export function Select({ options, className, placeholder, id, 'aria-label': label, ...props }) {
    return (
        <div className={cn('relative w-full min-w-0', className)}>
            <SelectPrimitive.Root {...props}>
                <SelectPrimitive.Trigger
                    id={id}
                    aria-label={label}
                    className="flex h-9 w-full items-center justify-between gap-2 whitespace-nowrap rounded-md border border-separator bg-surface px-3 text-sm transition-colors hover:border-fill-4 focus:outline-none focus-visible:border-label-3 disabled:cursor-not-allowed disabled:opacity-60 data-[placeholder]:text-muted-foreground"
                >
                    {/* One line, read from the left: a long choice is cut, never wrapped and centred. */}
                    <span className="min-w-0 flex-1 truncate text-left"><SelectPrimitive.Value placeholder={placeholder} /></span>
                    <SelectPrimitive.Icon className="shrink-0"><ChevronDown className="size-4 opacity-60" /></SelectPrimitive.Icon>
                </SelectPrimitive.Trigger>
                <SelectPrimitive.Portal>
                    <SelectPrimitive.Content
                        position="popper"
                        sideOffset={4}
                        avoidCollisions
                        collisionPadding={8}
                        className="motion-menu z-50 max-h-[min(18rem,var(--radix-select-content-available-height))] min-w-(--radix-select-trigger-width) origin-(--radix-select-content-transform-origin) overflow-hidden rounded-lg border border-stroke bg-surface p-1 text-label-1 shadow-float"
                    >
                        <SelectPrimitive.Viewport className="chat-scroll max-h-[min(17.5rem,calc(var(--radix-select-content-available-height)-8px))] overflow-y-auto overscroll-contain rounded-md p-1">
                            {options.map((option) => (
                                <SelectPrimitive.Item
                                    key={option.value}
                                    value={option.value}
                                    className="relative flex cursor-pointer select-none items-center rounded-md h-9 pl-8 pr-3 text-sm outline-none data-[highlighted]:bg-fill-1"
                                >
                                    <SelectPrimitive.ItemIndicator className="absolute left-2">
                                        <Check className="size-4" />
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
