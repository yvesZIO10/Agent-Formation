import { Link, useNavigate, useParams } from 'react-router-dom';
import { useEffect, useMemo, useState } from 'react';
import { IconArrowUpRight as ArrowUpRight, IconCheck as Check, IconChevronDown as ChevronDown, IconChevronUp as ChevronUp, IconCreditCard as CreditCard, IconGauge as Gauge, IconPrinter as Printer, IconReceipt2 as ReceiptText, IconSparkles as Sparkles } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, ErrorAlert, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { announceCreditsUpdated, api, cn, dateOf, dateTimeOf, gigabytes, humanError, money, roleLabels, threadWaitingForPlan, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Label, NumberInput } from '../ui/input';
import { Alert, Badge, Card, Progress } from '../ui/misc';
import { PlanIcon } from '../ui/tabler-icon-picker';

const formatMoney = (amount, code = 'XOF') => money(amount, code).replace(/F[\s\u00a0\u202f]*CFA/g, 'F\u00a0CFA');

const cycleLabel = (cycle) => ({
    monthly: __('per month'),
    yearly: __('per year'),
}[cycle] || '');

const credits = (value) => Number(value || 0).toLocaleString(document.documentElement.lang || 'fr-FR', {
    maximumFractionDigits: 2,
});

const formatPct = (value) => {
    const n = Math.max(0, Math.min(100, Number(value || 0)));
    return n > 0 && n < 1 ? '< 1' : String(Math.round(n));
};

const shortDate = (timestamp) => (timestamp
    ? new Date(timestamp * 1000).toLocaleDateString(document.documentElement.lang || 'fr-FR', {
        day: 'numeric',
        month: 'short',
    })
    : '');

const formatBytes = (bytes) => {
    const n = Number(bytes || 0);
    if (n <= 0) return '0 Mo';
    const gb = n / 1073741824;
    if (gb >= 1) {
        return `${gb.toLocaleString(document.documentElement.lang || 'fr-FR', { maximumFractionDigits: 1 })} Go`;
    }
    const mb = n / 1048576;
    return `${mb.toLocaleString(document.documentElement.lang || 'fr-FR', { maximumFractionDigits: 1 })} Mo`;
};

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
        : { label: document.documentElement.lang?.startsWith('en') ? 'Active' : 'Actif', variant: 'success' };
};

/** What each kind of debit or credit grant is, in plain words for the workspace owner. */
const spentKinds = () => ({
    text: __('Answers of the AI'),
    voice: __('Voices'),
    files: __('Files read'),
    media: __('Images, videos and music'),
    film: __('Films'),
    composio: __('Connected apps'),
    email: __('E-mails'),
    storage: __('Storage'),
    browser: __('Cloud web capture'),
    purchase: __('Credit top-up'),
    admin_adjustment: __('Credits added (support)'),
    refund: __('Credit refund'),
    conversion: __('Converted credits'),
});

/** Claude-style horizontal cycle meter with dark vertical pacing tick `|`. */
function BillingCycleMeter({ balance }) {
    const pct = Math.max(0, Math.min(100, Number(balance?.plan_pct ?? (balance?.plan > 0 ? ((balance.plan - balance.included) / balance.plan) * 100 : 0))));
    const cycle = balance?.cycle || null;
    const pacePct = cycle?.pace_pct !== null && cycle?.pace_pct !== undefined
        ? Math.max(1, Math.min(99, Number(cycle.pace_pct)))
        : null;
    const fillTone = pct >= 100 ? 'bg-[var(--ds-danger)]' : pct >= 80 ? 'bg-[var(--ds-yellow)]' : 'bg-[var(--ds-brand)]';
    const resetDate = shortDate(balance?.renews_at);
    const planUsed = balance?.plan_used ?? Math.max(0, (balance?.plan ?? 0) - (balance?.included ?? 0));

    return (
        <div className="grid gap-2.5 sm:grid-cols-[minmax(175px,215px)_minmax(0,1fr)_minmax(96px,auto)] sm:items-center sm:gap-5">
            <div className="min-w-0">
                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('This cycle (30 days)')}</p>
                <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                    {resetDate ? __('Resets on :date', { date: resetDate }) : __('30-day rolling cycle')}
                </p>
            </div>
            <div className="min-w-0 pt-0.5">
                <div
                    role="meter"
                    aria-label={__('This cycle (30 days)')}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={Math.round(pct)}
                    className="relative h-2 w-full rounded-full bg-[var(--ds-fill-nav-active)]"
                >
                    <div
                        className={cn('h-full rounded-full transition-all duration-300', fillTone)}
                        style={{ width: `${pct > 0 ? Math.max(pct, 1.5) : 0}%` }}
                    />
                    {pacePct !== null && (
                        <span
                            aria-hidden
                            className="pointer-events-none absolute top-1/2 h-3.5 w-[2px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-[var(--ds-text-primary)] ring-2 ring-[var(--ds-surface-1)]"
                            style={{ left: `${pacePct}%` }}
                        />
                    )}
                </div>
                {pacePct !== null && (
                    <div className="relative mt-1.5 h-4">
                        <span
                            className={cn(
                                'absolute top-0 text-[12px] leading-4 tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]',
                                pacePct >= 20 && pacePct <= 80 ? '-translate-x-1/2' : pacePct < 20 ? 'left-0' : 'right-0',
                            )}
                            style={pacePct >= 20 && pacePct <= 80 ? { left: `${pacePct}%` } : undefined}
                        >
                            {__('Now: day :day of :total', { day: cycle.days_elapsed, total: cycle.days_total })}
                        </span>
                    </div>
                )}
            </div>
            <div className="flex items-baseline justify-between gap-2 sm:block sm:text-right">
                <span className="text-sm font-semibold tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">{formatPct(pct)} %</span>
                <span className="block text-[12px] tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]">
                    {credits(planUsed)} / {credits(balance?.plan)}
                </span>
            </div>
        </div>
    );
}

