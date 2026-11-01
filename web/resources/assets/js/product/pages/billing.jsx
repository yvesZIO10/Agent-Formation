import { Link, useNavigate, useParams } from 'react-router-dom';
import { useEffect, useState } from 'react';
import { Check, CreditCard, Printer, ReceiptText } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, ErrorAlert, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, cn, dateOf, gigabytes, humanError, money, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Alert, Badge, Card, Progress } from '../ui/misc';

const cycleLabel = (cycle) => ({
    monthly: __('per month'),
    yearly: __('per year'),
}[cycle] || '');

const orderStates = () => ({
    completed: { label: __('Paid'), variant: 'success' },
    processing: { label: __('Paid'), variant: 'success' },
    pending: { label: __('Waiting for payment'), variant: 'warning' },
    draft: { label: __('Waiting for payment'), variant: 'warning' },
    failed: { label: __('Payment failed'), variant: 'destructive' },
    cancelled: { label: __('Cancelled'), variant: 'outline' },
});

const subscriptionState = (subscription) => {
    if (!subscription.is_entitled) {
        return { label: __('Expired'), variant: 'destructive' };
    }
    return subscription.status === 'canceled'
        ? { label: __('Cancelled, usable until the due date'), variant: 'warning' }
        : { label: __('Active'), variant: 'success' };
};

function Quota({ label, used, cap, format = (value) => value }) {
    const value = cap ? (used / cap) * 100 : 0;
    return (
        <div>
            <div className="mb-1.5 flex items-baseline justify-between gap-3 text-sm">
                <span>{label}</span>
                <span className="text-muted-foreground">{format(used)} / {cap === null ? __('unlimited') : format(cap)}</span>
            </div>
            <Progress value={value} aria-label={label} />
        </div>
    );
}

