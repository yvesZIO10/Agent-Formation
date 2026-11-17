import { useState } from 'react';
import { ChevronRight, Trash2, UsersRound } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, canSeeTeams, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import { Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';

function CreateTeam({ workspace, reload }) {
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
                    ? <p className="text-sm text-muted-foreground">{__('Nobody in this team yet.')}</p>
                    : (
                        <ul className="divide-y divide-border rounded-md border border-border">
                            {team.members.map((member) => (
                                <li key={member.id} className="flex items-center justify-between gap-2 px-3 py-1.5 text-sm">
                                    <span className="min-w-0 flex-1 truncate">{member.name}</span>
                                    {/* The lead of the team follows it and assigns to it, keeping their role (lot 6, palier 7, PR 4). */}
                                    {editable
                                        ? (
                                            <label className="flex shrink-0 items-center gap-2 text-xs text-label-2">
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
                                            size="icon"
                                            className="size-8"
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
                        ? <p className="text-sm text-muted-foreground">{__('Everyone in the company is already in this team.')}</p>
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
                    trigger={<Button variant="outline" className="justify-self-start text-destructive">{__('Delete the team')}</Button>}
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

export function Teams() {
    const { role, workspace } = useSession();
    const [selected, setSelected] = useState(null);
    const editable = canManage(role);
    const { data, error, loading, reload } = useResource(async () => {
        if (!canSeeTeams(role)) {
            return null;
        }
        const [teams, company] = await Promise.all([
            api('GET', `/api/workspaces/${workspace.id}/teams`),
            api('GET', `/api/workspaces/${workspace.id}`),
        ]);
        return { teams: teams.data, people: [company.owner, ...company.users.filter((user) => user.id !== company.owner.id)] };
    }, workspace.id);

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Teams')} /><Forbidden /></>;
    }

    const team = data?.teams.find((candidate) => candidate.id === selected);

    return (
        <>
            <PageHeader title={__('Teams')} description={__('Group people the way your company works.')}>
                {editable && <CreateTeam workspace={workspace} reload={reload} />}
            </PageHeader>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.teams.length === 0 && (
                <EmptyState icon={UsersRound} title={__('No team yet')}>
                    {editable
                        ? __('Create a first team, for example Accounting or Sales.')
                        : __('The teams of your company will appear here.')}
                </EmptyState>
            )}
            {data && data.teams.length > 0 && (
                <Card>
                    <ul className="divide-y divide-border" data-testid="teams">
                        {data.teams.map((item) => (
                            <li key={item.id}>
                                <button
                                    type="button"
                                    onClick={() => setSelected(item.id)}
                                    className="flex w-full items-center gap-3 p-4 text-left hover:bg-accent/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                >
                                    <span className="min-w-0 flex-1 truncate text-sm font-medium">{item.name}</span>
                                    <span className="text-sm text-muted-foreground">{item.members.length === 1 ? __('1 member') : __(':count members', { count: item.members.length })}</span>
                                    <ChevronRight className="size-4 text-muted-foreground" aria-hidden />
                                </button>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            <Dialog open={Boolean(team)} onOpenChange={(open) => !open && setSelected(null)}>
                {team && (
                    <SheetContent side="right" title={team.name}>
                        <TeamPanel team={team} people={data.people} editable={editable} workspace={workspace} reload={reload} close={() => setSelected(null)} />
                    </SheetContent>
                )}
            </Dialog>
        </>
    );
}
