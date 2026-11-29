import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ArrowRight, BookOpen, Clock, GraduationCap, Play, Route as PathIcon } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader } from '../common';
import { api, cn, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { CourseCardPill, CourseCardShell } from '../ui/course-card';
import { badgeLink } from '../ui/misc';
import { DueBadges } from './assignments';
import { CourseCard, Progress, lessonsLabel, resumeTo } from './catalogue';
import { duration } from './library';

/** The catalogue as this person stands in it: begun, finished, new; and what was given to them to follow. */
function useMine() {
    const { workspace } = useSession();
    const resource = useResource(() => Promise.all([
        api('GET', `/api/workspaces/${workspace.id}/catalogue`),
        api('GET', `/api/workspaces/${workspace.id}/assignments/mine`),
    ]), workspace.id);
    const all = resource.data?.[0].data ?? [];
    const assigned = resource.data?.[1].data ?? [];
    const given = new Set(assigned.filter((a) => a.kind === 'course').map((a) => a.id));
    const recent = (a, b) => (b.last_seen_at ?? 0) - (a.last_seen_at ?? 0);
    return {
        ...resource,
        all,
        // Begun and a lesson opened, or begun by one's own click: in progress. Given and not opened yet: to do.
        going: all.filter((c) => c.enrolled && !c.completed && (c.last_lesson_id || !given.has(c.id))).sort(recent),
        todo: assigned.filter((a) => !a.completed),
        done: all.filter((c) => c.completed).sort(recent),
        fresh: all.filter((c) => !c.enrolled).sort((a, b) => (b.published_at ?? 0) - (a.published_at ?? 0)),
    };
}

/** A course or a path given to follow: its image, its title, mandatory or advised, by when, how far. */
function AssignedCard({ item }) {
    const course = item.kind === 'course' ? item.course : null;
    const to = course ? resumeTo(course) : `/app/learn/paths/${item.id}`;
    const done = course ? course.done : item.path.courses_done;
    const total = course ? course.lessons_count : item.path.courses_count;
    const durationMs = course ? course.duration_ms : item.path?.duration_ms;

    const stats = [
        durationMs > 0 && { key: 'duration', icon: Clock, label: duration(durationMs) },
        course
            ? { key: 'lessons', icon: BookOpen, label: lessonsLabel(course.lessons_count) }
            : {
                key: 'courses',
                icon: PathIcon,
                label: total === 1 ? __('1 course') : __(':count courses', { count: total }),
            },
    ];

    return (
        <CourseCardShell
            to={to}
            title={item.title}
            subtitle={course?.subtitle}
            posterUrl={item.poster_url}
            fallbackIcon={course ? GraduationCap : PathIcon}
            topLeft={!course ? <CourseCardPill tone="neutral" icon={PathIcon}>{__('Path')}</CourseCardPill> : null}
            notice={<DueBadges mandatory={item.mandatory} due={item.due_on} overdue={item.overdue} completed={item.completed} />}
            progress={done > 0 ? {
                done,
                total,
                label: __('Completed: :done of :total', { done, total }),
            } : null}
            stats={stats}
            ctaLabel={done > 0 ? __('Continue') : (course ? __('Start the course') : __('Start the path'))}
        />
    );
}

function Assigned({ items }) {
    return (
        <ul className="grid gap-5 sm:grid-cols-2 xl:grid-cols-3" data-testid="assigned">
            {items.map((item) => <li key={`${item.kind}:${item.id}`}><AssignedCard item={item} /></li>)}
        </ul>
    );
}

function Grid({ courses, resume = false }) {
    return (
        <ul className="grid gap-5 sm:grid-cols-2 xl:grid-cols-3">
            {courses.map((course) => <li key={course.id}><CourseCard course={course} to={resume ? resumeTo(course) : undefined} /></li>)}
        </ul>
    );
}

/** On the home page, for everyone (lot 6, palier 2): pick up the last course, the ones in progress, what is new. */
export function LearningHome({ quiet = false }) {
    const { data, error, loading, reload, going, todo, done, fresh } = useMine();
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    const [last, ...others] = going;
    if (!last && fresh.length === 0 && todo.length === 0 && done.length === 0) {
        // Nothing to learn yet: who manages has the setup to look at, who learns is told what comes.
        return quiet ? null : (
            <EmptyState icon={GraduationCap} title={__('No course yet')}>
                {__('The courses your company publishes appear here.')}
            </EmptyState>
        );
    }
    return (
        <div className="grid gap-8" data-testid="learning-home">
            {todo.length > 0 && (
                <section className="grid gap-3">
                    <div className="flex items-baseline justify-between gap-3">
                        <h2 className="font-sans text-base font-semibold">{__('To do')}</h2>
                        <Link to="/app/my-courses?tab=todo" className={badgeLink}>{__('Everything to do')}<ArrowRight className="size-3" aria-hidden /></Link>
                    </div>
                    <Assigned items={todo.slice(0, 3)} />
                </section>
            )}
            {last && (
                <section className="grid gap-4 rounded-[22px] border border-stroke bg-surface p-4 shadow-[0_2px_10px_-4px_rgb(0_0_0/0.06)] transition-shadow duration-300 hover:shadow-float sm:grid-cols-[16rem_minmax(0,1fr)] sm:items-center" data-testid="resume">
                    <div className="relative aspect-video overflow-hidden rounded-[14px] border border-hairline bg-gradient-to-br from-fill-1 to-fill-2">
                        {last.poster_url
                            ? <img src={last.poster_url} alt="" className="size-full object-cover" />
                            : <GraduationCap className="absolute inset-0 m-auto size-8 text-label-3" aria-hidden />}
                    </div>
                    <div className="grid content-center gap-2">
                        <p className="text-xs font-medium text-label-3">{__('Pick up where you left off')}</p>
                        <h2 className="text-lg font-semibold leading-snug">{last.title}</h2>
                        <Progress done={last.done} total={last.lessons_count} />
                        <div className="pt-1">
                            <Button asChild><Link to={resumeTo(last)}><Play />{__('Resume')}</Link></Button>
                        </div>
                    </div>
                </section>
            )}
            {others.length > 0 && (
                <section className="grid gap-3">
                    <div className="flex items-baseline justify-between gap-3">
                        <h2 className="font-sans text-base font-semibold">{__('In progress')}</h2>
                        <Link to="/app/my-courses" className={badgeLink}>{__('My courses')}<ArrowRight className="size-3" aria-hidden /></Link>
                    </div>
                    <Grid courses={others.slice(0, 3)} resume />
                </section>
            )}
            {fresh.length > 0 && (
                <section className="grid gap-3">
                    <div className="flex items-baseline justify-between gap-3">
                        <h2 className="font-sans text-base font-semibold">{__('New in the catalogue')}</h2>
                        <Link to="/app/catalogue" className={badgeLink}>{__('The whole catalogue')}<ArrowRight className="size-3" aria-hidden /></Link>
                    </div>
                    <Grid courses={fresh.slice(0, 3)} />
                </section>
            )}
            {done.length > 0 && (
                <section className="grid gap-3" data-testid="learning-done">
                    <div className="flex items-baseline justify-between gap-3">
                        <h2 className="font-sans text-base font-semibold">{__('Completed courses')}</h2>
                        <Link to="/app/my-courses?tab=done" className={badgeLink}>{__('My courses')}<ArrowRight className="size-3" aria-hidden /></Link>
                    </div>
                    <Grid courses={done.slice(0, 3)} />
                </section>
            )}
        </div>
    );
}

/** The courses of this person, in three tabs: in progress, to do, completed. */
export function MyCourses() {
    const { data, error, loading, reload, going, todo, done } = useMine();
    const [search] = useSearchParams();
    const [tab, setTab] = useState(['todo', 'done'].includes(search.get('tab')) ? search.get('tab') : 'going');
    const tabs = [
        { key: 'going', label: __('In progress'), courses: going, empty: __('No course in progress. Start one from the catalogue.') },
        { key: 'todo', label: __('To do'), courses: todo, empty: __('Nothing to do for now. The courses assigned to you will appear here.'), assigned: true },
        { key: 'done', label: __('Completed courses'), courses: done, empty: __('No course completed yet.') },
    ];
    const shown = tabs.find((t) => t.key === tab);

    return (
        <>
            <PageHeader title={__('My courses')} description={__('The courses you have begun, and those you have finished.')} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <>
                    <div role="tablist" aria-label={__('My courses')} className="mb-5 flex gap-1 border-b border-hairline">
                        {tabs.map((t) => (
                            <button
                                key={t.key}
                                type="button"
                                role="tab"
                                aria-selected={tab === t.key}
                                onClick={() => setTab(t.key)}
                                className={cn(
                                    '-mb-px border-b-2 px-3 py-2 text-sm transition-colors duration-150',
                                    tab === t.key ? 'border-primary font-medium text-label-1' : 'border-transparent text-label-2 hover:text-label-1',
                                )}
                            >
                                {t.label} <span className="tabular-nums text-label-3">{t.courses.length}</span>
                            </button>
                        ))}
                    </div>
                    <div role="tabpanel" data-testid={`my-courses-${tab}`}>
                        {shown.courses.length === 0
                            ? <p className="text-sm text-muted-foreground">{shown.empty}</p>
                            : shown.assigned ? <Assigned items={shown.courses} /> : <Grid courses={shown.courses} resume={tab !== 'done'} />}
                    </div>
                </>
            )}
        </>
    );
}
