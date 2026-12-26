import { useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { IconAlertTriangle as TriangleAlert, IconArrowUpRight as ArrowUpRight, IconBell as Bell, IconCalendarClock as CalendarClock, IconCheck as Check, IconCircleCheck as CircleCheck, IconClock as Clock, IconHistory as History, IconMessage as MessageSquare, IconMovie as Clapperboard, IconPlayerPlay as Play, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { AgentStopped, EmptyState, Forbidden, LoadError, Loading, NextStep, PageHeader } from '../common';
import { api, canManage, canSeeTeams, cn, dateTimeOf, humanError, humanMemoryTitle, useResource } from '../lib';
import { stableLink } from '../media/progress.js';
import { useConversations, useSession } from '../shell';
import { ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Card } from '../ui/misc';
import { GROUPS } from '../work.js';
import { toolLabel } from './tool-labels';

const ICONS = { you: MessageSquare, working: Clapperboard, stopped: TriangleAlert, ready: Play };

const TABS = [
    { key: '/app/work', label: 'En cours', testId: 'work-tab-now' },
    { key: '/app/work/journal', label: 'Journal', testId: 'work-tab-journal' },
];

/** What the agent is at, and its journal: what it did. */
export function Work() {
    const { role } = useSession();
    const { agentStopped } = useConversations();
    const { pathname } = useLocation();
    const navigate = useNavigate();
    const journal = pathname === TABS[1].key;

    if (!canSeeTeams(role)) {
        return <Forbidden />;
    }
    return (
        <>
            <PageHeader
                title={journal ? 'Journal de l’agent' : 'En cours'}
                description={journal
                    ? 'Ce que l’agent a fait dans l’entreprise, du plus récent au plus ancien. Ce qu’il a seulement lu ou cherché n’y figure pas.'
                    : 'Vos films, tutoriels et demandes, rangés par ce qu’ils attendent de vous, et ce qui est programmé pour plus tard.'}
            />
            {agentStopped && <AgentStopped by={agentStopped} manager={canManage(role)} className="mb-4" />}
            <ArtifactSubToolbar tabs={TABS} value={journal ? TABS[1].key : TABS[0].key} onChange={(key) => navigate(key)} ariaLabel="Travail de l’agent" className="mb-4" />
            {journal ? <Journal /> : <Now />}
        </>
    );
}

const ENDS = {
    done: { text: 'Fait', icon: Check },
    failed: { text: 'N’a pas abouti', icon: TriangleAlert },
    cancelled: { text: 'Refusé', icon: X },
};

/** Each action of the agent, in the words of the thread; for who manages the company, those of everyone. */
function Journal() {
    const { workspace } = useSession();
    const path = `/api/workspaces/${workspace.id}/agent-actions`;
    const { data, error, reload } = useResource(() => api('GET', path), path);
    const [older, setOlder] = useState({ lines: [], more: null });
    const [busy, setBusy] = useState(false);
    const navigate = useNavigate();

    if (!data) {
        return error ? <LoadError error={error} retry={reload} /> : <Loading />;
    }
    const lines = [...data.data, ...older.lines];
    const next = async () => {
        setBusy(true);
        try {
            const read = await api('GET', `${path}?before=${lines.at(-1).id}`);
            setOlder((now) => ({ lines: [...now.lines, ...read.data], more: read.has_more }));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    if (lines.length === 0) {
        return (
            <EmptyState icon={History} title="Rien à ce jour">
                Dès que l’agent crée, modifie, publie ou envoie quelque chose, une ligne apparaît ici.
            </EmptyState>
        );
    }
    return (
        <div className="grid gap-4">
            <Card>
                <ul className="divide-y divide-[var(--ds-border-divider)]">
                    {lines.map((line) => {
                        const end = ENDS[line.status] || ENDS.done;
                        const by = data.all ? (line.mine ? 'Vous' : line.by) : null;
                        const said = line.status !== 'done' || !line.confirmed ? end.text : line.mine ? 'Fait après votre accord' : 'Fait après son accord';
                        return (
                            <li key={line.id} className="flex items-center gap-3 p-3 sm:gap-4" data-testid="journal-line">
                                <span className={cn('grid size-9 shrink-0 place-items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)]', line.status === 'failed' ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-muted)]')}>
                                    <end.icon stroke={1.5} className="size-5" aria-hidden />
                                </span>
                                <div className="grid min-w-0 flex-1 gap-0.5">
                                    <p className="line-clamp-2 text-sm font-medium text-[var(--ds-text-primary)] [overflow-wrap:anywhere]">{[toolLabel(line.tool), line.tool === 'memory' ? `${humanMemoryTitle(line.subject)}${line.subject?.startsWith('effacée') ? ' (effacée)' : ''}` : line.subject].filter(Boolean).join(' : ')}</p>
                                    <p className="text-[13px] leading-5 text-[var(--ds-text-secondary)]">
                                        {[said, by, line.conversation, dateTimeOf(Date.parse(line.at) / 1000)].filter(Boolean).join(' · ')}
                                    </p>
                                </div>
                                {line.conversation_id && (
                                    <IconButton label="Ouvrir la conversation" onClick={() => navigate(`/app/chat/${line.conversation_id}`)}><ArrowUpRight /></IconButton>
                                )}
                            </li>
                        );
                    })}
                </ul>
            </Card>
            {(older.more ?? data.has_more) && <Button variant="outline" className="justify-self-center" busy={busy} onClick={next} data-testid="journal-more">Voir plus</Button>}
        </div>
    );
}

/** Everything being made for the creator, over all their conversations: what waits for them first. */
function Now() {
    const { workspace } = useSession();
    const { work, schedules, workLoaded, workError, reloadWork } = useConversations();

    // Looked at, it is read more often than the figure of the sidebar.
    useEffect(() => {
        reloadWork();
        const timer = setInterval(() => document.visibilityState === 'visible' && reloadWork(), 6000);
        return () => clearInterval(timer);
    }, [reloadWork]);

    return (
        <>
            {!workLoaded && !workError && <Loading />}
            {!workLoaded && workError && <LoadError error={workError} retry={reloadWork} />}
            {workLoaded && work.length === 0 && schedules.length === 0 && (
                <EmptyState
                    icon={CircleCheck}
                    title="Rien en cours"
                    action={<NextStep draft="Fais un film pour présenter : " mode="capsule">Lancer un film</NextStep>}
                >
                    Un film ou un tutoriel apparaît ici dès que vous le demandez, jusqu’à ce qu’il soit prêt.
                </EmptyState>
            )}
            {workLoaded && work.length + schedules.length > 0 && (
                <div className="grid gap-6">
                    {GROUPS.map(([key, label]) => [key, label, work.filter((line) => line.group === key)]).filter(([, , lines]) => lines.length > 0).map(([key, label, lines]) => (
                        <section key={key} aria-label={label} data-testid={`work-${key}`} className="grid gap-2">
                            <h2 className="flex items-center gap-1.5 text-sm font-medium text-[var(--ds-text-secondary)]">
                                {label}<span className="tabular-nums text-[var(--ds-text-muted)]">{lines.length}</span>
                            </h2>
                            <Card>
                                <ul className="divide-y divide-[var(--ds-border-divider)]">
                                    {lines.map((line) => <WorkLine key={line.id} line={line} workspace={workspace} onChanged={reloadWork} />)}
                                </ul>
                            </Card>
                        </section>
                    ))}
                    {schedules.length > 0 && (
                        <section aria-label="Programmés" data-testid="work-planned" className="grid gap-2">
                            <h2 className="flex items-center gap-1.5 text-sm font-medium text-[var(--ds-text-secondary)]">
                                Programmés<span className="tabular-nums text-[var(--ds-text-muted)]">{schedules.length}</span>
                            </h2>
                            <Card>
                                <ul className="divide-y divide-[var(--ds-border-divider)]">
                                    {schedules.map((one) => <PlannedLine key={one.id} one={one} workspace={workspace} onChanged={reloadWork} />)}
                                </ul>
                            </Card>
                        </section>
                    )}
                </div>
            )}
        </>
    );
}

/** A reminder, or a task the agent will do by itself. It is changed where it was asked for: in its conversation. */
function PlannedLine({ one, workspace, onChanged }) {
    const navigate = useNavigate();
    const [sure, setSure] = useState(false);
    const [busy, setBusy] = useState(false);
    const task = one.kind === 'task';
    const Icon = task ? CalendarClock : Bell;

    const remove = async () => {
        setBusy(true);
        try {
            await api('DELETE', `/api/workspaces/${workspace.id}/schedules/${one.id}`);
            toast.success(task ? 'Tâche supprimée.' : 'Rappel supprimé.');
            await onChanged();
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
            setSure(false);
        }
    };

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-3 p-3 sm:flex-nowrap" data-testid="planned-line">
            <span className="grid size-9 shrink-0 place-items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] text-[var(--ds-text-muted)]">
                <Icon stroke={1.5} className="size-5" aria-hidden />
            </span>
            <div className="grid min-w-0 flex-1 basis-[calc(100%-4rem)] gap-1 sm:basis-0">
                <p className="line-clamp-2 text-sm font-medium text-[var(--ds-text-primary)]">{one.text}</p>
                <p className="text-[13px] leading-5 text-[var(--ds-text-secondary)]">
                    {sure ? (task ? 'L’agent ne la fera plus.' : 'Vous ne serez plus prévenu.')
                        : `${task ? 'Tâche' : 'Rappel'} ${one.when}${one.repeats ? `. Prochaine fois : ${one.next}` : ''}`}
                </p>
            </div>
            <div className="ml-auto flex shrink-0 items-center gap-1.5">
                {sure ? (
                    <>
                        <Button variant="ghost" size="sm" disabled={busy} onClick={() => setSure(false)}>Garder</Button>
                        <Button variant="danger" size="sm" busy={busy} disabled={busy} onClick={remove} data-testid="planned-delete-confirm">Confirmer la suppression</Button>
                    </>
                ) : (
                    <>
                        <Button variant="ghost" size="sm" onClick={() => setSure(true)} data-testid="planned-delete">Supprimer</Button>
                        <Button variant="outline" size="sm" onClick={() => navigate(`/app/chat/${one.conversation_id}`)} data-testid="planned-open">Ouvrir</Button>
                    </>
                )}
            </div>
        </li>
    );
}

function WorkLine({ line, workspace, onChanged }) {
    const navigate = useNavigate();
    const [sure, setSure] = useState(false);
    const [busy, setBusy] = useState(false);
    const Icon = line.group === 'working' && !line.film && !line.picture ? Clock : ICONS[line.group];
    const picture = stableLink(line.picture);
    const open = () => navigate(`/app/chat/${line.id}`, { state: line.canvas ? { canvas: line.canvas } : null });

    const cancel = async () => {
        setBusy(true);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/media/${line.film}/film/cancel`);
            toast.success('Film annulé.');
            await onChanged();
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
            setSure(false);
        }
    };

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-3 p-3 sm:flex-nowrap" data-testid="work-line">
            <span className="grid aspect-video w-24 shrink-0 place-items-center overflow-hidden rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] text-[var(--ds-text-muted)]">
                {picture ? <img src={picture} alt="" className="size-full object-cover" /> : <Icon stroke={1.5} className="size-5" aria-hidden />}
            </span>
            <div className="grid min-w-0 flex-1 basis-[calc(100%-7rem)] gap-1 sm:basis-0">
                <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{line.title}</p>
                <p className="line-clamp-2 text-[13px] leading-5 text-[var(--ds-text-secondary)]">{sure ? 'Ce qui a été fabriqué sera perdu.' : line.text}</p>
                {line.steps.length > 0 && (
                    <span className="flex max-w-xs gap-1" aria-hidden="true">
                        {line.steps.map((step, i) => <span key={step} className={cn('h-1 flex-1 rounded-full', i <= line.active ? 'bg-[var(--ds-fill-primary)]' : 'bg-[var(--ds-fill-nav-active)]')} />)}
                    </span>
                )}
            </div>
            <div className="ml-auto flex shrink-0 items-center gap-1.5">
                {sure ? (
                    <>
                        <Button variant="ghost" size="sm" disabled={busy} onClick={() => setSure(false)}>Garder le film</Button>
                        <Button variant="danger" size="sm" busy={busy} disabled={busy} onClick={cancel} data-testid="work-cancel-confirm">Confirmer l’annulation</Button>
                    </>
                ) : (
                    <>
                        {line.film && <Button variant="ghost" size="sm" onClick={() => setSure(true)} data-testid="work-cancel">Annuler</Button>}
                        <Button variant={line.group === 'you' ? 'primary' : 'outline'} size="sm" onClick={open} data-testid="work-open">{line.action}</Button>
                    </>
                )}
            </div>
        </li>
    );
}
