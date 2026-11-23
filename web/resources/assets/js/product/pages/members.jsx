import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Check, CircleX, LoaderCircle, Mail, Trash2, Users } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, dateOf, humanError, roleLabels, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Label, Textarea } from '../ui/input';
import { Alert, Badge, Card, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';

/** Roles the actor can give: strictly below their own, as the server enforces. */
const assignable = (role) => (role === 'owner' ? ['admin', 'creator', 'learner'] : ['creator', 'learner'])
    .map((value) => ({ value, label: roleLabels()[value] }));

function Member({ member, company, me, role, reload }) {
    const owner = member.id === company.owner.id;
    const mine = member.id === me.id;
    const editable = !owner && !mine && (role === 'owner' || member.role !== 'admin');

    const change = async (next) => {
        try {
            await api('PATCH', `/api/workspaces/${company.id}/users/${member.id}`, { role: next });
            await reload();
            toast.success(__('Role changed.'));
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <li className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
            <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{member.name}{mine && <span className="text-muted-foreground"> ({__('you')})</span>}</p>
                <p className="truncate text-sm text-muted-foreground">{member.email}</p>
                {/* As Claude Team: the role says the seat it takes. */}
                <p className="text-xs text-muted-foreground">{owner || member.role !== 'learner' ? __('Creator seat') : __('Learner seat')}</p>
            </div>
            <div className="flex items-center gap-2">
                {editable
                    ? (
                        <Select
                            aria-label={__('Role of :name', { name: member.name })}
                            className="h-9 sm:w-44"
                            value={member.role}
                            onValueChange={change}
                            options={assignable(role)}
                        />
                    )
                    : <Badge variant="outline">{roleLabels()[owner ? 'owner' : member.role]}</Badge>}
                {editable && (
                    <ConfirmDialog
                        trigger={<Button variant="ghost" size="icon" aria-label={__('Remove :name', { name: member.name })}><Trash2 /></Button>}
                        title={__('Remove :name?', { name: member.name })}
                        description={__('This person loses access to the company at once.')}
                        confirm={__('Remove')}
                        onConfirm={async () => {
                            await api('DELETE', `/api/workspaces/${company.id}/users/${member.id}`);
                            await reload();
                        }}
                    />
                )}
            </div>
        </li>
    );
}

export function Members() {
    const { user, role, workspace } = useSession();
    const { data: company, error, loading, reload } = useResource(
        () => (canManage(role) ? api('GET', `/api/workspaces/${workspace.id}`) : null),
        workspace.id,
    );

    if (!canManage(role)) {
        return <><PageHeader title={__('Members')} /><Forbidden /></>;
    }

    const members = company
        ? [{ ...company.owner, email: company.owner.id === user.id ? user.email : company.owner.email, role: 'owner' }, ...company.users.filter((member) => member.id !== company.owner.id)]
        : [];

    return (
        <>
            <PageHeader title={__('Members')} description={!company ? null : members.length === 1 ? __('1 person in :company.', { company: company.name }) : __(':count people in :company.', { count: members.length, company: company.name })}>
                <Button asChild><Link to="/app/invitations">{__('Invite')}</Link></Button>
            </PageHeader>
            {loading && !company && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {company && members.length === 1 && company.invitations.length === 0 && (
                <div className="mb-4">
                    <EmptyState icon={Users} title={__('You are alone for now')} action={<Button asChild variant="outline"><Link to="/app/invitations">{__('Invite your colleagues')}</Link></Button>}>
                        {__('Invite the people to train: each one gets a link by e-mail.')}
                    </EmptyState>
                </div>
            )}
            {company && (
                <Card>
                    <ul className="divide-y divide-border">
                        {members.map((member) => (
                            <Member key={member.id} member={member} company={company} me={user} role={role} reload={reload} />
                        ))}
                    </ul>
                </Card>
            )}
        </>
    );
}

const addressesIn = (text) => [...new Set(text.split(/[\s,;]+/).map((word) => word.trim().toLowerCase()).filter(Boolean))];

function Result({ line }) {
    return (
        <li className="flex items-start gap-2 px-3 py-2 text-sm">
            {line.state === 'pending' && <LoaderCircle className="mt-0.5 size-4 shrink-0 animate-spin text-muted-foreground" aria-hidden />}
            {line.state === 'sent' && <Check className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />}
            {line.state === 'refused' && <CircleX className="mt-0.5 size-4 shrink-0 text-destructive" aria-hidden />}
            <div className="min-w-0">
                <p className="break-all font-medium">{line.email}</p>
                <p className={line.state === 'refused' ? 'text-destructive' : 'text-muted-foreground'}>
                    {line.state === 'pending' ? __('Sending…') : line.state === 'sent' ? __('Invitation sent') : line.reason}
                </p>
            </div>
        </li>
    );
}

function BatchInvite({ company, role, reload }) {
    const [text, setText] = useState('');
    const [invitedAs, setInvitedAs] = useState('learner');
    const [lines, setLines] = useState([]);
    const [busy, setBusy] = useState(false);
    const addresses = addressesIn(text);

    const update = (index, change) => setLines((all) => all.map((line, i) => (i === index ? { ...line, ...change } : line)));

    const send = async (event) => {
        event.preventDefault();
        setBusy(true);
        setLines(addresses.map((email) => ({ email, state: 'pending' })));

        // One at a time: the plan's limit is checked against each answer.
        for (const [index, email] of addresses.entries()) {
            if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
                update(index, { state: 'refused', reason: __('This is not a valid e-mail address.') });
                continue;
            }
            try {
                await api('POST', `/api/workspaces/${company.id}/invitations`, { email, role: invitedAs });
                update(index, { state: 'sent' });
            } catch (error) {
                update(index, {
                    state: 'refused',
                    reason: error.param === 'email' && !error.code ? __('This is not a valid e-mail address.') : humanError(error),
                });
            }
        }

        setBusy(false);
        setText('');
        await reload();
    };

    const sent = lines.filter((line) => line.state === 'sent').length;
    const refused = lines.filter((line) => line.state === 'refused').length;

    return (
        <Card className="p-5 sm:p-6">
            <form className="grid gap-4" onSubmit={send}>
                <div className="grid gap-1.5">
                    <Label htmlFor="addresses">{__('E-mail addresses')}</Label>
                    <Textarea
                        id="addresses"
                        value={text}
                        onChange={(event) => setText(event.target.value)}
                        placeholder={__('Paste one or more addresses, separated by a line break, a comma or a space.')}
                        disabled={busy}
                    />
                </div>
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div className="grid gap-1.5 sm:w-56">
                        <Label htmlFor="invite-role">{__('Role')}</Label>
                        <Select id="invite-role" value={invitedAs} onValueChange={setInvitedAs} disabled={busy} options={assignable(role)} />
                    </div>
                    <Button type="submit" busy={busy} disabled={addresses.length === 0}>
                        {addresses.length > 1 ? __('Send :count invitations', { count: addresses.length }) : __('Send the invitation')}
                    </Button>
                </div>
            </form>
            {lines.length > 0 && (
                <div className="mt-5" aria-live="polite">
                    <p className="mb-2 text-sm font-medium" data-testid="invite-summary">
                        {[
                            // In French, 0 and 1 take the singular.
                            sent <= 1 ? __(':n invitation sent', { n: sent }) : __(':n invitations sent', { n: sent }),
                            refused > 0 && (refused === 1 ? __('1 address refused') : __(':n addresses refused', { n: refused })),
                        ].filter(Boolean).join(' · ')}
                    </p>
                    <ul className="divide-y divide-border rounded-md border border-border">
                        {lines.map((line) => <Result key={line.email} line={line} />)}
                    </ul>
                </div>
            )}
        </Card>
    );
}

export function Invitations() {
    const { role, workspace } = useSession();
    const { data: company, error, loading, reload } = useResource(
        () => (canManage(role) ? api('GET', `/api/workspaces/${workspace.id}`) : null),
        workspace.id,
    );

    if (!canManage(role)) {
        return <><PageHeader title={__('Invitations')} /><Forbidden /></>;
    }

    const entitled = company?.subscription?.is_entitled;

    return (
        <>
            <PageHeader title={__('Invitations')} description={__('Each person receives a personal link, valid for 7 days.')} />
            {loading && !company && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {company && !entitled && (
                <Alert variant="warning" className="mb-4">
                    <Mail />
                    <span>
                        {__('Invitations open once the subscription is paid.')}{' '}
                        {role === 'owner' && <Link className={badgeLink} to="/app/billing/plans">{__('Choose a plan')}</Link>}
                    </span>
                </Alert>
            )}
            {company && entitled && <BatchInvite company={company} role={role} reload={reload} />}
            {company && (
                <section className="mt-8">
                    <h2 className="mb-3 text-lg font-semibold">{__('Pending')}</h2>
                    {company.invitations.length === 0
                        ? <p className="text-sm text-muted-foreground">{__('No invitation is pending.')}</p>
                        : (
                            <Card>
                                <ul className="divide-y divide-border" data-testid="pending-invitations">
                                    {company.invitations.map((invitation) => (
                                        <li key={invitation.id} className="flex items-center gap-3 p-4">
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">{invitation.email}</p>
                                                <p className="text-sm text-muted-foreground">
                                                    {roleLabels()[invitation.role]} · {invitation.is_expired
                                                        ? __('expired')
                                                        : __('valid until :date', { date: dateOf(invitation.expires_at) })}
                                                </p>
                                            </div>
                                            {entitled && invitation.is_expired && (
                                                <Button variant="outline" size="sm" onClick={async () => {
                                                    try {
                                                        await api('POST', `/api/workspaces/${company.id}/invitations`, { email: invitation.email, role: invitation.role });
                                                        await reload();
                                                    } catch (failure) {
                                                        toast.error(humanError(failure));
                                                    }
                                                }}>{__('Send again')}</Button>
                                            )}
                                            <ConfirmDialog
                                                trigger={<Button variant="ghost" size="icon" aria-label={__('Cancel the invitation of :email', { email: invitation.email })}><Trash2 /></Button>}
                                                title={__('Cancel this invitation?')}
                                                description={__('The link sent to :email will stop working.', { email: invitation.email })}
                                                confirm={__('Cancel the invitation')}
                                                onConfirm={async () => {
                                                    await api('DELETE', `/api/workspaces/${company.id}/invitations/${invitation.id}`);
                                                    await reload();
                                                }}
                                            />
                                        </li>
                                    ))}
                                </ul>
                            </Card>
                        )}
                </section>
            )}
        </>
    );
}
