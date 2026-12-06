import { Link, useNavigate, useParams } from 'react-router-dom';
import { useEffect, useState } from 'react';
import { Check, CreditCard, Printer, ReceiptText } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, ErrorAlert, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, cn, dateOf, gigabytes, humanError, money, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Label, NumberInput } from '../ui/input';
import { Alert, Badge, Card, Progress } from '../ui/misc';
import { Checkbox } from '../ui/switch';

const cycleLabel = (cycle) => ({
    monthly: __('per month'),
    yearly: __('per year'),
}[cycle] || '');

const credits = (value) => Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 });

/** A top-up says its credits; any other order, its plan. */
const orderTitle = (order) => (order.kind === 'topup' ? __('Top-up of :count credits', { count: credits(order.credits) }) : order.plan.title);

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

/** Two numbers of seats, Creator and Learner: what the owner buys, as in Claude Team. */
function SeatInputs({ creators, learners, setCreators, setLearners, min }) {
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <div className="grid gap-1.5">
                <Label htmlFor="creator_seats">{__('Creator seats')}</Label>
                <NumberInput id="creator_seats" min={min.creator} max={1000} value={creators} onChange={(event) => setCreators(Number(event.target.value))} />
                <p className="text-xs text-muted-foreground">{__('The owner, the admins and the creators: they make tutorials.')}</p>
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="learner_seats">{__('Learner seats')}</Label>
                <NumberInput id="learner_seats" min={min.learner} max={100000} value={learners} onChange={(event) => setLearners(Number(event.target.value))} />
                <p className="text-xs text-muted-foreground">{__('The employees who follow the tutorials.')}</p>
            </div>
        </div>
    );
}

/**
 * The seats of the subscription, as Claude Team: more seats are paid at once at
 * the prorata and usable once paid; fewer seats take effect at the renewal.
 */
function Seats({ seats, paidUntil, reload }) {
    const [creators, setCreators] = useState(seats.creator.next ?? seats.creator.bought);
    const [learners, setLearners] = useState(seats.learner.next ?? seats.learner.bought);
    const submission = useSubmit(async () => {
        const answer = await api('POST', '/api/billing/seats', { creator_seats: creators, learner_seats: learners });
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        await reload();
        toast.success(__('Seats updated.'));
    });
    const added = Math.max(0, creators - seats.creator.bought) * seats.creator.prorata
        + Math.max(0, learners - seats.learner.bought) * seats.learner.prorata;
    const fewer = creators < seats.creator.bought || learners < seats.learner.bought;
    const changed = creators !== (seats.creator.next ?? seats.creator.bought) || learners !== (seats.learner.next ?? seats.learner.bought);
    const row = (label, type) => (
        <div className="flex justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="tabular-nums">
                {__(':taken taken out of :bought', { taken: type.taken, bought: type.bought })}
                {type.next !== type.bought && <span className="text-muted-foreground"> · {__(':count from the renewal', { count: type.next })}</span>}
            </dd>
        </div>
    );

    return (
        <Card className="grid gap-4 p-5 sm:p-6" data-testid="seats">
            <div>
                <h2 className="text-lg font-semibold">{__('Seats')}</h2>
                <p className="text-sm text-muted-foreground">{__('One seat per person. A seat added is paid now for what is left of the period; fewer seats take effect at the renewal, with no refund.')}</p>
            </div>
            <dl className="grid gap-1 text-sm">
                {row(__('Creator seats'), seats.creator)}
                {row(__('Learner seats'), seats.learner)}
                {seats.next_charge !== null && (
                    <div className="flex justify-between gap-3">
                        <dt className="text-muted-foreground">{__('Next charge')}</dt>
                        <dd className="tabular-nums">{money(seats.next_charge)} · {dateOf(paidUntil)}</dd>
                    </div>
                )}
            </dl>
            <form className="grid gap-3" onSubmit={submission.submit}>
                <FormError submission={submission} />
                <SeatInputs creators={creators} learners={learners} setCreators={setCreators} setLearners={setLearners} min={{ creator: seats.creator.taken, learner: seats.learner.taken }} />
                {changed && (
                    <p className="text-sm" data-testid="seats-summary">
                        {added > 0 && __('To pay now: :amount.', { amount: money(added) })}{' '}
                        {fewer && __('The fewer seats take effect on :date.', { date: dateOf(paidUntil) })}
                    </p>
                )}
                <Button type="submit" busy={submission.busy} disabled={!changed} className="justify-self-end">
                    {added > 0 ? __('Pay and add the seats') : __('Save the seats')}
                </Button>
            </form>
        </Card>
    );
}

