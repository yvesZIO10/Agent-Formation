import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ArrowLeft, Check, ChevronLeft, ChevronRight, Clapperboard, Download, ExternalLink, File, FileText, FileVideo, GraduationCap, Headphones, Link2, Paperclip } from 'lucide-react';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { Forbidden, LoadError, Loading } from '../common';
import { api, canSeeTeams, cn, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Badge } from '../ui/misc';
import { fileSize } from '../course-files';
import { contents } from './courses';
import { duration } from './library';

const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));
const VideoFile = lazy(() => import('../media/VideoFile.jsx').then((m) => ({ default: m.VideoFile })));

const icons = { tutorial: FileVideo, text: FileText, link: Link2, video: Clapperboard, audio: Headphones, document: File };

/** What a lesson is, in the words of who learns. */
const kinds = () => ({ tutorial: __('Video'), video: __('Video'), audio: __('Audio'), document: __('PDF'), text: __('Reading'), link: __('Link') });

/** « 3 lessons · 12 min », for a section. */
function sectionLine(lessons) {
    const total = lessons.reduce((sum, l) => sum + (l.duration_ms || 0), 0);
    const count = lessons.length === 1 ? __('1 lesson') : __(':count lessons', { count: lessons.length });
    return total ? `${count} · ${duration(total)}` : count;
}

/**
 * The programme beside a lesson, as on a course site: numbered lessons under
 * their section, what each is and how long it lasts, the one open marked. It
 * stays in view while the lesson scrolls.
 */
/** What a lesson is: a link that plays a video is a video. */
const kindOf = (lesson) => (lesson.type === 'link' && lesson.embed ? __('Video') : kinds()[lesson.type] ?? '');
const iconOf = (lesson) => (lesson.type === 'link' && lesson.embed ? Clapperboard : icons[lesson.type] ?? FileText);

/** Numbered lessons under their section, what each is and how long it lasts, the one open marked. */
function Sections({ course, lessons, current, onOpen }) {
    return course.sections.map((section, s) => (
        <section key={section.id} className={cn('py-2', s > 0 && 'border-t border-hairline')}>
            <div className="px-4 pb-1">
                <h3 className="font-sans text-[13px] font-semibold text-label-1">{section.title}</h3>
                <p className="text-xs text-label-3">{sectionLine(section.lessons)}</p>
            </div>
            <ol>
                {section.lessons.map((one) => {
                    const Icon = iconOf(one);
                    const open = one.id === current;
                    return (
                        <li key={one.id}>
                            <button
                                type="button"
                                aria-current={open ? 'step' : undefined}
                                onClick={() => onOpen(one.id)}
                                className={cn(
                                    'relative flex w-full items-start gap-3 px-4 py-2 text-left transition-colors duration-150',
                                    open ? 'bg-fill-2 before:absolute before:inset-y-0 before:left-0 before:w-[3px] before:bg-primary' : 'hover:bg-fill-1',
                                )}
                            >
                                <span className={cn('w-5 shrink-0 pt-px text-right text-xs tabular-nums', open ? 'font-semibold text-primary' : 'text-label-3')}>
                                    {lessons.findIndex((l) => l.id === one.id) + 1}
                                </span>
                                <span className="grid min-w-0 flex-1 gap-0.5">
                                    <span className={cn('line-clamp-2 text-sm leading-5 text-label-1', open && 'font-medium')}>{one.title}</span>
                                    <span className="flex items-center gap-1.5 text-xs text-label-3">
                                        <Icon className="size-3.5" aria-hidden />
                                        {kindOf(one)}
                                        {one.duration_ms ? <span>· {duration(one.duration_ms)}</span> : null}
                                    </span>
                                </span>
                            </button>
                        </li>
                    );
                })}
            </ol>
        </section>
    ));
}

/** The programme beside a lesson: it stays in view while the lesson scrolls, the open lesson in sight. */
function Programme({ course, lessons, current, onOpen }) {
    const list = useRef(null);
    useEffect(() => {
        list.current?.querySelector('[aria-current="step"]')?.scrollIntoView({ block: 'nearest' });
    }, [current]);
    return (
        <nav aria-label={__('Programme')} className="self-start overflow-hidden rounded-xl border border-stroke lg:sticky lg:top-4">
            <div className="border-b border-hairline px-4 py-3">
                <h2 className="font-sans text-sm font-semibold">{__('Course content')}</h2>
                <p className="text-xs text-label-3">{sectionLine(lessons)}</p>
            </div>
            <div ref={list} className="max-h-[calc(100dvh-10rem)] overflow-y-auto">
                <Sections course={course} lessons={lessons} current={current} onOpen={onOpen} />
            </div>
        </nav>
    );
}

const levelLabels = () => ({ all: __('All levels'), beginner: __('Beginner'), intermediate: __('Intermediate'), advanced: __('Advanced') });

