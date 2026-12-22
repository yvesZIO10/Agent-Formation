import { useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconBook as BookOpen, IconEye as Eye, IconFileDescription as ScrollText, IconShieldCheck as ShieldCheck, IconUsers as Users, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader } from '../common';
import { cn, humanError, instantOf, useResource } from '../lib';
import { Button } from '../ui/button';
import { DatePicker } from '../ui/date-picker';
import { Input } from '../ui/input';
import { Alert, Badge, Card, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';
import { supportReasons } from '../pages/company';
import { contents, courseStatusLabels, courseStatusVariant } from '../pages/courses';
import { TrackingReport } from '../pages/tracking';
import { adminApi } from './lib';

const ALL = 'all';

/** Tabs under a line, as in the tracking: on a phone they scroll, the page keeps its width. */
function Tabs({ label, tabs, value, onChange }) {
    return (
        <div role="tablist" aria-label={label} className="no-scrollbar flex gap-1 overflow-x-auto border-b border-[var(--ds-border-divider)]">
            {tabs.map(([key, text, n]) => (
                <button
                    key={key}
                    type="button"
                    role="tab"
                    aria-selected={value === key}
                    onClick={(e) => {
                        onChange(key);
                        e.currentTarget.scrollIntoView({ inline: 'nearest', block: 'nearest' });
                    }}
                    className={cn('hit shrink-0 whitespace-nowrap border-b-2 px-3 pb-2 text-sm transition-colors duration-150', value === key ? 'border-[var(--ds-brand)] font-medium text-[var(--ds-text-primary)]' : 'border-transparent text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]')}
                >
                    {text} {n !== undefined && <span className="tabular-nums text-[var(--ds-text-muted)]">{n}</span>}
                </button>
            ))}
        </div>
    );
}

function Courses({ courses }) {
    if (courses.length === 0) {
        return <EmptyState icon={BookOpen} title={__('No course yet')}>{__('This company has not created a course yet.')}</EmptyState>;
    }
    const labels = courseStatusLabels();
    return (
        <Card>
            <ul className="divide-y divide-[var(--ds-border)]" data-testid="support-courses">
                {courses.map((course) => (
                    <li key={course.id} className="flex flex-col gap-1.5 p-4 sm:flex-row sm:items-center sm:gap-3">
                        <span className="grid min-w-0 flex-1 gap-0.5">
                            <span className="truncate text-sm font-medium">{course.title}</span>
                            <span className="truncate text-xs text-[var(--ds-text-secondary)]">{[course.software?.name, contents(course)].filter(Boolean).join(' · ')}</span>
                        </span>
                        <Badge variant={courseStatusVariant[course.status]} className="self-start sm:self-center">{labels[course.status]}</Badge>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function Teams({ teams }) {
    if (teams.length === 0) {
        return <EmptyState icon={Users} title={__('No team yet')}>{__('This company has not created a team yet.')}</EmptyState>;
    }
    return (
        <div className="grid gap-3 lg:grid-cols-2" data-testid="support-teams">
            {teams.map((team) => (
                <Card key={team.id} className="p-4">
                    <p className="mb-2 flex items-baseline justify-between gap-2">
                        <span className="truncate font-medium">{team.name}</span>
                        <span className="shrink-0 text-xs text-[var(--ds-text-muted)]">{team.members.length === 1 ? __('1 member') : __(':count members', { count: team.members.length })}</span>
                    </p>
                    {team.members.length === 0
                        ? <p className="text-sm text-[var(--ds-text-secondary)]">{__('Nobody in this team')}</p>
                        : (
                            <ul className="divide-y divide-[var(--ds-border)]">
                                {team.members.map((m) => (
                                    <li key={m.id} className="flex items-center gap-2 py-2 text-sm">
                                        <span className="min-w-0 flex-1 truncate">{m.name}</span>
                                        {team.leads.includes(m.id) && <Badge variant="outline">{__('Lead')}</Badge>}
                                    </li>
                                ))}
                            </ul>
                        )}
                </Card>
            ))}
        </div>
    );
}

/**
 * The support (lot 6, palier 7, PR 6): a company opened read only, for a reason chosen first. Each opening is written
 * to the audit journal and the company sees it; a new visit of this page asks again.
 */
export function SupportScreen() {
    const { id } = useParams();
    const company = useResource(() => adminApi('GET', `/workspaces/${id}`), `workspace-${id}`);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [view, setView] = useState(null);
    const [tab, setTab] = useState('courses');
    const reasons = supportReasons();
    const name = view?.company.name ?? company.data?.name;

    const open = async () => {
        setBusy(true);
        try {
            setView((await adminApi('GET', `/workspaces/${id}/support?reason=${reason}`)).data);
            setTab('courses');
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };

    if (company.error) {
        return <LoadError error={company.error} retry={company.reload} />;
    }
    return (
        <>
            <Link to={`/admin/workspaces/${id}`} className={cn(badgeLink, 'mb-2')}>
                <ArrowLeft className="size-4" aria-hidden />{name ?? __('Company')}
            </Link>
            <PageHeader title={__('Read-only support')} description={name} />
            {!view && (
                <Card className="grid max-w-xl gap-4 p-5 sm:p-6">
                    <div className="grid gap-1">
                        <h2 className="font-semibold">{__('Why do you open this company?')}</h2>
                        <p className="text-sm text-[var(--ds-text-secondary)]">{__('You read its courses, its teams and its tracking, without changing anything. The opening is written to the audit journal, and the company sees when and why, signed « the platform ».')}</p>
                    </div>
                    <Select
                        aria-label={__('Reason')}
                        placeholder={__('Choose a reason')}
                        value={reason}
                        onValueChange={setReason}
                        options={Object.entries(reasons).map(([value, label]) => ({ value, label }))}
                    />
                    <Button className="justify-self-start" disabled={!reason} busy={busy} onClick={open}><Eye />{__('Open read only')}</Button>
                </Card>
            )}
            {view && (
                <div className="grid min-w-0 gap-6">
                    <Alert variant="warning" className="items-start">
                        <ShieldCheck aria-hidden />
                        <span className="min-w-0 flex-1">
                            <span className="font-medium">{__('Read only')} · {reasons[view.reason]}.</span>{' '}
                            {__('This opening is written to the audit journal; the company sees it.')}
                        </span>
                        <Button size="sm" variant="ghost" className="-my-1 shrink-0" onClick={() => setView(null)}><X />{__('Close')}</Button>
                    </Alert>
                    <div className="grid min-w-0 gap-4">
                        <Tabs
                            label={__('Read-only support')}
                            value={tab}
                            onChange={setTab}
                            tabs={[
                                ['courses', __('Courses'), view.courses.length],
                                ['teams', __('Teams'), view.teams.length],
                                ['tracking', __('Tracking')],
                            ]}
                        />
                        {tab === 'courses' && <Courses courses={view.courses} />}
                        {tab === 'teams' && <Teams teams={view.teams} />}
                        {tab === 'tracking' && <TrackingReport report={view.tracking} />}
                    </div>
                </div>
            )}
        </>
    );
}

const families = () => ({
    auth: __('Sign-in'),
    agent: __('Agent'),
    workspace: __('Company'),
    learning: __('Learning'),
    conversation: __('Assistant'),
    billing: __('Billing'),
    privacy: __('Personal data'),
    file: __('Files'),
    admin: __('Administration'),
    support: __('Support'),
});

const actors = () => ({
    user: __('A person no longer on the platform'),
    admin: __('Super-admin'),
    workstation: __('A workstation'),
    system: __('The platform'),
    anonymous: __('A visitor not signed in'),
});

/** Who did it: their name, or what they were when the ledger cannot name them. */
function Actor({ actor }) {
    if (!actor.name) {
        return <span>{actors()[actor.type] ?? actor.type}</span>;
    }
    return <span>{actor.name}{actor.type === 'admin' && <span className="text-[var(--ds-text-muted)]"> ({__('super-admin')})</span>}</span>;
}

function Entry({ entry, onCompany }) {
    const facts = Object.entries(entry.metadata);
    return (
        <li className="grid gap-1 px-4 py-3 text-sm">
            <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                <span className="min-w-0 break-all font-mono text-xs text-[var(--ds-text-primary)]">{entry.type}</span>
                {entry.outcome !== 'success' && <Badge variant={entry.outcome === 'failure' || entry.outcome === 'denied' ? 'destructive' : 'warning'}>{entry.outcome}</Badge>}
                <span className="ml-auto shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">{instantOf(entry.at)}</span>
            </span>
            <span className="flex flex-wrap gap-x-1.5 text-[var(--ds-text-secondary)]">
                <Actor actor={entry.actor} />
                {entry.company && (
                    <>
                        <span aria-hidden>·</span>
                        <button type="button" className="hit font-medium text-[var(--ds-text-primary)] hover:underline" onClick={() => onCompany(entry.company.id)}>{entry.company.name}</button>
                    </>
                )}
                {entry.subject.name && ![entry.company?.name, entry.actor.name].includes(entry.subject.name) && <><span aria-hidden>·</span><span>{entry.subject.name}</span></>}
            </span>
            {facts.length > 0 && (
                <span className="flex flex-wrap gap-1">
                    {facts.map(([key, value]) => (
                        <span key={key} className="max-w-full break-all rounded bg-[var(--ds-fill-ghost-hover)] px-1.5 py-0.5 font-mono text-xs text-[var(--ds-text-secondary)]">{key}: {String(value)}</span>
                    ))}
                </span>
            )}
        </li>
    );
}

/**
 * The audit journal of the whole platform (lot 6, palier 7, PR 6): the signed ledger, the latest first, filtered by
 * company, kind and day, the people and companies named again; and the check that no entry was changed.
 */
export function AuditJournal() {
    const [params, setParams] = useSearchParams();
    const workspace = params.get('workspace');
    const family = params.get('family') ?? ALL;
    const outcome = params.get('outcome') ?? ALL;
    const eventType = params.get('event_type') ?? '';
    const actor = params.get('actor') ?? '';
    const from = params.get('from') ?? '';
    const to = params.get('to') ?? '';
    const query = new URLSearchParams(Object.entries({
        workspace,
        family: family === ALL ? null : family,
        outcome: outcome === ALL ? null : outcome,
        event_type: eventType.trim() || null,
        actor: actor.trim() || null,
        from,
        to,
    }).filter(([, v]) => v)).toString();
    const { data, error, loading, reload } = useResource(() => adminApi('GET', `/audit?${query}`), `audit-${query}`);
    const company = useResource(() => (workspace ? adminApi('GET', `/workspaces/${workspace}`) : Promise.resolve(null)), `audit-company-${workspace}`);
    const [extra, setExtra] = useState({ query: null, rows: [], next: null });
    const [more, setMore] = useState(false);
    const [check, setCheck] = useState(null);
    const [checking, setChecking] = useState(false);
    const labels = families();

    const set = (key, value) => {
        const next = new URLSearchParams(params);
        if (value && value !== ALL) {
            next.set(key, value);
        } else {
            next.delete(key);
        }
        setParams(next, { replace: true });
    };
    const mine = extra.query === query;
    const rows = [...(data?.data ?? []), ...(mine ? extra.rows : [])];
    const next = mine ? extra.next : data?.next;
    const loadMore = async () => {
        setMore(true);
        try {
            const page = await adminApi('GET', `/audit?${query}${query ? '&' : ''}before=${next}`);
            setExtra({ query, rows: [...(mine ? extra.rows : []), ...page.data], next: page.next });
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setMore(false);
        }
    };
    const verify = async () => {
        setChecking(true);
        try {
            setCheck((await adminApi('GET', '/audit/verify')).data);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setChecking(false);
        }
    };

    return (
        <>
            <PageHeader title={__('Audit journal')} description={__('Every sign-in, every gesture of the agent, every change of a company and every opening by the support, signed one after the other: an entry changed breaks the chain.')}>
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <a href={`/admin/api/audit?${query}${query ? '&' : ''}format=csv`} download="audit-journal.csv">Exporter CSV</a>
                    </Button>
                    <Button variant="outline" size="sm" asChild>
                        <a href={`/admin/api/audit?${query}${query ? '&' : ''}format=json`} download="audit-journal.json">Exporter JSON</a>
                    </Button>
                    <Button variant="outline" size="sm" busy={checking} onClick={verify}><ShieldCheck />{__('Check the chain')}</Button>
                </div>
            </PageHeader>
            <div className="grid w-full min-w-0 gap-4">
                {check && (
                    check.ok
                        ? <Alert variant="success"><ShieldCheck aria-hidden /><span>{check.entries === 1 ? __('1 entry checked: none was changed.') : __(':n entries checked: none was changed.', { n: check.entries })}</span></Alert>
                        : <Alert variant="destructive"><ShieldCheck aria-hidden /><span>{__('The chain does not check:')} <span className="font-mono text-xs">{check.reason}</span></span></Alert>
                )}
                <div className="flex flex-wrap items-center gap-3">
                    <Select
                        className="w-full sm:w-52"
                        aria-label={__('Kind')}
                        value={family}
                        onValueChange={(v) => set('family', v)}
                        options={[{ value: ALL, label: __('Every kind') }, ...(data?.families ?? []).map((f) => ({ value: f, label: labels[f] ?? f }))]}
                    />
                    <Select
                        className="w-full sm:w-44"
                        aria-label="Résultat"
                        value={outcome}
                        onValueChange={(v) => set('outcome', v)}
                        options={[
                            { value: ALL, label: 'Tous les résultats' },
                            { value: 'success', label: 'Succès' },
                            { value: 'failure', label: 'Échec' },
                            { value: 'denied', label: 'Refusé' },
                            { value: 'throttled', label: 'Limité' },
                        ]}
                    />
                    <Input
                        className="w-full sm:w-48"
                        aria-label="Type d’événement"
                        placeholder="Type (ex. auth.login)"
                        value={eventType}
                        onChange={(e) => set('event_type', e.target.value)}
                    />
                    <Input
                        className="w-full sm:w-48"
                        aria-label="Acteur (UUID ou type)"
                        placeholder="Acteur (UUID ou type)"
                        value={actor}
                        onChange={(e) => set('actor', e.target.value)}
                    />
                    <DatePicker className="w-full sm:w-44" aria-label={__('From')} placeholder={__('From')} value={from} max={to || undefined} onChange={(v) => set('from', v)} />
                    <DatePicker className="w-full sm:w-44" aria-label={__('Until')} placeholder={__('Until')} value={to} min={from || undefined} onChange={(v) => set('to', v)} />
                    {workspace && (
                        <span className="inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--ds-fill-nav-active)] py-1 pl-3 pr-1 text-sm">
                            <span className="truncate">{company.data?.name ?? __('Company')}</span>
                            <button type="button" aria-label={__('Every company')} className="rounded-full p-1 hover:bg-[var(--ds-border-strong)]" onClick={() => set('workspace', null)}><X className="size-3.5" /></button>
                        </span>
                    )}
                </div>
                {loading && !data && <Loading />}
                {error && <LoadError error={error} retry={reload} />}
                {data && (rows.length === 0
                    ? <EmptyState icon={ScrollText} title={__('No entry')}>{__('Nothing in the journal matches these filters.')}</EmptyState>
                    : (
                        <Card>
                            <ul className="divide-y divide-[var(--ds-border)]" data-testid="audit-journal">
                                {rows.map((entry) => <Entry key={entry.id} entry={entry} onCompany={(id) => set('workspace', id)} />)}
                            </ul>
                        </Card>
                    ))}
                {next && <Button variant="outline" className="justify-self-center" busy={more} onClick={loadMore}>{__('Show older entries')}</Button>}
            </div>
        </>
    );
}
