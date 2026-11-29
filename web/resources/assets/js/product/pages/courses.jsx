import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { BookOpen, Clock, GraduationCap, Layers, Sparkles } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, cn, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { CourseCardPill, CourseCardShell } from '../ui/course-card';
import { Dialog, DialogContent } from '../ui/dialog';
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

function CreateCourse({ base }) {
    const [open, setOpen] = useState(false);
    const navigate = useNavigate();
    const submission = useSubmit(async ({ title }) => {
        const { data } = await api('POST', `${base}/courses`, { title });
        navigate(`/app/courses/${data.id}`);
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button onClick={() => setOpen(true)}>{__('New course')}</Button>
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
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/courses`) : null), workspace.id);

    if (!allowed) {
        return <><PageHeader title={__('Courses')} /><Forbidden /></>;
    }

    const all = data?.data ?? [];
    const tabs = [['all', __('All courses')], ['draft', __('Drafts')], ['published', __('Published courses')], ['archived', __('Archived courses')]];
    const courses = all.filter((one) => shown === 'all' || one.status === shown);
    const labels = courseStatusLabels();

    return (
        <>
            <PageHeader title={__('Courses')} description={__('Build a complete course: sections, lessons, then publish it.')}>
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => navigate('/app/chat', {
                            state: {
                                creationMode: 'course',
                                draft: __('Build a complete course about: '),
                            },
                        })}
                        data-testid="prepare-course-ai-btn"
                    >
                        <Sparkles className="size-4" />
                        {__('Prepare with AI')}
                    </Button>
                    <CreateCourse base={base} />
                </div>
            </PageHeader>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && all.length === 0 && (
                <EmptyState icon={GraduationCap} title={__('No course yet')}>
                    {__('A course gathers tutorials, texts and links in sections. Create your first one.')}
                </EmptyState>
            )}
            {all.length > 0 && (
                <>
                    <div className="mb-4 flex flex-wrap gap-1.5" role="tablist" aria-label={__('State')}>
                        {tabs.map(([value, label]) => (
                            <button
                                key={value}
                                type="button"
                                role="tab"
                                aria-selected={shown === value}
                                onClick={() => setShown(value)}
                                className={cn('h-8 rounded-full px-3 text-sm transition-colors duration-150', shown === value ? 'bg-fill-3 text-label-1' : 'text-label-2 hover:bg-fill-1')}
                            >
                                {label}
                                <span className="ml-1.5 text-label-3">{value === 'all' ? all.length : all.filter((one) => one.status === value).length}</span>
                            </button>
                        ))}
                    </div>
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
                                            />
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                </>
            )}
        </>
    );
}
