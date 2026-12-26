import { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconBuilding as Building2, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconGauge as Gauge, IconRefresh as RefreshCw } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, clearActiveView, cn, dateOf, dateTimeOf, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Badge, Card } from '../ui/misc';
import { Button } from '../ui/button';

const formatCredits = (value) => Number(value || 0).toLocaleString(document.documentElement.lang || 'fr-FR', {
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

const usageKindLabels = () => ({
    text: __('Answers of the AI'),
    voice: __('Voices'),
    files: __('Files read'),
    media: __('Images, videos and music'),
    film: __('Films'),
    composio: __('Connected apps'),
    email: __('E-mails'),
    storage: __('Storage'),
    browser: __('Cloud web capture'),
});

function formatUpdatedAgo(updatedAt, nowMs) {
    if (!updatedAt) return '';
    const diffSec = Math.max(0, Math.floor(nowMs / 1000 - updatedAt));
    if (diffSec < 45) return __('just now');
    const mins = Math.floor(diffSec / 60);
    if (mins < 60) return __(':count min ago', { count: mins });
    const hours = Math.floor(mins / 60);
    return __(':count h ago', { count: hours });
}

function nowOfDayLabel(nowMs) {
    const d = new Date(nowMs);
    const h = d.getHours();
    const m = String(d.getMinutes()).padStart(2, '0');
    return __('Now: :h h :m of 24 h', { h, m });
}

function pacingSummary(data) {
    const { workspace, is_owner: isOwner, cycle, me, company } = data;
    if (!workspace.has_subscription) {
        return isOwner
            ? __('No active subscription. Choose a plan to unlock monthly credits.')
            : __('No active subscription on this company space.');
    }
    if (me.cap !== null && (me.cap_pct ?? 0) >= 100) {
        return __('You have reached your personal credit cap for this cycle.');
    }
    if (company.available <= 0) {
        return __('Company credits are exhausted for this cycle.');
    }
    if (company.plan > 0 && company.plan_pct >= 100 && company.added > 0) {
        return __('Monthly plan credits reached. Extra top-up credits are taking over automatically.');
    }
    const resetDate = shortDate(cycle.renews_at);
    if (me.cap !== null && cycle.pace_pct !== null && (me.cap_pct ?? 0) >= 80 && (me.cap_pct ?? 0) > cycle.pace_pct + 15) {
        return resetDate
            ? __('High pace. You are approaching your personal cap ahead of the :date reset.', { date: resetDate })
            : __('High pace. You are approaching your personal cap for this cycle.');
    }
    if (company.plan > 0 && cycle.pace_pct !== null && company.plan_pct >= 65 && company.plan_pct > cycle.pace_pct + 20) {
        return resetDate
            ? __('Elevated pace. At this rate, monthly plan credits may run out before :date.', { date: resetDate })
            : __('Elevated pace. Monthly plan credits are being consumed faster than average.');
    }
    if (resetDate) {
        return __('On track. You should reach the :date reset with room to spare.', { date: resetDate });
    }
    return __('Transparent tracking of your credit usage on :name.', { name: workspace.name });
}

/**
 * Claude-style horizontal usage meter:
 * - Left: title (optionally expandable with > / v chevron) + reset subtitle
 * - Center: 8px pill track, optional two-tone personal-share fill, crisp dark vertical pacing tick `|`,
 *           and centered/clamped "Maintenant : ..." micro-label underneath
 * - Right: crisp right-aligned tabular value (`64 %`, `3 / 30`)
 */
function ClaudeUsageMeter({
    label,
    subtitle,
    pct,
    secondaryPct = null,
    pacePct = null,
    paceLabel = null,
    valueText,
    valueHint = null,
    expandable = false,
    expanded = false,
    onToggle = null,
    testId = null,
}) {
    const clampedPct = Math.max(0, Math.min(100, Number(pct || 0)));
    const clampedSecondary = secondaryPct === null
        ? null
        : Math.max(0, Math.min(clampedPct, Number(secondaryPct || 0)));
    const hasPace = pacePct !== null && pacePct !== undefined && Number.isFinite(Number(pacePct));
    const clampedPace = hasPace ? Math.max(1, Math.min(99, Number(pacePct))) : null;

    const strongFill = clampedPct >= 100
        ? 'bg-[var(--ds-danger)]'
        : clampedPct >= 80
            ? 'bg-[var(--ds-yellow)]'
            : 'bg-[var(--ds-brand)]';
    const softFill = clampedPct >= 100
        ? 'bg-[var(--ds-danger)]/35'
        : clampedPct >= 80
            ? 'bg-[var(--ds-yellow)]/35'
            : 'bg-[var(--ds-brand)]/35';

    const titleContent = (
        <span className="inline-flex items-center gap-1 text-sm font-medium text-[var(--ds-text-primary)]">
            <span>{label}</span>
            {expandable && (
                expanded
                    ? <ChevronDown className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                    : <ChevronRight className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
            )}
        </span>
    );

    return (
        <div
            className="grid gap-2.5 @lg:grid-cols-[minmax(175px,215px)_minmax(0,1fr)_minmax(76px,auto)] @lg:items-center @lg:gap-5"
            data-testid={testId || undefined}
        >
            <div className="min-w-0">
                {expandable ? (
                    <button
                        type="button"
                        onClick={onToggle}
                        aria-expanded={expanded}
                        className="group -mx-1.5 inline-flex max-w-full items-center rounded-md px-1.5 py-0.5 text-left transition-colors hover:bg-[var(--ds-fill-ghost-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                    >
                        {titleContent}
                    </button>
                ) : (
                    <div>{titleContent}</div>
                )}
                {subtitle && (
                    <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{subtitle}</p>
                )}
            </div>

            <div className="min-w-0 pt-0.5">
                <div
                    role="meter"
                    aria-label={label}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={Math.round(clampedPct)}
                    aria-valuetext={valueText}
                    className="relative h-2 w-full rounded-full bg-[var(--ds-fill-nav-active)]"
                >
                    <div
                        className={cn(
                            'h-full rounded-full transition-all duration-300',
                            clampedSecondary !== null ? softFill : strongFill,
                        )}
                        style={{ width: `${clampedPct > 0 ? Math.max(clampedPct, 1.5) : 0}%` }}
                    />
                    {clampedSecondary !== null && clampedSecondary > 0 && (
                        <div
                            className={cn(
                                'absolute inset-y-0 left-0 rounded-full transition-all duration-300',
                                strongFill,
                            )}
                            style={{ width: `${Math.max(clampedSecondary, 1.5)}%` }}
                        />
                    )}
                    {clampedPace !== null && (
                        <span
                            aria-hidden
                            className="pointer-events-none absolute top-1/2 h-3.5 w-[2px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-[var(--ds-text-primary)] ring-2 ring-[var(--ds-surface-1)]"
                            style={{ left: `${clampedPace}%` }}
                        />
                    )}
                </div>
                {paceLabel && (
                    <div className="relative mt-1.5 h-4">
                        <span
                            className={cn(
                                'absolute top-0 text-[12px] leading-4 tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]',
                                clampedPace === null || (clampedPace >= 20 && clampedPace <= 80)
                                    ? '-translate-x-1/2'
                                    : clampedPace < 20
                                        ? 'left-0'
                                        : 'right-0',
                            )}
                            style={
                                clampedPace !== null && clampedPace >= 20 && clampedPace <= 80
                                    ? { left: `${clampedPace}%` }
                                    : clampedPace === null
                                        ? { left: '50%' }
                                        : undefined
                            }
                        >
                            {paceLabel}
                        </span>
                    </div>
                )}
            </div>

            <div className="flex items-baseline justify-between gap-2 @lg:block @lg:text-right">
                <span className="text-sm font-medium tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">
                    {valueText}
                </span>
                {valueHint && (
                    <span className="block text-[12px] tabular-nums whitespace-nowrap text-[var(--ds-text-muted)]">
                        {valueHint}
                    </span>
                )}
            </div>
        </div>
    );
}

function PersonalEmptyUsage() {
    const { user, reload } = useSession();
    const navigate = useNavigate();
    const [switching, setSwitching] = useState(null);

    const companies = useMemo(() => {
        const all = [...(user.owned_workspaces || []), ...(user.workspaces || [])];
        return all.filter((ws, i, arr) => ws && !ws.is_personal && arr.findIndex((c) => c.id === ws.id) === i);
    }, [user]);

    const switchTo = async (id) => {
        setSwitching(id);
        try {
            clearActiveView();
            await api('POST', '/api/account/workspace', { id });
            await reload();
            toast.success(__('Active space switched.'));
            navigate('/app/account?tab=usage');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSwitching(null);
        }
    };

    return (
        <Card className="min-w-0 divide-y divide-[var(--ds-border-divider)]" data-testid="usage-panel">
            <div className="p-6 sm:p-8">
                <div className="flex flex-wrap items-center gap-2.5">
                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Your usage')}</h2>
                    <span className="text-sm text-[var(--ds-text-muted)]">{__('Personal space')}</span>
                </div>
                <p className="mt-3 text-base font-semibold text-[var(--ds-text-primary)]">
                    {__('Credits are managed per company workspace.')}
                </p>
                <p className="mt-1.5 max-w-xl text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                    {__('Switch to one of your company spaces to track your personal credit consumption, your cap, and the renewal cycle.')}
                </p>
                {companies.length > 0 && (
                    <div className="mt-5 flex flex-wrap gap-2">
                        {companies.map((company) => (
                            <Button
                                key={company.id}
                                type="button"
                                variant="outline"
                                size="sm"
                                className="whitespace-nowrap"
                                busy={switching === company.id}
                                onClick={() => switchTo(company.id)}
                            >
                                <Building2 className="size-3.5" aria-hidden />
                                {company.name}
                            </Button>
                        ))}
                    </div>
                )}
            </div>
        </Card>
    );
}

export function UsagePanel() {
    const { workspace, view } = useSession();
    const isPersonal = Boolean(workspace?.is_personal);

    const { data, error, loading, reload } = useResource(
        () => (workspace?.id && !isPersonal ? api('GET', `/api/workspaces/${workspace.id}/usage/me`) : null),
        `usage:${workspace?.id ?? 'none'}:${view}`,
    );

    const [expanded, setExpanded] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [asking, setAsking] = useState(false);
    const [nowMs, setNowMs] = useState(() => Date.now());

    useEffect(() => {
        const timer = window.setInterval(() => setNowMs(Date.now()), 30000);
        return () => window.clearInterval(timer);
    }, []);

    if (isPersonal) {
        return <PersonalEmptyUsage />;
    }

    if (loading && !data) {
        return (
            <Card className="p-6 sm:p-8">
                <Loading rows={4} />
            </Card>
        );
    }

    if (error) {
        return (
            <Card className="p-6 sm:p-8">
                <LoadError error={error} retry={reload} />
            </Card>
        );
    }

    const usage = data?.data;
    if (!usage) {
        return null;
    }

    const {
        workspace: ws,
        is_owner: isOwner,
        cycle,
        me,
        company,
        updated_at: updatedAt,
    } = usage;

    const kindsMap = usageKindLabels();
    const resetShort = shortDate(cycle.renews_at);
    const cycleSubtitle = resetShort
        ? __('Resets on :date', { date: resetShort })
        : __('30-day rolling cycle');
    const capSubtitle = me.cap_source === 'default_learner'
        ? `${__('Default learner cap')} · ${cycleSubtitle}`
        : cycleSubtitle;
    const cyclePaceLabel = cycle.pace_pct !== null
        ? __('Now: day :day of :total', { day: cycle.days_elapsed, total: cycle.days_total })
        : null;

    const handleRefresh = async () => {
        setRefreshing(true);
        try {
            await reload();
            setNowMs(Date.now());
        } finally {
            setRefreshing(false);
        }
    };

    const askCapRaise = me.cap !== null && (me.cap_pct ?? 0) >= 80;
    const handleRequestCredits = async () => {
        setAsking(true);
        try {
            await api('POST', `/api/workspaces/${ws.id}/credits/request`, { cap: askCapRaise });
            toast.success(
                askCapRaise
                    ? __('The owner of the company was asked to raise your cap.')
                    : __('The owner of the company was asked to recharge.'),
            );
        } catch (err) {
            if (err.code === 'credits_request_sent') {
                toast.success(__('The owner was already asked this hour.'));
            } else {
                toast.error(humanError(err));
            }
        } finally {
            setAsking(false);
        }
    };

    const maxKindAmount = Math.max(1, ...(me.kinds || []).map((k) => k.amount));
    const showPersonalOnlyFallback = me.cap === null && company.plan <= 0;
    const cycleStrongDot = company.plan_pct >= 100
        ? 'bg-[var(--ds-danger)]'
        : company.plan_pct >= 80
            ? 'bg-[var(--ds-yellow)]'
            : 'bg-[var(--ds-brand)]';
    const cycleSoftDot = company.plan_pct >= 100
        ? 'bg-[var(--ds-danger)]/35'
        : company.plan_pct >= 80
            ? 'bg-[var(--ds-yellow)]/35'
            : 'bg-[var(--ds-brand)]/35';

    return (
        <Card className="min-w-0 divide-y divide-[var(--ds-border-divider)]" data-testid="usage-panel">
            {/* Section 1: Header + Pacing summary + Core meters */}
            <div className="p-6 sm:p-8">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-baseline gap-2.5">
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Your usage')}</h2>
                        <span className="text-sm text-[var(--ds-text-muted)]">
                            {ws.plan_title || ws.name}
                        </span>
                    </div>
                    {ws.plan_title && (
                        <span className="text-xs text-[var(--ds-text-muted)]">{ws.name}</span>
                    )}
                </div>

                <p className="mt-3 text-[15px] font-semibold leading-snug text-[var(--ds-text-primary)] sm:text-base" data-testid="usage-pacing-summary">
                    {pacingSummary(usage)}
                </p>

                <div className="@container mt-6 grid gap-6">
                    {me.cap !== null && (
                        <ClaudeUsageMeter
                            label={__('Your personal cap')}
                            subtitle={capSubtitle}
                            pct={me.cap_pct}
                            pacePct={cycle.pace_pct}
                            paceLabel={cyclePaceLabel}
                            valueText={`${formatPct(me.cap_pct)} %`}
                            valueHint={`${formatCredits(me.spent_cycle)} / ${formatCredits(me.cap)}`}
                            testId="usage-meter-cap"
                        />
                    )}

                    {(company.plan > 0 || ws.has_subscription) && (
                        <div className="grid gap-4">
                            <ClaudeUsageMeter
                                label={__('This cycle (30 days)')}
                                subtitle={cycleSubtitle}
                                pct={company.plan_pct}
                                secondaryPct={expanded ? company.my_share_pct : null}
                                pacePct={cycle.pace_pct}
                                paceLabel={cyclePaceLabel}
                                valueText={`${formatPct(company.plan_pct)} %`}
                                valueHint={`${formatCredits(company.plan_used)} / ${formatCredits(company.plan)}`}
                                expandable
                                expanded={expanded}
                                onToggle={() => setExpanded((v) => !v)}
                                testId="usage-meter-cycle"
                            />

                            {expanded && (
                                <div
                                    className="grid gap-5 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-4 sm:p-5"
                                    data-testid="usage-breakdown"
                                >
                                    {/* Two-tone legend & quick personal/company summary */}
                                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ds-border-divider)] pb-3.5 text-xs">
                                        <div className="flex flex-wrap items-center gap-4 text-[var(--ds-text-secondary)]">
                                            <span className="inline-flex items-center gap-1.5">
                                                <span className={cn('size-2 rounded-full', cycleStrongDot)} aria-hidden />
                                                <span>
                                                    {__('Your share')}:{' '}
                                                    <strong className="font-semibold tabular-nums text-[var(--ds-text-primary)]">
                                                        {__(':count credits', { count: formatCredits(me.spent_cycle) })}
                                                    </strong>
                                                    {me.spent_today > 0 && (
                                                        <span className="text-[var(--ds-text-muted)]">
                                                            {' '}({__('today')}: {formatCredits(me.spent_today)})
                                                        </span>
                                                    )}
                                                </span>
                                            </span>
                                            <span className="inline-flex items-center gap-1.5">
                                                <span className={cn('size-2 rounded-full', cycleSoftDot)} aria-hidden />
                                                <span>
                                                    {__('Company plan')}:{' '}
                                                    <strong className="font-semibold tabular-nums text-[var(--ds-text-primary)]">
                                                        {formatCredits(company.plan_used)} / {formatCredits(company.plan)}
                                                    </strong>
                                                </span>
                                            </span>
                                        </div>
                                        <span className="tabular-nums text-[var(--ds-text-muted)]">
                                            {__(':count left in plan', { count: formatCredits(company.plan_left) })}
                                        </span>
                                    </div>

                                    {/* Personal breakdown by category */}
                                    <div className="grid gap-2.5">
                                        <p className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Your breakdown by usage')}</p>
                                        {me.kinds.length === 0 ? (
                                            <p className="text-xs text-[var(--ds-text-muted)]">
                                                {__('You have not spent any credits during this cycle yet.')}
                                            </p>
                                        ) : (
                                            <ul className="grid gap-2">
                                                {me.kinds.map((item) => {
                                                    const relPct = Math.max(4, Math.min(100, (item.amount / maxKindAmount) * 100));
                                                    return (
                                                        <li
                                                            key={item.kind}
                                                            className="grid grid-cols-[minmax(120px,170px)_1fr_auto] items-center gap-3 text-xs"
                                                        >
                                                            <span className="truncate text-[var(--ds-text-secondary)]">
                                                                {kindsMap[item.kind] ?? item.kind}
                                                            </span>
                                                            <div className="h-1.5 w-full overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                                                <div
                                                                    className="h-full rounded-full bg-[var(--ds-brand)]/80"
                                                                    style={{ width: `${relPct}%` }}
                                                                />
                                                            </div>
                                                            <span className="tabular-nums text-[var(--ds-text-primary)]">
                                                                {formatCredits(item.amount)}
                                                            </span>
                                                        </li>
                                                    );
                                                })}
                                            </ul>
                                        )}
                                    </div>

                                    {/* Recent personal activity */}
                                    {me.recent.length > 0 && (
                                        <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-3.5">
                                            <p className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Your recent activity')}</p>
                                            <ul className="divide-y divide-[var(--ds-border-divider)] text-xs">
                                                {me.recent.slice(0, 8).map((entry) => (
                                                    <li
                                                        key={entry.id}
                                                        className="flex items-center justify-between gap-3 py-1.5"
                                                    >
                                                        <span className="truncate text-[var(--ds-text-primary)]">
                                                            {kindsMap[entry.kind] ?? entry.kind}
                                                        </span>
                                                        <span className="ms-auto shrink-0 tabular-nums text-[var(--ds-text-muted)]">
                                                            {dateTimeOf(entry.created_at)}
                                                        </span>
                                                        <span className="w-20 shrink-0 text-right font-medium tabular-nums text-[var(--ds-text-secondary)]">
                                                            {entry.amount > 0 && entry.amount < 0.01 ? '< 0,01' : `-${formatCredits(entry.amount)}`}
                                                        </span>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    )}

                    {showPersonalOnlyFallback && (
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3 text-sm">
                            <span className="inline-flex items-center gap-2 text-[var(--ds-text-secondary)]">
                                <Gauge className="size-4 text-[var(--ds-text-muted)]" aria-hidden />
                                {__('Your consumption over the last 30 days')}
                            </span>
                            <span className="font-medium tabular-nums text-[var(--ds-text-primary)]">
                                {__(':count credits', { count: formatCredits(me.spent_cycle) })}
                            </span>
                        </div>
                    )}
                </div>

                {/* Quick subtle personal spend line when breakdown is collapsed */}
                {!expanded && (company.plan > 0 || ws.has_subscription) && (
                    <div className="mt-5 flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--ds-text-muted)]">
                        <span>
                            {__('Your personal consumption this cycle')}:{' '}
                            <strong className="font-medium tabular-nums text-[var(--ds-text-secondary)]">
                                {__(':count credits', { count: formatCredits(me.spent_cycle) })}
                            </strong>
                            {me.spent_today > 0 && (
                                <> · {__('today')}: <span className="tabular-nums">{formatCredits(me.spent_today)}</span></>
                            )}
                        </span>
                        <button
                            type="button"
                            onClick={() => setExpanded(true)}
                            className="font-medium text-[var(--ds-text-secondary)] underline-offset-4 hover:text-[var(--ds-text-primary)] hover:underline"
                        >
                            {__('See breakdown')}
                        </button>
                    </div>
                )}
            </div>

            {/* Section 2: Extra credits (top-ups) */}
            <div className="p-6 sm:p-8">
                <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Extra credits')}</h3>
                <p className="mt-1 text-xs leading-relaxed text-[var(--ds-text-muted)]">
                    {__('Top-up credits never expire and automatically take over once monthly plan credits reach 100%.')}
                </p>

                <div className="mt-4 grid gap-3 sm:grid-cols-2">
                    <div className="flex flex-wrap items-baseline justify-between gap-x-3 rounded-lg border border-[var(--ds-border-divider)] px-4 py-3">
                        <span className="text-sm text-[var(--ds-text-secondary)]">{__('Top-up balance')}</span>
                        <span className="text-sm font-semibold tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">
                            {__(':count credits', { count: formatCredits(company.added) })}
                        </span>
                    </div>
                    <div className="flex flex-wrap items-baseline justify-between gap-x-3 rounded-lg border border-[var(--ds-border-divider)] px-4 py-3">
                        <span className="text-sm text-[var(--ds-text-secondary)]">{__('Total available now')}</span>
                        <span className="text-sm font-semibold tabular-nums whitespace-nowrap text-[var(--ds-text-primary)]">
                            {__(':count credits', { count: formatCredits(company.available) })}
                        </span>
                    </div>
                </div>

                {company.allocated > 0 && (
                    <p className="mt-2.5 text-xs text-[var(--ds-text-muted)]">
                        {__(':count credits currently reserved for actions in progress.', { count: formatCredits(company.allocated) })}
                    </p>
                )}
            </div>

            {/* Section 3: Personal cap & actions */}
            <div className="flex flex-wrap items-center justify-between gap-4 p-6 sm:p-8">
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Personal spend cap')}</h3>
                        {me.cap !== null ? (
                            <Badge variant={(me.cap_pct ?? 0) >= 100 ? 'destructive' : (me.cap_pct ?? 0) >= 80 ? 'warning' : 'outline'}>
                                {__(':count credits / 30d', { count: formatCredits(me.cap) })}
                            </Badge>
                        ) : (
                            <Badge variant="outline">{__('No cap')}</Badge>
                        )}
                    </div>
                    <p className="mt-1 text-xs leading-relaxed text-[var(--ds-text-muted)]">
                        {me.cap !== null
                            ? __(':left credits left before reaching your cap for this cycle.', { left: formatCredits(me.cap_left) })
                            : __('No individual limit set. You share the company’s active credit pool.')}
                        {cycle.renews_at ? ` ${__('Next renewal: :date.', { date: dateOf(cycle.renews_at) })}` : ''}
                    </p>
                </div>

                {isOwner ? (
                    <Button variant="outline" size="sm" asChild className="shrink-0 whitespace-nowrap">
                        <Link to="/app/billing">
                            {__('Manage in Subscription')}
                            <ArrowUpRight className="size-3.5" aria-hidden />
                        </Link>
                    </Button>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="shrink-0 whitespace-nowrap"
                        busy={asking}
                        onClick={handleRequestCredits}
                        data-testid="usage-request-credits"
                    >
                        {askCapRaise ? __('Ask to raise my cap') : __('Ask for a recharge')}
                    </Button>
                )}
            </div>

            {/* Footer: Refresh button + Last updated timestamp (exact Claude pattern) */}
            <div className="flex flex-wrap items-center justify-between gap-3 px-6 py-3.5 sm:px-8">
                <div className="flex items-center gap-2.5 text-xs text-[var(--ds-text-muted)]">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-xs"
                        className="border border-[var(--ds-border-divider)] text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                        onClick={handleRefresh}
                        disabled={refreshing}
                        aria-label={__('Refresh')}
                        data-testid="usage-refresh"
                    >
                        <RefreshCw className={cn('size-3.5', refreshing && 'animate-spin')} aria-hidden />
                    </Button>
                    <span>
                        {__('Last updated: :time', { time: formatUpdatedAgo(updatedAt, nowMs) })}
                    </span>
                </div>
                {isOwner && (
                    <Link
                        to="/app/billing"
                        className="inline-flex items-center gap-1 text-xs font-medium whitespace-nowrap text-[var(--ds-text-secondary)] transition-colors hover:text-[var(--ds-text-primary)]"
                    >
                        {__('Team breakdown & invoices')}
                        <ArrowUpRight className="size-3.5" aria-hidden />
                    </Link>
                )}
            </div>
        </Card>
    );
}
