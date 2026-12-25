import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { IconAlignLeft as AlignLeft, IconWaveSine as AudioLines, IconBook as BookOpen, IconCheck as Check, IconChevronDown as ChevronDown, IconMovie as Clapperboard, IconClipboardList as ClipboardList, IconDownload as Download, IconFileText as FileText, IconHelpCircle as HelpCircle, IconHistory as History, IconChecklist as ListChecks, IconPlayerPlay as PlayCircle, IconPlus as Plus, IconSparkles as Sparkles } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { getCsrfToken } from '../../helpers';
import { LoadError, Loading } from '../common';
import { announceCreditsExhausted, api, cn, humanError, isCreditsExhaustedCode, requestHeaders, useResource } from '../lib';
import { UnfoldSidebar, useSession } from '../shell';
import {
    CHAT_COLUMN, ChatAssistantTurn, ChatComposer, ChatComposerPanel, ChatDictation, ChatFollowUps, ChatHeader, ChatMessageActions, ChatNoteCard, ChatQueuedPills, ChatStarterList, ChatStreamingDots, ChatThreadViewport, ChatUserActions, ChatUserBubble, ChatUserEditBox, exportChatMarkdown, formatChatModel,
} from '../ui/chat-primitives';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Tooltip } from '../ui/tooltip';
import { VoiceConsole, useVoice } from './VoiceMode.jsx';

/** « 1:05 », the moment of a step in its video. */
const clock = (ms) => `${Math.floor(ms / 60000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, '0')}`;

const FEEDBACK_KEY = 'assistant-feedback-v1';
function readFeedbackMap() {
    try {
        return JSON.parse(localStorage.getItem(FEEDBACK_KEY) || '{}') || {};
    } catch {
        return {};
    }
}
function saveFeedbackMap(map) {
    try {
        localStorage.setItem(FEEDBACK_KEY, JSON.stringify(map));
    } catch {
        // Storage unavailable.
    }
}

/**
 * One question sent, its answer streamed via SSE (`delta`, then `done` or `error`).
 * Supports AbortController so the shared Stop button cancels streaming cleanly.
 */
