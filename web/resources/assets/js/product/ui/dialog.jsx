import { useRef } from 'react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { IconX } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn, giveFocusBack } from '../lib/ui.js';
import { layerElement } from './layer.js';

export { ModalShell } from '../components/ui/Overlays';

export const Dialog = DialogPrimitive.Root;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogClose = DialogPrimitive.Close;

/** Opened by a shortcut, a dialog has no button to give the cursor back to: it returns where it was. */
function useFocusReturn() {
    const before = useRef(null);
    return {
        onOpenAutoFocus: () => { before.current = document.activeElement; },
        onCloseAutoFocus: (event) => {
            event.preventDefault();
            giveFocusBack(before.current);
        },
    };
}

const Overlay = () => (
    <DialogPrimitive.Overlay
        className="motion-fade fixed inset-0 z-40"
        style={{ backgroundColor: 'var(--ds-scrim)' }}
    />
);

function Close({ flush = false, className }) {
    return (
        <DialogPrimitive.Close
            className={cn(
                'absolute inline-flex size-7 items-center justify-center rounded-[var(--ds-radius-base)] text-[var(--ds-text-secondary)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)]',
                flush ? 'right-4 top-4' : 'right-3 top-0',
                className,
            )}
        >
            <IconX size={16} stroke={1.5} aria-hidden="true" />
            <span className="sr-only">{__('Close')}</span>
        </DialogPrimitive.Close>
    );
}

export function DialogContent({ className, headerClassName, closeClassName, flush = false, title, description, children }) {
    const focus = useFocusReturn();
    return (
        <DialogPrimitive.Portal container={layerElement()}>
            <Overlay />
            <DialogPrimitive.Content
                {...focus}
                onPointerDownOutside={(event) => {
                    if (event.target?.closest?.('[data-testid="slash-menu"]') || event.target?.closest?.('[data-context-menu-tree="true"]')) {
                        event.preventDefault();
                    }
                }}
                onInteractOutside={(event) => {
                    if (event.target?.closest?.('[data-testid="slash-menu"]') || event.target?.closest?.('[data-context-menu-tree="true"]')) {
                        event.preventDefault();
                    }
                }}
                className={cn(
                    'motion-menu subtle-scroll fixed left-1/2 top-1/2 z-50 grid max-h-[86dvh] w-[calc(100%-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2 overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]',
                    flush ? 'gap-0 overflow-hidden p-0' : 'gap-4 overflow-y-auto scroll-rounded px-6 py-3',
                    className,
                )}
            >
                <div className={cn('grid gap-1', flush ? 'pb-1 pl-5 pr-12 pt-5' : 'pr-8', headerClassName)}>
                    <DialogPrimitive.Title className="font-sans text-[20px] font-semibold leading-[26px] tracking-[-0.01em] text-[var(--ds-text-primary)]">
                        {title}
                    </DialogPrimitive.Title>
                    <DialogPrimitive.Description className={cn('text-[13.5px] leading-5 text-[var(--ds-text-secondary)]', !description && 'sr-only')}>
                        {description || title}
                    </DialogPrimitive.Description>
                </div>
                {children}
                <Close flush={flush} className={closeClassName} />
            </DialogPrimitive.Content>
        </DialogPrimitive.Portal>
    );
}

export function SheetContent({ side = 'left', className, title, children }) {
    const focus = useFocusReturn();
    return (
        <DialogPrimitive.Portal container={layerElement()}>
            <Overlay />
            <DialogPrimitive.Content
                {...focus}
                aria-describedby={undefined}
                className={cn(
                    'subtle-scroll fixed z-50 flex w-full flex-col overflow-y-auto overscroll-contain bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]',
                    side === 'left' && 'inset-y-0 left-0 max-w-72 border-r border-[var(--ds-border)]',
                    side === 'right' && 'inset-y-0 right-0 max-w-md border-l border-[var(--ds-border)]',
                    side === 'bottom' && 'motion-fade inset-x-0 bottom-0 max-h-[70dvh] rounded-t-[var(--ds-radius-menu)] p-2 pb-4',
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

/** An image over the whole page: Esc, the cross or a click beside it closes it. */
export function ImageView({ src, alt = '', onClose }) {
    const focus = useFocusReturn();
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogPrimitive.Portal container={layerElement()}>
                <Overlay />
                <DialogPrimitive.Content
                    {...focus}
                    aria-describedby={undefined}
                    data-testid="image-view"
                    className="fixed inset-0 z-50 grid place-items-center p-4 pt-14 focus:outline-none sm:p-14"
                    onClick={(event) => event.target === event.currentTarget && onClose()}
                >
                    <DialogPrimitive.Title className="sr-only">{alt || 'Image'}</DialogPrimitive.Title>
                    <img src={src} alt={alt} className="max-h-full max-w-full rounded-[var(--ds-radius-menu)] object-contain" />
                    <Close className="right-4 top-4 bg-[var(--ds-surface-popover)]" />
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </Dialog>
    );
}
