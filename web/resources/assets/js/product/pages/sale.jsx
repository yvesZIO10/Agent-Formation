import { useState } from 'react';
import { IconAlertCircle as CircleAlert, IconCircleCheck as CircleCheck, IconClock as Clock, IconEye as Eye, IconPlus as Plus, IconSend as Send, IconBuildingStore as Store, IconTicket as TicketPercent, IconTrash as Trash2, IconArrowBackUp as Undo2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, LoadError, Loading } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, NumberInput } from '../ui/input';
import { DatePicker, longDay } from '../ui/date-picker';
import { IconButton } from '../ui/icon-button';
import { Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Checkbox, Switch } from '../ui/switch';
import { Editor } from './lesson-notes';

const francs = (n) => new Intl.NumberFormat(document.documentElement.lang, { style: 'currency', currency: 'XOF' }).format(n);

/** Where the sheet stands, and what the super-admin said. */
function State({ listing }) {
    const states = {
        draft: [Store, 'text-[var(--ds-text-secondary)]', __('Not on sale'), __('Prepare the sheet, then the owner or an admin sends it to be checked.')],
        submitted: [Clock, 'text-[var(--ds-yellow)]', __('Being checked'), __('The platform checks the course before it goes online. You are told of its answer.')],
        live: [CircleCheck, 'text-[var(--ds-green)]', __('On sale'), __('The course is in the shop window of the market place. A new price applies at once.')],
        rejected: [CircleAlert, 'text-[var(--ds-danger)]', __('Refused'), null],
        withdrawn: [CircleAlert, 'text-[var(--ds-danger)]', __('Withdrawn from the sale'), null],
    };
    const [Icon, tone, title, text] = states[listing?.status] ?? states.draft;
    return (
        <Card className="flex items-start gap-3 p-4" data-testid="listing-state">
            <Icon className={cn('mt-0.5 size-5 shrink-0', tone)} aria-hidden />
            <div className="grid gap-1">
                <p className="text-sm font-semibold">{title}</p>
                {text && <p className="text-sm text-[var(--ds-text-secondary)]">{text}</p>}
                {listing?.reason && <p className="text-sm text-[var(--ds-text-secondary)]">{__('The platform says: « :reason »', { reason: listing.reason })}</p>}
            </div>
        </Card>
    );
}

const today = () => new Date().toISOString().slice(0, 10);

/**
 * The coupons of the course (lot 6, palier 6, PR 6): a code, a reduction from 1 to 90 %, a last day and a number
 * of uses if wanted. The buyer types the code in the basket.
 */
