import { useState } from 'react';
import { IconCalendarTime as CalendarClock, IconPencil as Pencil, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, DateField, EmptyState, Forbidden, FormError, LoadError, Loading, PageHeader, useListTools } from '../common';
import { api, canFollow, canSeeTeams, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { longDay } from '../ui/date-picker';
import { Switch } from '../ui/switch';

/** « 31 décembre 2026 », from « 2026-12-31 »: a day, whatever the time zone. */
export const dayOf = (day) => longDay(day) || '—';

const today = () => new Date().toLocaleDateString('sv');

/** « 31 déc. 2026 » compact form so due badges never overflow narrow cards. */
const shortDayOf = (day) => {
    if (!day) return '—';
    const parts = String(day).split('-').map(Number);
    if (parts.length !== 3 || parts.some(Number.isNaN)) return dayOf(day);
    return new Intl.DateTimeFormat(document.documentElement.lang || 'fr-FR', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(parts[0], parts[1] - 1, parts[2])));
};

/** Mandatory with its due date, or advised: the two badges every list shows. */
export function DueBadges({ mandatory, due, overdue = false, completed = false }) {
    const label = due ? (overdue ? __('Late since :date', { date: shortDayOf(due) }) : __('By :date', { date: shortDayOf(due) })) : '';
    return (
        <>
            <Badge variant={mandatory ? 'default' : 'outline'}>
                <span className="truncate">{mandatory ? __('Mandatory') : __('Advised')}</span>
            </Badge>
            {due && !completed && (
                <Badge variant={overdue ? 'destructive' : 'outline'}>
                    <CalendarClock className="size-3 shrink-0" aria-hidden />
                    <span className="min-w-0 truncate">{label}</span>
                </Badge>
            )}
        </>
    );
}

/** The due date and the kind: a day not past, mandatory needs one. */
function Plan({ submission, due = '', mandatory: initial = true }) {
    const [mandatory, setMandatory] = useState(initial);
    return (
        <>
            <div className="flex items-center justify-between gap-4 rounded-lg border border-[var(--ds-border)] px-4 py-3">
                <span className="grid gap-0.5">
                    <Label htmlFor="mandatory">{__('Mandatory')}</Label>
                    <span className="text-xs text-[var(--ds-text-secondary)]">{__('A due date, reminders, and late once passed. Off: advised, in « To do » without reminders.')}</span>
                </span>
                <Switch id="mandatory" checked={mandatory} onCheckedChange={setMandatory} />
                <input type="hidden" name="mandatory" value={mandatory ? '1' : ''} />
            </div>
            <DateField label={mandatory ? __('Due date') : __('Due date (optional)')} name="due_on" defaultValue={due} min={today()} clearable={!mandatory} error={submission.error} />
        </>
    );
}

const plan = ({ due_on, mandatory }) => ({ due_on: due_on || null, mandatory: mandatory === '1' });

export function CreateAssignment({ base, reload, whole }) {
    const [open, setOpen] = useState(false);
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button onClick={() => setOpen(true)}>{__('New assignment')}</Button>
            <DialogContent title={__('New assignment')} description={whole ? __('A published course or path, to a person, a team or the whole company.') : __('A published course or path, to one of your teams or one of its members.')}>
                {/* Inside the window: closed, its choices and its error go with it; opened again, it starts afresh. */}
                <NewAssignmentForm base={base} whole={whole} done={() => { setOpen(false); reload(); }} />
            </DialogContent>
        </Dialog>
    );
}

function NewAssignmentForm({ base, whole, done }) {
    const [what, setWhat] = useState('');
    const [target, setTarget] = useState('team');
    const [who, setWho] = useState('');
    // What may be assigned, and to whom: the whole company, or the teams a lead leads (lot 6, palier 7, PR 4).
    const { data } = useResource(() => api('GET', `${base}/assignments/choices`), base);
    const choices = data?.data;
    const items = (choices?.items ?? []).map((i) => ({ value: `${i.kind}:${i.id}`, label: i.kind === 'path' ? __('Path: :title', { title: i.title }) : i.title }));
    const people = target === 'team'
        ? (choices?.teams ?? []).map((t) => ({ value: t.id, label: t.name }))
        // Their e-mail is shown to those who manage the members only.
        : (choices?.people ?? []).map((u) => ({ value: u.id, label: u.email ? `${u.name} · ${u.email}` : u.name }));

    const submission = useSubmit(async (values) => {
        const [kind, id] = what.split(':');
        await api('POST', `${base}/assignments`, {
            [kind]: id,
            target,
            ...(target === 'team' ? { team: who } : target === 'user' ? { user: who } : {}),
            ...plan(values),
        });
        toast.success(__('Assigned: the people are enrolled and told.'));
        done();
    });

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            <FormError submission={submission} fields={['due_on']} />
            <div className="grid gap-1.5">
                <Label>{__('What to follow')}</Label>
                <Select aria-label={__('What to follow')} value={what} onValueChange={setWhat} placeholder={data ? __('Choose a course or a path') : __('Loading')} options={items} />
            </div>
            <div className="grid gap-1.5">
                <Label>{__('To whom')}</Label>
                <Select
                    aria-label={__('To whom')}
                    value={target}
                    onValueChange={(value) => { setTarget(value); setWho(''); }}
                    options={[{ value: 'team', label: __('A team') }, { value: 'user', label: __('A person') }, whole && { value: 'company', label: __('The whole company') }].filter(Boolean)}
                />
                {target !== 'company' && (
                    <Select aria-label={target === 'team' ? __('Team') : __('Person')} value={who} onValueChange={setWho} placeholder={target === 'team' ? __('Choose a team') : __('Choose a person')} options={people} />
                )}
            </div>
            <Plan submission={submission} />
            <Button type="submit" busy={submission.busy} disabled={!what || (target !== 'company' && !who)} className="justify-self-end">{__('Assign')}</Button>
        </form>
    );
}