/** Two numbers of seats, Creator and Learner: what the owner buys, as in Claude Team. */
function SeatInputs({ creators, learners, setCreators, setLearners, min, maxCreators, idPrefix = '' }) {
    const creatorId = idPrefix ? `${idPrefix}-creator-seats` : 'creator_seats';
    const learnerId = idPrefix ? `${idPrefix}-learner-seats` : 'learner_seats';
    return (
        <div className="grid items-start gap-3 sm:grid-cols-2">
            <div className="grid content-start gap-1.5">
                <Label htmlFor={creatorId}>{__('Creator seats')}</Label>
                <NumberInput id={creatorId} min={min.creator} max={Math.max(maxCreators ?? 1000, min.creator)} value={creators} onChange={(event) => setCreators(Number(event.target.value))} />
                <p className="text-xs leading-snug text-[var(--ds-text-secondary)]">{__('The owner, the admins and the creators: they make tutorials.')}</p>
            </div>
            <div className="grid content-start gap-1.5">
                <Label htmlFor={learnerId}>{__('Learner seats')}</Label>
                <NumberInput id={learnerId} min={min.learner} max={100000} value={learners} onChange={(event) => setLearners(Number(event.target.value))} />
                <p className="text-xs leading-snug text-[var(--ds-text-secondary)]">{__('The employees who follow the tutorials.')}</p>
            </div>
        </div>
    );
}

/**
 * The seats of the subscription, as Claude Team: more seats are paid at once at
 * the prorata and usable once paid; fewer seats take effect at the renewal.
 */
function SeatsSection({ seats, maxCreators, paidUntil, reload }) {
    const [creators, setCreators] = useState(seats.creator.next ?? seats.creator.bought);
    const [learners, setLearners] = useState(seats.learner.next ?? seats.learner.bought);
    const [editing, setEditing] = useState(false);
    const submission = useSubmit(async () => {
        const answer = await api('POST', '/api/billing/seats', { creator_seats: creators, learner_seats: learners });
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        await reload();
        setEditing(false);
        toast.success(__('Seats updated.'));
    });
    const added = Math.max(0, creators - seats.creator.bought) * seats.creator.prorata
        + Math.max(0, learners - seats.learner.bought) * seats.learner.prorata;
    const fewer = creators < seats.creator.bought || learners < seats.learner.bought;
    const changed = creators !== (seats.creator.next ?? seats.creator.bought) || learners !== (seats.learner.next ?? seats.learner.bought);

    return (
        <div className="grid gap-3" data-testid="seats">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Seats')}</p>
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {__('Creator seats')}: <span className="tabular-nums text-[var(--ds-text-secondary)]">{__(':taken taken out of :bought', { taken: seats.creator.taken, bought: seats.creator.bought })}</span>
                        {' · '}
                        {__('Learner seats')}: <span className="tabular-nums text-[var(--ds-text-secondary)]">{__(':taken taken out of :bought', { taken: seats.learner.taken, bought: seats.learner.bought })}</span>
                        {seats.next_charge !== null && <> · {__('Next charge')}: <span className="tabular-nums text-[var(--ds-text-secondary)]">{formatMoney(seats.next_charge)} ({dateOf(paidUntil)})</span></>}
                    </p>
                </div>
                <Button type="button" variant="outline" size="sm" className="whitespace-nowrap" onClick={() => setEditing((v) => !v)}>
                    {editing ? __('Close') : __('Manage seats')}
                </Button>
            </div>
            {editing && (
                <form className="grid gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-4" onSubmit={submission.submit}>
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('One seat per person. A seat added is paid now for what is left of the period; fewer seats take effect at the renewal, with no refund.')}</p>
                    <FormError submission={submission} />
                    <SeatInputs creators={creators} learners={learners} setCreators={setCreators} setLearners={setLearners} min={{ creator: seats.creator.taken, learner: seats.learner.taken }} maxCreators={maxCreators} />
                    {changed && (
                        <p className="text-xs text-[var(--ds-text-secondary)]" data-testid="seats-summary">
                            {added > 0 && __('To pay now: :amount.', { amount: formatMoney(added) })}{' '}
                            {fewer && __('The fewer seats take effect on :date.', { date: dateOf(paidUntil) })}
                        </p>
                    )}
                    <div className="flex justify-end">
                        <Button type="submit" size="sm" busy={submission.busy} disabled={!changed} className="whitespace-nowrap">
                            {added > 0 ? __('Pay and add the seats') : __('Save the seats')}
                        </Button>
                    </div>
                </form>
            )}
        </div>
    );
}

/**
 * Claude-style Credits & Top-Up section:
 * - Cycle meter with pacing tick
 * - Clean hairline rows (Available balance, Plan credits, Top-up credits + Buy CTA)
 * - Expandable recharge drawer (auto-open when balance is 0!)
 * - Transparent recent credit ledger (grants/support credits + debits)
 */
