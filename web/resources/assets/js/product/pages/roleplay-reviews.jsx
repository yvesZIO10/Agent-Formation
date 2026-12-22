import { useMemo, useState } from 'react';
import { IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconChevronUp as ChevronUp, IconClock as Clock, IconMicrophone as Mic, IconShieldCheck as ShieldCheck, IconUserCheck as UserCheck } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Label, NumberInput, Textarea } from '../ui/input';
import { Badge } from '../ui/misc';
import { Switch } from '../ui/switch';

function formatClock(seconds) {
    const safe = Math.max(0, Math.floor(Number(seconds) || 0));
    const m = Math.floor(safe / 60);
    const s = safe % 60;
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

function criterionStatusMeta(status) {
    switch (status) {
        case 'met':
            return { label: __('Met'), variant: 'success' };
        case 'partial':
            return { label: __('Partially met'), variant: 'warning' };
        default:
            return { label: __('Missed'), variant: 'destructive' };
    }
}

function ReviewForm({ attempt, base, onReviewed }) {
    const [score, setScore] = useState(
        attempt.score_percent !== null && attempt.score_percent !== undefined ? Number(attempt.score_percent) : 80,
    );
    const [passed, setPassed] = useState(Boolean(attempt.passed));
    const [note, setNote] = useState(attempt.reviewer_note ?? '');
    const [saving, setSaving] = useState(false);

    const submit = async (event) => {
        event.preventDefault();
        setSaving(true);
        try {
            const cleanScore = Math.max(0, Math.min(100, Number.parseInt(String(score), 10) || 0));
            await api('POST', `${base}/roleplay-attempts/${attempt.id}/review`, {
                score_percent: cleanScore,
                passed: Boolean(passed),
                note: note.trim() || null,
            });
            toast.success(__('Trainer review saved.'));
            onReviewed();
        } catch (err) {
            toast.error(err?.message || humanError(err));
        } finally {
            setSaving(false);
        }
    };

    return (
        <form onSubmit={submit} className="grid min-w-0 gap-3 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-3.5" data-testid={`roleplay-review-form-${attempt.id}`}>
            <p className="flex items-center gap-1.5 text-xs font-semibold text-[var(--ds-text-primary)]">
                <UserCheck className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                {__('Manual trainer review')}
            </p>
            <div className="grid min-w-0 grid-cols-1 items-start gap-3 sm:grid-cols-2">
                <div className="grid min-w-0 gap-1.5">
                    <Label htmlFor={`rp-score-${attempt.id}`}>{__('Final score (%)')}</Label>
                    <NumberInput
                        id={`rp-score-${attempt.id}`}
                        min={0}
                        max={100}
                        value={score}
                        onChange={(e) => setScore(e.target.value)}
                        data-testid="roleplay-review-score"
                    />
                </div>
                <div className="flex min-w-0 items-center justify-between gap-3 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2 sm:mt-6">
                    <span className="text-xs font-medium text-[var(--ds-text-primary)]">{__('Validate this attempt')}</span>
                    <Switch
                        checked={passed}
                        onCheckedChange={setPassed}
                        aria-label={__('Validate this attempt')}
                        data-testid="roleplay-review-passed"
                    />
                </div>
            </div>
            <div className="grid min-w-0 gap-1.5">
                <Label htmlFor={`rp-note-${attempt.id}`}>{__('Trainer feedback (visible to learner)')}</Label>
                <Textarea
                    id={`rp-note-${attempt.id}`}
                    rows={2}
                    maxLength={4000}
                    value={note}
                    onChange={(e) => setNote(e.target.value)}
                    placeholder={__('Add your observation, strengths, or compliance sign-off note…')}
                    data-testid="roleplay-review-note"
                />
            </div>
            <div className="flex justify-end">
                <Button type="submit" size="sm" busy={saving} data-testid="roleplay-review-submit">
                    <CheckCircle2 className="size-3.5" />
                    {__('Save review')}
                </Button>
            </div>
        </form>
    );
}

/**
 * Lot 17, PR 17.3: Trainer review queue for AI Oral Roleplay attempts (FollowHub tab `/app/roleplay-reviews`).
 */
export function RoleplayReviewsPanel({ base }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `${base}/roleplay-attempts`).then((res) => res?.data ?? []),
        `${base}:roleplay-attempts`,
    );
    const [filter, setFilter] = useState('all'); // all | pending | reviewed
    const [openId, setOpenId] = useState(null);

    const rows = Array.isArray(data) ? data : [];
    const pendingCount = useMemo(
        () => rows.filter((r) => r.status === 'evaluated' || r.status === 'completed' || r.awaiting_signoff).length,
        [rows],
    );
    const reviewedCount = useMemo(() => rows.filter((r) => r.status === 'reviewed').length, [rows]);

    const visible = useMemo(() => {
        if (filter === 'pending') {
            return rows.filter((r) => r.status === 'evaluated' || r.status === 'completed' || r.awaiting_signoff);
        }
        if (filter === 'reviewed') {
            return rows.filter((r) => r.status === 'reviewed');
        }
        return rows;
    }, [filter, rows]);

    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    return (
        <div className="grid min-w-0 gap-5" data-testid="roleplay-reviews-panel">
            <div className="grid min-w-0 gap-1">
                <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                    <Mic className="size-4 text-[var(--ds-brand)]" aria-hidden />
                    {__('Oral roleplay reviews')}
                </h2>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Review timestamped transcripts, verify weighted rubric criteria, and validate certifying compliance attempts.')}
                </p>
            </div>

            {/* Summary KPIs */}
            <div className="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-3">
                <div className="grid min-w-0 gap-1 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4">
                    <span className="text-xs text-[var(--ds-text-muted)]">{__('Total attempts')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{rows.length}</span>
                </div>
                <div className="grid min-w-0 gap-1 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4">
                    <span className="text-xs text-[var(--ds-text-muted)]">{__('To review')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{pendingCount}</span>
                </div>
                <div className="grid min-w-0 gap-1 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4">
                    <span className="text-xs text-[var(--ds-text-muted)]">{__('Reviewed')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{reviewedCount}</span>
                </div>
            </div>

            {/* Filter controls */}
            <div className="flex flex-wrap items-center gap-1" role="tablist" aria-label={__('Oral roleplay reviews')}>
                {[
                    { key: 'all', label: __('All attempts'), count: rows.length },
                    { key: 'pending', label: __('To review'), count: pendingCount },
                    { key: 'reviewed', label: __('Reviewed'), count: reviewedCount },
                ].map((tab) => {
                    const active = filter === tab.key;
                    return (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            onClick={() => setFilter(tab.key)}
                            className={cn(
                                'inline-flex hit h-7 items-center gap-1.5 whitespace-nowrap rounded-[var(--ds-radius-base)] px-2.5 text-[13.5px] transition-colors duration-[var(--ds-dur-hover)]',
                                active
                                    ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-[var(--ds-text-primary)]'
                                    : 'font-normal text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <span>{tab.label}</span>
                            <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{tab.count}</span>
                        </button>
                    );
                })}
            </div>

            {visible.length === 0 ? (
                <div className="grid min-w-0 gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-6 text-center text-sm">
                    <p className="font-medium text-[var(--ds-text-primary)]">{__('No oral roleplay attempts to review yet.')}</p>
                    <p className="text-xs text-[var(--ds-text-secondary)]">
                        {__('Completed learner sessions will appear here with their timestamped transcripts and rubric scores.')}
                    </p>
                </div>
            ) : (
                <ul className="grid min-w-0 gap-3">
                    {visible.map((att) => {
                        const isOpen = openId === att.id;
                        const criteria = Array.isArray(att.evaluation?.criteria) ? att.evaluation.criteria : [];
                        const turns = Array.isArray(att.transcript) ? att.transcript : [];
                        return (
                            <li key={att.id} className="grid min-w-0 gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4 text-sm" data-testid={`roleplay-review-row-${att.id}`}>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="grid min-w-0 flex-1 gap-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-semibold text-[var(--ds-text-primary)]">{att.learner_name}</span>
                                            <span className="text-xs text-[var(--ds-text-muted)]">{att.learner_email}</span>
                                        </div>
                                        <p className="min-w-0 break-words text-xs text-[var(--ds-text-secondary)]">
                                            {att.course_title} · {att.lesson_title}{att.persona_name ? ` (${att.persona_name})` : ''}
                                        </p>
                                        <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                                            {att.mode === 'certifying'
                                                ? <Badge variant="warning">{__('Certifying')}</Badge>
                                                : <Badge variant="outline">{__('Formative')}</Badge>}
                                            {att.custom_compliance && (
                                                <Badge variant="success">
                                                    <ShieldCheck className="mr-1 size-3" aria-hidden />
                                                    {__('Custom compliance rubric')}
                                                </Badge>
                                            )}
                                            {att.score_percent !== null && att.score_percent !== undefined && (
                                                <Badge variant={att.passed ? 'success' : 'warning'}>{att.score_percent}%</Badge>
                                            )}
                                            {att.status === 'reviewed' && (
                                                att.passed === false
                                                    ? <Badge variant="destructive">{__('Not validated by trainer')}</Badge>
                                                    : <Badge variant="success">{__('Validated by trainer')}</Badge>
                                            )}
                                            {att.awaiting_signoff && <Badge variant="warning">{__('Awaiting trainer validation')}</Badge>}
                                            <span className="inline-flex items-center gap-1 text-xs tabular-nums text-[var(--ds-text-muted)]">
                                                <Clock className="size-3" aria-hidden />
                                                {formatClock(att.duration_seconds)}
                                            </span>
                                            {att.started_at ? (
                                                <span className="text-xs text-[var(--ds-text-muted)]">{dateTimeOf(att.started_at)}</span>
                                            ) : null}
                                        </div>
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setOpenId(isOpen ? null : att.id)}
                                        data-testid={`roleplay-review-toggle-${att.id}`}
                                    >
                                        {isOpen ? <ChevronUp className="size-3.5" /> : <ChevronDown className="size-3.5" />}
                                        {isOpen ? __('Close') : __('Review')}
                                    </Button>
                                </div>

                                {isOpen && (
                                    <div className="grid min-w-0 gap-4 border-t border-[var(--ds-border-divider)] pt-3">
                                        {criteria.length > 0 && (
                                            <div className="grid min-w-0 gap-2">
                                                <p className="text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">
                                                    {__('Evaluated rubric')}
                                                </p>
                                                <ul className="grid min-w-0 gap-2 text-xs">
                                                    {criteria.map((c) => {
                                                        const cMeta = criterionStatusMeta(c.status);
                                                        return (
                                                            <li key={c.id} className="grid min-w-0 gap-1 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-2.5">
                                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                                    <span className="font-medium text-[var(--ds-text-primary)]">
                                                                        {c.label}
                                                                        {c.mandatory ? ` (${__('Mandatory')})` : ''}
                                                                    </span>
                                                                    <div className="flex items-center gap-1.5 shrink-0">
                                                                        <span className="tabular-nums text-[var(--ds-text-secondary)]">{c.earned_weight} / {c.weight} pts</span>
                                                                        <Badge variant={cMeta.variant}>{cMeta.label}</Badge>
                                                                    </div>
                                                                </div>
                                                                {c.citation?.quote && (
                                                                    <p className="min-w-0 break-words text-[var(--ds-text-secondary)]">
                                                                        <span className="tabular-nums text-[var(--ds-text-muted)]">{formatClock(c.citation.t_sec)}</span>
                                                                        {' — « '}
                                                                        {c.citation.quote}
                                                                        {' »'}
                                                                    </p>
                                                                )}
                                                            </li>
                                                        );
                                                    })}
                                                </ul>
                                            </div>
                                        )}

                                        {turns.length > 0 && (
                                            <div className="grid min-w-0 gap-2">
                                                <p className="text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">
                                                    {__('Timestamped transcript')}
                                                </p>
                                                <ul className="grid min-w-0 gap-1.5 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3 text-xs max-h-60 overflow-y-auto subtle-scroll">
                                                    {turns.map((turn, idx) => (
                                                        <li key={idx} className="min-w-0">
                                                            <span className="font-medium text-[var(--ds-text-secondary)]">
                                                                {turn.role === 'persona' ? (att.persona_name || 'Persona') : att.learner_name}
                                                            </span>{' '}
                                                            <span className="tabular-nums text-[var(--ds-text-muted)]">({formatClock(turn.t_sec)})</span>
                                                            <span className="text-[var(--ds-text-primary)]"> : {turn.text}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </div>
                                        )}

                                        <ReviewForm attempt={att} base={base} onReviewed={reload} />
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
