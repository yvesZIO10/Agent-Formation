import { useEffect, useState } from 'react';
import { IconAlertCircle as CircleAlert, IconChevronRight as ChevronRight, IconCircle as Circle, IconCircleCheck as CircleCheck, IconCircleDot as CircleDot, IconPlayerPause as Pause, IconPlayerStop as Stop } from '@tabler/icons-react';
import { cn } from '../lib';
import { ChatMarkdown } from '../ui/chat-primitives';

/** The tools that give work to helpers of the agent. A review has one, which reads the result again. */
export const HELPER_TOOLS = ['delegate', 'review'];

const STATES = {
    queued: [Circle, 'En attente'],
    running: [CircleDot, 'Au travail…'],
    paused: [Pause, 'En pause'],
    done: [CircleCheck, 'A rendu son rapport'],
    failed: [CircleAlert, 'N’a pas abouti'],
    stopped: [Stop, 'Arrêtée'],
};

/** What the agent needs in a report, and not the creator: « (identifiant 01a2…) ». */
const IDENTIFIER = /\s*[,(]?\s*(?:identifiant|id)?\s*:?\s*`?[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}`?\)?/gi;

function HelperLine({ helper }) {
    const [open, setOpen] = useState(false);
    const [Icon, state] = STATES[helper.status] || STATES.running;
    const working = helper.status === 'running';
    const report = [helper.problem, helper.report].filter(Boolean).join('\n\n').replace(IDENTIFIER, '');
    return (
        <li data-status={helper.status} data-testid="helper">
            <button
                type="button"
                disabled={!report}
                onClick={() => setOpen((v) => !v)}
                aria-expanded={report ? open : undefined}
                className={cn('flex w-full items-start gap-2.5 px-3.5 py-2.5 text-left transition-colors', report ? 'cursor-pointer hover:bg-[var(--ds-fill-ghost-hover)]' : 'cursor-default')}
            >
                <Icon
                    stroke={1.5}
                    className={cn('mt-0.5 size-4 shrink-0', working ? 'text-[var(--ds-brand)]' : helper.status === 'failed' ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-muted)]', helper.status === 'queued' && 'opacity-45')}
                    aria-hidden="true"
                />
                <span className="grid min-w-0 flex-1 gap-0.5">
                    <span className="truncate text-[13.5px] leading-5 font-medium text-[var(--ds-text-primary)]">{helper.title}</span>
                    <span className="truncate text-xs leading-4 text-[var(--ds-text-muted)]">
                        {(working && helper.focus) || state}
                    </span>
                </span>
                {report && <ChevronRight stroke={1.5} className={cn('mt-0.5 size-3.5 shrink-0 text-[var(--ds-text-muted)] transition-transform duration-150', open && 'rotate-90')} aria-hidden="true" />}
            </button>
            {open && report && (
                <div className="motion-fade chat-scroll max-h-80 overflow-y-auto px-3.5 pb-3.5 pl-10 text-[13.5px]" data-testid="helper-report">
                    <ChatMarkdown text={report} compact />
                </div>
            )}
        </li>
    );
}

/** What the card says while they work, while they wait, once they are over and once they are stopped. */
const TITLES = {
    review: [['Relecture en cours'], ['Relecture en pause'], ['Résultat relu'], ['Relecture arrêtée']],
    delegate: [
        ['Une aide travaille', 'aides travaillent en même temps'],
        ['Une aide en pause', 'aides en pause'],
        ['Une aide a travaillé', 'aides ont travaillé'],
        ['Une aide arrêtée', 'aides arrêtées'],
    ],
};

/** What the helpers of the agent are at, a line each. Once they are all over it folds: their reports are still there. */
export function HelpersCard({ call }) {
    const helpers = call.result?.reports || call.agents || [];
    const some = (...states) => helpers.some((h) => states.includes(h.status));
    const working = some('queued', 'running');
    const awaited = working || some('paused');
    const [open, setOpen] = useState(awaited);
    useEffect(() => setOpen(awaited), [awaited]);

    if (helpers.length === 0) {
        return null;
    }
    const [one, several] = (TITLES[call.name] || TITLES.delegate)[working ? 0 : awaited ? 1 : some('done', 'failed') ? 2 : 3];
    return (
        <div className="mb-2 w-full max-w-[520px] overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-card-flat)] last:mb-0" data-testid="helpers-card">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                className="flex w-full items-center gap-2 px-3.5 py-2.5 text-left text-[13px] text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
            >
                <span className="min-w-0 flex-1 truncate">{helpers.length > 1 ? `${helpers.length} ${several}` : one}</span>
                {awaited && helpers.length > 1 && (
                    <span className="shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">{helpers.filter((h) => ['done', 'failed', 'stopped'].includes(h.status)).length}/{helpers.length}</span>
                )}
                <ChevronRight stroke={1.5} className={cn('size-3.5 shrink-0 text-[var(--ds-text-muted)] transition-transform duration-150', open && 'rotate-90')} aria-hidden="true" />
            </button>
            {open && (
                <ul className="divide-y divide-[var(--ds-border-divider)] border-t border-[var(--ds-border-divider)]">
                    {helpers.map((helper, i) => <HelperLine key={helper.id || i} helper={helper} />)}
                </ul>
            )}
        </div>
    );
}
