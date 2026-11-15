import { Suspense, lazy, useEffect, useState } from 'react';
import { Pencil, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';

// The editor of the documents and of the text lessons, in Markdown: it comes with the first note written.
const DocumentEditor = lazy(() => import('../canvas/Canvas.jsx').then((m) => ({ default: m.DocumentEditor })));

/** The editor in a box of its own, as in a text lesson. */
export function Editor({ content, onChange, placeholder, autofocus = false }) {
    return (
        <div className="flex h-56 flex-col overflow-hidden rounded-md border border-separator" data-testid="note-editor">
            <Suspense fallback={<Loading />}>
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
        <li className="group grid gap-1 rounded-lg px-3 py-2 hover:bg-fill-1">
            {title && (
                <button type="button" onClick={() => onJump(note.lesson_id, null)} className="justify-self-start text-xs font-medium text-label-3 hover:text-label-1">{title}</button>
            )}
            <div className="flex items-start gap-3">
                {note.at_ms !== null && (
                    <button
                        type="button"
                        onClick={() => onJump(note.lesson_id, note.at_ms)}
                        className="shrink-0 rounded bg-primary/10 px-1.5 text-xs font-medium leading-5 text-primary tabular-nums hover:bg-primary/15"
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
export function LessonNotes({ path, lesson, lessons, playing, now, onJump, bare = false }) {
    const [notes, setNotes] = useState([]);
    const [all, setAll] = useState(false);
    const [body, setBody] = useState('');
    const [busy, setBusy] = useState(false);
    // A new editor, empty, after each note added.
    const [fresh, setFresh] = useState(0);

    useEffect(() => {
        let alive = true;
        api('GET', `${path}/notes`).then(({ data }) => alive && setNotes(data)).catch(() => {});
        return () => {
            alive = false;
        };
    }, [path]);

    const add = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            const { data } = await api('POST', `${path}/lessons/${lesson.id}/notes`, { body, at_ms: playing ? Math.round(now()) : null });
            setNotes((list) => [...list, data]);
            setBody('');
            setFresh((n) => n + 1);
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

    const order = (n) => [lessons.findIndex((l) => l.id === n.lesson_id), n.at_ms ?? -1];
    const shown = (all ? notes : notes.filter((n) => n.lesson_id === lesson.id))
        .slice()
        .sort((a, b) => {
            const [la, ta] = order(a);
            const [lb, tb] = order(b);
            return la - lb || ta - tb;
        });
    const titleOf = (id) => lessons.find((l) => l.id === id)?.title;

    return (
        <section className={cn('grid gap-3', !bare && 'rounded-xl border border-stroke p-4')} data-testid="lesson-notes">
            <div className="flex flex-wrap items-center justify-between gap-2">
                {bare ? <p className="text-xs text-label-3">{__('Seen by you alone.')}</p> : <h2 className="font-sans text-sm font-semibold">{__('My notes')}</h2>}
                <div className="flex rounded-lg bg-fill-1 p-0.5 text-xs" role="tablist" aria-label={__('My notes')}>
                    {[[false, __('This lesson')], [true, __('Whole course')]].map(([value, label]) => (
                        <button
                            key={label}
                            type="button"
                            role="tab"
                            aria-selected={all === value}
                            onClick={() => setAll(value)}
                            className={cn('rounded-md px-2.5 py-1 transition-colors duration-150', all === value ? 'bg-surface font-medium text-label-1 shadow-sm' : 'text-label-2 hover:text-label-1')}
                        >
                            {label} <span className="tabular-nums text-label-3">{value ? notes.length : notes.filter((n) => n.lesson_id === lesson.id).length}</span>
                        </button>
                    ))}
                </div>
            </div>
            <form onSubmit={add} className="grid gap-2">
                <Editor
                    key={`${lesson.id}:${fresh}`}
                    content=""
                    onChange={setBody}
                    placeholder={playing ? __('A note at this moment of the video…') : __('A note on this lesson…')}
                />
                <Button type="submit" size="sm" className="justify-self-start" disabled={busy || !body.trim()}>
                    {playing ? __('Add at this moment of the video') : __('Add the note')}
                </Button>
            </form>
            {shown.length === 0
                ? <p className="text-sm text-muted-foreground">{all ? __('No note on this course yet.') : __('No note on this lesson yet.')}</p>
                : (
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
