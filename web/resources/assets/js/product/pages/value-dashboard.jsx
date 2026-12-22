import { useState } from 'react';
import { IconAward as Award, IconCircleCheck as CheckCircle2, IconClock as Clock, IconDownload as Download, IconFileSpreadsheet as FileSpreadsheet, IconFileText as FileText, IconLock as Lock, IconShieldCheck as ShieldCheck, IconSparkles as Sparkles, IconTrendingUp as TrendingUp } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, canManage, dateTimeOf, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

const approvalVariant = {
    approved: 'success',
    pending: 'warning',
    rejected: 'destructive',
    none: 'neutral',
};

const approvalText = (status) => {
    if (status === 'approved') return __('Approved');
    if (status === 'pending') return __('Pending approval');
    if (status === 'rejected') return __('Rejected');
    return __('Not submitted');
};

/**
 * Lot 14, PR 14.2 (Brief C1): Value Dashboard & Compliance Audit Dossier exporter.
 * Strictly for creators/managers (never learners), responsive 375px with zero horizontal overflow.
 */
export function ValueDashboardPanel({ base }) {
    const { role } = useSession();
    const allowExport = canManage(role);
    const [period, setPeriod] = useState('90d');

    const { data, error, loading, reload } = useResource(
        () => api('GET', `${base}/value-report?period=${encodeURIComponent(period)}`),
        `${base}:value:${period}`,
    );

    if (loading && !data) {
        return <Loading rows={5} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    const report = data?.data;
    if (!report) {
        return null;
    }

    const value = report.value || {};
    const learning = report.learning || {};
    const compliance = report.compliance || {};
    const entitlements = report.entitlements || {};
    const topCourses = report.top_courses || [];

    return (
        <div className="grid min-w-0 gap-6" data-testid="value-dashboard-panel">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-lg font-semibold text-[var(--ds-text-primary)]">{__('Value & compliance dashboard')}</h2>
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        {__('Estimated hours saved, compliance posture and exportable audit dossier.')}
                    </p>
                </div>
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <div className="w-44">
                        <Select
                            aria-label={__('Analysis period')}
                            value={period}
                            onValueChange={setPeriod}
                            options={[
                                { value: '30d', label: __('Last 30 days') },
                                { value: '90d', label: __('Last 90 days') },
                                { value: '365d', label: __('Last 12 months') },
                                { value: 'all', label: __('All time') },
                            ]}
                        />
                    </div>
                </div>
            </div>

            <div className="grid min-w-0 grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <Card className="grid min-w-0 gap-1 p-4" data-testid="kpi-hours-saved">
                    <span className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                        <Sparkles className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                        {__('Hours saved')}
                    </span>
                    <p className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{`${value.total_hours_saved ?? 0}\u00a0h`}</p>
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {__('Authoring :a h · Support :s h', { a: value.authoring_hours_saved ?? 0, s: value.support_hours_saved ?? 0 }).replace(/ h\b/g, '\u00a0h')}
                    </p>
                </Card>

                <Card className="grid min-w-0 gap-1 p-4" data-testid="kpi-compliance-rate">
                    <span className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                        <ShieldCheck className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                        {__('Compliance rate')}
                    </span>
                    <p className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">
                        {compliance.compliance_rate === null || compliance.compliance_rate === undefined ? '—' : `${compliance.compliance_rate}\u00a0%`}
                    </p>
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {__(':done of :total completions', { done: learning.completions ?? 0, total: learning.enrollments ?? 0 })}
                    </p>
                </Card>

                <Card className="grid min-w-0 gap-1 p-4" data-testid="kpi-certificates">
                    <span className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                        <Award className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                        {document.documentElement.lang?.startsWith('en') ? 'Valid certificates' : 'Attestations valides'}
                    </span>
                    <p className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{learning.certificates_issued ?? 0}</p>
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {__('Delta completed: :done · pending: :pending', {
                            done: compliance.deltas_completed ?? 0,
                            pending: compliance.deltas_pending ?? 0,
                        })}
                    </p>
                </Card>

                <Card className="grid min-w-0 gap-1 p-4" data-testid="kpi-freshness">
                    <span className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                        <Clock className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                        {__('Catalogue freshness')}
                    </span>
                    <p className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">
                        {`${compliance.courses_fresh ?? 0} / ${learning.courses_total ?? 0}`}
                    </p>
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {__('Overdue reviews: :n · Pending approvals: :p', {
                            n: compliance.reviews_overdue ?? 0,
                            p: compliance.approvals_pending ?? 0,
                        })}
                    </p>
                </Card>
            </div>

            <Card className="grid min-w-0 gap-4 p-5" data-testid="audit-dossier-card">
                <div className="flex min-w-0 flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h3 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                            <FileText className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                            {__('Compliance audit dossier')}
                        </h3>
                        <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">
                            {__('Download a complete proof package including course versions, review schedules, immutable approval logs, Delta recertifications and valid certificates.')}
                        </p>
                    </div>
                    {allowExport && entitlements.audit_export && (
                        <div className="flex flex-wrap items-center gap-2">
                            <Button asChild size="sm" data-testid="export-audit-pdf-btn">
                                <a href={`${base}/audit-dossier.pdf`} download="dossier-audit.pdf">
                                    <Download className="size-3.5" aria-hidden />
                                    {__('Export PDF')}
                                </a>
                            </Button>
                            <Button asChild size="sm" variant="outline" data-testid="export-audit-csv-btn">
                                <a href={`${base}/audit-dossier.csv`} download="dossier-audit.csv">
                                    <FileSpreadsheet className="size-3.5" aria-hidden />
                                    {__('Export CSV')}
                                </a>
                            </Button>
                        </div>
                    )}
                </div>

                {!entitlements.audit_export && (
                    <Alert variant="warning" className="min-w-0" data-testid="audit-upgrade-notice">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('PDF and CSV compliance audit dossiers are included starting with the Pro plan.')}
                        </p>
                    </Alert>
                )}

                {entitlements.audit_export && !allowExport && (
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {__('Only workspace administrators and owners can download the full compliance audit dossier.')}
                    </p>
                )}
            </Card>

            <div className="grid min-w-0 gap-4 lg:grid-cols-2">
                <Card className="grid min-w-0 gap-3 p-5">
                    <h3 className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                        <TrendingUp className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        {__('Production & support impact')}
                    </h3>
                    <dl className="grid grid-cols-2 gap-3 text-sm">
                        <div className="rounded-lg border border-[var(--ds-border-divider)] p-3">
                            <dt className="text-xs text-[var(--ds-text-muted)]">{__('Tutorials produced')}</dt>
                            <dd className="mt-0.5 font-semibold tabular-nums text-[var(--ds-text-primary)]">{value.tutorials_produced ?? 0}</dd>
                        </div>
                        <div className="rounded-lg border border-[var(--ds-border-divider)] p-3">
                            <dt className="text-xs text-[var(--ds-text-muted)]">{__('Interactive simulations')}</dt>
                            <dd className="mt-0.5 font-semibold tabular-nums text-[var(--ds-text-primary)]">{value.simulations_count ?? 0}</dd>
                        </div>
                        <div className="rounded-lg border border-[var(--ds-border-divider)] p-3">
                            <dt className="text-xs text-[var(--ds-text-muted)]">{__('Questions answered')}</dt>
                            <dd className="mt-0.5 font-semibold tabular-nums text-[var(--ds-text-primary)]">{value.questions_answered ?? 0}</dd>
                        </div>
                        <div className="rounded-lg border border-[var(--ds-border-divider)] p-3">
                            <dt className="text-xs text-[var(--ds-text-muted)]">{__('Open knowledge gaps')}</dt>
                            <dd className="mt-0.5 font-semibold tabular-nums text-[var(--ds-text-primary)]">{value.unanswered_gaps ?? 0}</dd>
                        </div>
                    </dl>
                </Card>

                <Card className="grid min-w-0 gap-3 p-5">
                    <h3 className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                        <CheckCircle2 className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        {__('Top courses')}
                    </h3>
                    {topCourses.length === 0 ? (
                        <p className="text-sm text-[var(--ds-text-muted)]">{__('No course activity recorded yet.')}</p>
                    ) : (
                        <ul className="grid min-w-0 gap-2">
                            {topCourses.map((c, idx) => (
                                <li key={`${c.title}-${idx}`} className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] px-3 py-2 text-sm">
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate font-medium text-[var(--ds-text-primary)]">{c.title}</p>
                                        <p className="text-xs text-[var(--ds-text-muted)]">
                                            {`${c.version_label} · ${__(':done of :total completions', { done: c.completed, total: c.enrolled })}`}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-2">
                                        <Badge variant={approvalVariant[c.approval_status] || 'neutral'}>
                                            {approvalText(c.approval_status)}
                                        </Badge>
                                        <span className="text-xs font-semibold tabular-nums text-[var(--ds-text-secondary)]">{`${c.completion_rate}%`}</span>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
            </div>

            {report.generated_at && (
                <p className="text-xs text-[var(--ds-text-muted)]">
                    {__('Updated on :date', { date: dateTimeOf(report.generated_at) })}
                </p>
            )}
        </div>
    );
}
