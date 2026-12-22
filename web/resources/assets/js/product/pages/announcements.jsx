import { useState } from 'react';
import { IconSpeakerphone as Megaphone, IconPencil as Pencil, IconPlus as Plus, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { ConfirmDialog, EmptyState, LoadError, Loading, useListTools } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Input, Label } from '../ui/input';
import { Card } from '../ui/misc';
import { Editor } from './lesson-notes';

const when = (s) => new Date(s * 1000).toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' });

/** One announcement: its title, who wrote it and when, its text. */
function Announcement({ item, actions = null }) {
    return (
        <article className="grid gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4" data-testid="announcement">
            <div className="flex items-start gap-3">
                <div className="min-w-0 flex-1">
                    <h3 className="break-words font-sans text-base font-semibold">{item.title}</h3>
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {item.author} · {when(item.created_at)}
                        {item.updated_at > item.created_at + 60 && ` · ${__('edited')}`}
                    </p>
                </div>
                {actions}
            </div>
            <div
                className="prose-thread min-w-0 break-words text-sm"
                // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                // eslint-disable-next-line react/no-danger
                dangerouslySetInnerHTML={{ __html: markdownToHtml(item.body) }}
            />
        </article>
    );
}

/**
 * The announcements of a course for whoever follows it (lot 6, palier 5, PR 1): the latest first.
 * Nothing at all while there is none. `compact`: the latest one only, beside a lesson.
 */
export function CourseAnnouncements({ path, compact = false }) {
    const { data } = useResource(() => api('GET', `${path}/announcements`), path);
    const [all, setAll] = useState(false);
    const items = data?.data ?? [];
    if (items.length === 0) {
        return null;
    }
    const shown = compact && !all ? items.slice(0, 1) : items;
    return (
        <section id="annonces" className="grid scroll-mt-6 gap-3" data-testid="course-announcements">
            <h2 className="flex items-center gap-2 font-sans text-base font-semibold">
                <Megaphone className="size-4 text-[var(--ds-brand)]" aria-hidden />{__('Announcements')}
                <span className="font-normal text-[var(--ds-text-muted)]">{items.length}</span>
            </h2>
            {shown.map((item) => <Announcement key={item.id} item={item} />)}
            {compact && items.length > 1 && (
                <Button variant="ghost" size="sm" className="justify-self-start" onClick={() => setAll((a) => !a)}>
                    {all ? __('Show the latest only') : __('See the :n announcements', { n: items.length })}
                </Button>
            )}
        </section>
    );
}

/** Write or rewrite one: a title and a text, as in a text lesson. */
function AnnouncementForm({ initial, busy, submitLabel, onSubmit, onCancel }) {
    const [title, setTitle] = useState(initial?.title ?? '');
    const [body, setBody] = useState(initial?.body ?? '');
    return (
        <Card className="grid gap-4 p-4 sm:p-5" data-testid="announcement-form">
            <div className="grid gap-2">
                <Label htmlFor="announcement-title">{__('Title')}</Label>
                <Input id="announcement-title" value={title} maxLength={200} onChange={(e) => setTitle(e.target.value)} placeholder={__('A new lesson on the styles')} />
            </div>
            <div className="grid gap-2">
                <Label>{__('Text')}</Label>
                <Editor content={body} onChange={setBody} placeholder={__('What the learners should know.')} />
            </div>
            <div className="flex flex-wrap justify-end gap-2">
                <Button variant="ghost" onClick={onCancel}>{__('Cancel')}</Button>
                <Button busy={busy} disabled={title.trim() === '' || body.trim() === ''} onClick={() => onSubmit({ title, body })}>{submitLabel}</Button>
            </div>
        </Card>
    );
}

/** The announcements of a course in its builder: write one, rewrite it, remove it. */
export function CourseAnnouncementsEditor({ coursePath, published }) {
    const path = `${coursePath}/announcements`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), path);
    const [writing, setWriting] = useState(false);
    const [editing, setEditing] = useState(null);
    const [busy, setBusy] = useState(false);
    const all = data?.data ?? [];
    const list = useListTools({ text: (a) => `${a.title} ${a.body ?? ''}`, placeholder: 'Rechercher une annonce', testId: 'announcements-tools' });
    const items = list.apply(all);

    const post = async (input) => {
        setBusy(true);
        try {
            const { data: made } = await api('POST', path, input);
            toast.success(made.told === 0
                ? __('Announcement published. Nobody follows this course yet.')
                : made.told === 1 ? __('Announcement published: 1 person told by the bell and by e-mail.') : __('Announcement published: :n people told by the bell and by e-mail.', { n: made.told }));
            setWriting(false);
            reload();
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    const rewrite = async (input) => {
        setBusy(true);
        try {
            await api('PATCH', `${path}/${editing}`, input);
            toast.success(__('Announcement saved. Nobody is told again.'));
            setEditing(null);
            reload();
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="grid max-w-3xl gap-4" data-testid="announcements-editor">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <p className="max-w-xl text-sm text-[var(--ds-text-secondary)]">
                    {__('An announcement goes to everyone enrolled in the course, by the bell and by e-mail.')}
                </p>
                {!writing && <Button onClick={() => { setWriting(true); setEditing(null); }}><Plus />{__('New announcement')}</Button>}
            </div>
            {!published && <p className="text-sm text-[var(--ds-text-muted)]">{__('The course is not published yet: nobody follows it, so nobody would be told.')}</p>}
            {writing && <AnnouncementForm busy={busy} submitLabel={__('Publish the announcement')} onSubmit={post} onCancel={() => setWriting(false)} />}
            {loading && !data && <Loading rows={2} />}
            {error && <LoadError error={error} retry={reload} />}
            {list.tools(all.length)}
            {all.length > 0 && items.length === 0 && <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
            {data && all.length === 0 && !writing && (
                <EmptyState icon={Megaphone} title={__('No announcement yet')} action={<Button variant="outline" onClick={() => setWriting(true)}>{__('New announcement')}</Button>}>{__('A new lesson, a change, a reminder: tell the learners of this course.')}</EmptyState>
            )}
            {items.map((item) => (editing === item.id
                ? <AnnouncementForm key={item.id} initial={item} busy={busy} submitLabel={__('Save')} onSubmit={rewrite} onCancel={() => setEditing(null)} />
                : (
                    <Announcement
                        key={item.id}
                        item={item}
                        actions={(
                            <span className={cn('flex shrink-0 gap-1')}>
                                <IconButton size="sm" label={__('Edit')} onClick={() => { setEditing(item.id); setWriting(false); }}><Pencil /></IconButton>
                                <ConfirmDialog
                                    trigger={<IconButton size="sm" label={__('Remove')}><Trash2 /></IconButton>}
                                    title={__('Remove this announcement?')}
                                    description={__('The learners will no longer see it. The e-mails already sent stay sent.')}
                                    confirm={__('Remove')}
                                    onConfirm={async () => { await api('DELETE', `${path}/${item.id}`); reload(); }}
                                />
                            </span>
                        )}
                    />
                )))}
        </div>
    );
}
