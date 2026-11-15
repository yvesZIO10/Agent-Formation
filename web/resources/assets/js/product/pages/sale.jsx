import { useState } from 'react';
import { CircleAlert, CircleCheck, Clock, Eye, Send, Store, Undo2 } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, LoadError, Loading } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Label, NumberInput } from '../ui/input';
import { Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Checkbox, Switch } from '../ui/switch';
import { Editor } from './lesson-notes';

const francs = (n) => new Intl.NumberFormat(document.documentElement.lang, { style: 'currency', currency: 'XOF' }).format(n);

/** Where the sheet stands, and what the super-admin said. */
function State({ listing }) {
    const states = {
        draft: [Store, 'text-label-2', __('Not on sale'), __('Prepare the sheet, then the owner or an admin sends it to be checked.')],
        submitted: [Clock, 'text-warning', __('Being checked'), __('The platform checks the course before it goes online. You are told of its answer.')],
        live: [CircleCheck, 'text-success', __('On sale'), __('The course is in the shop window of the market place. A new price applies at once.')],
        rejected: [CircleAlert, 'text-destructive', __('Refused'), null],
        withdrawn: [CircleAlert, 'text-destructive', __('Withdrawn from the sale'), null],
    };
    const [Icon, tone, title, text] = states[listing.status];
    return (
        <Card className="flex items-start gap-3 p-4" data-testid="listing-state">
            <Icon className={cn('mt-0.5 size-5 shrink-0', tone)} aria-hidden />
            <div className="grid gap-1">
                <p className="text-sm font-semibold">{title}</p>
                {text && <p className="text-sm text-label-2">{text}</p>}
                {listing.reason && <p className="text-sm text-label-2">{__('The platform says: « :reason »', { reason: listing.reason })}</p>}
            </div>
        </Card>
    );
}

/**
 * The « Vente » tab of a course (lot 6, palier 6, PR 1): its price, the text of the shop window, its category,
 * the lessons open to all and the community of the buyers; then sent to be checked by the platform.
 */
