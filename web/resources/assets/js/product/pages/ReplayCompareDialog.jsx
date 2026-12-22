import { Suspense, lazy, useEffect, useState } from 'react';
import { IconAlertTriangle as AlertTriangle, IconArrowRight as ArrowRight, IconCircleCheck as CheckCircle2, IconPlayerPlay as Play, IconRotate as RotateCcw, IconCircleX as XCircle } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Alert, Badge } from '../ui/misc';
import { Switch } from '../ui/switch';

const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));

const diffStatusLabels = () => ({
    unchanged: __('Unchanged'),
    visual_change: __('Screen changed'),
    broken: __('Step broken'),
    manual: __('Selected'),
});

const fmtSec = (ms) => {
    const s = Math.round((ms || 0) / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

/**
 * Side-by-side Before / After validation dialog for Lot 8 chapter updates:
 * lets the creator inspect impacted published courses, chapter-by-chapter diffs,
 * preview both HLS videos jumped to any modified chapter, and explicitly click
 * Validate (atomic swap), Reject, or Rollback.
 */
export function ReplayCompareDialog({ open, onOpenChange, replayId, workspace, base, onDone }) {
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(null);
    const [notifyLearners, setNotifyLearners] = useState(false);
    const [previewStep, setPreviewStep] = useState(null);

    useEffect(() => {
        if (!open || !replayId) {
            return undefined;
        }
        let alive = true;
        setLoading(true);
        setError(null);
        api('GET', `${base}/replays/${replayId}/compare`)
            .then((res) => {
                if (!alive) return;
                setData(res.data);
                const firstChanged = res.data?.chapter_comparisons?.find((c) => c.changed);
                setPreviewStep(firstChanged ? firstChanged.step : null);
            })
            .catch((e) => {
                if (alive) setError(e);
            })
            .finally(() => {
                if (alive) setLoading(false);
            });
        return () => {
            alive = false;
        };
    }, [open, replayId, base]);

    const act = async (kind) => {
        setBusy(kind);
        try {
            if (kind === 'validate') {
                const res = await api('POST', `${base}/replays/${replayId}/validate`, { notify_learners: notifyLearners });
                const n = res.data?.updated_courses?.length ?? 0;
                toast.success(n > 0 ? __('Update validated and applied to published courses.') : __('Update validated.'));
            } else if (kind === 'reject') {
                await api('POST', `${base}/replays/${replayId}/reject`, {});
                toast.success(__('Candidate version rejected. Published courses were not modified.'));
            } else if (kind === 'rollback') {
                await api('POST', `${base}/replays/${replayId}/rollback`, {});
                toast.success(__('Previous version restored across courses.'));
            }
            await onDone?.();
            onOpenChange(false);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(null);
        }
    };

    const replay = data?.replay;
    const activeComparison = data?.chapter_comparisons?.find((c) => c.step === previewStep)
        ?? data?.chapter_comparisons?.find((c) => c.changed)
        ?? data?.chapter_comparisons?.[0];
    const statusMap = diffStatusLabels();
    const publishedCourses = (data?.impacted_courses ?? []).filter((c) => c.status === 'published');
    const canValidate = replay?.status === 'ready_for_validation' && data?.candidate_video?.status === 'ready';
    const canReject = replay && ['ready_for_validation', 'diff_ready'].includes(replay.status);
    const canRollback = replay?.status === 'validated';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-w-4xl"
                title={replay ? __('Compare update: :title', { title: replay.title }) : __('Compare update')}
                description={__('Only modified chapters were re-recorded. Published courses keep the current video until you validate.')}
            >
                {loading && !data && <Loading />}
                {error && <LoadError error={error} />}
                {data && replay && (
                    <div className="grid min-w-0 gap-5 pb-2">
                        <div className="flex flex-wrap items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                            {replay.software && <Badge variant="outline">{replay.software.name}</Badge>}
                            <span>
                                {replay.base_version ? `v${replay.base_version}` : __('Previous version')}
                                {' '}
                                <ArrowRight className="inline size-3" aria-hidden />
                                {' '}
                                {replay.target_version ? `v${replay.target_version}` : __('New version')}
                            </span>
                            <Badge variant="outline">
                                {__(':changed of :total chapters modified', {
                                    changed: replay.changed_steps.length,
                                    total: replay.total_steps || data.chapter_comparisons.length,
                                })}
                            </Badge>
                        </div>

                        {publishedCourses.length > 0 && canValidate && (
                            <Alert variant="warning" className="flex items-start gap-2.5 text-sm">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0 text-[var(--ds-yellow)]" stroke={1.5} aria-hidden />
                                <div className="min-w-0">
                                    <p className="font-medium text-[var(--ds-text-primary)]">
                                        {__(':count published course(s) will switch to this version upon validation:', { count: publishedCourses.length })}
                                    </p>
                                    <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                        {publishedCourses.map((c) => c.title).join(' · ')}
                                    </p>
                                </div>
                            </Alert>
                        )}

                        {data.candidate_video?.status === 'ready' && (
                            <section className="grid gap-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Side-by-side video preview')}</h3>
                                    <div className="flex flex-wrap gap-1.5">
                                        {data.chapter_comparisons.filter((c) => c.changed).map((c) => (
                                            <button
                                                key={c.step}
                                                type="button"
                                                onClick={() => setPreviewStep(c.step)}
                                                className={cn(
                                                    'inline-flex hit h-7 items-center gap-1 rounded-full px-2.5 text-xs font-medium transition-colors',
                                                    activeComparison?.step === c.step
                                                        ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]'
                                                        : 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-nav-active)]',
                                                )}
                                            >
                                                <Play className="size-3" aria-hidden />
                                                {__('Chapter :n', { n: c.step })}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div className="min-w-0 rounded-lg border border-[var(--ds-border)] p-2.5">
                                        <p className="mb-2 flex items-center justify-between text-xs font-medium text-[var(--ds-text-secondary)]">
                                            <span>{__('Before (currently published)')}</span>
                                            <span>{fmtSec(data.base_video.duration_ms)}</span>
                                        </p>
                                        <Suspense fallback={<Loading />}>
                                            <Player
                                                key={`before-${data.base_video.id}-${activeComparison?.before_start_ms ?? 0}`}
                                                workspace={workspace}
                                                mediaId={data.base_video.id}
                                                startAt={Math.floor((activeComparison?.before_start_ms ?? 0) / 1000)}
                                            />
                                        </Suspense>
                                    </div>
                                    <div className="min-w-0 rounded-lg border border-[var(--ds-brand)]/40 p-2.5">
                                        <p className="mb-2 flex items-center justify-between text-xs font-medium text-[var(--ds-brand)]">
                                            <span>{__('After (new version)')}</span>
                                            <span>{fmtSec(data.candidate_video.duration_ms)}</span>
                                        </p>
                                        <Suspense fallback={<Loading />}>
                                            <Player
                                                key={`after-${data.candidate_video.id}-${activeComparison?.after_start_ms ?? 0}`}
                                                workspace={workspace}
                                                mediaId={data.candidate_video.id}
                                                startAt={Math.floor((activeComparison?.after_start_ms ?? 0) / 1000)}
                                            />
                                        </Suspense>
                                    </div>
                                </div>
                            </section>
                        )}

                        <section className="grid gap-2.5">
                            <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Chapter-by-chapter comparison')}</h3>
                            <ul className="grid gap-2.5">
                                {data.chapter_comparisons.map((c) => (
                                    <li
                                        key={c.step}
                                        className={cn(
                                            'grid gap-2.5 rounded-[var(--ds-radius-card)] border p-3',
                                            c.changed
                                                ? 'border-[color-mix(in_srgb,var(--ds-yellow)_35%,transparent)] bg-[var(--ds-yellow-bg)]'
                                                : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)]',
                                        )}
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span className="text-sm font-medium text-[var(--ds-text-primary)]">{c.title}</span>
                                            <div className="flex items-center gap-2">
                                                {typeof c.change_score === 'number' && (
                                                    <span className="text-xs text-[var(--ds-text-secondary)]">{Math.round(c.change_score * 100)}%</span>
                                                )}
                                                <Badge variant={c.changed ? 'default' : 'outline'}>
                                                    {statusMap[c.status] ?? c.status}
                                                </Badge>
                                            </div>
                                        </div>
                                        {c.reason && <p className="text-xs text-[var(--ds-text-secondary)]">{c.reason}</p>}
                                        {c.changed && (c.before_image_url || c.after_image_url) && (
                                            <div className="grid gap-2 sm:grid-cols-2">
                                                <figure className="grid gap-1">
                                                    <figcaption className="text-[12px] text-[var(--ds-text-muted)]">{__('Before')}</figcaption>
                                                    {c.before_image_url
                                                        ? <img src={c.before_image_url} alt="" className="aspect-video w-full rounded border border-[var(--ds-border)] object-cover" />
                                                        : <div className="flex aspect-video items-center justify-center rounded border border-dashed border-[var(--ds-border)] text-xs text-[var(--ds-text-muted)]">—</div>}
                                                </figure>
                                                <figure className="grid gap-1">
                                                    <figcaption className="text-[12px] text-[var(--ds-brand)]">{__('After')}</figcaption>
                                                    {c.after_image_url
                                                        ? <img src={c.after_image_url} alt="" className="aspect-video w-full rounded border border-[var(--ds-brand)]/40 object-cover" />
                                                        : <div className="flex aspect-video items-center justify-center rounded border border-dashed border-[var(--ds-border)] text-xs text-[var(--ds-text-muted)]">—</div>}
                                                </figure>
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>

                        <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ds-border)] pt-4">
                            {canValidate && publishedCourses.length > 0 ? (
                                <label className="flex cursor-pointer items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                    <Switch checked={notifyLearners} onCheckedChange={setNotifyLearners} aria-label={__('Notify enrolled learners')} />
                                    <span>{__('Notify enrolled learners')}</span>
                                </label>
                            ) : <span />}
                            <div className="flex flex-wrap items-center gap-2">
                                {canRollback && (
                                    <Button variant="outline" busy={busy === 'rollback'} onClick={() => act('rollback')}>
                                        <RotateCcw className="size-4" aria-hidden />
                                        {__('Restore previous version')}
                                    </Button>
                                )}
                                {canReject && (
                                    <Button variant="outline" busy={busy === 'reject'} onClick={() => act('reject')}>
                                        <XCircle className="size-4" aria-hidden />
                                        {__('Reject this version')}
                                    </Button>
                                )}
                                {canValidate && (
                                    <Button busy={busy === 'validate'} onClick={() => act('validate')}>
                                        <CheckCircle2 className="size-4" aria-hidden />
                                        {__('Validate and update courses')}
                                    </Button>
                                )}
                            </div>
                        </footer>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
