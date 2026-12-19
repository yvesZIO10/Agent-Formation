import { IconCheck } from '@tabler/icons-react';
import { cn } from '../lib';
export { Switch } from '../components/ui/Controls';

const tick = 'peer size-4 shrink-0 cursor-pointer appearance-none border border-[var(--ds-border-strong)] bg-[var(--ds-surface-2)] transition-colors duration-[var(--ds-dur-hover)] checked:border-[var(--ds-fill-primary)] checked:bg-[var(--ds-fill-primary)] hover:border-[var(--ds-text-secondary)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)] disabled:cursor-not-allowed disabled:opacity-45';

export const Checkbox = ({ className, ...props }) => (
    <span className={cn('relative inline-grid size-4 shrink-0 place-items-center', className)}>
        <input type="checkbox" className={cn(tick, 'rounded-[4px]')} {...props} />
        <IconCheck
            size={12}
            stroke={2}
            className="pointer-events-none absolute text-[var(--ds-text-on-primary)] opacity-0 peer-checked:opacity-100"
            aria-hidden="true"
        />
    </span>
);

export const Radio = ({ className, ...props }) => (
    <span className={cn('relative inline-grid size-4 shrink-0 place-items-center', className)}>
        <input type="radio" className={cn(tick, 'rounded-full')} {...props} />
        <span
            className="pointer-events-none absolute size-1.5 rounded-full bg-[var(--ds-text-on-primary)] opacity-0 peer-checked:opacity-100"
            aria-hidden="true"
        />
    </span>
);
