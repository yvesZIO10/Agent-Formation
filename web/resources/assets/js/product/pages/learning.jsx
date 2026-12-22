import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { IconArrowRight as ArrowRight, IconSchool as GraduationCap, IconPlayerPlay as Play, IconRoute as PathIcon } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, NextStep } from '../common';
import { api, useResource } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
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

/** A course or a path given to follow: Claude Artifacts card with stacked-deck for paths and 3px progress bar. */
function AssignedCard({ item }) {
    const course = item.kind === 'course' ? item.course : null;
    const to = course ? resumeTo(course) : `/app/learn/paths/${item.id}`;
    const done = course ? course.done : item.path.courses_done;
    const total = course ? course.lessons_count : item.path.courses_count;
    const durationMs = course ? course.duration_ms : item.path?.duration_ms;
    const countLabel = course
        ? lessonsLabel(course.lessons_count)
        : (total === 1 ? __('1 course') : __(':count courses', { count: total }));
    const pill = [countLabel, durationMs > 0 ? duration(durationMs) : null].filter(Boolean).join(' · ');
    const pct = total > 0 ? Math.min(100, Math.round((100 * done) / total)) : 0;

    return (
        <ArtifactCard
            variant={course ? 'progress' : 'path'}
            stacked={!course}
            to={to}
            title={item.title}
            posterUrl={item.poster_url}
            fallbackIcon={course ? GraduationCap : PathIcon}
            fallbackSubtitle={course?.subtitle}
            bottomRightPill={pill || null}
            hoverBadge={done > 0 ? (<><Play className="size-3 fill-current" aria-hidden />{__('Continue')}</>) : null}
            progress={done > 0 ? { done, total } : null}
            statusDot={item.overdue ? 'destructive' : done > 0 ? 'primary' : null}
            metaParts={done > 0
                ? [__('Completed: :done of :total', { done, total }), `${pct}%`]
                : [!course ? __('Path') : null, countLabel, durationMs > 0 ? duration(durationMs) : null]}
            notice={<DueBadges mandatory={item.mandatory} due={item.due_on} overdue={item.overdue} completed={item.completed} />}
            titleClamp={2}
        />
    );
}

function Assigned({ items }) {
    return (
        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="assigned">
            {items.map((item) => <li key={`${item.kind}:${item.id}`} className="min-w-0"><AssignedCard item={item} /></li>)}
        </ul>
    );
}

function Grid({ courses, resume = false }) {
    return (
        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
            {courses.map((course) => <li key={course.id} className="min-w-0"><CourseCard course={course} to={resume ? resumeTo(course) : undefined} /></li>)}
        </ul>
    );
}

/** On the home page, for everyone (lot 6, palier 2): pick up the last course, the ones in progress, what is new. */
export function LearningHome({ quiet = false }) {
    const { data, error, loading, reload, going, todo, done, fresh } = useMine();
    const { workspace, hasFeature } = useSession();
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
            <EmptyState icon={GraduationCap} title={__('No course yet')} action={hasFeature('learner_assistant') && !workspace?.is_personal && <NextStep to="/app/assistant" variant="outline">Poser une question à l’assistant</NextStep>}>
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
                <section
                    className="grid gap-4 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] p-4 sm:grid-cols-[16rem_minmax(0,1fr)] sm:items-center"
                    style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
                    data-testid="resume"
                >
                    <div className="relative aspect-video overflow-hidden rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-divider)] bg-gradient-to-br from-[var(--ds-fill-ghost-hover)] to-[var(--ds-fill-nav-active)]">
                        {last.poster_url
                            ? <img src={last.poster_url} alt="" className="size-full object-cover" />
                            : <GraduationCap className="absolute inset-0 m-auto size-8 text-[var(--ds-text-muted)]" aria-hidden />}
                    </div>
                    <div className="grid content-center gap-2">
                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Pick up where you left off')}</p>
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
        { key: 'going', label: __('In progress'), courses: going, count: going.length, empty: __('No course in progress. Start one from the catalogue.') },
        { key: 'todo', label: __('To do'), courses: todo, count: todo.length, tone: todo.length > 0 ? 'accent' : 'neutral', empty: __('Nothing to do for now. The courses assigned to you will appear here.'), assigned: true },
        { key: 'done', label: __('Completed courses'), courses: done, count: done.length, empty: __('No course completed yet.') },
    ];
    const shown = tabs.find((t) => t.key === tab);

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10">
            <div className="grid gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                >
                    {__('My courses')}
                </h1>
                {data && (
                    <ArtifactSubToolbar
                        tabs={tabs}
                        value={tab}
                        onChange={setTab}
                        ariaLabel={__('My courses')}
                    />
                )}
            </div>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div role="tabpanel" data-testid={`my-courses-${tab}`}>
                    {shown.courses.length === 0
                        ? (
                            <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">
                                {shown.empty}
                            </div>
                        )
                        : shown.assigned ? <Assigned items={shown.courses} /> : <Grid courses={shown.courses} resume={tab !== 'done'} />}
                </div>
            )}
        </div>
    );
}