/** What a lesson shows, as the learner will see it. */
function LessonContent({ lesson, workspace, base }) {
    const fileUrl = lesson.file ? `${base}/course-files/${lesson.file.id}/content` : null;
    switch (lesson.type) {
        case 'tutorial':
            return lesson.video_id
                ? <Suspense fallback={<Loading />}><Player workspace={workspace} mediaId={lesson.video_id} /></Suspense>
                : null;
        case 'video':
            return lesson.file?.status === 'ready'
                ? <Suspense fallback={<Loading />}><VideoFile master={`${base}/course-files/${lesson.file.id}/hls/master`} poster={lesson.poster_url} /></Suspense>
                : <p className="rounded-md bg-fill-1 px-4 py-10 text-center text-sm text-muted-foreground">{__('This video is still being prepared.')}</p>;
        case 'audio':
            // eslint-disable-next-line jsx-a11y/media-has-caption -- an audio sent by the creator comes without a transcript
            return <audio controls preload="metadata" src={fileUrl} className="w-full" />;
        case 'document':
            return <iframe src={fileUrl} title={lesson.title} className="h-[70dvh] w-full rounded-md border border-separator bg-white" />;
        case 'text':
            return (
                <div
                    className="prose-thread max-w-none"
                    // The Markdown is sanitised by markdownToHtml, as in the thread.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(lesson.body || '') }}
                />
            );
        case 'link':
            if (lesson.embed?.url) {
                return (
                    <iframe
                        src={lesson.embed.url}
                        title={lesson.title}
                        allow="encrypted-media; fullscreen; picture-in-picture"
                        allowFullScreen
                        className="aspect-video w-full rounded-md border-0 bg-black"
                    />
                );
            }
            return (
                <div className="grid gap-2">
                    <iframe
                        src={lesson.url}
                        title={lesson.title}
                        sandbox="allow-scripts allow-same-origin allow-popups allow-forms"
                        referrerPolicy="no-referrer"
                        className="h-[70dvh] w-full rounded-md border border-separator bg-white"
                    />
                    <a href={lesson.url} target="_blank" rel="noopener noreferrer" className="flex items-center gap-1 justify-self-start text-sm text-label-2 hover:text-label-1">
                        <ExternalLink className="size-4" />{__('If the page stays blank, open it in a new tab')}
                    </a>
                </div>
            );
        default:
            return null;
    }
}

