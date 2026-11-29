import { useCallback, useMemo, useState } from 'react';
import { useParams, useSearchParams } from 'react-router-dom';
import { BookOpen, CheckCircle2, Clock, GraduationCap, Layers, Lock, Play, Radio, RotateCcw, Search } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader } from '../common';
import { api, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { CourseCardPill, CourseCardShell } from '../ui/course-card';
import { Input } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Tooltip } from '../ui/tooltip';
import { CourseReader } from './course-preview';
import { duration } from './library';
import { learnerQuiz } from './quiz-player';
import { PathCards } from './paths';

const ALL = 'all';
const levelLabels = () => ({ all: __('All levels'), beginner: __('Beginner'), intermediate: __('Intermediate'), advanced: __('Advanced') });
const lengths = () => [
    { value: 'short', label: __('Less than 30 min'), fits: (ms) => ms < 30 * 60_000 },
    { value: 'medium', label: __('30 min to 2 h'), fits: (ms) => ms >= 30 * 60_000 && ms <= 120 * 60_000 },
    { value: 'long', label: __('More than 2 h'), fits: (ms) => ms > 120 * 60_000 },
];

/** Lower case, without accents: « Écran » is found by « ecran ». */
const folded = (text) => (text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

/** The options of a filter, from the courses themselves: nothing offered leads to an empty list. */
function optionsOf(courses, pick) {
    const seen = new Map();
    courses.forEach((course) => {
        const one = pick(course);
        if (one) {
            seen.set(one.id, one.name);
        }
    });
    return [...seen].map(([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label));
}

/** Where « Resume » leads: the lesson opened last, or the page of the course. */
export const resumeTo = (course) => `/app/learn/${course.id}${course.last_lesson_id ? `?lesson=${course.last_lesson_id}` : ''}`;

/** Format lesson count cleanly for the card metadata strip. */
export function lessonsLabel(count) {
    if (!count) {
        return __('No lesson yet');
    }
    return count === 1 ? __('1 lesson') : __(':count lessons', { count });
}

/** A course as a card: layered frame, cover + floating status/rating pills, stats strip, and smooth brand CTA. */
export function CourseCard({ course, to = `/app/learn/${course.id}` }) {
    const begun = course.enrolled && !course.completed;
    const locked = Boolean(course.waiting_for);
    const statusPill = course.completed
        ? <CourseCardPill tone="success" icon={CheckCircle2}>{__('Course completed')}</CourseCardPill>
        : locked
            ? <CourseCardPill tone="muted" icon={Lock}>{__('Locked')}</CourseCardPill>
            : begun
                ? <CourseCardPill tone="primary">{__('Started')}</CourseCardPill>
                : null;

    const stats = [
        course.duration_ms > 0 && { key: 'duration', icon: Clock, label: duration(course.duration_ms) },
        { key: 'lessons', icon: BookOpen, label: lessonsLabel(course.lessons_count) },
        (course.software?.name || course.category?.name) && {
            key: 'meta',
            icon: Layers,
            label: course.software?.name || course.category?.name,
            tooltip: course.software?.name || course.category?.name,
        },
    ];

    const notice = locked ? (
        <Tooltip label={__('After :course', { course: course.waiting_for })} side="top">
            <span className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-hairline bg-fill-1 px-2 py-1 text-[11.5px] font-medium text-label-2">
                <Lock className="size-3 shrink-0 text-label-3" aria-hidden />
                <span className="truncate">{__('After :course', { course: course.waiting_for })}</span>
            </span>
        </Tooltip>
    ) : null;

    const ctaLabel = locked
        ? __('See prerequisites')
        : course.completed
            ? __('Review the course')
            : begun
                ? __('Continue')
                : __('Start the course');

    return (
        <CourseCardShell
            to={to}
            title={course.title}
            subtitle={course.subtitle}
            posterUrl={course.poster_url}
            rating={course.rating}
            topLeft={!course.rating ? statusPill : null}
            topRight={course.rating ? statusPill : null}
            notice={notice}
            progress={begun ? {
                done: course.done,
                total: course.lessons_count,
                label: __('Completed: :done of :total', { done: course.done, total: course.lessons_count }),
            } : null}
            stats={stats}
            ctaLabel={ctaLabel}
            ctaIcon={locked ? Lock : undefined}
            muted={locked}
        />
    );
}

/** « 2 of 5 », and its bar. */
export function Progress({ done, total }) {
    return (
        <span className="grid gap-1">
            <span className="h-1 overflow-hidden rounded-full bg-fill-2">
                <span className="block h-full rounded-full bg-primary" style={{ width: `${total ? (100 * done) / total : 0}%` }} />
            </span>
            <span className="text-xs text-label-3">{__('Completed: :done of :total', { done, total })}</span>
        </span>
    );
}

/** The courses of the company one may follow (lot 6, palier 2), for every member. */
export function Catalogue() {
    const { workspace } = useSession();
    const [params, setParams] = useSearchParams();
    const query = params.get('q') ?? '';
    const filters = {
        software: params.get('software') || ALL,
        category: params.get('category') || ALL,
        level: params.get('level') || ALL,
        length: params.get('length') || ALL,
    };
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/workspaces/${workspace.id}/catalogue`), workspace.id);
    const listed = useResource(() => api('GET', `/api/workspaces/${workspace.id}/catalogue/paths`), workspace.id);
    const onboardingRes = useResource(() => api('GET', `/api/workspaces/${workspace.id}/catalogue/onboarding-agents`), `onboarding-cat-${workspace.id}`);
    const [launchingId, setLaunchingId] = useState(null);
    const all = data?.data ?? [];
    const onboardingAgents = onboardingRes.data?.data ?? [];

    const launchOnboarding = async (agent) => {
        setLaunchingId(agent.id);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/catalogue/onboarding-agents/${agent.id}/launch`);
            const path = res?.data?.live_path;
            if (path) {
                window.open(path, '_blank', 'noopener,noreferrer');
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setLaunchingId(null);
        }
    };

    const setParam = useCallback((key, value, empty = '') => {
        setParams((prev) => {
            const next = new URLSearchParams(prev);
            if (!value || value === empty) {
                next.delete(key);
            } else {
                next.set(key, value);
            }
            return next;
        }, { replace: true });
    }, [setParams]);

    const resetFilters = useCallback(() => {
        setParams((prev) => {
            const next = new URLSearchParams(prev);
            ['q', 'software', 'category', 'level', 'length'].forEach((k) => next.delete(k));
            return next;
        }, { replace: true });
    }, [setParams]);

    const software = useMemo(() => optionsOf(all, (c) => c.software), [all]);
    const categories = useMemo(() => optionsOf(all, (c) => c.category), [all]);
    const words = folded(query).split(/\s+/).filter(Boolean);
    const length = lengths().find((l) => l.value === filters.length);
    const courses = all.filter((c) => {
        const said = folded(`${c.title} ${c.subtitle ?? ''} ${c.software?.name ?? ''} ${c.category?.name ?? ''}`);
        return words.every((w) => said.includes(w))
            && (filters.software === ALL || c.software?.id === filters.software)
            && (filters.category === ALL || c.category?.id === filters.category)
            && (filters.level === ALL || c.level === filters.level)
            && (!length || length.fits(c.duration_ms || 0));
    });
    const set = (key) => (value) => setParam(key, value, ALL);
    const isFiltered = query.trim() !== '' || filters.software !== ALL || filters.category !== ALL || filters.level !== ALL || filters.length !== ALL;
    // The search box below them is for the courses: the paths, above, stay all shown.
    const paths = listed.data?.data ?? [];

    return (
        <>
            <PageHeader title={__('Catalogue')} description={__('The courses of your company: start one, and pick it up where you left it.')} />
            {/* The paths first: courses in an order, the way the company advises. */}
            {paths.length > 0 && (
                <section className="mb-8 grid gap-3">
                    <h2 className="font-sans text-base font-semibold">{__('Paths')}</h2>
                    <PathCards paths={paths} />
                </section>
            )}
            {/* Direct internal AI Onboarding Agents (1-click authenticated launch, zero form) */}
            {onboardingAgents.length > 0 && (
                <section className="mb-8 grid gap-3" data-testid="catalogue-onboarding-agents">
                    <div className="grid gap-0.5">
                        <h2 className="font-sans text-base font-semibold">{__('Guided AI onboarding sessions')}</h2>
                        <p className="text-xs text-muted-foreground">
                            {__('Live interactive walkthroughs led by an AI instructor to master your company tools step by step.')}
                        </p>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        {onboardingAgents.map((ag) => (
                            <Card key={ag.id} className="flex flex-col justify-between gap-4 p-5">
                                <div className="grid gap-2">
                                    <div className="flex items-start justify-between gap-2">
                                        <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
                                            <GraduationCap className="size-4" />
                                        </span>
                                        {ag.completed ? (
                                            <Badge variant="success">{__('Completed')}</Badge>
                                        ) : ag.attended ? (
                                            <Badge variant="warning">{__('In progress')}</Badge>
                                        ) : (
                                            <Badge variant="outline">{__('Live AI guide')}</Badge>
                                        )}
                                    </div>
                                    <div className="grid gap-1">
                                        <h3 className="text-base font-semibold text-label-1">{ag.title}</h3>
                                        {ag.subtitle && <p className="line-clamp-2 text-xs text-muted-foreground">{ag.subtitle}</p>}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-label-3">
                                        <span className="inline-flex items-center gap-1">
                                            <Radio className="size-3.5" />{ag.agent_name}
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <Clock className="size-3.5" />{__(':min min', { min: ag.duration_min })}
                                        </span>
                                        {ag.steps_count > 0 && (
                                            <span>{__(':done/:total steps', { done: ag.steps_done, total: ag.steps_count })}</span>
                                        )}
                                    </div>
                                </div>
                                <Button
                                    type="button"
                                    size="sm"
                                    className="w-full"
                                    busy={launchingId === ag.id}
                                    onClick={() => launchOnboarding(ag)}
                                    data-testid={`launch-onboarding-${ag.id}`}
                                >
                                    <Play className="size-3.5" />
                                    {ag.completed ? __('Restart guided session') : (ag.attended ? __('Resume guided session') : __('Start guided session'))}
                                </Button>
                            </Card>
                        ))}
                    </div>
                </section>
            )}
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && all.length === 0 && onboardingAgents.length === 0 && (
                <EmptyState icon={GraduationCap} title={__('No course yet')}>
                    {__('The courses your company publishes appear here.')}
                </EmptyState>
            )}
            {all.length > 0 && (
                <>
                    <div className="mb-5 flex flex-wrap items-center gap-2">
                        <div className="relative min-w-56 flex-1">
                            <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                            <Input type="search" value={query} onChange={(e) => setParam('q', e.target.value)} placeholder={__('Search a course')} aria-label={__('Search a course')} className="pl-9" />
                        </div>
                        {software.length > 0 && (
                            <Select className="w-full sm:w-44" aria-label={__('Software')} value={filters.software} onValueChange={set('software')} options={[{ value: ALL, label: __('All software') }, ...software]} />
                        )}
                        {categories.length > 0 && (
                            <Select className="w-full sm:w-44" aria-label={__('Category')} value={filters.category} onValueChange={set('category')} options={[{ value: ALL, label: __('All categories') }, ...categories]} />
                        )}
                        <Select className="w-full sm:w-44" aria-label={__('Level')} value={filters.level} onValueChange={set('level')} options={Object.entries(levelLabels()).map(([value, label]) => ({ value, label }))} />
                        <Select className="w-full sm:w-44" aria-label={__('Duration')} value={filters.length} onValueChange={set('length')} options={[{ value: ALL, label: __('Any duration') }, ...lengths()]} />
                        {isFiltered && (
                            <Button type="button" variant="ghost" size="sm" onClick={resetFilters} data-testid="catalogue-reset-filters">
                                <RotateCcw className="size-3.5" />{__('Reset filters')}
                            </Button>
                        )}
                    </div>
                    {courses.length === 0
                        ? (
                            <Card className="flex flex-col items-center gap-3 px-6 py-10 text-center">
                                <p className="text-sm text-muted-foreground">{__('No course matches.')}</p>
                                {isFiltered && (
                                    <Button type="button" variant="outline" size="sm" onClick={resetFilters}>
                                        <RotateCcw className="size-3.5" />{__('Reset filters')}
                                    </Button>
                                )}
                            </Card>
                        )
                        : (
                            <ul className="grid gap-5 sm:grid-cols-2 xl:grid-cols-3" data-testid="catalogue">
                                {courses.map((course) => <li key={course.id}><CourseCard course={course} /></li>)}
                            </ul>
                        )}
                </>
            )}
        </>
    );
}