const minutesOf = (seconds) => Math.ceil(seconds / 60);
const limitText = (value) => (value === '' || value === null || value === undefined ? null : Number(value));

/**
 * The minutes of each creator, and the minutes in advance, as the usage page
 * of Claude Team: each Creator seat has its minutes; beyond, the minutes bought
 * in advance take over, within the caps the owner sets.
 */
function Minutes({ minutes, reload }) {
    const { credits, people } = minutes;
    const [enabled, setEnabled] = useState(credits.enabled);
    const [limit, setLimit] = useState(credits.limit_seconds === null ? '' : String(credits.limit_seconds / 60));
    const [limits, setLimits] = useState(() => Object.fromEntries(people.map((person) => [person.id, person.limit_seconds === null ? '' : String(person.limit_seconds / 60)])));
    const [buy, setBuy] = useState(60);
    const save = useSubmit(async () => {
        await api('PUT', '/api/billing/credits', {
            enabled,
            limit_minutes: limitText(limit),
            members: people.map((person) => ({ id: person.id, limit_minutes: limitText(limits[person.id]) })),
        });
        await reload();
        toast.success(__('Settings saved.'));
    });
    const purchase = useSubmit(async () => {
        const answer = await api('POST', '/api/billing/credits', { minutes: buy });
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        await reload();
        toast.success(__('Minutes added.'));
    });
    const included = minutes.per_creator_seconds;

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="minutes">
            <div>
                <h2 className="text-lg font-semibold">{__('Minutes of video')}</h2>
                <p className="text-sm text-muted-foreground">
                    {included === null ? __('Each creator has unlimited minutes.') : __('Each Creator seat comes with :count minutes per 30 days. One who reaches theirs does not hold the others back.', { count: minutesOf(included) })}
                </p>
            </div>
            <ul className="grid gap-3">
                {people.map((person) => (
                    <li key={person.id} className="grid gap-1.5">
                        <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                            <span className="font-medium">{person.name}</span>
                            <span className="text-muted-foreground tabular-nums">
                                {included === null ? __(':count min', { count: minutesOf(person.used_seconds) }) : `${minutesOf(person.used_seconds)} / ${minutesOf(included)} min`}
                                {person.credit_seconds > 0 && ` · ${__(':count min in advance this month', { count: minutesOf(person.credit_seconds) })}`}
                                {person.connector_calls > 0 && ` · dont connecteurs : ${person.connector_calls} appel${person.connector_calls > 1 ? 's' : ''}`}
                            </span>
                        </div>
                        {included !== null && <Progress value={(person.used_seconds / included) * 100} aria-label={person.name} />}
                    </li>
                ))}
            </ul>
            {minutes.extra_minute_price !== null && (
                <div className="grid gap-4 border-t border-border pt-5">
                    <div>
                        <h3 className="font-semibold">{__('Minutes in advance')}</h3>
                        <p className="text-sm text-muted-foreground">{__('Bought in advance, they take over when a creator has used their minutes. Valid 12 months, not refunded.')}</p>
                        <p className="mt-2 text-sm tabular-nums">{__('Balance: :count min', { count: Math.floor(credits.balance_seconds / 60) })} · {__('Spent this month: :count min', { count: minutesOf(credits.spent_seconds) })}</p>
                    </div>
                    <form className="flex flex-wrap items-end gap-3" onSubmit={purchase.submit}>
                        <div className="grid gap-1.5">
                            <Label htmlFor="buy_minutes">{__('Minutes to buy')}</Label>
                            <NumberInput id="buy_minutes" min={1} max={100000} value={buy} onChange={(event) => setBuy(Number(event.target.value))} className="w-32" />
                        </div>
                        <Button type="submit" busy={purchase.busy} disabled={buy < 1}>{__('Pay :amount', { amount: money(buy * minutes.extra_minute_price) })}</Button>
                        <FormError submission={purchase} />
                    </form>
                    <form className="grid gap-3" onSubmit={save.submit}>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={enabled} onChange={(event) => setEnabled(event.target.checked)} />
                            {__('Use the minutes in advance when a creator has used theirs')}
                        </label>
                        <div className="grid gap-1.5 sm:max-w-xs">
                            <Label htmlFor="credit_limit">{__('Monthly cap for the company (min)')}</Label>
                            <NumberInput id="credit_limit" min={0} value={limit} placeholder={__('No cap')} onChange={(event) => setLimit(event.target.value)} />
                        </div>
                        <div className="grid gap-2">
                            <p className="text-sm font-medium">{__('Monthly cap per person (min)')}</p>
                            {people.map((person) => (
                                <div key={person.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                    <label htmlFor={`limit_${person.id}`}>{person.name}</label>
                                    <NumberInput id={`limit_${person.id}`} min={0} className="w-44" value={limits[person.id]} placeholder={__('No cap')} onChange={(event) => setLimits({ ...limits, [person.id]: event.target.value })} />
                                </div>
                            ))}
                        </div>
                        <FormError submission={save} />
                        <Button type="submit" variant="outline" busy={save.busy} className="justify-self-end">{__('Save the caps')}</Button>
                    </form>
                </div>
            )}
        </Card>
    );
}

