import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ArrowUp, Check, CircleAlert, FileText, Loader2, MessageSquarePlus, PanelRight, PanelRightClose, Wrench, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { Forbidden, LoadError, Loading } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';

/**
 * The thread of the creator, after the chat of Avatawork: the threads on the
 * left, the conversation in the middle, the canvas on the right. The page only
 * reads the events of the thread: Claude answers on the server, a closed tab
 * stops nothing, and coming back reads on from the last event.
 */

/** The actions that wait for a click, as the server lists them (ConversationToolbox::CONFIRMED). */
const toolLabels = () => ({
    validate_scenario: __('Validate the scenario'),
    start_recording: __('Start the recording'),
    publish_content: __('Publish'),
    assign_course: __('Assign the course'),
    send_to_learners: __('Send to the employees'),
});

const toolLabel = (name) => toolLabels()[name] || name;

function Markdown({ text }) {
    const html = useMemo(() => markdownToHtml(text || ''), [text]);
    // markdownToHtml renders without raw HTML and sanitizes what it renders.
    return <div className="prose prose-sm max-w-none dark:prose-invert [&_p]:my-2 first:[&_p]:mt-0" dangerouslySetInnerHTML={{ __html: html }} />;
}

/** The click of the creator: the only way an action that waits runs. */
function ConfirmationCard({ call, onDecide }) {
    const [busy, setBusy] = useState(null);
    const decide = async (decision) => {
        setBusy(decision);
        try {
            await onDecide(call, decision);
        } finally {
            setBusy(null);
        }
    };
    const pending = call.status === 'pending';

    return (
        <Card className={cn('my-2 grid gap-3 p-4', pending && 'border-primary/50')} data-testid="confirmation">
            <div className="flex items-center gap-2">
                <CircleAlert className="size-4 text-primary" />
                <p className="text-sm font-medium">{toolLabel(call.name)}</p>
                {!pending && (
                    <Badge variant={call.status === 'done' ? 'success' : 'outline'} className="ml-auto">
                        {call.status === 'done' ? __('Confirmed') : call.status === 'cancelled' ? __('Cancelled') : __('Failed')}
                    </Badge>
                )}
            </div>
            {pending && (
                <>
                    <p className="text-sm text-muted-foreground">{__('Nothing happens until you confirm. Typing yes is not enough: use the buttons.')}</p>
                    <div className="flex justify-end gap-2">
                        <Button variant="outline" size="sm" busy={busy === 'cancel'} disabled={busy !== null} onClick={() => decide('cancel')}>
                            <X />{__('Cancel')}
                        </Button>
                        <Button size="sm" busy={busy === 'confirm'} disabled={busy !== null} onClick={() => decide('confirm')}>
                            <Check />{__('Confirm')}
                        </Button>
                    </div>
                </>
            )}
        </Card>
    );
}

function ToolChip({ call }) {
    const running = call.status === 'running';
    return (
        <span className="mr-2 inline-flex items-center gap-1.5 rounded-full border border-border px-2.5 py-0.5 text-xs text-muted-foreground">
            {running ? <Loader2 className="size-3 animate-spin" /> : <Wrench className="size-3" />}
            {toolLabel(call.name)}
            {call.status === 'failed' && <span className="text-destructive">· {__('failed')}</span>}
        </span>
    );
}

function Message({ message, onDecide }) {
    if (message.role === 'user') {
        return (
            <div className="flex justify-end">
                <div className="max-w-[85%] whitespace-pre-wrap rounded-2xl bg-muted px-4 py-2.5 text-sm">{message.text}</div>
            </div>
        );
    }
    const cards = message.tool_calls.filter((call) => call.confirm);
    const chips = message.tool_calls.filter((call) => !call.confirm);

    return (
        <div className="grid gap-1" data-testid="assistant-message">
            {message.text && <Markdown text={message.text} />}
            {message.status === 'streaming' && !message.text && <Loader2 className="size-4 animate-spin text-muted-foreground" />}
            {chips.length > 0 && <div>{chips.map((call) => <ToolChip key={call.tool_use_id} call={call} />)}</div>}
            {cards.map((call) => <ConfirmationCard key={call.tool_use_id} call={call} onDecide={onDecide} />)}
            {message.status === 'failed' && <p className="text-sm text-destructive">{message.error || __('The answer could not be finished.')}</p>}
        </div>
    );
}

