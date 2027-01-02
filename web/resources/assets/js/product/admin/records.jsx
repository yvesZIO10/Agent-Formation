import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { IconAlertTriangle as AlertTriangle, IconArrowLeft as ArrowLeft, IconCheck as Check, IconCopy as Copy, IconEye as Eye, IconPencil as Pencil, IconRefresh as RefreshCw, IconFileDescription as ScrollText, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, DateField, EmptyState, Field, FormError, LoadError, Loading, PageHeader } from '../common';
import { cn, dateOf, humanError, useResource, useSubmit } from '../lib';
import { ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogClose, DialogContent } from '../ui/dialog';
import { Label, Textarea } from '../ui/input';
import { Alert, Badge, Card, Skeleton, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';
import { Checkbox, Switch } from '../ui/switch';
import { TablerIconPicker } from '../ui/tabler-icon-picker';
import {
    PLAN_CONFIG_DEFAULTS, PLAN_TIER_DEFAULTS, adminApi, billingCycleLabels, currencyCode, decimals, orderStatusLabels, planCapabilityGroups, planFeatureList, planModuleGroups, planQuotaList, planStatusLabels, planTierLabels, planTierVariant, price, statusVariant, subscriptionStatusLabels,
} from './lib';
import { SeatGauge, seatMax } from './credits';
import { usePlans } from './lists';
import { useAdmin } from './shell';
import { WorkspaceDetailView } from './workspace-detail';

const GIGABYTE = 1073741824;
const NONE = 'all';

/** A number field left empty for « unlimited ». */
const cap = (value) => (value === '' || value === null || value === undefined ? null : Number(value));
const shown = (value) => (value === null || value === undefined ? '' : String(value));
const unlimited = (value, unit = (v) => v) => (value === null || value === undefined ? __('Unlimited') : unit(value));

/** One record of the admin API: loading, missing, failing, then drawn. */
function Record({ path, back, children }) {
    const state = useResource(() => (path ? adminApi('GET', path) : Promise.resolve(null)), path);
    if (state.loading && !state.data) {
        return <Loading />;
    }
    if (state.error?.status === 404) {
        return (
            <EmptyState title={__('This page does not exist.')}>
                <Button asChild variant="outline" className="mt-4"><Link to={back.to}>{back.label}</Link></Button>
            </EmptyState>
        );
    }
    if (state.error) {
        return <LoadError error={state.error} retry={state.reload} />;
    }
    return children(state.data, state.reload);
}

const Back = ({ to, label }) => (
    <Link to={to} className={cn(badgeLink, 'mb-2')}>
        <ArrowLeft className="size-4" aria-hidden />{label}
    </Link>
);

const Section = ({ title, description, action, children, className }) => (
    <Card className={`p-5 sm:p-6 ${className || ''}`}>
        {(title || description || action) && (
            <div className="mb-4 flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    {title && <h2 className="font-semibold">{title}</h2>}
                    {description && <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">{description}</p>}
                </div>
                {action}
            </div>
        )}
        {children}
    </Card>
);

const Facts = ({ items }) => (
    <dl className="grid gap-4 sm:grid-cols-2">
        {items.filter(Boolean).map(([label, value]) => (
            <div key={label} className="min-w-0">
                <dt className="text-sm text-[var(--ds-text-secondary)]">{label}</dt>
                <dd className="mt-0.5 truncate text-sm font-medium">{value ?? '—'}</dd>
            </div>
        ))}
    </dl>
);

const Id = ({ id }) => <p className="font-mono text-xs text-[var(--ds-text-muted)]">{id}</p>;

const Status = ({ status, labels }) => <Badge variant={statusVariant(status)}>{labels[status] || status}</Badge>;

/** A switch with its label, on a soft background, as the settings of the product. */
const Toggle = ({ label, hint, checked, onChange, disabled }) => (
    <div className="flex items-center justify-between gap-4 rounded-lg bg-[var(--ds-fill-ghost-hover)] p-3">
        <div>
            <p className="text-sm font-medium">{label}</p>
            {hint && <p className="text-xs text-[var(--ds-text-secondary)]">{hint}</p>}
        </div>
        <Switch checked={checked} onCheckedChange={onChange} disabled={disabled} aria-label={label} />
    </div>
);

const Choice = ({ id, label, hint, ...props }) => (
    <div className="grid content-start gap-1.5">
        <Label htmlFor={id}>{label}</Label>
        <Select id={id} {...props} />
        {hint && <p className="text-xs text-[var(--ds-text-secondary)]">{hint}</p>}
    </div>
);

const Actions = ({ cancel, busy, label }) => (
    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <Button asChild variant="outline"><Link to={cancel}>{__('Cancel')}</Link></Button>
        <Button type="submit" busy={busy}>{label}</Button>
    </div>
);

/** The last three orders of a company, a plan copy or a coupon, and the way to all of them. */
function LatestOrders({ query, title = __('Latest orders') }) {
    const { data } = useResource(
        () => (query ? adminApi('GET', `/orders?${query}&sort=created_at:desc&limit=3`) : Promise.resolve(null)),
        query || 'latest-orders-skip',
    );
    if (!data || !Array.isArray(data.data) || data.data.length === 0) {
        return null;
    }
    return (
        <Section title={title} action={<Button asChild variant="ghost" size="sm"><Link to={`/admin/orders?${query}`}>{__('See all')}</Link></Button>}>
            <ul className="-mx-5 divide-y divide-[var(--ds-border)] sm:-mx-6">
                {data.data.map((order) => (
                    <li key={order.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 text-sm sm:flex-nowrap sm:px-6">
                        <Link to={`/admin/orders/${order.id}`} className="min-w-0 flex-1 truncate hover:underline">{order.workspace?.name || order.plan?.title || '—'}</Link>
                        <span className="hidden text-[var(--ds-text-secondary)] sm:inline">{dateOf(order.created_at)}</span>
                        <span className="shrink-0 tabular-nums">{price(order.total, order.currency?.code || currencyCode())}</span>
                        <Status status={order.status} labels={orderStatusLabels()} />
                    </li>
                ))}
            </ul>
        </Section>
    );
}

/* ---------------------------------------------------------------- Users */

function UserForm({ user }) {
    const { user: me } = useAdmin();
    const navigate = useNavigate();
    const self = user && user.id === me.id;
    const [model, setModel] = useState(() => ({
        first_name: user?.first_name || '',
        last_name: user?.last_name || '',
        email: user?.email || '',
        password: '',
        phone_number: user?.phone_number || '',
        workspace_cap: shown(user?.workspace_cap),
        role: user?.role ?? 0,
        active: user ? user.status !== 0 : true,
    }));
    const set = (name) => (event) => setModel({ ...model, [name]: event.target.value });

    const submission = useSubmit(async () => {
        const data = {
            first_name: model.first_name,
            last_name: model.last_name,
            phone_number: model.phone_number,
            workspace_cap: cap(model.workspace_cap),
        };
        // Role and status are sent only when they change, and never on yourself: one is not locked out by a slip.
        if (!self && (!user || model.role !== user.role)) {
            data.role = model.role;
        }
        if (!self && (!user || model.active !== (user.status !== 0))) {
            data.status = model.active ? 1 : 0;
        }
        if (user) {
            await adminApi('PATCH', `/users/${user.id}`, data);
            toast.success(__('User has been updated successfully!'));
        } else {
            const created = await adminApi('POST', '/users', { ...data, email: model.email, password: model.password });
            toast.success(__('User has been created successfully!'));
            navigate(`/admin/users/${created.id}`, { replace: true });
        }
    });

    const workspaces = user ? [
        ...(user.owned_workspaces || []).map((ws) => ({ ...ws, owner: true })),
        ...(user.workspaces || []).filter((ws) => !(user.owned_workspaces || []).some((own) => own.id === ws.id)),
    ] : [];

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            {user && (
                <Section>
                    <div className="flex items-center gap-3">
                        <span className="grid size-11 shrink-0 place-items-center rounded-full bg-[var(--ds-brand)] text-sm font-semibold text-[var(--ds-on-brand)]">
                            {`${user.first_name?.[0] ?? ''}${user.last_name?.[0] ?? ''}`.toUpperCase()}
                        </span>
                        <div className="min-w-0">
                            <p className="flex flex-wrap items-center gap-2 font-medium">
                                {user.first_name} {user.last_name}
                                {user.role === 1 && <Badge>{__('Platform administrator')}</Badge>}
                                {user.is_email_verified ? <Badge variant="success">{__('Confirmed')}</Badge> : <Badge variant="warning">{__('E-mail not confirmed')}</Badge>}
                            </p>
                            <p className="truncate text-sm text-[var(--ds-text-secondary)]">
                                {__('First seen')} {dateOf(user.created_at)}
                                {user.country && ` · ${user.city_name ? `${user.city_name}, ` : ''}${user.country.name}`}
                            </p>
                        </div>
                    </div>
                </Section>
            )}
            <Section title={__('Profile')}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={__('First name')} name="first_name" value={model.first_name} onChange={set('first_name')} error={submission.error} required maxLength={50} />
                    <Field label={__('Last name')} name="last_name" value={model.last_name} onChange={set('last_name')} error={submission.error} required maxLength={50} />
                    <Field label={__('E-mail')} name="email" type="email" value={model.email} onChange={set('email')} error={submission.error} required disabled={Boolean(user)} autoComplete="off" />
                    {!user && (
                        <Field label={__('Password')} name="password" type="password" value={model.password} onChange={set('password')} error={submission.error} required minLength={8} maxLength={128} autoComplete="new-password" hint={__('At least 8 characters.')} />
                    )}
                    <Field label={__('Phone number')} name="phone_number" type="tel" value={model.phone_number} onChange={set('phone_number')} error={submission.error} maxLength={30} />
                    <Field
                        label={__('Companies this person can own')}
                        name="workspace_cap"
                        type="number"
                        min={0}
                        step={1}
                        value={model.workspace_cap}
                        onChange={set('workspace_cap')}
                        error={submission.error}
                        placeholder={__('Unlimited')}
                        hint={__('The personal space counts. 2 or more lets this person create a shared company. Empty for unlimited, 0 for the platform setting.')}
                    />
                </div>
            </Section>
            {!self && (
                <Section title={__('Access')}>
                    <div className="grid gap-3">
                        <Choice
                            id="role"
                            label={__('Role')}
                            value={String(model.role)}
                            onValueChange={(value) => setModel({ ...model, role: Number(value) })}
                            options={[{ value: '0', label: __('User') }, { value: '1', label: __('Platform administrator') }]}
                            hint={__('A platform administrator reaches this administration and every company.')}
                        />
                        <Toggle label={__('Active account')} hint={__('An inactive account can no longer sign in.')} checked={model.active} onChange={(active) => setModel({ ...model, active })} />
                    </div>
                </Section>
            )}
            {workspaces.length > 0 && (
                <Section title={__('Companies')}>
                    <ul className="grid gap-2 sm:grid-cols-2">
                        {workspaces.map((ws) => (
                            <li key={ws.id}>
                                <Link to={`/admin/workspaces/${ws.id}`} className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-border)] p-3 text-sm hover:bg-[var(--ds-fill-ghost-hover)]">
                                    <span className="truncate font-medium">{ws.name}</span>
                                    <Badge variant="outline">{ws.owner ? __('Owner') : __('Member')}</Badge>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Section>
            )}
            <FormError submission={submission} fields={['first_name', 'last_name', 'email', 'password', 'phone_number', 'workspace_cap']} />
            <Actions cancel="/admin/users" busy={submission.busy} label={user ? __('Save changes') : __('Create user')} />
        </form>
    );
}

function UserTwoFactorCard({ user, onDone }) {
    const [busy, setBusy] = useState(false);
    if (!user) return null;
    const enabled = Boolean(user.two_factor_enabled);
    const reset = async () => {
        setBusy(true);
        try {
            await adminApi('POST', `/users/${user.id}/reset-2fa`);
            toast.success('Double authentification (2FA) réinitialisée.');
            await onDone();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Section title="Double authentification (2FA)" description="État de la protection TOTP de cet utilisateur et action support de secours.">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Badge variant={enabled ? 'success' : 'outline'}>
                    {enabled ? '2FA activée' : '2FA désactivée'}
                </Badge>
                {enabled && (
                    <ConfirmDialog
                        trigger={<Button variant="destructive" size="sm" busy={busy}>Réinitialiser la 2FA</Button>}
                        title="Réinitialiser la 2FA de cet utilisateur ?"
                        description="Le secret TOTP et les codes de secours seront supprimés. L’action est enregistrée dans le journal d’audit."
                        confirmLabel="Réinitialiser"
                        destructive
                        onConfirm={reset}
                    />
                )}
            </div>
        </Section>
    );
}

export function UserScreen() {
    const { id } = useParams();
    const back = { to: '/admin/users', label: __('Users') };
    return (
        <>
            <Back {...back} />
            <Record path={id ? `/users/${id}` : null} back={back}>
                {(user, reload) => (
                    <>
                        <PageHeader title={user ? `${user.first_name} ${user.last_name}` : __('New user')} description={user && <Id id={user.id} />} />
                        <div className="grid gap-6">
                            <UserForm key={user?.id || 'new'} user={user} />
                            <UserTwoFactorCard user={user} onDone={reload} />
                        </div>
                    </>
                )}
            </Record>
        </>
    );
}

/* ----------------------------------------------------------- Companies */

function Rename({ company, onDone }) {
    const [open, setOpen] = useState(false);
    const [name, setName] = useState(company.name);
    const submission = useSubmit(async () => {
        onDone(await adminApi('PATCH', `/workspaces/${company.id}`, { name: name.trim() }));
        toast.success(__('Company renamed.'));
        setOpen(false);
    });
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="outline" onClick={() => setOpen(true)}><Pencil />{__('Rename')}</Button>
            <DialogContent title={__('Rename the company')}>
                <form className="grid gap-4" onSubmit={submission.submit}>
                    <Field label={__('Name')} name="name" value={name} onChange={(e) => setName(e.target.value)} error={submission.error} required maxLength={50} autoFocus />
                    <FormError submission={submission} fields={['name']} />
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <DialogClose asChild><Button variant="outline">{__('Cancel')}</Button></DialogClose>
                        <Button type="submit" busy={submission.busy}>{__('Save changes')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Kind({ company, onDone }) {
    const [kind, setKind] = useState(company.kind || 'shared');
    const review = company.kind_review_required;
    const save = async () => {
        onDone(await adminApi('PATCH', `/workspaces/${company.id}`, { kind }));
        toast.success(review && kind === company.kind ? __('Company classification confirmed.') : __('Company type updated.'));
    };
    const unchanged = kind === company.kind && !review;
    const label = review && kind === company.kind ? __('Confirm the classification') : __('Save the type');

    return (
        <div className="grid gap-1.5">
            {review && <Alert variant="warning" className="mb-1.5">{__('An old classification, to be checked by an administrator.')}</Alert>}
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                <div className="min-w-0 flex-1">
                    <Choice
                        id="kind"
                        label={__('Type of company')}
                        value={kind}
                        onValueChange={setKind}
                        options={[{ value: 'shared', label: __('Shared, a team') }, { value: 'personal', label: __('Personal, no SharePoint') }]}
                    />
                </div>
                {kind === 'personal' && !unchanged
                    ? (
                        <ConfirmDialog
                            trigger={<Button variant="outline" className="shrink-0 whitespace-nowrap">{label}</Button>}
                            title={__('Make this company personal?')}
                            description={__('Microsoft 365 and SharePoint are cut at once for this company.')}
                            confirm={__('Make it personal')}
                            onConfirm={save}
                        />
                    )
                    : <Button variant="outline" className="shrink-0 whitespace-nowrap" disabled={unchanged} onClick={() => save().catch((error) => toast.error(humanError(error)))}>{label}</Button>}
            </div>
            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Only a shared company can use Microsoft 365 and SharePoint.')}</p>
        </div>
    );
}

function AssignPlan({ company, onDone }) {
    const plans = usePlans();
    const [open, setOpen] = useState(false);
    const [plan, setPlan] = useState('');
    // Seats given as Claude Team: at least those its people and invitations take, the owner's included.
    const taken = company.seats_taken ?? { creator: 1, learner: 0 };
    const [seats, setSeats] = useState({ creator: String(Math.max(taken.creator, company.subscription?.creator_seats ?? 0)), learner: String(Math.max(taken.learner, company.subscription?.learner_seats ?? 0)) });
    const submission = useSubmit(async () => {
        await adminApi('POST', '/subscriptions', { workspace_id: company.id, plan_id: plan, creator_seats: Number(seats.creator) || 1, learner_seats: Number(seats.learner) || 0 });
        await onDone();
        toast.success(__('Subscription created.'));
        setOpen(false);
    });
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant={company.subscription ? 'outline' : 'default'} onClick={() => setOpen(true)}>
                {company.subscription ? __('Change plan') : __('Create a subscription')}
            </Button>
            <DialogContent title={__('New subscription')} description={__('The company gets the plan you choose at once, without any charge, and its current subscription ends.')}>
                <Choice
                    id="plan"
                    label={__('Plan')}
                    value={plan}
                    onValueChange={setPlan}
                    placeholder={__('Choose a plan')}
                    options={plans.filter((p) => p.status !== 0).map((p) => ({ value: p.id, label: `${p.title} · ${billingCycleLabels()[p.billing_cycle] || p.billing_cycle}` }))}
                />
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field type="number" name="creator_seats" label={__('Creator seats')} min={taken.creator} max={1000} value={seats.creator} onChange={(e) => setSeats((now) => ({ ...now, creator: e.target.value }))} hint={__('Taken now: :n', { n: taken.creator })} />
                    <Field type="number" name="learner_seats" label={__('Learner seats')} min={taken.learner} max={100000} value={seats.learner} onChange={(e) => setSeats((now) => ({ ...now, learner: e.target.value }))} hint={__('Taken now: :n', { n: taken.learner })} />
                </div>
                <FormError submission={submission} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <DialogClose asChild><Button variant="outline">{__('Cancel')}</Button></DialogClose>
                    <Button busy={submission.busy} disabled={!plan || Number(seats.creator) < taken.creator || Number(seats.learner) < taken.learner} onClick={() => submission.submit()}>{__('Give this plan')}</Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

function SubscriptionSummary({ subscription }) {
    if (!subscription) {
        return <p className="text-sm text-[var(--ds-text-secondary)]">{__('This company has no subscription.')}</p>;
    }
    const plan = subscription.plan;
    return (
        <Facts
            items={[
                [__('Status'), <Status key="s" status={subscription.status} labels={subscriptionStatusLabels()} />],
                plan && [__('Plan'), <Link key="p" to={`/admin/plan-snapshots/${plan.id}`} className={badgeLink}>{plan.title}</Link>],
                plan?.billing_cycle && [__('Billing cycle'), billingCycleLabels()[plan.billing_cycle] || plan.billing_cycle],
                subscription.creator_seats !== null && subscription.creator_seats !== undefined && [__('Seats'), __(':creators creator, :learners learner', { creators: subscription.creator_seats, learners: subscription.learner_seats ?? 0 })],
                [__('Price'), subscription.order ? price(subscription.order.total, subscription.order.currency?.code || currencyCode()) : __('Given without any charge')],
                subscription.cancel_at ? [__('Ends on'), dateOf(subscription.cancel_at)] : subscription.renew_at && [__('Renews on'), dateOf(subscription.renew_at)],
            ]}
        />
    );
}

/** What the company does with the platform (lot 6, palier 7, PR 1): its courses, learners and sales. */
function CompanyFigures({ id }) {
    const { data } = useResource(() => adminApi('GET', `/dashboard/figures/${id}`), `figures-${id}`);
    const f = data?.data;
    return (
        <Section title={__('Learning and market place')}>
            {f
                ? (
                    <Facts
                        items={[
                            [__('Courses published'), f.courses],
                            [__('Active learners'), `${f.active} · ${__('over 30 days')}`],
                            [__('Courses finished'), f.completed],
                            [__('Courses on sale'), f.on_sale],
                            [__('Market sales'), price(f.sold, 'XOF')],
                            [__('Commission kept'), price(f.commission, 'XOF')],
                        ]}
                    />
                )
                : <Skeleton className="h-32" />}
        </Section>
    );
}

function AdjustCreditsCard({ company, onDone }) {
    const [amount, setAmount] = useState('100');
    const [reason, setReason] = useState('');
    const submission = useSubmit(async () => {
        await adminApi('POST', `/workspaces/${company.id}/credits`, {
            amount: Number(amount),
            reason: reason.trim(),
        });
        toast.success('Crédits ajoutés au solde de l’entreprise.');
        setReason('');
        await onDone();
    });
    return (
        <Section title="Ajustement manuel de crédits" description="Accorder un geste commercial ou un avoir en crédits (tracé dans le journal d’audit).">
            <form className="grid gap-3 sm:grid-cols-[160px_1fr_auto] sm:items-end" onSubmit={submission.submit}>
                <Field type="number" name="amount" label="Crédits à ajouter" min={1} max={10000000} value={amount} onChange={(e) => setAmount(e.target.value)} required />
                <Field name="reason" label="Motif (journal d’audit)" placeholder="Ex. Geste commercial pilote / avoir facture" value={reason} onChange={(e) => setReason(e.target.value)} required minLength={3} maxLength={200} />
                <Button type="submit" variant="outline" busy={submission.busy}>Créditer</Button>
            </form>
            <FormError submission={submission} />
        </Section>
    );
}

export function WorkspaceScreen() {
    const { id } = useParams();
    const { user: me } = useAdmin();
    const back = { to: '/admin/workspaces', label: __('Companies') };

    return (
        <>
            <Back {...back} />
            <Record path={`/workspaces/${id}`} back={back}>
                {(company, reload) => {
                    const onDone = () => reload();
                    return (
                        <WorkspaceDetailView
                            company={company}
                            reload={reload}
                            me={me}
                            renameSlot={<Rename company={company} onDone={onDone} />}
                            kindSlot={<Kind key={company.kind + String(company.kind_review_required)} company={company} onDone={onDone} />}
                            assignPlanSlot={<AssignPlan company={company} onDone={onDone} />}
                            latestOrdersSlot={<LatestOrders query={`workspace=${company.id}`} />}
                        />
                    );
                }}
            </Record>
        </>
    );
}

/* --------------------------------------------------------------- Plans */

const toMajor = (amount, code) => ((amount || 0) / 10 ** decimals(code)).toFixed(decimals(code));
const toMinor = (text, code) => Math.round(Number(String(text).replace(/[\s,]/g, (c) => (c === ',' ? '.' : ''))) * 10 ** decimals(code));

function cloneConfigDefaults(tier) {
    const base = PLAN_CONFIG_DEFAULTS[tier] || PLAN_CONFIG_DEFAULTS.standard;
    return {
        modules: { ...base.modules },
        capabilities: { ...base.capabilities },
        quotas: { ...base.quotas },
        models: null,
    };
}

function hydratePlanConfig(plan) {
    const tier = plan?.tier || 'standard';
    const base = cloneConfigDefaults(tier);
    const incoming = plan?.config && typeof plan.config === 'object' ? plan.config : null;
    if (incoming) {
        if (incoming.modules && typeof incoming.modules === 'object') {
            for (const k of Object.keys(base.modules)) {
                if (Object.prototype.hasOwnProperty.call(incoming.modules, k)) {
                    base.modules[k] = Boolean(incoming.modules[k]);
                }
            }
        }
        if (incoming.capabilities && typeof incoming.capabilities === 'object') {
            for (const k of Object.keys(base.capabilities)) {
                if (Object.prototype.hasOwnProperty.call(incoming.capabilities, k)) {
                    base.capabilities[k] = Boolean(incoming.capabilities[k]);
                }
            }
        }
        if (incoming.quotas && typeof incoming.quotas === 'object') {
            for (const k of Object.keys(base.quotas)) {
                if (Object.prototype.hasOwnProperty.call(incoming.quotas, k)) {
                    const v = incoming.quotas[k];
                    base.quotas[k] = v === null || v === undefined || v === '' ? null : Number(v);
                }
            }
        }
        if (Object.prototype.hasOwnProperty.call(incoming, 'models')) {
            base.models = incoming.models && typeof incoming.models === 'object' ? { ...incoming.models } : null;
        }
        return base;
    }
    const legacy = plan?.feature_flags && typeof plan.feature_flags === 'object' ? plan.feature_flags : null;
    if (legacy) {
        for (const [k, v] of Object.entries(legacy)) {
            if (Object.prototype.hasOwnProperty.call(base.modules, k)) base.modules[k] = Boolean(v);
            else if (Object.prototype.hasOwnProperty.call(base.capabilities, k)) base.capabilities[k] = Boolean(v);
        }
    }
    return base;
}

function planModel(plan, duplicate) {
    const cycle = plan?.billing_cycle || 'monthly';
    return {
        title: plan?.title || '',
        description: plan?.description || '',
        icon: plan?.icon || '',
        features: plan?.features || '',
        // A copy flips the cycle and starts hidden: the usual monthly plan becomes its yearly twin.
        billing_cycle: duplicate ? (cycle === 'monthly' ? 'yearly' : 'monthly') : cycle,
        tier: plan?.tier || 'standard',
        config: hydratePlanConfig(plan),
        price: plan ? toMajor(plan.price, currencyCode()) : '',
        learner_seat_price: plan ? toMajor(plan.learner_seat_price, currencyCode()) : '0',
        member_cap: shown(plan?.member_cap),
        creator_cap: shown(plan?.creator_cap),
        storage_cap_gb: plan?.storage_cap_bytes === null || plan?.storage_cap_bytes === undefined ? '' : String(plan.storage_cap_bytes / GIGABYTE),
        creator_credits: String(plan?.creator_credits ?? 0),
        learner_credits: String(plan?.learner_credits ?? 0),
        status: duplicate ? 0 : (plan?.status ?? 0),
        is_featured: duplicate ? false : Boolean(plan?.is_featured),
        update_snapshots: false,
    };
}

const modelTypeLabels = () => ({
    llm: __('Text & Agent'),
    image: __('Image'),
    speech: __('Voice'),
    transcription: __('Transcription'),
    video: __('Video'),
    embedding: 'Embedding',
    rerank: 'Rerank',
});

function PlanForm({ plan, duplicate }) {
    const navigate = useNavigate();
    const editing = plan && !duplicate;
    const [tab, setTab] = useState('overview');
    const [model, setModel] = useState(() => planModel(plan, duplicate));
    const set = (name) => (event) => setModel({ ...model, [name]: event.target.value });
    const code = currencyCode();
    // A pack of credits (décision du 06/12): a plan paid once, whose credits are added to the company's.
    const pack = model.billing_cycle === 'one-time';
    const activeTab = pack ? 'overview' : tab;
    // The rates of « Costs and credits »: each seat shows, as it is typed, what it gives against what its price buys.
    const { data: rates } = useResource(() => adminApi('GET', '/credit-rates'), 'credit-rates');
    const { data: aiModelsData, loading: aiModelsLoading } = useResource(
        () => (!pack && activeTab === 'models' ? adminApi('GET', '/ai-models') : Promise.resolve(null)),
        !pack && activeTab === 'models' ? 'plan-ai-models' : 'plan-ai-models-skip',
    );
    const gauge = (seatPrice, credits) => <SeatGauge credits={Math.max(0, Math.round(Number(credits) || 0))} max={seatMax(toMinor(seatPrice, code) || 0, model.billing_cycle, rates?.settings)} defaultMargin={rates?.settings.default_margin} />;

    const allFeaturesMap = { ...model.config.modules, ...model.config.capabilities };
    const enabledCount = Object.values(allFeaturesMap).filter(Boolean).length;
    const totalCount = Object.keys(allFeaturesMap).length;
    const activeQuotaCount = Object.values(model.config.quotas || {}).filter((v) => v !== null && v !== undefined && v !== '').length;

    const setConfigSection = (section, key, value) => {
        setModel((now) => ({
            ...now,
            config: {
                ...now.config,
                [section]: {
                    ...now.config[section],
                    [key]: value,
                },
            },
        }));
    };

    const applyTierPreset = (tier) => {
        const preset = cloneConfigDefaults(tier);
        setModel((now) => ({
            ...now,
            tier,
            config: {
                ...preset,
                models: now.config.models,
            },
        }));
        toast.success(__('Tier preset applied to modules, capabilities and quotas.'));
    };

    const enableAllFeatures = () => {
        setModel((now) => ({
            ...now,
            config: {
                ...now.config,
                modules: Object.fromEntries(Object.keys(now.config.modules).map((k) => [k, true])),
                capabilities: Object.fromEntries(Object.keys(now.config.capabilities).map((k) => [k, true])),
            },
        }));
    };

    const submission = useSubmit(async () => {
        const storage = cap(model.storage_cap_gb);
        const sanitizedQuotas = Object.fromEntries(
            Object.entries(model.config.quotas || {}).map(([k, v]) => [k, v === '' || v === null || v === undefined ? null : Math.max(0, Math.round(Number(v)))]),
        );
        const data = {
            title: model.title,
            description: model.description,
            icon: model.icon,
            features: model.features,
            billing_cycle: model.billing_cycle,
            tier: pack ? 'standard' : model.tier,
            feature_flags: null,
            config: pack ? null : {
                modules: model.config.modules,
                capabilities: model.config.capabilities,
                quotas: sanitizedQuotas,
                models: model.config.models,
            },
            price: toMinor(model.price, code),
            // A pack sells credits only: no seat, no storage.
            learner_seat_price: pack ? 0 : toMinor(model.learner_seat_price || 0, code),
            member_cap: pack ? null : cap(model.member_cap),
            creator_cap: pack ? null : cap(model.creator_cap),
            storage_cap_bytes: pack || storage === null ? null : Math.round(storage * GIGABYTE),
            creator_credits: Math.max(0, Math.round(Number(model.creator_credits) || 0)),
            learner_credits: 0,
            status: model.status,
            is_featured: model.is_featured ? 1 : 0,
        };
        if (editing) {
            await adminApi('PATCH', `/plans/${plan.id}`, { ...data, update_snapshots: model.update_snapshots });
            setModel((now) => ({ ...now, update_snapshots: false }));
            toast.success(__('Plan has been updated successfully!'));
        } else {
            const created = await adminApi('POST', '/plans', data);
            toast.success(__('Plan has been created successfully!'));
            navigate(`/admin/plans/${created.id}`, { replace: true });
        }
    });

    const statusHints = {
        0: __('Hidden from the customers.'),
        1: __('Shown on the page of plans.'),
        2: __('Left off the page of plans; only the administration can give it.'),
    };

    const tierDefaults = PLAN_CONFIG_DEFAULTS[model.tier] || PLAN_CONFIG_DEFAULTS.standard;
    const featureLabelByKey = Object.fromEntries(planFeatureList().map((f) => [f.key, f.label]));

    const tabs = pack
        ? [{ key: 'overview', label: __('Overview'), testId: 'plan-tab-overview' }]
        : [
            { key: 'overview', label: __('Overview'), testId: 'plan-tab-overview' },
            { key: 'modules', label: __('Modules & capabilities'), count: `${enabledCount}/${totalCount}`, testId: 'plan-tab-modules' },
            { key: 'quotas', label: __('Quotas'), count: activeQuotaCount > 0 ? String(activeQuotaCount) : undefined, testId: 'plan-tab-quotas' },
            { key: 'models', label: __('AI Models'), count: model.config.models === null ? __('All') : String(Object.values(model.config.models).filter(Boolean).length), testId: 'plan-tab-models' },
        ];

    const groupedAiModels = (() => {
        const items = aiModelsData?.data || [];
        const groups = new Map();
        for (const m of items) {
            const t = m.type || 'llm';
            if (!groups.has(t)) groups.set(t, []);
            groups.get(t).push(m);
        }
        return Array.from(groups.entries());
    })();

    const renderToggleGroup = (sectionKey, group) => {
        const defaultsMap = tierDefaults[sectionKey] || {};
        return (
            <Section key={group.id} title={group.title}>
                <div className="grid gap-2.5 sm:grid-cols-2">
                    {group.items.map((item) => {
                        const checked = Boolean(model.config[sectionKey]?.[item.key]);
                        const differsFromTier = checked !== Boolean(defaultsMap[item.key]);
                        const missingDep = checked && item.requires && !allFeaturesMap[item.requires];
                        return (
                            <label
                                key={item.key}
                                data-testid={`plan-toggle-${item.key}`}
                                className="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3.5 py-2.5 text-sm transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/40"
                            >
                                <span className="min-w-0">
                                    <span className="flex flex-wrap items-center gap-1.5 font-medium">
                                        <span className="truncate">{item.label}</span>
                                        {differsFromTier && <Badge variant="outline">{__('Custom')}</Badge>}
                                        {missingDep && (
                                            <Badge variant="warning" className="gap-1">
                                                <AlertTriangle className="size-3" aria-hidden />
                                                {__('Requires :dep', { dep: featureLabelByKey[item.requires] || item.requires })}
                                            </Badge>
                                        )}
                                    </span>
                                    <span className="mt-0.5 block text-xs text-[var(--ds-text-secondary)]">{item.hint}</span>
                                </span>
                                <Switch
                                    checked={checked}
                                    onCheckedChange={(next) => setConfigSection(sectionKey, item.key, next)}
                                    aria-label={item.label}
                                />
                            </label>
                        );
                    })}
                </div>
            </Section>
        );
    };

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            {!pack && (
                <ArtifactSubToolbar
                    tabs={tabs}
                    value={activeTab}
                    onChange={setTab}
                    ariaLabel={__('Plan sections')}
                />
            )}

            {activeTab === 'overview' && (
                <>
                    <Section title={__('Details')}>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Choice
                                id="status"
                                label={__('Status')}
                                value={String(model.status)}
                                onValueChange={(value) => setModel({ ...model, status: Number(value) })}
                                options={Object.entries(planStatusLabels()).map(([value, label]) => ({ value, label }))}
                                hint={statusHints[model.status]}
                            />
                            <div className="grid min-w-0 content-start gap-1.5">
                                <Label htmlFor="is_featured">{__('Featured')}</Label>
                                <label className="flex min-h-9 min-w-0 cursor-pointer items-center justify-between gap-3 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 py-1.5 text-sm">
                                    <span className="text-[var(--ds-text-secondary)]">{__('On the page of plans')}</span>
                                    <Switch id="is_featured" className="shrink-0" checked={model.is_featured} onCheckedChange={(is_featured) => setModel({ ...model, is_featured })} />
                                </label>
                            </div>
                            <Field label={__('Title')} name="title" value={model.title} onChange={set('title')} error={submission.error} required maxLength={255} />
                            <TablerIconPicker
                                label={__('Icon')}
                                value={model.icon}
                                onChange={(icon) => setModel((now) => ({ ...now, icon }))}
                                error={submission.error?.param === 'icon' ? submission.error.message : null}
                            />
                            <div className="grid gap-1.5 sm:col-span-2">
                                <Label htmlFor="description">{__('Description')}</Label>
                                <Textarea id="description" rows={2} value={model.description} onChange={set('description')} />
                            </div>
                            <div className="grid gap-1.5 sm:col-span-2">
                                <Label htmlFor="features">{__('What the plan includes')}</Label>
                                <Textarea id="features" rows={3} value={model.features} onChange={set('features')} placeholder={__('Support by e-mail, -Dedicated account manager')} />
                                <p className="text-xs text-[var(--ds-text-secondary)]">{__('Separated by commas. A dash before a line shows it as not included.')}</p>
                            </div>
                        </div>
                    </Section>
                    <Section title={__('Price and limits')}>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Choice
                                id="billing_cycle"
                                label={__('Billing cycle')}
                                value={model.billing_cycle}
                                onValueChange={(billing_cycle) => setModel({ ...model, billing_cycle })}
                                options={['monthly', 'yearly', 'one-time'].map((value) => ({ value, label: billingCycleLabels()[value] }))}
                                hint={{ monthly: __('Renews every 30 days.'), yearly: __('Renews every 365 days.'), 'one-time': __('Paid once: its credits are added to the company’s, and do not expire.') }[model.billing_cycle]}
                            />
                            {!pack && (
                                <div className="grid content-start gap-1.5">
                                    <Choice
                                        id="tier"
                                        label={__('Plan tier')}
                                        value={model.tier}
                                        onValueChange={(tier) => setModel((now) => ({ ...now, tier }))}
                                        options={[
                                            { value: 'standard', label: __('Standard') },
                                            { value: 'pro', label: __('Pro') },
                                            { value: 'enterprise', label: __('Enterprise') },
                                        ]}
                                        hint={__('Used as a visual tier label and starting preset. Fine-tune every module in the next tabs.')}
                                    />
                                    <div>
                                        <Button type="button" variant="outline" size="sm" onClick={() => applyTierPreset(model.tier)}>
                                            {__('Apply tier preset to modules & quotas')}
                                        </Button>
                                    </div>
                                </div>
                            )}
                            <div className="grid gap-1.5">
                                <Label htmlFor="price">{pack ? __('Price of the pack') : __('Price per Creator seat')} ({code})</Label>
                                <input
                                    id="price"
                                    inputMode="decimal"
                                    required
                                    value={model.price}
                                    onChange={set('price')}
                                    className="h-9 w-full rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-sm tabular-nums focus:outline-none focus-visible:border-[var(--ds-text-muted)]"
                                />
                                <p className="text-xs text-[var(--ds-text-secondary)]">{model.price !== '' && price(toMinor(model.price, code), code)} {pack ? __('Paid once by the owner.') : __('The owner, the admins and the creators.')}</p>
                            </div>
                            {!pack && <div className="grid gap-1.5">
                                <Label htmlFor="learner_seat_price">{__('Price per Learner seat')} ({code})</Label>
                                <input
                                    id="learner_seat_price"
                                    inputMode="decimal"
                                    required
                                    value={model.learner_seat_price}
                                    onChange={set('learner_seat_price')}
                                    className="h-9 w-full rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-sm tabular-nums focus:outline-none focus-visible:border-[var(--ds-text-muted)]"
                                />
                                <p className="text-xs text-[var(--ds-text-secondary)]">{model.learner_seat_price !== '' && price(toMinor(model.learner_seat_price, code), code)} {__('The employees who follow the tutorials.')}</p>
                            </div>}
                            {!pack && <Field label={__('Member limit')} name="member_cap" type="number" min={0} step={1} value={model.member_cap} onChange={set('member_cap')} error={submission.error} placeholder={__('Unlimited')} hint={__('The seats one can buy, the owner aside: 149 for 150 seats. Empty for unlimited.')} />}
                            {!pack && <Field label={__('Maximum number of creators')} name="creator_cap" type="number" min={1} max={1000} step={1} value={model.creator_cap} onChange={set('creator_cap')} error={submission.error} placeholder={__('Unlimited')} hint={__('The owner and the admins count. 1: the owner alone, who invites learners only. Empty for unlimited.')} />}
                            {!pack && <Field label={__('Storage per Creator seat (GB)')} name="storage_cap_gb" type="number" min={0} step="any" value={model.storage_cap_gb} onChange={set('storage_cap_gb')} error={submission.error} placeholder={__('Unlimited')} hint={__('Pooled for the company. Empty for unlimited.')} />}
                            <Field label={pack ? __('Credits of the pack') : __('Credits per Creator seat, per 30 days')} name="creator_credits" type="number" min={0} step={1} value={model.creator_credits} onChange={set('creator_credits')} error={submission.error} hint={pack ? __('Added once to the company’s credit.') : __('Pooled for the whole company every 30 days (including learners). What is left is not carried over.')}>{gauge(model.price, model.creator_credits)}</Field>
                        </div>
                    </Section>
                </>
            )}

            {!pack && activeTab === 'modules' && (
                <div className="grid gap-4">
                    <Section
                        title={__('Included modules & capabilities')}
                        description={__('Choose exactly which product modules and AI capabilities belong to this plan. Locked modules appear with a padlock and an upgrade screen.')}
                        action={(
                            <div className="flex flex-wrap items-center gap-2">
                                <Button type="button" variant="outline" size="sm" onClick={enableAllFeatures}>
                                    {__('Enable all')}
                                </Button>
                                <Button type="button" variant="outline" size="sm" onClick={() => applyTierPreset(model.tier)}>
                                    {__('Reset to tier defaults')}
                                </Button>
                            </div>
                        )}
                    >
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {__(':enabled of :total modules and capabilities active on this plan.', { enabled: enabledCount, total: totalCount })}
                        </p>
                    </Section>
                    {planModuleGroups().map((group) => renderToggleGroup('modules', group))}
                    {planCapabilityGroups().map((group) => renderToggleGroup('capabilities', group))}
                </div>
            )}

            {!pack && activeTab === 'quotas' && (
                <Section
                    title={__('Module quotas')}
                    description={__('Leave a quota empty for unlimited usage (within workspace credits). Set to 0 to block creation.')}
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        {planQuotaList().map((q) => (
                            <Field
                                key={q.key}
                                label={q.label}
                                name={`quota_${q.key}`}
                                type="number"
                                min={0}
                                step={1}
                                value={shown(model.config.quotas?.[q.key])}
                                onChange={(e) => {
                                    const raw = e.target.value;
                                    setConfigSection('quotas', q.key, raw === '' ? null : Math.max(0, Number(raw)));
                                }}
                                placeholder={__('Unlimited')}
                                hint={q.hint}
                            />
                        ))}
                    </div>
                </Section>
            )}

            {!pack && activeTab === 'models' && (
                <Section
                    title={__('Allowed AI models')}
                    description={__('Grant every active platform model automatically, or cherry-pick specific models for this plan.')}
                >
                    <div className="grid gap-4">
                        <Toggle
                            label={__('All active platform models')}
                            hint={__('When enabled, every new model added in Administration › Models becomes available on this plan automatically.')}
                            checked={model.config.models === null}
                            onChange={(all) => {
                                const initialMap = {};
                                for (const m of (aiModelsData?.data || [])) {
                                    if (m.enabled) initialMap[m.key] = true;
                                }
                                setModel((now) => ({
                                    ...now,
                                    config: {
                                        ...now.config,
                                        models: all ? null : initialMap,
                                    },
                                }));
                            }}
                        />
                        {model.config.models !== null && (
                            aiModelsLoading && !aiModelsData ? (
                                <Loading />
                            ) : groupedAiModels.length === 0 ? (
                                <p className="text-sm text-[var(--ds-text-secondary)]">{__('No AI model configured yet.')}</p>
                            ) : (
                                <div className="grid gap-5">
                                    {groupedAiModels.map(([type, items]) => (
                                        <div key={type} className="grid gap-2">
                                            <h3 className="text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">
                                                {modelTypeLabels()[type] || type}
                                            </h3>
                                            <div className="grid gap-2 sm:grid-cols-2">
                                                {items.map((m) => {
                                                    const checked = Boolean(model.config.models?.[m.key]);
                                                    return (
                                                        <label
                                                            key={m.id || m.key}
                                                            className="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 py-2 text-sm"
                                                        >
                                                            <span className="min-w-0">
                                                                <span className="flex flex-wrap items-center gap-1.5 font-medium">
                                                                    <span className="truncate">{m.label || m.name}</span>
                                                                    {!m.enabled && <Badge variant="warning">{__('Disabled globally')}</Badge>}
                                                                </span>
                                                                <span className="block truncate font-mono text-xs text-[var(--ds-text-secondary)]">{m.key}</span>
                                                            </span>
                                                            <Switch
                                                                checked={checked}
                                                                onCheckedChange={(next) => setModel((now) => ({
                                                                    ...now,
                                                                    config: {
                                                                        ...now.config,
                                                                        models: { ...(now.config.models || {}), [m.key]: next },
                                                                    },
                                                                }))}
                                                                aria-label={m.label || m.name}
                                                            />
                                                        </label>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )
                        )}
                    </div>
                </Section>
            )}

            {editing && !pack && (
                <Section>
                    <label className="flex cursor-pointer items-start gap-3">
                        <Checkbox className="mt-0.5" checked={model.update_snapshots} onChange={(e) => setModel({ ...model, update_snapshots: e.target.checked })} />
                        <span>
                            <span className="block text-sm font-medium">{__('Apply to the current subscriptions')}</span>
                            <span className="block text-xs text-[var(--ds-text-secondary)]">{__('The companies already on this plan get its new limits and contents. Their price and billing cycle stay as they are.')}</span>
                        </span>
                    </label>
                </Section>
            )}
            <FormError submission={submission} fields={['title', 'icon', 'member_cap', 'creator_cap', 'storage_cap_gb', 'creator_credits', 'learner_credits']} />
            <Actions cancel="/admin/plans" busy={submission.busy} label={editing ? __('Save changes') : __('Create the plan')} />
        </form>
    );
}

export function PlanScreen({ duplicate = false }) {
    const { id } = useParams();
    const back = { to: '/admin/plans', label: __('Plans') };
    return (
        <>
            <Back {...back} />
            <Record path={id ? `/plans/${id}` : null} back={back}>
                {(plan) => (
                    <>
                        <PageHeader
                            title={!plan ? __('New plan') : duplicate ? __('Copy of :title', { title: plan.title }) : plan.title}
                            description={plan && !duplicate && <Id id={plan.id} />}
                        />
                        <PlanForm key={`${plan?.id || 'new'}-${duplicate}`} plan={plan} duplicate={duplicate} />
                    </>
                )}
            </Record>
        </>
    );
}

/* ------------------------------------------------------ Plan snapshots */

export function SnapshotScreen() {
    const { id } = useParams();
    const back = { to: '/admin/subscriptions', label: __('Subscriptions') };
    return (
        <>
            <Back {...back} />
            <Record path={`/plan-snapshots/${id}`} back={back}>
                {(snapshot, reload) => (
                    <>
                        <PageHeader title={snapshot.title} description={__('The copy of the plan its subscriptions keep, taken on :date.', { date: dateOf(snapshot.created_at) })}>
                            {snapshot.plan && (
                                <ConfirmDialog
                                    trigger={<Button variant="outline"><RefreshCw />{__('Align with the plan')}</Button>}
                                    title={__('Align this copy with the plan?')}
                                    description={__('Every subscription on this copy gets the current limits and contents of the plan. Their price and billing cycle stay as they are.')}
                                    confirm={__('Align')}
                                    destructive={false}
                                    onConfirm={async () => {
                                        await adminApi('POST', `/plan-snapshots/${snapshot.id}/resync`);
                                        toast.success(__('The copy is aligned with the plan.'));
                                        await reload();
                                    }}
                                />
                            )}
                        </PageHeader>
                        <div className="grid gap-4">
                            <Section title={__('Details')}>
                                <Facts
                                    items={[
                                        [__('Plan'), snapshot.plan ? <Link key="p" to={`/admin/plans/${snapshot.plan.id}`} className={badgeLink}>{snapshot.plan.title}</Link> : __('Deleted')],
                                        ...(snapshot.billing_cycle !== 'one-time' && snapshot.tier
                                            ? [[__('Plan tier'), <Badge key="tier" variant={planTierVariant(snapshot.tier)}>{planTierLabels()[snapshot.tier] || snapshot.tier}</Badge>]]
                                            : []),
                                        [__('Billing cycle'), billingCycleLabels()[snapshot.billing_cycle] || snapshot.billing_cycle],
                                        [__('Price'), price(snapshot.price)],
                                        [__('Credits per Creator seat, per 30 days'), snapshot.creator_credits ?? 0],
                                        [__('Member limit'), unlimited(snapshot.member_cap)],
                                        [__('Maximum number of creators'), unlimited(snapshot.creator_cap)],
                                        [__('Storage limit'), unlimited(snapshot.storage_cap_bytes, (b) => __(':count GB', { count: b / GIGABYTE }))],
                                    ]}
                                />
                                {snapshot.description && <p className="mt-4 text-sm text-[var(--ds-text-secondary)]">{snapshot.description}</p>}
                                {(snapshot.feature_list || []).length > 0 && (
                                    <ul className="mt-4 grid gap-1.5 text-sm">
                                        {snapshot.feature_list.map((f) => (
                                            <li key={f.title} className={`flex items-center gap-2 ${f.is_included ? '' : 'text-[var(--ds-text-secondary)] line-through'}`}>
                                                {f.is_included ? <Check className="size-4 text-[var(--ds-green)]" aria-hidden /> : <X className="size-4" aria-hidden />}{f.title}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Section>
                            {snapshot.billing_cycle !== 'one-time' && snapshot.config && (
                                <Section title={__('Included modules & capabilities')}>
                                    <div className="flex flex-wrap gap-1.5">
                                        {planFeatureList().map((feat) => {
                                            const active = Boolean(snapshot.resolved_features?.[feat.key]);
                                            return (
                                                <Badge key={feat.key} variant={active ? 'success' : 'outline'} className={active ? '' : 'opacity-50 line-through'}>
                                                    {feat.label}
                                                </Badge>
                                            );
                                        })}
                                    </div>
                                    <dl className="mt-4 grid gap-3 border-t border-[var(--ds-border-divider)] pt-4 sm:grid-cols-2">
                                        {planQuotaList().map((q) => (
                                            <div key={q.key} className="min-w-0">
                                                <dt className="text-xs text-[var(--ds-text-secondary)]">{q.label}</dt>
                                                <dd className="text-sm font-medium">{unlimited(snapshot.config?.quotas?.[q.key])}</dd>
                                            </div>
                                        ))}
                                        <div className="min-w-0">
                                            <dt className="text-xs text-[var(--ds-text-secondary)]">{__('AI Models')}</dt>
                                            <dd className="text-sm font-medium">
                                                {snapshot.config?.models === null
                                                    ? __('All active platform models')
                                                    : __(':count selected models', { count: Object.values(snapshot.config.models || {}).filter(Boolean).length })}
                                            </dd>
                                        </div>
                                    </dl>
                                </Section>
                            )}
                            <LatestOrders query={`plan_snapshot=${snapshot.id}`} />
                        </div>
                    </>
                )}
            </Record>
        </>
    );
}

/* ------------------------------------------------------- Subscriptions */

export function SubscriptionScreen() {
    const { id } = useParams();
    const back = { to: '/admin/subscriptions', label: __('Subscriptions') };
    return (
        <>
            <Back {...back} />
            <Record path={`/subscriptions/${id}`} back={back}>
                {(sub, reload) => {
                    if (!sub) return null;
                    const plan = sub.plan;
                    const cancellable = ['active', 'trialing'].includes(sub.status) && sub.renew_at;
                    return (
                        <>
                            <PageHeader title={sub.workspace?.name || plan?.title || __('Subscription')} description={<Id id={sub.id} />}>
                                {cancellable && (
                                    <ConfirmDialog
                                        trigger={<Button variant="outline">{__('Cancel the subscription')}</Button>}
                                        title={__('Cancel the subscription to :plan for :company?', { plan: plan?.title || '', company: sub.workspace?.name || '' })}
                                        description={__('It will not renew; access ends with the current period.')}
                                        confirm={__('Cancel the subscription')}
                                        onConfirm={async () => {
                                            await adminApi('DELETE', `/subscriptions/${sub.id}`);
                                            await reload();
                                            toast.success(__('Subscription cancelled.'));
                                        }}
                                    />
                                )}
                            </PageHeader>
                            <div className="grid gap-4">
                                <Section title={__('Subscription')}>
                                    <Facts
                                        items={[
                                            [__('Status'), <Status key="s" status={sub.status} labels={subscriptionStatusLabels()} />],
                                            sub.workspace && [__('Company'), <Link key="w" to={`/admin/workspaces/${sub.workspace.id}`} className={badgeLink}>{sub.workspace.name}</Link>],
                                            plan && [__('Plan'), <Link key="p" to={`/admin/plan-snapshots/${plan.id}`} className={badgeLink}>{plan.title}</Link>],
                                            plan?.billing_cycle && [__('Billing cycle'), billingCycleLabels()[plan.billing_cycle] || plan.billing_cycle],
                                            [__('Started on'), dateOf(sub.created_at)],
                                            sub.trial_period_days > 0 && [__('Trial'), __(':count days', { count: sub.trial_period_days })],
                                            ['active', 'trialing'].includes(sub.status) && sub.renew_at && [__('Renews on'), dateOf(sub.renew_at)],
                                            sub.cancel_at && [__('Ends on'), dateOf(sub.cancel_at)],
                                            sub.canceled_at && [__('Cancelled on'), dateOf(sub.canceled_at)],
                                            sub.ended_at && [__('Ended on'), dateOf(sub.ended_at)],
                                            sub.paid_until && [__('Paid until'), dateOf(sub.paid_until)],
                                            sub.payment_gateway && [__('Payment'), sub.payment_gateway],
                                            sub.external_id && [__('Reference'), sub.external_id],
                                        ]}
                                    />
                                </Section>
                                <Section title={__('Order')}>
                                    {sub.order
                                        ? (
                                            <Facts
                                                items={[
                                                    [__('Order'), <Link key="o" to={`/admin/orders/${sub.order.id}`} className={badgeLink}>{dateOf(sub.order.created_at)}</Link>],
                                                    [__('Status'), <Status key="s" status={sub.order.status} labels={orderStatusLabels()} />],
                                                    [__('Total'), price(sub.order.total, sub.order.currency?.code || currencyCode())],
                                                ]}
                                            />
                                        )
                                        : <p className="text-sm text-[var(--ds-text-secondary)]">{__('Given without any charge')}</p>}
                                </Section>
                            </div>
                        </>
                    );
                }}
            </Record>
        </>
    );
}

/* -------------------------------------------------------------- Orders */

export function OrderScreen() {
    const { id } = useParams();
    const back = { to: '/admin/orders', label: __('Orders') };
    return (
        <>
            <Back {...back} />
            <Record path={`/orders/${id}`} back={back}>
                {(order, reload) => {
                    if (!order) return null;
                    const code = order.currency?.code || currencyCode();
                    return (
                        <>
                            <PageHeader title={order.workspace?.name || order.plan?.title || __('Order')} description={<Id id={order.id} />}>
                                {order.status === 'pending' && (
                                    <ConfirmDialog
                                        trigger={<Button variant="outline">{__('Reject the order')}</Button>}
                                        title={__('Reject this order?')}
                                        description={__('The order is cancelled for good. This cannot be undone.')}
                                        confirm={__('Reject the order')}
                                        onConfirm={async () => {
                                            await adminApi('DELETE', `/orders/${order.id}/reject`);
                                            await reload();
                                            toast.success(__('Order rejected.'));
                                        }}
                                    />
                                )}
                            </PageHeader>
                            <div className="grid gap-4">
                                <Section title={__('Order')}>
                                    <Facts
                                        items={[
                                            [__('Status'), <Status key="s" status={order.status} labels={orderStatusLabels()} />],
                                            order.workspace && [__('Company'), <Link key="w" to={`/admin/workspaces/${order.workspace.id}`} className={badgeLink}>{order.workspace.name}</Link>],
                                            order.plan && [__('Plan'), <Link key="p" to={`/admin/plan-snapshots/${order.plan.id}`} className={badgeLink}>{order.plan.title}</Link>],
                                            order.plan?.billing_cycle && [__('Billing cycle'), billingCycleLabels()[order.plan.billing_cycle] || order.plan.billing_cycle],
                                            [__('Created on'), dateOf(order.created_at)],
                                            order.payment_gateway && [__('Payment'), order.payment_gateway],
                                            order.external_id && [__('Reference'), order.external_id],
                                        ]}
                                    />
                                </Section>
                                <Section title={__('Amount')}>
                                    <Facts
                                        items={[
                                            [__('Subtotal'), price(order.subtotal, code)],
                                            order.discount > 0 && [__('Discount'), `−${price(order.discount, code)}`],
                                            order.coupon && [__('Coupon'), <Link key="c" to={`/admin/coupons/${order.coupon.id}`} className={badgeLink}>{order.coupon.code}</Link>],
                                            [__('Total'), price(order.total, code)],
                                        ]}
                                    />
                                </Section>
                                {order.subscription && (
                                    <Section title={__('Subscription')} action={<Button asChild variant="ghost" size="sm"><Link to={`/admin/subscriptions/${order.subscription.id}`}>{__('See the details')}</Link></Button>}>
                                        <SubscriptionSummary subscription={{ ...order.subscription, order }} />
                                    </Section>
                                )}
                            </div>
                        </>
                    );
                }}
            </Record>
        </>
    );
}

/* ------------------------------------------------------------- Coupons */

const newCode = () => Array.from({ length: 8 }, () => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'[Math.floor(Math.random() * 36)]).join('');
const dayOf = (timestamp) => (timestamp ? new Date(timestamp * 1000).toISOString().slice(0, 10) : '');
const timestampOf = (day) => (day ? Math.floor(new Date(`${day}T00:00:00`).getTime() / 1000) : null);

function CouponForm({ coupon }) {
    const navigate = useNavigate();
    const plans = usePlans();
    const code = currencyCode();
    const digits = (type) => (type === 'percentage' ? 2 : decimals(code));
    const [model, setModel] = useState(() => ({
        title: coupon?.title || '',
        code: coupon?.code || newCode(),
        discount_type: coupon?.discount_type || 'percentage',
        amount: coupon ? ((coupon.amount || 0) / 10 ** digits(coupon.discount_type)).toFixed(digits(coupon.discount_type)) : '',
        plan: coupon?.plan?.id || NONE,
        billing_cycle: coupon?.billing_cycle || NONE,
        active: coupon ? coupon.status === 1 : true,
        starts_at: dayOf(coupon?.starts_at),
        expires_at: dayOf(coupon?.expires_at),
        cycle_count: shown(coupon?.cycle_count),
        redemption_limit: shown(coupon?.redemption_limit),
    }));
    const set = (name) => (event) => setModel({ ...model, [name]: event.target.value });

    const submission = useSubmit(async () => {
        const data = {
            title: model.title,
            status: model.active ? 1 : 0,
            plan: model.plan === NONE ? null : model.plan,
            billing_cycle: model.plan !== NONE || model.billing_cycle === NONE ? null : model.billing_cycle,
            starts_at: timestampOf(model.starts_at),
            expires_at: timestampOf(model.expires_at),
            redemption_limit: cap(model.redemption_limit),
        };
        if (coupon) {
            await adminApi('PATCH', `/coupons/${coupon.id}`, data);
            toast.success(__('Coupon has been updated successfully!'));
        } else {
            const created = await adminApi('POST', '/coupons', {
                ...data,
                code: model.code,
                discount_type: model.discount_type,
                amount: Math.round(Number(String(model.amount).replace(',', '.')) * 10 ** digits(model.discount_type)),
                cycle_count: cap(model.cycle_count),
            });
            toast.success(__('Coupon has been created successfully!'));
            navigate(`/admin/coupons/${created.id}`, { replace: true });
        }
    });

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            <Section title={__('Discount')}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={__('Title')} name="title" value={model.title} onChange={set('title')} error={submission.error} required maxLength={255} />
                    <div className="grid gap-1.5">
                        <Label htmlFor="code">{__('Code')}</Label>
                        <div className="flex gap-2">
                            <input id="code" value={model.code} readOnly className="h-9 min-w-0 flex-1 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-fill-ghost-hover)] px-3 font-mono text-sm" />
                            {coupon
                                ? <Button type="button" variant="outline" size="icon" aria-label={__('Copy the code')} onClick={() => navigator.clipboard.writeText(model.code).then(() => toast.success(__('Code copied.')))}><Copy /></Button>
                                : <Button type="button" variant="outline" size="icon" aria-label={__('Another code')} onClick={() => setModel({ ...model, code: newCode() })}><RefreshCw /></Button>}
                        </div>
                    </div>
                    <Choice
                        id="discount_type"
                        label={__('Type of discount')}
                        value={model.discount_type}
                        onValueChange={(discount_type) => setModel({ ...model, discount_type })}
                        disabled={Boolean(coupon)}
                        options={[{ value: 'percentage', label: __('Percentage') }, { value: 'fixed', label: __('Fixed amount') }]}
                    />
                    <div className="grid gap-1.5">
                        <Label htmlFor="amount">{__('Amount')} ({model.discount_type === 'percentage' ? '%' : code})</Label>
                        <input
                            id="amount"
                            inputMode="decimal"
                            required
                            disabled={Boolean(coupon)}
                            value={model.amount}
                            onChange={set('amount')}
                            className="h-9 w-full rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-sm tabular-nums focus:outline-none focus-visible:border-[var(--ds-text-muted)] disabled:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-60"
                        />
                    </div>
                </div>
            </Section>
            <Section title={__('Who can use it')}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Choice
                        id="plan"
                        label={__('Plan')}
                        value={model.plan}
                        onValueChange={(plan) => setModel({ ...model, plan })}
                        options={[{ value: NONE, label: __('Every plan') }, ...plans.map((p) => ({ value: p.id, label: `${p.title} · ${billingCycleLabels()[p.billing_cycle] || p.billing_cycle}` }))]}
                    />
                    <Choice
                        id="billing_cycle"
                        label={__('Billing cycle')}
                        value={model.plan === NONE ? model.billing_cycle : NONE}
                        onValueChange={(billing_cycle) => setModel({ ...model, billing_cycle })}
                        disabled={model.plan !== NONE}
                        options={[{ value: NONE, label: __('Every cycle') }, ...['monthly', 'yearly'].map((value) => ({ value, label: billingCycleLabels()[value] }))]}
                        hint={model.plan !== NONE ? __('Set by the chosen plan.') : null}
                    />
                </div>
            </Section>
            <Section title={__('Settings')}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="sm:col-span-2">
                        <Toggle label={__('Active')} hint={__('An inactive coupon is refused at payment.')} checked={model.active} onChange={(active) => setModel({ ...model, active })} />
                    </div>
                    <DateField label={__('Valid from')} name="starts_at" value={model.starts_at ?? ''} onChange={(day) => setModel({ ...model, starts_at: day })} error={submission.error} hint={__('Empty to start at once.')} />
                    <DateField label={__('Valid until')} name="expires_at" value={model.expires_at ?? ''} onChange={(day) => setModel({ ...model, expires_at: day })} error={submission.error} hint={__('Empty for no end.')} />
                    <Field
                        label={__('Payments discounted')}
                        name="cycle_count"
                        type="number"
                        min={0}
                        step={1}
                        disabled={Boolean(coupon)}
                        value={model.cycle_count}
                        onChange={set('cycle_count')}
                        error={submission.error}
                        placeholder={__('Every payment')}
                        hint={__('3 discounts the first three payments only. Empty for every payment.')}
                    />
                    <Field
                        label={__('Times it can be used')}
                        name="redemption_limit"
                        type="number"
                        min={coupon?.redemption_count || 0}
                        step={1}
                        value={model.redemption_limit}
                        onChange={set('redemption_limit')}
                        error={submission.error}
                        placeholder={__('Unlimited')}
                        hint={coupon?.redemption_count > 0 ? __('Used :count times already.', { count: coupon.redemption_count }) : __('Empty for unlimited.')}
                    />
                </div>
            </Section>
            {coupon?.id && coupon?.code && <LatestOrders query={`coupon=${encodeURIComponent(coupon.id)}`} title={__('Latest uses')} />}
            <FormError submission={submission} fields={['title', 'starts_at', 'expires_at', 'cycle_count', 'redemption_limit']} />
            <Actions cancel="/admin/coupons" busy={submission.busy} label={coupon ? __('Save changes') : __('Create the coupon')} />
        </form>
    );
}

export function CouponScreen() {
    const { id } = useParams();
    const back = { to: '/admin/coupons', label: __('Coupons') };
    return (
        <>
            <Back {...back} />
            <Record path={id ? `/coupons/${id}` : null} back={back}>
                {(coupon) => (
                    <>
                        <PageHeader title={coupon ? coupon.title : __('New coupon')} description={coupon && <Id id={coupon.id} />} />
                        <CouponForm key={coupon?.id || 'new'} coupon={coupon} />
                    </>
                )}
            </Record>
        </>
    );
}