function CreditsSection({ balance, reload }) {
    const packs = useResource(() => api('GET', '/api/billing/plans?billing_cycle=one-time&sort=price:asc'));
    const exhausted = Number(balance.available || 0) <= 0;
    const [showRecharge, setShowRecharge] = useState(exhausted);
    const [ledgerFilter, setLedgerFilter] = useState('all'); // all | grants | debits
    const [amount, setAmount] = useState(5000);

    useEffect(() => {
        if (exhausted) setShowRecharge(true);
    }, [exhausted]);

    const pay = (body) => async () => {
        const answer = await api('POST', '/api/billing/topup', body);
        if (answer.redirect) {
            window.location.href = answer.redirect;
            return;
        }
        await reload();
        announceCreditsUpdated();
        toast.success(__('Credits added.'));
    };
    const custom = useSubmit(pay({ amount }));

    const kindsMap = spentKinds();
    const ledger = balance.ledger || [];
    const filteredLedger = useMemo(() => {
        if (ledgerFilter === 'grants') return ledger.filter((e) => e.amount > 0);
        if (ledgerFilter === 'debits') return ledger.filter((e) => e.amount < 0);
        return ledger;
    }, [ledger, ledgerFilter]);

    const grantsCount = useMemo(() => ledger.filter((e) => e.amount > 0).length, [ledger]);

    return (
        <div className="grid gap-6 p-6 sm:p-8" data-testid="credits">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Usage credits')}</h2>
                        {exhausted && <Badge variant="destructive">{__('Exhausted')}</Badge>}
                    </div>
                    <p className="mt-1 text-xs leading-relaxed text-[var(--ds-text-muted)]">
                        {exhausted
                            ? __('Credits are exhausted: recharge with a pack or any amount below to resume AI and voice immediately.')
                            : __('Buy extra credits to keep using AI and voice once your monthly plan credits reach 100%. Top-up credits never expire.')}
                    </p>
                </div>
                <div className="text-right">
                    <p className={cn('font-serif text-3xl font-semibold leading-none tabular-nums', exhausted ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-primary)]')}>
                        {credits(balance.available)}
                    </p>
                    <p className="mt-1 text-[12px] text-[var(--ds-text-muted)]">{__('Available credits')}</p>
                </div>
            </div>

            <BillingCycleMeter balance={balance} />

            {/* Clean Claude-like hairline rows */}
            <div className="divide-y divide-[var(--ds-border-divider)] border-y border-[var(--ds-border-divider)] text-sm">
                <div className="flex flex-wrap items-center justify-between gap-3 py-3.5">
                    <div>
                        <p className="font-medium text-[var(--ds-text-primary)]">{__('Plan’s credits left')}</p>
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            {balance.renews_at ? __('back to full on :date', { date: dateOf(balance.renews_at) }) : __('Included every 30 days')}
                        </p>
                    </div>
                    <span className="font-medium tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">
                        {credits(balance.included)} / {credits(balance.plan)}
                    </span>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 py-3.5">
                    <div>
                        <p className="font-medium text-[var(--ds-text-primary)]">
                            {credits(balance.added)} {__('credits')}
                            <span className="ml-2 text-xs font-normal text-[var(--ds-text-muted)]">{__('Extra credits balance')}</span>
                        </p>
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            {balance.added_cycle > 0
                                ? __('+:count credits added during this cycle (top-ups & support).', { count: credits(balance.added_cycle) })
                                : __('Top-up credits never expire while your subscription is active.')}
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant={exhausted ? 'default' : 'outline'}
                        size="sm"
                        className="shrink-0 whitespace-nowrap"
                        onClick={() => setShowRecharge((v) => !v)}
                        data-testid="toggle-recharge"
                    >
                        {__('Buy usage credits')}
                        {showRecharge ? <ChevronUp className="size-3.5" aria-hidden /> : <ChevronDown className="size-3.5" aria-hidden />}
                    </Button>
                </div>

                {balance.allocated > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-3 py-3.5">
                        <p className="text-[var(--ds-text-secondary)]">{__('Set aside for actions under way')}</p>
                        <span className="font-medium tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">{credits(balance.allocated)}</span>
                    </div>
                )}
            </div>

            {/* Inline top-up panel (packs + custom amount) */}
            {showRecharge && (
                <div className="grid gap-4 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-4 sm:p-5" data-testid="recharge-drawer">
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
                            <Button type="submit" busy={custom.busy} disabled={amount < 1} className="whitespace-nowrap">
                                {__('Pay :amount for :count credits', { amount: formatMoney(amount), count: credits(amount * balance.custom_rate) })}
                            </Button>
                            <FormError submission={custom} />
                        </form>
                    )}
                </div>
            )}

            {/* Transparent credit activity ledger (grants, support credits & debits) */}
            <div className="grid gap-3" data-testid="billing-credit-ledger">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Credit movements')}</h3>
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            {__('Recent top-ups, support credits and usage deductions on this workspace.')}
                        </p>
                    </div>
                    {ledger.length > 0 && (
                        <div className="flex items-center gap-1 rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5 text-xs">
                            {[
                                ['all', __('All')],
                                ['grants', `${__('Credits added')} (${grantsCount})`],
                                ['debits', __('Usage')],
                            ].map(([k, lbl]) => (
                                <button
                                    key={k}
                                    type="button"
                                    onClick={() => setLedgerFilter(k)}
                                    className={cn(
                                        'rounded-[var(--ds-radius-xs)] px-2.5 py-1 font-medium whitespace-nowrap transition-colors',
                                        ledgerFilter === k
                                            ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]'
                                            : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    {lbl}
                                </button>
                            ))}
                        </div>
                    )}
                </div>

                {filteredLedger.length === 0 ? (
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('No credit movement for this filter.')}</p>
                ) : (
                    <div className="overflow-x-auto rounded-lg border border-[var(--ds-border-divider)]">
                        <table className="w-full min-w-[520px] border-collapse text-left text-xs">
                            <thead>
                                <tr className="border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 text-[var(--ds-text-muted)]">
                                    <th className="px-3.5 py-2 font-medium">{__('Date')}</th>
                                    <th className="px-3 py-2 font-medium">{__('Type')}</th>
                                    <th className="px-3 py-2 font-medium">{__('Details')}</th>
                                    <th className="px-3.5 py-2 text-right font-medium">{__('Credits')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[var(--ds-border-divider)]">
                                {filteredLedger.slice(0, 12).map((entry) => {
                                    const isGrant = entry.amount > 0;
                                    return (
                                        <tr key={entry.id} className="hover:bg-[var(--ds-fill-ghost-hover)]/30">
                                            <td className="px-3.5 py-2 whitespace-nowrap tabular-nums text-[var(--ds-text-muted)]">
                                                {dateTimeOf(entry.created_at)}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                <Badge variant={isGrant ? 'success' : 'outline'}>
                                                    {kindsMap[entry.kind] ?? entry.kind}
                                                </Badge>
                                            </td>
                                            <td className="max-w-[260px] truncate px-3 py-2 text-[var(--ds-text-secondary)]">
                                                {entry.label || entry.description || entry.note || entry.actor || __('Agents Live, storage and platform')}
                                            </td>
                                            <td className={cn(
                                                'px-3.5 py-2 text-right font-semibold whitespace-nowrap tabular-nums',
                                                isGrant ? 'text-[var(--ds-green)]' : 'text-[var(--ds-text-primary)]',
                                            )}>
                                                {Math.abs(entry.amount) > 0 && Math.abs(entry.amount) < 0.01
                                                    ? '< 0,01'
                                                    : `${isGrant ? '+' : '−'}${credits(Math.abs(entry.amount))}`}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </div>
    );
}

function Pack({ pack, pay }) {
    const submission = useSubmit(pay);
    return (
        <form className="grid gap-2 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4" onSubmit={submission.submit}>
            <p className="font-serif text-2xl font-semibold tabular-nums">{__(':count credits', { count: credits(pack.creator_credits) })}</p>
            <p className="text-sm text-[var(--ds-text-secondary)]">{pack.title}</p>
            <Button type="submit" variant="outline" size="sm" className="whitespace-nowrap" busy={submission.busy}>{__('Pay :amount', { amount: formatMoney(pack.price) })}</Button>
            <FormError submission={submission} />
        </form>
    );
}

/** Claude-style rounded invoice table with clean 4 columns and pagination. */
function OrdersSection() {
    const { workspace, role } = useSession();
    const { data, error, loading, reload } = useResource(
        () => (role === 'owner' ? api('GET', '/api/billing/orders?sort=created_at:desc&limit=50') : null),
        `${workspace?.id ?? 'none'}:${role}`,
    );
    const [visibleCount, setVisibleCount] = useState(10);

    if (loading) {
        return <Loading rows={2} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    const orders = (data?.data || []).filter((order) => order.status !== 'draft');
    if (orders.length === 0) {
        return <p className="text-sm text-[var(--ds-text-muted)]">{__('Your receipts will appear here after your first payment.')}</p>;
    }

    const shown = orders.slice(0, visibleCount);

    return (
        <div className="grid gap-3">
            <div className="overflow-x-auto rounded-lg border border-[var(--ds-border-divider)]">
                <table className="w-full min-w-[540px] border-collapse text-left text-sm">
                    <thead>
                        <tr className="border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 text-xs text-[var(--ds-text-muted)]">
                            <th className="px-4 py-2.5 font-medium">{__('Date')}</th>
                            <th className="px-3 py-2.5 font-medium">{__('Description')}</th>
                            <th className="px-3 py-2.5 text-right font-medium">{__('Total')}</th>
                            <th className="px-3 py-2.5 font-medium">{__('Status')}</th>
                            <th className="px-4 py-2.5 text-right font-medium">{__('Actions')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[var(--ds-border-divider)]">
                        {shown.map((order) => {
                            const state = orderStates()[order.status] || orderStates().pending;
                            return (
                                <tr key={order.id} className="hover:bg-[var(--ds-fill-ghost-hover)]/30">
                                    <td className="px-4 py-3 whitespace-nowrap text-[var(--ds-text-secondary)]">{dateOf(order.created_at)}</td>
                                    <td className="max-w-[260px] truncate px-3 py-3 font-medium text-[var(--ds-text-primary)]">{orderTitle(order)}</td>
                                    <td className="px-3 py-3 text-right tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">{formatMoney(order.total, order.currency.code)}</td>
                                    <td className="px-3 py-3 whitespace-nowrap">
                                        <Badge variant={state.variant}>{state.label}</Badge>
                                    </td>
                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                        <Link
                                            to={`/app/billing/orders/${order.id}/receipt`}
                                            className="text-xs font-medium text-[var(--ds-brand)] underline-offset-4 hover:underline"
                                        >
                                            {__('View receipt')}
                                        </Link>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            {orders.length > visibleCount && (
                <div className="flex justify-center">
                    <Button type="button" variant="outline" size="sm" onClick={() => setVisibleCount((c) => c + 12)}>
                        {__('Load more')}
                    </Button>
                </div>
            )}
        </div>
    );
}

/**
 * Unified Team Consumption & Member Caps section (combines Spent + Caps cleanly without bulky duplication).
 */
function TeamConsumptionAndCaps({ people, members, defaultLearnerCap, reload }) {
    const kinds = spentKinds();
    const roles = roleLabels();
    const [defaultCap, setDefaultCap] = useState(defaultLearnerCap === null || defaultLearnerCap === undefined ? '' : String(defaultLearnerCap));
    const [caps, setCaps] = useState(() => Object.fromEntries(members.map((member) => [member.id, member.cap === null ? '' : String(member.cap)])));
    const save = useSubmit(async () => {
        await api('PUT', '/api/billing/caps', {
            default_learner_cap: defaultCap === '' ? null : Number(defaultCap),
            members: members.map((member) => ({ id: member.id, cap: caps[member.id] === '' ? null : Number(caps[member.id]) })),
        });
        await reload();
        announceCreditsUpdated();
        toast.success(__('Settings saved.'));
    });

    const spentById = useMemo(() => {
        const map = {};
        (people || []).forEach((p) => {
            if (p.id) map[p.id] = p;
        });
        return map;
    }, [people]);
    const platformSpend = (people || []).find((p) => p.id === null);
    const top = Math.max(1, ...(people || []).map((p) => p.total));
    const initialDefault = defaultLearnerCap === null || defaultLearnerCap === undefined ? '' : String(defaultLearnerCap);
    const dirty = defaultCap !== initialDefault
        || members.some((m) => (m.cap === null ? '' : String(m.cap)) !== (caps[m.id] ?? ''));

    return (
        <div className="grid gap-5 p-6 sm:p-8" data-testid="spent">
            <div>
                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Consumption & caps per member')}</h2>
                <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                    {__('All AI and voice usage draws from the company’s shared credit pool. Set a default cap for learners and/or individual overrides per member over 30 days.')}
                </p>
            </div>

            <form className="grid gap-4" onSubmit={save.submit} data-testid="caps">
                {/* Company-defined default 30-day cap for all learners */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3">
                    <div className="min-w-0 flex-1">
                        <label htmlFor="default_learner_cap" className="text-sm font-medium text-[var(--ds-text-primary)]">
                            {__('Default cap for learners (30 days)')}
                        </label>
                        <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                            {__('Applies automatically to every learner without an individual cap below. Leave empty for no limit.')}
                        </p>
                    </div>
                    <NumberInput
                        id="default_learner_cap"
                        min={0}
                        className="w-full sm:w-48"
                        value={defaultCap}
                        placeholder={__('No cap')}
                        onChange={(event) => setDefaultCap(event.target.value)}
                    />
                </div>

                <ul className="divide-y divide-[var(--ds-border-divider)] border-y border-[var(--ds-border-divider)]">
                    {members.map((member) => {
                        const spent = spentById[member.id];
                        const total = spent?.total ?? 0;
                        const pct = Math.min(100, (total / top) * 100);
                        const isLearner = member.role === 'learner';
                        const placeholder = isLearner && defaultCap !== ''
                            ? __('Default: :count', { count: credits(defaultCap) })
                            : __('No cap');
                        return (
                            <li key={member.id} className="grid gap-3 py-3.5 sm:grid-cols-[minmax(0,1fr)_208px] sm:items-center">
                                <div className="min-w-0 grid gap-1.5">
                                    <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                        <div className="flex min-w-0 items-center gap-2">
                                            <label htmlFor={`cap_${member.id}`} className="truncate font-medium text-[var(--ds-text-primary)]">
                                                {member.name || member.email}
                                            </label>
                                            {member.role && (
                                                <Badge variant="outline" className="text-[12px]">
                                                    {roles[member.role] || member.role}
                                                </Badge>
                                            )}
                                        </div>
                                        <span className="text-xs font-medium tabular-nums whitespace-nowrap text-[var(--ds-text-secondary)]">
                                            {__(':count credits', { count: credits(total) })}
                                        </span>
                                    </div>
                                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                        <div className="h-full rounded-full bg-[var(--ds-brand)]/80" style={{ width: `${total > 0 ? Math.max(3, pct) : 0}%` }} />
                                    </div>
                                    {spent && Object.keys(spent.kinds || {}).length > 0 && (
                                        <p className="truncate text-[12px] text-[var(--ds-text-muted)]">
                                            {Object.entries(spent.kinds)
                                                .sort((x, y) => y[1] - x[1])
                                                .map(([k, amt]) => `${kinds[k] ?? k} : ${credits(amt)}`)
                                                .join(' · ')}
                                        </p>
                                    )}
                                </div>
                                <div className="sm:justify-self-end">
                                    <NumberInput
                                        id={`cap_${member.id}`}
                                        min={0}
                                        className="w-full sm:w-48"
                                        value={caps[member.id] ?? ''}
                                        placeholder={placeholder}
                                        onChange={(event) => setCaps({ ...caps, [member.id]: event.target.value })}
                                    />
                                </div>
                            </li>
                        );
                    })}

                    {platformSpend && (
                        <li className="grid gap-1.5 py-3.5">
                            <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                                <span className="font-medium text-[var(--ds-text-secondary)]">{__('Agents Live, storage and platform')}</span>
                                <span className="text-xs font-medium tabular-nums whitespace-nowrap text-[var(--ds-text-secondary)]">
                                    {__(':count credits', { count: credits(platformSpend.total) })}
                                </span>
                            </div>
                            <div className="h-1.5 w-full overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                <div className="h-full rounded-full bg-[var(--ds-brand)]/50" style={{ width: `${Math.max(3, Math.min(100, (platformSpend.total / top) * 100))}%` }} />
                            </div>
                            <p className="truncate text-[12px] text-[var(--ds-text-muted)]">
                                {Object.entries(platformSpend.kinds || {})
                                    .sort((x, y) => y[1] - x[1])
                                    .map(([k, amt]) => `${kinds[k] ?? k} : ${credits(amt)}`)
                                    .join(' · ')}
                            </p>
                        </li>
                    )}
                </ul>

                <FormError submission={save} />
                <div className="flex justify-end">
                    <Button type="submit" variant="outline" size="sm" busy={save.busy} disabled={!dirty} className="whitespace-nowrap">
                        {__('Save the caps')}
                    </Button>
                </div>
            </form>
        </div>
    );
}

export function Billing() {
    const { workspace, role, reload: reloadSession } = useSession();
    const { data, error, loading, reload } = useResource(
        () => (role === 'owner' ? api('GET', '/api/billing/overview') : null),
        `${workspace?.id ?? 'none'}:${role}`,
    );

    if (role !== 'owner') {
        return <><PageHeader title={__('Subscription')} /><Forbidden /></>;
    }

    const subscription = data?.subscription;
    const state = subscription ? subscriptionState(subscription) : null;
    const storageUsed = data?.usage?.storage_bytes?.used ?? 0;
    const storageCap = data?.usage?.storage_bytes?.cap ?? null;
    const storagePct = storageCap ? Math.min(100, (storageUsed / storageCap) * 100) : 0;

    return (
        <>
            <PageHeader title={__('Subscription')} description={__('Your plan, credit balance, recent movements and receipts.')}>
                {data && (
                    <Button asChild variant="ghost" size="sm" className="whitespace-nowrap">
                        <Link to="/app/account?tab=usage">
                            <Gauge className="size-4" aria-hidden />
                            {__('View usage')}
                        </Link>
                    </Button>
                )}
            </PageHeader>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <Card className="min-w-0 divide-y divide-[var(--ds-border-divider)]">
                    {/* Section 1: Current Plan Header (exact Claude Billing pattern) */}
                    {!subscription ? (
                        <div className="p-6 sm:p-8">
                            <EmptyState
                                icon={CreditCard}
                                title={__('No subscription yet')}
                                action={<Button asChild><Link to="/app/billing/plans">{__('See the plans')}</Link></Button>}
                            >
                                {__('Take out a subscription to invite your colleagues.')}
                            </EmptyState>
                        </div>
                    ) : (
                        <div className="flex flex-wrap items-start justify-between gap-4 p-6 sm:p-8">
                            <div className="flex min-w-0 items-start gap-3.5">
                                <span className="mt-0.5 grid size-10 shrink-0 place-items-center rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]">
                                    <Sparkles className="size-5" aria-hidden />
                                </span>
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h2 className="text-lg font-semibold text-[var(--ds-text-primary)]">{subscription.plan.title}</h2>
                                        <Badge variant={state.variant}>{state.label}</Badge>
                                    </div>
                                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                                        {credits(subscription.plan.creator_credits)} {__('credits / creator')}
                                        {' · '}{__('Shared company credit pool, renewed every 30 days')}
                                    </p>
                                    <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                                        {subscription.auto_renews
                                            ? __('Your subscription renews automatically on :date.', { date: dateOf(subscription.paid_until) })
                                            : __('Paid until :date (manual renewal).', { date: dateOf(subscription.paid_until) })}
                                    </p>
                                </div>
                            </div>
                            <Button asChild variant="outline" size="sm" className="shrink-0 whitespace-nowrap">
                                <Link to="/app/billing/plans">
                                    {subscription.is_entitled ? __('Change plan') : __('Choose a plan')}
                                </Link>
                            </Button>
                        </div>
                    )}

                    {/* Section 2: Credits, Top-up & Credit Movements */}
                    {subscription?.is_entitled && <CreditsSection balance={data.credits} reload={reload} />}

                    {/* Section 3: Seats & Storage Quotas */}
                    {subscription?.is_entitled && (
                        <div className="grid gap-4 p-6 sm:p-8" data-testid="quotas">
                            <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Seats & storage')}</h2>
                            {data.seats.by_seat ? (
                                <SeatsSection key={JSON.stringify(data.seats)} seats={data.seats} maxCreators={subscription.plan?.creator_cap} paidUntil={subscription.paid_until} reload={reload} />
                            ) : (
                                <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                    <div>
                                        <p className="font-medium text-[var(--ds-text-primary)]">{__('Members')}</p>
                                        <p className="text-xs text-[var(--ds-text-muted)]">
                                            {data.usage.members.used} / {data.usage.members.cap === null ? __('unlimited') : data.usage.members.cap}
                                        </p>
                                    </div>
                                    <Link to="/app/billing/plans" className="inline-flex items-center gap-1 text-xs font-medium whitespace-nowrap text-[var(--ds-text-secondary)] underline-offset-4 hover:text-[var(--ds-text-primary)] hover:underline">
                                        {__('Switch to seat-based billing')}
                                        <ArrowUpRight className="size-3.5" aria-hidden />
                                    </Link>
                                </div>
                            )}
                            <div className="grid gap-1.5 border-t border-[var(--ds-border-divider)] pt-4">
                                <div className="flex items-baseline justify-between gap-3 text-sm">
                                    <span className="font-medium text-[var(--ds-text-primary)]">{__('Storage')}</span>
                                    <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">
                                        {formatBytes(storageUsed)} / {storageCap === null ? __('unlimited') : formatBytes(storageCap)}
                                    </span>
                                </div>
                                <Progress value={storagePct} aria-label={__('Storage')} />
                            </div>
                        </div>
                    )}

                    {/* Section 4: Team Consumption & Caps */}
                    {subscription?.is_entitled && (
                        <TeamConsumptionAndCaps
                            key={`${JSON.stringify(data.caps)}:${data.default_learner_cap ?? 'none'}`}
                            people={data.spent}
                            members={data.caps}
                            defaultLearnerCap={data.default_learner_cap}
                            reload={reload}
                        />
                    )}

                    {/* Section 5: Invoices / Receipts (Claude 4-column table) */}
                    <div className="grid gap-4 p-6 sm:p-8">
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Invoices & receipts')}</h2>
                        <OrdersSection />
                    </div>

                    {/* Section 6: Cancellation (isolated at bottom, exact Claude pattern) */}
                    {subscription?.is_entitled && subscription.status !== 'canceled' && (
                        <div className="flex flex-wrap items-center justify-between gap-4 p-6 sm:p-8">
                            <div>
                                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Cancellation')}</h2>
                                <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                                    {__('You keep access until :date. Nothing more will be charged.', { date: dateOf(subscription.paid_until) })}
                                </p>
                            </div>
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline" size="sm" className="shrink-0 whitespace-nowrap border-[var(--ds-danger)]/30 text-[var(--ds-danger)] hover:bg-[var(--ds-danger)]/10">
                                        {__('Cancel the subscription')}
                                    </Button>
                                }
                                title={__('Cancel the subscription?')}
                                description={__('You keep access until :date. Nothing more will be charged.', { date: dateOf(subscription.paid_until) })}
                                confirm={__('Cancel the subscription')}
                                onConfirm={async () => {
                                    await api('DELETE', '/api/billing/subscription');
                                    await Promise.all([reload(), reloadSession()]);
                                    toast.success(__('Subscription cancelled.'));
                                }}
                            />
                        </div>
                    )}
                </Card>
            )}
        </>
    );
}

function Plan({ plan, current, recommended = false, seatUpgrade, ready, reloading, taken }) {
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
    const shortCycle = plan.billing_cycle === 'yearly' ? '/ an' : '/ mois';

    return (
        <Card className={cn('flex flex-col p-5', current && 'border-[var(--ds-brand)] ring-1 ring-[var(--ds-brand)]/20')}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2.5">
                    <PlanIcon icon={plan.icon} boxed />
                    <h2 className="truncate text-lg font-semibold">{plan.title.replace(/^PROVISOIRE - /, '')}</h2>
                </div>
                {current && <Badge variant="success">{__('Current plan')}</Badge>}
                {!current && recommended && <Badge variant="default">{__('Recommended')}</Badge>}
            </div>
            <p className="mt-2 flex flex-wrap items-baseline gap-x-1.5">
                <span className="font-serif text-2xl font-semibold tabular-nums whitespace-nowrap">{formatMoney(price)}</span>
                <span className="text-sm text-[var(--ds-text-secondary)] whitespace-nowrap">/ créateur {shortCycle}</span>
            </p>
            <p className="text-sm text-[var(--ds-text-secondary)]">{formatMoney(plan.learner_seat_price)} / apprenant {shortCycle}</p>
            <ul className="mt-4 grid flex-1 content-start gap-1.5 text-sm [&_svg]:mt-0.5 [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-[var(--ds-brand)]">
                <li className="flex gap-2"><Check aria-hidden />{plan.member_cap === null ? __('Unlimited seats') : __('Up to :count seats', { count: plan.member_cap + 1 })}</li>
                {plan.creator_cap && <li className="flex gap-2"><Check aria-hidden />{plan.creator_cap === 1 ? __('1 creator only') : __('Up to :count creators', { count: plan.creator_cap })}</li>}
                <li className="flex gap-2"><Check aria-hidden />{plan.storage_cap_bytes === null ? __('Unlimited storage') : __(':count GB of storage per Creator seat', { count: gigabytes(plan.storage_cap_bytes) })}</li>
                {plan.creator_credits > 0 && <li className="flex gap-2"><Check aria-hidden />{credits(plan.creator_credits)} crédits / créateur (pot commun entreprise)</li>}
                {plan.feature_list.filter((feature) => feature.is_included).map((feature) => (
                    <li key={feature.title} className="flex gap-2"><Check aria-hidden />{feature.title}</li>
                ))}
            </ul>
            <div className="mt-5 grid gap-3">
                {!current && <SeatInputs idPrefix={plan.id} creators={creators} learners={learners} setCreators={setCreators} setLearners={setLearners} min={taken} maxCreators={plan.creator_cap} />}
                {!current && <p className="text-sm font-medium tabular-nums">{__('Total: :amount', { amount: formatMoney(total) })} {cycleLabel(plan.billing_cycle)}</p>}
                <FormError submission={submission} />
                {current
                    ? <Button variant="outline" disabled>{__('Current plan')}</Button>
                    : (
                        <Button
                            variant={recommended ? 'default' : 'outline'}
                            busy={submission.busy}
                            disabled={(!ready && total > 0) || reloading || !workspace}
                            onClick={() => submission.submit()}
                        >
                            {seatUpgrade ? __('Switch to seat-based billing') : total > 0 ? __('Pay and activate') : __('Activate for free')}
                        </Button>
                    )}
            </div>
        </Card>
    );
}

export function Plans() {
    const { workspace, role } = useSession();
    const { data, error, loading, reload } = useResource(async () => {
        if (role !== 'owner') {
            return null;
        }
        const [plans, overview] = await Promise.all([
            api('GET', '/api/billing/plans?sort=superiority:asc'),
            api('GET', '/api/billing/overview'),
        ]);
        return { plans: plans.data.filter((plan) => plan.billing_cycle !== 'one-time'), overview };
    }, `${workspace?.id ?? 'none'}:${role}`);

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
            {data && (() => {
                const isSamePlan = (plan) => Boolean(subscription?.plan?.id && (subscription.plan.id === plan.snapshot?.id || subscription.plan.id === plan.id));
                const isCurrent = (plan) => Boolean(subscription?.is_entitled && data.overview.seats.by_seat && isSamePlan(plan));
                const selectable = data.plans.filter((p) => !isCurrent(p));
                const featured = selectable.find((p) => p.is_featured || p.recommended);
                const recommendedId = featured?.id ?? (selectable.length >= 3 ? selectable[1].id : selectable[0]?.id ?? null);
                return (
                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3" data-testid="plans">
                        {data.plans.map((plan) => {
                            const current = isCurrent(plan);
                            return (
                                <Plan
                                    key={plan.id}
                                    plan={plan}
                                    ready={ready}
                                    taken={{ creator: data.overview.seats.creator.taken, learner: data.overview.seats.learner.taken }}
                                    current={current}
                                    recommended={!current && plan.id === recommendedId}
                                    seatUpgrade={Boolean(subscription?.is_entitled && !data.overview.seats.by_seat && isSamePlan(plan))}
                                />
                            );
                        })}
                    </div>
                );
            })()}
        </>
    );
}

export function Receipt() {
    const { id } = useParams();
    const { workspace, role, reload: reloadSession } = useSession();
    const { data: order, error, loading, reload } = useResource(
        () => (role === 'owner' ? api('GET', `/api/billing/orders/${id}`) : null),
        `${workspace?.id ?? 'none'}:${role}:${id}`,
    );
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
    const waitingThread = order?.status === 'completed' ? threadWaitingForPlan(workspace?.id) : null;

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
                    {waitingThread && (
                        <Alert className="mb-4 items-center" data-testid="receipt-waiting-request">
                            <Sparkles />
                            <div className="flex flex-1 flex-wrap items-center justify-between gap-2">
                                <span>Votre forfait est actif. Votre demande à l’agent est prête à partir.</span>
                                <Button asChild size="sm"><Link to={`/app/chat/${waitingThread}`}>Lancer ma demande</Link></Button>
                            </div>
                        </Alert>
                    )}
                    {waiting && <Alert variant="warning" className="mb-4"><CreditCard /><span>{__('We are waiting for the confirmation of the payment. This page updates by itself.')}</span></Alert>}
                    <div className="flex items-start justify-between gap-4">
                        <div>
                            <p className="font-serif text-xl font-semibold">{orderTitle(order)}</p>
                            <p className="text-sm text-[var(--ds-text-secondary)]">{dateOf(order.created_at)}</p>
                        </div>
                        <Badge variant={state.variant}>{state.label}</Badge>
                    </div>
                    <dl className="mt-6 grid gap-2 border-t border-[var(--ds-border)] pt-4 text-sm">
                        <div className="flex justify-between gap-3"><dt className="text-[var(--ds-text-secondary)]">{__('Reference')}</dt><dd className="break-all text-right font-mono text-xs">{order.id}</dd></div>
                        <div className="flex justify-between gap-3"><dt className="text-[var(--ds-text-secondary)]">{__('Subtotal')}</dt><dd className="tabular-nums">{formatMoney(order.subtotal, order.currency.code)}</dd></div>
                        {order.discount > 0 && <div className="flex justify-between gap-3"><dt className="text-[var(--ds-text-secondary)]">{__('Discount')}</dt><dd className="tabular-nums">−{formatMoney(order.discount, order.currency.code)}</dd></div>}
                        {order.tax > 0 && <div className="flex justify-between gap-3"><dt className="text-[var(--ds-text-secondary)]">{__('Tax')}</dt><dd className="tabular-nums">{formatMoney(order.tax, order.currency.code)}</dd></div>}
                        <div className="mt-2 flex justify-between gap-3 border-t border-[var(--ds-border)] pt-3 text-base font-semibold"><dt>{__('Total')}</dt><dd className="tabular-nums">{formatMoney(order.total, order.currency.code)}</dd></div>
                    </dl>
                </Card>
            )}
        </>
    );
}
