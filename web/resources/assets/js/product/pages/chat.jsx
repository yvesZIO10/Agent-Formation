import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import { ArrowUp, Check, ChevronDown, CircleAlert, Copy, FileText, Folder, Loader2, PanelRight, Wrench, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { Forbidden, LoadError, Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { UnfoldSidebar, useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Badge } from '../ui/misc';
import { InspirationButton } from './inspiration';
import { templates } from '../templates';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../ui/dropdown-menu';

/**
 * The thread of the creator. Design and interactions: docs/DESIGN.md. The page
 * only reads the events of the thread: Claude answers on the server, a closed
 * tab stops nothing, and coming back reads on from the last event.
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

/** The models a creator can choose, as the server lists them (ConversationTurns::MODELS). */
const models = () => [
    { id: 'claude-haiku-5-5', name: 'Haiku 5.5', mode: __('Fast'), hint: __('Short answers, at the lowest cost') },
    { id: 'claude-sonnet-5-5', name: 'Sonnet 5.5', mode: __('Standard'), hint: __('The balance, by default') },
    { id: 'claude-opus-5-5', name: 'Opus 5.5', mode: __('Deep'), hint: __('For complex software and long scenarios') },
];
const DEFAULT_MODEL = 'claude-sonnet-5-5';

function ModelPicker({ value, onChange }) {
    const current = models().find((m) => m.id === value) || models()[1];
    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                className="flex h-9 items-center gap-1 rounded-md px-2 text-sm transition-colors duration-150 hover:bg-fill-1"
                aria-label={__('Choose the model')}
            >
                <span className="text-label-1">{current.name}</span>
                <span className="text-label-3">{current.mode}</span>
                <ChevronDown className="size-4 text-label-3" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" side="top" className="w-72">
                {models().map((m) => (
                    <DropdownMenuItem key={m.id} onSelect={() => onChange(m.id)} className="h-auto items-start py-2">
                        <span className="grid flex-1 gap-0.5">
                            <span><span className="text-label-1">{m.name}</span> <span className="text-label-3">{m.mode}</span></span>
                            <span className="text-xs text-label-3">{m.hint}</span>
                        </span>
                        {m.id === current.id && <Check className="mt-0.5 text-primary" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Under the composer, in its tray: the folder the thread is sorted in. */
function FolderPicker({ workspace, thread }) {
    const { folders, reload } = useConversations();
    const current = folders.find((f) => f.id === thread?.folder_id);
    const move = async (folderId) => {
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/conversations/${thread.id}`, { folder_id: folderId });
            await reload();
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    return (
        <DropdownMenu>
            <DropdownMenuTrigger className="flex h-8 items-center gap-1.5 rounded-md px-2 text-sm text-label-2 transition-colors duration-150 hover:bg-fill-2 [&_svg]:size-4">
                <Folder />{current ? current.name : __('Choose a folder')}
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="w-60">
                {folders.map((f) => (
                    <DropdownMenuItem key={f.id} onSelect={() => move(f.id)}>
                        <Folder />
                        <span className="flex-1 truncate">{f.name}</span>
                        {f.id === current?.id && <Check className="text-primary" />}
                    </DropdownMenuItem>
                ))}
                {folders.length === 0 && <p className="px-2 py-2 text-sm text-label-3">{__('Create a folder in the sidebar.')}</p>}
                <DropdownMenuItem onSelect={() => move(null)}>
                    <X />
                    <span className="flex-1">{__('No folder')}</span>
                    {!current && <Check className="text-primary" />}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The composer with its tray below, slightly narrower, as in the reference design. */
function ComposerWithTray({ composer, workspace, thread }) {
    return (
        <div>
            <div className="relative z-10">{composer}</div>
            <div className="mx-5 -mt-3 flex items-center gap-1 rounded-b-2xl bg-surface-2 px-2 pt-4 pb-1.5">
                <FolderPicker workspace={workspace} thread={thread} />
            </div>
        </div>
    );
}

/** The width of the thread and of its composer. */
const COLUMN = 'mx-auto w-full max-w-[768px] px-4';

function Markdown({ text }) {
    const html = useMemo(() => markdownToHtml(text || ''), [text]);
    // markdownToHtml renders without raw HTML and sanitizes what it renders.
    return <div className="prose-thread break-words" dangerouslySetInnerHTML={{ __html: html }} />;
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
        <div className="mt-3 grid gap-3 rounded-lg border border-stroke bg-surface p-4" data-testid="confirmation">
            <div className="flex items-center gap-2 text-sm">
                <CircleAlert className="size-[18px] text-primary" />
                <p className="font-semibold">{toolLabel(call.name)}</p>
                {!pending && (
                    <Badge variant={call.status === 'done' ? 'success' : 'outline'} className="ml-auto">
                        {call.status === 'done' ? __('Confirmed') : call.status === 'cancelled' ? __('Cancelled') : __('Failed')}
                    </Badge>
                )}
            </div>
            {pending && (
                <>
                    <p className="text-sm text-label-2">{__('Nothing happens until you confirm. Typing yes is not enough: use the buttons.')}</p>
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
        </div>
    );
}

function ToolChip({ call }) {
    return (
        <span className="mr-2 inline-flex h-7 items-center gap-1.5 rounded-full bg-fill-1 px-2.5 text-xs text-label-2">
            {call.status === 'running' ? <Loader2 className="size-3.5 animate-spin" /> : <Wrench className="size-3.5" />}
            {toolLabel(call.name)}
            {call.status === 'failed' && <span className="text-destructive">· {__('failed')}</span>}
        </span>
    );
}

/** Under a finished answer: a row of icon buttons. Copy only, for now. */
function Actions({ text }) {
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    return (
        <div className="-ml-1.5 mt-1 flex h-7 items-center gap-0.5">
            <IconButton size="sm" label={__('Copy')} onClick={copy}><Copy /></IconButton>
        </div>
    );
}

function Message({ message, onDecide }) {
    if (message.role === 'user') {
        return (
            <div className="flex justify-end">
                <div className="max-w-[85%] whitespace-pre-wrap break-words rounded-lg bg-bubble px-3 py-2.5 text-message text-label-1">{message.text}</div>
            </div>
        );
    }
    const cards = message.tool_calls.filter((call) => call.confirm);
    const chips = message.tool_calls.filter((call) => !call.confirm);
    const finished = message.status === 'complete' || message.status === 'waiting';

    return (
        <div data-testid="assistant-message">
            {message.text && <Markdown text={message.text} />}
            {message.status === 'streaming' && !message.text && (
                <span className="inline-flex gap-1 py-2" aria-label={__('Claude is answering')}>
                    {[0, 1, 2].map((i) => (
                        <span key={i} className="size-1.5 animate-pulse rounded-full bg-label-3" style={{ animationDelay: `${i * 150}ms` }} />
                    ))}
                </span>
            )}
            {chips.length > 0 && <div className="mt-2">{chips.map((call) => <ToolChip key={call.tool_use_id} call={call} />)}</div>}
            {cards.map((call) => <ConfirmationCard key={call.tool_use_id} call={call} onDecide={onDecide} />)}
            {message.status === 'failed' && <p className="mt-2 text-sm text-destructive">{message.error || __('The answer could not be finished.')}</p>}
            {finished && message.text && <Actions text={message.text} />}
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

/** The composer: 24 px corners, a soft shadow, the send button that turns green once there is text. */
function Composer({ text, setText, onSend, running, sending, model, setModel }) {
    const area = useRef(null);

    // The field grows with what is typed, up to a third of the screen.
    useEffect(() => {
        const el = area.current;
        if (el) {
            el.style.height = 'auto';
            el.style.height = `${Math.min(el.scrollHeight, window.innerHeight / 3)}px`;
        }
    }, [text]);

    const ready = text.trim() !== '' && !running && !sending;

    return (
        <form onSubmit={onSend} className="rounded-2xl border border-stroke bg-surface shadow-float transition-[border-color,box-shadow] duration-300 focus-within:border-separator">
            <textarea
                ref={area}
                aria-label={__('Your message')}
                autoFocus
                rows={2}
                value={text}
                placeholder={__('Ask for a tutorial, correct a scenario…')}
                className="block w-full resize-none bg-transparent px-4 pt-3.5 text-base leading-6 text-label-1 placeholder:text-label-4 focus:outline-none focus-visible:outline-none"
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                        onSend(e);
                    }
                }}
            />
            <div className="flex items-center justify-end gap-1 px-3 pb-3">
                <ModelPicker value={model} onChange={setModel} />
                <button
                    type="submit"
                    aria-label={__('Send')}
                    disabled={!ready}
                    className={cn(
                        'grid size-9 place-items-center rounded-full transition-colors duration-150 [&_svg]:size-[18px]',
                        ready ? 'bg-primary text-primary-foreground hover:bg-primary/90' : 'bg-fill-3 text-white',
                    )}
                >
                    {running || sending ? <Loader2 className="animate-spin" /> : <ArrowUp />}
                </button>
            </div>
        </form>
    );
}

/** One thread: what it showed, then its events, live while Claude answers. */
function Thread({ workspace, id, thread, title, canvas, onCanvas }) {
    const { reload } = useConversations();
    const location = useLocation();
    const navigate = useNavigate();
    const path = `/api/workspaces/${workspace.id}/conversations/${id}`;
    const [messages, setMessages] = useState(null);
    const [running, setRunning] = useState(false);
    const [error, setError] = useState(null);
    // A template or a former request arrives written in the composer.
    const [text, setText] = useState(() => location.state?.draft || '');
    const [sending, setSending] = useState(false);
    const [model, setModel] = useState(DEFAULT_MODEL);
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
                    reload();
                }
            });
        }
    }, [path, reload]);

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
            setModel(thread.model || DEFAULT_MODEL);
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
            const sent = await api('POST', `${path}/messages`, { text: value, model });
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

    const composer = (
        <ComposerWithTray
            workspace={workspace}
            thread={thread}
            composer={<Composer text={text} setText={setText} onSend={send} running={running} sending={sending} model={model} setModel={setModel} />}
        />
    );

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <header className="flex h-[52px] shrink-0 items-center gap-1 px-3">
                <UnfoldSidebar />
                <p className="min-w-0 truncate px-1 text-base text-label-1">{title || __('New conversation')}</p>
                <IconButton className="ml-auto" label={canvas ? __('Close the canvas') : __('Show the scenario')} onClick={onCanvas} aria-pressed={canvas}>
                    <PanelRight />
                </IconButton>
            </header>

            {messages.length === 0 ? (
                // An empty thread: the composer waits in the middle of the page.
                <div className="flex flex-1 flex-col justify-center pt-[12vh] pb-6">
                    <div className={COLUMN}>
                        <h1 className="mb-6 text-center text-[22px] leading-9 font-semibold text-label-1">{__('What tutorial do you need?')}</h1>
                        {composer}
                        <p className="mt-3 text-center text-sm text-label-3">
                            {__('Describe it in one sentence: the software, and what the video should show.')}
                        </p>
                        <div className="mt-6 flex flex-wrap justify-center gap-2">
                            {templates().slice(0, 5).map((t) => (
                                <button
                                    key={t.title}
                                    type="button"
                                    onClick={() => setText(t.prompt)}
                                    className="h-9 rounded-full border border-stroke px-4 text-sm text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1"
                                >
                                    {t.software} · {t.title}
                                </button>
                            ))}
                        </div>
                    </div>
                    <div className="mt-auto pt-8">
                        <InspirationButton onClick={() => navigate('/app/inspiration')} />
                    </div>
                </div>
            ) : (
                <>
                    <div className="min-h-0 flex-1 overflow-y-auto">
                        <div className={cn(COLUMN, 'grid gap-6 pt-4 pb-8')} data-testid="thread">
                            {messages.map((message) => <Message key={message.id} message={message} onDecide={decide} />)}
                            <div ref={bottom} />
                        </div>
                    </div>
                    <div className={cn(COLUMN, 'pb-3')}>
                        {composer}
                        <p className="mt-2 text-center text-xs text-label-3">
                            {running ? __('Claude is answering. You can close this page: the answer goes on.') : __('Enter sends, Shift+Enter goes to a new line.')}
                        </p>
                    </div>
                </>
            )}
        </div>
    );
}

/** On the right: the scenario of the request (step 4 of lot 3). */
function Canvas({ onClose }) {
    return (
        <aside className="flex w-full flex-col border-l border-hairline bg-surface md:w-[400px]" aria-label={__('Canvas')} data-testid="canvas">
            <div className="flex h-[52px] items-center gap-2 px-4">
                <FileText className="size-[18px] text-label-2" />
                <p className="text-base text-label-1">{__('Scenario')}</p>
                <IconButton className="ml-auto" label={__('Close the canvas')} onClick={onClose}><X /></IconButton>
            </div>
            <div className="flex flex-1 items-center justify-center p-6 text-center text-sm text-label-3">
                {__('The scenario of the request will show here, step by step, with its screenshots.')}
            </div>
        </aside>
    );
}

export function Chat() {
    const { role, workspace } = useSession();
    const { threads, loaded, create, creating } = useConversations();
    const { id } = useParams();
    const navigate = useNavigate();
    const [canvas, setCanvas] = useState(false);
    const allowed = role !== 'learner';

    // Without a thread in the address: the latest one, or a new one.
    useEffect(() => {
        if (!allowed || id || !loaded) {
            return;
        }
        if (threads.length > 0) {
            navigate(`/app/chat/${threads[0].id}`, { replace: true });
        } else if (!creating) {
            create();
        }
    }, [allowed, id, loaded]); // eslint-disable-line react-hooks/exhaustive-deps

    if (!allowed) {
        return <div className="p-6"><Forbidden /></div>;
    }
    if (!id) {
        return <div className="p-6"><Loading /></div>;
    }

    return (
        <div className="flex h-full min-h-0">
            <section className="flex min-w-0 flex-1 flex-col">
                <Thread
                    key={id}
                    workspace={workspace}
                    id={id}
                    thread={threads.find((t) => t.id === id)}
                    title={threads.find((t) => t.id === id)?.title}
                    canvas={canvas}
                    onCanvas={() => setCanvas((open) => !open)}
                />
            </section>
            {canvas && <Canvas onClose={() => setCanvas(false)} />}
        </div>
    );
}
