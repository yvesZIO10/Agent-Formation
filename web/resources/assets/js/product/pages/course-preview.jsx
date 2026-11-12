import { Suspense, lazy, useState } from 'react';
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
export function CourseReader({ course, workspace, banner = null, startLabel, onStart, initial = null }) {
    const [current, setCurrent] = useState(initial);
    const base = `/api/workspaces/${workspace.id}`;
    const lessons = course.sections.flatMap((s) => s.lessons);
    const index = lessons.findIndex((l) => l.id === current);
    const lesson = index >= 0 ? lessons[index] : null;
    const go = (to) => setCurrent(lessons[to]?.id ?? null);
    const start = () => (onStart ? onStart(setCurrent) : go(0));

    // The page of the course, before the first lesson.
    if (!lesson) {
        return (
            <>
                {banner}
                <article className="grid gap-6" data-testid="course-preview">
                    <div className="grid gap-6 md:grid-cols-[1fr_20rem]">
                        <div className="grid content-start gap-3">
                            {course.category && <p className="text-sm text-label-2">{course.category.name}</p>}
                            <h1 className="text-3xl font-semibold tracking-tight">{course.title}</h1>
                            {course.subtitle && <p className="text-lg text-label-2">{course.subtitle}</p>}
                            <p className="flex flex-wrap items-center gap-2 text-sm text-label-2">
                                <Badge>{levelLabels()[course.level] ?? course.level}</Badge>
                                <span>{contents(course)}</span>
                                {course.software && <span>· {course.software.name}</span>}
                            </p>
                        </div>
                        <div className="relative aspect-video overflow-hidden rounded-lg bg-fill-2">
                            {course.poster_url
                                ? <img src={course.poster_url} alt="" className="size-full object-cover" />
                                : <GraduationCap className="absolute inset-0 m-auto size-10 text-label-3" aria-hidden />}
                        </div>
                    </div>
                    <div>
                        <Button disabled={lessons.length === 0} onClick={start}>{startLabel ?? __('Start the course')}</Button>
                    </div>
                    {course.objectives.length > 0 && (
                        <section className="rounded-lg border border-stroke p-5">
                            <h2 className="mb-3 font-sans text-base font-semibold">{__('What you will learn')}</h2>
                            <ul className="grid gap-2 sm:grid-cols-2">
                                {course.objectives.map((line) => <li key={line} className="flex gap-2 text-sm"><Check className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />{line}</li>)}
                            </ul>
                        </section>
                    )}
                    {course.description && (
                        <section>
                            <h2 className="mb-2 font-sans text-base font-semibold">{__('About this course')}</h2>
                            <p className="whitespace-pre-line text-sm text-label-2">{course.description}</p>
                        </section>
                    )}
                    {course.requirements.length > 0 && (
                        <section>
                            <h2 className="mb-2 font-sans text-base font-semibold">{__('Prerequisites')}</h2>
                            <ul className="list-disc pl-5 text-sm text-label-2">{course.requirements.map((line) => <li key={line}>{line}</li>)}</ul>
                        </section>
                    )}
                    <section>
                        <h2 className="mb-2 font-sans text-base font-semibold">{__('Programme')}</h2>
                        <div className="divide-y divide-hairline rounded-lg border border-stroke">
                            {course.sections.map((section) => (
                                <div key={section.id} className="p-4">
                                    <h3 className="mb-2 font-sans text-sm font-semibold">{section.title}</h3>
                                    <ul className="grid gap-1">
                                        {section.lessons.map((one) => {
                                            const Icon = icons[one.type] ?? FileText;
                                            return (
                                                <li key={one.id}>
                                                    <button type="button" onClick={() => setCurrent(one.id)} className="flex w-full items-center gap-2 rounded-md px-2 py-1 text-left text-sm hover:bg-fill-1">
                                                        <Icon className="size-4 shrink-0 text-label-2" aria-hidden />
                                                        <span className="flex-1">{one.title}</span>
                                                        {one.duration_ms ? <span className="text-xs text-label-3">{duration(one.duration_ms)}</span> : null}
                                                    </button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </div>
                            ))}
                        </div>
                    </section>
                </article>
            </>
        );
    }

    // A lesson: its content, the programme beside it, the one before and after.
    const downloadable = lesson.downloadable && lesson.file;
    return (
        <>
            {banner}
            <div className="grid gap-6 lg:grid-cols-[1fr_18rem]" data-testid="lesson-preview">
                <div className="grid min-w-0 content-start gap-4">
                    <button type="button" onClick={() => setCurrent(null)} className="flex items-center gap-1 justify-self-start text-sm text-label-2 hover:text-label-1">
                        <ArrowLeft className="size-4" />{course.title}
                    </button>
                    <h1 className="text-2xl font-semibold tracking-tight">{lesson.title}</h1>
                    <LessonContent key={lesson.id} lesson={lesson} workspace={workspace} base={base} />
                    {(downloadable || lesson.resources?.length > 0) && (
                        <section className="grid gap-2 rounded-lg border border-stroke p-4">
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
                    <div className="flex justify-between gap-2">
                        <Button variant="outline" disabled={index === 0} onClick={() => go(index - 1)}><ChevronLeft />{__('Previous lesson')}</Button>
                        <Button disabled={index === lessons.length - 1} onClick={() => go(index + 1)}>{__('Next lesson')}<ChevronRight /></Button>
                    </div>
                </div>
                <nav aria-label={__('Programme')} className="grid content-start gap-3 rounded-lg border border-stroke p-3">
                    {course.sections.map((section) => (
                        <div key={section.id}>
                            <h2 className="mb-1 px-2 font-sans text-xs font-semibold uppercase tracking-wide text-label-3">{section.title}</h2>
                            <ul className="grid gap-0.5">
                                {section.lessons.map((one) => {
                                    const Icon = icons[one.type] ?? FileText;
                                    return (
                                        <li key={one.id}>
                                            <button
                                                type="button"
                                                aria-current={one.id === lesson.id ? 'step' : undefined}
                                                onClick={() => setCurrent(one.id)}
                                                className={cn('flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm', one.id === lesson.id ? 'bg-fill-2 text-label-1' : 'text-label-2 hover:bg-fill-1')}
                                            >
                                                <Icon className="size-4 shrink-0" aria-hidden />
                                                <span className="min-w-0 flex-1 truncate">{one.title}</span>
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ))}
                </nav>
            </div>
        </>
    );
}
