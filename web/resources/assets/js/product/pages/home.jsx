import { useEffect, useState } from 'react';
import { Link, Navigate, useNavigate } from 'react-router-dom';
import { IconCreditCard as CreditCard, IconMail as Mail, IconUserPlus as UserPlus, IconUsersGroup as UsersRound, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { Field, FormError, Loading } from '../common';
import { api, canManage, canSeeTeams, clearActiveView, roleLabels, useResource, useSubmit } from '../lib';
import { remembered, useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Badge, Card } from '../ui/misc';
import { LearningHome } from './learning';

/** What is left to set up in a company, on the home of the chat: beside the work, never before it. */
export function FirstSteps({ workspace, user, role }) {
    const key = `first_steps_later:${workspace.id}`;
    const [later, setLater] = useState(() => remembered(key, '0') === '1');
    const manages = canManage(role);
    const { data } = useResource(() => (manages && !later ? Promise.all([
        api('GET', `/api/workspaces/${workspace.id}`),
        api('GET', `/api/workspaces/${workspace.id}/teams`),
    ]) : null), `first-steps:${workspace.id}:${role}:${later}`);
    if (later || (manages && !data)) {
        return null;
    }
    const [company, teams] = data ?? [];
    const paid = company?.subscription?.is_entitled;
    const steps = [
        { icon: Mail, text: 'Confirmer votre adresse e-mail', action: 'Confirmer', to: '/app/account', done: user.is_email_verified !== false },
        role === 'owner' && { icon: CreditCard, text: __('Choose a plan'), action: __('Choose'), to: '/app/billing/plans', done: paid },
        company && { icon: UsersRound, text: __('Create your teams'), action: __('Create'), to: '/app/teams', done: teams.data.length > 0 },
        company && { icon: UserPlus, text: __('Invite your colleagues'), action: __('Invite'), to: '/app/invitations', done: company.users.length + company.invitations.length > 0, waits: !paid },
    ].filter(Boolean);
    const left = steps.filter((step) => !step.done);
    if (left.length === 0) {
        return null;
    }
    const hide = () => {
        setLater(true);
        try {
            localStorage.setItem(key, '1');
        } catch {
            // Hidden for this page only.
        }
    };
    return (
        <section className="motion-fade mt-8 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-card-flat)]" aria-label={__('Getting started')} data-testid="first-steps">
            <div className="flex items-center gap-2 py-1.5 pr-2 pl-3.5">
                <h2 className="font-sans text-sm font-medium text-[var(--ds-text-primary)]">{__('Getting started')}</h2>
                <span className="flex-1 text-xs tabular-nums text-[var(--ds-text-muted)]">{steps.length - left.length} sur {steps.length}</span>
                <IconButton size="sm" label="Masquer les premières étapes" onClick={hide}><X /></IconButton>
            </div>
            <ul className="divide-y divide-[var(--ds-border-divider)] border-t border-[var(--ds-border-divider)]">
                {left.map((step) => (
                    <li key={step.to} className="flex items-center gap-3 py-2 pr-2 pl-3.5">
                        <step.icon stroke={1.5} className="size-[18px] shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                        <span className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">{step.text}</span>
                        {step.waits ? <span className="pr-2 text-xs text-[var(--ds-text-muted)]">Après le forfait</span> : <Button asChild variant="ghost" size="sm"><Link to={step.to}>{step.action}</Link></Button>}
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** The company's view starts in the chat, on an empty page: the last conversation is one click away. */
function OpenChat() {
    const { loaded, create } = useConversations();
    useEffect(() => {
        if (loaded) {
            create('', null, { replace: true });
        }
    }, [loaded]); // eslint-disable-line react-hooks/exhaustive-deps
    return <Loading />;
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
            <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('Wait for an invitation from your company, or register a new one.')}</p>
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

    if (!workspace.is_personal && view === 'company') {
        return canSeeTeams(role) ? <OpenChat /> : <Navigate to="/app/chat" replace />;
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
                <Card className="mb-6 whitespace-pre-line break-words border-l-4 border-l-[var(--ds-brand)] px-4 py-3 text-sm" data-testid="company-welcome">
                    {workspace.appearance.welcome}
                </Card>
            )}
            {workspace.is_personal
                ? <CreateCompany />
                : <LearningHome />}
        </>
    );
}