/**
 * The credit of the company, as in Avatawork (décision du 06/12): the plan's credits of the 30 days first, then the
 * credits added, which do not expire. Recharged by a pack or, when the founder allows it, by any amount.
 */
function Credits({ balance, reload }) {
    const packs = useResource(() => api('GET', '/api/billing/plans?billing_cycle=one-time&sort=price:asc'));
    const [amount, setAmount] = useState(5000);
    const pay = (body) => async () => {
        const answer = await api('POST', '/api/billing/topup', body);
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        await reload();
        toast.success(__('Credits added.'));
    };
    const custom = useSubmit(pay({ amount }));

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="credits">
            <div className="flex flex-wrap items-baseline justify-between gap-3">
                <div>
                    <h2 className="text-lg font-semibold">{__('Credits')}</h2>
                    <p className="text-sm text-muted-foreground">{__('Every action of the company takes a few credits. The plan’s credits are used first, then the credits added.')}</p>
                </div>
                <p className="font-serif text-3xl font-semibold tabular-nums">{credits(balance.available)}</p>
            </div>
            <dl className="grid gap-1 text-sm">
                <div className="flex justify-between gap-3">
                    <dt className="text-muted-foreground">{__('Plan’s credits left')}</dt>
                    <dd className="tabular-nums">{credits(balance.included)} / {credits(balance.plan)}{balance.renews_at && ` · ${__('back to full on :date', { date: dateOf(balance.renews_at) })}`}</dd>
                </div>
                <div className="flex justify-between gap-3">
                    <dt className="text-muted-foreground">{__('Credits added')}</dt>
                    <dd className="tabular-nums">{credits(balance.added)}</dd>
                </div>
                {balance.allocated > 0 && (
                    <div className="flex justify-between gap-3">
                        <dt className="text-muted-foreground">{__('Set aside for actions under way')}</dt>
                        <dd className="tabular-nums">{credits(balance.allocated)}</dd>
                    </div>
                )}
            </dl>
            {packs.data?.data.length > 0 && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="packs">
                    {packs.data.data.map((pack) => <Pack key={pack.id} pack={pack} pay={pay({ pack: pack.id })} />)}
                </div>
            )}
            {balance.custom_rate !== null && (
                <form className="flex flex-wrap items-end gap-3" onSubmit={custom.submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="topup_amount">{__('Any amount')}</Label>
                        <NumberInput id="topup_amount" min={1} max={100000000} value={amount} onChange={(event) => setAmount(Number(event.target.value))} className="w-40" />
                    </div>
                    <Button type="submit" busy={custom.busy} disabled={amount < 1}>{__('Pay :amount for :count credits', { amount: money(amount), count: credits(amount * balance.custom_rate) })}</Button>
                    <FormError submission={custom} />
                </form>
            )}
        </Card>
    );
}

function Pack({ pack, pay }) {
    const submission = useSubmit(pay);
    return (
        <form className="grid gap-2 rounded-lg border border-border p-4" onSubmit={submission.submit}>
            <p className="font-serif text-2xl font-semibold tabular-nums">{__(':count credits', { count: credits(pack.creator_credits) })}</p>
            <p className="text-sm text-muted-foreground">{pack.title}</p>
            <Button type="submit" variant="outline" busy={submission.busy}>{__('Pay :amount', { amount: money(pack.price) })}</Button>
            <FormError submission={submission} />
        </form>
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
                                <span className="min-w-0 flex-1 truncate text-sm font-medium">{orderTitle(order)}</span>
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
                                    {/* By the seat, the seats below say it, as Claude Team. */}
                                    {!data.seats?.by_seat && <Quota label={__('Members')} used={data.usage.members.used} cap={data.usage.members.cap} />}
                                    <Quota label={__('Storage (GB)')} used={data.usage.storage_bytes.used} cap={data.usage.storage_bytes.cap} format={gigabytes} />
                                    <Quota
                                        label={__('Video minutes this period')}
                                        used={Math.ceil(data.usage.video_seconds.used / 60)}
                                        cap={data.usage.video_seconds.cap === null ? null : Math.floor(data.usage.video_seconds.cap / 60)}
                                    />
                                </div>
                            </Card>
                        )}
                    {subscription?.is_entitled && data.seats.by_seat && <Seats key={JSON.stringify(data.seats)} seats={data.seats} paidUntil={subscription.paid_until} reload={reload} />}
                    {subscription?.is_entitled && <Credits balance={data.credits} reload={reload} />}
                    {subscription?.is_entitled && <Minutes key={JSON.stringify(data.minutes)} minutes={data.minutes} reload={reload} />}
                    <section>
                        <h2 className="mb-3 text-lg font-semibold">{__('Receipts')}</h2>
                        <Orders />
                    </section>
                </div>
            )}
        </>
    );
}

