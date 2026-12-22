import { useEffect, useState } from 'react';
import { IconEyeOff as EyeOff, IconFlag as Flag, IconShieldCheck as ShieldCheck, IconStar as Star } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { EmptyState, Forbidden, LoadError, Loading, PageHeader, useListTools, NextStep } from '../common';
import { api, canSeeTeams, cn, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

export const reasons = () => ({
    offensive: __('Offensive or hurtful'),
    spam: __('Advertising or spam'),
    off_topic: __('Off topic'),
    wrong: __('Wrong or misleading'),
    misleading: __('Misleading about what it teaches'),
    rights: __('Copies the work of others'),
    other: __('Something else'),
});
const messageReasons = ['offensive', 'spam', 'off_topic', 'wrong', 'other'];
const kinds = () => ({ review: __('A review'), question: __('A question'), answer: __('An answer'), listing: __('A course on sale') });
export const when = (s) => new Date(s * 1000).toLocaleString(document.documentElement.lang, { dateStyle: 'medium', timeStyle: 'short' });

/** Under a message hidden by the moderation, for its author, the only one who still sees it. */
export function HiddenNote() {
    return (
        <p className="inline-flex items-center gap-1.5 text-xs text-[var(--ds-yellow)]" data-testid="hidden-note">
            <EyeOff className="size-3.5" aria-hidden />{__('Hidden by the moderation: you alone still see it.')}
        </p>
    );
}

/** What was done to a message: by a member of the company, by name; by the super-admin, « la plateforme ». */
export const gesture = (h) => (h.platform
    ? { hide: __('Hidden by the platform'), restore: __('Restored by the platform'), keep: h.kind === 'listing' ? __('Kept on sale by the platform') : __('Kept by the platform'), withdraw: __('Withdrawn from the sale by the platform') }
    : { hide: __('Hidden by :name', { name: h.by }), restore: __('Restored by :name', { name: h.by }), keep: __('Kept by :name', { name: h.by }) })[h.action];

/**
 * « Signaler » a review, a question or an answer, with a reason; once a person. Given a `url`, a course of the
 * shop window, with its own reasons and words (palier 7, PR 2).
 */
export function ReportButton({
    path, kind, id, url, choices = messageReasons, label = __('Report'),
    title = __('Report this message'),
    description = __('The training team of your company sees it and decides. The author is not told who reported it.'),
    thanks = __('Thank you: the training team will look at it.'),
    doneLabel = __('Reported'),
}) {
    const [open, setOpen] = useState(false);
    const [done, setDone] = useState(false);
    const [reason, setReason] = useState('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    if (done) {
        return <span className="text-xs text-[var(--ds-text-muted)]">{doneLabel}</span>;
    }
    const send = async () => {
        setBusy(true);
        try {
            await api('POST', url ?? `${path}/reports`, url ? { reason, note } : { kind, item: id, reason, note });
            toast.success(thanks);
            setOpen(false);
            setDone(true);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    return (
        <>
            <Button variant="ghost" size="xs" className="px-2 text-[var(--ds-text-muted)]" onClick={() => setOpen(true)}>
                <Flag className="size-3.5" />{label}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent title={title} description={description}>
                    <div className="grid gap-2">
                        <Label>{__('Why?')}</Label>
                        <Select aria-label={__('Why?')} value={reason} onValueChange={setReason} placeholder={__('Choose a reason')} options={choices.map((value) => ({ value, label: reasons()[value] }))} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="report-note">{__('Details')} <span className="font-normal text-[var(--ds-text-muted)]">({__('optional')})</span></Label>
                        <Textarea id="report-note" rows={3} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
                    </div>
                    <div className="flex justify-end gap-2 pb-3">
                        <Button variant="ghost" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                        <Button busy={busy} disabled={!reason} onClick={send}>{__('Send the report')}</Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * One message to moderate: what it says, where, who, its reports and what was done. For the super-admin, its
 * company too, and whether the company has let it wait.
 */
export function Item({ item, actions, platform = false, lateDays = 7 }) {
    return (
        <Card className="grid gap-3 p-4" data-testid="moderation-item">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-[var(--ds-text-muted)]">
                <span className="rounded bg-[var(--ds-fill-nav-active)] px-1.5 font-medium text-[var(--ds-text-secondary)]">{kinds()[item.kind]}</span>
                {platform && item.company && <span className="font-medium text-[var(--ds-text-primary)]">{item.company}</span>}
                <span className="font-medium text-[var(--ds-text-secondary)]">{item.course.title}</span>
                <span>{item.author && `· ${item.author} `}· {when(item.created_at)}</span>
                {platform && item.late && <Badge variant="warning">{__('Waiting for more than :n days', { n: lateDays })}</Badge>}
            </div>
            {item.title && <p className="break-words text-sm font-semibold">{item.kind === 'answer' ? __('Under « :title »', { title: item.title }) : item.title}</p>}
            {item.rating && (
                <span className="inline-flex gap-0.5">
                    {[1, 2, 3, 4, 5].map((i) => <Star key={i} className={cn('size-3.5', i <= item.rating ? 'fill-[var(--ds-yellow)] text-[var(--ds-yellow)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />)}
                </span>
            )}
            {item.body && (
                <div
                    className="prose-thread max-h-48 min-w-0 overflow-y-auto scroll-rounded break-words rounded-lg bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-sm"
                    // The Markdown is sanitised by markdownToHtml, as in a text lesson.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(item.body) }}
                />
            )}
            {item.reports.length > 0 && (
                <ul className="grid gap-1 text-xs">
                    {item.reports.map((r) => (
                        <li key={`${r.by}${r.at}`} className="flex flex-wrap gap-x-2">
                            <Flag className="mt-0.5 size-3 text-[var(--ds-danger)]" aria-hidden />
                            <span className="font-medium">{reasons()[r.reason]}</span>
                            <span className="text-[var(--ds-text-muted)]">{r.by ?? __('A visitor')} · {when(r.at)}</span>
                            {r.note && <span className="w-full pl-5 text-[var(--ds-text-secondary)]">« {r.note} »</span>}
                        </li>
                    ))}
                </ul>
            )}
            {item.history.length > 0 && (
                <ul className="grid gap-0.5 text-xs text-[var(--ds-text-muted)]">
                    {item.history.map((h) => (
                        <li key={`${h.action}${h.at}`}>
                            {gesture({ ...h, kind: item.kind })}
                            {' · '}{when(h.at)}{h.reason && ` · « ${h.reason} »`}
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex flex-wrap justify-end gap-2">{actions}</div>
        </Card>
    );
}

/** Hide: the reason is asked, and kept in the trace. */
export function HideButton({ onHide }) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    return (
        <>
            <Button size="sm" variant="destructive" onClick={() => setOpen(true)}><EyeOff />{__('Hide')}</Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent title={__('Hide this message?')} description={__('It disappears for everyone but its author, who sees that it is hidden. You can restore it.')}>
                    <div className="grid gap-2">
                        <Label htmlFor="hide-reason">{__('Why?')}</Label>
                        <Input id="hide-reason" value={reason} maxLength={500} autoFocus onChange={(e) => setReason(e.target.value)} placeholder={__('Advertising, insult, wrong answer…')} />
                    </div>
                    <div className="flex justify-end gap-2 pb-3">
                        <Button variant="ghost" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                        <Button
                            variant="destructive"
                            busy={busy}
                            disabled={!reason.trim()}
                            onClick={async () => {
                                setBusy(true);
                                if (await onHide(reason)) {
                                    setOpen(false);
                                }
                                setBusy(false);
                            }}
                        >
                            {__('Hide')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

export function ModerationPanel({ data, error, loading, reload, path, onQueueChange = null }) {
    const [fresh, setFresh] = useState(null);
    const [tab, setTab] = useState('reported');
    const list = useListTools({ text: (i) => `${i.title ?? ''} ${i.body ?? ''} ${i.author ?? ''} ${i.course?.title ?? ''} ${i.company ?? ''}`, title: (i) => i.title ?? i.body, placeholder: 'Rechercher un message', testId: 'moderation-tools' });

    useEffect(() => {
        setFresh(null);
    }, [path, data]);

    const queue = fresh ?? data?.data;
    const act = async (item, action, reason = null) => {
        try {
            const next = (await api('POST', `${path}/${item.kind}/${item.id}/${action}`, { reason })).data;
            setFresh(next);
            onQueueChange?.(next);
            toast.success({ hide: __('Hidden. Its author still sees it, marked hidden.'), restore: __('Restored: everyone sees it again.'), keep: __('Kept: the reports are closed.') }[action]);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };
    const tabs = [['reported', __('Reported messages'), queue?.reported.length], ['hidden', __('Hidden messages'), queue?.hidden.length]];
    const all = queue?.[tab] ?? [];
    const items = list.apply(all);
    return (
        <>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {queue && (
                <div className="grid min-w-0 grid-cols-1 gap-4">
                    <div role="tablist" aria-label={__('To moderate')} className="flex gap-1 border-b border-[var(--ds-border-divider)]">
                        {tabs.map(([key, label, n]) => (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={tab === key}
                                onClick={() => setTab(key)}
                                className={cn('hit border-b-2 px-3 pb-2 text-sm transition-colors duration-150', tab === key ? 'border-[var(--ds-brand)] font-medium text-[var(--ds-text-primary)]' : 'border-transparent text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]')}
                            >
                                {label} <span className="tabular-nums text-[var(--ds-text-muted)]">{n}</span>
                            </button>
                        ))}
                    </div>
                    {list.tools(all.length)}
                    {all.length > 0 && items.length === 0 && <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
                    {all.length === 0 && (
                        <EmptyState icon={ShieldCheck} title={tab === 'reported' ? __('Nothing to moderate') : __('Nothing hidden')} action={<NextStep to="/app/tracking" variant="outline">Voir le suivi</NextStep>}>
                            {tab === 'reported' ? __('No message is waiting for your decision.') : __('The messages you hide come here, to be restored if needed.')}
                        </EmptyState>
                    )}
                    {items.map((item) => (
                        <Item
                            key={`${item.kind}:${item.id}`}
                            item={item}
                            actions={tab === 'reported'
                                ? (
                                    <>
                                        <Button size="sm" variant="outline" onClick={() => act(item, 'keep')}>{__('Keep it')}</Button>
                                        <HideButton onHide={(reason) => act(item, 'hide', reason)} />
                                    </>
                                )
                                : <Button size="sm" variant="outline" onClick={() => act(item, 'restore')}>{__('Restore the message')}</Button>}
                        />
                    ))}
                </div>
            )}
        </>
    );
}

/** « À modérer » (lot 6, palier 5, PR 4): the messages reported, and those hidden, with what was done. */
export function ModerationQueue() {
    const { role, workspace } = useSession();
    const allowed = canSeeTeams(role);
    const path = `/api/workspaces/${workspace.id}/moderation`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', path) : null), `${workspace.id}:${allowed ? '1' : '0'}`);
    if (!allowed) {
        return <><PageHeader title={__('To moderate')} /><Forbidden /></>;
    }
    return (
        <>
            <PageHeader title={__('To moderate')} description={__('The reviews, questions and answers reported by the learners, and those hidden. Nothing is deleted: every gesture is kept.')} />
            <ModerationPanel data={data} error={error} loading={loading} reload={reload} path={path} />
        </>
    );
}
