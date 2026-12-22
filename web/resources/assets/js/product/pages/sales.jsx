import { useState } from 'react';
import { IconCash as Banknote, IconPencil as Pencil, IconShoppingBag as ShoppingBag, IconDeviceMobile as Smartphone } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, LoadError, Loading, PageHeader, useListTools, NextStep } from '../common';
import { api, canManage, dateOf, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { price } from '../admin/lib';

/** Where a sale stands, in the words of the company. */
const states = () => ({
    waiting: [__('Within the delay'), 'default'],
    due: [__('To be paid'), 'warning'],
    paying: [__('Being transferred'), 'warning'],
    in_payout: [__('Paid out'), 'success'],
    refunded: [__('Refunded'), 'destructive'],
});

const payoutStates = () => ({
    sent: [__('Transfer sent'), 'warning'],
    success: [__('Received'), 'success'],
    failed: [__('Failed'), 'destructive'],
});

/** One figure of the summary. */
function Figure({ label, value, hint, strong = false }) {
    return (
        <Card className="grid content-start gap-1 p-4">
            <span className="text-xs text-[var(--ds-text-secondary)]">{label}</span>
            <span className={strong ? 'text-xl font-semibold tabular-nums' : 'text-lg font-medium tabular-nums'}>{price(value)}</span>
            {hint && <span className="text-xs text-[var(--ds-text-muted)]">{hint}</span>}
        </Card>
    );
}

/** The account the sales are paid on: shown to the admins, given by the owner, checked by Paystack. */
function PayoutAccount({ path, account, mayEdit, onSaved }) {
    const [editing, setEditing] = useState(false);
    const banks = useResource(() => (editing ? api('GET', `${path}/payout-account/banks`) : null), editing ? 'banks' : 'banks-off');
    const [form, setForm] = useState({ bank_code: account?.bank_code ?? '', account_number: '', holder: account?.holder ?? '' });
    const [busy, setBusy] = useState(false);
    const set = (patch) => setForm((f) => ({ ...f, ...patch }));
    const chosen = banks.data?.data.find((b) => b.code === form.bank_code);
    const save = async () => {
        setBusy(true);
        try {
            onSaved((await api('PUT', `${path}/payout-account`, form)).data);
            setEditing(false);
            toast.success(__('Account checked by Paystack and saved.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    const Icon = account?.kind === 'mobile_money' ? Smartphone : Banknote;

    return (
        <Card className="grid gap-4 p-4 sm:p-5" data-testid="payout-account">
            <div className="grid gap-1">
                <h2 className="font-sans text-base font-semibold">{__('Payout account')}</h2>
                <p className="text-xs text-[var(--ds-text-muted)]">{__('Where the platform sends your sales. Paystack checks it and keeps it: the platform keeps its last four digits only.')}</p>
            </div>
            {account && !editing && (
                <div className="flex flex-wrap items-center gap-3">
                    <p className="flex min-w-0 flex-1 items-center gap-3 text-sm">
                        <Icon className="size-5 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                        <span className="grid min-w-0">
                            <span className="truncate font-medium">{account.bank_name} ••••{account.last4}</span>
                            <span className="truncate text-xs text-[var(--ds-text-secondary)]">{account.holder}</span>
                        </span>
                    </p>
                    {mayEdit && <Button variant="outline" size="sm" onClick={() => setEditing(true)}><Pencil />{__('Change')}</Button>}
                </div>
            )}
            {!account && !editing && (mayEdit
                ? <Button className="justify-self-start" onClick={() => setEditing(true)}>{__('Give the account')}</Button>
                : <p className="text-sm text-[var(--ds-text-secondary)]">{__('The owner of the company gives the account. Until then, the sales wait.')}</p>)}
            {editing && (
                <div className="grid gap-4">
                    {banks.loading && !banks.data && <Loading rows={2} />}
                    {banks.error && <LoadError error={banks.error} retry={banks.reload} />}
                    {banks.data && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid min-w-0 content-start gap-2 sm:col-span-2">
                                <Label>{__('Bank or mobile money')}</Label>
                                <Select
                                    aria-label={__('Bank or mobile money')}
                                    value={form.bank_code}
                                    onValueChange={(v) => set({ bank_code: v })}
                                    placeholder={__('Choose')}
                                    options={banks.data.data.map((b) => ({ value: b.code, label: b.kind === 'mobile_money' ? __('Mobile money — :name', { name: b.name }) : b.name }))}
                                />
                            </div>
                            <div className="grid min-w-0 content-start gap-2">
                                <Label htmlFor="payout-number">{chosen?.kind === 'mobile_money' ? __('Phone number') : __('Account number (RIB)')}</Label>
                                <Input id="payout-number" value={form.account_number} maxLength={40} autoComplete="off" onChange={(e) => set({ account_number: e.target.value })} />
                            </div>
                            <div className="grid min-w-0 content-start gap-2">
                                <Label htmlFor="payout-holder">{__('Holder')}</Label>
                                <Input id="payout-holder" value={form.holder} maxLength={120} onChange={(e) => set({ holder: e.target.value })} />
                            </div>
                        </div>
                    )}
                    <div className="flex justify-end gap-2">
                        <Button variant="ghost" onClick={() => setEditing(false)}>{__('Cancel')}</Button>
                        <Button busy={busy} disabled={!form.bank_code || form.account_number.trim().length < 6 || !form.holder.trim()} onClick={save}>{__('Save the account')}</Button>
                    </div>
                </div>
            )}
        </Card>
    );
}

/** « Sales » (lot 6, palier 6, PR 5): what the market place brings the company, and what it was paid. */
export function Sales() {
    const { role, workspace } = useSession();
    const allowed = canManage(role);
    const path = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', `${path}/sales`) : null), `${workspace.id}:sales:${allowed ? '1' : '0'}`);
    const [account, setAccount] = useState(undefined);
    const list = useListTools({ text: (sale) => `${sale.title} ${sale.buyer ?? ''}`, placeholder: 'Rechercher une vente : formation ou acheteur', testId: 'sales-tools' });

    if (!allowed) {
        return <Forbidden />;
    }
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    const sales = data.data;
    const s = sales.summary;
    const every = s.every === 'week' ? __('every week') : __('every month');

    return (
        <>
            <PageHeader title={__('Market sales')} description={__('Your courses sold on the market place: what each sale brings, net of the commission and of the Paystack fees, and the payouts.')} />
            <div className="grid min-w-0 max-w-5xl grid-cols-1 gap-6" data-testid="sales">
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Figure label={__('Sold')} value={s.sold} />
                    <Figure label={__('Commission of the platform')} value={s.commission} />
                    <Figure label={__('Paystack fees')} value={s.fees} />
                    <Figure label={__('Your revenue')} value={s.net} strong />
                </div>
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Figure label={__('Within the refund delay')} value={s.waiting} hint={__(':days days after the purchase', { days: s.refund_days })} />
                    <Figure label={__('To be paid')} value={s.due} hint={__('At the next payout, :every', { every })} />
                    <Figure label={__('Being transferred')} value={s.paying} />
                    <Figure label={__('Paid out')} value={s.paid} />
                </div>
                <PayoutAccount key={sales.account?.updated_at ?? 'none'} path={path} account={account === undefined ? sales.account : account} mayEdit={sales.may_edit_account} onSaved={setAccount} />
                {sales.payouts.length > 0 && (
                    <Card className="p-2">
                        <h2 className="px-2 py-1.5 font-sans text-base font-semibold">{__('Payouts')}</h2>
                        <ul className="grid divide-y divide-[var(--ds-border-divider)]">
                            {sales.payouts.map((payout) => {
                                const [label, variant] = payoutStates()[payout.status] ?? [payout.status, 'default'];
                                return (
                                    <li key={payout.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-2 py-2 text-sm">
                                        <span className="w-28 shrink-0 text-[var(--ds-text-secondary)]">{dateOf(payout.created_at)}</span>
                                        <span className="min-w-0 flex-1 truncate text-[var(--ds-text-secondary)]">{payout.recipient}</span>
                                        <span className="font-medium tabular-nums">{price(payout.amount)}</span>
                                        <Badge variant={variant}>{label}</Badge>
                                    </li>
                                );
                            })}
                        </ul>
                    </Card>
                )}
                {sales.sales.length === 0
                    ? <EmptyState icon={ShoppingBag} title={__('No sale yet')} action={<NextStep to="/app/courses">Choisir une formation à vendre</NextStep>}>{__('The courses you put on sale are sold from the shop window of the market place.')}</EmptyState>
                    : (
                        <div className="grid min-w-0 grid-cols-1 gap-3">
                        {list.tools(sales.sales.length)}
                        <Card className="min-w-0 overflow-hidden">
                            {/* On a narrow screen only, the table scrolls sideways inside its card. */}
                            <div className="min-w-0 overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="text-left text-xs text-[var(--ds-text-muted)]">
                                    <tr className="border-b border-[var(--ds-border-divider)]">
                                        <th className="whitespace-nowrap px-2.5 py-2 font-medium">{__('Date')}</th>
                                        <th className="px-2.5 py-2 font-medium">{__('Course')}</th>
                                        <th className="whitespace-nowrap px-2.5 py-2 text-right font-medium">{__('Price')}</th>
                                        <th className="whitespace-nowrap px-2.5 py-2 text-right font-medium">{__('Commission')}</th>
                                        <th className="whitespace-nowrap px-2.5 py-2 text-right font-medium">{__('Fees')}</th>
                                        <th className="whitespace-nowrap px-2.5 py-2 text-right font-medium">{__('Net')}</th>
                                        <th className="whitespace-nowrap px-2.5 py-2 font-medium">{__('State')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--ds-border-divider)]">
                                    {list.apply(sales.sales).map((sale, n) => {
                                        const [label, variant] = states()[sale.state] ?? [sale.state, 'default'];
                                        return (
                                            // eslint-disable-next-line react/no-array-index-key -- a sale has no id of its own here
                                            <tr key={n}>
                                                <td className="whitespace-nowrap px-2.5 py-2 text-[var(--ds-text-secondary)]">{dateOf(sale.paid_at)}</td>
                                                <td className="min-w-0 px-2.5 py-2"><span className="block max-w-48 truncate">{sale.title}</span><span className="text-xs text-[var(--ds-text-muted)]">{sale.buyer}</span></td>
                                                <td className="whitespace-nowrap px-2.5 py-2 text-right tabular-nums">{price(sale.price)}{sale.list_price !== null && sale.list_price !== sale.price && <span className="block text-xs text-[var(--ds-text-muted)] line-through">{price(sale.list_price)}</span>}</td>
                                                <td className="whitespace-nowrap px-2.5 py-2 text-right tabular-nums text-[var(--ds-text-secondary)]">−{price(sale.commission)}</td>
                                                <td className="whitespace-nowrap px-2.5 py-2 text-right tabular-nums text-[var(--ds-text-secondary)]">−{price(sale.fees)}</td>
                                                <td className="whitespace-nowrap px-2.5 py-2 text-right font-medium tabular-nums">{price(sale.net)}</td>
                                                <td className="whitespace-nowrap px-2.5 py-2"><Badge variant={variant} className="whitespace-nowrap">{label}</Badge></td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                            </div>
                        </Card>
                        </div>
                    )}
            </div>
        </>
    );
}