function Plan({ plan, current, ready, reloading, taken }) {
    const navigate = useNavigate();
    const { workspace } = useSession();
    const [creators, setCreators] = useState(taken.creator);
    const [learners, setLearners] = useState(taken.learner);
    const submission = useSubmit(async () => {
        const answer = await api('POST', '/api/billing/checkout', { id: plan.id, gateway: 'paystack', creator_seats: creators, learner_seats: learners });
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        navigate(`/app/billing/orders/${answer.id}/receipt`);
    });
    const price = plan.sale_price ?? plan.price;
    const total = creators * plan.price + learners * plan.learner_seat_price;

    return (
        <Card className={cn('flex flex-col p-5', current && 'border-primary')}>
            <h2 className="text-lg font-semibold">{plan.title.replace(/^PROVISOIRE - /, '')}</h2>
            <p className="mt-2">
                <span className="font-serif text-2xl font-semibold tabular-nums">{money(price)}</span>
                <span className="text-sm text-muted-foreground"> {__('per Creator seat')} {cycleLabel(plan.billing_cycle)}</span>
            </p>
            <p className="text-sm text-muted-foreground">{__(':price per Learner seat', { price: money(plan.learner_seat_price) })} {cycleLabel(plan.billing_cycle)}</p>
            <ul className="mt-4 grid flex-1 content-start gap-1.5 text-sm [&_svg]:mt-0.5 [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-primary">
                <li className="flex gap-2"><Check aria-hidden />{plan.member_cap === null ? __('Unlimited seats') : __('Up to :count seats', { count: plan.member_cap + 1 })}</li>
                <li className="flex gap-2"><Check aria-hidden />{plan.storage_cap_bytes === null ? __('Unlimited storage') : __(':count GB of storage per Creator seat', { count: gigabytes(plan.storage_cap_bytes) })}</li>
                {plan.creator_credits > 0 && <li className="flex gap-2"><Check aria-hidden />{__(':count credits per Creator seat every 30 days', { count: credits(plan.creator_credits) })}</li>}
                {plan.learner_credits > 0 && <li className="flex gap-2"><Check aria-hidden />{__(':count credits per Learner seat every 30 days', { count: credits(plan.learner_credits) })}</li>}
                <li className="flex gap-2"><Check aria-hidden />{plan.video_minutes_cap === null ? __('Unlimited video minutes') : __(':count minutes of video per Creator seat', { count: plan.video_minutes_cap })}</li>
                {plan.feature_list.filter((feature) => feature.is_included).map((feature) => (
                    <li key={feature.title} className="flex gap-2"><Check aria-hidden />{feature.title}</li>
                ))}
            </ul>
            <div className="mt-5 grid gap-3">
                {!current && <SeatInputs creators={creators} learners={learners} setCreators={setCreators} setLearners={setLearners} min={taken} />}
                {!current && <p className="text-sm font-medium tabular-nums">{__('Total: :amount', { amount: money(total) })} {cycleLabel(plan.billing_cycle)}</p>}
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
        return { plans: plans.data.filter((plan) => plan.billing_cycle !== 'one-time'), overview };
    });

    if (role !== 'owner') {
        return <><PageHeader title={__('Plans')} /><Forbidden /></>;
    }

    const ready = data?.overview.gateways.includes('paystack');
    const subscription = data?.overview.subscription;

    return (
        <>
            <PageHeader title={__('Plans')} description={__('A price per seat, as many seats as people. Payment by card or mobile money, in CFA francs.')} />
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
                <div className="grid gap-4 md:grid-cols-2" data-testid="plans">
                    {data.plans.map((plan) => (
                        <Plan
                            key={plan.id}
                            plan={plan}
                            ready={ready}
                            taken={{ creator: data.overview.seats.creator.taken, learner: data.overview.seats.learner.taken }}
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
                            <p className="font-serif text-xl font-semibold">{orderTitle(order)}</p>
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