async function ask(workspaceId, body, onText, signal) {
    const response = await fetch(`/api/workspaces/${workspaceId}/assistant/questions`, {
        method: 'POST',
        credentials: 'same-origin',
        signal,
        headers: requestHeaders({
            'Content-Type': 'application/json',
            Accept: 'text/event-stream',
        }),
        body: JSON.stringify(body),
    });
    if (!response.ok || !response.body) {
        let error = { code: 'unexpected_error', status: response.status };
        try {
            error = { ...(await response.json()), status: response.status };
        } catch {
            // Empty or HTML error body: fall back to humanError.
        }
        if (response.status === 402 && isCreditsExhaustedCode(error.code)) {
            announceCreditsExhausted(error.code);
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

/** Where a source leads: a shared SOP process or the lesson at its moment in its course. */
const sourceLink = (s) => (
    s.kind === 'sop' && s.sop_id
        ? `/app/sops/${s.sop_id}`
        : `/app/learn/${s.course}?lesson=${s.lesson ?? ''}${s.start_ms !== null && s.start_ms !== undefined ? `&at=${s.start_ms}` : ''}`
);

/** The last two parts of « Course › Lesson › Step »: what the source card names. */
const shortLabel = (label) => String(label || '').split(' › ').slice(-2).join(' › ');

/** Clickable source card below an assistant answer: opens the exact video timestamp in-place or via Link. */
function SourceCard({ n, source, here, linkOf }) {
    const Icon = source.kind === 'sop'
        ? ClipboardList
        : ['step', 'transcript'].includes(source.kind)
            ? Clapperboard
            : source.kind === 'course'
                ? BookOpen
                : FileText;
    const body = (
        <>
            <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--ds-brand)]/12 text-[12px] font-semibold tabular-nums text-[var(--ds-brand)]">{n}</span>
            <Icon className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
            <span className="line-clamp-2 min-w-0 flex-1 break-words text-[var(--ds-text-primary)]">{shortLabel(source.label)}</span>
            {source.start_ms !== null && source.start_ms !== undefined && (
                <span className="shrink-0 rounded-full bg-[var(--ds-fill-ghost-hover)] px-2 py-0.5 text-[12px] font-medium tabular-nums text-[var(--ds-text-secondary)]">
                    {__('at :time', { time: clock(source.start_ms) })}
                </span>
            )}
        </>
    );
    const style = 'flex w-full items-center gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-3 py-2 text-left text-xs transition-colors duration-150 hover:border-[var(--ds-border-strong)] hover:bg-[var(--ds-fill-ghost-hover)]';
    return here
        ? <button type="button" className={style} onClick={() => here(source)}>{body}</button>
        : <Link to={linkOf(source)} className={style}>{body}</Link>;
}

/** Keep French guillemets attached to their adjacent word so `»` never wraps orphaned onto a new line. */
const fixGuillemets = (text) => String(text ?? '').replace(/« /g, '«\u00a0').replace(/ »/g, '\u00a0»');

/** Generates contextual YouTube-Gemini-style starter prompts tailored to the open lesson, course, or catalogue. */
function buildStarters({ course, lesson, courses }) {
    const normalize = (items) => items.map((item) => ({
        ...item,
        label: fixGuillemets(item.label),
        prompt: fixGuillemets(item.prompt),
    }));
    if (lesson && course) {
        return normalize([
            { key: 'summarize-lesson', icon: AlignLeft, label: __('Summarize this lesson'), prompt: __('Summarize the key takeaways of the lesson “:lesson”.', { lesson: lesson.title }) },
            { key: 'key-steps', icon: ListChecks, label: __('What are the key steps?'), prompt: __('What are the main steps explained in “:lesson”?', { lesson: lesson.title }) },
            { key: 'explain-lesson', icon: HelpCircle, label: __('Explain “:lesson” simply', { lesson: lesson.title }), prompt: __('Explain “:lesson” simply with concrete steps.', { lesson: lesson.title }) },
            { key: 'course-takeaways', icon: BookOpen, label: __('Key takeaways from this course'), prompt: __('What are the key points to remember from “:course”?', { course: course.title }) },
        ]);
    }
    if (course) {
        const lessons = (course.sections || []).flatMap((s) => s.lessons || []).filter((l) => l.type !== 'quiz');
        const items = [
            { key: 'summarize-course', icon: AlignLeft, label: __('Summarize this course'), prompt: __('Summarize the content and objectives of “:course”.', { course: course.title }) },
            { key: 'start-course', icon: PlayCircle, label: __('Where should I start?'), prompt: __('What are the main steps covered in “:course” and where should I start?', { course: course.title }) },
        ];
        if (course.objectives?.[0]) {
            items.push({ key: 'objective-0', icon: ListChecks, label: course.objectives[0], prompt: course.objectives[0] });
        }
        if (lessons[0]) {
            items.push({ key: 'lesson-0', icon: HelpCircle, label: __('Explain “:lesson”', { lesson: lessons[0].title }), prompt: __('What does the lesson “:lesson” cover?', { lesson: lessons[0].title }) });
        }
        return normalize(items.slice(0, 4));
    }
    const list = Array.isArray(courses) ? courses : [];
    if (list.length > 0) {
        return normalize(list.slice(0, 4).map((c, idx) => ({
            key: `course-${c.id}`,
            icon: idx === 0 ? AlignLeft : idx === 1 ? ListChecks : idx === 2 ? PlayCircle : HelpCircle,
            label: __('Summarize “:course”', { course: c.title }),
            prompt: __('Summarize the key steps and takeaways from “:course”.', { course: c.title }),
        })));
    }
    return normalize([
        { key: 'invoice', icon: HelpCircle, label: __('How do I cancel an invoice already validated?'), prompt: __('How do I cancel an invoice already validated?') },
        { key: 'procedures', icon: ListChecks, label: __('What are the key procedures in our courses?'), prompt: __('What are the key procedures covered in our company courses?') },
    ]);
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

/** One user question + assistant response pair rendered with 100% the same primitives as Creator Chat. */
function LearnerExchange({ item, itemKey, last, busy, compact, course, onSource, onRetry, editing, onStartEdit, onCancelEdit, onSubmitEdit, feedback, onRate, linkOf }) {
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
    const modelName = formatChatModel(item.model);
    const meta = [modelName, time].filter(Boolean).join(' · ') || null;

    const searching = item.status === 'pending' && !item.answer;
    const sourcesNode = item.sources?.length > 0 ? (
        <div className="mt-3 grid grid-cols-1 gap-1.5">
            <span className="text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Sources')}</span>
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
        <div className="mt-6 grid grid-cols-1 first:mt-0" data-testid="assistant-exchange">
            {editing ? (
                <ChatUserEditBox
                    compact={compact}
                    initialText={item.question}
                    onCancel={onCancelEdit}
                    onSubmit={(nextText) => onSubmitEdit(nextText)}
                    running={busy}
                />
            ) : (
                <ChatUserBubble
                    text={item.question}
                    compact={compact}
                    actions={(
                        <ChatUserActions
                            text={item.question}
                            onStartEdit={() => onStartEdit(itemKey)}
                            disabled={busy}
                        />
                    )}
                />
            )}
            <div className="mt-1.5 min-w-0">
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
                                meta={meta}
                                onRegenerate={() => onRetry(item.question)}
                                feedback={feedback}
                                onRate={(next) => onRate(itemKey, next)}
                            />
                        ) : null}
                    />
                )}
            </div>
        </div>
    );
}

