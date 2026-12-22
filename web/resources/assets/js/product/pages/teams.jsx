import { useEffect, useState } from 'react';
import { IconChevronRight as ChevronRight, IconShield as Shield, IconTrash as Trash2, IconUsersGroup as UsersRound } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, FormError, useListTools } from '../common';
import { api, humanError, useSubmit } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import { Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';

export function CreateTeam({ workspace, reload }) {
    const [open, setOpen] = useState(false);
    const submission = useSubmit(async ({ name }) => {
        await api('POST', `/api/workspaces/${workspace.id}/teams`, { name });
        await reload();
        setOpen(false);
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button onClick={() => setOpen(true)}>{__('New team')}</Button>
            <DialogContent title={__('New team')} description={__('A team groups the people who train together.')}>
                <form className="grid gap-4" onSubmit={submission.submit}>
                    <FormError submission={submission} fields={['name']} />
                    <Field label={__('Team name')} name="name" required maxLength={50} autoFocus error={submission.error?.code === 'team_name_taken' ? { ...submission.error, param: 'name' } : submission.error} />
                    <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Create the team')}</Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function TeamPanel({ team, people, editable, workspace, reload, close }) {
    const [choice, setChoice] = useState('');
    const path = `/api/workspaces/${workspace.id}/teams/${team.id}`;
    const rename = useSubmit(async ({ name }) => {
        await api('PATCH', path, { name });
        await reload();
        toast.success(__('Team saved.'));
    });
    const add = useSubmit(async () => {
        await api('POST', `${path}/members`, { user_id: choice });
        setChoice('');
        await reload();
    });
    const candidates = people.filter((person) => !team.members.some((member) => member.id === person.id));

    return (
        <div className="grid gap-6 p-6 pt-10">
            {editable
                ? (
                    <form className="grid gap-3" onSubmit={rename.submit}>
                        <FormError submission={rename} fields={['name']} />
                        <Field label={__('Team name')} name="name" key={team.name} defaultValue={team.name} required maxLength={50} error={rename.error} />
                        <Button type="submit" variant="outline" size="sm" busy={rename.busy} className="justify-self-start">{__('Rename')}</Button>
                    </form>
                )
                : <h2 className="text-xl font-semibold">{team.name}</h2>}

            <section>
                <h3 className="mb-2 font-sans text-sm font-semibold">{__('Members (:count)', { count: team.members.length })}</h3>
                {team.members.length === 0
                    ? <p className="text-sm text-[var(--ds-text-secondary)]">{__('Nobody in this team yet.')}</p>
                    : (
                        <ul className="divide-y divide-[var(--ds-border)] rounded-md border border-[var(--ds-border)]">
                            {team.members.map((member) => (
                                <li key={member.id} className="flex items-center justify-between gap-2 px-3 py-1.5 text-sm">
                                    <span className="min-w-0 flex-1 truncate">{member.name}</span>
                                    {/* The lead of the team follows it and assigns to it, keeping their role (lot 6, palier 7, PR 4). */}
                                    {editable
                                        ? (
                                            <label className="flex shrink-0 items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                                {__('Lead')}
                                                <Switch
                                                    checked={(team.leads ?? []).includes(member.id)}
                                                    aria-label={__(':name leads the team', { name: member.name })}
                                                    onCheckedChange={async (lead) => {
                                                        try {
                                                            await api('PUT', `${path}/members/${member.id}/lead`, { lead });
                                                            await reload();
                                                            toast.success(lead ? __(':name now follows the team and assigns to it.', { name: member.name }) : __(':name no longer leads the team.', { name: member.name }));
                                                        } catch (error) {
                                                            toast.error(humanError(error));
                                                        }
                                                    }}
                                                />
                                            </label>
                                        )
                                        : (team.leads ?? []).includes(member.id) && <Badge>{__('Lead')}</Badge>}
                                    {editable && (
                                        <Button
                                            variant="ghost"
                                            size="icon-sm"
                                            aria-label={__('Remove :name', { name: member.name })}
                                            onClick={async () => {
                                                try {
                                                    await api('DELETE', `${path}/members/${member.id}`);
                                                    await reload();
                                                } catch (error) {
                                                    toast.error(humanError(error));
                                                }
                                            }}
                                        >
                                            <Trash2 />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
            </section>

            {editable && (
                <section className="grid gap-2">
                    <Label htmlFor="team-add">{__('Add a member')}</Label>
                    {candidates.length === 0
                        ? <p className="text-sm text-[var(--ds-text-secondary)]">{__('Everyone in the company is already in this team.')}</p>
                        : (
                            <div className="flex gap-2">
                                <Select
                                    id="team-add"
                                    value={choice}
                                    onValueChange={setChoice}
                                    placeholder={__('Choose a person')}
                                    options={candidates.map((person) => ({ value: person.id, label: person.name }))}
                                />
                                <Button variant="outline" disabled={!choice} busy={add.busy} onClick={() => add.submit()}>{__('Add')}</Button>
                            </div>
                        )}
                    <FormError submission={add} />
                </section>
            )}

            {editable && (
                <ConfirmDialog
                    trigger={<Button variant="outline" className="justify-self-start text-[var(--ds-danger)]">{__('Delete the team')}</Button>}
                    title={__('Delete :name?', { name: team.name })}
                    description={__('Its members stay in the company.')}
                    confirm={__('Delete')}
                    onConfirm={async () => {
                        await api('DELETE', path);
                        close();
                        await reload();
                    }}
                />
            )}
        </div>
    );
}

/** Teams list and detail sheet, embedded inside the unified Members & teams hub. */
export function TeamsPanel({ teams, people, editable, workspace, reload, initialTeamId = null, onInitialTeamConsumed }) {
    const [selected, setSelected] = useState(initialTeamId);
    const list = useListTools({ text: (t) => `${t.name} ${t.members.map((m) => m.name).join(' ')}`, placeholder: 'Rechercher une équipe ou une personne', testId: 'teams-tools' });
    const found = list.apply(teams);

    useEffect(() => {
        if (initialTeamId) {
            setSelected(initialTeamId);
            onInitialTeamConsumed?.();
        }
    }, [initialTeamId, onInitialTeamConsumed]);

    const team = teams.find((candidate) => candidate.id === selected);

    return (
        <>
            {teams.length === 0 ? (
                <EmptyState icon={UsersRound} title={__('No team yet')} action={editable && <CreateTeam workspace={workspace} reload={reload} />}>
                    {editable
                        ? __('Create a first team, for example Accounting or Sales.')
                        : __('The teams of your company will appear here.')}
                </EmptyState>
            ) : (
                <div className="grid gap-3">
                {list.tools(teams.length)}
                {found.length === 0 && <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
                <Card className={found.length === 0 ? 'hidden' : undefined}>
                    <ul className="divide-y divide-[var(--ds-border)]" data-testid="teams">
                        {found.map((item) => {
                            const leads = item.members.filter((m) => (item.leads ?? []).includes(m.id));
                            return (
                                <li key={item.id}>
                                    <button
                                        type="button"
                                        onClick={() => setSelected(item.id)}
                                        className="flex w-full items-center gap-3 p-4 text-left transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                                    >
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-sm font-medium">{item.name}</span>
                                            {leads.length > 0 && (
                                                <span className="mt-0.5 inline-flex items-center gap-1 text-xs text-[var(--ds-text-muted)]">
                                                    <Shield className="size-3 shrink-0" aria-hidden />
                                                    <span className="truncate">{__('Lead')}: {leads.map((l) => l.name).join(', ')}</span>
                                                </span>
                                            )}
                                        </span>
                                        <span className="shrink-0 text-sm text-[var(--ds-text-secondary)]">
                                            {item.members.length === 1 ? __('1 member') : __(':count members', { count: item.members.length })}
                                        </span>
                                        <ChevronRight className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </Card>
                </div>
            )}
            <Dialog open={Boolean(team)} onOpenChange={(open) => !open && setSelected(null)}>
                {team && (
                    <SheetContent side="right" title={team.name}>
                        <TeamPanel team={team} people={people} editable={editable} workspace={workspace} reload={reload} close={() => setSelected(null)} />
                    </SheetContent>
                )}
            </Dialog>
        </>
    );
}
