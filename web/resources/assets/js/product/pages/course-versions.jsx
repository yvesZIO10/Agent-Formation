import { useEffect, useState } from 'react';
import { IconAlertTriangle as AlertTriangle, IconCircleCheck as CheckCircle2, IconClock as Clock, IconGitBranch as GitBranch, IconHistory as History, IconRefresh as RefreshCw } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { Loading } from '../common';
import { api, dateOf, humanError } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogTrigger } from '../ui/dialog';
import { Label, NumberInput, Textarea } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Checkbox } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';

/**
 * Brief C16: Freshness & version badge for a course (available on ALL tiers including Standard).
 * Expects `freshness.updated_at` as a Unix timestamp in seconds.
 */
export function FreshnessBadge({ freshness }) {
    if (!freshness) {
        return null;
    }
    const status = freshness.status || 'fresh';
    const variant = status === 'stale' ? 'destructive' : (status === 'aging' ? 'warning' : 'success');
    const statusLabel = status === 'stale'
        ? __('Outdated')
        : (status === 'aging' ? __('Review recommended') : __('Up to date'));
    const version = freshness.version_label || `v${freshness.version_number ?? 1}.${freshness.minor_number ?? 0}`;
    const tip = freshness.updated_at
        ? __('Last version published on :date', { date: dateOf(freshness.updated_at) })
        : statusLabel;

    return (
        <Tooltip label={tip}>
            <Badge variant={variant} data-testid="course-freshness-badge">
                {status === 'fresh'
                    ? <CheckCircle2 className="mr-1 size-3" aria-hidden />
                    : <Clock className="mr-1 size-3" aria-hidden />}
                {`${statusLabel} · ${version}`}
            </Badge>
        </Tooltip>
    );
}

/**
 * Lot 14, PR 14.1: Learner banner shown when a Major course update requires Delta Recertification.
 * Displays ONLY the changed lessons to review and allows direct jump to the first one.
 */
export function DeltaRecertificationBanner({ delta, lessons = [], onOpenLesson }) {
    if (!delta || delta.status !== 'pending') {
        return null;
    }
    const targetSet = new Set(Array.isArray(delta.lesson_ids) ? delta.lesson_ids : []);
    const changedLessons = lessons.filter((l) => targetSet.has(l.id));
    const firstLesson = changedLessons[0] || null;

    return (
        <Alert variant="warning" className="min-w-0" data-testid="delta-recertification-banner">
            <AlertTriangle className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
            <div className="grid min-w-0 flex-1 gap-2">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <p className="font-semibold text-[var(--ds-text-primary)]">
                        {__('Recertification required (v:from → v:to)', { from: delta.from_version, to: delta.to_version })}
                    </p>
                    {delta.due_at && (
                        <Badge variant="warning">
                            {__('Due :date', { date: dateOf(delta.due_at) })}
                        </Badge>
                    )}
                </div>
                <p className="text-xs text-[var(--ds-text-secondary)]">
                    {delta.changelog
                        ? delta.changelog
                        : __('A major update was published. Complete the updated lessons below to earn your new certificate — your previous certificate remains valid.')}
                </p>
                {changedLessons.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                        {changedLessons.map((lesson) => (
                            <Button
                                key={lesson.id}
                                type="button"
                                size="xs"
                                variant="outline"
                                onClick={() => onOpenLesson && onOpenLesson(lesson.id)}
                            >
                                <RefreshCw className="size-3" aria-hidden />
                                <span className="max-w-[14rem] truncate">{lesson.title}</span>
                            </Button>
                        ))}
                    </div>
                )}
                {firstLesson && onOpenLesson && (
                    <div className="pt-1">
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => onOpenLesson(firstLesson.id)}
                            data-testid="delta-start-btn"
                        >
                            {__('Review updated lessons')}
                        </Button>
                    </div>
                )}
            </div>
        </Alert>
    );
}

/**
 * Lot 14, PR 14.1: Creator dialog to publish a Minor or Major course update
 * and inspect the course's version & Delta Recertification history.
 */
