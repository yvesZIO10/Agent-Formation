import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Archive, BookOpen, CircleCheck, Clock, GraduationCap, Layers, MessageCircle, MoreHorizontal, Pencil, Settings, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ActionMenuButton, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader, SideSubMenuLayout } from '../common';
import { api, canSeeTeams, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { CourseCardPill, CourseCardShell } from '../ui/course-card';
import { Dialog, DialogContent } from '../ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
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
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/courses`) : null), workspace.id);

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

    if (!allowed) {
        return <><PageHeader title={__('Courses')} /><Forbidden /></>;
    }

    const all = data?.data ?? [];
    const tabs = [
        { key: 'all', icon: Layers, label: __('All courses'), count: all.length },
        { key: 'draft', icon: Pencil, label: __('Drafts'), count: all.filter((one) => one.status === 'draft').length },
        { key: 'published', icon: CircleCheck, label: __('Published courses'), count: all.filter((one) => one.status === 'published').length },
        { key: 'archived', icon: Archive, label: __('Archived courses'), count: all.filter((one) => one.status === 'archived').length },
    ];
    const courses = all.filter((one) => shown === 'all' || one.status === shown);
    const labels = courseStatusLabels();

    return (
        <>
            <PageHeader title={__('Courses')}>
                <ActionMenuButton
                    label={__('New course')}
                    testId="courses-new-menu"
                    items={[
                        {
                            key: 'ai',
                            icon: MessageCircle,
                            label: __('Create with AI'),
                            testId: 'prepare-course-ai-btn',
                            onSelect: () => navigate('/app/chat', {
                                state: {
                                    creationMode: 'course',
                                    draft: __('Build a complete course about: '),
                                },
                            }),
                        },
                        {
                            key: 'manual',
                            icon: Settings,
                            label: __('Set up manually'),
                            onSelect: () => setCreateOpen(true),
                        },
                    ]}
                />
            </PageHeader>
            <CreateCourse base={base} open={createOpen} onOpenChange={setCreateOpen} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && all.length === 0 && (
                <EmptyState icon={GraduationCap} title={__('No course yet')}>
                    {__('A course gathers tutorials, texts and links in sections. Create your first one.')}
                </EmptyState>
            )}
            {all.length > 0 && (
                <SideSubMenuLayout
                    value={shown}
                    onChange={setShown}
                    ariaLabel={__('State')}
                    sections={[{ label: __('State'), items: tabs }]}
                >
                    {courses.length === 0
                        ? <p className="text-sm text-muted-foreground">{__('No course in this state.')}</p>
                        : (
                            <ul className="grid gap-5 sm:grid-cols-2 xl:grid-cols-3" data-testid="courses">
                                {courses.map((course) => {
                                    const statusTone = course.status === 'published' ? 'success' : course.status === 'archived' ? 'muted' : 'neutral';
                                    const lessonsText = !course.lessons_count
                                        ? __('No lesson yet')
                                        : course.lessons_count === 1 ? __('1 lesson') : __(':count lessons', { count: course.lessons_count });
                                    return (
                                        <li key={course.id}>
                                            <CourseCardShell
                                                to={`/app/courses/${course.id}`}
                                                title={course.title}
                                                subtitle={course.subtitle}
                                                posterUrl={course.poster_url}
                                                topLeft={<CourseCardPill tone={statusTone}>{labels[course.status]}</CourseCardPill>}
                                                topRight={course.planned_count > 0 ? <CourseCardPill tone="warning">{course.planned_count} à produire</CourseCardPill> : null}
                                                stats={[
                                                    course.duration_ms > 0 && { key: 'duration', icon: Clock, label: duration(course.duration_ms) },
                                                    { key: 'lessons', icon: BookOpen, label: lessonsText },
                                                    course.category && { key: 'category', icon: Layers, label: course.category.name, tooltip: course.category.name },
                                                ]}
                                                ctaLabel={__('Edit')}
                                                muted={course.status === 'archived'}
                                                actions={course.status !== 'published' ? (
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger asChild>
                                                            <IconButton
                                                                size="xs"
                                                                label={__('Actions')}
                                                                data-testid={`course-card-actions-${course.id}`}
                                                                className="text-label-3 hover:text-label-1"
                                                            >
                                                                <MoreHorizontal />
                                                            </IconButton>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            <DropdownMenuItem onSelect={() => navigate(`/app/courses/${course.id}`)}>
                                                                <Pencil />{__('Edit')}
                                                            </DropdownMenuItem>
                                                            <DropdownMenuSeparator />
                                                            <DropdownMenuItem
                                                                className="text-destructive focus:text-destructive"
                                                                onSelect={() => setDeleteTarget(course)}
                                                                data-testid={`course-card-delete-${course.id}`}
                                                            >
                                                                <Trash2 />{__('Delete')}
                                                            </DropdownMenuItem>
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                ) : null}
                                            />
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                </SideSubMenuLayout>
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
        </>
    );
}
