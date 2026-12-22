import { Suspense, lazy, useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { IconAlertTriangle as AlertTriangle, IconArrowLeft as ArrowLeft, IconAward as Award, IconBook as BookOpen, IconCalendar as Calendar, IconCheck as Check, IconCircleCheck as CheckCircle2, IconChevronLeft as ChevronLeft, IconChevronRight as ChevronRight, IconMovie as Clapperboard, IconClock as Clock, IconDownload as Download, IconExternalLink as ExternalLink, IconEye as Eye, IconFile as File, IconFileText as FileText, IconVideo as FileVideo, IconSchool as GraduationCap, IconHeadphones as Headphones, IconLink as Link2, IconChecklist as ListChecks, IconListNumbers as ListOrdered, IconPlaylist as ListVideo, IconLock as Lock, IconArrowsMaximize as Maximize2, IconMessage as MessageSquare, IconMicrophone as Mic, IconArrowsMinimize as Minimize2, IconClick as MousePointerClick, IconPaperclip as Paperclip, IconRadio as Radio, IconSparkles as Sparkles, IconNote as StickyNote, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { Forbidden, LoadError, Loading } from '../common';
import { FadeScrollView } from '../components/ui/Surfaces';
import { api, canSeeTeams, cn, humanError, instantOf, useResource } from '../lib';
import { UnfoldSidebar, useSession } from '../shell';
import { Button } from '../ui/button';
import { ChatHeader } from '../ui/chat-primitives';
import { IconButton } from '../ui/icon-button';
import { Alert, Badge, badgeLink } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';
import { fileSize } from '../course-files';
import { contents } from './courses';
import { duration } from './library';
import { AudioFile } from '../media/VideoFile.jsx';
import { CourseAnnouncements } from './announcements';
import { CourseReviews, RatingLine } from './reviews';
import { LessonNotes } from './lesson-notes';
import { LessonQuestions } from './questions';
import { QuizPlayer, previewQuiz } from './quiz-player';
import { RoleplayPlayer } from './roleplay-player';
import { SimulationPlayer } from './simulation-player';
import { DeltaRecertificationBanner, FreshnessBadge } from './course-versions';
import { LearnerChat } from './assistant';

const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));
const LessonChapters = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.LessonChapters })));
const LessonGuide = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.LessonGuide })));
const VideoFile = lazy(() => import('../media/VideoFile.jsx').then((m) => ({ default: m.VideoFile })));
const PdfViewer = lazy(() => import('../media/PdfViewer.jsx').then((m) => ({ default: m.PdfViewer })));

const icons = { tutorial: FileVideo, simulation: MousePointerClick, text: FileText, link: Link2, video: Clapperboard, audio: Headphones, document: File, quiz: ListChecks, roleplay: Mic, webinar: Radio, planned: Clock };

/** What a lesson is, in the words of who learns. */
const kinds = () => ({ tutorial: __('Video'), simulation: __('Interactive simulation'), video: __('Video'), audio: __('Audio'), document: __('PDF'), text: __('Reading'), link: __('Link'), quiz: __('Quiz'), roleplay: __('Oral roleplay'), webinar: __('Live webinar'), planned: __('À produire') });

/** « 3 lessons · 12 min », for a section. */
function sectionLine(lessons) {
    const total = lessons.reduce((sum, l) => sum + (l.duration_ms || 0), 0);
    const count = lessons.length === 1 ? __('1 lesson') : __(':count lessons', { count: lessons.length });
    return total ? `${count} · ${duration(total)}` : count;
}

/** What a lesson is: a link that plays a video is a video. */
const kindOf = (lesson) => (lesson.type === 'link' && lesson.embed ? __('Video') : kinds()[lesson.type] ?? '');
const iconOf = (lesson) => (lesson.type === 'link' && lesson.embed ? Clapperboard : icons[lesson.type] ?? FileText);