/**
 * One course of the catalogue: its page, « Start » or « Resume », then its lessons. A buyer of the market place
 * reads it the same way, outside the shell: the company that sells it, where to go back, whether its forum is open.
 */
/** For a buyer (lot 7, PR 5), a source of the assistant opens among their purchases, never in the space of the company. */
const boughtLink = (workspaceId) => (s) => `/formations/mes-achats/${workspaceId}/${s.course}?lesson=${s.lesson ?? ''}${s.start_ms !== null && s.start_ms !== undefined ? `&at=${s.start_ms}` : ''}`;

export function LearnCourse({ workspaceId = null, crumb = null, community = true }) {
    const { id } = useParams();
    const session = useSession();
    const workspace = workspaceId ? { id: workspaceId } : session.workspace;
    const path = `/api/workspaces/${workspace.id}/catalogue/${id}`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), `${workspace.id}:${id}`);
    const [now, setNow] = useState(null);
    const [search, setSearch] = useSearchParams();
    const onSelectLesson = useCallback((lessonId) => {
        setSearch((prev) => {
            const next = new URLSearchParams(prev);
            if (lessonId) {
                next.set('lesson', lessonId);
            } else {
                next.delete('lesson');
            }
            next.delete('at');
            next.delete('question');
            return next;
        }, { replace: true });
    }, [setSearch]);

    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return error.status === 404
            ? <EmptyState icon={GraduationCap} title={__('This course is not available')}>{workspaceId ? __('It is not among your purchases.') : __('It may have been withdrawn by your company.')}</EmptyState>
            : <LoadError error={error} retry={reload} />;
    }
    const course = now?.id === data.data.id ? now : data.data;
    const record = async (lesson, body) => {
        try {
            const { data: fresh } = await api('PUT', `${path}/lessons/${lesson}/progress`, body);
            setNow(fresh);
        } catch {
            // The lesson stays readable; its progress is told again at the next step.
        }
    };
    const start = async (open) => {
        try {
            const { data: begun } = await api('POST', `${path}/enrollment`);
            setNow(begun);
            const lessons = begun.sections.flatMap((s) => s.lessons);
            open(begun.last_lesson_id ?? lessons[0]?.id ?? null);
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    return <CourseReader key={course.id} course={course} workspace={workspace} split={!workspaceId} crumb={crumb ?? { to: '/app/catalogue', label: __('Catalogue') }} community={community} assistant assistantLink={workspaceId ? boughtLink(workspaceId) : undefined} certificatesTo={workspaceId ? '/formations/mes-achats' : '/app/certificates'} startLabel={course.completed ? __('Review the course') : course.enrolled ? __('Resume') : __('Start the course')} onStart={start} onCourseUpdated={setNow} onSelectLesson={onSelectLesson} onRecord={record} quizOf={learnerQuiz(path, setNow)} initial={search.get('lesson')} initialAt={search.get('at') === null ? null : Number(search.get('at'))} question={search.get('question')} />;
}