/** Folds an event of the thread into the messages shown, as the server ordered them. */
function applyEvent(messages, type, data) {
    const update = (id, change) => messages.map((m) => (m.id === id ? { ...m, ...change(m) } : m));
    const withCall = (call, confirm) => messages.map((m) => {
        const known = m.tool_calls.some((c) => c.tool_use_id === call.tool_use_id);
        if (!known && !(m.role === 'assistant' && m === messages.findLast((x) => x.role === 'assistant'))) {
            return m;
        }
        const calls = known
            ? m.tool_calls.map((c) => (c.tool_use_id === call.tool_use_id ? { ...c, ...call } : c))
            : [...m.tool_calls, { ...call, confirm }];
        return { ...m, tool_calls: calls };
    });

    switch (type) {
        case 'user-message':
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [...messages, { id: data.message_id, role: 'user', text: data.text, status: 'complete', tool_calls: [] }];
        case 'message':
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [...messages, { id: data.message_id, role: 'assistant', text: '', status: 'streaming', tool_calls: [] }];
        case 'text-delta':
            return update(data.message_id, (m) => ({ text: m.text + data.text }));
        case 'tool-call':
            return withCall({ ...data, status: 'running' }, false);
        case 'confirmation':
            return withCall(data, true);
        case 'tool-result':
            return withCall(data, data.status !== 'done' && data.status !== 'failed' ? true : undefined);
        case 'error': {
            const last = messages.findLast((m) => m.role === 'assistant');
            return last ? update(last.id, () => ({ status: 'failed', error: data.message })) : messages;
        }
        case 'finish': {
            const last = messages.findLast((m) => m.role === 'assistant');
            return last && last.status === 'streaming' ? update(last.id, () => ({ status: data.status === 'failed' ? 'failed' : 'complete' })) : messages;
        }
        default:
            return messages;
    }
}

const TYPES = ['user-message', 'message', 'text-delta', 'tool-call', 'confirmation', 'tool-result', 'error', 'finish'];

/** One thread: what it showed, then its events, live while Claude answers. */
function Thread({ workspace, id, onChanged }) {
    const path = `/api/workspaces/${workspace.id}/conversations/${id}`;
    const [messages, setMessages] = useState(null);
    const [running, setRunning] = useState(false);
    const [error, setError] = useState(null);
    const [text, setText] = useState('');
    const [sending, setSending] = useState(false);
    const cursor = useRef(0);
    const source = useRef(null);
    const bottom = useRef(null);

    const close = () => {
        source.current?.close();
        source.current = null;
    };

    /** Reads the events from the last one seen; the browser reconnects by itself with Last-Event-ID. */
    const listen = useCallback(() => {
        close();
        const events = new EventSource(`${path}/events?after=${cursor.current}`);
        source.current = events;
        for (const type of TYPES) {
            events.addEventListener(type, (event) => {
                cursor.current = Math.max(cursor.current, Number(event.lastEventId) || 0);
                const data = JSON.parse(event.data);
                setMessages((current) => applyEvent(current || [], type, data));
                if (type === 'finish') {
                    setRunning(false);
                    close();
                    onChanged();
                }
            });
        }
    }, [path, onChanged]);

    useEffect(() => {
        let alive = true;
        setMessages(null);
        setError(null);
        api('GET', path).then((thread) => {
            if (!alive) {
                return;
            }
            const confirmed = new Set(Object.keys(toolLabels()));
            setMessages(thread.messages.map((m) => ({
                ...m,
                tool_calls: m.tool_calls.map((call) => ({ ...call, confirm: confirmed.has(call.name) })),
            })));
            cursor.current = thread.last_event;
            setRunning(thread.running);
            if (thread.running) {
                listen();
            }
        }).catch((e) => alive && setError(e));

        return () => {
            alive = false;
            close();
        };
    }, [path, listen]);

    useEffect(() => {
        bottom.current?.scrollIntoView({ block: 'end' });
    }, [messages]);

    const send = async (event) => {
        event?.preventDefault();
        const value = text.trim();
        if (!value || running || sending) {
            return;
        }
        setSending(true);
        try {
            const sent = await api('POST', `${path}/messages`, { text: value });
            cursor.current = Math.max(cursor.current, sent.after);
            setText('');
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('Claude is still answering. Wait for the end of the answer.') : humanError(e));
        } finally {
            setSending(false);
        }
    };

    const decide = async (call, decision) => {
        try {
            const answer = await api('POST', `${path}/tool-calls/${call.tool_call_id}`, { decision });
            cursor.current = Math.max(cursor.current, answer.after);
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'tool_call_decided' ? __('This action was already decided.') : humanError(e));
        }
    };

    if (error) {
        return <div className="p-6"><LoadError error={error} retry={() => window.location.reload()} /></div>;
    }
    if (!messages) {
        return <div className="p-6"><Loading /></div>;
    }

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="min-h-0 flex-1 overflow-y-auto">
                <div className="mx-auto grid w-full max-w-3xl gap-5 px-4 py-6" data-testid="thread">
                    {messages.length === 0 && (
                        <div className="py-16 text-center">
                            <p className="text-lg font-medium">{__('What tutorial do you need?')}</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                {__('Describe it in one sentence: the software, and what the video should show.')}
                            </p>
                        </div>
                    )}
                    {messages.map((message) => <Message key={message.id} message={message} onDecide={decide} />)}
                    <div ref={bottom} />
                </div>
            </div>
            <form onSubmit={send} className="mx-auto w-full max-w-3xl px-4 pb-4">
                <div className="flex items-end gap-2 rounded-2xl border border-border bg-background p-2 shadow-sm focus-within:ring-2 focus-within:ring-ring">
                    <Textarea
                        aria-label={__('Your message')}
                        className="max-h-48 min-h-10 flex-1 resize-none border-0 bg-transparent shadow-none focus-visible:ring-0"
                        rows={1}
                        value={text}
                        placeholder={__('Ask for a tutorial, correct a scenario…')}
                        onChange={(e) => setText(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                                send(e);
                            }
                        }}
                    />
                    <Button type="submit" size="icon" busy={sending} disabled={!text.trim() || running} aria-label={__('Send')}>
                        {running ? <Loader2 className="animate-spin" /> : <ArrowUp />}
                    </Button>
                </div>
                <p className="mt-1.5 text-center text-xs text-muted-foreground">
                    {running ? __('Claude is answering. You can close this page: the answer goes on.') : __('Enter sends, Shift+Enter goes to a new line.')}
                </p>
            </form>
        </div>
    );
}

