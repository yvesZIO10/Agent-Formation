import { cn } from '../lib/ui.js';

/** A shortcut, one pill per key: `keys` comes from `keysOf('Ctrl', 'Maj', 'O')`. */
export const Keys = ({ keys, className }) => (
    <span className={cn('inline-flex shrink-0 items-center gap-0.5', className)}>
        {keys.map((key, i) => (
            <kbd key={`${key}-${i}`} className="min-w-4 rounded-[4px] bg-[var(--ds-fill-secondary)] px-1 text-center font-sans text-[12px] leading-4">{key}</kbd>
        ))}
    </span>
);