function Orders() {
    const { data, error, loading, reload } = useResource(() => api('GET', '/api/billing/orders?sort=created_at:desc&limit=25'));

    if (loading) {
        return <Loading rows={2} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    const orders = data.data.filter((order) => order.status !== 'draft');
    if (orders.length === 0) {
        return <EmptyState icon={ReceiptText} title={__('No receipt yet')}>{__('Your receipts will appear here after your first payment.')}</EmptyState>;
    }

    return (
        <Card>
            <ul className="divide-y divide-border">
                {orders.map((order) => {
                    const state = orderStates()[order.status] || orderStates().pending;
                    return (
                        <li key={order.id}>
                            <Link to={`/app/billing/orders/${order.id}/receipt`} className="flex flex-col gap-1 p-4 hover:bg-accent/50 sm:flex-row sm:items-center sm:gap-4">
                                <span className="text-sm sm:w-40">{dateOf(order.created_at)}</span>
                                <span className="min-w-0 flex-1 truncate text-sm font-medium">{order.plan.title}</span>
                                <span className="text-sm tabular-nums">{money(order.total, order.currency.code)}</span>
                                <Badge variant={state.variant} className="w-fit sm:w-36 sm:justify-center">{state.label}</Badge>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

export function Billing() {
    const { role, reload: reloadSession } = useSession();
    const { data, error, loading, reload } = useResource(() => (role === 'owner' ? api('GET', '/api/billing/overview') : null));

    if (role !== 'owner') {
        return <><PageHeader title={__('Subscription')} /><Forbidden /></>;
    }

    const subscription = data?.subscription;
    const state = subscription ? subscriptionState(subscription) : null;

    return (
        <>
            <PageHeader title={__('Subscription')} description={__('Your plan, what you have used, and your receipts.')}>
                {data && <Button asChild variant={subscription?.is_entitled ? 'outline' : 'default'}><Link to="/app/billing/plans">{subscription?.is_entitled ? __('Change plan') : __('Choose a plan')}</Link></Button>}
            </PageHeader>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid gap-6">
                    {!subscription
                        ? (
                            <EmptyState icon={CreditCard} title={__('No subscription yet')} action={<Button asChild><Link to="/app/billing/plans">{__('See the plans')}</Link></Button>}>
                                {__('Take out a subscription to invite your colleagues.')}
                            </EmptyState>
                        )
                        : (
                            <Card className="grid gap-6 p-5 sm:p-6 md:grid-cols-2">
                                <div>
                                    <p className="text-sm text-muted-foreground">{__('Current plan')}</p>
                                    <p className="mt-1 font-serif text-xl font-semibold">{subscription.plan.title}</p>
                                    <Badge variant={state.variant} className="mt-2">{state.label}</Badge>
                                    <dl className="mt-4 grid gap-1 text-sm">
                                        <div className="flex justify-between gap-3">
                                            <dt className="text-muted-foreground">{__('Paid until')}</dt>
                                            <dd>{dateOf(subscription.paid_until)}</dd>
                                        </div>
                                        <div className="flex justify-between gap-3">
                                            <dt className="text-muted-foreground">{__('Renewal')}</dt>
                                            <dd>{subscription.auto_renews ? __('automatic, by card') : __('manual')}</dd>
                                        </div>
                                    </dl>
                                    {subscription.is_entitled && subscription.status !== 'canceled' && (
                                        <ConfirmDialog
                                            trigger={<Button variant="outline" size="sm" className="mt-4">{__('Cancel the subscription')}</Button>}
                                            title={__('Cancel the subscription?')}
                                            description={__('You keep access until :date. Nothing more will be charged.', { date: dateOf(subscription.paid_until) })}
                                            confirm={__('Cancel the subscription')}
                                            onConfirm={async () => {
                                                await api('DELETE', '/api/billing/subscription');
                                                await Promise.all([reload(), reloadSession()]);
                                                toast.success(__('Subscription cancelled.'));
                                            }}
                                        />
                                    )}
                                </div>
                                <div className="grid content-start gap-4" data-testid="quotas">
                                    <Quota label={__('Members')} used={data.usage.members.used} cap={data.usage.members.cap} />
                                    <Quota label={__('Storage (GB)')} used={data.usage.storage_bytes.used} cap={data.usage.storage_bytes.cap} format={gigabytes} />
                                    <Quota
                                        label={__('Video minutes this period')}
                                        used={Math.ceil(data.usage.video_seconds.used / 60)}
                                        cap={data.usage.video_seconds.cap === null ? null : Math.floor(data.usage.video_seconds.cap / 60)}
                                    />
                                </div>
                            </Card>
                        )}
                    <section>
                        <h2 className="mb-3 text-lg font-semibold">{__('Receipts')}</h2>
                        <Orders />
                    </section>
                </div>
            )}
        </>
    );
}

function Plan({ plan, current, ready, reloading }) {
    const navigate = useNavigate();
    const { workspace } = useSession();
    const submission = useSubmit(async () => {
        const answer = await api('POST', '/api/billing/checkout', { id: plan.id, gateway: 'paystack' });
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        navigate(`/app/billing/orders/${answer.id}/receipt`);
    });
    const price = plan.sale_price ?? plan.price;

    return (
        <Card className={cn('flex flex-col p-5', current && 'border-primary')}>
            <h2 className="text-lg font-semibold">{plan.title.replace(/^PROVISOIRE - /, '')}</h2>
            <p className="mt-2">
                <span className="font-serif text-2xl font-semibold tabular-nums">{money(price)}</span>
                <span className="text-sm text-muted-foreground"> {cycleLabel(plan.billing_cycle)}</span>
            </p>
            <ul className="mt-4 grid flex-1 content-start gap-1.5 text-sm [&_svg]:mt-0.5 [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-primary">
                <li className="flex gap-2"><Check aria-hidden />{plan.member_cap === null ? __('Unlimited members') : __(':count members', { count: plan.member_cap })}</li>
                <li className="flex gap-2"><Check aria-hidden />{plan.storage_cap_bytes === null ? __('Unlimited storage') : __(':count GB of storage', { count: gigabytes(plan.storage_cap_bytes) })}</li>
                <li className="flex gap-2"><Check aria-hidden />{plan.video_minutes_cap === null ? __('Unlimited video minutes') : __(':count minutes of video', { count: plan.video_minutes_cap })}</li>
                {plan.feature_list.filter((feature) => feature.is_included).map((feature) => (
                    <li key={feature.title} className="flex gap-2"><Check aria-hidden />{feature.title}</li>
                ))}
            </ul>
            <div className="mt-5 grid gap-2">
                <FormError submission={submission} />
                {current
                    ? <Button variant="outline" disabled>{__('Your current plan')}</Button>
                    : <Button busy={submission.busy} disabled={!ready || reloading || !workspace} onClick={() => submission.submit()}>{__('Pay and activate')}</Button>}
            </div>
        </Card>
    );
}

export function Plans() {
    const { role } = useSession();
    const { data, error, loading, reload } = useResource(async () => {
        if (role !== 'owner') {
            return null;
        }
        const [plans, overview] = await Promise.all([
            api('GET', '/api/billing/plans?sort=superiority:asc'),
            api('GET', '/api/billing/overview'),
        ]);
        return { plans: plans.data, overview };
    });

    if (role !== 'owner') {
        return <><PageHeader title={__('Plans')} /><Forbidden /></>;
    }

    const ready = data?.overview.gateways.includes('paystack');
    const subscription = data?.overview.subscription;

    return (
        <>
            <PageHeader title={__('Plans')} description={__('One price per company, learners included. Payment by card or mobile money, in CFA francs.')} />
            {loading && !data && <Loading rows={3} />}
            {error && <LoadError error={error} retry={reload} />}
            {data && !ready && (
                <Alert variant="warning" className="mb-4">
                    <CreditCard />
                    <span>{__('Online payment is not set up yet. Contact the platform administrator.')}</span>
                </Alert>
            )}
            {data && subscription?.is_entitled && (
                <Alert className="mb-4">
                    <CreditCard />
                    <span>{__('The plan you pay for now replaces your current plan.')}</span>
                </Alert>
            )}
            {data && data.plans.length === 0 && <EmptyState title={__('No plan is available for the moment')} />}
            {data && (
                <div className="grid gap-4 md:grid-cols-3" data-testid="plans">
                    {data.plans.map((plan) => (
                        <Plan
                            key={plan.id}
                            plan={plan}
                            ready={ready}
                            current={subscription?.is_entitled && subscription.plan.id === plan.snapshot?.id}
                        />
                    ))}
                </div>
            )}
        </>
    );
}

export function Receipt() {
    const { id } = useParams();
    const { role, reload: reloadSession } = useSession();
    const { data: order, error, loading, reload } = useResource(() => (role === 'owner' ? api('GET', `/api/billing/orders/${id}`) : null), id);
    const [attempts, setAttempts] = useState(0);
    const waiting = order && ['pending', 'draft', 'processing'].includes(order.status);

    // The return from the provider can come before its confirmation.
    useEffect(() => {
        if (!waiting || attempts >= 10) {
            return undefined;
        }
        const timer = setTimeout(() => {
            setAttempts(attempts + 1);
            reload();
        }, 3000);
        return () => clearTimeout(timer);
    }, [waiting, attempts, reload]);

    useEffect(() => {
        if (order?.status === 'completed') {
            reloadSession();
        }
    }, [order?.status]);

    if (role !== 'owner') {
        return <><PageHeader title={__('Receipt')} /><Forbidden /></>;
    }

    const state = order ? orderStates()[order.status] || orderStates().pending : null;

    return (
        <>
            <PageHeader title={__('Receipt')}>
                <Button variant="outline" asChild><Link to="/app/billing">{__('Back to the subscription')}</Link></Button>
                {order && <Button variant="outline" size="icon" onClick={() => window.print()} aria-label={__('Print')}><Printer /></Button>}
            </PageHeader>
            {loading && !order && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {order && (
                <Card className="p-5 sm:p-8">
                    {order.status === 'failed' && <div className="mb-4"><ErrorAlert>{__('The payment did not go through. No money was taken: you can try again from the plans.')}</ErrorAlert></div>}
                    {waiting && <Alert variant="warning" className="mb-4"><CreditCard /><span>{__('We are waiting for the confirmation of the payment. This page updates by itself.')}</span></Alert>}
                    <div className="flex items-start justify-between gap-4">
                        <div>
                            <p className="font-serif text-xl font-semibold">{order.plan.title}</p>
                            <p className="text-sm text-muted-foreground">{dateOf(order.created_at)}</p>
                        </div>
                        <Badge variant={state.variant}>{state.label}</Badge>
                    </div>
                    <dl className="mt-6 grid gap-2 border-t border-border pt-4 text-sm">
                        <div className="flex justify-between gap-3"><dt className="text-muted-foreground">{__('Reference')}</dt><dd className="break-all text-right font-mono text-xs">{order.id}</dd></div>
                        <div className="flex justify-between gap-3"><dt className="text-muted-foreground">{__('Subtotal')}</dt><dd className="tabular-nums">{money(order.subtotal, order.currency.code)}</dd></div>
                        {order.discount > 0 && <div className="flex justify-between gap-3"><dt className="text-muted-foreground">{__('Discount')}</dt><dd className="tabular-nums">−{money(order.discount, order.currency.code)}</dd></div>}
                        {order.tax > 0 && <div className="flex justify-between gap-3"><dt className="text-muted-foreground">{__('Tax')}</dt><dd className="tabular-nums">{money(order.tax, order.currency.code)}</dd></div>}
                        <div className="mt-2 flex justify-between gap-3 border-t border-border pt-3 text-base font-semibold"><dt>{__('Total')}</dt><dd className="tabular-nums">{money(order.total, order.currency.code)}</dd></div>
                    </dl>
                </Card>
            )}
        </>
    );
}