export function CourseSale({ coursePath, course }) {
    const path = `${coursePath}/listing`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), path);
    const [fresh, setFresh] = useState(null);
    const listing = fresh ?? data?.data;
    const [draft, setDraft] = useState(null);
    const [busy, setBusy] = useState(null);
    // A new editor after a save or a cancel, with the text kept.
    const [round, setRound] = useState(0);
    if (loading && !data) {
        return <Loading rows={3} />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    if (!listing) {
        return null;
    }
    const form = draft ?? {
        price: listing.price === null ? '' : String(listing.price),
        pitch: listing.pitch ?? '',
        category: listing.category?.id ?? '',
        preview_lessons: listing.preview_lessons,
        community_open: listing.community_open,
    };
    const set = (patch) => setDraft({ ...form, ...patch });
    const lessons = course.sections.flatMap((s) => s.lessons);
    const call = async (key, method, url, body) => {
        setBusy(key);
        try {
            setFresh((await api(method, url, body)).data);
            setDraft(null);
            setRound((n) => n + 1);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        } finally {
            setBusy(null);
        }
    };
    const save = () => call('save', 'PUT', path, {
        price: form.price === '' ? null : Number(form.price),
        pitch: form.pitch,
        category: form.category || null,
        preview_lessons: form.preview_lessons,
        community_open: form.community_open,
    });
    const toggle = (id) => set({ preview_lessons: form.preview_lessons.includes(id) ? form.preview_lessons.filter((l) => l !== id) : [...form.preview_lessons, id] });
    const changed = draft !== null;
    const sendable = !changed && listing.price !== null && listing.category && listing.pitch && course.status === 'published';

    return (
        <div className="grid max-w-3xl gap-5" data-testid="course-sale">
            <p className="max-w-xl text-sm text-label-2">
                {__('Sell this course to the public on the market place. The platform keeps a commission and the Paystack fees, then pays the rest to your company.')}
            </p>
            <State listing={listing} />
            <Card className="grid gap-5 p-4 sm:p-5">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="sale-price">{__('Price (CFA francs)')}</Label>
                        <NumberInput id="sale-price" min={500} max={5000000} step={500} value={form.price} onChange={(e) => set({ price: e.target.value })} placeholder="15000" />
                        {form.price !== '' && <p className="text-xs text-label-3">{__('The buyer pays :price, all included.', { price: francs(Number(form.price)) })}</p>}
                    </div>
                    <div className="grid gap-2">
                        <Label>{__('Category of the market place')}</Label>
                        <Select
                            aria-label={__('Category of the market place')}
                            value={form.category}
                            onValueChange={(v) => set({ category: v })}
                            placeholder={listing.categories.length === 0 ? __('No category yet') : __('Choose a category')}
                            options={listing.categories.map((c) => ({ value: c.id, label: c.parent_id ? `— ${c.name}` : c.name }))}
                        />
                    </div>
                </div>
                <div className="grid gap-2">
                    <Label>{__('Text of the shop window')}</Label>
                    <Editor key={round} content={form.pitch} onChange={(v) => set({ pitch: v })} placeholder={__('What the buyer will learn, for whom, and why this course.')} />
                </div>
                <div className="grid gap-2">
                    <Label>{__('Lessons open to all')}</Label>
                    <p className="text-xs text-label-3">{__('Anyone sees them before buying. Keep at least one lesson for the buyers.')}</p>
                    <ul className="grid gap-1">
                        {lessons.map((lesson) => (
                            <li key={lesson.id}>
                                <label className="flex cursor-pointer items-center gap-3 rounded-md px-2 py-1.5 text-sm hover:bg-fill-1">
                                    <Checkbox checked={form.preview_lessons.includes(lesson.id)} onChange={() => toggle(lesson.id)} />
                                    <span className="min-w-0 flex-1 truncate">{lesson.title}</span>
                                    {form.preview_lessons.includes(lesson.id) && <Eye className="size-3.5 text-primary" aria-label={__('Open to all')} />}
                                </label>
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="flex items-start justify-between gap-4">
                    <div className="grid gap-1">
                        <Label>{__('Forum and announcements open to the buyers')}</Label>
                        <p className="text-xs text-label-3">{__('Off, the buyers follow the course without its questions and announcements.')}</p>
                    </div>
                    <Switch checked={form.community_open} onCheckedChange={(v) => set({ community_open: v })} aria-label={__('Forum and announcements open to the buyers')} />
                </div>
                <div className="flex flex-wrap justify-end gap-2">
                    {changed && <Button variant="ghost" onClick={() => { setDraft(null); setRound((n) => n + 1); }}>{__('Cancel')}</Button>}
                    <Button variant={changed ? 'default' : 'outline'} busy={busy === 'save'} disabled={!changed} onClick={save}>{__('Save the sheet')}</Button>
                </div>
            </Card>
            <div className="flex flex-wrap items-center justify-end gap-3">
                {!listing.may_submit && <p className="text-sm text-label-3">{__('The owner or an admin of the company sends the course to be checked.')}</p>}
                {listing.may_submit && course.status !== 'published' && <p className="text-sm text-label-3">{__('Publish the course first.')}</p>}
                {listing.may_submit && ['submitted', 'live'].includes(listing.status) && (
                    <ConfirmDialog
                        trigger={<Button variant="outline"><Undo2 />{listing.status === 'live' ? __('Take off the sale') : __('Take back the request')}</Button>}
                        title={listing.status === 'live' ? __('Take this course off the sale?') : __('Take back the request?')}
                        description={listing.status === 'live' ? __('It leaves the shop window. Its buyers keep it. To sell it again, it is checked again.') : __('The platform no longer checks it. You can send it again.')}
                        confirm={listing.status === 'live' ? __('Take off the sale') : __('Take back')}
                        onConfirm={() => call('back', 'POST', `${path}/take-back`)}
                    />
                )}
                {listing.may_submit && !['submitted', 'live'].includes(listing.status) && (
                    <Button busy={busy === 'submit'} disabled={!sendable} onClick={async () => { if (await call('submit', 'POST', `${path}/submit`)) { toast.success(__('Sent: the platform checks the course, you are told of its answer.')); } }}>
                        <Send />{__('Send to be checked')}
                    </Button>
                )}
            </div>
        </div>
    );
}