/**
 * Unified Learner Assistant Chat built on the exact same components as Creator Chat (`ui/chat-primitives.jsx`).
 * Full parity: Markdown + clickable [1] citations, in-place Edit (ArrowUp), Copy, Regenerate, ThumbsUp/Down,
 * Export .md, `+` / `/` command panel, Whisper Dictation, queued messages while streaming, Esc to stop,
 * smart auto-scroll & discreet scrollbar.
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
    const { pathname, state: navState } = useLocation();
    const voiceSession = useVoice();
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/assistant/questions`),
        `assistant-${workspace.id}`,
    );
    const [selectedCourseId, setSelectedCourseId] = useState(course?.id ?? '');
    const [asked, setAsked] = useState([]);
    const [queued, setQueued] = useState([]);
    const [draft, setDraft] = useState(() => (typeof navState?.prefill === 'string' ? navState.prefill : ''));
    const [busy, setBusy] = useState(false);
    const [editingKey, setEditingKey] = useState(null);
    const [feedbackMap, setFeedbackMap] = useState(readFeedbackMap);
    const [plus, setPlus] = useState(false);
    const [activeCmd, setActiveCmd] = useState(-1);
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

    const voiceId = `assistant:${workspace.id}:${activeCourse?.id || 'all'}`;
    const voiceHere = Boolean(
        (voiceSession?.active && voiceSession?.owner?.id === voiceId)
        || (voiceSession?.needsNotice && voiceSession?.pendingConversationId === voiceId),
    );
    const registerVoiceSink = voiceSession?.registerSink;

    useEffect(() => {
        if (!registerVoiceSink) return undefined;
        return registerVoiceSink(voiceId, {
            onEvent: (type, payload) => {
                if (type === 'learner-user' && payload?.text) {
                    setAsked((all) => {
                        const rest = all.filter((q) => q.key !== 'voice-live-pending');
                        return [...rest, {
                            key: 'voice-live-pending',
                            question: payload.text,
                            answer: '',
                            status: 'pending',
                            sources: [],
                            created_at: Math.floor(Date.now() / 1000),
                        }];
                    });
                    viewportRef.current?.pin();
                } else if (type === 'learner-exchange' && payload?.id) {
                    setAsked((all) => {
                        const rest = all.filter((q) => q.key !== 'voice-live-pending' && q.id !== payload.id);
                        return [...rest, payload];
                    });
                    viewportRef.current?.pin();
                }
            },
        });
    }, [registerVoiceSink, voiceId]);

    const startVoice = useCallback(() => {
        voiceSession?.start({
            id: voiceId,
            path: `/api/workspaces/${workspace.id}/assistant`,
            title: lesson?.title || activeCourse?.title || __('Assistant'),
            returnTo: pathname,
            mode: 'learner',
            sessionBody: {
                course: activeCourse?.id ?? undefined,
                lesson: course && lesson ? lesson.id : undefined,
            },
        });
    }, [voiceSession, voiceId, workspace.id, lesson, activeCourse, pathname, course]);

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

    // Esc stops an active answer cleanly, identical to Creator Chat.
    useEffect(() => {
        if (!busy) {
            return undefined;
        }
        const onKey = (event) => {
            if (event.key === 'Escape' && !event.defaultPrevented && !document.querySelector('[role="dialog"], [role="menu"]')) {
                stop();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [busy, stop]);

    const sendText = useCallback(async (rawText) => {
        const question = String(rawText ?? '').trim();
        if (!question) {
            return;
        }
        if (busy) {
            setQueued((now) => [...now, { text: question }]);
            setDraft('');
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
    }, [activeCourse?.id, busy, course, items, lesson, workspace.id]);

    // Auto-drain queued questions once the active stream finishes, identical to Creator Chat.
    useEffect(() => {
        if (!busy && queued.length > 0) {
            const [next, ...rest] = queued;
            setQueued(rest);
            sendText(next.text);
        }
    }, [busy, queued, sendText]);

    const startNewChat = useCallback(() => {
        abortRef.current?.abort();
        setBusy(false);
        setQueued([]);
        setAsked([]);
        setEditingKey(null);
        setFreshMode(true);
        textareaRef.current?.focus();
    }, []);

    const showHistory = useCallback(() => {
        setFreshMode(false);
        viewportRef.current?.pin();
    }, []);

    const rateAnswer = useCallback((itemKey, next) => {
        setFeedbackMap((prev) => {
            const updated = { ...prev };
            if (next) {
                updated[itemKey] = next;
            } else {
                delete updated[itemKey];
            }
            saveFeedbackMap(updated);
            return updated;
        });
    }, []);

    const exportMarkdown = useCallback(() => {
        if (!items.length) {
            return;
        }
        const entries = [];
        items.forEach((it) => {
            entries.push({ role: 'user', text: it.question });
            if (it.answer) {
                entries.push({
                    role: 'assistant',
                    text: it.answer,
                    sources: (it.sources || []).map((s) => ({
                        label: `${shortLabel(s.label)}${s.start_ms !== null && s.start_ms !== undefined ? ` (${clock(s.start_ms)})` : ''}`,
                    })),
                });
            }
        });
        exportChatMarkdown(activeCourse?.title || __('Assistant'), entries);
    }, [activeCourse?.title, items]);

    // `+` / `/` floating quick-actions menu — exact same ChatComposerPanel as Creator Chat.
    const slash = draft.startsWith('/') && !draft.includes('\n') ? draft.slice(1).toLowerCase() : null;
    const panelItems = useMemo(() => {
        const promptItems = starters.map((s) => ({
            key: s.key,
            label: s.label,
            hint: lesson ? __('This lesson') : activeCourse ? __('This course') : '',
            icon: s.icon,
            prompt: s.prompt,
        }));
        if (slash !== null) {
            const matched = promptItems.filter((p) => `${p.label} ${p.prompt}`.toLowerCase().includes(slash));
            return matched.length > 0 ? [{ section: __('Quick questions') }, ...matched] : [];
        }
        if (!plus) {
            return [];
        }
        const list = [{ section: __('Quick questions') }, ...promptItems];
        if (items.length > 0) {
            list.push({ section: __('Conversation') });
            list.push({ key: 'new-chat', label: __('New chat'), hint: __('Start fresh'), icon: Plus, action: 'new' });
            list.push({ key: 'export-md', label: __('Export conversation (.md)'), icon: Download, action: 'export' });
        }
        return list;
    }, [activeCourse, items.length, lesson, plus, slash, starters]);

    const choosable = panelItems.map((item, idx) => (item.section ? -1 : idx)).filter((i) => i >= 0);
    const panelOpen = panelItems.length > 1;

    useEffect(() => {
        setActiveCmd(panelOpen ? choosable[0] ?? -1 : -1);
    }, [panelOpen, slash, plus]); // eslint-disable-line react-hooks/exhaustive-deps

    const choosePanelItem = (item) => {
        setPlus(false);
        if (item.action === 'new') {
            startNewChat();
        } else if (item.action === 'export') {
            exportMarkdown();
        } else if (item.prompt) {
            sendText(item.prompt);
        }
    };

    const scopePicker = !course && Array.isArray(courses) && courses.length > 0 ? (
        <DropdownMenu>
            <DropdownMenuTrigger
                className="flex h-8 min-w-0 max-w-52 items-center gap-1.5 rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                aria-label={__('Filter by course')}
            >
                <BookOpen className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                <span className="truncate">{activeCourse ? activeCourse.title : __('Courses & SOPs')}</span>
                <ChevronDown className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="max-h-72 w-64">
                <DropdownMenuLabel>{__('Search scope')}</DropdownMenuLabel>
                <DropdownMenuItem onSelect={() => setSelectedCourseId('')}>
                    <span className="flex-1 truncate">{__('Courses & SOPs')}</span>
                    {!selectedCourseId && <Check className="text-[var(--ds-brand)]" />}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                {courses.map((c) => (
                    <DropdownMenuItem key={c.id} onSelect={() => setSelectedCourseId(c.id)}>
                        <span className="flex-1 truncate">{c.title}</span>
                        {selectedCourseId === c.id && <Check className="text-[var(--ds-brand)]" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    ) : null;

    const composer = voiceHere ? (
        <VoiceConsole compact={compact} />
    ) : (
        <ChatComposer
            textareaRef={textareaRef}
            text={draft}
            setText={(value) => { setDraft(value); setPlus(false); }}
            onSend={() => sendText(draft)}
            onStop={stop}
            sendLabel={busy ? 'Mettre en file' : undefined}
            running={busy}
            sending={false}
            disabled={false}
            canSend={draft.trim() !== ''}
            maxLength={1000}
            compact={compact}
            autoFocus={!compact}
            ariaLabel={__('Your question')}
            placeholder={
                busy
                    ? __('Keep going: your messages are sent one after the other…')
                    : lesson
                        ? __('Ask about this lesson, or type / for quick actions…')
                        : activeCourse
                            ? __('Ask about this course, or type / for quick actions…')
                            : __('Ask a question about your software or courses…')
            }
            onBlur={() => setTimeout(() => setPlus(false), 150)}
            onKeyDownExtra={(e) => {
                if (!panelOpen && e.key === 'ArrowUp' && draft === '' && !busy && items.length > 0) {
                    const last = items.at(-1);
                    const lastKey = last?.id ?? String(last?.key ?? items.length - 1);
                    if (last) {
                        e.preventDefault();
                        setEditingKey(lastKey);
                        return true;
                    }
                }
                if (panelOpen && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                    e.preventDefault();
                    const at = choosable.indexOf(activeCmd);
                    const next = e.key === 'ArrowDown' ? (at + 1) % choosable.length : (at - 1 + choosable.length) % choosable.length;
                    setActiveCmd(choosable[next]);
                    return true;
                }
                if (panelOpen && e.key === 'Escape') {
                    e.preventDefault();
                    setPlus(false);
                    if (slash !== null) {
                        setDraft('');
                    }
                    return true;
                }
                if (panelOpen && e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing && panelItems[activeCmd]) {
                    e.preventDefault();
                    choosePanelItem(panelItems[activeCmd]);
                    return true;
                }
                return false;
            }}
            topTray={queued.length > 0 ? (
                <div className="flex flex-wrap items-center gap-1.5 px-3 pt-2.5">
                    <ChatQueuedPills queued={queued} onRemove={(idx) => setQueued((now) => now.filter((_, i) => i !== idx))} />
                </div>
            ) : null}
            leftActions={(
                <>
                    <IconButton
                        size={compact ? 'sm' : 'default'}
                        label={plus ? __('Close') : __('Add')}
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => { setPlus((now) => !now); textareaRef.current?.focus(); }}
                        aria-expanded={plus}
                    >
                        <Plus className={cn('transition-transform duration-150', plus && 'rotate-45')} />
                    </IconButton>
                    {scopePicker}
                    {compact && lesson && (
                        <Tooltip label={lesson.title} side="bottom">
                            <span className="inline-flex min-w-0 max-w-44 items-center gap-1 rounded-full bg-[var(--ds-fill-ghost-hover)] px-2 py-0.5 text-[12px] font-medium text-[var(--ds-text-secondary)]">
                                <Sparkles className="size-3 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                <span className="truncate">{lesson.title}</span>
                            </span>
                        </Tooltip>
                    )}
                </>
            )}
            rightActions={(
                <>
                    <ChatDictation
                        size={compact ? 'sm' : 'default'}
                        disabled={false}
                        endpoint={`/api/workspaces/${workspace.id}/assistant/transcriptions`}
                        liveSessionEndpoint={`/api/workspaces/${workspace.id}/dictation/session`}
                        value={draft}
                        onChange={setDraft}
                    />
                    {voiceSession && (
                        <IconButton
                            size={compact ? 'sm' : 'default'}
                            label={__('Talk')}
                            onClick={startVoice}
                            disabled={busy}
                            data-testid="assistant-live-voice"
                        >
                            <AudioLines />
                        </IconButton>
                    )}
                </>
            )}
            panel={panelOpen ? <ChatComposerPanel items={panelItems} active={activeCmd} onChoose={choosePanelItem} onHover={setActiveCmd} /> : null}
        />
    );

    const footerHint = __('Answers come from your company courses and internal SOPs.');

    const defaultHeaderLeft = compact ? (
        <span className="flex min-w-0 items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
            <Sparkles className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
            <span className="truncate">{lesson ? __('Ask about this lesson') : __('Ask about this course')}</span>
        </span>
    ) : (
        <>
            <UnfoldSidebar />
            <span className="flex min-w-0 items-center gap-2 px-1 text-base font-medium text-[var(--ds-text-primary)]">
                <Sparkles className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                <span className="truncate">{__('Assistant')}</span>
            </span>
        </>
    );

    const defaultHeaderRight = (
        <>
            {items.length > 0 && (
                <IconButton size={compact ? 'sm' : 'default'} label={__('Export conversation (.md)')} onClick={exportMarkdown} data-testid="export-assistant-thread">
                    <Download />
                </IconButton>
            )}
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
        <div className={cn('flex min-h-0 flex-1 flex-col bg-[var(--ds-surface-1)]', className)} data-testid="learner-assistant-chat">
            <ChatHeader
                left={headerLeft || defaultHeaderLeft}
                right={defaultHeaderRight}
                compact={compact}
                page={!compact}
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
                            title={headerLeft ? (lesson ? __('Ask about this lesson') : __('Ask about this course')) : null}
                            subtitle={__('The assistant answers from your company courses only and takes you straight to the right moment.')}
                            items={starters}
                            onPick={sendText}
                            disabled={busy}
                        />
                    </ChatThreadViewport>
                ) : (
                    <div className="flex min-h-0 flex-1 flex-col">
                        <div className="chat-scroll flex min-h-0 flex-1 flex-col items-center justify-center overflow-y-auto px-4 py-8">
                            <div className={cn(CHAT_COLUMN, 'grid gap-6')}>
                                <div className="grid gap-1.5 text-center">
                                    <span className="mx-auto grid size-10 place-items-center rounded-2xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                        <Sparkles className="size-5" aria-hidden />
                                    </span>
                                    <h1 className="text-2xl font-semibold tracking-tight text-[var(--ds-text-primary)]">
                                        {__('Ask about your software')}
                                    </h1>
                                    <p className="mx-auto max-w-lg text-sm text-[var(--ds-text-secondary)]">
                                        {__('Ask about your software: the assistant answers from the courses of your company, and takes you to the right moment of the video.')}
                                    </p>
                                </div>
                                <ChatStarterList
                                    items={starters}
                                    onPick={sendText}
                                    disabled={busy}
                                />
                                {composer}
                                <p className="text-center text-xs text-[var(--ds-text-muted)]">{footerHint}</p>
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
                    {items.map((item, idx) => {
                        const itemKey = item.id ?? String(item.key ?? idx);
                        return (
                            <LearnerExchange
                                key={itemKey}
                                itemKey={itemKey}
                                item={item}
                                last={!busy && idx === items.length - 1}
                                busy={busy}
                                compact={compact}
                                course={activeCourse}
                                onSource={onSource}
                                onRetry={sendText}
                                editing={editingKey === itemKey}
                                onStartEdit={(k) => setEditingKey(k)}
                                onCancelEdit={() => setEditingKey(null)}
                                onSubmitEdit={(nextText) => {
                                    setEditingKey(null);
                                    sendText(nextText);
                                }}
                                feedback={feedbackMap[itemKey] ?? null}
                                onRate={rateAnswer}
                                linkOf={linkOf}
                            />
                        );
                    })}
                    {followUps.length > 0 && (
                        <ChatFollowUps
                            items={followUps}
                            onPick={sendText}
                            disabled={busy}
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
