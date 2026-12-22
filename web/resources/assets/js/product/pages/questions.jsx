import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconCircleCheck as CheckCircle2, IconLoader2 as Loader2, IconMessageQuestion as MessageCircleQuestion, IconMessages as MessagesSquare, IconPlus as Plus, IconSearch as Search, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { ConfirmDialog, EmptyState, Forbidden, LoadError, Loading, PageHeader, NextStep } from '../common';
import { api, canSeeTeams, cn, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Input, Label, SearchField } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Editor } from './lesson-notes';
import { HiddenNote, ReportButton } from './moderation';

const when = (s) => new Date(s * 1000).toLocaleDateString(document.documentElement.lang, { dateStyle: 'medium' });
/** « 1:05 », the second of the video where it was asked. */
const clock = (ms) => {
    const s = Math.floor(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

function Markdown({ text }) {
    return (
        <div
            className="prose-thread min-w-0 break-words text-sm"
            // The Markdown is sanitised by markdownToHtml, as in a text lesson.
            // eslint-disable-next-line react/no-danger
            dangerouslySetInnerHTML={{ __html: markdownToHtml(text) }}
        />
    );
}

/** The lesson and the second, a click that plays it again; the course too, on the page of the company. */
function Where({ question, onJump, course = false }) {
    return (
        <span className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs text-[var(--ds-text-muted)]">
            {course && <span className="truncate font-medium text-[var(--ds-text-secondary)]">{question.course.title}</span>}
            {question.lesson && <span className="truncate">{question.lesson.title}</span>}
            {question.at_ms !== null && (onJump
                ? (
                    <button
                        type="button"
                        onClick={() => onJump(question.lesson.id, question.at_ms)}
                        className="rounded bg-[var(--ds-brand)]/10 px-1.5 font-medium leading-5 text-[var(--ds-brand)] tabular-nums hover:bg-[var(--ds-brand)]/15"
                        aria-label={__('Play from :time', { time: clock(question.at_ms) })}
                    >
                        {clock(question.at_ms)}
                    </button>
                )
                : <span className="rounded bg-[var(--ds-fill-nav-active)] px-1.5 leading-5 tabular-nums">{clock(question.at_ms)}</span>)}
        </span>
    );
}

/** A line of a list of questions: its title, where, who, how many answers, solved or not. */
function QuestionRow({ question, onOpen, course = false }) {
    return (
        <li>
            <button type="button" onClick={() => onOpen(question)} className="grid w-full gap-1 rounded-lg px-3 py-2.5 text-left transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)]" data-testid="question-row">
                <span className="flex items-start gap-2">
                    <span className="min-w-0 flex-1 break-words text-sm font-medium">{question.title}</span>
                    {question.hidden && <span className="shrink-0 text-xs text-[var(--ds-yellow)]">{__('Hidden')}</span>}
                    {question.solved && <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-label={__('Answered')} />}
                </span>
                {question.excerpt && <span className="line-clamp-2 text-xs text-[var(--ds-text-secondary)]">{question.excerpt}</span>}
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--ds-text-muted)]">
                    <Where question={question} course={course} />
                    <span>{question.author} · {when(question.created_at)}</span>
                    <span className="inline-flex items-center gap-1"><MessagesSquare className="size-3" aria-hidden />{question.answers}</span>
                </span>
            </button>
        </li>
    );
}

