import { useState } from 'react';
import { Link } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconShieldCheck as ShieldCheck } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader, useListTools } from '../common';
import { cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Card, badgeLink } from '../ui/misc';
import { HideButton, Item, gesture, when } from '../pages/moderation';
import { ReasonButton } from './market';
import { adminApi } from './lib';

const kinds = () => ({ review: __('a review'), question: __('a question'), answer: __('an answer'), listing: __('a course on sale') });

/** The journal of the moderation: every gesture, in every company, the latest first. */
function Journal({ rows }) {
    if (rows.length === 0) {
        return <EmptyState icon={ShieldCheck} title={__('Nothing done yet')}>{__('Every gesture of the moderation, in every company, comes here.')}</EmptyState>;
    }
    return (
        <Card className="divide-y divide-[var(--ds-border-divider)]" data-testid="moderation-journal">
            {rows.map((h, i) => (
                <div key={`${h.at}${i}`} className="grid gap-0.5 px-4 py-3 text-sm">
                    <span className="flex flex-wrap gap-x-2 text-xs text-[var(--ds-text-muted)]">
                        <span className="font-medium text-[var(--ds-text-primary)]">{h.company}</span>
                        {h.course && <span className="text-[var(--ds-text-secondary)]">{h.course}</span>}
                        <span>· {kinds()[h.kind]} · {when(h.at)}</span>
                    </span>
                    <span>{gesture(h)}{h.platform && <span className="text-[var(--ds-text-muted)]"> ({h.by})</span>}</span>
                    {h.reason && <span className="break-words text-xs text-[var(--ds-text-secondary)]">« {h.reason} »</span>}
                </div>
            ))}
        </Card>
    );
}

/**
 * The moderation of the whole platform (lot 6, palier 7, PR 2): the messages reported in every company, those left
 * waiting more than 7 days first; the courses reported from the shop window; those hidden; and the journal.
 */
export function PlatformModeration() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/moderation'), 'platform-moderation');
    const [fresh, setFresh] = useState(null);
    const [tab, setTab] = useState('reported');
    const list = useListTools({ text: (i) => `${i.title ?? ''} ${i.body ?? ''} ${i.author ?? ''} ${i.course?.title ?? ''} ${i.company ?? ''}`, title: (i) => i.title ?? i.body, placeholder: 'Rechercher un message', testId: 'moderation-tools' });
    const queue = fresh ?? data?.data;
    const act = async (path, action, reason, done) => {
        try {
            setFresh((await adminApi('POST', `/moderation/${path}/${action}`, { reason })).data);
            toast.success(done);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };
    const message = (item, action, reason = null) => act(`${item.kind}/${item.id}`, action, reason, {
        hide: __('Hidden. The company reads « hidden by the platform ».'),
        restore: __('Restored: everyone sees it again.'),
        keep: __('Kept: the reports are closed.'),
    }[action]);
    const listing = (item, action, reason = null) => act(`listing/${item.id}`, action, reason, action === 'withdraw' ? __('Withdrawn from the sale: the company reads why.') : __('Kept on sale: the reports are closed.'));
    const tabs = [
        ['reported', __('Reported messages'), queue?.reported.length],
        ['listings', __('Reported courses'), queue?.listings.length],
        ['hidden', __('Hidden messages'), queue?.hidden.length],
        ['journal', __('Journal')],
    ];
    const items = tab === 'journal' ? [] : queue?.[tab] ?? [];
    const empty = {
        reported: [__('Nothing to moderate'), __('No message is reported in any company.')],
        listings: [__('No course reported'), __('A course a visitor reports from the shop window comes here.')],
        hidden: [__('Nothing hidden'), __('The messages hidden in every company come here, to be restored if needed.')],
    }[tab];
    return (
        <>
            <PageHeader title={__('Moderation')} description={__('What is reported in every company, and the courses reported from the shop window. You act as « the platform »: the companies do not see your name.')} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {queue && (
                <div className="grid w-full min-w-0 gap-4">
                    <div role="tablist" aria-label={__('Moderation')} className="no-scrollbar flex gap-1 overflow-x-auto border-b border-[var(--ds-border-divider)]">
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
                    {tab === 'journal' && <Journal rows={queue.journal} />}
                    {tab !== 'journal' && list.tools(items.length)}
                    {empty && items.length === 0 && <EmptyState icon={ShieldCheck} title={empty[0]}>{empty[1]}</EmptyState>}
                    {items.length > 0 && list.apply(items).length === 0 && <div className="rounded-xl border border-dashed border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
                    {list.apply(items).map((item) => (
                        <Item
                            key={`${item.kind}:${item.id}`}
                            item={item}
                            platform
                            lateDays={queue.late_days}
                            actions={{
                                reported: (
                                    <>
                                        <Button size="sm" variant="outline" onClick={() => message(item, 'keep')}>{__('Keep it')}</Button>
                                        <HideButton onHide={(reason) => message(item, 'hide', reason)} />
                                    </>
                                ),
                                hidden: <Button size="sm" variant="outline" onClick={() => message(item, 'restore')}>{__('Restore the message')}</Button>,
                                listings: (
                                    <>
                                        {item.status === 'live' && (
                                            <Link to={`/formations/${item.id}`} target="_blank" rel="noopener" className={cn(badgeLink, 'mr-auto self-center')}>
                                                {__('See it on the shop window')}<ArrowUpRight className="size-3" aria-hidden />
                                            </Link>
                                        )}
                                        <Button size="sm" variant="outline" onClick={() => listing(item, 'keep')}>{item.status === 'live' ? __('Keep on sale') : __('Close the reports')}</Button>
                                        {item.status === 'live' && (
                                            <ReasonButton variant="destructive" label={__('Withdraw from the sale')} title={__('Withdraw this course from the sale?')} description={__('It leaves the shop window at once. The company reads your reason.')} onSend={(reason) => listing(item, 'withdraw', reason)} />
                                        )}
                                    </>
                                ),
                            }[tab]}
                        />
                    ))}
                </div>
            )}
        </>
    );
}
