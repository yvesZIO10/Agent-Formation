import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconArchive as Archive, IconCopy as Copy, IconEye as Eye, IconSchool as GraduationCap, IconMessageCircle as MessageCircle, IconDots as MoreHorizontal, IconPencil as Pencil, IconPlus as Plus, IconSettings as Settings, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader, useListTools, NextStep } from '../common';
import { api, canSeeTeams, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger, MenuDivider, MenuPanel, MenuRowItem } from '../ui/dropdown-menu';
import { duration } from './library';

export const courseStatusLabels = () => ({ draft: __('Draft'), published: __('Published course'), archived: __('Archived course') });
export const courseStatusVariant = { draft: 'default', published: 'success', archived: 'outline' };

/** « 3 leçons · 12:34 », or « Aucune leçon ». */
export function contents(course) {
    if (!course.lessons_count) {
        return __('No lesson yet');
    }
    const lessons = course.lessons_count === 1 ? __('1 lesson') : __(':count lessons', { count: course.lessons_count });
    return course.duration_ms ? `${lessons} · ${duration(course.duration_ms)}` : lessons;
}

function CreateCourse({ base, open, onOpenChange }) {
    const navigate = useNavigate();
    const submission = useSubmit(async ({ title }) => {
        const { data } = await api('POST', `${base}/courses`, { title });
        navigate(`/app/courses/${data.id}`);
    });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('New course')} description={__('Give it a title. You then build its programme, lesson by lesson.')}>
                <form className="grid gap-4" onSubmit={submission.submit}>
                    <FormError submission={submission} fields={['title']} />
                    <Field label={__('Course title')} name="title" required maxLength={120} autoFocus placeholder={__('Word for the project team')} error={submission.error} />
                    <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Create the course')}</Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function Courses() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [shown, setShown] = useState('all');
    const [createOpen, setCreateOpen] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const list = useListTools({ placeholder: 'Rechercher une formation', testId: 'courses-tools' });
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/courses`) : null), `${workspace.id}:${allowed ? '1' : '0'}`);

    const handleDeleteCourse = async () => {
        if (!deleteTarget || deleting) return;
        setDeleting(true);
        try {
            await api('DELETE', `${base}/courses/${deleteTarget.id}`);
            toast.success(__('Course deleted.'));
            setDeleteTarget(null);
            reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDeleting(false);
        }
    };

    const handleDuplicateCourse = async (course) => {
        try {
            const res = await api('POST', `${base}/courses/${course.id}/duplicate`);
            toast.success('Formation dupliquée.');
            if (res?.data?.id) {
                navigate(`/app/courses/${res.data.id}`);
            } else {
                reload();
            }
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const handleArchiveCourse = async (course) => {
        try {
            await api('PATCH', `${base}/courses/${course.id}`, { status: 'archived' });
            toast.success(__('Course archived.'));
            reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    if (!allowed) {
        return <><PageHeader title={__('Courses')} /><Forbidden /></>;
    }

    const all = data?.data ?? [];
    const tabs = [
        { key: 'all', label: __('All courses'), count: all.length },
        { key: 'draft', label: __('Drafts'), count: all.filter((one) => one.status === 'draft').length },
        { key: 'published', label: __('Published courses'), count: all.filter((one) => one.status === 'published').length },
        { key: 'archived', label: __('Archived courses'), count: all.filter((one) => one.status === 'archived').length },
    ];
    const courses = list.apply(all.filter((one) => shown === 'all' || one.status === shown));
    const labels = courseStatusLabels();

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10">
            <div className="grid min-w-0 grid-cols-1 gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                >
                    {__('Courses')}
                </h1>
                <ArtifactSubToolbar
                    tabs={tabs}
                    value={shown}
                    onChange={setShown}
                    ariaLabel={__('State')}
                    right={(
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button data-testid="courses-new-menu"><Plus />{__('New course')}</Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-auto min-w-[13.5rem]">
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    data-testid="prepare-course-ai-btn"
                                    onSelect={() => navigate('/app/chat', {
                                        state: {
                                            creationMode: 'course',
                                            draft: __('Build a complete course about: '),
                                        },
                                    })}
                                >
                                    <MessageCircle /><span>{__('Create with AI')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setCreateOpen(true)}>
                                    <Settings /><span>{__('Set up manually')}</span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                />
                {list.tools(all.length)}
            </div>

            <CreateCourse base={base} open={createOpen} onOpenChange={setCreateOpen} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && all.length === 0 && (
                <EmptyState
                    icon={GraduationCap}
                    title={__('No course yet')}
                    action={(
                        <div className="flex flex-wrap justify-center gap-2">
                            <NextStep mode="course" draft={__('Build a complete course about: ')}>Créer une formation avec l’agent</NextStep>
                            <Button variant="outline" onClick={() => setCreateOpen(true)}>{__('Set up manually')}</Button>
                        </div>
                    )}
                >
                    {__('A course gathers tutorials, texts and links in sections. Create your first one.')}
                </EmptyState>
            )}
            {all.length > 0 && (
                courses.length === 0 ? (
                    <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">
                        {list.searching ? 'Aucun résultat pour cette recherche.' : __('No course in this state.')}
                    </div>
                ) : (
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="courses">
                        {courses.map((course) => {
                            const statusDot = course.status === 'published' ? 'success' : course.status === 'archived' ? 'muted' : 'warning';
                            const lessonsText = !course.lessons_count
                                ? __('No lesson yet')
                                : course.lessons_count === 1 ? __('1 lesson') : __(':count lessons', { count: course.lessons_count });
                            const pill = [
                                course.lessons_count > 0 ? lessonsText : null,
                                course.duration_ms > 0 ? duration(course.duration_ms) : null,
                            ].filter(Boolean).join(' · ');

                            return (
                                <li key={course.id} className="min-w-0">
                                    <ArtifactCard
                                        variant="course"
                                        to={`/app/courses/${course.id}`}
                                        title={course.title}
                                        posterUrl={course.poster_url}
                                        fallbackSubtitle={course.subtitle}
                                        bottomRightPill={pill || null}
                                        statusDot={statusDot}
                                        notice={course.lessons_count > 0 && (
                                            <Button size="sm" variant="ghost" aria-label={`Aperçu apprenant · ${course.title}`}
                                                onClick={() => navigate(`/app/courses/${course.id}/preview`)}>
                                                <Eye size={16} stroke={1.5} /> Aperçu apprenant
                                            </Button>
                                        )}
                                        metaParts={[
                                            labels[course.status],
                                            course.planned_count > 0 ? `${course.planned_count} à produire` : null,
                                            course.category?.name,
                                        ]}
                                        muted={course.status === 'archived'}
                                        titleClamp={1}
                                        menuContent={(close) => (
                                            <MenuPanel minWidth={200}>
                                                <MenuRowItem
                                                    icon={Pencil}
                                                    label="Ouvrir l’éditeur"
                                                    onPress={() => { close(); navigate(`/app/courses/${course.id}`); }}
                                                />
                                                <MenuRowItem
                                                    icon={Eye}
                                                    label="Aperçu apprenant"
                                                    onPress={() => { close(); navigate(`/app/courses/${course.id}/preview`); }}
                                                />
                                                <MenuRowItem
                                                    icon={Copy}
                                                    label={__('Duplicate')}
                                                    onPress={() => { close(); handleDuplicateCourse(course); }}
                                                />
                                                {course.status !== 'archived' && (
                                                    <MenuRowItem
                                                        icon={Archive}
                                                        label={__('Archive')}
                                                        onPress={() => { close(); handleArchiveCourse(course); }}
                                                    />
                                                )}
                                                {course.status !== 'published' && (
                                                    <>
                                                        <MenuDivider />
                                                        <MenuRowItem
                                                            icon={Trash2}
                                                            label={__('Delete')}
                                                            danger
                                                            data-testid={`course-card-delete-${course.id}`}
                                                            onPress={() => { close(); setDeleteTarget(course); }}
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
                    description={__('Its sections and its lessons are deleted. The tutorials stay in your library.')}
                    className="max-w-md"
                >
                    <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" disabled={deleting} onClick={() => setDeleteTarget(null)}>
                            {__('Cancel')}
                        </Button>
                        <Button type="button" variant="destructive" busy={deleting} onClick={handleDeleteCourse} data-testid="course-delete-confirm">
                            {!deleting && <Trash2 />}
                            {__('Delete')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}
