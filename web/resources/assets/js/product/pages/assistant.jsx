import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    AlignLeft, BookOpen, Check, ChevronDown, Clapperboard, FileText, HelpCircle, History, ListChecks, PlayCircle, Plus, Sparkles,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { getCsrfToken } from '../../helpers';
import { LoadError, Loading } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { UnfoldSidebar, useSession } from '../shell';
import {
    CHAT_COLUMN, ChatAssistantTurn, ChatComposer, ChatFollowUps, ChatHeader, ChatMessageActions, ChatNoteCard, ChatStarterList, ChatStreamingDots, ChatThreadViewport, ChatUserActions, ChatUserBubble,
} from '../ui/chat-primitives';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';

/** « 1:05 », the moment of a step in its video. */
const clock = (ms) => `${Math.floor(ms / 60000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, '0')}`;

/**
 * One question sent, its answer streamed via SSE (`delta`, then `done` or `error`).
 * Supports AbortController so the shared Stop button cancels streaming cleanly.
 */
async function ask(workspaceId, body, onText, signal) {
    const csrf = getCsrfToken();
    const response = await fetch(`/api/workspaces/${workspaceId}/assistant/questions`, {
        method: 'POST',
        credentials: 'same-origin',
        signal,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'text/event-stream',
            ...(csrf ? { 'X-CSRF-Token': decodeURIComponent(csrf) } : {}),
        },
        body: JSON.stringify(body),
    });
    if (!response.ok || !response.body) {
        let error = { code: 'unexpected_error' };
        try {
            error = await response.json();
        } catch {
            // Empty or HTML error body: fall back to humanError.
        }
        throw new Error(humanError(error));
    }
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    for (;;) {
        const { done, value } = await reader.read();
        if (done) {
            throw new Error(__('The assistant could not answer. Try again in a moment.'));
        }
        buffer += decoder.decode(value, { stream: true });
        let end;
        while ((end = buffer.indexOf('\n\n')) !== -1) {
            const frame = buffer.slice(0, end);
            buffer = buffer.slice(end + 2);
            const event = frame.match(/^event: (.*)$/m)?.[1];
            const data = JSON.parse(frame.match(/^data: (.*)$/m)?.[1] || '{}');
            if (event === 'delta') {
                onText(data.text || '');
            } else if (event === 'error') {
                throw new Error(data.message || __('The assistant could not answer. Try again in a moment.'));
            } else if (event === 'done') {
                return data;
            }
        }
    }
}

/** Where a source leads: the lesson at its moment, in its course. */
const sourceLink = (s) => `/app/learn/${s.course}?lesson=${s.lesson ?? ''}${s.start_ms !== null && s.start_ms !== undefined ? `&at=${s.start_ms}` : ''}`;

/** The last two parts of « Course › Lesson › Step »: what the source card names. */
const shortLabel = (label) => String(label || '').split(' › ').slice(-2).join(' › ');

/** Clickable source card below an assistant answer: opens the exact video timestamp in-place or via Link. */
function SourceCard({ n, source, here, linkOf }) {
    const Icon = ['step', 'transcript'].includes(source.kind) ? Clapperboard : source.kind === 'course' ? BookOpen : FileText;
    const body = (
        <>
            <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-primary/12 text-[11px] font-semibold tabular-nums text-primary">{n}</span>
            <Icon className="size-4 shrink-0 text-label-2" aria-hidden />
            <span className="line-clamp-2 min-w-0 flex-1 break-words text-label-1">{shortLabel(source.label)}</span>
            {source.start_ms !== null && source.start_ms !== undefined && (
                <span className="shrink-0 rounded-full bg-fill-1 px-2 py-0.5 text-[11px] font-medium tabular-nums text-label-2">
                    {__('at :time', { time: clock(source.start_ms) })}
                </span>
            )}
        </>
    );
    const style = 'flex w-full items-center gap-2 rounded-xl border border-stroke bg-surface px-3 py-2 text-left text-xs transition-colors duration-150 hover:border-separator hover:bg-fill-1';
    return here
        ? <button type="button" className={style} onClick={() => here(source)}>{body}</button>
        : <Link to={linkOf(source)} className={style}>{body}</Link>;
}

