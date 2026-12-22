import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { IconArrowDown as ArrowDown, IconArrowLeft as ArrowLeft, IconArrowUp as ArrowUp, IconCircleCheck as CheckCircle2, IconSchool as GraduationCap, IconLock as Lock, IconPencil as Pencil, IconPlayerPlay as Play, IconPlus as Plus, IconRoute as PathIcon, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader, useListTools, NextStep } from '../common';
import { TintBadge } from '../components/ui';
import { MenuDivider, MenuPanel, MenuRowItem } from '../components/ui/Overlays';
import { api, canSeeTeams, cn, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Label, Textarea } from '../ui/input';
import { Badge, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { contents, courseStatusLabels, courseStatusVariant } from './courses';
import { duration } from './library';

const pathStatusLabels = () => ({ draft: __('Draft'), published: __('Published path'), archived: __('Archived path') });

/** « 3 formations · 12:34 ». */
const pathContents = (path) => {
    const courses = path.courses_count === 1 ? __('1 course') : __(':count courses', { count: path.courses_count });
    return path.duration_ms ? `${courses} · ${duration(path.duration_ms)}` : courses;
};

function CreatePath({ base, trigger = null }) {
    const [open, setOpen] = useState(false);
    const navigate = useNavigate();
    const submission = useSubmit(async ({ title }) => {
        const { data } = await api('POST', `${base}/paths`, { title });
        navigate(`/app/paths/${data.id}`);
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            {trigger ? trigger(() => setOpen(true)) : <Button onClick={() => setOpen(true)}><Plus />{__('New path')}</Button>}
            <DialogContent title={__('New path')} description={__('Give it a title. You then choose its courses, in their order.')}>
                <form className="grid gap-4" onSubmit={submission.submit}>
                    <FormError submission={submission} fields={['title']} />
                    <Field label={__('Path title')} name="title" required maxLength={120} autoFocus placeholder={__('Getting started with Word')} error={submission.error} />
                    <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Create the path')}</Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** The paths of the company, for who builds the courses. */
export function Paths() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [shown, setShown] = useState('all');
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const list = useListTools({ placeholder: 'Rechercher un parcours', testId: 'paths-tools' });
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/paths`) : null), `${workspace.id}:${allowed ? '1' : '0'}`);

    const handleDeletePath = async () => {
        if (!deleteTarget || deleting) return;
        setDeleting(true);
        try {
            await api('DELETE', `${base}/paths/${deleteTarget.id}`);
            toast.success(__('Path deleted.'));
            setDeleteTarget(null);
            reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDeleting(false);
        }
    };

    if (!allowed) {
        return <><PageHeader title={__('Paths')} /><Forbidden /></>;
    }
    const allPaths = data?.data ?? [];
    const labels = pathStatusLabels();
    const tabs = [
        { key: 'all', label: __('All'), count: allPaths.length },
        { key: 'draft', label: __('Drafts'), count: allPaths.filter((p) => p.status === 'draft').length },
        { key: 'published', label: 'Publiés', count: allPaths.filter((p) => p.status === 'published').length },
        { key: 'archived', label: 'Archivés', count: allPaths.filter((p) => p.status === 'archived').length },
    ];
    const paths = list.apply(allPaths.filter((p) => shown === 'all' || p.status === shown));

    return (
        <div className="grid w-full min-w-0 grid-cols-1 gap-6 pb-10">
            <div className="grid min-w-0 grid-cols-1 gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                >
                    {__('Paths')}
                </h1>
                <ArtifactSubToolbar
                    tabs={tabs}
                    value={shown}
                    onChange={setShown}
                    ariaLabel={__('Paths')}
                    right={<CreatePath base={base} />}
                />
                {list.tools(allPaths.length)}
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && allPaths.length === 0 && (
                <EmptyState
                    icon={PathIcon}
                    title={__('No path yet')}
                    action={(
                        <div className="flex flex-wrap justify-center gap-2">
                            <NextStep draft="Prépare un parcours avec nos formations publiées, pour : ">Créer un parcours avec l’agent</NextStep>
                            <CreatePath base={base} trigger={(open) => <Button variant="outline" onClick={open}>{__('Set up manually')}</Button>} />
                        </div>
                    )}
                >
                    {__('A path puts published courses in an order: the first steps of a newcomer, a whole software.')}
                </EmptyState>
            )}
            {allPaths.length > 0 && (
                paths.length === 0 ? (
                    <div className="rounded-[var(--ds-radius-card)] border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">
                        {list.searching ? 'Aucun résultat pour cette recherche.' : __('No path yet')}
                    </div>
                ) : (
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="paths">
                        {paths.map((path) => {
                            const statusDot = path.status === 'published' ? 'success' : path.status === 'archived' ? 'muted' : 'warning';
                            const countLabel = path.courses_count === 1 ? __('1 course') : __(':count courses', { count: path.courses_count });
                            const pill = [countLabel, path.duration_ms > 0 ? duration(path.duration_ms) : null].filter(Boolean).join(' · ');

                            return (
                                <li key={path.id} className="min-w-0">
                                    <ArtifactCard
                                        variant="path"
                                        stacked
                                        to={`/app/paths/${path.id}`}
                                        title={path.title}
                                        posterUrl={path.poster_url}
                                        fallbackIcon={PathIcon}
                                        fallbackSubtitle={path.description}
                                        bottomRightPill={pill}
                                        statusDot={statusDot}
                                        metaParts={[
                                            labels[path.status],
                                            path.ordered ? __('In order') : null,
                                        ]}
                                        muted={path.status === 'archived'}
                                        titleClamp={1}
                                        menuContent={(close) => (
                                            <MenuPanel minWidth={184}>
                                                <MenuRowItem
                                                    icon={Pencil}
                                                    label={__('Edit')}
                                                    onPress={() => {
                                                        close();
                                                        navigate(`/app/paths/${path.id}`);
                                                    }}
                                                />
                                                {path.status !== 'published' && (
                                                    <>
                                                        <MenuDivider />
                                                        <MenuRowItem
                                                            icon={Trash2}
                                                            label={__('Delete')}
                                                            danger
                                                            data-testid={`path-card-delete-${path.id}`}
                                                            onPress={() => {
                                                                close();
                                                                setDeleteTarget(path);
                                                            }}
                                                        />
                                                    </>
                                                )}
                                            </MenuPanel>
                                        )}
                                    />
                                </li>
                            );
                        })}
                    </ul>
                )
            )}
            <Dialog open={Boolean(deleteTarget)} onOpenChange={(v) => !v && setDeleteTarget(null)}>
                <DialogContent
                    title={__('Delete :name?', { name: deleteTarget?.title || '' })}
                    description={__('Its courses stay, and so does what your employees learnt on them.')}
                    className="max-w-md"
                >
                    <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" disabled={deleting} onClick={() => setDeleteTarget(null)}>
                            {__('Cancel')}
                        </Button>
                        <Button type="button" variant="destructive" busy={deleting} onClick={handleDeletePath} data-testid="path-delete-confirm">
                            {!deleting && <Trash2 />}
                            {__('Delete')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/** A path for who builds it: its sheet, its courses in their order, its state. */
export function PathBuilder() {
    const { id } = useParams();
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const path = `${base}/paths/${id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? Promise.all([api('GET', path), api('GET', `${base}/courses`)]) : null), `${workspace.id}:${id}:${allowed ? '1' : '0'}`);
    const [now, setNow] = useState(null);
    const [adding, setAdding] = useState('');

    const sheet = useSubmit(async ({ title, description }) => {
        const { data: saved } = await api('PATCH', path, { title, description, ordered: (now ?? data[0].data).ordered });
        setNow(saved);
        toast.success(__('Path saved.'));
    });

    if (!allowed) {
        return <Forbidden />;
    }
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    if (!data) {
        return null;
    }
    const current = now ?? data[0].data;
    const courses = current.courses;
    const offered = data[1].data.filter((c) => c.status !== 'archived' && !courses.some((one) => one.id === c.id));
    const courseLabels = courseStatusLabels();

    const act = async (doing, done) => {
        try {
            setNow(await doing());
            if (done) {
                toast.success(done);
            }
        } catch (failure) {
            toast.error(humanError(failure));
        }
    };
    const arrange = (ids) => act(async () => (await api('PUT', `${path}/courses`, { courses: ids })).data);
    const ids = courses.map((c) => c.id);
    const move = (rank, by) => {
        const list = [...ids];
        [list[rank], list[rank + by]] = [list[rank + by], list[rank]];
        arrange(list);
    };
    const state = (status, done) => act(async () => (await api('PATCH', path, { status })).data, done);

    return (
        <div className="grid gap-6">
            <header className="grid gap-3">
                <Link to="/app/paths" className={cn(badgeLink, 'justify-self-start')}><ArrowLeft className="size-3" />{__('Paths')}</Link>
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">{current.title}</h1>
                    <Badge variant={courseStatusVariant[current.status]}>{pathStatusLabels()[current.status]}</Badge>
                    {current.status === 'published' && current.version_number && (
                        <TintBadge tone="neutral">{__('Path version :n', { n: current.version_number })}</TintBadge>
                    )}
                </div>
                <p className="max-w-2xl text-sm text-[var(--ds-text-secondary)]" data-testid="path-version-policy">
                    {__('After enrollment, learners keep their original course list and order. Changes apply to new enrollments.')}
                </p>
            </header>

            <form className="grid max-w-2xl gap-4" onSubmit={sheet.submit} data-testid="path-sheet">
                <FormError submission={sheet} fields={['title']} />
                <Field label={__('Title')} name="title" defaultValue={current.title} required maxLength={120} error={sheet.error} />
                <div className="grid gap-1.5">
                    <Label htmlFor="path-description">{__('Description')}</Label>
                    <Textarea id="path-description" name="description" rows={3} maxLength={4000} defaultValue={current.description ?? ''} placeholder={__('Who it is for, and what they will be able to do.')} />
                </div>
                <label className="flex items-start gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-3.5 text-sm shadow-[var(--ds-shadow-card-flat)]">
                    <Switch checked={current.ordered} onCheckedChange={(ordered) => act(async () => (await api('PATCH', path, { ordered })).data)} className="mt-0.5" />
                    <span>
                        <span className="font-medium text-[var(--ds-text-primary)]">{__('Courses in order')}</span>
                        <span className="block text-xs text-[var(--ds-text-secondary)]">{__('A course opens once the one before is finished. Off, the order is a suggestion.')}</span>
                    </span>
                </label>
                <Button type="submit" variant="outline" busy={sheet.busy} className="justify-self-start">{__('Save')}</Button>
            </form>

            <section className="grid max-w-2xl gap-3" data-testid="path-courses">
                <h2 className="font-sans text-base font-semibold text-[var(--ds-text-primary)]">{__('Courses of the path')}</h2>
                {courses.length === 0 && <p className="text-sm text-[var(--ds-text-secondary)]">{__('No course yet. A path is published with one course at least.')}</p>}
                <ol className="grid gap-2">
                    {courses.map((course, rank) => (
                        <li key={course.id} className="flex items-center gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] px-3.5 py-2.5 shadow-[var(--ds-shadow-card-flat)]">
                            <span className="w-5 text-right text-sm tabular-nums text-[var(--ds-text-muted)]">{rank + 1}</span>
                            <span className="grid min-w-0 flex-1">
                                <span className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{course.title}</span>
                                <span className="flex flex-wrap items-center gap-1.5 text-xs text-[var(--ds-text-secondary)]">
                                    <Badge variant={courseStatusVariant[course.status]}>{courseLabels[course.status]}</Badge>{contents(course)}
                                </span>
                            </span>
                            <Button variant="ghost" size="icon-sm" aria-label={__('Move :name up', { name: course.title })} disabled={rank === 0} onClick={() => move(rank, -1)}><ArrowUp stroke={1.5} /></Button>
                            <Button variant="ghost" size="icon-sm" aria-label={__('Move :name down', { name: course.title })} disabled={rank === courses.length - 1} onClick={() => move(rank, 1)}><ArrowDown stroke={1.5} /></Button>
                            <Button variant="ghost" size="icon-sm" aria-label={__('Take :name out of the path', { name: course.title })} onClick={() => arrange(ids.filter((one) => one !== course.id))}><Trash2 stroke={1.5} /></Button>
                        </li>
                    ))}
                </ol>
                {offered.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            className="sm:max-w-sm"
                            aria-label={__('Course to add')}
                            placeholder={__('Choose a course')}
                            value={adding}
                            onValueChange={setAdding}
                            options={offered.map((c) => ({ value: c.id, label: c.status === 'published' ? c.title : `${c.title} (${courseLabels[c.status]})` }))}
                        />
                        <Button variant="outline" disabled={!adding} onClick={() => { arrange([...ids, adding]); setAdding(''); }}><Plus />{__('Add to the path')}</Button>
                    </div>
                )}
            </section>

            <section className="grid max-w-2xl gap-3">
                <h2 className="font-sans text-base font-semibold">{__('Publication')}</h2>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {current.status === 'published'
                        ? __('This path is published: your employees find it in their catalogue.')
                        : __('A path is published once each of its courses is.')}
                </p>
                <div className="flex flex-wrap gap-2">
                    {current.status === 'published'
                        ? (
                            <>
                                <Button variant="outline" onClick={() => state('draft', __('The path is a draft again.'))}>{__('Unpublish')}</Button>
                                <Button variant="outline" onClick={() => state('archived', __('Path archived.'))}>{__('Archive')}</Button>
                            </>
                        )
                        : (
                            <>
                                <ConfirmDialog
                                    trigger={<Button disabled={!courses.length || courses.some((course) => course.status !== 'published')}>{__('Publish')}</Button>}
                                    title={__('Publish :name?', { name: current.title })}
                                    description={__('Everyone in your company will be able to follow it.')}
                                    confirm={__('Publish')}
                                    destructive={false}
                                    onConfirm={() => state('published', __('Path published.'))}
                                />
                                <ConfirmDialog
                                    trigger={<Button variant="outline" className="text-[var(--ds-danger)]">{__('Delete the path')}</Button>}
                                    title={__('Delete :name?', { name: current.title })}
                                    description={__('Its courses stay, and so does what your employees learnt on them.')}
                                    confirm={__('Delete')}
                                    onConfirm={async () => {
                                        await api('DELETE', path);
                                        navigate('/app/paths');
                                    }}
                                />
                            </>
                        )}
                </div>
            </section>
        </div>
    );
}

/** The published paths, as stacked Claude Artifacts cards of the catalogue. */
export function PathCards({ paths }) {
    return (
        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="catalogue-paths">
            {paths.map((path) => {
                const countLabel = path.courses_count === 1 ? __('1 course') : __(':count courses', { count: path.courses_count });
                const pill = [countLabel, path.duration_ms > 0 ? duration(path.duration_ms) : null].filter(Boolean).join(' · ');
                const inProgress = path.started && !path.completed;
                const pct = path.courses_count > 0 ? Math.min(100, Math.round((100 * (path.courses_done || 0)) / path.courses_count)) : 0;

                return (
                    <li key={path.id} className="min-w-0">
                        <ArtifactCard
                            variant="path"
                            stacked
                            to={`/app/learn/paths/${path.id}`}
                            title={path.title}
                            posterUrl={path.poster_url}
                            fallbackIcon={PathIcon}
                            fallbackSubtitle={path.description}
                            bottomRightPill={pill}
                            hoverBadge={inProgress ? (<><Play className="size-3 fill-current" aria-hidden />{__('Continue')}</>) : null}
                            progress={inProgress ? { done: path.courses_done, total: path.courses_count } : null}
                            statusDot={path.completed ? 'success' : inProgress ? 'primary' : null}
                            metaParts={inProgress
                                ? [__(':done of :count finished', { done: path.courses_done, count: path.courses_count }), `${pct}%`]
                                : [path.completed ? __('Finished') : __('Path'), countLabel, path.ordered ? __('In order') : null]}
                            titleClamp={1}
                        />
                    </li>
                );
            })}
        </ul>
    );
}

/** A path as a learner follows it: its courses in their order, where they are, what is still closed. */
export function LearnPath() {
    const { id } = useParams();
    const { workspace } = useSession();
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/workspaces/${workspace.id}/catalogue/paths/${id}`), `${workspace.id}:${id}`);

    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    const path = data.data;
    const next = path.courses.find((c) => !c.completed && !c.locked);

    return (
        <div className="grid gap-6" data-testid="learn-path">
            <Link to="/app/catalogue" className={cn(badgeLink, 'justify-self-start')}><ArrowLeft className="size-3" />{__('Catalogue')}</Link>
            <header className="grid gap-2">
                <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Path')}</p>
                <h1 className="text-2xl font-semibold tracking-tight">{path.title}</h1>
                {path.description && <p className="max-w-2xl whitespace-pre-line text-sm text-[var(--ds-text-secondary)]">{path.description}</p>}
                <div className="flex flex-wrap items-center gap-3 text-sm text-[var(--ds-text-secondary)]">
                    <span>{pathContents(path)}</span>
                    {path.ordered && <Badge variant="outline">{__('In order')}</Badge>}
                    {path.pinned && (
                        <TintBadge tone="neutral">{__('Enrolled in version :n', { n: path.version_number })}</TintBadge>
                    )}
                </div>
                {path.unavailable_count > 0 && (
                    <p className="max-w-2xl text-sm text-[var(--ds-text-secondary)]" role="status">
                        {__('Part of your original path is unavailable. Your progress is saved. Contact the training team.')}
                    </p>
                )}
                <div className="grid max-w-md gap-1">
                    <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-fill-secondary)]"><div className="h-full bg-[var(--ds-brand)]" style={{ width: `${path.courses_count ? (100 * path.courses_done) / path.courses_count : 0}%` }} /></div>
                    <span className="text-xs text-[var(--ds-text-muted)]">{__('Finished: :done of :count', { done: path.courses_done, count: path.courses_count })}</span>
                </div>
                {path.completed
                    ? <p className="flex items-center gap-2 text-sm font-medium text-[var(--ds-green)]"><CheckCircle2 className="size-4" stroke={1.5} />{__('Path finished')}</p>
                    : next && <Button asChild className="justify-self-start"><Link to={`/app/learn/${next.id}`}>{next.enrolled ? __('Resume :name', { name: next.title }) : __('Start :name', { name: next.title })}</Link></Button>}
            </header>
            <ol className="grid max-w-3xl gap-2">
                {path.courses.map((course, rank) => {
                    const body = (
                        <>
                            <span className="w-5 shrink-0 text-right text-sm tabular-nums text-[var(--ds-text-muted)]">{course.position ?? rank + 1}</span>
                            <span className="grid min-w-0 flex-1">
                                <span className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{course.title}</span>
                                <span className="text-xs text-[var(--ds-text-secondary)]">
                                    {contents(course)}
                                    {course.enrolled_version && course.freshness?.version_label !== course.enrolled_version && (
                                        <> · {__('At enrollment: :version', { version: course.enrolled_version })}</>
                                    )}
                                </span>
                                {/* Under the title, not beside it: on a phone the title keeps its width. */}
                                {course.locked && <span className="text-xs text-[var(--ds-text-muted)]">{__('Opens once the course before is finished')}</span>}
                            </span>
                            {course.locked && <Lock className="size-4 shrink-0 text-[var(--ds-text-muted)]" stroke={1.5} aria-label={__('Locked')} />}
                            {!course.locked && course.completed && <Badge variant="success">{__('Course finished')}</Badge>}
                            {!course.locked && !course.completed && course.enrolled && <Badge variant="outline">{course.lessons_count === 1 ? __(':done of 1 lesson', { done: course.done }) : __(':done of :count lessons', { done: course.done, count: course.lessons_count })}</Badge>}
                        </>
                    );
                    return (
                        <li key={course.id}>
                            {course.locked
                                ? <div className="flex items-center gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] px-3.5 py-3 opacity-70 shadow-[var(--ds-shadow-card-flat)]" aria-disabled="true">{body}</div>
                                : <Link to={`/app/learn/${course.id}`} className="flex items-center gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] px-3.5 py-3 shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]">{body}</Link>}
                        </li>
                    );
                })}
            </ol>
            {path.courses.length === 0 && !path.unavailable_count && <EmptyState icon={GraduationCap} title={__('Nothing to follow yet')} action={<NextStep to="/app/catalogue" variant="outline">Voir le catalogue</NextStep>}>{__('The courses of this path are not open to you.')}</EmptyState>}
        </div>
    );
}
