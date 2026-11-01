import * as LabelPrimitive from '@radix-ui/react-label';
import { cn } from '../lib';

const field = 'w-full rounded-md border border-input bg-card text-sm placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:border-destructive';

export const Input = ({ className, ...props }) => (
    <input className={cn(field, 'h-10 px-3', className)} {...props} />
);

export const Textarea = ({ className, ...props }) => (
    <textarea className={cn(field, 'min-h-32 px-3 py-2', className)} {...props} />
);

export const Label = ({ className, ...props }) => (
    <LabelPrimitive.Root className={cn('text-sm font-medium leading-none', className)} {...props} />
);