/** Generates contextual YouTube-Gemini-style starter prompts tailored to the open lesson, course, or catalogue. */
function buildStarters({ course, lesson, courses }) {
    if (lesson && course) {
        const items = [
            { icon: AlignLeft, label: __('Summarize this lesson'), prompt: __('Summarize the key takeaways of the lesson “:lesson”.', { lesson: lesson.title }) },
            { icon: ListChecks, label: __('What are the key steps?'), prompt: __('What are the main steps explained in “:lesson”?', { lesson: lesson.title }) },
            { icon: HelpCircle, label: __('Explain “:lesson” simply', { lesson: lesson.title }), prompt: __('Explain “:lesson” simply with concrete steps.', { lesson: lesson.title }) },
            { icon: BookOpen, label: __('Key takeaways from this course'), prompt: __('What are the key points to remember from “:course”?', { course: course.title }) },
        ];
        return items;
    }
    if (course) {
        const lessons = (course.sections || []).flatMap((s) => s.lessons || []).filter((l) => l.type !== 'quiz');
        const items = [
            { icon: AlignLeft, label: __('Summarize this course'), prompt: __('Summarize the content and objectives of “:course”.', { course: course.title }) },
            { icon: PlayCircle, label: __('Where should I start?'), prompt: __('What are the main steps covered in “:course” and where should I start?', { course: course.title }) },
        ];
        if (course.objectives?.[0]) {
            items.push({ icon: ListChecks, label: course.objectives[0], prompt: course.objectives[0] });
        }
        if (lessons[0]) {
            items.push({ icon: HelpCircle, label: __('Explain “:lesson”', { lesson: lessons[0].title }), prompt: __('What does the lesson “:lesson” cover?', { lesson: lessons[0].title }) });
        }
        return items.slice(0, 4);
    }
    const list = Array.isArray(courses) ? courses : [];
    if (list.length > 0) {
        return list.slice(0, 4).map((c, idx) => ({
            icon: idx === 0 ? AlignLeft : idx === 1 ? ListChecks : idx === 2 ? PlayCircle : HelpCircle,
            label: __('Summarize “:course”', { course: c.title }),
            prompt: __('Summarize the key steps and takeaways from “:course”.', { course: c.title }),
        }));
    }
    return [
        { icon: HelpCircle, label: __('How do I cancel an invoice already validated?'), prompt: __('How do I cancel an invoice already validated?') },
        { icon: ListChecks, label: __('What are the key procedures in our courses?'), prompt: __('What are the key procedures covered in our company courses?') },
    ];
}

/** Contextual follow-ups shown below the latest answered message (same Perplexity-style primitive as Creator Chat). */
function followUpsFor(lastItem, lesson, course) {
    if (!lastItem || lastItem.status !== 'answered') {
        return [];
    }
    if (lesson) {
        return [
            __('Give me the detailed step-by-step instructions'),
            __('Is there another lesson covering this topic?'),
        ];
    }
    if (course) {
        return [
            __('Detail the steps to follow'),
            __('Which lesson should I watch next?'),
        ];
    }
    return [
        __('Detail the steps to follow'),
        __('Which course covers this in more detail?'),
    ];
}

/** One user question + assistant response pair rendered with the exact same primitives as Creator Chat. */
function LearnerExchange({ item, last, busy, compact, course, onSource, onRetry, linkOf }) {
    const canJumpHere = Boolean(onSource && course);
    const openSource = useCallback((source) => {
        if (canJumpHere && source.course === course.id) {
            onSource(source);
        } else {
            window.location.assign(linkOf(source));
        }
    }, [canJumpHere, course, linkOf, onSource]);

    const time = item.created_at
        ? new Date(item.created_at * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })
        : null;

    const searching = item.status === 'pending' && !item.answer;
    const sourcesNode = item.sources?.length > 0 ? (
        <div className="mt-3 grid grid-cols-1 gap-1.5">
            <span className="text-[11px] font-medium text-label-3">{__('Sources')}</span>
            {item.sources.map((source, i) => (
                <SourceCard
                    key={`${source.course}-${source.lesson ?? 'c'}-${source.start_ms ?? i}-${i}`}
                    n={i + 1}
                    source={source}
                    here={canJumpHere && source.course === course.id ? onSource : null}
                    linkOf={linkOf}
                />
            ))}
        </div>
    ) : null;

    return (
        <div className="grid grid-cols-1 first:mt-0 mt-6" data-testid="assistant-exchange">
            <ChatUserBubble
                text={item.question}
                compact={compact}
                actions={<ChatUserActions text={item.question} />}
            />
            <div className="mt-4 min-w-0">
                {item.status === 'unanswered' ? (
                    <ChatNoteCard tone="info" icon={Sparkles}>
                        {__('I did not find the answer in your courses. Your question is kept for the creators: it may become a tutorial.')}
                    </ChatNoteCard>
                ) : (
                    <ChatAssistantTurn
                        compact={compact}
                        scope={item.id ?? String(item.key ?? '')}
                        text={item.answer || ''}
                        streaming={item.status === 'pending'}
                        streamingLabel={__('The assistant looks in your courses…')}
                        hasActivity={searching}
                        leading={searching ? (
                            <div className="mb-1 flex items-center gap-2 text-[13px]">
                                <span className="focus-shimmer font-medium">
                                    {course ? __('Searching in this course…') : __('The assistant looks in your courses…')}
                                </span>
                                <ChatStreamingDots label={__('The assistant looks in your courses…')} />
                            </div>
                        ) : null}
                        citations={item.sources}
                        onCitationClick={openSource}
                        afterText={sourcesNode}
                        error={item.status === 'failed' ? (item.error || __('The assistant could not answer. Try again in a moment.')) : null}
                        onRetry={item.status === 'failed' ? () => onRetry(item.question) : null}
                        retryDisabled={busy}
                        actions={item.status === 'answered' && item.answer ? (
                            <ChatMessageActions
                                text={item.answer}
                                last={last}
                                meta={time}
                                onRegenerate={() => onRetry(item.question)}
                            />
                        ) : null}
                    />
                )}
            </div>
        </div>
    );
}

