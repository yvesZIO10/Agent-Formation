import { useState } from 'react';
import { IconCash as Banknote, IconCheck as Check, IconEye as Eye, IconFolders as FolderTree, IconPencil as Pencil, IconPlayerPlay as Play, IconPlus as Plus, IconRotate as RotateCcw, IconBuildingStore as Store, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { ConfirmDialog, EmptyState, LoadError, Loading, PageHeader, useListTools } from '../common';
import { cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { Input, Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { adminApi, price } from './lib';

const when = (s) => new Date(s * 1000).toLocaleDateString(document.documentElement.lang, { dateStyle: 'medium' });
const clock = (ms) => {
    const s = Math.round(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

/** A decision that needs a reason: refused, or withdrawn. */
export function ReasonButton({ label, title, description, onSend, variant = 'outline' }) {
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
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {item.company} · {item.category?.name ?? __('No category')} · {__('Sent on :date', { date: when(item.submitted_at) })}
                    </p>
                </div>
                <span className="text-lg font-semibold tabular-nums">{price(item.price)}</span>
            </div>
            {item.pitch && (
                <div
                    className="prose-thread max-h-56 min-w-0 overflow-y-auto scroll-rounded break-words rounded-lg bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-sm"
                    // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(item.pitch) }}
                />
            )}
            <div className="grid gap-2">
                <p className="text-xs font-medium text-[var(--ds-text-secondary)]">
                    {__(':n lessons, :open open to all', { n: lessons.length, open: item.preview_lessons.length })}
                    {item.community_open && ` · ${__('Forum and announcements open to the buyers')}`}
                </p>
                <ul className="grid gap-1 text-sm">
                    {item.course?.sections.map((section) => (
                        <li key={section.title} className="grid gap-0.5">
                            <span className="text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">{section.title}</span>
                            {section.lessons.map((lesson) => (
                                <span key={lesson.id} className="flex items-center gap-2 pl-2">
                                    <span className="min-w-0 flex-1 truncate">{lesson.title}</span>
                                    {item.preview_lessons.includes(lesson.id) && <span className="inline-flex items-center gap-1 text-xs text-[var(--ds-brand)]"><Eye className="size-3" aria-hidden />{__('Open to all')}</span>}
                                    {lesson.duration_ms > 0 && <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{clock(lesson.duration_ms)}</span>}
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
        <div className="grid w-full min-w-0 gap-4">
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
                            <li key={c.id} className={cn('group flex min-h-9 items-center gap-2 rounded-md px-2 hover:bg-[var(--ds-fill-ghost-hover)]', c.parent_id && 'pl-8')}>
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
                                            <span className="flex transition-opacity duration-150 sm:opacity-0 sm:group-hover:opacity-100 sm:group-focus-within:opacity-100">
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

/** The payouts to the companies (PR 5): sent at each payout date by Paystack Transfers; a failed one sent again. */
function Payouts() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/market/payouts'), 'market-payouts');
    const [fresh, setFresh] = useState(null);
    const items = fresh ?? data?.data;
    const list = useListTools({ text: (i) => `${i.company ?? ''} ${i.recipient ?? ''} ${i.status ?? ''}`, title: (i) => i.company, placeholder: 'Rechercher un reversement : entreprise ou bénéficiaire', testId: 'payouts-tools' });
    const call = async (path, done) => {
        try {
            setFresh((await adminApi('POST', path, {})).data);
            toast.success(done);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };
    const states = () => ({ sent: [__('Transfer sent'), 'warning'], success: [__('Received'), 'success'], failed: [__('Failed'), 'destructive'] });
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    return (
        <div className="grid gap-4" data-testid="payouts">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="max-w-xl text-sm text-[var(--ds-text-secondary)]">
                    {data.every === 'week' ? __('Every week') : __('Every month')}
                    {', '}
                    {__('what is due to each company leaves by Paystack Transfers, once its refund delay is past. The Paystack balance must hold it: settlements to your own account are paid first.')}
                </p>
                <ConfirmDialog
                    trigger={<Button size="sm" variant="outline"><Play />{__('Pay now')}</Button>}
                    title={__('Send what is due now?')}
                    description={__('Each company with an account receives by Paystack Transfers what is due to it today, from the Paystack balance. Real money leaves.')}
                    confirm={__('Send')}
                    onConfirm={() => call('/market/payouts/run', __('Done: the payouts due are sent.'))}
                />
            </div>
            {items.length === 0 && <EmptyState icon={Banknote} title={__('No payout yet')}>{__('The payouts to the companies come here.')}</EmptyState>}
            {list.tools(items.length)}
            {items.length > 0 && (
                <Card className="p-2">
                    <ul className="grid divide-y divide-[var(--ds-border-divider)]">
                        {list.apply(items).map((item) => {
                            const [label, variant] = states()[item.status] ?? [item.status, 'default'];
                            return (
                                <li key={item.id} className="grid gap-1 px-2 py-2 text-sm">
                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                        <span className="w-28 shrink-0 text-[var(--ds-text-secondary)]">{when(item.created_at)}</span>
                                        <span className="min-w-0 flex-1 truncate font-medium">{item.company}</span>
                                        <span className="truncate text-xs text-[var(--ds-text-secondary)]">{item.recipient}</span>
                                        <span className="tabular-nums">{price(item.amount)}</span>
                                        <Badge variant={variant}>{label}</Badge>
                                        {item.status === 'failed' && <Button size="sm" variant="outline" onClick={() => call(`/market/payouts/${item.id}/retry`, __('Sent again.'))}><RotateCcw />{__('Send again')}</Button>}
                                    </div>
                                    {item.failure && <p className="text-xs text-[var(--ds-danger)]">{__(item.failure)}</p>}
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            )}
        </div>
    );
}

/** The refunds asked by the buyers (decided on 16/11): granted, Paystack refunds; or refused with a reason. */
function Refunds({ onChange }) {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/market/refunds'), 'market-refunds');
    const [fresh, setFresh] = useState(null);
    const state = fresh ?? data?.data;
    const decide = async (item, decision, reason = null) => {
        try {
            setFresh((await adminApi('POST', `/market/refunds/${item.id}/${decision}`, { reason })).data);
            onChange();
            toast.success(decision === 'grant' ? __('Refunded: Paystack sends the money back, the buyer is told.') : __('Refused: the buyer reads why.'));
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };
    const statuses = () => ({ refused: __('Refused'), sent: __('Refund sent'), processed: __('Refunded'), failed: __('Failed at Paystack') });
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    if (!state) {
        return null;
    }
    return (
        <div className="grid gap-4" data-testid="refunds">
            <p className="text-sm text-[var(--ds-text-secondary)]">
                {state.days === 0
                    ? __('No refund: the delay is 0 days, under Settings, Billing.')
                    : __('A buyer asks within :days days of the purchase, while less than half of the course is followed.', { days: state.days })}
            </p>
            {state.requested.length === 0 && <EmptyState icon={RotateCcw} title={__('No refund to decide')}>{__('A refund a buyer asks comes here.')}</EmptyState>}
            {state.requested.map((item) => (
                <Card key={item.id} className="grid gap-3 p-4 sm:p-5" data-testid="refund">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="grid min-w-0 gap-1">
                            <h3 className="break-words font-sans text-base font-semibold">{item.title}</h3>
                            <p className="text-xs text-[var(--ds-text-muted)]">
                                {item.company} · {item.buyer} ({item.email}) · {__('Bought on :date', { date: when(item.paid_at) })} · {__(':n % followed', { n: item.finished })}
                            </p>
                        </div>
                        <span className="text-lg font-semibold tabular-nums">{price(item.price)}</span>
                    </div>
                    <p className="rounded-lg bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-sm">{item.reason}</p>
                    <div className="flex flex-wrap justify-end gap-2">
                        <ReasonButton label={__('Refuse')} title={__('Refuse this refund?')} description={__('The buyer keeps the course and reads your reason by e-mail.')} onSend={(reason) => decide(item, 'refuse', reason)} />
                        <ConfirmDialog
                            trigger={<Button size="sm"><RotateCcw />{__('Refund')}</Button>}
                            title={__('Refund :price to :buyer?', { price: price(item.price), buyer: item.buyer })}
                            description={__('Paystack sends the money back. The course leaves the buyer, its certificate is revoked, and the sale leaves the next payout. This cannot be undone.')}
                            confirm={__('Refund')}
                            onConfirm={() => decide(item, 'grant')}
                        />
                    </div>
                </Card>
            ))}
            {state.decided.length > 0 && (
                <Card className="p-2">
                    <h3 className="px-2 py-1.5 font-sans text-sm font-semibold">{__('Decided')}</h3>
                    <ul className="grid divide-y divide-[var(--ds-border-divider)]">
                        {state.decided.map((item) => (
                            <li key={item.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-2 py-2 text-sm">
                                <span className="min-w-0 flex-1 truncate">{item.title} · {item.buyer}</span>
                                <span className="tabular-nums">{price(item.price)}</span>
                                <span className={cn('text-xs font-medium', item.status === 'refused' || item.status === 'failed' ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-secondary)]')}>{statuses()[item.status]}</span>
                                <span className="text-xs text-[var(--ds-text-muted)]">{item.decided_by}</span>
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
    const list = useListTools({ text: (i) => `${i.title} ${i.company ?? ''} ${i.category?.name ?? ''}`, placeholder: 'Rechercher une formation ou une entreprise', testId: 'market-tools' });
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
    // The refunds waiting for a decision, counted on their tab: the super-admin sees one is asked.
    const asked = useResource(() => adminApi('GET', '/market/refunds'), 'market-refunds-count');
    const tabs = [['submitted', __('To check'), queue?.submitted.length], ['live', __('On sale'), queue?.live.length], ['refunds', __('Refunds'), asked.data?.data.requested.length], ['payouts', __('Payouts')], ['categories', __('Categories')]];
    const sheets = tab === 'submitted' || tab === 'live';
    const items = sheets ? queue?.[tab] ?? [] : [];
    return (
        <>
            <PageHeader title={__('Market place')} description={__('The courses the companies put on sale: checked here before they go online. The commission, refunds and payouts are under Settings, Billing.')} />
            <div className="grid w-full min-w-0 gap-4">
                <div role="tablist" aria-label={__('Market place')} className="no-scrollbar flex gap-1 overflow-x-auto border-b border-[var(--ds-border-divider)]">
                    {tabs.map(([key, label, n]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            onClick={() => setTab(key)}
                            className={cn('hit shrink-0 whitespace-nowrap border-b-2 px-3 pb-2 text-sm transition-colors duration-150', tab === key ? 'border-[var(--ds-brand)] font-medium text-[var(--ds-text-primary)]' : 'border-transparent text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]')}
                        >
                            {label} {n !== undefined && <span className="tabular-nums text-[var(--ds-text-muted)]">{n}</span>}
                        </button>
                    ))}
                </div>
                {tab === 'categories' && <Categories />}
                {tab === 'refunds' && <Refunds onChange={asked.reload} />}
                {tab === 'payouts' && <Payouts />}
                {sheets && loading && !data && <Loading />}
                {sheets && error && <LoadError error={error} retry={reload} />}
                {sheets && list.tools(items.length)}
                {items.length > 0 && list.apply(items).length === 0 && <div className="rounded-xl border border-dashed border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
                {sheets && queue && items.length === 0 && (
                    <EmptyState icon={Store} title={tab === 'submitted' ? __('Nothing to check') : __('Nothing on sale yet')}>
                        {tab === 'submitted' ? __('A course a company submits comes here.') : __('The courses you put online come here.')}
                    </EmptyState>
                )}
                {list.apply(items).map((item) => (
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
