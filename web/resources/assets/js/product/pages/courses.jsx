import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { GraduationCap } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, cn, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Badge } from '../ui/misc';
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
                <CreateCourse base={base} />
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
                            <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" data-testid="courses">
                                {courses.map((course) => (
                                    <li key={course.id}>
                                        <Link
                                            to={`/app/courses/${course.id}`}
                                            className="grid gap-2 rounded-lg p-2 transition-colors duration-150 hover:bg-fill-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                        >
                                            <div className="relative aspect-video overflow-hidden rounded-md bg-fill-2">
                                                {course.poster_url
                                                    ? <img src={course.poster_url} alt="" loading="lazy" className="size-full object-cover" />
                                                    : <GraduationCap className="absolute inset-0 m-auto size-8 text-label-3" aria-hidden />}
                                            </div>
                                            <span className="line-clamp-2 text-sm font-medium text-label-1">{course.title}</span>
                                            <span className="flex flex-wrap items-center gap-1.5 text-xs text-label-2">
                                                <Badge variant={courseStatusVariant[course.status]}>{labels[course.status]}</Badge>
                                                {course.planned_count > 0 && <Badge variant="warning">{course.planned_count} à produire</Badge>}
                                                <span>{contents(course)}</span>
                                                {course.category && <span>· {course.category.name}</span>}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                </>
            )}
        </>
    );
}