/** One question, its answers, the one kept first; answer it, keep an answer. */
export function QuestionThread({ path, id, onJump, onBack, onChanged }) {
    const url = `${path}/questions/${id}`;
    const { data, error, loading, reload } = useResource(() => api('GET', url), url);
    const [fresh, setFresh] = useState(null);
    const [body, setBody] = useState('');
    const [round, setRound] = useState(0);
    const [busy, setBusy] = useState(false);
    const question = fresh?.id === id ? fresh : data?.data;
    if (loading && !data) {
        return <Loading rows={2} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    if (!question) {
        return null;
    }
    const send = async () => {
        setBusy(true);
        try {
            setFresh((await api('POST', `${url}/answers`, { body })).data);
            setBody('');
            setRound((n) => n + 1);
            onChanged?.();
            toast.success(question.mine ? __('Answer published.') : __('Answer published: the author of the question is told.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    const keep = async (answer) => {
        try {
            setFresh((await api('PUT', `${url}/accepted`, { answer })).data);
            onChanged?.();
            toast.success(answer ? __('Answer kept.') : __('The answer is no longer kept.'));
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    const deleteQuestion = async () => {
        await api('DELETE', url);
        toast.success(__('Question deleted.'));
        onChanged?.();
        onBack?.();
    };
    const deleteAnswer = async (answerId) => {
        setFresh((await api('DELETE', `${url}/answers/${answerId}`)).data);
        toast.success(__('Answer deleted.'));
        onChanged?.();
    };
    return (
        <div className="motion-fade grid gap-4" data-testid="question-thread">
            {onBack && (
                <Button variant="ghost" size="sm" className="-ml-2 justify-self-start" onClick={onBack}><ArrowLeft />{__('All the questions')}</Button>
            )}
            <div className="grid gap-2">
                <h3 className="break-words font-sans text-base font-semibold">{question.title}</h3>
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--ds-text-muted)]">
                    <Where question={question} onJump={onJump} />
                    <span>{question.author} · {when(question.created_at)}</span>
                </span>
                {question.hidden && <HiddenNote />}
                {question.body && <Markdown text={question.body} />}
                <div className="flex flex-wrap items-center gap-1">
                    {!question.mine && <ReportButton path={path} kind="question" id={question.id} />}
                    {question.can_delete && (
                        <ConfirmDialog
                            trigger={(
                                <Button variant="ghost" size="sm" className="text-[var(--ds-danger)]" data-testid="question-delete-btn">
                                    <Trash2 />{__('Delete')}
                                </Button>
                            )}
                            title={__('Delete this question?')}
                            description={__('The question and all of its answers will be permanently deleted.')}
                            confirm={__('Delete')}
                            onConfirm={deleteQuestion}
                        />
                    )}
                </div>
            </div>
            <div className="grid gap-1">
                <h4 className="text-sm font-semibold">
                    {question.answers.length === 0 ? __('No answer yet') : question.answers.length === 1 ? __('1 answer') : __(':n answers', { n: question.answers.length })}
                </h4>
                <ul className="grid divide-y divide-[var(--ds-border-divider)]">
                    {question.answers.map((a) => (
                        <li key={a.id} className={cn('grid gap-2 py-3', a.accepted && '-mx-3 rounded-lg border-l-0 bg-[var(--ds-brand)]/5 px-3')} data-testid="answer">
                            <span className="flex flex-wrap items-center gap-2 text-xs text-[var(--ds-text-muted)]">
                                <span className="font-medium text-[var(--ds-text-primary)]">{a.author}</span>
                                {a.staff && <Badge variant="outline">{__('Training team')}</Badge>}
                                <span>{when(a.created_at)}</span>
                                {a.accepted && <span className="inline-flex items-center gap-1 font-medium text-[var(--ds-brand)]"><CheckCircle2 className="size-3.5" aria-hidden />{__('Answer kept')}</span>}
                            </span>
                            {a.hidden && <HiddenNote />}
                            <Markdown text={a.body} />
                            <span className="flex flex-wrap items-center gap-1">
                                {question.can_accept && !a.hidden && (
                                    <Button variant="ghost" size="sm" onClick={() => keep(a.accepted ? null : a.id)}>
                                        {a.accepted ? __('No longer keep it') : <><CheckCircle2 />{__('Keep this answer')}</>}
                                    </Button>
                                )}
                                {!a.mine && <ReportButton path={path} kind="answer" id={a.id} />}
                                {a.can_delete && (
                                    <ConfirmDialog
                                        trigger={(
                                            <Button variant="ghost" size="sm" className="text-[var(--ds-danger)]" data-testid={`answer-delete-${a.id}`}>
                                                <Trash2 />{__('Delete')}
                                            </Button>
                                        )}
                                        title={__('Delete this answer?')}
                                        description={__('This answer will be permanently deleted.')}
                                        confirm={__('Delete')}
                                        onConfirm={() => deleteAnswer(a.id)}
                                    />
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
            {!question.hidden && (<div className="grid gap-2">
                <Label>{__('Your answer')}</Label>
                <Editor key={`${id}:${round}`} content="" onChange={setBody} className="h-32" placeholder={__('Explain, point to a lesson or a moment.')} />
                <Button size="sm" className="justify-self-start" busy={busy} disabled={!body.trim()} onClick={send}>{__('Publish the answer')}</Button>
            </div>)}
        </div>
    );
}

/** Ask one: a title, the details if needed, on the lesson and at the second of the video. */
function AskForm({ path, lesson, playing, now, onAsked, onCancel }) {
    const [title, setTitle] = useState('');
    const [body, setBody] = useState('');
    const [busy, setBusy] = useState(false);
    const at = playing ? Math.round(now()) : null;
    const ask = async () => {
        setBusy(true);
        try {
            const { data } = await api('POST', `${path}/questions`, { title, body, lesson: lesson.id, at_ms: at });
            toast.success(__('Question published: the training team is told.'));
            onAsked(data);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    return (
        <div className="motion-fade grid gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5" data-testid="question-form">
            <div className="grid gap-1.5">
                <Label htmlFor="question-title">{__('Your question')}</Label>
                <Input id="question-title" value={title} maxLength={200} autoFocus onChange={(e) => setTitle(e.target.value)} placeholder={__('How do I apply a style to the whole document?')} className="bg-[var(--ds-surface-1)]" />
            </div>
            <div className="grid gap-1.5">
                <Label>{__('Details')} <span className="font-normal text-[var(--ds-text-muted)]">({__('optional')})</span></Label>
                <Editor content="" onChange={setBody} className="h-32" placeholder={__('What you tried, what you see.')} />
            </div>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-xs text-[var(--ds-text-muted)]">
                    {at !== null ? __('Attached to this lesson, at :time of the video.', { time: clock(at) }) : __('Attached to this lesson.')}
                    {' '}{__('Seen by everyone who follows the course.')}
                </p>
                <div className="flex flex-wrap justify-end gap-2">
                    <Button size="sm" variant="ghost" onClick={onCancel}>{__('Cancel')}</Button>
                    <Button size="sm" busy={busy} disabled={title.trim() === ''} onClick={ask}>{__('Publish the question')}</Button>
                </div>
            </div>
        </div>
    );
}

/**
 * The questions of a course beside a lesson (lot 6, palier 5, PR 3): those of the lesson or of the whole
 * course, searched; ask one, open one, answer it.
 */
export function LessonQuestions({ path, lesson, playing, now, onJump, initial = null, onCount = null }) {
    const [all, setAll] = useState(false);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [open, setOpen] = useState(initial);
    const [asking, setAsking] = useState(false);

    useEffect(() => {
        if (initial) {
            setOpen(initial);
        }
    }, [initial]);

    useEffect(() => {
        const timer = setTimeout(() => setDebouncedSearch(search.trim()), 180);
        return () => clearTimeout(timer);
    }, [search]);

    const query = new URLSearchParams({ ...(all ? {} : { lesson: lesson.id }), ...(debouncedSearch ? { q: debouncedSearch } : {}) });
    const list = `${path}/questions?${query}`;
    const { data, error, loading, reload } = useResource(() => api('GET', list), list);
    const items = data?.data ?? [];

    useEffect(() => {
        if (data && !all && !debouncedSearch) {
            onCount?.(data.data?.length ?? 0);
        }
    }, [data, all, debouncedSearch, onCount]);

    if (open) {
        return <QuestionThread path={path} id={open} onJump={onJump} onBack={() => { setOpen(null); reload(); }} />;
    }
    return (
        <div className="grid gap-3" data-testid="lesson-questions">
            <div className="flex flex-wrap items-center gap-2">
                <div className="flex rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5 text-xs" role="tablist" aria-label={__('Questions')}>
                    {[[false, __('This lesson')], [true, __('Whole course')]].map(([value, label]) => (
                        <button
                            key={label}
                            type="button"
                            role="tab"
                            aria-selected={all === value}
                            onClick={() => setAll(value)}
                            className={cn(
                                'rounded-[var(--ds-radius-xs)] px-2.5 py-1 transition-colors duration-150',
                                all === value
                                    ? 'bg-[var(--ds-surface-2)] font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]'
                                    : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <SearchField size="sm" busy={Boolean(loading && data)} className="min-w-40 flex-1" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={__('Search the questions')} aria-label={__('Search the questions')} />
                {asking ? (
                    <Button size="sm" variant="outline" onClick={() => setAsking(false)}>
                        <X />{__('Close')}
                    </Button>
                ) : (
                    <Button size="sm" onClick={() => setAsking(true)}>
                        <Plus />{__('Ask a question')}
                    </Button>
                )}
            </div>
            {asking && <AskForm path={path} lesson={lesson} playing={playing} now={now} onCancel={() => setAsking(false)} onAsked={(q) => { setAsking(false); setOpen(q.id); }} />}
            {error && <LoadError error={error} retry={reload} />}
            {loading && !data && <Loading rows={2} />}
            <div className={cn('transition-opacity duration-150', loading && data && 'opacity-60')}>
                {data && items.length === 0 && (
                    <p className="text-sm text-[var(--ds-text-muted)]">
                        {debouncedSearch ? __('No question matches.') : all ? __('No question on this course yet.') : __('No question on this lesson yet.')}
                    </p>
                )}
                {items.length > 0 && <ul className="-mx-3 grid gap-0.5">{items.map((q) => <QuestionRow key={q.id} question={q} onOpen={(one) => setOpen(one.id)} />)}</ul>}
            </div>
        </div>
    );
}

export function QuestionsPanel({ data, error, loading, reload, base }) {
    const [search, setSearch] = useSearchParams();
    const items = data?.data ?? [];
    const course = search.get('course');
    const id = search.get('question');
    const close = () => {
        setSearch({});
        reload();
    };
    return course && id
        ? (
            <Card className="min-w-0 p-4 sm:p-5">
                <QuestionThread path={`${base}/catalogue/${course}`} id={id} onBack={close} onChanged={reload} />
            </Card>
        )
        : (
            <>
                {loading && !data && <Loading />}
                {error && <LoadError error={error} retry={reload} />}
                {data && items.length === 0 && (
                    <EmptyState icon={MessageCircleQuestion} title={__('Nothing to answer')} action={<NextStep to="/app/tracking" variant="outline">Voir le suivi</NextStep>}>{__('Every question has its answer kept.')}</EmptyState>
                )}
                {items.length > 0 && (
                    <Card className="min-w-0 p-2">
                        <ul className="grid gap-0.5">
                            {items.map((q) => <QuestionRow key={q.id} question={q} course onOpen={(one) => setSearch({ course: one.course.id, question: one.id })} />)}
                        </ul>
                    </Card>
                )}
            </>
        );
}

/** « Questions à traiter » (lot 6, palier 5, PR 3): those with no answer kept, the oldest first. */
export function QuestionsToHandle() {
    const { role, workspace } = useSession();
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${base}/questions`) : null), `${workspace.id}:${allowed ? '1' : '0'}`);
    if (!allowed) {
        return <><PageHeader title={__('Questions')} /><Forbidden /></>;
    }
    return (
        <>
            <PageHeader title={__('Questions to answer')} description={__('The questions of the learners with no answer kept yet, the oldest first.')} />
            <QuestionsPanel data={data} error={error} loading={loading} reload={reload} base={base} />
        </>
    );
}