/** The course as a learner will follow it: its page, then its lessons one after the other. Nothing is recorded. */
export function CoursePreview() {
    const { id } = useParams();
    const { role, workspace } = useSession();
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/courses/${id}`) : null), `${workspace.id}:${id}`);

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
    const banner = (
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-hairline bg-fill-1 px-4 py-2 text-sm" role="status">
            <span className="flex-1 text-label-2">{__('Preview: the course as your employees will see it. Nothing is recorded.')}</span>
            <Button asChild variant="outline" size="sm"><Link to={`/app/courses/${data.data.id}`}><ArrowLeft />{__('Back to the builder')}</Link></Button>
        </div>
    );
    return <CourseReader course={data.data} workspace={workspace} banner={banner} />;
}

/**
 * A course as a learner follows it: its page, then its lessons one after the
 * other. The preview records nothing; the catalogue hands `onStart`, which
 * enrolls and says where to begin.
 */
export function CourseReader({ course, workspace, banner = null, crumb = null, startLabel, onStart, initial = null }) {
    const [current, setCurrent] = useState(initial);
    const top = useRef(null);
    const base = `/api/workspaces/${workspace.id}`;
    const lessons = course.sections.flatMap((s) => s.lessons);
    const index = lessons.findIndex((l) => l.id === current);
    const lesson = index >= 0 ? lessons[index] : null;
    const go = (to) => setCurrent(lessons[to]?.id ?? null);
    const start = () => (onStart ? onStart(setCurrent) : go(0));
    // Another lesson, or the page of the course: read from its top, not where the last one was left.
    useEffect(() => {
        top.current?.scrollIntoView({ block: 'start' });
    }, [current]);

    // The page of the course, before the first lesson.
    if (!lesson) {
        return (
            <div ref={top} className="scroll-mt-6">
                {banner}
                {crumb && (
                    <Link to={crumb.to} className="mb-4 inline-flex items-center gap-1 text-sm text-label-2 hover:text-label-1">
                        <ArrowLeft className="size-4" />{crumb.label}
                    </Link>
                )}
                <article className="grid gap-8" data-testid="course-preview">
                    <header className="grid items-center gap-6 md:grid-cols-[minmax(0,1fr)_22rem]">
                        <div className="grid content-start gap-3">
                            {course.category && <p className="text-sm font-medium text-primary">{course.category.name}</p>}
                            <h1 className="text-3xl font-semibold tracking-tight">{course.title}</h1>
                            {course.subtitle && <p className="text-lg text-label-2">{course.subtitle}</p>}
                            <p className="flex flex-wrap items-center gap-2 text-sm text-label-2">
                                <Badge>{levelLabels()[course.level] ?? course.level}</Badge>
                                <span>{contents(course)}</span>
                                {course.software && <span>· {course.software.name}</span>}
                            </p>
                            <div className="pt-2">
                                <Button className="h-10 px-6" disabled={lessons.length === 0} onClick={start}>{startLabel ?? __('Start the course')}</Button>
                            </div>
                        </div>
                        <div className="relative aspect-video overflow-hidden rounded-xl bg-fill-2">
                            {course.poster_url
                                ? <img src={course.poster_url} alt="" className="size-full object-cover" />
                                : <GraduationCap className="absolute inset-0 m-auto size-10 text-label-3" aria-hidden />}
                        </div>
                    </header>
                    {course.objectives.length > 0 && (
                        <section className="rounded-xl border border-stroke p-5">
                            <h2 className="mb-3 font-sans text-base font-semibold">{__('What you will learn')}</h2>
                            <ul className="grid gap-2 sm:grid-cols-2">
                                {course.objectives.map((line) => <li key={line} className="flex gap-2 text-sm"><Check className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />{line}</li>)}
                            </ul>
                        </section>
                    )}
                    {course.description && (
                        <section>
                            <h2 className="mb-2 font-sans text-base font-semibold">{__('About this course')}</h2>
                            <p className="whitespace-pre-line text-sm leading-6 text-label-2">{course.description}</p>
                        </section>
                    )}
                    {course.requirements.length > 0 && (
                        <section>
                            <h2 className="mb-2 font-sans text-base font-semibold">{__('Prerequisites')}</h2>
                            <ul className="list-disc pl-5 text-sm text-label-2">{course.requirements.map((line) => <li key={line}>{line}</li>)}</ul>
                        </section>
                    )}
                    <section>
                        <h2 className="mb-1 font-sans text-base font-semibold">{__('Programme')}</h2>
                        <p className="mb-3 text-sm text-label-3">{sectionLine(lessons)}</p>
                        <div className="overflow-hidden rounded-xl border border-stroke">
                            <Sections course={course} lessons={lessons} current={null} onOpen={setCurrent} />
                        </div>
                    </section>
                </article>
            </div>
        );
    }

    // A lesson: its content, the programme beside it, the one before and after.
    const downloadable = lesson.downloadable && lesson.file;
    const last = index === lessons.length - 1;
    return (
        <div ref={top} className="scroll-mt-6">
            {banner}
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]" data-testid="lesson-preview">
                <div className="grid min-w-0 content-start gap-4">
                    <nav aria-label={__('You are here')} className="flex min-w-0 items-center gap-1 text-sm text-label-2">
                        {crumb && (
                            <>
                                <Link to={crumb.to} className="shrink-0 hover:text-label-1">{crumb.label}</Link>
                                <ChevronRight className="size-3.5 shrink-0 text-label-3" aria-hidden />
                            </>
                        )}
                        <button type="button" onClick={() => setCurrent(null)} className="truncate hover:text-label-1">{course.title}</button>
                    </nav>
                    <div>
                        <p className="text-xs font-medium text-label-3">{__('Lesson :n of :total', { n: index + 1, total: lessons.length })}</p>
                        <h1 className="text-2xl font-semibold tracking-tight">{lesson.title}</h1>
                    </div>
                    <LessonContent key={lesson.id} lesson={lesson} workspace={workspace} base={base} />
                    {(downloadable || lesson.resources?.length > 0) && (
                        <section className="grid gap-2 rounded-xl border border-stroke p-4">
                            <h2 className="font-sans text-sm font-semibold">{__('Resources')}</h2>
                            {downloadable && (
                                <a href={`${base}/course-files/${lesson.file.id}/content?download=1`} className="flex items-center gap-2 text-sm hover:underline">
                                    <Download className="size-4 text-label-2" />{lesson.file.name}<span className="text-xs text-label-3">{fileSize(lesson.file.size)}</span>
                                </a>
                            )}
                            {lesson.resources?.map((resource) => (
                                <a key={resource.id} href={`${base}/course-files/${resource.file.id}/content`} className="flex items-center gap-2 text-sm hover:underline">
                                    <Paperclip className="size-4 text-label-2" />{resource.file.name}<span className="text-xs text-label-3">{fileSize(resource.file.size)}</span>
                                </a>
                            ))}
                        </section>
                    )}
                    <div className="flex items-center justify-between gap-3 border-t border-hairline pt-4">
                        {index > 0
                            ? <Button variant="ghost" onClick={() => go(index - 1)}><ChevronLeft />{__('Previous lesson')}</Button>
                            : <span />}
                        {last
                            ? <Button variant="outline" onClick={() => setCurrent(null)}>{__('Back to the course page')}</Button>
                            : (
                                <button
                                    type="button"
                                    onClick={() => go(index + 1)}
                                    className="group flex min-w-0 max-w-[60%] items-center gap-3 rounded-lg bg-primary px-4 py-2 text-left text-primary-foreground transition-colors duration-150 hover:bg-primary/90"
                                >
                                    <span className="grid min-w-0">
                                        <span className="text-xs opacity-80">{__('Next lesson')}</span>
                                        <span className="truncate text-sm font-medium">{lessons[index + 1].title}</span>
                                    </span>
                                    <ChevronRight className="size-4 shrink-0 transition-transform duration-150 group-hover:translate-x-0.5" />
                                </button>
                            )}
                    </div>
                </div>
                <Programme course={course} lessons={lessons} current={lesson.id} onOpen={setCurrent} />
            </div>
        </div>
    );
}