/** Numbered lessons under their section, what each is and how long it lasts, the one open marked. */
export function Sections({ course, lessons, current, onOpen, progress = {} }) {
    return course.sections.map((section, s) => (
        <section key={section.id} className={cn('py-2', s > 0 && 'border-t border-[var(--ds-border-divider)]')}>
            <div className="px-4 pb-1">
                <h3 className="font-sans text-[13px] font-semibold text-[var(--ds-text-primary)]">{section.title}</h3>
                <p className="text-xs text-[var(--ds-text-muted)]">{sectionLine(section.lessons)}</p>
            </div>
            <ol>
                {section.lessons.map((one) => {
                    const label = kindOf(one);
                    const redundant = one.title?.trim().localeCompare(label, undefined, { sensitivity: 'accent' }) === 0;
                    const Icon = iconOf(one);
                    const open = one.id === current;
                    return (
                        <li key={one.id}>
                            <Tooltip label={one.locked ? closedTitle(course) : null} side="left">
                                <button
                                    type="button"
                                    aria-current={open ? 'step' : undefined}
                                    onClick={() => onOpen(one.id)}
                                    disabled={one.locked}
                                    className={cn(
                                        'relative flex w-full items-start gap-3 px-4 py-2 text-left transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-60',
                                        open ? 'bg-[var(--ds-fill-nav-active)] before:absolute before:inset-y-0 before:left-0 before:w-[3px] before:bg-[var(--ds-brand)]' : 'hover:bg-[var(--ds-fill-ghost-hover)] disabled:hover:bg-transparent',
                                    )}
                                >
                                {one.locked && <Lock className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-label={__('Locked')} />}
                                {!one.locked && (progress?.[one.id]?.completed
                                    ? <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-label={__('Lesson completed')} />
                                    : (
                                        <span className={cn('w-4 shrink-0 pt-px text-right text-xs tabular-nums', open ? 'font-semibold text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>
                                            {lessons.findIndex((l) => l.id === one.id) + 1}
                                        </span>
                                    ))}
                                <span className="grid min-w-0 flex-1 gap-0.5">
                                    <span className={cn('line-clamp-2 text-sm leading-5 text-[var(--ds-text-primary)]', open && 'font-medium')}>{one.title}</span>
                                    {(!redundant || one.duration_ms > 0 || (course.on_sale && !one.locked)) && (
                                        <span className="flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                            <Icon className="size-3.5" stroke={1.5} aria-hidden />
                                            {!redundant && label}
                                            {one.duration_ms ? <span>· {duration(one.duration_ms)}</span> : null}
                                            {course.on_sale && !one.locked && <span className="inline-flex items-center gap-1 font-medium text-[var(--ds-brand)]">· <Eye className="size-3" aria-hidden />{__('Open to all')}</span>}
                                        </span>
                                    )}
                                </span>
                            </button>
                            </Tooltip>
                        </li>
                    );
                })}
            </ol>
        </section>
    ));
}

/** Why a lesson cannot be opened yet: the lesson before, or, on the market place, the purchase. */
const closedTitle = (course) => (course.on_sale ? __('Opens once the course is bought.') : __('Opens once the lesson before is finished.'));

/** The programme beside a lesson: it stays in view while the lesson scrolls, the open lesson in sight. */
function Programme({ course, lessons, current, onOpen, progress, embedded = false }) {
    const list = useRef(null);
    useEffect(() => {
        list.current?.querySelector('[aria-current="step"]')?.scrollIntoView({ block: 'nearest' });
    }, [current]);
    if (embedded) {
        return (
            <nav aria-label={__('Programme')} className="flex min-h-0 flex-1 flex-col">
                <div className="px-4 pt-3 pb-2">
                    <h2 className="font-sans text-sm font-semibold">{__('Course content')}</h2>
                    <p className="text-xs text-[var(--ds-text-muted)]">{sectionLine(lessons)}</p>
                    {progress && <Done lessons={lessons} progress={progress} />}
                </div>
                <FadeScrollView ref={list} surfaceColor="var(--ds-surface-1)" containerClassName="min-h-0 flex-1">
                    <Sections course={course} lessons={lessons} current={current} onOpen={onOpen} progress={progress} />
                </FadeScrollView>
            </nav>
        );
    }
    return (
        <nav aria-label={__('Programme')} className="self-start overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] shadow-[var(--ds-shadow-card-flat)] lg:sticky lg:top-20">
            <div className="px-4 pt-3.5 pb-2">
                <h2 className="font-sans text-sm font-semibold">{__('Course content')}</h2>
                <p className="text-xs text-[var(--ds-text-muted)]">{sectionLine(lessons)}</p>
                {progress && <Done lessons={lessons} progress={progress} />}
            </div>
            <FadeScrollView ref={list} surfaceColor="var(--ds-surface-1)" className="max-h-[calc(100dvh-11rem)]">
                <Sections course={course} lessons={lessons} current={current} onOpen={onOpen} progress={progress} />
            </FadeScrollView>
        </nav>
    );
}

/** « 2 of 5 lessons completed », and its bar. */
function Done({ lessons, progress }) {
    const done = lessons.filter((l) => progress[l.id]?.completed).length;
    return (
        <div className="mt-2 grid gap-1" data-testid="course-progress">
            <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                <div className="h-full rounded-full bg-[var(--ds-brand)] transition-[width] duration-300" style={{ width: `${lessons.length ? (100 * done) / lessons.length : 0}%` }} />
            </div>
            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Completed: :done of :total', { done, total: lessons.length })}</p>
        </div>
    );
}

/** A lesson that plays: finished by watching it, not by a button, when its length is known. */
const plays = (lesson) => ['tutorial', 'video', 'audio'].includes(lesson.type) && lesson.duration_ms > 0;

const levelLabels = () => ({ all: __('All levels'), beginner: __('Beginner'), intermediate: __('Intermediate'), advanced: __('Advanced') });

/** Live webinar & chaptered replay view inside an E-Learning lesson (Lot 10, PR 4). */
function WebinarLessonView({ lesson, courseId, base, onCourseUpdated, preview = false, onSale = false }) {
    const wb = lesson.webinar;
    const [busy, setBusy] = useState(false);
    const [livePath, setLivePath] = useState(null);

    if (!wb) {
        return (
            <div className="rounded-xl border border-[var(--ds-border)] p-6 text-sm text-[var(--ds-text-secondary)]">
                {__('This webinar is no longer available.')}
            </div>
        );
    }

    const isOnboarding = (wb.agent_mode || 'sales') === 'onboarding';
    const onboardingSteps = Array.isArray(wb.onboarding_steps) ? wb.onboarding_steps : [];
    const canJoinLive = ['scheduled', 'live'].includes(wb.status) || (wb.status === 'ended' && wb.schedule_mode !== 'fixed');
    const replay = wb.has_replay && wb.replay ? wb.replay : null;
    const chapters = replay?.chapters?.length ? replay.chapters : (wb.agenda || []);

    const joinLive = async () => {
        if (onSale) {
            return;
        }
        setBusy(true);
        try {
            const res = await api('POST', `${base}/catalogue/${courseId}/lessons/${lesson.id}/webinar/register`);
            if (res.course) {
                onCourseUpdated?.(res.course);
            }
            const nextPath = res.data?.live_path;
            if (nextPath) {
                setLivePath(nextPath);
                toast.success(isOnboarding ? __('Guided session ready.') : __('You are registered for the live webinar.'));
                window.open(nextPath, '_blank', 'noopener,noreferrer');
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const statusBadge = {
        draft: { label: __('Draft'), variant: 'default' },
        scheduled: { label: __('Scheduled'), variant: 'warning' },
        live: { label: isOnboarding ? __('Guided onboarding') : __('Live'), variant: 'success' },
        ended: { label: __('Replay available'), variant: 'outline' },
        archived: { label: __('Archived'), variant: 'default' },
    }[wb.status] ?? { label: wb.status, variant: 'default' };

    return (
        <div className="grid gap-5" data-testid="webinar-lesson">
            <section className="grid gap-4 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-5">
                <div className="flex flex-wrap items-center gap-2">
                    <Badge variant={statusBadge.variant}>
                        <Radio className="size-3" aria-hidden />
                        {statusBadge.label}
                    </Badge>
                    {wb.starts_at && (
                        <span className="inline-flex items-center gap-1 text-xs text-[var(--ds-text-secondary)]">
                            <Calendar className="size-3.5" aria-hidden />
                            {instantOf(wb.starts_at)}
                        </span>
                    )}
                    {!wb.starts_at && wb.schedule_mode !== 'fixed' && (
                        <span className="text-xs text-[var(--ds-text-secondary)]">{__('On demand')}</span>
                    )}
                    <span className="text-xs text-[var(--ds-text-muted)]">· {wb.duration_min} min</span>
                    {isOnboarding && wb.agent_name && (
                        <span className="text-xs text-[var(--ds-text-secondary)]">· {__('Instructor: :name', { name: wb.agent_name })}</span>
                    )}
                    {isOnboarding && wb.auto_complete_lesson && (
                        <Badge variant="outline">{__('Auto-completed at end of session')}</Badge>
                    )}
                    {wb.registered && !isOnboarding && <Badge variant="success">{__('Registered')}</Badge>}
                </div>

                {wb.subtitle && <p className="text-base font-medium text-[var(--ds-text-primary)]">{wb.subtitle}</p>}
                {wb.description && <p className="whitespace-pre-line text-sm text-[var(--ds-text-secondary)]">{wb.description}</p>}

                {isOnboarding && onboardingSteps.length > 0 && (
                    <ol className="grid gap-1.5 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5 text-sm">
                        {onboardingSteps.map((st, idx) => (
                            <li key={st.id || idx} className="flex items-center gap-2 text-[var(--ds-text-secondary)]">
                                <span className="grid size-5 shrink-0 place-items-center rounded-full bg-[var(--ds-surface-1)] text-[12px] font-semibold text-[var(--ds-text-secondary)] ring-1 ring-[var(--ds-border-divider)]">
                                    {idx + 1}
                                </span>
                                <span className="min-w-0 flex-1 text-[var(--ds-text-primary)]">{st.title}</span>
                                {st.actor === 'user' && (
                                    <Badge variant="outline" className="text-[12px]">{__('Hands-on')}</Badge>
                                )}
                            </li>
                        ))}
                    </ol>
                )}

                {canJoinLive && (
                    <div className="flex flex-wrap items-center gap-3 pt-1">
                        {onSale
                            ? <p className="text-xs text-[var(--ds-text-secondary)]">{__('Buy this course to join the live sessions.')}</p>
                            : preview
                                ? <p className="text-xs text-[var(--ds-text-secondary)]">{isOnboarding ? __('In the catalogue, employees click here to start the live guided onboarding session.') : __('In the catalogue, learners click here to register in one click and enter the live AI webinar room.')}</p>
                                : (
                                    <>
                                        <Button busy={busy} onClick={joinLive} data-testid="lms-webinar-join">
                                            <Radio className="size-4" aria-hidden />
                                            {isOnboarding
                                                ? __('Start guided session with :agent', { agent: wb.agent_name || 'Alex' })
                                                : (wb.registered ? __('Enter the live AI room') : __('Register and enter live room'))}
                                        </Button>
                                        {livePath && (
                                            <a href={livePath} target="_blank" rel="noopener noreferrer" className={badgeLink}>
                                                <ExternalLink className="size-3" aria-hidden />{__('Open live room')}
                                            </a>
                                        )}
                                    </>
                                )}
                    </div>
                )}
            </section>

            {chapters.length > 0 && (
                <section className="grid gap-3 rounded-xl border border-[var(--ds-border)] p-5">
                    <h2 className="font-sans text-base font-semibold">
                        {replay ? __('Chaptered replay') : __('Webinar agenda')}
                    </h2>
                    <ol className="grid gap-3">
                        {chapters.map((ch, idx) => (
                            <li key={`${ch.position ?? idx}-${ch.title}`} className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                                <div className="flex items-baseline justify-between gap-2">
                                    <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{idx + 1}. {ch.title}</p>
                                    {ch.duration_sec > 0 && <span className="text-xs text-[var(--ds-text-muted)]">{Math.max(1, Math.round(ch.duration_sec / 60))} min</span>}
                                </div>
                                {ch.heading && <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{ch.heading}</p>}
                                {Array.isArray(ch.bullets) && ch.bullets.length > 0 && (
                                    <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-[var(--ds-text-secondary)]">
                                        {ch.bullets.map((b, bIdx) => <li key={bIdx}>{b}</li>)}
                                    </ul>
                                )}
                                {ch.highlight && <p className="mt-2 text-xs font-medium text-[var(--ds-brand)]">{ch.highlight}</p>}
                            </li>
                        ))}
                    </ol>
                </section>
            )}

            {replay?.qa?.length > 0 && (
                <section className="grid gap-3 rounded-xl border border-[var(--ds-border)] p-5" data-testid="webinar-replay-qa">
                    <h2 className="flex items-center gap-2 font-sans text-base font-semibold">
                        <MessageSquare className="size-4 text-[var(--ds-brand)]" aria-hidden />
                        {__('Live Q&A summary')}
                    </h2>
                    <div className="grid gap-3">
                        {replay.qa.map((item, idx) => (
                            <div key={idx} className="grid gap-1.5 rounded-lg border border-[var(--ds-border-divider)] p-3.5 text-sm">
                                <p className="font-medium text-[var(--ds-text-primary)]">
                                    <span className="text-[var(--ds-brand)]">{__('Q:')}</span> {item.question}
                                </p>
                                {item.answer && (
                                    <p className="whitespace-pre-line text-[var(--ds-text-secondary)]">
                                        <span className="font-medium text-[var(--ds-text-primary)]">{__('A:')}</span> {item.answer}
                                    </p>
                                )}
                            </div>
                        ))}
                    </div>
                </section>
            )}

            {replay?.polls?.length > 0 && (
                <section className="grid gap-3 rounded-xl border border-[var(--ds-border)] p-5">
                    <h2 className="font-sans text-base font-semibold">{__('Poll results')}</h2>
                    <div className="grid gap-3">
                        {replay.polls.map((poll) => (
                            <div key={poll.slide_id} className="grid gap-2 rounded-lg border border-[var(--ds-border-divider)] p-3.5 text-sm">
                                <p className="font-medium text-[var(--ds-text-primary)]">{poll.question}</p>
                                <div className="grid gap-1.5">
                                    {(poll.options || []).map((opt) => {
                                        const pct = poll.total_votes > 0 ? Math.round((opt.votes / poll.total_votes) * 100) : 0;
                                        return (
                                            <div key={opt.index} className="grid gap-1">
                                                <div className="flex justify-between text-xs text-[var(--ds-text-secondary)]">
                                                    <span>{opt.label}</span>
                                                    <span className="tabular-nums">{opt.votes} ({pct}%)</span>
                                                </div>
                                                <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                                    <div className="h-full rounded-full bg-[var(--ds-brand)]" style={{ width: `${pct}%` }} />
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        ))}
                    </div>
                </section>
            )}

            {wb.cta?.url && (
                <section className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/5 p-4">
                    <div className="grid gap-0.5">
                        <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{wb.cta.label || __('Next step')}</p>
                        {wb.cta.description && <p className="text-xs text-[var(--ds-text-secondary)]">{wb.cta.description}</p>}
                    </div>
                    <Button asChild size="sm">
                        <a href={wb.cta.url} target="_blank" rel="noopener noreferrer">
                            {wb.cta.label || __('Continue')}<ExternalLink className="size-3.5" aria-hidden />
                        </a>
                    </Button>
                </section>
            )}
        </div>
    );
}

/** Interactive embedded video player (YouTube, Vimeo, Loom) with clickable chapter timestamps & optional notes. */
function ChapteredVideoEmbed({ lesson }) {
    const chapters = Array.isArray(lesson.chapters) ? lesson.chapters : [];
    const [activeStart, setActiveStart] = useState(null);

    useEffect(() => {
        setActiveStart(null);
    }, [lesson.id, lesson.embed?.url]);

    const embedSrc = (() => {
        const base = lesson.embed?.url || '';
        if (!base) return '';
        const kind = lesson.embed?.kind;
        if (activeStart === null) {
            return kind === 'youtube' ? `${base}?rel=0` : base;
        }
        if (kind === 'youtube') {
            return `${base}?start=${activeStart}&autoplay=1&rel=0`;
        }
        if (kind === 'vimeo') {
            return `${base}?autoplay=1#t=${activeStart}s`;
        }
        if (kind === 'loom') {
            return `${base}?t=${activeStart}`;
        }
        return base;
    })();

    const extraNotes = (() => {
        const raw = (lesson.body || '').trim();
        if (!raw) return '';
        if (chapters.length === 0) return raw;
        const lines = raw.split(/\r?\n/);
        const kept = lines.filter((line) => {
            const t = line.trim();
            if (/^#{1,4}\s+chapitres?\s*$/i.test(t)) return false;
            if (/^(?:[-•*]\s*)?`?[\[(]?\d{1,2}:\d{2}(?::\d{2})?[\])]?`?\s*(?:[-–—:|]\s*)?.+$/.test(t)) return false;
            return true;
        });
        return kept.join('\n').trim();
    })();

    return (
        <div className="grid gap-4" data-testid="chaptered-video-embed">
            <iframe
                key={`${lesson.id}-${activeStart ?? 'init'}`}
                src={embedSrc}
                title={lesson.title}
                allow="autoplay; encrypted-media; fullscreen; picture-in-picture"
                allowFullScreen
                className="aspect-video w-full rounded-[var(--ds-radius-card)] border-0 bg-[var(--ds-surface-0)] shadow-[var(--ds-shadow-card-flat)]"
            />
            {chapters.length > 0 && (
                <div className="grid gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3.5" data-testid="embed-chapter-list">
                    <div className="flex items-center justify-between gap-2 px-1">
                        <span className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-secondary)]">
                            <ListVideo className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                            {__('Chapters')}
                        </span>
                        <span className="text-[12px] text-[var(--ds-text-muted)]">
                            {__('Click a timestamp to jump straight to that moment')}
                        </span>
                    </div>
                    <div className="grid gap-1">
                        {chapters.map((ch) => {
                            const selected = activeStart === ch.start_s;
                            return (
                                <button
                                    key={`${ch.start_s}-${ch.title}`}
                                    type="button"
                                    onClick={() => setActiveStart(ch.start_s)}
                                    data-testid={`embed-chapter-${ch.start_s}`}
                                    className={cn(
                                        'flex w-full items-start gap-3 rounded-lg px-2.5 py-2 text-left text-sm transition-colors duration-150',
                                        selected
                                            ? 'bg-[var(--ds-brand)]/10 text-[var(--ds-text-primary)]'
                                            : 'hover:bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <span className={cn(
                                        'mt-0.5 shrink-0 rounded-md px-1.5 py-0.5 font-mono text-[12px] font-medium tabular-nums',
                                        selected ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-secondary)]',
                                    )}>
                                        {ch.label}
                                    </span>
                                    <span className="min-w-0 flex-1 grid gap-0.5">
                                        <span className="font-medium leading-snug">{ch.title}</span>
                                        {ch.description && (
                                            <span className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">{ch.description}</span>
                                        )}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}
            {extraNotes && (
                <div
                    className="prose-thread max-w-none"
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(extraNotes) }}
                />
            )}
        </div>
    );
}

/** What a lesson shows, as the learner will see it. */
// A standalone handout can include its own heading. The reader already renders the lesson title.
function lessonText({ title, body = '' }) {
    const source = body || '';
    const heading = source.match(/^\s*#\s+([^\r\n]+)(?:\r?\n|$)/);
    if (!heading || !title) return source;
    const text = heading[1].trim();
    if (text === title.trim()) return source.slice(heading[0].length);
    const prefix = title.trim() + ' — ';
    if (!text.startsWith(prefix)) return source;
    return '## ' + text.slice(prefix.length) + '\n\n' + source.slice(heading[0].length);
}

function LessonContent({ lesson, courseId, workspace, base, startAt = 0, onTime, quizOf, onCourseUpdated, preview = false, onSale = false, onMediaState = null, onOpenSteps = null }) {
    const fileUrl = lesson.file ? `${base}/course-files/${lesson.file.id}/content` : null;
    switch (lesson.type) {
        case 'tutorial':
            return lesson.video_id
                ? <Suspense fallback={<Loading />}><Player apiBase={base} mediaId={lesson.video_id} layout="lesson" startAt={startAt} onTime={onTime} onMediaState={onMediaState} onOpenSteps={onOpenSteps} /></Suspense>
                : null;
        case 'video':
            return lesson.file?.status === 'ready'
                ? <Suspense fallback={<Loading />}><VideoFile master={`${base}/course-files/${lesson.file.id}/hls/master`} poster={lesson.poster_url} startAt={startAt} onTime={onTime} /></Suspense>
                : <p className="rounded-md bg-[var(--ds-fill-ghost-hover)] px-4 py-10 text-center text-sm text-[var(--ds-text-secondary)]">{__('This video is still being prepared.')}</p>;
        case 'audio':
            return <AudioFile src={fileUrl} startAt={startAt} onTime={onTime} />;
        case 'document':
            return (
                <Suspense fallback={<Loading rows={4} />}>
                    <PdfViewer
                        src={fileUrl}
                        title={lesson.title}
                        downloadUrl={lesson.downloadable && lesson.file ? `${fileUrl}?download=1` : null}
                    />
                </Suspense>
            );
        case 'text':
            return (
                <div
                    className="prose-thread max-w-none"
                    // The Markdown is sanitised by markdownToHtml, as in the thread.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(lessonText(lesson)) }}
                />
            );
        case 'link':
            if (lesson.embed?.url) {
                return <ChapteredVideoEmbed lesson={lesson} />;
            }
            return (
                <div className="grid gap-2">
                    <iframe
                        src={lesson.url}
                        title={lesson.title}
                        sandbox="allow-scripts allow-same-origin allow-popups allow-forms"
                        referrerPolicy="no-referrer"
                        className="h-[70dvh] w-full rounded-[var(--ds-radius-base)] border border-[var(--ds-border)] bg-[var(--ds-surface-2)]"
                    />
                    <a href={lesson.url} target="_blank" rel="noopener noreferrer" className={cn(badgeLink, 'justify-self-start')}>
                        <ExternalLink className="size-3" />{__('If the page stays blank, open it in a new tab')}
                    </a>
                </div>
            );
        case 'quiz':
            return <QuizPlayer quizOf={quizOf} lessonId={lesson.id} />;
        case 'simulation':
            return <SimulationPlayer lesson={lesson} courseId={courseId} base={base} onCourseUpdated={onCourseUpdated} preview={preview} />;
        case 'roleplay':
            return <RoleplayPlayer lesson={lesson} courseId={courseId} base={base} preview={preview} onCourseUpdated={onCourseUpdated} />;
        case 'webinar':
            return <WebinarLessonView lesson={lesson} courseId={courseId} base={base} onCourseUpdated={onCourseUpdated} preview={preview} onSale={onSale} />;
        case 'planned':
            return (
                <div className="grid gap-2 rounded-[var(--ds-radius-card)] border border-[color-mix(in_srgb,var(--ds-yellow)_35%,transparent)] bg-[var(--ds-yellow-bg)] p-6 text-sm">
                    <p className="flex items-center gap-2 font-medium text-[var(--ds-text-primary)]">
                        <Clock className="size-4 text-[var(--ds-yellow)]" stroke={1.5} aria-hidden />
                        {__('Leçon à produire')}
                    </p>
                    <p className="text-[var(--ds-text-secondary)]">{lesson.brief || __('Cette leçon fait partie du programme et reste à produire avant la publication.')}</p>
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
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/courses/${id}`) : null), `${workspace.id}:${id}:${allowed ? '1' : '0'}`);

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
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] px-4 py-2 text-sm" role="status">
            <span className="basis-full text-[var(--ds-text-secondary)] sm:flex-1">{__('Preview: the course as your employees will see it. Nothing is recorded.')}</span>
            <Button asChild variant="outline" size="sm"><Link to={`/app/courses/${data.data.id}`}><ArrowLeft />{__('Back to the builder')}</Link></Button>
        </div>
    );
    return <CourseReader course={data.data} workspace={workspace} split assistant={data.data.status === 'published'} banner={banner} quizOf={previewQuiz(`${base}/courses/${data.data.id}`)} />;
}

/**
 * When rendered outside the full-height AppShell split frame (e.g. marketplace purchases),
 * measures the rail's live distance from the top of the viewport so the docked chat ALWAYS fits
 * 100% inside the visible window regardless of page scroll.
 */
function useVisibleRailHeight(enabled, ref) {
    const [height, setHeight] = useState(null);
    useLayoutEffect(() => {
        if (!enabled) {
            setHeight(null);
            return undefined;
        }
        const update = () => {
            if (window.innerWidth < 1024 || !ref.current) {
                setHeight(null);
                return;
            }
            const top = Math.max(80, Math.round(ref.current.getBoundingClientRect().top));
            setHeight(Math.max(360, window.innerHeight - top - 16));
        };
        update();
        window.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        return () => {
            window.removeEventListener('scroll', update);
            window.removeEventListener('resize', update);
        };
    }, [enabled, ref]);
    return height;
}

const RAIL_WIDTH_KEY = 'course-assistant-rail-width-v1';
const RAIL_MIN_WIDTH = 340;
const RAIL_DEFAULT_WIDTH = 420;
const RAIL_MAX_HARD = 880;

/** Tracks lg+ breakpoint so resizable horizontal widths only apply in desktop side-by-side layout. */
function useIsDesktop() {
    const [desktop, setDesktop] = useState(() => (typeof window !== 'undefined' ? window.innerWidth >= 1024 : true));
    useEffect(() => {
        const mq = window.matchMedia('(min-width: 1024px)');
        const sync = () => setDesktop(mq.matches);
        sync();
        mq.addEventListener('change', sync);
        return () => mq.removeEventListener('change', sync);
    }, []);
    return desktop;
}

/**
 * Smooth pointer-driven horizontal resize for the docked Assistant chat panel:
 * drag the left divider to widen/narrow, double-click to reset, or click the header toggle.
 */
function useResizableRailWidth(containerRef) {
    const [width, setWidth] = useState(() => {
        try {
            const stored = Number(localStorage.getItem(RAIL_WIDTH_KEY));
            if (Number.isFinite(stored) && stored >= RAIL_MIN_WIDTH && stored <= RAIL_MAX_HARD) {
                return stored;
            }
        } catch {
            // Ignore storage errors.
        }
        return RAIL_DEFAULT_WIDTH;
    });
    const [resizing, setResizing] = useState(false);

    const maxAllowed = useCallback(() => {
        const containerWidth = containerRef.current?.clientWidth || window.innerWidth;
        return Math.min(
            RAIL_MAX_HARD,
            Math.max(RAIL_MIN_WIDTH, Math.min(Math.floor(containerWidth * 0.55), containerWidth - 460)),
        );
    }, [containerRef]);

    const persist = useCallback((next) => {
        try {
            localStorage.setItem(RAIL_WIDTH_KEY, String(next));
        } catch {
            // Ignore storage errors.
        }
    }, []);

    const clamp = useCallback((next) => Math.round(Math.min(maxAllowed(), Math.max(RAIL_MIN_WIDTH, next))), [maxAllowed]);

    // Re-clamp cleanly if the browser window shrinks.
    useEffect(() => {
        const onResize = () => setWidth((cur) => Math.min(maxAllowed(), Math.max(RAIL_MIN_WIDTH, cur)));
        window.addEventListener('resize', onResize);
        return () => window.removeEventListener('resize', onResize);
    }, [maxAllowed]);

    const startResize = useCallback((event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        const startX = event.clientX;
        const startWidth = width;
        let latest = startWidth;
        setResizing(true);
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';

        const onMove = (ev) => {
            latest = clamp(startWidth + (startX - ev.clientX));
            setWidth(latest);
        };
        const onUp = () => {
            setResizing(false);
            document.body.style.cursor = '';
            document.body.style.userSelect = '';
            persist(latest);
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
        };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    }, [clamp, persist, width]);

    const isWide = width >= 540;
    const toggleWide = useCallback(() => {
        setWidth((cur) => {
            const next = cur >= 540 ? RAIL_DEFAULT_WIDTH : clamp(Math.max(600, Math.floor((containerRef.current?.clientWidth || window.innerWidth) * 0.52)));
            persist(next);
            return next;
        });
    }, [clamp, containerRef, persist]);

    const resetWidth = useCallback(() => {
        setWidth(RAIL_DEFAULT_WIDTH);
        persist(RAIL_DEFAULT_WIDTH);
    }, [persist]);

    const stepWidth = useCallback((delta) => {
        setWidth((cur) => {
            const next = clamp(cur + delta);
            persist(next);
            return next;
        });
    }, [clamp, persist]);

    return { width, resizing, isWide, startResize, toggleWide, resetWidth, stepWidth };
}

/** Tactile vertical drag divider along the left edge of the docked chat panel. */
function RailResizeHandle({ resizing, onPointerDown, onDoubleClick, onStep }) {
    return (
        <Tooltip label={__('Drag to resize · Double-click to reset')} side="left" disabled={resizing}>
            <div
                role="separator"
                aria-orientation="vertical"
                aria-label={__('Resize assistant panel')}
                tabIndex={0}
                data-testid="assistant-rail-resize"
                onPointerDown={onPointerDown}
                onDoubleClick={onDoubleClick}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowLeft') {
                        e.preventDefault();
                        onStep(28);
                    } else if (e.key === 'ArrowRight') {
                        e.preventDefault();
                        onStep(-28);
                    } else if (e.key === 'Home') {
                        e.preventDefault();
                        onDoubleClick();
                    }
                }}
                className="group relative z-10 hidden w-2 -ml-1 shrink-0 cursor-col-resize select-none items-center justify-center focus-visible:outline-none lg:flex"
            >
                <span
                    className={cn(
                        'h-full w-px transition-all duration-150',
                        resizing ? 'w-[3px] bg-[var(--ds-brand)]' : 'bg-[var(--ds-border-divider)] group-hover:w-[3px] group-hover:bg-[var(--ds-brand)]/60 group-focus-visible:w-[3px] group-focus-visible:bg-[var(--ds-brand)]',
                    )}
                />
                <span
                    className={cn(
                        'pointer-events-none absolute top-1/2 flex h-10 w-1.5 -translate-y-1/2 flex-col items-center justify-center gap-1 rounded-full bg-[var(--ds-surface-popover)] shadow-[var(--ds-shadow-panel-sm)] transition-opacity duration-150',
                        resizing ? 'opacity-100 ring-1 ring-[var(--ds-brand)]' : 'opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100',
                    )}
                    aria-hidden
                >
                    <span className="size-0.5 rounded-full bg-[var(--ds-text-muted)]" />
                    <span className="size-0.5 rounded-full bg-[var(--ds-text-muted)]" />
                    <span className="size-0.5 rounded-full bg-[var(--ds-text-muted)]" />
                </span>
            </div>
        </Tooltip>
    );
}

/**
 * A course as a learner follows it: its page, then its lessons one after the
 * other. The preview records nothing; the catalogue hands `onStart`, which
 * enrolls and says where to begin.
 */
/** The moment a course is finished: said once, with where its certificate arrives. */
function Finished({ to }) {
    return (
        <section className="flex flex-wrap items-center gap-3 rounded-xl border border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/5 p-4" role="status" data-testid="course-finished">
            <Award className="size-6 shrink-0 text-[var(--ds-brand)]" aria-hidden />
            <div className="grid min-w-0 flex-1 gap-0.5">
                <p className="font-medium text-[var(--ds-text-primary)]">{__('Well done, you finished this course.')}</p>
                <p className="text-sm text-[var(--ds-text-secondary)]">{__('Your certificate arrives in a few moments.')}</p>
            </div>
            {to && <Link to={to} className={badgeLink}>{__('See my certificates')}</Link>}
        </section>
    );
}

export function CourseReader({ course, workspace, split = false, base = `/api/workspaces/${workspace?.id}`, community = true, assistant = false, assistantLink = undefined, banner = null, crumb = null, certificatesTo = '/app/certificates', startLabel, onStart, onCourseUpdated = null, onSelectLesson = null, initial = null, initialAt = null, question = null, onRecord, quizOf }) {
    const [current, setCurrent] = useState(initial);
    // A moment asked by a note or a question: the lesson opens there, its player started again.
    const [seek, setSeek] = useState(initial && initialAt !== null ? { lesson: initial, at: initialAt, n: 0 } : null);
    // Keep active lesson synchronized when deep-link query params change on the same course.
    useEffect(() => {
        if (initial !== undefined) {
            setCurrent(initial);
            if (initial && initialAt !== null) {
                setSeek((s) => ({ lesson: initial, at: initialAt, n: (s?.n ?? 0) + 1 }));
            }
        }
    }, [initial, initialAt]);
    // Unified Lesson Hub tab: keeps steps, written guide, questions, notes and resources in one stable frame.
    const [pane, setPane] = useState(question ? 'questions' : null);
    const [visitedPanes, setVisitedPanes] = useState(() => new Set(question ? ['questions'] : []));
    const [mediaState, setMediaState] = useState(null);
    const [questionCount, setQuestionCount] = useState(null);
    const [noteCount, setNoteCount] = useState(null);
    // Right docked panel beside the course & video (YouTube Gemini style): open by default when assistant is available.
    const [railOpen, setRailOpen] = useState(true);
    const [railTab, setRailTab] = useState('assistant');
    const at = useRef(0);
    const top = useRef(null);
    const splitRef = useRef(null);
    const railRef = useRef(null);
    const isDesktop = useIsDesktop();
    const {
        width: railWidth,
        resizing: railResizing,
        isWide: railWide,
        startResize: startRailResize,
        toggleWide: toggleRailWide,
        resetWidth: resetRailWidth,
        stepWidth: stepRailWidth,
    } = useResizableRailWidth(splitRef);
    const dynamicRailHeight = useVisibleRailHeight(!split && Boolean(assistant && workspace?.id) && railOpen, railRef);
    const lessons = course.sections.flatMap((s) => s.lessons);
    const index = lessons.findIndex((l) => l.id === current);
    const lesson = index >= 0 ? lessons[index] : null;
    const openLesson = useCallback((id) => {
        setCurrent(id ?? null);
        onSelectLesson?.(id ?? null);
    }, [onSelectLesson]);
    const go = (to) => openLesson(lessons[to]?.id ?? null);
    const start = () => (onStart ? onStart(openLesson) : go(0));
    const jump = (id, ms = 0) => {
        if (!id) {
            return;
        }
        setSeek((s) => ({ lesson: id, at: ms, n: (s?.n ?? 0) + 1 }));
        openLesson(id);
    };
    const handleMediaState = useCallback((next) => setMediaState(next), []);
    const openStepsTab = useCallback(() => {
        setPane('steps');
        setVisitedPanes((prev) => (prev.has('steps') ? prev : new Set([...prev, 'steps'])));
    }, []);
    const selectPane = useCallback((next) => {
        setPane(next);
        setVisitedPanes((prev) => (prev.has(next) ? prev : new Set([...prev, next])));
    }, []);
    // Another lesson, or the page of the course: read from its top, reset per-lesson video metadata.
    useEffect(() => {
        setMediaState(null);
        setQuestionCount(null);
        top.current?.scrollIntoView({ block: 'start' });
    }, [current]);
    // A lesson opened is where « Resume » leads.
    const told = useRef(0);
    useEffect(() => {
        told.current = 0;
        at.current = 0;
        // Only record progress when the lesson actually belongs to this course and is unlocked.
        if (lesson && !lesson.locked) {
            onRecord?.(lesson.id, {});
        }
    }, [lesson?.id, lesson?.locked]); // eslint-disable-line react-hooks/exhaustive-deps
    const progress = onRecord ? course.progress ?? {} : null;
    // Finished while reading, not already finished on opening: the moment is told.
    const wasDone = useRef(Boolean(course.completed));
    const [cheer, setCheer] = useState(false);
    useEffect(() => {
        if (onRecord && course.completed && !wasDone.current) {
            setCheer(true);
        }
        wasDone.current = Boolean(course.completed);
    }, [course.completed]); // eslint-disable-line react-hooks/exhaustive-deps
    const finished = cheer && <Finished to={certificatesTo} />;

    const showDockedAssistant = Boolean(assistant && workspace?.id);
    const railHeaderActions = (
        <>
            {isDesktop && (
                <IconButton
                    size="sm"
                    label={railWide ? __('Restore width') : __('Widen panel')}
                    onClick={toggleRailWide}
                    data-testid="toggle-assistant-rail-width"
                >
                    {railWide ? <Minimize2 /> : <Maximize2 />}
                </IconButton>
            )}
            <IconButton size="sm" label={__('Close panel')} onClick={() => setRailOpen(false)} data-testid="close-assistant-rail">
                <X />
            </IconButton>
        </>
    );

    // The page of the course, before the first lesson (with Assistant docked right beside it).
    if (!lesson) {
        const overviewBody = (
            <div ref={top} className={cn('@container', split ? 'mx-auto w-full max-w-5xl scroll-mt-6 px-4 py-5 sm:px-6 lg:py-7' : 'scroll-mt-20')}>
                {split && <UnfoldSidebar className="-mt-2 mb-3" />}
                {banner}
                {finished && <div className="mb-4">{finished}</div>}
                <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                    {crumb ? (
                        <Link to={crumb.to} className={badgeLink}>
                            <ArrowLeft className="size-3" />{crumb.label}
                        </Link>
                    ) : <span />}
                    {showDockedAssistant && !railOpen && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => { setRailTab('assistant'); setRailOpen(true); }}
                            data-testid="open-assistant-rail"
                        >
                            <Sparkles className="size-3.5 text-[var(--ds-brand)]" />{__('Ask the assistant')}
                        </Button>
                    )}
                </div>
                <article className="grid min-w-0 gap-8" data-testid="course-preview">
                    <header className="grid items-center gap-6 @[46rem]:grid-cols-[minmax(0,1fr)_18rem]">
                        <div className="grid min-w-0 content-start gap-3">
                            {course.category && <p className="text-sm font-medium text-[var(--ds-brand)]">{course.category.name}</p>}
                            <h1 className="break-words text-3xl font-semibold tracking-tight">{course.title}</h1>
                            {course.subtitle && <p className="break-words text-lg text-[var(--ds-text-secondary)]">{course.subtitle}</p>}
                            <p className="flex flex-wrap items-center gap-2 text-sm text-[var(--ds-text-secondary)]">
                                <Badge>{levelLabels()[course.level] ?? course.level}</Badge>
                                {course.status === 'draft' ? <Badge>{__('Draft')}</Badge>
                                    : course.status === 'archived' ? <Badge>{__('Archived')}</Badge>
                                    : course.freshness && <FreshnessBadge freshness={course.freshness} />}
                                {onRecord && course.completed && <Badge variant="success">{__('Course completed')}</Badge>}
                                <span>{contents(course)}</span>
                                {course.software && <span>· {course.software.name}</span>}
                                {course.rating && <a href="#avis" className="hover:text-[var(--ds-text-primary)]"><RatingLine rating={course.rating} /></a>}
                            </p>
                            <div className="grid justify-items-start gap-2 pt-2">
                                <Button size="lg" disabled={lessons.length === 0 || Boolean(course.waiting_for)} onClick={start}>{startLabel ?? __('Start the course')}</Button>
                                {course.waiting_for && (
                                    <p className="flex items-center gap-2 text-sm text-[var(--ds-text-secondary)]" data-testid="course-waiting">
                                        <Lock className="size-4 shrink-0" aria-hidden />
                                        {__('Opens once « :course » is finished, in your path.', { course: course.waiting_for })}
                                    </p>
                                )}
                            </div>
                        </div>
                        <div className="relative aspect-video min-w-0 overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-nav-active)]">
                            {course.poster_url
                                ? <img src={course.poster_url} alt="" className="size-full object-cover" />
                                : <GraduationCap className="absolute inset-0 m-auto size-10 text-[var(--ds-text-muted)]" aria-hidden />}
                        </div>
                    </header>
                    {onRecord && course.pending_delta && (
                        <DeltaRecertificationBanner delta={course.pending_delta} lessons={lessons} onOpenLesson={openLesson} />
                    )}
                    {course.objectives.length > 0 && (
                        <section className="rounded-xl border border-[var(--ds-border)] p-5">
                            <h2 className="mb-3 font-sans text-base font-semibold">{__('What you will learn')}</h2>
                            <ul className="grid gap-2 sm:grid-cols-2">
                                {course.objectives.map((line) => <li key={line} className="flex gap-2 text-sm"><Check className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />{line}</li>)}
                            </ul>
                        </section>
                    )}
                    {(course.pitch || course.description) && (
                        <section>
                            <h2 className="mb-2 font-sans text-base font-semibold">{__('About this course')}</h2>
                            {course.pitch
                                // The text of the shop window, in Markdown, sanitised by markdownToHtml.
                                // eslint-disable-next-line react/no-danger
                                ? <div className="prose-thread max-w-none text-sm" dangerouslySetInnerHTML={{ __html: markdownToHtml(course.pitch) }} />
                                : <p className="whitespace-pre-line text-sm leading-6 text-[var(--ds-text-secondary)]">{course.description}</p>}
                        </section>
                    )}
                    {course.requirements.length > 0 && (
                        <section>
                            <h2 className="mb-2 font-sans text-base font-semibold">{__('Prerequisites')}</h2>
                            <ul className="list-disc pl-5 text-sm text-[var(--ds-text-secondary)]">{course.requirements.map((line) => <li key={line}>{line}</li>)}</ul>
                        </section>
                    )}
                    {onRecord && community && <CourseAnnouncements path={`${base}/catalogue/${course.id}`} />}
                    <section id="programme" className="scroll-mt-6">
                        <h2 className="mb-1 font-sans text-base font-semibold">{__('Programme')}</h2>
                        <p className="mb-3 text-sm text-[var(--ds-text-muted)]">{sectionLine(lessons)}</p>
                        <div className="overflow-hidden rounded-xl border border-[var(--ds-border)]">
                            <Sections course={course} lessons={lessons} current={null} onOpen={openLesson} progress={progress ?? {}} />
                        </div>
                    </section>
                    {/* On the market place, the reviews of the buyers, read by anyone. */}
                    {(onRecord || course.on_sale) && <CourseReviews path={onRecord ? `${base}/catalogue/${course.id}` : base} readOnly={!onRecord} />}
                </article>
            </div>
        );

        const overviewRail = showDockedAssistant && railOpen ? (
            <aside
                ref={railRef}
                aria-label={__('Assistant')}
                style={split
                    ? (isDesktop ? { width: `${railWidth}px` } : undefined)
                    : (dynamicRailHeight ? { height: `${dynamicRailHeight}px` } : undefined)}
                className={cn(
                    'flex min-h-0 flex-col overflow-hidden bg-[var(--ds-surface-1)]',
                    split
                        ? 'h-[520px] shrink-0 border-t border-[var(--ds-border-divider)] lg:h-full lg:border-t-0'
                        : 'h-[540px] rounded-xl border border-[var(--ds-border)] lg:sticky lg:top-20',
                )}
                data-testid="course-assistant-rail"
            >
                <LearnerChat
                    workspace={workspace}
                    course={course}
                    onSource={(source) => jump(source.lesson, source.start_ms ?? 0)}
                    linkOf={assistantLink}
                    mode="docked"
                    headerRight={railHeaderActions}
                />
            </aside>
        ) : null;

        if (split) {
            return (
                <div ref={splitRef} className="subtle-scroll flex h-full min-h-0 flex-col overflow-y-auto lg:flex-row lg:overflow-hidden">
                    <div className="subtle-scroll min-w-0 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">{overviewBody}</div>
                    {overviewRail && (
                        <RailResizeHandle
                            resizing={railResizing}
                            onPointerDown={startRailResize}
                            onDoubleClick={resetRailWidth}
                            onStep={stepRailWidth}
                        />
                    )}
                    {overviewRail}
                </div>
            );
        }

        return (
            <div
                ref={splitRef}
                style={showDockedAssistant && railOpen && isDesktop ? { gridTemplateColumns: `minmax(0, 1fr) ${railWidth}px` } : undefined}
                className="grid grid-cols-1 items-start gap-6"
            >
                <div className="min-w-0">{overviewBody}</div>
                {overviewRail}
            </div>
        );
    }

    // A lesson: its content, ONE unified tabbed hub below it (Steps, Guide, Questions, Notes, Resources), and navigation.
    const downloadable = lesson.downloadable && lesson.file;
    const resourceCount = (downloadable ? 1 : 0) + (lesson.resources?.length || 0);
    const matchingMedia = lesson.type === 'tutorial' && mediaState?.mediaId === lesson.video_id ? mediaState : null;
    const expectSteps = Boolean(lesson.type === 'tutorial' && lesson.video_id && !lesson.locked && (!matchingMedia || matchingMedia.media?.chapters?.length > 0));
    const hasGuide = Boolean(matchingMedia?.media?.guide && !lesson.locked);
    const hasQuestions = Boolean(onRecord && !lesson.locked && community);
    const hasNotes = Boolean(onRecord && !lesson.locked);
    const hasResources = resourceCount > 0;

    const hubTabs = [
        ...(expectSteps ? [{ key: 'steps', label: __('Steps'), icon: ListVideo, count: matchingMedia?.media?.chapters?.length ?? null }] : []),
        ...(hasGuide ? [{ key: 'guide', label: __('Written guide'), icon: BookOpen, count: null }] : []),
        ...(hasQuestions ? [{ key: 'questions', label: __('Questions'), icon: MessageSquare, count: questionCount }] : []),
        ...(hasNotes ? [{ key: 'notes', label: __('My notes'), icon: StickyNote, count: noteCount }] : []),
        ...(hasResources ? [{ key: 'resources', label: __('Resources'), icon: Paperclip, count: resourceCount }] : []),
    ];
    const activePane = hubTabs.some((t) => t.key === pane) ? pane : (hubTabs[0]?.key ?? null);
    const showQuestionsMounted = hasQuestions && (activePane === 'questions' || visitedPanes.has('questions'));
    const showNotesMounted = hasNotes && (activePane === 'notes' || visitedPanes.has('notes'));
    const last = index === lessons.length - 1;
    const mine = progress?.[lesson.id];
    const pendingDelta = course.pending_delta && course.pending_delta.status === 'pending' ? course.pending_delta : null;
    const inPendingDelta = Boolean(pendingDelta && Array.isArray(pendingDelta.lesson_ids) && pendingDelta.lesson_ids.includes(lesson.id));
    const deltaLessonDone = Boolean(inPendingDelta && mine?.completed && Number(mine?.updated_at || 0) >= Number(pendingDelta.assigned_at || 0));
    // Played again from where it was left, unless it was left at its very end.
    const resumeAt = mine && !(lesson.duration_ms && mine.position_ms >= 0.95 * lesson.duration_ms) ? mine.position_ms : 0;
    const asked = seek?.lesson === lesson.id ? seek : null;
    const startAt = asked?.at ?? resumeAt;
    // Told every ten seconds, when it stops, and as soon as 90 % are reached.
    const onTime = onRecord && ((ms, now = false) => {
        at.current = ms;
        const due = !mine?.completed && lesson.duration_ms && ms >= 0.9 * lesson.duration_ms;
        if (now || due || Math.abs(ms - told.current) >= 10000) {
            told.current = ms;
            onRecord(lesson.id, { position_ms: Math.round(ms) });
        }
    });

    const railTabs = (
        <div role="tablist" aria-label={__('Side panel')} className="inline-flex items-center gap-0.5 rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5">
            <button
                type="button"
                role="tab"
                aria-selected={railTab === 'assistant'}
                onClick={() => setRailTab('assistant')}
                className={cn(
                    'inline-flex hit h-7 items-center gap-1.5 rounded-[var(--ds-radius-xs)] px-2.5 text-xs font-medium transition-colors',
                    railTab === 'assistant' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                )}
                data-testid="rail-tab-assistant"
            >
                <Sparkles className="size-3.5 text-[var(--ds-brand)]" stroke={1.5} aria-hidden />
                {__('Assistant')}
            </button>
            <button
                type="button"
                role="tab"
                aria-selected={railTab === 'programme'}
                onClick={() => setRailTab('programme')}
                className={cn(
                    'inline-flex hit h-7 items-center gap-1.5 rounded-[var(--ds-radius-xs)] px-2.5 text-xs font-medium transition-colors',
                    railTab === 'programme' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                )}
                data-testid="rail-tab-programme"
            >
                <ListOrdered className="size-3.5" stroke={1.5} aria-hidden />
                {__('Programme')}
            </button>
        </div>
    );

    const hasRightColumn = showDockedAssistant ? railOpen : true;

    const lessonColumn = (
        <div ref={top} className={cn('grid min-w-0 max-w-full content-start gap-4', split ? 'mx-auto w-full max-w-5xl scroll-mt-6 px-4 py-5 sm:px-6 lg:py-7' : 'scroll-mt-20')}>
            {split && <UnfoldSidebar className="-mt-2 mb-1" />}
            {banner}
            <div className="flex min-w-0 max-w-full flex-wrap items-center justify-between gap-2">
                <nav aria-label={__('You are here')} className="flex min-w-0 max-w-full flex-1 items-center gap-1 overflow-hidden text-sm text-[var(--ds-text-secondary)]">
                    {crumb && (
                        <>
                            <Link to={crumb.to} className="shrink-0 hover:text-[var(--ds-text-primary)]">{crumb.label}</Link>
                            <ChevronRight className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                        </>
                    )}
                    <button type="button" onClick={() => openLesson(null)} className="min-w-0 truncate text-left hover:text-[var(--ds-text-primary)]">{course.title}</button>
                </nav>
                {showDockedAssistant && !railOpen && (
                    <div className="flex items-center gap-1.5">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => { setRailTab('programme'); setRailOpen(true); }}
                        >
                            <ListOrdered className="size-3.5" />{__('Programme')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => { setRailTab('assistant'); setRailOpen(true); }}
                            data-testid="open-assistant-rail"
                        >
                            <Sparkles className="size-3.5 text-[var(--ds-brand)]" />{__('Ask the assistant')}
                        </Button>
                    </div>
                )}
            </div>
            <div className="min-w-0">
                <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Lesson :n of :total', { n: index + 1, total: lessons.length })}</p>
                <h1 className="break-words text-2xl font-semibold tracking-tight">{lesson.title}</h1>
            </div>
            {finished}
            {inPendingDelta && !deltaLessonDone && (
                <Alert variant="warning" className="min-w-0" data-testid="delta-lesson-banner">
                    <AlertTriangle className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                    <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                        {__('This lesson was updated in v:to. Complete it to validate your recertification.', { to: pendingDelta.to_version })}
                    </p>
                </Alert>
            )}
            {lesson.locked
                ? (
                    <div className="grid justify-items-start gap-3 rounded-xl border border-[var(--ds-border)] px-5 py-6" data-testid="lesson-locked">
                        <p className="flex items-center gap-2 font-medium"><Lock className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />{__('This lesson is still closed')}</p>
                        <p className="text-sm text-[var(--ds-text-secondary)]">
                            {course.on_sale
                                ? __('It opens once the course is bought. The lessons marked « Open to all » are read for free.')
                                : course.waiting_for
                                    ? __('Opens once « :course » is finished, in your path.', { course: course.waiting_for })
                                    : __('It opens once the lesson before is finished, and a quiz once it is passed.')}
                        </p>
                        {index > 0 && !course.waiting_for && !course.on_sale && <Button variant="outline" onClick={() => go(index - 1)}><ChevronLeft />{__('Back to the lesson before')}</Button>}
                    </div>
                )
                : <LessonContent key={`${lesson.id}:${asked?.n ?? 0}`} lesson={lesson} courseId={course.id} workspace={workspace} base={base} startAt={startAt} onTime={onTime || undefined} quizOf={quizOf} onCourseUpdated={onCourseUpdated} preview={!onRecord} onSale={Boolean(course.on_sale)} onMediaState={handleMediaState} onOpenSteps={openStepsTab} />}
            {progress && !lesson.locked && !plays(lesson) && lesson.type !== 'quiz' && lesson.type !== 'simulation' && lesson.type !== 'roleplay' && (
                inPendingDelta && !deltaLessonDone
                    ? <Button className="justify-self-start" onClick={() => onRecord(lesson.id, { completed: true })} data-testid="delta-lesson-complete"><Check />{__('Validate this update')}</Button>
                    : mine?.completed
                        ? <p className="flex items-center gap-2 text-sm text-[var(--ds-brand)]" data-testid="lesson-completed"><CheckCircle2 className="size-4" />{__('Lesson completed')}</p>
                        : <Button variant="outline" className="justify-self-start" onClick={() => onRecord(lesson.id, { completed: true })} data-testid="lesson-complete"><Check />{__('Mark as completed')}</Button>
            )}
            {hubTabs.length > 0 && (
                <section className="overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]" data-testid="lesson-hub">
                    <div role="tablist" aria-label={__('Lesson tools')} className="no-scrollbar flex items-center gap-1 overflow-x-auto overflow-y-hidden border-b border-[var(--ds-border-divider)] px-3 pt-1.5">
                        {hubTabs.map(({ key, label, icon: TabIcon, count }) => {
                            const selected = activePane === key;
                            return (
                                <button
                                    key={key}
                                    type="button"
                                    role="tab"
                                    aria-selected={selected}
                                    onClick={() => selectPane(key)}
                                    data-testid={`lesson-tab-${key}`}
                                    className={cn(
                                        'relative inline-flex shrink-0 items-center gap-1.5 px-3 pb-2.5 pt-1.5 text-sm transition-colors duration-150',
                                        selected ? 'font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <TabIcon className={cn('size-3.5', selected ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />
                                    <span>{label}</span>
                                    {count !== null && count > 0 && (
                                        <span className={cn('rounded-full px-1.5 py-px text-[12px] tabular-nums', selected ? 'bg-[var(--ds-brand)]/10 font-medium text-[var(--ds-brand)]' : 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-muted)]')}>
                                            {count}
                                        </span>
                                    )}
                                    {selected && <span className="absolute inset-x-0 bottom-0 h-0.5 rounded-full bg-[var(--ds-brand)]" aria-hidden />}
                                </button>
                            );
                        })}
                    </div>
                    <div className="min-h-[220px] p-4">
                        {expectSteps && (
                            <div role="tabpanel" className={activePane === 'steps' ? 'motion-fade' : 'hidden'}>
                                {matchingMedia?.media?.chapters?.length > 0 ? (
                                    <Suspense fallback={<Loading rows={3} />}>
                                        <LessonChapters
                                            chapters={matchingMedia.media.chapters}
                                            currentStep={matchingMedia.currentStep}
                                            onSeek={matchingMedia.seek}
                                            showComments
                                        />
                                    </Suspense>
                                ) : (
                                    <Loading rows={3} />
                                )}
                            </div>
                        )}
                        {hasGuide && (
                            <div role="tabpanel" className={activePane === 'guide' ? 'motion-fade' : 'hidden'}>
                                <Suspense fallback={<Loading rows={3} />}>
                                    <LessonGuide
                                        media={matchingMedia.media}
                                        onSeek={matchingMedia.seek}
                                        embedded
                                    />
                                </Suspense>
                            </div>
                        )}
                        {showQuestionsMounted && (
                            <div role="tabpanel" className={activePane === 'questions' ? 'motion-fade' : 'hidden'}>
                                <LessonQuestions
                                    key={lesson.id}
                                    path={`${base}/catalogue/${course.id}`}
                                    lesson={lesson}
                                    playing={plays(lesson)}
                                    now={() => at.current}
                                    onJump={jump}
                                    initial={lesson.id === initial ? question : null}
                                    onCount={setQuestionCount}
                                />
                            </div>
                        )}
                        {showNotesMounted && (
                            <div role="tabpanel" className={activePane === 'notes' ? 'motion-fade' : 'hidden'}>
                                <LessonNotes
                                    path={`${base}/catalogue/${course.id}`}
                                    lesson={lesson}
                                    lessons={lessons}
                                    playing={['tutorial', 'video', 'audio'].includes(lesson.type)}
                                    now={() => at.current}
                                    onJump={jump}
                                    bare
                                    onCount={setNoteCount}
                                />
                            </div>
                        )}
                        {hasResources && (
                            <div role="tabpanel" className={activePane === 'resources' ? 'motion-fade grid gap-2' : 'hidden'}>
                                {downloadable && (
                                    <a href={`${base}/course-files/${lesson.file.id}/content?download=1`} className="flex items-center gap-3 rounded-lg border border-[var(--ds-border-divider)] px-3.5 py-2.5 text-sm transition-colors hover:bg-[var(--ds-fill-ghost-hover)]">
                                        <Download className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                        <span className="min-w-0 flex-1 truncate font-medium text-[var(--ds-text-primary)]">{lesson.file.name}</span>
                                        <span className="shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">{fileSize(lesson.file.size)}</span>
                                    </a>
                                )}
                                {lesson.resources?.map((resource) => (
                                    <a key={resource.id} href={`${base}/course-files/${resource.file.id}/content`} className="flex items-center gap-3 rounded-lg border border-[var(--ds-border-divider)] px-3.5 py-2.5 text-sm transition-colors hover:bg-[var(--ds-fill-ghost-hover)]">
                                        <Paperclip className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                                        <span className="min-w-0 flex-1 truncate font-medium text-[var(--ds-text-primary)]">{resource.file.name}</span>
                                        <span className="shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">{fileSize(resource.file.size)}</span>
                                    </a>
                                ))}
                            </div>
                        )}
                    </div>
                </section>
            )}
            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] pt-4">
                {index > 0
                    ? <Button variant="ghost" onClick={() => go(index - 1)}><ChevronLeft />{__('Previous lesson')}</Button>
                    : <span />}
                {last
                    ? <Button variant="outline" onClick={() => openLesson(null)}>{__('Back to the course page')}</Button>
                    : (
                        <Tooltip label={lessons[index + 1].locked ? closedTitle(course) : null} side="top" wrapperClassName="max-w-[60%]">
                            <button
                                type="button"
                                onClick={() => go(index + 1)}
                                disabled={lessons[index + 1].locked}
                                className="group flex min-w-0 max-w-[60%] items-center gap-3 rounded-lg bg-[var(--ds-brand)] px-4 py-2 text-left text-[var(--ds-on-brand)] transition-colors duration-150 hover:bg-[var(--ds-brand)]/90 disabled:max-w-full disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <span className="grid min-w-0">
                                    <span className="text-xs opacity-80">{__('Next lesson')}</span>
                                    <span className="truncate text-sm font-medium">{lessons[index + 1].title}</span>
                                </span>
                                {lessons[index + 1].locked
                                    ? <Lock className="size-4 shrink-0" aria-label={__('Locked')} />
                                    : <ChevronRight className="size-4 shrink-0 transition-transform duration-150 group-hover:translate-x-0.5" />}
                            </button>
                        </Tooltip>
                    )}
            </div>
        </div>
    );

    const lessonRightRail = showDockedAssistant ? (
        railOpen && (
            <aside
                ref={railRef}
                aria-label={railTab === 'assistant' ? __('Assistant') : __('Programme')}
                style={split
                    ? (isDesktop ? { width: `${railWidth}px` } : undefined)
                    : (dynamicRailHeight ? { height: `${dynamicRailHeight}px` } : undefined)}
                className={cn(
                    'flex min-h-0 flex-col overflow-hidden bg-[var(--ds-surface-1)]',
                    split
                        ? 'h-[540px] shrink-0 border-t border-[var(--ds-border-divider)] lg:h-full lg:border-t-0'
                        : 'h-[560px] rounded-xl border border-[var(--ds-border)] lg:sticky lg:top-20',
                )}
                data-testid="course-assistant-rail"
            >
                <div className={cn('flex min-h-0 flex-1 flex-col', railTab !== 'assistant' && 'hidden')}>
                    <LearnerChat
                        workspace={workspace}
                        course={course}
                        lesson={lesson}
                        onSource={(source) => jump(source.lesson, source.start_ms ?? 0)}
                        linkOf={assistantLink}
                        mode="docked"
                        headerLeft={railTabs}
                        headerRight={railHeaderActions}
                    />
                </div>
                <div className={cn('flex min-h-0 flex-1 flex-col', railTab !== 'programme' && 'hidden')}>
                    <ChatHeader left={railTabs} right={railHeaderActions} compact />
                    <div className="chat-scroll flex min-h-0 flex-1 flex-col overflow-y-auto">
                        <Programme course={course} lessons={lessons} current={lesson.id} onOpen={openLesson} progress={progress} embedded />
                        {onRecord && community && (
                            <div className="border-t border-[var(--ds-border-divider)] p-4">
                                <CourseAnnouncements path={`${base}/catalogue/${course.id}`} compact />
                            </div>
                        )}
                    </div>
                </div>
            </aside>
        )
    ) : (
        <aside className={cn('grid min-w-0 content-start gap-6', split ? 'subtle-scroll w-full shrink-0 border-t border-[var(--ds-border-divider)] p-4 lg:h-full lg:w-[22rem] lg:overflow-y-auto lg:border-t-0 lg:border-l' : 'lg:sticky lg:top-20')}>
            <Programme course={course} lessons={lessons} current={lesson.id} onOpen={openLesson} progress={progress} embedded={split} />
            {onRecord && community && <CourseAnnouncements path={`${base}/catalogue/${course.id}`} compact />}
        </aside>
    );

    if (split) {
        return (
            <div ref={splitRef} className="subtle-scroll flex h-full min-h-0 w-full max-w-full flex-col overflow-x-hidden overflow-y-auto lg:flex-row lg:overflow-hidden" data-testid="lesson-preview">
                <div className="subtle-scroll min-w-0 max-w-full lg:min-h-0 lg:flex-1 lg:overflow-y-auto">{lessonColumn}</div>
                {showDockedAssistant && railOpen && (
                    <RailResizeHandle
                        resizing={railResizing}
                        onPointerDown={startRailResize}
                        onDoubleClick={resetRailWidth}
                        onStep={stepRailWidth}
                    />
                )}
                {lessonRightRail}
            </div>
        );
    }

    return (
        <div className="scroll-mt-6">
            <div
                ref={splitRef}
                style={hasRightColumn && showDockedAssistant && isDesktop ? { gridTemplateColumns: `minmax(0, 1fr) ${railWidth}px` } : undefined}
                className={cn(
                    'grid grid-cols-1 items-start gap-6',
                    hasRightColumn && !showDockedAssistant && 'lg:grid-cols-[minmax(0,1fr)_20rem]',
                )}
                data-testid="lesson-preview"
            >
                {lessonColumn}
                {lessonRightRail}
            </div>
        </div>
    );
}
