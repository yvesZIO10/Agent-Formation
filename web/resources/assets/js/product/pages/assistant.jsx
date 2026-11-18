import { Fragment, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUp, BookOpen, Clapperboard, FileText, Sparkles } from 'lucide-react';
import { __ } from '../../base/translate';
import { getCsrfToken } from '../../helpers';
import { LoadError, Loading, PageHeader } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Textarea } from '../ui/input';
import { Card } from '../ui/misc';

/** « 1:05 », the moment of a step in its video. */
const clock = (ms) => `${Math.floor(ms / 60000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, '0')}`;

/**
 * One question sent, its answer read as the assistant writes it (server-sent `delta`, then `done` or `error`).
 * Resolves with the question as the platform kept it.
 */
async function ask(workspaceId, body, onText) {
    const csrf = getCsrfToken();
    const response = await fetch(`/api/workspaces/${workspaceId}/assistant/questions`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream', ...(csrf ? { 'X-CSRF-Token': decodeURIComponent(csrf) } : {}) },
        body: JSON.stringify(body),
    });
    if (!response.ok || !response.body) {
        let error = { code: 'unexpected_error' };
        try {
            error = await response.json();
        } catch {
            // An empty or HTML answer: the plain message.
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

/** The last two parts of « Course › Lesson › Step »: what the card names. */
const shortLabel = (label) => label.split(' › ').slice(-2).join(' › ');

function Source({ n, source, here, linkOf }) {
    const Icon = ['step', 'transcript'].includes(source.kind) ? Clapperboard : source.kind === 'course' ? BookOpen : FileText;
    const body = (
        <>
            <span className="flex size-5 shrink-0 items-center justify-center rounded bg-fill-2 text-[11px] font-semibold tabular-nums text-label-2">{n}</span>
            <Icon className="size-4 shrink-0 text-label-2" aria-hidden />
            <span className="line-clamp-2 min-w-0 flex-1 break-words">{shortLabel(source.label)}</span>
            {source.start_ms !== null && source.start_ms !== undefined && <span className="shrink-0 tabular-nums text-xs text-label-2">{__('at :time', { time: clock(source.start_ms) })}</span>}
        </>
    );
    const style = 'flex w-full items-center gap-2 rounded-lg border border-stroke px-3 py-2 text-left text-sm transition-colors duration-150 hover:bg-fill-1';
    // In the course read, its lesson opens there, at its moment; another course opens on its own page.
    return here
        ? <button type="button" className={style} onClick={() => here(source)}>{body}</button>
        : <Link to={linkOf(source)} className={style}>{body}</Link>;
}

/** The answer, its « [1] » made small marks that name their source. */
function Answer({ text, sources }) {
    return (
        <p className="whitespace-pre-line break-words text-sm leading-relaxed text-label-1">
            {text.split(/(\[\d+\])/).map((part, i) => {
                const n = part.match(/^\[(\d+)\]$/)?.[1];
                if (!n) {
                    return <Fragment key={i}>{part}</Fragment>;
                }
                const source = sources[Number(n) - 1];
                return <sup key={i} className="ml-0.5 rounded bg-fill-2 px-1 text-[10px] font-semibold text-label-2" title={source ? source.label : undefined}>{n}</sup>;
            })}
        </p>
    );
}

function Exchange({ item, course, onSource, linkOf }) {
    return (
        <li className="grid grid-cols-1 gap-3" data-testid="assistant-exchange">
            <p className="max-w-[85%] justify-self-end whitespace-pre-line rounded-2xl rounded-br-md bg-fill-2 px-4 py-2.5 text-sm text-label-1">{item.question}</p>
            <div className="grid grid-cols-1 gap-3">
                {item.status === 'answered' && <Answer text={item.answer} sources={item.sources} />}
                {item.status === 'pending' && (item.answer
                    ? <Answer text={item.answer} sources={[]} />
                    : <p className="flex items-center gap-2 text-sm text-label-2"><Sparkles className="size-4 animate-pulse" aria-hidden />{__('The assistant looks in your courses…')}</p>)}
                {item.status === 'unanswered' && (
                    <p className="rounded-lg bg-fill-1 px-4 py-3 text-sm text-label-2">
                        {__('I did not find the answer in your courses. Your question is kept for the creators: it may become a tutorial.')}
                    </p>
                )}
                {item.status === 'failed' && <p className="text-sm text-destructive">{item.error ?? __('The assistant could not answer. Try again in a moment.')}</p>}
                {item.sources?.length > 0 && (
                    <div className="grid grid-cols-1 gap-1.5">
                        <span className="text-xs font-medium text-label-3">{__('Sources')}</span>
                        {item.sources.map((source, i) => <Source key={i} n={i + 1} source={source} here={onSource && course && source.course === course.id ? onSource : null} linkOf={linkOf} />)}
                    </div>
                )}
            </div>
        </li>
    );
}

/**
 * The thread of the assistant of the learners (lot 7, PR 2): one's questions, each answer with its sources, a field
 * to ask. In a course, only what was asked from it, and its sources open beside.
 */
export function AssistantThread({ workspace, course = null, lesson = null, onSource = null, linkOf = sourceLink }) {
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/workspaces/${workspace.id}/assistant/questions`), `assistant-${workspace.id}`);
    const [asked, setAsked] = useState([]);
    const [draft, setDraft] = useState('');
    const [busy, setBusy] = useState(false);
    const end = useRef(null);
    const kept = (data?.data ?? []).filter((q) => !course || q.course === course.id);
    const items = [...kept, ...asked];
    const left = data ? Math.max(0, data.left - asked.filter((q) => q.status !== 'failed').length) : null;

    useEffect(() => {
        end.current?.scrollIntoView({ block: 'nearest' });
    }, [items.length, asked.at(-1)?.answer]);

    const send = async () => {
        const question = draft.trim();
        if (!question || busy) {
            return;
        }
        // A question asked just after an answer here follows it: « and to underline? ».
        const before = asked.filter((q) => q.status === 'answered').at(-1);
        const key = Date.now();
        const update = (change) => setAsked((all) => all.map((q) => (q.key === key ? { ...q, ...change(q) } : q)));
        setAsked((all) => [...all, { key, question, answer: '', status: 'pending', sources: [] }]);
        setDraft('');
        setBusy(true);
        try {
            const done = await ask(workspace.id, { question, course: course?.id, lesson: lesson?.id, follows: before?.id }, (text) => update((q) => ({ answer: q.answer + text })));
            update(() => done);
        } catch (e) {
            update(() => ({ status: 'failed', error: e.message }));
        } finally {
            setBusy(false);
        }
    };

    if (loading && !data) {
        return <Loading />;
    }
    if (error && !data) {
        return <LoadError error={error} retry={reload} />;
    }
    return (
        <div className="grid min-w-0 grid-cols-1 gap-4">
            {items.length === 0
                ? (
                    <div className="grid justify-items-start gap-1 rounded-lg bg-fill-1 p-4 text-sm">
                        <span className="flex items-center gap-2 font-medium"><Sparkles className="size-4" aria-hidden />{course ? __('A question about this course?') : __('Ask about your software')}</span>
                        <span className="text-label-2">{__('The assistant answers from the courses of your company only, and shows where it found it.')}</span>
                    </div>
                )
                : <ul className="grid grid-cols-1 gap-6">{items.map((item) => <Exchange key={item.id ?? item.key} item={item} course={course} onSource={onSource} linkOf={linkOf} />)}</ul>}
            <div ref={end} />
            <form
                className="grid grid-cols-1 gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    send();
                }}
            >
                <div className="relative">
                    <Textarea
                        aria-label={__('Your question')}
                        placeholder={__('How do I cancel an invoice already validated?')}
                        value={draft}
                        maxLength={1000}
                        rows={2}
                        className="resize-none pr-12"
                        onChange={(e) => setDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                send();
                            }
                        }}
                    />
                    <Button type="submit" size="icon" className="absolute bottom-2 right-2 size-8" disabled={!draft.trim() || busy || left === 0} aria-label={__('Ask')}><ArrowUp /></Button>
                </div>
                {left !== null && (
                    <p className={cn('text-xs', left === 0 ? 'text-destructive' : 'text-label-3')}>
                        {left === 0 ? __('No question left today. The counter starts again at midnight.') : left === 1 ? __('1 question left today') : __(':n questions left today', { n: left })}
                    </p>
                )}
            </form>
        </div>
    );
}

/** The assistant of the learners, in the menu of every member. */
export function Assistant() {
    const { workspace } = useSession();
    return (
        <>
            <PageHeader title={__('Assistant')} description={__('Ask about your software: the assistant answers from the courses of your company, and takes you to the right moment of the video.')} />
            <Card className="max-w-3xl p-4 sm:p-6">
                <AssistantThread workspace={workspace} />
            </Card>
        </>
    );
}
