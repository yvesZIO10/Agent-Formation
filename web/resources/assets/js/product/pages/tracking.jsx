import { useState } from 'react';
import { IconChartBar as ChartNoAxesColumn, IconDownload as Download, IconRotate as RotateCcw } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, LoadError, Loading, PageHeader, useListTools, NextStep } from '../common';
import { api, canFollow, cn, dateOf, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { DueBadges } from './assignments';
import { Progress } from './catalogue';

const ALL = 'all';

/** Where a row stands, in one badge: finished, late, in progress, not started. */
function Status({ row }) {
    if (row.completed) {
        return <Badge variant="success">{row.completed_at ? __('Finished on :date', { date: dateOf(row.completed_at) }) : __('Finished')}</Badge>;
    }
    if (row.overdue) {
        return <Badge variant="destructive">{__('Late')}</Badge>;
    }
    return <Badge variant="outline">{row.started ? __('In progress') : __('Not started')}</Badge>;
}

/** A quiz of a course for one person: the best score, the attempts, and one more when blocked. */
function QuizLine({ quiz, person, base, reload }) {
    const [busy, setBusy] = useState(false);
    const grant = async () => {
        setBusy(true);
        try {
            await api('POST', `${base}/tracking/quiz-grants`, { user: person.id, lesson: quiz.lesson });
            toast.success(__('One attempt more for :name: told by the bell.', { name: person.name }));
            reload();
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    // « 1 essai sur 3 », « 2 essais sur 3 »: the word agrees with the attempts used.
    const one = quiz.used <= 1;
    const attempts = quiz.allowed === null
        ? (one ? __(':used attempt', { used: quiz.used }) : __(':used attempts', { used: quiz.used }))
        : (one ? __(':used of :allowed attempt', { used: quiz.used, allowed: quiz.allowed }) : __(':used of :allowed attempts', { used: quiz.used, allowed: quiz.allowed }));
    return (
        <li className="flex flex-wrap items-center gap-2 py-2 text-sm">
            {/* On a phone the title has the whole line, the score and the badges go under it. */}
            <span className="min-w-0 basis-full break-words text-[var(--ds-text-primary)] sm:flex-1 sm:basis-auto sm:truncate">{quiz.title}</span>
            <span className="tabular-nums text-[var(--ds-text-secondary)]">{quiz.best_percent === null ? '—' : `${quiz.best_percent} %`} · {attempts}</span>
            {quiz.passed && <Badge variant="success">{__('Passed')}</Badge>}
            {quiz.blocked && <Badge variant="destructive">{__('Attempts spent')}</Badge>}
            {quiz.blocked && base && <Button size="sm" variant="outline" busy={busy} onClick={grant}><RotateCcw />{__('Grant one attempt')}</Button>}
        </li>
    );
}

/** A person: each course and path they follow, how far, by when, and the quizzes. */
function PersonDetail({ person, rows, teams, base, reload, onClose }) {
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent title={person.name} description={[person.email, ...person.teams.map((t) => teams[t])].filter(Boolean).join(' · ') || null} className="max-w-2xl">
                {rows.length === 0
                    ? <p className="text-sm text-[var(--ds-text-secondary)]">{__('Nothing begun nor assigned yet.')}</p>
                    : (
                        <ul className="grid gap-3" data-testid="person-detail">
                            {rows.map((row) => (
                                <li key={`${row.kind}:${row.id}`} className="grid gap-2 rounded-lg border border-[var(--ds-border)] p-3">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="min-w-0 basis-full break-words font-medium sm:flex-1 sm:basis-auto sm:truncate">{row.title}</span>
                                        {row.kind === 'path' && <Badge variant="outline">{__('Path')}</Badge>}
                                        <Status row={row} />
                                    </div>
                                    {row.assigned && <p className="flex flex-wrap gap-1.5"><DueBadges mandatory={row.mandatory} due={row.due_on} overdue={row.overdue} completed={row.completed} /></p>}
                                    <Progress done={row.done} total={row.total} />
                                    {row.quizzes.length > 0 && (
                                        <ul className="divide-y divide-[var(--ds-border)] border-t border-[var(--ds-border-divider)]">
                                            {row.quizzes.map((quiz) => <QuizLine key={quiz.lesson} quiz={quiz} person={person} base={base} reload={reload} />)}
                                        </ul>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
            </DialogContent>
        </Dialog>
    );
}

/** A course or a path: who follows it, and where each one stands. */
function ItemDetail({ item, rows, people, onClose }) {
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent title={item.title} description={item.kind === 'path' ? __('Path') : __('Course')} className="max-w-2xl">
                <ul className="divide-y divide-[var(--ds-border)]" data-testid="item-detail">
                    {rows.map((row) => (
                        <li key={row.user} className="grid gap-2 py-3 sm:grid-cols-[minmax(0,1fr)_12rem] sm:items-center">
                            <div className="grid min-w-0 gap-1">
                                <span className="truncate text-sm font-medium">{people[row.user]?.name}</span>
                                <span className="flex flex-wrap gap-1.5"><Status row={row} />{row.assigned && <DueBadges mandatory={row.mandatory} due={row.due_on} overdue={row.overdue} completed={row.completed} />}</span>
                            </div>
                            <Progress done={row.done} total={row.total} />
                        </li>
                    ))}
                </ul>
            </DialogContent>
        </Dialog>
    );
}

/** « 3 in progress · 1 finished · 1 late », the late in red. */
function Counts({ rows }) {
    const finished = rows.filter((r) => r.completed).length;
    const late = rows.filter((r) => r.overdue).length;
    const going = rows.filter((r) => !r.completed && !r.overdue && r.started).length;
    return (
        <span className="flex flex-wrap items-center gap-1.5">
            {going > 0 && <Badge variant="outline">{__(':n in progress', { n: going })}</Badge>}
            {finished > 0 && <Badge variant="success">{finished === 1 ? __('1 finished') : __(':n finished', { n: finished })}</Badge>}
            {late > 0 && <Badge variant="destructive">{__(':n late', { n: late })}</Badge>}
            {rows.length > 0 && going + finished + late === 0 && <Badge variant="outline">{__('Not started')}</Badge>}
        </span>
    );
}

export function TrackingPanel({ data, error, loading, reload, base }) {
    const report = data?.data;
    return (
        <>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {report && <TrackingReport report={report} base={base} reload={reload} />}
        </>
    );
}

/** Who follows what, for who builds and assigns the courses (lot 6, palier 4). */
export function Tracking() {
    const { role, leads, workspace } = useSession();
    // Who builds the courses follows the company; a member marked lead, their teams (lot 6, palier 7, PR 4).
    const allowed = canFollow(role, leads);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/tracking`) : null), `${workspace.id}:${allowed ? '1' : '0'}`);

    if (!allowed) {
        return <><PageHeader title={__('Tracking')} /><Forbidden /></>;
    }
    const report = data?.data;

    return (
        <>
            <PageHeader title={__('Tracking')} description={report?.scope === 'teams' ? __('Your teams: who has begun, who has finished, who is late, and how the quizzes went.') : __('Who has begun, who has finished, who is late, and how the quizzes went.')}>
                <Button variant="outline" asChild>
                    <a href={`${base}/tracking/export`} download><Download />{__('Export as CSV')}</a>
                </Button>
            </PageHeader>
            <TrackingPanel data={data} error={error} loading={loading} reload={reload} base={base} />
        </>
    );
}

/**
 * The report itself: the teams, the figures, the people, the courses, the paths and the reminders. Without a base,
 * read only: the support of the platform reads it (lot 6, palier 7, PR 6) and grants nothing.
 */
export function TrackingReport({ report, base = null, reload = () => {} }) {
    const [team, setTeam] = useState(ALL);
    const [tab, setTab] = useState('people');
    const [open, setOpen] = useState(null);
    const list = useListTools({ text: (p) => `${p.name ?? p.title} ${p.email ?? ''}`, placeholder: 'Rechercher une personne, une formation, un parcours', testId: 'tracking-tools' });
    const teams = Object.fromEntries(report.teams.map((t) => [t.id, t.name]));
    const people = report.people.filter((p) => team === ALL || p.teams.includes(team));
    const byId = Object.fromEntries(people.map((p) => [p.id, p]));
    const rows = report.rows.filter((r) => byId[r.user]);
    const reminders = (report.reminders ?? []).filter((r) => team === ALL || byId[r.user]);
    const items = Object.values(rows.reduce((all, r) => {
        const key = `${r.kind}:${r.id}`;
        (all[key] ??= { key, kind: r.kind, id: r.id, title: r.title, rows: [] }).rows.push(r);
        return all;
    }, {})).sort((a, b) => a.title.localeCompare(b.title));
    const tabs = [
        { key: 'people', label: __('People'), count: people.length },
        { key: 'course', label: __('Courses'), count: items.filter((i) => i.kind === 'course').length },
        { key: 'path', label: __('Paths'), count: items.filter((i) => i.kind === 'path').length },
        { key: 'reminders', label: __('Reminders sent'), count: reminders.length },
    ];
    const tiles = [
        [__('People followed'), new Set(rows.map((r) => r.user)).size],
        [__('In progress'), rows.filter((r) => r.started && !r.completed).length],
        [__('Finished'), rows.filter((r) => r.completed).length],
        [__('Late'), rows.filter((r) => r.overdue).length, true],
    ];

    return (
        <>
            <div className="grid min-w-0 grid-cols-1 gap-6">
                <div className="flex flex-wrap items-center gap-3">
                    <Select
                        className="w-full sm:w-64"
                        aria-label={__('Team')}
                        value={team}
                        onValueChange={setTeam}
                        options={[{ value: ALL, label: __('Every team') }, ...report.teams.map((t) => ({ value: t.id, label: t.name }))]}
                    />
                    {tab !== 'reminders' && list.tools(tab === 'people' ? people.length : items.filter((i) => i.kind === tab).length)}
                </div>
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {tiles.map(([label, n, alarm]) => (
                        <Card key={label} className="grid gap-1 p-4">
                            <span className="text-xs text-[var(--ds-text-secondary)]">{label}</span>
                            <span className={cn('text-2xl font-semibold tabular-nums', alarm && n > 0 && 'text-[var(--ds-danger)]')}>{n}</span>
                        </Card>
                    ))}
                </div>
                <div className="min-w-0">
                    {/* Four tabs: on a phone they scroll, the page stays its width. */}
                    <div className="relative mb-4">
                        <div role="tablist" aria-label={__('Tracking')} className="no-scrollbar flex gap-1 overflow-x-auto border-b border-[var(--ds-border-divider)]">
                            {tabs.map((t) => (
                                <button
                                    key={t.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={tab === t.key}
                                    onClick={(e) => {
                                        setTab(t.key);
                                        e.currentTarget.scrollIntoView({ inline: 'nearest', block: 'nearest' });
                                    }}
                                    className={cn(
                                        'hit shrink-0 whitespace-nowrap border-b-2 px-3 py-2 text-sm transition-colors duration-150',
                                        tab === t.key ? 'border-[var(--ds-brand)] font-medium text-[var(--ds-text-primary)]' : 'border-transparent text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    {t.label} <span className="tabular-nums text-[var(--ds-text-muted)]">{t.count}</span>
                                </button>
                            ))}
                        </div>
                    </div>
                    {tab === 'people' && (people.length === 0
                        ? <EmptyState icon={ChartNoAxesColumn} title={__('Nobody in this team')} action={base && <NextStep to="/app/teams" variant="outline">Voir les équipes</NextStep>}>{__('Add people to the team, or choose every team.')}</EmptyState>
                        : (
                            <Card>
                                <ul className="divide-y divide-[var(--ds-border)]" data-testid="tracking-people">
                                    {list.apply(people).map((person) => {
                                        const mine = rows.filter((r) => r.user === person.id);
                                        return (
                                            <li key={person.id}>
                                                <button type="button" onClick={() => setOpen({ person })} className="flex w-full flex-col gap-2 p-4 text-left transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] sm:flex-row sm:items-center">
                                                    <span className="grid min-w-0 flex-1 gap-0.5">
                                                        <span className="truncate text-sm font-medium">{person.name}</span>
                                                        <span className="truncate text-xs text-[var(--ds-text-secondary)]">{[person.email, ...person.teams.map((t) => teams[t])].filter(Boolean).join(' · ') || '—'}</span>
                                                    </span>
                                                    {mine.length === 0 ? <span className="text-xs text-[var(--ds-text-muted)]">{__('Nothing begun nor assigned yet.')}</span> : <Counts rows={mine} />}
                                                </button>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </Card>
                        ))}
                    {tab === 'reminders' && (reminders.length === 0
                        ? <EmptyState icon={ChartNoAxesColumn} title={__('No reminder sent')} action={<NextStep to="/app/assignments" variant="outline">Voir les attributions</NextStep>}>{__('The reminders of the mandatory assignments, sent before and after the due date, appear here.')}</EmptyState>
                        : (
                            <Card>
                                <ul className="divide-y divide-[var(--ds-border)]" data-testid="tracking-reminders">
                                    {reminders.map((r) => (
                                        <li key={r.id} className="grid gap-0.5 p-4 text-sm">
                                            <span className="flex flex-wrap items-center gap-x-2">
                                                <span className="font-medium">{r.name}</span>
                                                {r.failed && <span className="text-xs text-[var(--ds-danger)]">{__('Not delivered')}</span>}
                                            </span>
                                            <span className="text-xs text-[var(--ds-text-secondary)]">
                                                {r.title} · {r.moment === 'before'
                                                    ? (r.days === 1 ? __('1 day before the due date') : __(':n days before the due date', { n: r.days }))
                                                    : (r.days === 1 ? __('1 day after the due date') : __(':n days after the due date', { n: r.days }))} · {dateOf(r.sent_at)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </Card>
                        ))}
                    {tab !== 'people' && tab !== 'reminders' && (items.filter((i) => i.kind === tab).length === 0
                        ? <EmptyState icon={ChartNoAxesColumn} title={tab === 'path' ? __('No path followed yet') : __('No course followed yet')} action={<NextStep to="/app/assignments">Attribuer une formation</NextStep>}>{__('What people begin, or what is assigned to them, appears here.')}</EmptyState>
                        : (
                            <Card>
                                <ul className="divide-y divide-[var(--ds-border)]" data-testid="tracking-items">
                                    {list.apply(items.filter((i) => i.kind === tab)).map((item) => (
                                        <li key={item.key}>
                                            <button type="button" onClick={() => setOpen({ item })} className="flex w-full flex-col gap-2 p-4 text-left transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] sm:flex-row sm:items-center">
                                                <span className="grid min-w-0 flex-1 gap-0.5">
                                                    <span className="truncate text-sm font-medium">{item.title}</span>
                                                    <span className="text-xs text-[var(--ds-text-secondary)]">{item.rows.length === 1 ? __('1 person') : __(':count people', { count: item.rows.length })}</span>
                                                </span>
                                                <Counts rows={item.rows} />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            </Card>
                        ))}
                </div>
            </div>
            {open?.person && (
                <PersonDetail person={open.person} rows={rows.filter((r) => r.user === open.person.id)} teams={teams} base={base} reload={reload} onClose={() => setOpen(null)} />
            )}
            {open?.item && <ItemDetail item={open.item} rows={open.item.rows} people={byId} onClose={() => setOpen(null)} />}
        </>
    );
}