/**
 * Unified Learner Assistant Chat built on the exact same primitives as Creator Chat (`ui/chat-primitives.jsx`).
 * Works identically in full-page standalone mode (`/app/assistant`) and docked side-panel mode beside any course.
 */
export function LearnerChat({
    workspace,
    course = null,
    lesson = null,
    courses = null,
    onSource = null,
    linkOf = sourceLink,
    mode = 'page',
    headerLeft = null,
    headerRight = null,
    className,
}) {
    const compact = mode === 'docked';
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/assistant/questions`),
        `assistant-${workspace.id}`,
    );
    const [selectedCourseId, setSelectedCourseId] = useState(course?.id ?? '');
    const [asked, setAsked] = useState([]);
    const [draft, setDraft] = useState('');
    const [busy, setBusy] = useState(false);
    // Start in fresh chat view if user clicked "New chat"; show history when toggled or when resuming a course thread.
    const [freshMode, setFreshMode] = useState(false);
    const abortRef = useRef(null);
    const viewportRef = useRef(null);
    const textareaRef = useRef(null);

    useEffect(() => {
        if (course?.id) {
            setSelectedCourseId(course.id);
        }
    }, [course?.id]);

    // Clean up any active SSE stream on unmount.
    useEffect(() => () => {
        abortRef.current?.abort();
    }, []);

    const activeCourse = useMemo(() => {
        if (course) {
            return course;
        }
        if (!selectedCourseId || !Array.isArray(courses)) {
            return null;
        }
        return courses.find((c) => c.id === selectedCourseId) ?? null;
    }, [course, courses, selectedCourseId]);

    const historyAll = data?.data ?? [];
    const kept = useMemo(() => {
        if (freshMode) {
            return [];
        }
        if (course) {
            return historyAll.filter((q) => q.course === course.id);
        }
        if (selectedCourseId) {
            return historyAll.filter((q) => q.course === selectedCourseId);
        }
        return historyAll;
    }, [freshMode, course, selectedCourseId, historyAll]);

    const items = useMemo(() => [...kept, ...asked], [kept, asked]);
    const left = data ? Math.max(0, data.left - asked.filter((q) => q.status !== 'failed').length) : null;
    const lastItem = items.at(-1) ?? null;

    const starters = useMemo(
        () => buildStarters({ course: activeCourse, lesson, courses }),
        [activeCourse, lesson, courses],
    );
    const followUps = useMemo(
        () => (!busy ? followUpsFor(lastItem, lesson, activeCourse) : []),
        [busy, lastItem, lesson, activeCourse],
    );

    const stop = useCallback(() => {
        abortRef.current?.abort();
        abortRef.current = null;
        setBusy(false);
    }, []);

    const sendText = useCallback(async (rawText) => {
        const question = String(rawText ?? '').trim();
        if (!question || busy || left === 0) {
            return;
        }
        const before = items.filter((q) => q.status === 'answered' && q.id).at(-1);
        const key = Date.now() + Math.random();
        const update = (change) => setAsked((all) => all.map((q) => (q.key === key ? { ...q, ...change(q) } : q)));
        const controller = new AbortController();
        abortRef.current = controller;

        setAsked((all) => [...all, { key, question, answer: '', status: 'pending', sources: [], created_at: Math.floor(Date.now() / 1000) }]);
        setDraft('');
        setBusy(true);
        viewportRef.current?.pin();

        try {
            const done = await ask(
                workspace.id,
                {
                    question,
                    course: activeCourse?.id ?? undefined,
                    lesson: course && lesson ? lesson.id : undefined,
                    follows: before?.id,
                },
                (text) => update((q) => ({ answer: q.answer + text })),
                controller.signal,
            );
            update(() => done);
        } catch (e) {
            if (e.name === 'AbortError') {
                update((q) => (q.answer.trim() ? { status: 'answered' } : { status: 'failed', error: __('Answer stopped.') }));
            } else {
                update(() => ({ status: 'failed', error: e.message }));
            }
        } finally {
            abortRef.current = null;
            setBusy(false);
        }
    }, [activeCourse?.id, busy, course, items, left, lesson, workspace.id]);

    const startNewChat = () => {
        abortRef.current?.abort();
        setBusy(false);
        setAsked([]);
        setFreshMode(true);
        textareaRef.current?.focus();
    };

    const showHistory = () => {
        setFreshMode(false);
        viewportRef.current?.pin();
    };

    const scopePicker = !course && Array.isArray(courses) && courses.length > 0 ? (
        <DropdownMenu>
            <DropdownMenuTrigger
                className="flex h-8 min-w-0 max-w-56 items-center gap-1.5 rounded-lg px-2 text-xs font-medium text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1"
                aria-label={__('Filter by course')}
            >
                <BookOpen className="size-3.5 shrink-0 text-label-3" />
                <span className="truncate">{activeCourse ? activeCourse.title : __('All my courses')}</span>
                <ChevronDown className="size-3.5 shrink-0 text-label-3" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="max-h-72 w-64 overflow-y-auto">
                <DropdownMenuLabel>{__('Search scope')}</DropdownMenuLabel>
                <DropdownMenuItem onSelect={() => setSelectedCourseId('')}>
                    <span className="flex-1 truncate">{__('All my courses')}</span>
                    {!selectedCourseId && <Check className="text-primary" />}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                {courses.map((c) => (
                    <DropdownMenuItem key={c.id} onSelect={() => setSelectedCourseId(c.id)}>
                        <span className="flex-1 truncate">{c.title}</span>
                        {selectedCourseId === c.id && <Check className="text-primary" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    ) : null;

    const quotaPill = left !== null ? (
        <span className={cn('px-1.5 text-xs tabular-nums', left === 0 ? 'font-medium text-destructive' : 'text-label-3')}>
            {left === 0
                ? __('0 left today')
                : left === 1
                    ? __('1 question left today')
                    : __(':n questions left today', { n: left })}
        </span>
    ) : null;

    const composer = (
        <ChatComposer
            textareaRef={textareaRef}
            text={draft}
            setText={setDraft}
            onSend={() => sendText(draft)}
            onStop={stop}
            running={busy}
            sending={false}
            disabled={left === 0}
            canSend={draft.trim() !== '' && !busy && left !== 0}
            maxLength={1000}
            compact={compact}
            autoFocus={!compact}
            ariaLabel={__('Your question')}
            placeholder={
                left === 0
                    ? __('No question left today. The counter starts again at midnight.')
                    : lesson
                        ? __('Ask a question about this lesson…')
                        : activeCourse
                            ? __('Ask a question about this course…')
                            : __('Ask a question about your software or courses…')
            }
            leftActions={scopePicker || (compact && lesson ? (
                <span className="inline-flex max-w-48 items-center gap-1.5 truncate rounded-full bg-fill-1 px-2.5 py-1 text-[11px] font-medium text-label-2">
                    <Sparkles className="size-3 shrink-0 text-primary" aria-hidden />
                    <span className="truncate">{lesson.title}</span>
                </span>
            ) : null)}
            rightActions={quotaPill}
        />
    );

    const footerHint = left === 0
        ? __('No question left today. The counter starts again at midnight.')
        : (compact
            ? __('Answers come from your company courses only.')
            : __('Enter sends, Shift+Enter goes to a new line · Answers come from your company courses only.'));

    const defaultHeaderLeft = compact ? (
        <span className="flex min-w-0 items-center gap-2 text-sm font-semibold text-label-1">
            <Sparkles className="size-4 shrink-0 text-primary" aria-hidden />
            <span className="truncate">{lesson ? __('Ask about this lesson') : __('Ask about this course')}</span>
        </span>
    ) : (
        <>
            <UnfoldSidebar />
            <span className="flex min-w-0 items-center gap-2 px-1 text-base font-medium text-label-1">
                <Sparkles className="size-4 shrink-0 text-primary" aria-hidden />
                <span className="truncate">{__('Assistant')}</span>
            </span>
        </>
    );

    const defaultHeaderRight = (
        <>
            {freshMode && historyAll.length > 0 && (
                <IconButton size={compact ? 'sm' : 'default'} label={__('Show history')} onClick={showHistory}>
                    <History />
                </IconButton>
            )}
            {items.length > 0 && (
                <IconButton size={compact ? 'sm' : 'default'} label={__('New chat')} onClick={startNewChat}>
                    <Plus />
                </IconButton>
            )}
            {headerRight}
        </>
    );

    if (loading && !data) {
        return <div className="p-4"><Loading rows={3} /></div>;
    }
    if (error && !data) {
        return <div className="p-4"><LoadError error={error} retry={reload} /></div>;
    }

    const scrollKey = `${items.length}:${lastItem?.answer?.length ?? 0}:${lastItem?.status ?? ''}`;

    return (
        <div className={cn('flex min-h-0 flex-1 flex-col bg-surface', className)} data-testid="learner-assistant-chat">
            <ChatHeader
                left={headerLeft || defaultHeaderLeft}
                right={defaultHeaderRight}
                bordered={compact}
                compact={compact}
            />

            {items.length === 0 ? (
                compact ? (
                    <ChatThreadViewport
                        viewportRef={viewportRef}
                        scrollKey={scrollKey}
                        composer={composer}
                        compact
                        footerHint={footerHint}
                        testId="assistant-thread"
                    >
                        <ChatStarterList
                            compact
                            title={lesson ? __('Ask about this lesson') : __('Ask about this course')}
                            subtitle={__('The assistant answers from your company courses only and takes you straight to the right moment.')}
                            items={starters}
                            onPick={sendText}
                            disabled={busy || left === 0}
                        />
                    </ChatThreadViewport>
                ) : (
                    <div className="flex min-h-0 flex-1 flex-col">
                        <div className="flex min-h-0 flex-1 flex-col items-center justify-center overflow-y-auto px-4 py-8">
                            <div className={cn(CHAT_COLUMN, 'grid gap-6')}>
                                <div className="grid gap-1.5 text-center">
                                    <span className="mx-auto grid size-10 place-items-center rounded-2xl bg-primary/10 text-primary">
                                        <Sparkles className="size-5" aria-hidden />
                                    </span>
                                    <h1 className="text-2xl font-semibold tracking-tight text-label-1">
                                        {__('Ask about your software')}
                                    </h1>
                                    <p className="mx-auto max-w-lg text-sm text-label-2">
                                        {__('Ask about your software: the assistant answers from the courses of your company, and takes you to the right moment of the video.')}
                                    </p>
                                </div>
                                <ChatStarterList
                                    items={starters}
                                    onPick={sendText}
                                    disabled={busy || left === 0}
                                />
                                {composer}
                                <p className="text-center text-xs text-label-3">{footerHint}</p>
                            </div>
                        </div>
                    </div>
                )
            ) : (
                <ChatThreadViewport
                    viewportRef={viewportRef}
                    scrollKey={scrollKey}
                    composer={composer}
                    compact={compact}
                    footerHint={footerHint}
                    testId="assistant-thread"
                >
                    {items.map((item, idx) => (
                        <LearnerExchange
                            key={item.id ?? item.key ?? idx}
                            item={item}
                            last={!busy && idx === items.length - 1}
                            busy={busy}
                            compact={compact}
                            course={activeCourse}
                            onSource={onSource}
                            onRetry={sendText}
                            linkOf={linkOf}
                        />
                    ))}
                    {followUps.length > 0 && (
                        <ChatFollowUps
                            items={followUps}
                            onPick={sendText}
                            disabled={busy || left === 0}
                            compact={compact}
                        />
                    )}
                </ChatThreadViewport>
            )}
        </div>
    );
}

/** Backwards-compatible export alias used by embedded course screens. */
export const AssistantThread = LearnerChat;

/** Full-height standalone Learner Assistant (`/app/assistant`), identical frame & experience to `/app/chat`. */
export function Assistant() {
    const { workspace } = useSession();
    const { data: catalogueRes } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/catalogue`).catch(() => ({ data: [] })),
        `assistant-catalogue-${workspace.id}`,
    );
    const courses = catalogueRes?.data ?? [];

    return (
        <div className="flex h-full min-h-0 flex-col">
            <LearnerChat workspace={workspace} courses={courses} mode="page" />
        </div>
    );
}
