import * as LabelPrimitive from '@radix-ui/react-label';
import { cn } from '../lib';

const field = 'w-full rounded-md border border-separator bg-surface text-sm text-label-1 transition-colors duration-150 placeholder:text-label-4 hover:border-fill-4 focus-visible:border-label-3 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:border-destructive';

export const Input = ({ className, ...props }) => (
    <input className={cn(field, 'h-9 px-3', className)} {...props} />
);

/** A text area scrolls inside rounded corners: its line is a ring, and its scrollbar keeps clear of the corners (scroll-rounded). */
const area = 'w-full min-h-32 rounded-md bg-surface px-3 py-0.5 text-sm text-label-1 ring-1 ring-separator transition-shadow duration-150 placeholder:text-label-4 hover:ring-fill-4 focus-visible:ring-label-3 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:ring-destructive scroll-rounded [--scroll-corner:0.375rem]';

export const Textarea = ({ className, ...props }) => (
    <textarea className={cn(area, className)} {...props} />
);

export const Label = ({ className, ...props }) => (
    <LabelPrimitive.Root className={cn('text-sm font-medium leading-none', className)} {...props} />
);
