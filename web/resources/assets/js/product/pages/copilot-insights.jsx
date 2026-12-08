import { useState } from 'react';
import { AlertTriangle, CheckCircle2, Compass, FilePlus2, HelpCircle, Lock, Monitor, Sparkles, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Alert, Badge, Card } from '../ui/misc';

/**
 * Lot 16, PR 16.1 (C6): In-The-Flow Copilot analytics & friction points panel (`/app/copilot`).
 * Shows resolution KPIs, highest-friction tutorial steps, and unanswered learner queries with
 * direct one-click conversion into draft tutorial requests.
 */
export function CopilotInsightsPanel({ base }) {
    const res = useResource(
        () => api('GET', `${base}/copilot/insights`),
        `copilot-insights-${base}`,
    );
    const [busyGapId, setBusyGapId] = useState(null);

    if (res.loading && !res.data) {
        return <Loading />;
    }
    if (res.error && !res.data) {
        return <LoadError error={res.error} retry={res.reload} />;
    }

    const data = res.data?.data ?? {};
    const kpis = data.kpis ?? {};
    const frictionSteps = Array.isArray(data.friction_steps) ? data.friction_steps : [];
    const unansweredGaps = Array.isArray(data.unanswered_gaps) ? data.unanswered_gaps : [];

    const convertGap = async (gid) => {
        setBusyGapId(gid);
        try {
            await api('POST', `${base}/copilot/gaps/${gid}/convert-draft`);
            await res.reload();
            toast.success(__('Draft tutorial request created.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyGapId(null);
        }
    };

    const dismissGap = async (gid) => {
        setBusyGapId(gid);
        try {
            await api('POST', `${base}/copilot/gaps/${gid}/dismiss`);
            await res.reload();
            toast.success(__('Unanswered question dismissed.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyGapId(null);
        }
    };

    return (
        <div className="grid min-w-0 gap-5" data-testid="copilot-insights-panel">
            {!data.entitled_web && (
                <Alert variant="warning" className="min-w-0" data-testid="copilot-upgrade-notice">
                    <Lock className="size-4 shrink-0 text-warning" aria-hidden />
                    <p className="min-w-0 flex-1 text-sm text-label-1">
                        {__('The In-The-Flow Web Copilot is included in the Pro plan, and the hybrid Web + Windows Desktop Copilot is included in the Enterprise plan.')}
                    </p>
                </Alert>
            )}

            {/* KPI Summary Row */}
            <div className="grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-4" data-testid="copilot-kpi-grid">
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Guided helps')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">{kpis.total_hits ?? 0}</span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Coverage rate')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">
                        {kpis.coverage_rate === null || kpis.coverage_rate === undefined ? '—' : `${kpis.coverage_rate} %`}
                    </span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Friction points')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">{kpis.total_frictions ?? 0}</span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Unanswered questions')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">{kpis.open_gaps_count ?? 0}</span>
                </Card>
            </div>

            {/* C6 Per-Step Friction Points */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="copilot-friction-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <AlertTriangle className="size-4 shrink-0 text-warning" aria-hidden />
                        <h2 className="text-base font-semibold text-label-1">{__('Steps with highest friction')}</h2>
                    </div>
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant={data.entitled_web ? 'success' : 'outline'}>{__('Web Copilot')}</Badge>
                        <Badge variant={data.entitled_desktop ? 'success' : 'outline'}>{__('Windows Desktop')}</Badge>
                    </div>
                </div>
                <p className="text-sm text-label-2">
                    {__('Identify the exact software steps where learners repeatedly ask for help or get stuck, so you can clarify or re-record only what matters.')}
                </p>

                {frictionSteps.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-dashed border-stroke bg-fill-1/40 px-4 py-3.5 text-sm text-label-2"
                        data-testid="copilot-friction-empty"
                    >
                        <Compass className="mt-0.5 size-4 shrink-0 text-label-3" aria-hidden />
                        <span>
                            {__('No step friction recorded yet. As learners use the In-The-Flow Copilot on your web apps or Windows software, the most challenging steps will surface here automatically.')}
                        </span>
                    </div>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="copilot-friction-list">
                        {frictionSteps.map((step) => {
                            const rateVariant = step.friction_rate >= 50
                                ? 'destructive'
                                : step.friction_rate >= 20
                                    ? 'warning'
                                    : 'default';
                            return (
                                <li
                                    key={step.id}
                                    className="flex min-w-0 flex-col gap-2 rounded-lg border border-stroke px-3.5 py-2.5 text-sm sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                            <Badge variant="outline">{__('Step :n', { n: step.step_index })}</Badge>
                                            <p className="font-medium text-label-1 break-words">{step.step_label}</p>
                                            <Badge variant="default">
                                                {step.channel === 'desktop' ? __('Windows') : __('Web')}
                                            </Badge>
                                        </div>
                                        {step.context && (
                                            <p className="mt-0.5 break-all font-mono text-xs text-label-3">{step.context}</p>
                                        )}
                                    </div>
                                    <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                        <Badge variant="outline">
                                            {__(':n helps', { n: step.hits_count })}
                                        </Badge>
                                        <Badge variant={rateVariant}>
                                            {__(':n% friction', { n: step.friction_rate })}
                                        </Badge>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </Card>

            {/* Unanswered Copilot Queries -> Direct Draft Tutorial Loop */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="copilot-gaps-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <HelpCircle className="size-4 shrink-0 text-primary" aria-hidden />
                        <h2 className="text-base font-semibold text-label-1">{__('Unanswered Copilot questions')}</h2>
                    </div>
                    <Badge variant="outline">{unansweredGaps.length}</Badge>
                </div>
                <p className="text-sm text-label-2">
                    {__('Screens and questions where no verified procedure matched yet. Turn recurring needs into a draft tutorial request in one click.')}
                </p>

                {unansweredGaps.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-dashed border-stroke bg-fill-1/40 px-4 py-3.5 text-sm text-label-2"
                        data-testid="copilot-gaps-empty"
                    >
                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />
                        <span>
                            {__('No unanswered Copilot questions right now. Every recurring gap detected in the field will appear here for your creators.')}
                        </span>
                    </div>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="copilot-gaps-list">
                        {unansweredGaps.map((gap) => (
                            <li
                                key={gap.id}
                                className="flex min-w-0 flex-col gap-2.5 rounded-lg border border-stroke px-3.5 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                        <p className="font-medium text-label-1">{gap.query_text}</p>
                                        <Badge variant="warning">
                                            {__(':n× requested', { n: gap.occurrences })}
                                        </Badge>
                                        <Badge variant="outline">
                                            {gap.channel === 'desktop' ? (
                                                <span className="inline-flex items-center gap-1">
                                                    <Monitor className="size-3" aria-hidden />
                                                    {__('Windows')}
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1">
                                                    <Sparkles className="size-3" aria-hidden />
                                                    {__('Web')}
                                                </span>
                                            )}
                                        </Badge>
                                    </div>
                                    <div className="mt-1 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 font-mono text-xs text-label-3">
                                        {gap.context && <span className="break-all">{gap.context}</span>}
                                        {gap.context && <span aria-hidden>·</span>}
                                        <span className="whitespace-nowrap">{__('Last seen :date', { date: dateTimeOf(gap.last_seen_at) })}</span>
                                    </div>
                                </div>
                                <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="default"
                                        busy={busyGapId === gap.id}
                                        disabled={busyGapId !== null}
                                        onClick={() => convertGap(gap.id)}
                                        data-testid={`convert-gap-${gap.id}`}
                                    >
                                        <FilePlus2 className="size-3.5" aria-hidden />
                                        {__('Create draft tutorial')}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        disabled={busyGapId !== null}
                                        onClick={() => dismissGap(gap.id)}
                                        data-testid={`dismiss-gap-${gap.id}`}
                                    >
                                        <X className="size-3.5" aria-hidden />
                                        {__('Dismiss')}
                                    </Button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
        </div>
    );
}
