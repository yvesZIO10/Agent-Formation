import * as LabelPrimitive from '@radix-ui/react-label';
import { cn } from '../lib';

const field = 'w-full rounded-md border border-separator bg-surface text-sm text-label-1 transition-colors duration-150 placeholder:text-label-4 hover:border-fill-4 focus-visible:border-label-3 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:border-destructive';

export const Input = ({ className, ...props }) => (
    <input className={cn(field, 'h-9 px-3', className)} {...props} />
);

export const Textarea = ({ className, ...props }) => (
    <textarea className={cn(field, 'min-h-32 px-3 py-2', className)} {...props} />
);

export const Label = ({ className, ...props }) => (
    <LabelPrimitive.Root className={cn('text-sm font-medium leading-none', className)} {...props} />
);
