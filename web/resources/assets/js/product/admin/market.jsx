import { useState } from 'react';
import { Check, Eye, FolderTree, Pencil, Plus, Store, Trash2, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { ConfirmDialog, EmptyState, LoadError, Loading, PageHeader } from '../common';
import { cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { Input, Label } from '../ui/input';
import { Card } from '../ui/misc';
import { Select } from '../ui/select';
import { adminApi, price } from './lib';

const when = (s) => new Date(s * 1000).toLocaleDateString(document.documentElement.lang, { dateStyle: 'medium' });
const clock = (ms) => {
    const s = Math.round(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

/** A decision that needs a reason: refused, or withdrawn. */
function ReasonButton({ label, title, description, onSend, variant = 'outline' }) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    return (
        <>
            <Button size="sm" variant={variant} onClick={() => setOpen(true)}><X />{label}</Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent title={title} description={description}>
                    <div className="grid gap-2">
                        <Label htmlFor="listing-reason">{__('Why? The company reads it.')}</Label>
                        <Input id="listing-reason" value={reason} maxLength={500} autoFocus onChange={(e) => setReason(e.target.value)} />
                    </div>
                    <div className="flex justify-end gap-2 pb-3">
                        <Button variant="ghost" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                        <Button
                            variant="destructive"
                            busy={busy}
                            disabled={!reason.trim()}
                            onClick={async () => {
                                setBusy(true);
                                if (await onSend(reason)) {
                                    setOpen(false);
                                }
                                setBusy(false);
                            }}
                        >
                            {label}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** A sheet of sale as the super-admin checks it: the course, its programme, what is open to all. */
function Sheet({ item, actions }) {
    const lessons = item.course?.sections.flatMap((s) => s.lessons) ?? [];
    return (
        <Card className="grid gap-4 p-4 sm:p-5" data-testid="listing">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="grid min-w-0 gap-1">
                    <h3 className="break-words font-sans text-base font-semibold">{item.course?.title}</h3>
                    <p className="text-xs text-label-3">
                        {item.company} · {item.category?.name ?? __('No category')} · {__('Sent on :date', { date: when(item.submitted_at) })}
                    </p>
                </div>
                <span className="text-lg font-semibold tabular-nums">{price(item.price)}</span>
            </div>
            {item.pitch && (
                <div
                    className="prose-thread max-h-56 min-w-0 overflow-y-auto scroll-rounded break-words rounded-lg bg-fill-1 px-3 py-2 text-sm"
                    // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(item.pitch) }}
                />
            )}
            <div className="grid gap-2">
                <p className="text-xs font-medium text-label-2">
                    {__(':n lessons, :open open to all', { n: lessons.length, open: item.preview_lessons.length })}
                    {item.community_open && ` · ${__('Forum and announcements open to the buyers')}`}
                </p>
                <ul className="grid gap-1 text-sm">
                    {item.course?.sections.map((section) => (
                        <li key={section.title} className="grid gap-0.5">
                            <span className="text-xs font-semibold uppercase tracking-wide text-label-3">{section.title}</span>
                            {section.lessons.map((lesson) => (
                                <span key={lesson.id} className="flex items-center gap-2 pl-2">
                                    <span className="min-w-0 flex-1 truncate">{lesson.title}</span>
                                    {item.preview_lessons.includes(lesson.id) && <span className="inline-flex items-center gap-1 text-xs text-primary"><Eye className="size-3" aria-hidden />{__('Open to all')}</span>}
                                    {lesson.duration_ms > 0 && <span className="text-xs tabular-nums text-label-3">{clock(lesson.duration_ms)}</span>}
                                </span>
                            ))}
                        </li>
                    ))}
                </ul>
            </div>
            <div className="flex flex-wrap justify-end gap-2">{actions}</div>
        </Card>
    );
}

/** The categories of the market place, on two levels. */
function Categories() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/market/categories'), 'market-categories');
    const [name, setName] = useState('');
    const [parent, setParent] = useState('');
    const [editing, setEditing] = useState(null);
    const items = data?.data ?? [];
    const call = async (method, path, body) => {
        try {
            await adminApi(method, path, body);
            reload();
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };
    return (
        <div className="grid max-w-2xl gap-4">
            <Card className="grid gap-3 p-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,14rem)_auto] sm:items-end">
                <div className="grid gap-2">
                    <Label htmlFor="category-name">{__('New category')}</Label>
                    <Input id="category-name" value={name} maxLength={80} onChange={(e) => setName(e.target.value)} placeholder={__('Office software')} />
                </div>
                <Select
                    aria-label={__('Under')}
                    value={parent || 'none'}
                    onValueChange={(v) => setParent(v === 'none' ? '' : v)}
                    options={[{ value: 'none', label: __('Main category') }, ...items.filter((c) => !c.parent_id).map((c) => ({ value: c.id, label: __('Under « :name »', { name: c.name }) }))]}
                />
                <Button disabled={!name.trim()} onClick={async () => { if (await call('POST', '/market/categories', { name, parent_id: parent || null })) { setName(''); } }}><Plus />{__('Add')}</Button>
            </Card>
            {loading && !data && <Loading rows={3} />}
            {error && <LoadError error={error} retry={reload} />}
            {data && items.length === 0 && <EmptyState icon={FolderTree} title={__('No category yet')}>{__('The companies choose one when they put a course on sale.')}</EmptyState>}
            {items.length > 0 && (
                <Card className="p-2">
                    <ul className="grid gap-0.5">
                        {items.map((c) => (
                            <li key={c.id} className={cn('group flex min-h-9 items-center gap-2 rounded-md px-2 hover:bg-fill-1', c.parent_id && 'pl-8')}>
                                {editing === c.id
                                    ? (
                                        <form className="flex flex-1 gap-2" onSubmit={async (e) => { e.preventDefault(); if (await call('PATCH', `/market/categories/${c.id}`, { name: e.currentTarget.elements.name.value })) { setEditing(null); } }}>
                                            <Input name="name" defaultValue={c.name} maxLength={80} autoFocus className="h-8" aria-label={__('Name')} />
                                            <IconButton size="sm" type="submit" label={__('Save')}><Check /></IconButton>
                                            <IconButton size="sm" label={__('Cancel')} onClick={() => setEditing(null)}><X /></IconButton>
                                        </form>
                                    )
                                    : (
                                        <>
                                            <span className={cn('min-w-0 flex-1 truncate text-sm', !c.parent_id && 'font-medium')}>{c.name}</span>
                                            <span className="flex opacity-0 transition-opacity duration-150 group-hover:opacity-100 group-focus-within:opacity-100">
                                                <IconButton size="sm" label={__('Rename')} onClick={() => setEditing(c.id)}><Pencil /></IconButton>
                                                <ConfirmDialog
                                                    trigger={<IconButton size="sm" label={__('Delete')}><Trash2 /></IconButton>}
                                                    title={__('Delete « :name »?', { name: c.name })}
                                                    description={c.parent_id ? __('The courses in it keep their sheet, without a category.') : __('Its sub-categories go with it. The courses in them keep their sheet, without a category.')}
                                                    confirm={__('Delete')}
                                                    onConfirm={() => call('DELETE', `/market/categories/${c.id}`)}
                                                />
                                            </span>
                                        </>
                                    )}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
        </div>
    );
}

/** « Place de marché » (lot 6, palier 6, PR 1): the courses to check, those on sale, the categories. */
export function MarketAdmin() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/market/listings'), 'market-listings');
    const [fresh, setFresh] = useState(null);
    const [tab, setTab] = useState('submitted');
    const queue = fresh ?? data?.data;
    const decide = async (item, decision, reason = null) => {
        try {
            setFresh((await adminApi('POST', `/market/listings/${item.id}/${decision}`, { reason })).data);
            toast.success({ approve: __('Online: the company is told.'), reject: __('Refused: the company reads why.'), withdraw: __('Withdrawn from the sale: the company reads why.') }[decision]);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };
    const tabs = [['submitted', __('To check'), queue?.submitted.length], ['live', __('On sale'), queue?.live.length], ['categories', __('Categories')]];
    const items = tab === 'categories' ? [] : queue?.[tab] ?? [];
    return (
        <>
            <PageHeader title={__('Market place')} description={__('The courses the companies put on sale: checked here before they go online. The commission, refunds and payouts are under Settings, Billing.')} />
            <div className="grid max-w-3xl gap-4">
                <div role="tablist" aria-label={__('Market place')} className="flex gap-1 border-b border-hairline">
                    {tabs.map(([key, label, n]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            onClick={() => setTab(key)}
                            className={cn('-mb-px border-b-2 px-3 pb-2 text-sm transition-colors duration-150', tab === key ? 'border-primary font-medium text-label-1' : 'border-transparent text-label-2 hover:text-label-1')}
                        >
                            {label} {n !== undefined && <span className="tabular-nums text-label-3">{n}</span>}
                        </button>
                    ))}
                </div>
                {tab === 'categories' && <Categories />}
                {tab !== 'categories' && loading && !data && <Loading />}
                {tab !== 'categories' && error && <LoadError error={error} retry={reload} />}
                {tab !== 'categories' && queue && items.length === 0 && (
                    <EmptyState icon={Store} title={tab === 'submitted' ? __('Nothing to check') : __('Nothing on sale yet')}>
                        {tab === 'submitted' ? __('A course a company submits comes here.') : __('The courses you put online come here.')}
                    </EmptyState>
                )}
                {items.map((item) => (
                    <Sheet
                        key={item.id}
                        item={item}
                        actions={tab === 'submitted'
                            ? (
                                <>
                                    <ReasonButton label={__('Refuse')} title={__('Refuse this course?')} description={__('The company reads your reason, changes its sheet and sends it again.')} onSend={(reason) => decide(item, 'reject', reason)} />
                                    <Button size="sm" onClick={() => decide(item, 'approve')}><Check />{__('Put online')}</Button>
                                </>
                            )
                            : <ReasonButton label={__('Withdraw from the sale')} title={__('Withdraw this course from the sale?')} description={__('It leaves the shop window at once. The company reads your reason.')} onSend={(reason) => decide(item, 'withdraw', reason)} />}
                    />
                ))}
            </div>
        </>
    );
}