export function PublishVersionDialog({ course, base, onPublished }) {
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [history, setHistory] = useState(null);
    const [kind, setKind] = useState('minor');
    const [changelog, setChangelog] = useState('');
    const [selectedLessons, setSelectedLessons] = useState([]);
    const [dueDays, setDueDays] = useState(14);
    const [submitting, setSubmitting] = useState(false);

    const allLessons = (course.sections || []).flatMap((s) => s.lessons || []);
    const endpoint = `${base}/courses/${course.id}/versions`;

    const fetchHistory = async () => {
        setLoading(true);
        try {
            const res = await api('GET', endpoint);
            setHistory(res.data || null);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        if (open) {
            fetchHistory();
        }
    }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

    const toggleLesson = (lessonId) => {
        setSelectedLessons((prev) => (
            prev.includes(lessonId) ? prev.filter((id) => id !== lessonId) : [...prev, lessonId]
        ));
    };

    const handlePublish = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        try {
            const res = await api('POST', endpoint, {
                kind,
                changelog,
                changed_lesson_ids: kind === 'major' ? selectedLessons : [],
                due_days: kind === 'major' ? Number(dueDays) || 14 : null,
            });
            const assigned = res.data?.delta_assigned_count ?? 0;
            toast.success(
                kind === 'major'
                    ? __('Major update published (:count learner(s) assigned).', { count: assigned })
                    : __('Minor update published.'),
            );
            setChangelog('');
            setSelectedLessons([]);
            await fetchHistory();
            if (onPublished) {
                onPublished();
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmitting(false);
        }
    };

    const deltaEnabled = history ? Boolean(history.delta_enabled) : true;
    const versions = Array.isArray(history?.versions) ? history.versions : [];

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm" data-testid="publish-version-trigger">
                    <GitBranch className="size-4" aria-hidden />
                    {__('Publish an update')}
                </Button>
            </DialogTrigger>
            <DialogContent
                flush
                title={__('Course versions & updates')}
                className="flex max-w-2xl flex-col"
                headerClassName="shrink-0 border-b border-[var(--ds-border-divider)] px-6 py-4 pr-12"
                closeClassName="right-4 top-4"
            >
                <div className="grid min-h-0 flex-1 gap-5 overflow-y-auto subtle-scroll px-6 py-4">
                    <form className="grid gap-4" onSubmit={handlePublish} data-testid="publish-version-form">
                        <div className="grid gap-1.5">
                            <Label htmlFor="version-kind">{__('Update type')}</Label>
                            <Select
                                id="version-kind"
                                value={kind}
                                onValueChange={setKind}
                                options={[
                                    { value: 'minor', label: __('Minor update (no recertification)') },
                                    { value: 'major', label: __('Major update (triggers Delta recertification)') },
                                ]}
                            />
                        </div>

                        {kind === 'major' && !deltaEnabled && (
                            <Alert variant="warning" data-testid="delta-upgrade-notice">
                                <AlertTriangle className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                    {__('Delta Recertification requires the Pro or Enterprise plan. You can still publish minor updates and display the freshness badge.')}
                                </p>
                            </Alert>
                        )}

                        <div className="grid gap-1.5">
                            <Label htmlFor="version-changelog">{__('Release notes')}</Label>
                            <Textarea
                                id="version-changelog"
                                rows={3}
                                maxLength={4000}
                                value={changelog}
                                onChange={(e) => setChangelog(e.target.value)}
                                placeholder={__('Describe what changed in this version…')}
                            />
                        </div>

                        {kind === 'major' && (
                            <>
                                <div className="grid gap-1.5">
                                    <Label>{__('Updated lessons to recertify')}</Label>
                                    <p className="text-xs text-[var(--ds-text-muted)]">
                                        {__('Leave all unchecked to include every lesson in this course.')}
                                    </p>
                                    <div className="grid max-h-44 gap-1.5 overflow-y-auto rounded-lg border border-[var(--ds-border-divider)] p-2.5">
                                        {allLessons.map((lesson) => {
                                            const checked = selectedLessons.includes(lesson.id);
                                            return (
                                                <label
                                                    key={lesson.id}
                                                    className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 text-sm hover:bg-[var(--ds-fill-ghost-hover)]"
                                                >
                                                    <Checkbox checked={checked} onChange={() => toggleLesson(lesson.id)} />
                                                    <span className="min-w-0 truncate text-[var(--ds-text-primary)]">{lesson.title}</span>
                                                </label>
                                            );
                                        })}
                                    </div>
                                </div>

                                <div className="grid gap-1.5">
                                    <Label htmlFor="version-due-days">{__('Recertification deadline (days)')}</Label>
                                    <NumberInput
                                        id="version-due-days"
                                        min={1}
                                        max={365}
                                        value={dueDays}
                                        onChange={(e) => setDueDays(e.target.value)}
                                    />
                                </div>
                            </>
                        )}

                        <div className="flex justify-end">
                            <Button
                                type="submit"
                                busy={submitting}
                                disabled={kind === 'major' && !deltaEnabled}
                                data-testid="publish-version-submit"
                            >
                                {kind === 'major' ? __('Publish major update') : __('Publish minor update')}
                            </Button>
                        </div>
                    </form>

                    <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                        <h3 className="flex items-center gap-1.5 text-sm font-semibold text-[var(--ds-text-primary)]">
                            <History className="size-4 text-[var(--ds-text-muted)]" aria-hidden />
                            {__('Version history')}
                        </h3>
                        {loading && !history ? (
                            <Loading rows={2} />
                        ) : versions.length === 0 ? (
                            <p className="text-xs text-[var(--ds-text-muted)]">{__('No version published yet.')}</p>
                        ) : (
                            <div className="grid gap-2">
                                {versions.map((v) => (
                                    <Card key={v.id} className="grid gap-1 p-3 text-xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex items-center gap-1.5">
                                                <Badge variant={v.kind === 'major' ? 'warning' : 'outline'}>{v.label}</Badge>
                                                <span className="font-medium text-[var(--ds-text-primary)]">
                                                    {v.kind === 'major'
                                                        ? __('Major update')
                                                        : (v.kind === 'minor' ? __('Minor update') : __('Initial publication'))}
                                                </span>
                                            </div>
                                            <span className="text-[var(--ds-text-muted)]">{dateOf(v.published_at)}</span>
                                        </div>
                                        {v.changelog && <p className="text-[var(--ds-text-secondary)]">{v.changelog}</p>}
                                        {v.delta_assigned > 0 && (
                                            <p className="text-[var(--ds-text-muted)]">
                                                {__('Delta recertification: :done / :total completed', { done: v.delta_completed, total: v.delta_assigned })}
                                            </p>
                                        )}
                                    </Card>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
