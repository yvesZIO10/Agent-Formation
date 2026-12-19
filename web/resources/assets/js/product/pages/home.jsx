import { useState } from 'react';
import { Link, Navigate, useNavigate } from 'react-router-dom';
import { IconCheck as Check, IconChevronDown as ChevronDown, IconChevronUp as ChevronUp, IconCreditCard as CreditCard, IconMail as Mail, IconUsersGroup as UsersRound } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { Field, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, clearActiveView, cn, dateOf, roleLabels, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Badge, Card } from '../ui/misc';
import { LearningHome } from './learning';

function Step({ done, title, children, to, action, icon: Icon, disabled }) {
    return (
        <li className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:gap-4">
            <span className={cn('grid size-9 shrink-0 place-items-center rounded-full border [&_svg]:size-4', done ? 'border-transparent bg-primary text-primary-foreground' : 'border-input text-muted-foreground')}>
                {done ? <Check aria-label={__('Done')} /> : <Icon aria-hidden />}
            </span>
            <div className="min-w-0 flex-1">
                <h3 className="font-sans text-sm font-semibold">{title}</h3>
                <p className="text-sm text-muted-foreground">{children}</p>
            </div>
            {!disabled && <Button asChild size="sm" variant={done ? 'outline' : 'default'}><Link to={to}>{action}</Link></Button>}
        </li>
    );
}

function Setup({ workspace, role, whenDone = null }) {
    const [expanded, setExpanded] = useState(false);
    const { data, error, loading, reload } = useResource(() => Promise.all([
        api('GET', `/api/workspaces/${workspace.id}`),
        api('GET', `/api/workspaces/${workspace.id}/teams`),
    ]), `${workspace.id}:${role}`);

    if (loading) {
        return <Loading rows={3} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    const [company, teams] = data;
    const subscription = company.subscription;
    const people = company.users.length + company.invitations.length;
    const allDone = Boolean(subscription?.is_entitled && teams.data.length > 0 && people > 0);

    if (allDone && whenDone) {
        return whenDone;
    }
    if (allDone && !expanded) {
        return (
            <Card className="flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-testid="setup-complete-bar">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="grid size-7 shrink-0 place-items-center rounded-full bg-primary/10 text-primary">
                        <Check className="size-4" aria-hidden />
                    </span>
                    <p className="min-w-0 truncate text-sm text-label-2">
                        <span className="font-medium text-label-1">{__('Setup complete')}</span>
                        {' · '}
                        {subscription.plan.title}
                        {' · '}
                        {teams.data.length === 1 ? __('1 team created.') : __(':count teams created.', { count: teams.data.length })}
                    </p>
                </div>
                <Button type="button" variant="ghost" size="sm" onClick={() => setExpanded(true)}>
                    {__('Show details')}<ChevronDown className="size-3.5" aria-hidden />
                </Button>
            </Card>
        );
    }

    return (
        <div>
            <div className="mb-3 flex items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">{__('Getting started')}</h2>
                {allDone && (
                    <Button type="button" variant="ghost" size="sm" onClick={() => setExpanded(false)}>
                        {__('Hide')}<ChevronUp className="size-3.5" aria-hidden />
                    </Button>
                )}
            </div>
            <Card>
                <ol className="divide-y divide-border">
                    <Step
                        icon={CreditCard}
                        done={subscription?.is_entitled}
                        title={__('Choose a plan')}
                        to={subscription?.is_entitled ? '/app/billing' : '/app/billing/plans'}
                        action={subscription?.is_entitled ? __('See') : __('Choose')}
                        disabled={role !== 'owner'}
                    >
                        {subscription?.is_entitled
                            ? __(':plan, paid until :date.', { plan: subscription.plan.title, date: dateOf(subscription.paid_until) })
                            : role === 'owner'
                                ? __('Invitations open once the subscription is paid.')
                                : __('The owner of the company must take out a subscription before you can invite anyone.')}
                    </Step>
                    <Step icon={UsersRound} done={teams.data.length > 0} title={__('Create your teams')} to="/app/teams" action={teams.data.length ? __('See') : __('Create')}>
                        {teams.data.length === 1 ? __('1 team created.') : teams.data.length ? __(':count teams created.', { count: teams.data.length }) : __('Group people the way your company works: accounting, sales, support.')}
                    </Step>
                    <Step icon={Mail} done={people > 0} title={__('Invite your colleagues')} to="/app/invitations" action={__('Invite')} disabled={!subscription?.is_entitled}>
                        {people ? __('Members: :members. Pending invitations: :pending.', { members: company.users.length, pending: company.invitations.length }) : __('Paste a list of addresses: each person gets their own link.')}
                    </Step>
                </ol>
            </Card>
        </div>
    );
}

function CreateCompany() {
    const { reload } = useSession();
    const navigate = useNavigate();
    const submission = useSubmit(async ({ name }) => {
        await api('POST', '/api/workspaces', { name });
        clearActiveView();
        await reload();
        navigate('/app');
    });

    return (
        <Card className="p-6">
            <h2 className="text-lg font-semibold">{__('You are not in any company')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{__('Wait for an invitation from your company, or register a new one.')}</p>
            <form className="mt-4 grid max-w-sm gap-3" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['name']} />
                <Field label={__('Company name')} name="name" required maxLength={50} error={submission.error} />
                <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Register the company')}</Button>
            </form>
        </Card>
    );
}

export function Home() {
    const { user, role, workspace, view } = useSession();

    // The company's view starts in the chat; its setup comes first while it is not done (the founder, 03/12).
    if (!workspace.is_personal && view === 'company') {
        return canManage(role)
            ? (
                <>
                    <PageHeader title={__('Hello :name', { name: user.first_name })} description={workspace.name} />
                    <Setup workspace={workspace} role={role} whenDone={<Navigate to="/app/chat" replace />} />
                </>
            )
            : <Navigate to="/app/chat" replace />;
    }

    return (
        <>
            <header className="mb-6 flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                <div className="min-w-[min(100%,14rem)] flex-1">
                    <h1
                        style={{ fontFamily: 'var(--font-editorial)' }}
                        className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                    >
                        {__('Hello :name', { name: user.first_name })}
                    </h1>
                    {!workspace.is_personal && workspace.name && (
                        <p className="mt-1 max-w-2xl text-[13.5px] leading-5 text-[var(--ds-text-secondary)]">{workspace.name}</p>
                    )}
                </div>
                {role && !workspace.is_personal && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="outline">{roleLabels()[role]}</Badge>
                    </div>
                )}
            </header>
            {/* The word of the company to its members, on their home (lot 6, palier 7, PR 5). */}
            {!workspace.is_personal && workspace.appearance?.welcome && (
                <Card className="mb-6 whitespace-pre-line break-words border-l-4 border-l-primary px-4 py-3 text-sm" data-testid="company-welcome">
                    {workspace.appearance.welcome}
                </Card>
            )}
            {workspace.is_personal
                ? <CreateCompany />
                : <LearningHome />}
        </>
    );
}
