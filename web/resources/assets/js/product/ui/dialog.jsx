import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';

export const Dialog = DialogPrimitive.Root;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogClose = DialogPrimitive.Close;

const Overlay = () => <DialogPrimitive.Overlay className="motion-fade fixed inset-0 z-40 bg-black/40" />;

function Close({ flush = false, className }) {
    return (
        <DialogPrimitive.Close
            className={cn(
                'absolute rounded-md p-1 opacity-70 transition-colors hover:bg-fill-1 hover:opacity-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                flush ? 'right-4 top-5' : 'right-3 top-0',
                className,
            )}
        >
            <X className="size-4" />
            <span className="sr-only">{__('Close')}</span>
        </DialogPrimitive.Close>
    );
}

export function DialogContent({ className, headerClassName, closeClassName, flush = false, title, description, children }) {
    return (
        <DialogPrimitive.Portal>
            <Overlay />
            <DialogPrimitive.Content
                onPointerDownOutside={(event) => {
                    if (event.target?.closest?.('[data-testid="slash-menu"]')) {
                        event.preventDefault();
                    }
                }}
                onInteractOutside={(event) => {
                    if (event.target?.closest?.('[data-testid="slash-menu"]')) {
                        event.preventDefault();
                    }
                }}
                className={cn(
                    'fixed left-1/2 top-1/2 z-50 grid max-h-[90dvh] w-[calc(100%-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2 overscroll-contain motion-menu subtle-scroll rounded-xl bg-surface text-label-1 shadow-float ring-1 ring-stroke',
                    flush ? 'gap-0 overflow-hidden p-0' : 'gap-4 overflow-y-auto scroll-rounded px-6 py-3',
                    className,
                )}
            >
                <div className={cn('grid gap-1', flush ? 'pl-5 pr-12 pt-5 pb-1' : 'pr-6', headerClassName)}>
                    <DialogPrimitive.Title className="font-serif text-xl font-semibold">{title}</DialogPrimitive.Title>
                    <DialogPrimitive.Description className={cn('text-sm text-muted-foreground', !description && 'sr-only')}>
                        {description || title}
                    </DialogPrimitive.Description>
                </div>
                {children}
                <Close flush={flush} className={closeClassName} />
            </DialogPrimitive.Content>
        </DialogPrimitive.Portal>
    );
}

/** The side panel of shadcn, on the same primitive. */
export function SheetContent({ side = 'left', className, title, children }) {
    return (
        <DialogPrimitive.Portal>
            <Overlay />
            <DialogPrimitive.Content
                aria-describedby={undefined}
                className={cn(
                    'fixed inset-y-0 z-50 flex w-full flex-col overflow-y-auto overscroll-contain subtle-scroll bg-popover text-popover-foreground shadow-lg',
                    side === 'left' ? 'left-0 max-w-72 border-r border-border' : 'right-0 max-w-md border-l border-border',
                    className,
                )}
            >
                <DialogPrimitive.Title className="sr-only">{title}</DialogPrimitive.Title>
                {children}
                <Close className="right-4 top-4" />
            </DialogPrimitive.Content>
        </DialogPrimitive.Portal>
    );
}
