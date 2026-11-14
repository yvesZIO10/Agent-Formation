import { Check } from 'lucide-react';
import { cn } from '../lib';

/** On or off, said at once: a native button with the switch role. */
export const Switch = ({ checked, onCheckedChange, className, ...props }) => (
    <button
        type="button"
        role="switch"
        aria-checked={checked}
        onClick={() => onCheckedChange(!checked)}
        className={cn(
            'relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-50',
            checked ? 'bg-primary' : 'bg-fill-3',
            className,
        )}
        {...props}
    >
        <span className={cn('size-4 rounded-full bg-white shadow-sm transition-transform duration-150', checked ? 'translate-x-4.5' : 'translate-x-0.5')} />
    </button>
);

const tick = 'peer size-4 shrink-0 cursor-pointer appearance-none border border-fill-4 bg-surface transition-colors duration-150 checked:border-primary checked:bg-primary hover:border-label-3 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

/**
 * A box to tick, drawn by us (the founder, 15/11): the box of the browser keeps its behaviour
 * in a form, its look is ours. `className` places the box.
 */
export const Checkbox = ({ className, ...props }) => (
    <span className={cn('relative inline-grid size-4 shrink-0 place-items-center', className)}>
        <input type="checkbox" className={cn(tick, 'rounded-[4px]')} {...props} />
        <Check className="pointer-events-none absolute size-3 text-primary-foreground opacity-0 peer-checked:opacity-100" strokeWidth={3} aria-hidden />
    </span>
);

/** One choice among several, drawn the same way: a ring, and its dot once chosen. */
export const Radio = ({ className, ...props }) => (
    <span className={cn('relative inline-grid size-4 shrink-0 place-items-center', className)}>
        <input type="radio" className={cn(tick, 'rounded-full')} {...props} />
        <span className="pointer-events-none absolute size-1.5 rounded-full bg-primary-foreground opacity-0 peer-checked:opacity-100" aria-hidden />
    </span>
);