/** On the right, as in Avatawork: here the scenario of the request (step 4 of lot 3). */
function Canvas({ onClose }) {
    return (
        <aside className="flex w-full flex-col border-l border-border bg-sidebar md:w-96" aria-label={__('Canvas')} data-testid="canvas">
            <div className="flex h-12 items-center gap-2 border-b border-border px-3">
                <FileText className="size-4" />
                <p className="text-sm font-medium">{__('Scenario')}</p>
                <Button variant="ghost" size="icon" className="ml-auto" onClick={onClose} aria-label={__('Close the canvas')}>
                    <PanelRightClose />
                </Button>
            </div>
            <div className="flex flex-1 items-center justify-center p-6 text-center text-sm text-muted-foreground">
                {__('The scenario of the request will show here, step by step, with its screenshots.')}
            </div>
        </aside>
    );
}

function Threads({ threads, current, onNew, creating }) {
    return (
        <aside className="hidden w-64 shrink-0 flex-col border-r border-border md:flex" aria-label={__('Conversations')}>
            <div className="p-2">
                <Button variant="outline" className="w-full justify-start" onClick={onNew} busy={creating}>
                    <MessageSquarePlus />{__('New conversation')}
                </Button>
            </div>
            <nav className="grid min-h-0 flex-1 content-start gap-0.5 overflow-y-auto px-2 pb-2" data-testid="threads">
                {threads.map((thread) => (
                    <Link
                        key={thread.id}
                        to={`/app/chat/${thread.id}`}
                        className={cn(
                            'truncate rounded-md px-3 py-2 text-sm hover:bg-muted',
                            thread.id === current && 'bg-muted font-medium',
                        )}
                    >
                        {thread.title || __('New conversation')}
                    </Link>
                ))}
            </nav>
        </aside>
    );
}

export function Chat() {
    const { role, workspace } = useSession();
    const { id } = useParams();
    const navigate = useNavigate();
    const allowed = role !== 'learner';
    const base = `/api/workspaces/${workspace.id}/conversations`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', base) : null), workspace.id);
    const [creating, setCreating] = useState(false);
    const [canvas, setCanvas] = useState(false);
    const threads = data?.data || [];

    const create = useCallback(async () => {
        setCreating(true);
        try {
            const thread = await api('POST', base, {});
            await reload();
            navigate(`/app/chat/${thread.id}`);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setCreating(false);
        }
    }, [base, navigate, reload]);

    // Without a thread in the address: the latest one, or a new one.
    useEffect(() => {
        if (!allowed || id || !data) {
            return;
        }
        if (threads.length > 0) {
            navigate(`/app/chat/${threads[0].id}`, { replace: true });
        } else if (!creating) {
            create();
        }
    }, [allowed, id, data]); // eslint-disable-line react-hooks/exhaustive-deps

    if (!allowed) {
        return <div className="p-6"><Forbidden /></div>;
    }
    if (error) {
        return <div className="p-6"><LoadError error={error} retry={reload} /></div>;
    }
    if (loading && !data) {
        return <div className="p-6"><Loading /></div>;
    }

    return (
        <div className="flex h-full min-h-0">
            <Threads threads={threads} current={id} onNew={create} creating={creating} />
            <section className="flex min-w-0 flex-1 flex-col">
                <div className="flex h-12 shrink-0 items-center gap-2 border-b border-border px-3">
                    <p className="truncate text-sm font-medium">{threads.find((t) => t.id === id)?.title || __('New conversation')}</p>
                    <div className="ml-auto flex shrink-0 items-center">
                        <Button variant="ghost" size="icon" className="md:hidden" onClick={create} aria-label={__('New conversation')}>
                            <MessageSquarePlus />
                        </Button>
                        <Button variant="ghost" size="icon" onClick={() => setCanvas((open) => !open)} aria-label={__('Show the scenario')} aria-pressed={canvas}>
                            <PanelRight />
                        </Button>
                    </div>
                </div>
                {id ? <Thread key={id} workspace={workspace} id={id} onChanged={reload} /> : <div className="p-6"><Loading /></div>}
            </section>
            {canvas && <Canvas onClose={() => setCanvas(false)} />}
        </div>
    );
}

