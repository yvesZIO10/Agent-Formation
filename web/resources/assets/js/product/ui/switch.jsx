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

/** A box to tick, in the colours of the product. */
export const Checkbox = ({ className, ...props }) => (
    <input type="checkbox" className={cn('size-4 shrink-0 cursor-pointer accent-primary', className)} {...props} />
);
