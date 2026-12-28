import { Suspense, lazy, useEffect, useMemo, useState } from 'react';
import { IconLock as Lock, IconPencil as Pencil, IconPlus as Plus, IconSearch as Search, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { SearchField } from '../ui/input';

// The editor of the documents and of the text lessons, in Markdown: it comes with the first note written.
const DocumentEditor = lazy(() => import('../document-editor.js').then((m) => ({ default: m.DocumentEditor })));

/** The editor in a box of its own, as in a text lesson. */
export function Editor({ content, onChange, placeholder, autofocus = false, className }) {
    return (
        <div className={cn('flex h-56 flex-col overflow-hidden rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)]', className)} data-testid="note-editor">
            <Suspense fallback={<Loading rows={2} />}>
                <DocumentEditor content={content} onChange={onChange} autofocus={autofocus} placeholder={placeholder} />
            </Suspense>
        </div>
    );
}

/** « 1:05 », the moment of a note. */
const clock = (ms) => {
    const s = Math.floor(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

function Note({ note, title, onJump, onSave, onRemove }) {
    const [editing, setEditing] = useState(false);
    const [body, setBody] = useState(note.body);
    const save = async () => {
        if (await onSave(note, body)) {
            setEditing(false);
        }
    };
    return (
        <li className="group grid gap-1 rounded-lg px-3 py-2 hover:bg-[var(--ds-fill-ghost-hover)]">
            {title && (
                <button type="button" onClick={() => onJump(note.lesson_id, null)} className="justify-self-start text-xs font-medium text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]">{title}</button>
            )}
            <div className="flex items-start gap-3">
                {note.at_ms !== null && (
                    <button
                        type="button"
                        onClick={() => onJump(note.lesson_id, note.at_ms)}
                        className="shrink-0 rounded bg-[var(--ds-brand)]/10 px-1.5 text-xs font-medium leading-5 text-[var(--ds-brand)] tabular-nums hover:bg-[var(--ds-brand)]/15"
                        aria-label={__('Play from :time', { time: clock(note.at_ms) })}
                    >
                        {clock(note.at_ms)}
                    </button>
                )}
                {editing
                    ? (
                        <div className="grid flex-1 gap-2">
                            <Editor content={note.body} onChange={setBody} autofocus="end" />
                            <div className="flex gap-2">
                                <Button size="sm" onClick={save} disabled={!body.trim()}>{__('Save')}</Button>
                                <Button size="sm" variant="ghost" onClick={() => { setBody(note.body); setEditing(false); }}>{__('Cancel')}</Button>
                            </div>
                        </div>
                    )
                    : (
                        <div
                            className="prose-thread min-w-0 flex-1 text-sm"
                            // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                            // eslint-disable-next-line react/no-danger
                            dangerouslySetInnerHTML={{ __html: markdownToHtml(note.body) }}
                        />
                    )}
                {!editing && (
                    <span className="flex opacity-0 transition-opacity duration-150 group-hover:opacity-100 group-focus-within:opacity-100">
                        <IconButton size="sm" label={__('Edit')} onClick={() => setEditing(true)}><Pencil /></IconButton>
                        <IconButton size="sm" label={__('Delete')} onClick={() => onRemove(note)}><Trash2 /></IconButton>
                    </span>
                )}
            </div>
        </li>
    );
}

/**
 * The personal notes of a person on a course (lot 6, palier 2): written on a
 * lesson, at the moment of the video when it plays; a moment clicked plays it
 * again. Seen by their author alone.
 */
export function LessonNotes({ path, lesson, lessons, playing, now, onJump, bare = false, onCount = null }) {
    const [notes, setNotes] = useState([]);
    const [loaded, setLoaded] = useState(false);
    const [all, setAll] = useState(false);
    const [search, setSearch] = useState('');
    const [composing, setComposing] = useState(false);
    const [capturedAt, setCapturedAt] = useState(null);
    const [body, setBody] = useState('');
    const [busy, setBusy] = useState(false);
    // A new editor, empty, after each note added.
    const [fresh, setFresh] = useState(0);

    useEffect(() => {
        let alive = true;
        api('GET', `${path}/notes`)
            .then(({ data }) => {
                if (alive) {
                    setNotes(data);
                    setLoaded(true);
                }
            })
            .catch(() => {
                if (alive) {
                    setLoaded(true);
                }
            });
        return () => {
            alive = false;
        };
    }, [path]);

    const lessonCount = useMemo(() => notes.filter((n) => n.lesson_id === lesson.id).length, [notes, lesson.id]);
    useEffect(() => {
        if (loaded) {
            onCount?.(lessonCount);
        }
    }, [loaded, lessonCount, onCount]);

    const openComposer = () => {
        setCapturedAt(playing ? Math.round(now()) : null);
        setComposing(true);
    };

    const closeComposer = () => {
        setComposing(false);
        setBody('');
        setFresh((n) => n + 1);
    };

    const add = async (e) => {
        e.preventDefault();
        if (!body.trim()) {
            return;
        }
        setBusy(true);
        try {
            const atMs = capturedAt !== null ? capturedAt : (playing ? Math.round(now()) : null);
            const { data } = await api('POST', `${path}/lessons/${lesson.id}/notes`, { body, at_ms: atMs });
            setNotes((list) => [...list, data]);
            setBody('');
            setFresh((n) => n + 1);
            setComposing(false);
        } catch (error) {
            toast.error(humanError(error));
        } finally {
            setBusy(false);
        }
    };
    const save = async (note, text) => {
        try {
            const { data } = await api('PATCH', `${path}/notes/${note.id}`, { body: text });
            setNotes((list) => list.map((n) => (n.id === note.id ? data : n)));
            return true;
        } catch (error) {
            toast.error(humanError(error));
            return false;
        }
    };
    const remove = async (note) => {
        try {
            await api('DELETE', `${path}/notes/${note.id}`);
            setNotes((list) => list.filter((n) => n.id !== note.id));
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    const titleOf = (id) => lessons.find((l) => l.id === id)?.title;
    const query = search.trim().toLowerCase();
    const order = (n) => [lessons.findIndex((l) => l.id === n.lesson_id), n.at_ms ?? -1];
    const shown = (all ? notes : notes.filter((n) => n.lesson_id === lesson.id))
        .filter((n) => !query || n.body.toLowerCase().includes(query) || (titleOf(n.lesson_id) || '').toLowerCase().includes(query))
        .slice()
        .sort((a, b) => {
            const [la, ta] = order(a);
            const [lb, tb] = order(b);
            return la - lb || ta - tb;
        });

    return (
        <section className={cn('grid gap-3', !bare && 'rounded-xl border border-[var(--ds-border)] p-4')} data-testid="lesson-notes">
            {!bare && <h2 className="font-sans text-sm font-semibold">{__('My notes')}</h2>}
            <div className="flex flex-wrap items-center gap-2">
                <div className="flex rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5 text-xs" role="tablist" aria-label={__('My notes')}>
                    {[[false, __('This lesson'), lessonCount], [true, __('Whole course'), notes.length]].map(([value, label, count]) => (
                        <button
                            key={label}
                            type="button"
                            role="tab"
                            aria-selected={all === value}
                            onClick={() => setAll(value)}
                            className={cn(
                                'inline-flex items-center gap-1.5 rounded-[var(--ds-radius-xs)] px-2.5 py-1 transition-colors duration-150',
                                all === value
                                    ? 'bg-[var(--ds-surface-2)] font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]'
                                    : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {label}
                            {count > 0 && <span className="tabular-nums text-[var(--ds-text-muted)]">{count}</span>}
                        </button>
                    ))}
                </div>
                <div className="relative min-w-40 flex-1">
                    <SearchField
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={__('Search my notes')}
                        aria-label={__('Search my notes')}
                        size="sm"
                    />
                </div>
                {composing ? (
                    <Button size="sm" variant="outline" onClick={closeComposer}>
                        <X />{__('Close')}
                    </Button>
                ) : (
                    <Button size="sm" onClick={openComposer}>
                        <Plus />{__('Take a note')}
                    </Button>
                )}
            </div>

            {composing && (
                <form onSubmit={add} className="motion-fade grid gap-2.5 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5" data-testid="note-form">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--ds-text-muted)]">
                        <span className="inline-flex items-center gap-1.5">
                            {capturedAt !== null ? (
                                <>
                                    <span className="rounded bg-[var(--ds-brand)]/10 px-1.5 py-0.5 font-medium tabular-nums text-[var(--ds-brand)]">{clock(capturedAt)}</span>
                                    <span>{__('Attached to this moment of the video.')}</span>
                                </>
                            ) : (
                                <span>{__('Attached to this lesson.')}</span>
                            )}
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <Lock className="size-3" aria-hidden />{__('Seen by you alone.')}
                        </span>
                    </div>
                    <Editor
                        key={`${lesson.id}:${fresh}`}
                        content=""
                        onChange={setBody}
                        autofocus="end"
                        className="h-32"
                        placeholder={playing ? __('A note at this moment of the video…') : __('A note on this lesson…')}
                    />
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button type="button" size="sm" variant="ghost" onClick={closeComposer}>{__('Cancel')}</Button>
                        <Button type="submit" size="sm" busy={busy} disabled={busy || !body.trim()}>
                            {capturedAt !== null ? __('Add at this moment of the video') : __('Add the note')}
                        </Button>
                    </div>
                </form>
            )}

            {shown.length === 0 ? (
                <p className="flex flex-wrap items-center gap-1.5 text-sm text-[var(--ds-text-muted)]">
                    <span>
                        {query
                            ? __('No note matches.')
                            : all
                                ? __('No note on this course yet.')
                                : __('No note on this lesson yet.')}
                    </span>
                    {!query && (
                        <span className="inline-flex items-center gap-1 text-xs text-[var(--ds-text-muted)]">
                            · <Lock className="size-3" aria-hidden /> {__('Seen by you alone.')}
                        </span>
                    )}
                </p>
            ) : (
                <ul className="-mx-3 grid gap-0.5">
                    {shown.map((note) => (
                        <Note
                            key={note.id}
                            note={note}
                            title={all ? titleOf(note.lesson_id) : null}
                            onJump={onJump}
                            onSave={save}
                            onRemove={remove}
                        />
                    ))}
                </ul>
            )}
        </section>
    );
}
