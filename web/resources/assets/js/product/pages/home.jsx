import { Link, useNavigate } from 'react-router-dom';
import { Check, CreditCard, Mail, UsersRound } from 'lucide-react';
import { __ } from '../../base/translate';
import { Field, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, cn, dateOf, roleLabels, useResource, useSubmit } from '../lib';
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

function Setup({ workspace, role }) {
    const { data, error, loading, reload } = useResource(() => Promise.all([
        api('GET', `/api/workspaces/${workspace.id}`),
        api('GET', `/api/workspaces/${workspace.id}/teams`),
    ]), workspace.id);

    if (loading) {
        return <Loading rows={3} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    const [company, teams] = data;
    const subscription = company.subscription;
    const people = company.users.length + company.invitations.length;

    return (
        <>
            <h2 className="mb-3 text-lg font-semibold">{__('Getting started')}</h2>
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
        </>
    );
}

function CreateCompany() {
    const { reload } = useSession();
    const navigate = useNavigate();
    const submission = useSubmit(async ({ name }) => {
        await api('POST', '/api/workspaces', { name });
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
    const { user, role, workspace } = useSession();

    return (
        <>
            <PageHeader
                title={__('Hello :name', { name: user.first_name })}
                description={workspace.is_personal ? null : workspace.name}
            >
                {role && !workspace.is_personal && <Badge variant="outline">{roleLabels()[role]}</Badge>}
            </PageHeader>
            {/* The word of the company to its members, on their home (lot 6, palier 7, PR 5). */}
            {!workspace.is_personal && workspace.appearance?.welcome && (
                <Card className="mb-6 whitespace-pre-line break-words border-l-4 border-l-primary px-4 py-3 text-sm" data-testid="company-welcome">
                    {workspace.appearance.welcome}
                </Card>
            )}
            {workspace.is_personal
                ? <CreateCompany />
                : canManage(role)
                    ? (
                        <div className="grid gap-8">
                            <Setup workspace={workspace} role={role} />
                            <LearningHome quiet />
                        </div>
                    )
                    : <LearningHome />}
        </>
    );
}
