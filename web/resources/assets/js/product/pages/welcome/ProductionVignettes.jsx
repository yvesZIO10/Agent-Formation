import { IconPointer as MousePointer2 } from '@tabler/icons-react';
import { cn } from '../../lib';

/**
 * Drawing pieces shared by the landing sections (bars, sound, chips, the agent's window). Marketing illustrations,
 * not the screens of the app (the founder, 01/12/2026): a few shapes, a few words, one idea per card.
 * The four productions themselves are now episodes (story/episodes.js).
 */

export const paper = 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] dark:border-white/[0.1] dark:bg-black/20';
export const ink = 'bg-[var(--ds-text-primary)]/12 dark:bg-white/15';

/** A line of text, drawn as a bar. */
export function Bar({ w, className }) {
    return <span className={cn('block h-1.5 rounded-full', ink, className)} style={{ width: w }} />;
}

/** Sound, as bars that breathe. */
export function Wave({ bars = 24, className }) {
    return (
        <span className={cn('flex h-6 items-center gap-[3px]', className)}>
            {Array.from({ length: bars }, (_, i) => (
                <span key={i} className="mini-wave h-full w-[2px] rounded-full bg-[var(--ds-brand)]" style={{ animationDelay: `${(i * 137) % 900}ms` }} />
            ))}
        </span>
    );
}

export function Chip({ icon: Icon, children }) {
    return (
        <span className={cn('inline-flex items-center gap-1.5 border px-2.5 py-1 font-mono text-[10px] uppercase tracking-[0.06em] text-[var(--ds-text-primary)] dark:text-white/90', paper)}>
            <Icon className="size-3 text-[var(--ds-brand)]" />
            {children}
        </span>
    );
}

/** A software, drawn as a window: the pointer of the agent types in a field and clicks, while it is recorded. */
export function AgentWindow() {
    return (
        <div className={cn('relative h-[150px] overflow-hidden rounded-lg border', paper)}>
            <div className="flex h-7 items-center gap-1.5 border-b border-[var(--ds-border-divider)] px-3 dark:border-white/[0.1]">
                <span className={cn('size-1.5 rounded-full', ink)} /><span className={cn('size-1.5 rounded-full', ink)} /><span className={cn('size-1.5 rounded-full', ink)} />
                <span className="ml-auto inline-flex items-center gap-1.5 font-mono text-[9px] font-medium text-[var(--ds-brand)]"><span className="mini-pulse size-1.5 rounded-full bg-[var(--ds-brand)]" />REC</span>
            </div>
            <div className="grid gap-3 p-4">
                <Bar w="45%" />
                <span className="flex h-6 w-[70%] items-center rounded border border-[var(--ds-brand)] px-2"><span className="mini-type block h-1.5 max-w-[60%] rounded-full bg-[var(--ds-brand)]/70" /></span>
                <span className="h-6 w-16 rounded bg-[var(--ds-text-primary)] dark:bg-white/85" />
            </div>
            <div className="mini-cursor absolute left-0 top-0">
                <span className="mini-click absolute -left-2 -top-2 size-6 rounded-full border-2 border-[var(--ds-brand)]" />
                <MousePointer2 className="relative size-4 fill-white text-[var(--ds-text-primary)]" />
            </div>
        </div>
    );
}

/** Software tutorial: the pointer of the agent does the task in a software while it is recorded. */