function Coupons({ path, canEdit = false }) {
    const { data, reload } = useResource(() => api('GET', `${path}/coupons`), `${path}/coupons`);
    const [form, setForm] = useState({ code: '', percent: '', ends_on: '', max_uses: '' });
    const [busy, setBusy] = useState(false);
    const set = (patch) => setForm((f) => ({ ...f, ...patch }));
    const items = Array.isArray(data?.data) ? data.data : [];
    const add = async () => {
        setBusy(true);
        try {
            await api('POST', `${path}/coupons`, {
                code: form.code,
                percent: Number(form.percent),
                ends_on: form.ends_on || null,
                max_uses: form.max_uses === '' ? null : Number(form.max_uses),
            });
            setForm({ code: '', percent: '', ends_on: '', max_uses: '' });
            reload();
            toast.success(__('Coupon made: the buyers type it in their basket.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    const remove = async (coupon) => {
        try {
            await api('DELETE', `${path}/coupons/${coupon.id}`);
            reload();
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    return (
        <Card className="grid gap-4 p-4 sm:p-5" data-testid="coupons">
            <div className="grid gap-1">
                <h3 className="flex items-center gap-2 font-sans text-sm font-semibold"><TicketPercent className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />{__('Coupons')}</h3>
                <p className="text-xs text-[var(--ds-text-muted)]">{__('A code that lowers the price, typed by the buyer in their basket. From 1 to 90 %; a last day and a number of uses if you want.')}</p>
            </div>
            {canEdit && (
                <>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="grid min-w-0 content-start gap-2">
                            <Label htmlFor="coupon-code">{__('Code')}</Label>
                            <Input id="coupon-code" value={form.code} maxLength={32} placeholder="RENTREE20" onChange={(e) => set({ code: e.target.value.toUpperCase().replace(/[^A-Z0-9-]/g, '') })} />
                        </div>
                        <div className="grid min-w-0 content-start gap-2">
                            <Label htmlFor="coupon-percent">{__('Reduction (%)')}</Label>
                            <NumberInput id="coupon-percent" min={1} max={90} step={1} value={form.percent} onChange={(e) => set({ percent: e.target.value })} placeholder="20" />
                        </div>
                        <div className="grid min-w-0 content-start gap-2">
                            <Label htmlFor="coupon-end">{__('Last day')}</Label>
                            <DatePicker id="coupon-end" value={form.ends_on} min={today()} onChange={(v) => set({ ends_on: v })} placeholder={__('No end')} />
                        </div>
                        <div className="grid min-w-0 content-start gap-2">
                            <Label htmlFor="coupon-uses">{__('Uses')}</Label>
                            <NumberInput id="coupon-uses" min={1} max={100000} step={1} value={form.max_uses} onChange={(e) => set({ max_uses: e.target.value })} placeholder={__('No limit')} />
                        </div>
                    </div>
                    <div className="flex justify-end">
                        <Button busy={busy} disabled={form.code.length < 3 || form.percent === ''} onClick={add}><Plus />{__('Make the coupon')}</Button>
                    </div>
                </>
            )}
            {items.length === 0 && !canEdit && (
                <p className="text-xs text-[var(--ds-text-muted)]">{__('No coupon yet.')}</p>
            )}
            {items.length > 0 && (
                <ul className="grid divide-y divide-[var(--ds-border-divider)] rounded-lg border border-[var(--ds-border-divider)]">
                    {items.map((coupon) => (
                        <li key={coupon.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-sm">
                            <span className="rounded bg-[var(--ds-fill-nav-active)] px-2 py-0.5 font-mono text-xs font-semibold">{coupon.code}</span>
                            <span className="font-medium tabular-nums">−{coupon.percent} %</span>
                            <span className="text-xs text-[var(--ds-text-secondary)]">{coupon.ends_on ? __('Until :date', { date: longDay(coupon.ends_on) }) : __('No end')}</span>
                            <span className="text-xs tabular-nums text-[var(--ds-text-secondary)]">{coupon.max_uses === null ? __(':n used', { n: coupon.uses }) : __(':n of :max used', { n: coupon.uses, max: coupon.max_uses })}</span>
                            {!coupon.valid && <span className="text-xs font-medium text-[var(--ds-danger)]">{__('No longer valid')}</span>}
                            {canEdit && (
                                <span className="ml-auto">
                                    <ConfirmDialog
                                        trigger={<IconButton size="sm" label={__('Delete')}><Trash2 /></IconButton>}
                                        title={__('Delete the coupon « :code »?', { code: coupon.code })}
                                        description={__('Buyers can no longer use it. The purchases made with it keep their price.')}
                                        confirm={__('Delete')}
                                        onConfirm={() => remove(coupon)}
                                    />
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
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
    const rawListing = fresh ?? data?.data;
    const listing = rawListing && typeof rawListing === 'object' ? rawListing : null;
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
    const categories = Array.isArray(listing.categories) ? listing.categories : [];
    const form = draft ?? {
        price: listing.price === null || listing.price === undefined ? '' : String(listing.price),
        pitch: listing.pitch ?? '',
        category: listing.category?.id ?? '',
        preview_lessons: Array.isArray(listing.preview_lessons) ? listing.preview_lessons : [],
        community_open: Boolean(listing.community_open),
    };
    const previewLessons = Array.isArray(form.preview_lessons) ? form.preview_lessons : [];
    const canEdit = Boolean(listing.may_submit);
    const set = (patch) => { if (canEdit) setDraft({ ...form, ...patch }); };
    const sections = Array.isArray(course?.sections) ? course.sections : [];
    const lessons = sections.flatMap((s) => (Array.isArray(s?.lessons) ? s.lessons : []));
    const call = async (key, method, url, body) => {
        setBusy(key);
        try {
            const res = await api(method, url, body);
            setFresh(res?.data ?? null);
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
        preview_lessons: previewLessons,
        community_open: form.community_open,
    });
    const toggle = (id) => set({ preview_lessons: previewLessons.includes(id) ? previewLessons.filter((l) => l !== id) : [...previewLessons, id] });
    const changed = draft !== null;
    const sendable = !changed && listing.price !== null && listing.price !== undefined && listing.category && listing.pitch && course?.status === 'published';

    return (
        <div className="grid max-w-3xl gap-5" data-testid="course-sale">
            <p className="max-w-xl text-sm text-[var(--ds-text-secondary)]">
                {__('Sell this course to the public on the market place. The platform keeps a commission and the Paystack fees, then pays the rest to your company.')}
            </p>
            <State listing={listing} />
            <Card className="grid gap-5 p-4 sm:p-5">
                {!canEdit && (
                    <p className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                        {__('Only the owner or an administrator can edit marketplace pricing, listing details, and coupons.')}
                    </p>
                )}
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid content-start gap-2">
                        <Label htmlFor="sale-price">{__('Price (CFA francs)')}</Label>
                        <NumberInput id="sale-price" disabled={!canEdit} min={500} max={5000000} step={500} value={form.price} onChange={(e) => set({ price: e.target.value })} placeholder="15000" />
                        {form.price !== '' && <p className="text-xs text-[var(--ds-text-muted)]">{__('The buyer pays :price, all included.', { price: francs(Number(form.price)) })}</p>}
                    </div>
                    <div className="grid content-start gap-2">
                        <Label>{__('Category of the market place')}</Label>
                        <Select
                            aria-label={__('Category of the market place')}
                            disabled={!canEdit}
                            value={form.category}
                            onValueChange={(v) => set({ category: v })}
                            placeholder={categories.length === 0 ? __('No category yet') : __('Choose a category')}
                            options={categories.map((c) => ({ value: c.id, label: c.parent_id ? `— ${c.name}` : c.name }))}
                        />
                    </div>
                </div>
                <div className="grid gap-2">
                    <Label>{__('Text of the shop window')}</Label>
                    <Editor key={round} content={form.pitch} editable={canEdit} onChange={(v) => set({ pitch: v })} placeholder={__('What the buyer will learn, for whom, and why this course.')} />
                </div>
                <div className="grid gap-2">
                    <Label>{__('Lessons open to all')}</Label>
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('Anyone sees them before buying. Keep at least one lesson for the buyers.')}</p>
                    <ul className="grid gap-1">
                        {lessons.map((lesson) => (
                            <li key={lesson.id}>
                                <label className={cn('flex items-center gap-3 rounded-md px-2 py-1.5 text-sm', canEdit ? 'cursor-pointer hover:bg-[var(--ds-fill-ghost-hover)]' : 'opacity-80')}>
                                    <Checkbox disabled={!canEdit} checked={previewLessons.includes(lesson.id)} onChange={() => canEdit && toggle(lesson.id)} />
                                    <span className="min-w-0 flex-1 truncate">{lesson.title}</span>
                                    {previewLessons.includes(lesson.id) && <Eye className="size-3.5 text-[var(--ds-brand)]" aria-label={__('Open to all')} />}
                                </label>
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="flex items-start justify-between gap-4">
                    <div className="grid gap-1">
                        <Label>{__('Forum and announcements open to the buyers')}</Label>
                        <p className="text-xs text-[var(--ds-text-muted)]">{__('Off, the buyers follow the course without its questions and announcements.')}</p>
                    </div>
                    <Switch disabled={!canEdit} checked={form.community_open} onCheckedChange={(v) => set({ community_open: v })} aria-label={__('Forum and announcements open to the buyers')} />
                </div>
                {canEdit && (
                    <div className="flex flex-wrap justify-end gap-2">
                        {changed && <Button variant="ghost" onClick={() => { setDraft(null); setRound((n) => n + 1); }}>{__('Cancel')}</Button>}
                        <Button variant={changed ? 'default' : 'outline'} busy={busy === 'save'} disabled={!changed} onClick={save}>{__('Save the sheet')}</Button>
                    </div>
                )}
            </Card>
            {/* Coupons hang on a saved sheet. */}
            {listing.id && <Coupons path={path} canEdit={canEdit} />}
            <div className="flex flex-wrap items-center justify-end gap-3">
                {!listing.may_submit && <p className="text-sm text-[var(--ds-text-muted)]">{__('The owner or an admin of the company sends the course to be checked.')}</p>}
                {listing.may_submit && course?.status !== 'published' && <p className="text-sm text-[var(--ds-text-muted)]">{__('Publish the course first.')}</p>}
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
                    <ConfirmDialog
                        trigger={(
                            <Button busy={busy === 'submit'} disabled={!sendable}>
                                <Send />{__('Send to be checked')}
                            </Button>
                        )}
                        title={__('Send this course to be checked?')}
                        description={__('The platform reviews the course before listing it on the market place. You can take back the request at any time.')}
                        confirm={__('Send to be checked')}
                        destructive={false}
                        onConfirm={async () => {
                            if (await call('submit', 'POST', `${path}/submit`)) {
                                toast.success(__('Sent: the platform checks the course, you are told of its answer.'));
                            }
                        }}
                    />
                )}
            </div>
        </div>
    );
}
