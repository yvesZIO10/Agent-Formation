import { useCallback, useEffect, useState } from 'react';
import { IconCalendarTime as CalendarClock, IconCircleCheck as CheckCircle2, IconClock as Clock, IconFileCheck as FileCheck2, IconLock as Lock, IconSend as Send, IconShieldExclamation as ShieldAlert, IconCircleX as XCircle } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, canManage, dateOf, dateTimeOf, humanError } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { DatePicker } from '../ui/date-picker';
import { Label, Textarea } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

const NONE = 'none';

const unixToDay = (ts) => {
    if (!ts) {
        return '';
    }
    const d = new Date(Number(ts) * 1000);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

const dayToUnix = (day) => {
    if (!day) {
        return null;
    }
    const [y, m, d] = day.split('-').map(Number);
    if (!y || !m || !d) {
        return null;
    }
    return Math.floor(new Date(y, m - 1, d, 12, 0, 0).getTime() / 1000);
};

const statusBadgeVariant = {
    approved: 'success',
    pending: 'warning',
    rejected: 'destructive',
    none: 'neutral',
};

const statusLabel = (status) => {
    if (status === 'approved') return __('Approved');
    if (status === 'pending') return __('Pending approval');
    if (status === 'rejected') return __('Rejected');
    return __('Not submitted');
};

/**
 * Lot 14, PR 14.2: Course review schedule (all tiers) + Enterprise formal approval workflow
 * with immutable decision log (requester, approver/rejecter, mandatory rejection reason).
 */
export function CourseGovernancePanel({ course, base, onCourseChanged }) {
    const { role } = useSession();
    const allowApprove = canManage(role);
    const gov = course.governance || {};

    const [dueDay, setDueDay] = useState(() => unixToDay(gov.review_due_at));
    const [interval, setIntervalValue] = useState(() => (gov.review_interval_days ? String(gov.review_interval_days) : NONE));
    const [savingSchedule, setSavingSchedule] = useState(false);

    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [approvalData, setApprovalData] = useState(null);

    const [requestNote, setRequestNote] = useState('');
    const [submittingRequest, setSubmittingRequest] = useState(false);

    const [decisionNotes, setDecisionNotes] = useState({});
    const [decidingId, setDecidingId] = useState(null);

    const loadApprovals = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const res = await api('GET', `${base}/courses/${course.id}/approvals`);
            setApprovalData(res.data);
            if (res.data?.governance) {
                setDueDay(unixToDay(res.data.governance.review_due_at));
                setIntervalValue(res.data.governance.review_interval_days ? String(res.data.governance.review_interval_days) : NONE);
            }
        } catch (e) {
            setError(e);
        } finally {
            setLoading(false);
        }
    }, [base, course.id]);

    useEffect(() => {
        loadApprovals();
    }, [loadApprovals]);

    const saveSchedule = async (e) => {
        e.preventDefault();
        setSavingSchedule(true);
        try {
            await api('PATCH', `${base}/courses/${course.id}/review-schedule`, {
                review_due_at: dayToUnix(dueDay),
                review_interval_days: interval === NONE ? null : Number(interval),
            });
            toast.success(__('Review schedule saved.'));
            await loadApprovals();
            onCourseChanged?.();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingSchedule(false);
        }
    };

    const submitForApproval = async (e) => {
        e.preventDefault();
        setSubmittingRequest(true);
        try {
            await api('POST', `${base}/courses/${course.id}/approvals`, {
                note: requestNote.trim() || null,
            });
            setRequestNote('');
            toast.success(__('Approval request submitted.'));
            await loadApprovals();
            onCourseChanged?.();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmittingRequest(false);
        }
    };

    const decide = async (approvalId, decision) => {
        const note = (decisionNotes[approvalId] || '').trim();
        if (decision === 'rejected' && !note) {
            toast.error(__('A reason is required to reject an approval request.'));
            return;
        }
        setDecidingId(`${approvalId}:${decision}`);
        try {
            await api('POST', `${base}/courses/${course.id}/approvals/${approvalId}/decide`, {
                decision,
                note: note || null,
            });
            toast.success(decision === 'approved' ? __('Course approved.') : __('Approval request rejected.'));
            setDecisionNotes((prev) => ({ ...prev, [approvalId]: '' }));
            await loadApprovals();
            onCourseChanged?.();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDecidingId(null);
        }
    };

    if (loading && !approvalData) {
        return <Loading rows={4} />;
    }
    if (error) {
        return <LoadError error={error} retry={loadApprovals} />;
    }

    const currentGov = approvalData?.governance || gov;
    const approvals = approvalData?.approvals || [];
    const entitled = Boolean(approvalData?.entitled);
    const hasPending = approvals.some((a) => a.status === 'pending');

    return (
        <div className="grid max-w-3xl min-w-0 gap-6" data-testid="course-governance-panel">
            <Card className="grid min-w-0 gap-4 p-5">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <CalendarClock className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Scheduled review')}</h2>
                    </div>
                    {currentGov.review_due_at && (
                        <Badge variant={currentGov.review_overdue ? 'destructive' : 'success'} data-testid="review-due-badge">
                            {currentGov.review_overdue
                                ? __('Review overdue (:date)', { date: dateOf(currentGov.review_due_at) })
                                : __('Next review: :date', { date: dateOf(currentGov.review_due_at) })}
                        </Badge>
                    )}
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Set a compliance review date and optional recurrence so outdated procedures are flagged before an audit.')}
                </p>
                <form onSubmit={saveSchedule} className="grid gap-4 sm:grid-cols-2">
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="review-due-date">{__('Next review date')}</Label>
                        <DatePicker
                            id="review-due-date"
                            value={dueDay}
                            onChange={setDueDay}
                            placeholder={__('Choose a date')}
                        />
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="review-interval">{__('Review cadence')}</Label>
                        <Select
                            id="review-interval"
                            value={interval}
                            onValueChange={setIntervalValue}
                            options={[
                                { value: NONE, label: __('No automatic cadence') },
                                { value: '90', label: __('Every 90 days (quarterly)') },
                                { value: '180', label: __('Every 180 days (semi-annual)') },
                                { value: '365', label: __('Every 365 days (annual)') },
                            ]}
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <Button type="submit" busy={savingSchedule} data-testid="save-review-schedule">
                            {__('Save review schedule')}
                        </Button>
                    </div>
                </form>
            </Card>

            <Card className="grid min-w-0 gap-4 p-5">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <FileCheck2 className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Formal approval workflow')}</h2>
                    </div>
                    <Badge variant={statusBadgeVariant[currentGov.approval_status] || 'neutral'} data-testid="approval-status-badge">
                        {statusLabel(currentGov.approval_status)}
                    </Badge>
                </div>

                {currentGov.approved_at && (
                    <p className="text-xs text-[var(--ds-text-secondary)]">
                        {__('Last approved on :date by :name.', {
                            date: dateTimeOf(currentGov.approved_at),
                            name: currentGov.approved_by_name || __('Administrator'),
                        })}
                    </p>
                )}

                {!entitled ? (
                    <Alert variant="warning" className="min-w-0" data-testid="approval-upgrade-notice">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('Formal approval workflows with immutable sign-off logs are included in the Enterprise plan.')}
                        </p>
                    </Alert>
                ) : (
                    <>
                        {!hasPending && (
                            <form onSubmit={submitForApproval} className="grid gap-3 rounded-lg border border-[var(--ds-border)] p-4">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="approval-request-note">{__('Note for the approver (optional)')}</Label>
                                    <Textarea
                                        id="approval-request-note"
                                        rows={2}
                                        value={requestNote}
                                        onChange={(e) => setRequestNote(e.target.value)}
                                        placeholder={__('Summary of changes or compliance scope to verify…')}
                                        maxLength={2000}
                                    />
                                </div>
                                <div>
                                    <Button type="submit" size="sm" busy={submittingRequest} data-testid="submit-approval-btn">
                                        <Send className="size-3.5" aria-hidden />
                                        {__('Submit for approval')}
                                    </Button>
                                </div>
                            </form>
                        )}

                        <div className="grid min-w-0 gap-3">
                            <h3 className="text-xs font-semibold uppercase tracking-wider text-[var(--ds-text-muted)]">
                                {__('Immutable approval log')}
                            </h3>
                            {approvals.length === 0 ? (
                                <p className="text-sm text-[var(--ds-text-muted)]">{__('No approval request has been submitted yet.')}</p>
                            ) : (
                                <ul className="grid min-w-0 gap-3" data-testid="approval-history-list">
                                    {approvals.map((item) => (
                                        <li key={item.id} className="grid min-w-0 gap-2.5 rounded-lg border border-[var(--ds-border)] p-3.5">
                                            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                                                <div className="flex min-w-0 flex-wrap items-center gap-2">
                                                    <Badge variant={statusBadgeVariant[item.status] || 'neutral'}>
                                                        {statusLabel(item.status)}
                                                    </Badge>
                                                    <span className="font-mono text-xs text-[var(--ds-text-muted)]">{`v${item.version_number}`}</span>
                                                </div>
                                                <span className="text-xs text-[var(--ds-text-muted)]">
                                                    {dateTimeOf(item.requested_at)}
                                                </span>
                                            </div>
                                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                                {__('Requested by :name', { name: item.requested_by_name || __('Creator') })}
                                                {item.request_note ? ` — « ${item.request_note} »` : ''}
                                            </p>
                                            {item.decided_at && (
                                                <div className="rounded-md bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                                                    <p className="font-medium text-[var(--ds-text-primary)]">
                                                        {item.status === 'approved'
                                                            ? __('Approved by :name on :date', { name: item.decided_by_name || __('Administrator'), date: dateTimeOf(item.decided_at) })
                                                            : __('Rejected by :name on :date', { name: item.decided_by_name || __('Administrator'), date: dateTimeOf(item.decided_at) })}
                                                    </p>
                                                    {item.decision_note && <p className="mt-1 break-words">{item.decision_note}</p>}
                                                </div>
                                            )}
                                            {item.status === 'pending' && allowApprove && (
                                                <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-2.5">
                                                    <Textarea
                                                        rows={2}
                                                        value={decisionNotes[item.id] || ''}
                                                        onChange={(e) => setDecisionNotes((prev) => ({ ...prev, [item.id]: e.target.value }))}
                                                        placeholder={__('Comment (required if rejecting)…')}
                                                        data-testid={`decision-note-${item.id}`}
                                                    />
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            busy={decidingId === `${item.id}:approved`}
                                                            disabled={Boolean(decidingId)}
                                                            onClick={() => decide(item.id, 'approved')}
                                                            data-testid="approve-course-btn"
                                                        >
                                                            <CheckCircle2 className="size-3.5" aria-hidden />
                                                            {__('Approve')}
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="destructive"
                                                            busy={decidingId === `${item.id}:rejected`}
                                                            disabled={Boolean(decidingId)}
                                                            onClick={() => decide(item.id, 'rejected')}
                                                            data-testid="reject-course-btn"
                                                        >
                                                            <XCircle className="size-3.5" aria-hidden />
                                                            {__('Reject')}
                                                        </Button>
                                                    </div>
                                                </div>
                                            )}
                                            {item.status === 'pending' && !allowApprove && (
                                                <p className="flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                                    <Clock className="size-3.5" aria-hidden />
                                                    {__('Waiting for a workspace administrator to review this request.')}
                                                </p>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </>
                )}
            </Card>
        </div>
    );
}
