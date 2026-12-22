import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconAlertTriangle as TriangleAlert, IconCircleCheck as CircleCheck, IconClock as Clock, IconMessage as MessageSquare, IconMovie as Clapperboard, IconPlayerPlay as Play } from '@tabler/icons-react';
import { toast } from 'sonner';
import { EmptyState, Forbidden, LoadError, Loading, NextStep, PageHeader } from '../common';
import { api, canSeeTeams, cn, humanError } from '../lib';
import { stableLink } from '../media/progress.js';
import { useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { Card } from '../ui/misc';
import { GROUPS } from '../work.js';

const ICONS = { you: MessageSquare, working: Clapperboard, stopped: TriangleAlert, ready: Play };

/** Everything being made for the creator, over all their conversations: what waits for them first. */
export function Work() {
    const { role, workspace } = useSession();
    const { work, workLoaded, workError, reloadWork } = useConversations();

    // Looked at, it is read more often than the figure of the sidebar.
    useEffect(() => {
        reloadWork();
        const timer = setInterval(() => document.visibilityState === 'visible' && reloadWork(), 6000);
        return () => clearInterval(timer);
    }, [reloadWork]);

    if (!canSeeTeams(role)) {
        return <Forbidden />;
    }
    return (
        <>
            <PageHeader title="En cours" description="Vos films, tutoriels et demandes, rangés par ce qu’ils attendent de vous." />
            {!workLoaded && !workError && <Loading />}
            {!workLoaded && workError && <LoadError error={workError} retry={reloadWork} />}
            {workLoaded && work.length === 0 && (
                <EmptyState
                    icon={CircleCheck}
                    title="Rien en cours"
                    action={<NextStep draft="Fais un film pour présenter : " mode="capsule">Lancer un film</NextStep>}
                >
                    Un film ou un tutoriel apparaît ici dès que vous le demandez, jusqu’à ce qu’il soit prêt.
                </EmptyState>
            )}
            {workLoaded && work.length > 0 && (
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
                </div>
            )}
        </>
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