function EditAssignment({ base, assignment, reload }) {
    const [open, setOpen] = useState(false);
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="ghost" size="icon" aria-label={__('Change the due date of :title', { title: assignment.item.title })} onClick={() => setOpen(true)}><Pencil /></Button>
            <DialogContent title={assignment.item.title} description={__('Its due date and its kind, for everyone it reaches.')}>
                <EditAssignmentForm base={base} assignment={assignment} done={() => { setOpen(false); reload(); }} />
            </DialogContent>
        </Dialog>
    );
}

function EditAssignmentForm({ base, assignment, done }) {
    const submission = useSubmit(async (values) => {
        await api('PATCH', `${base}/assignments/${assignment.id}`, plan(values));
        toast.success(__('Assignment changed.'));
        done();
    });
    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            <FormError submission={submission} fields={['due_on']} />
            <Plan submission={submission} due={assignment.due_on ?? ''} mandatory={assignment.mandatory} />
            <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Save')}</Button>
        </form>
    );
}

const targetOf = (a) => (a.target === 'company'
    ? __('The whole company')
    : a.target === 'team' ? __('Team :name', { name: a.team?.name ?? '' }) : a.user?.name ?? '—');

export function AssignmentsPanel({ data, error, loading, reload, base, action = null }) {
    const all = data?.data ?? [];
    const list = useListTools({ text: (a) => `${a.item.title} ${targetOf(a)}`, title: (a) => a.item.title, placeholder: 'Rechercher une formation, une personne, une équipe', testId: 'assignments-tools' });
    const assignments = list.apply(all);

    return (
        <>
            {list.tools(all.length)}
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {all.length > 0 && assignments.length === 0 && <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
            {data && all.length === 0 && (
                <EmptyState icon={CalendarClock} title={__('Nothing assigned yet')} action={action}>
                    {__('Give a published course or path to a person, a team or the whole company: it appears in their « To do ».')}
                </EmptyState>
            )}
            {assignments.length > 0 && (
                <Card>
                    <ul className="divide-y divide-[var(--ds-border)]" data-testid="assignments">
                        {assignments.map((a) => (
                            <li key={a.id} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                                <div className="grid min-w-0 flex-1 gap-1">
                                    <p className="truncate text-sm font-medium">{a.item.title}</p>
                                    <p className="truncate text-sm text-[var(--ds-text-secondary)]">
                                        {a.item.kind === 'path' ? __('Path') : __('Course')} · {targetOf(a)} · {a.people === 1 ? __('1 person') : __(':count people', { count: a.people })}
                                    </p>
                                    <p className="flex flex-wrap items-center gap-1.5"><DueBadges mandatory={a.mandatory} due={a.due_on} /></p>
                                </div>
                                <div className="flex items-center gap-1">
                                    <EditAssignment base={base} assignment={a} reload={reload} />
                                    <ConfirmDialog
                                        trigger={<Button variant="ghost" size="icon" aria-label={__('Withdraw :title', { title: a.item.title })}><Trash2 /></Button>}
                                        title={__('Withdraw this assignment?')}
                                        description={__('It leaves the « To do » of the people it reaches. What they have learnt stays.')}
                                        confirm={__('Withdraw')}
                                        onConfirm={async () => {
                                            try {
                                                await api('DELETE', `${base}/assignments/${a.id}`);
                                                reload();
                                            } catch (e) {
                                                toast.error(humanError(e));
                                            }
                                        }}
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
        </>
    );
}

/** The assignments of the company, for who builds the courses (lot 6, palier 4). */
export function Assignments() {
    const { role, leads, workspace } = useSession();
    const allowed = canFollow(role, leads);
    // A learner marked lead assigns to their teams only.
    const whole = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/assignments`) : null), `${workspace.id}:${allowed ? '1' : '0'}`);

    if (!allowed) {
        return <><PageHeader title={__('Assignments')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Assignments')} description={whole ? __('Who follows what, and by when. A team’s assignment follows its members.') : __('What your teams follow, and by when. A team’s assignment follows its members.')}>
                <CreateAssignment base={base} whole={whole} reload={reload} />
            </PageHeader>
            <AssignmentsPanel data={data} error={error} loading={loading} reload={reload} base={base} action={<CreateAssignment base={base} whole={whole} reload={reload} />} />
        </>
    );
}
