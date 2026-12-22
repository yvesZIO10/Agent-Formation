import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { IconCopy as Copy, IconDownload as Download, IconPencil as Pencil, IconPlus as Plus, IconSearch as Search, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, LoadError, Loading, PageHeader } from '../common';
import { dateOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { SearchField } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { PlanIcon } from '../ui/tabler-icon-picker';
import {
    adminApi, billingCycleLabels, orderStatusLabels, planStatusLabels, planTierLabels, planTierVariant, price, statusVariant, subscriptionStatusLabels, useList,
} from './lib';
import { useAdmin } from './shell';

const ALL = 'all';

/** Options of a select from a map of labels, with « every » first. */
const choices = (every, labels) => [
    { value: ALL, label: every },
    ...Object.entries(labels).map(([value, label]) => ({ value, label })),
];

/** The plans, for the filters and the forms that name one. */
export function usePlans() {
    const { data } = useResource(() => adminApi('GET', '/plans?limit=250'));
    return data?.data || [];
}

/** Search, filters and sort, written in the address so a link opens the same list. */
function Toolbar({ filters, sorts, params, setParams }) {
    const [text, setText] = useState(params.get('query') || '');

    const set = (name, value) => {
        const next = new URLSearchParams(params);
        if (value && value !== ALL) {
            next.set(name, value);
        } else {
            next.delete(name);
        }
        setParams(next, { replace: true });
    };

    useEffect(() => {
        if (text === (params.get('query') || '')) {
            return undefined;
        }
        const timer = setTimeout(() => set('query', text.trim()), 300);
        return () => clearTimeout(timer);
    });

    return (
        <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:flex-wrap">
            <div className="relative sm:min-w-56 sm:flex-1">
                <SearchField value={text} onChange={(e) => setText(e.target.value)} placeholder={__('Search')} aria-label={__('Search')} />
            </div>
            {filters.map((filter) => (
                <Select
                    key={filter.name}
                    aria-label={filter.label}
                    className="sm:w-auto sm:min-w-48 sm:max-w-72"
                    value={params.get(filter.name) || ALL}
                    onValueChange={(value) => set(filter.name, value)}
                    options={filter.options}
                />
            ))}
            {sorts.length > 0 && (
                <Select
                    aria-label={__('Sort')}
                    className="sm:w-auto sm:min-w-48 sm:max-w-72"
                    value={params.get('sort') || sorts[0].value}
                    onValueChange={(value) => set('sort', value === sorts[0].value ? null : value)}
                    options={sorts}
                />
            )}
        </div>
    );
}

/**
 * A list of the administration: its header, search, filters, rows and the
 * next page on demand. `row` draws one item, given the list to reload or patch.
 */
function DataTable({ title, path, filters = [], sorts = [], actions, row, empty, exportable }) {
    const [params, setParams] = useSearchParams();
    const list = useList(path, params.toString());
    const [exporting, setExporting] = useState(false);
    const filtered = [...params.keys()].some((key) => key !== 'sort');

    const exportAll = async () => {
        setExporting(true);
        try {
            await adminApi('POST', `${path}/export`);
            toast.success(__('The export is on its way to your e-mail address.'));
        } catch (error) {
            toast.error(humanError(error));
        } finally {
            setExporting(false);
        }
    };

    return (
        <>
            <PageHeader title={title} description={list.total === null ? null : __(':count in total', { count: list.total })}>
                {exportable && <Button variant="outline" busy={exporting} onClick={exportAll}><Download />{__('Export')}</Button>}
                {actions}
            </PageHeader>
            <Toolbar filters={filters} sorts={sorts} params={params} setParams={setParams} />
            {list.error && list.items.length === 0 && <LoadError error={list.error} retry={list.reload} />}
            {!list.error && list.busy && list.items.length === 0 && <Loading />}
            {!list.busy && !list.error && list.items.length === 0 && (
                <EmptyState
                    title={filtered ? __('Nothing matches') : empty}
                    action={filtered && <Button variant="outline" onClick={() => setParams({}, { replace: true })}>{__('Clear the filters')}</Button>}
                />
            )}
            {list.items.length > 0 && (
                <Card>
                    <ul className="divide-y divide-[var(--ds-border)]">
                        {list.items.map((item) => (
                            <li key={item.id} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">{row(item, list)}</li>
                        ))}
                    </ul>
                </Card>
            )}
            {list.more && (
                <div className="mt-4 flex justify-center">
                    <Button variant="outline" busy={list.busy} onClick={list.loadMore}>{__('Show more')}</Button>
                </div>
            )}
        </>
    );
}

/** The main text of a row: its title, badges after it, a line below. */
const Main = ({ title, href, badges, children }) => (
    <div className="min-w-0 flex-1">
        <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
            {href ? <Link to={href} className="-my-1.5 truncate py-1.5 hover:underline pointer-coarse:-my-3 pointer-coarse:py-3">{title}</Link> : <span className="truncate">{title}</span>}
            {badges}
        </p>
        {children && <p className="truncate text-sm text-[var(--ds-text-secondary)]">{children}</p>}
    </div>
);

const Meta = ({ children }) => <span className="text-sm text-[var(--ds-text-secondary)] tabular-nums sm:w-36 sm:text-right">{children}</span>;

const EditLink = ({ href, label }) => (
    <Button asChild variant="ghost" size="icon" aria-label={label}><Link to={href}><Pencil /></Link></Button>
);

const sortByDate = () => [
    { value: 'created_at:desc', label: __('Newest first') },
    { value: 'created_at:asc', label: __('Oldest first') },
];

export function UsersList() {
    const { user: me } = useAdmin();

    const remove = async (user, list) => {
        const answer = await adminApi('DELETE', `/users/${user.id}`);
        const refused = {
            blocked_governance: __('Immediate deletion couldn’t be run on this installation.'),
            legal_hold: __('Deletion wasn’t carried out: this account is subject to a retention obligation.'),
            failed_retriable: __('Deletion ran into a temporary problem. Try again after checking the erasure process.'),
        }[answer?.status];
        if (refused) {
            toast.error(refused);
        } else if (['queued', 'processing'].includes(answer?.status)) {
            toast(__('Account deletion is in progress.'));
        } else {
            toast.success(__('User has been deleted successfully.'));
        }
        await list.reload();
    };

    const toggle = async (user, list) => {
        // Online and away are both active.
        const status = user.status === 0 ? 1 : 0;
        list.patch(user.id, { status });
        try {
            await adminApi('PATCH', `/users/${user.id}`, { status });
        } catch (error) {
            list.patch(user.id, { status: user.status });
            toast.error(humanError(error));
        }
    };

    return (
        <DataTable
            title={__('Users')}
            path="/users"
            exportable
            empty={__('There are no users yet.')}
            actions={<Button asChild><Link to="/admin/users/new"><Plus />{__('Add user')}</Link></Button>}
            filters={[
                { name: 'role', label: __('Role'), options: choices(__('Every role'), { 0: __('User'), 1: __('Platform administrator') }) },
                { name: 'status', label: __('Status'), options: choices(__('Every status'), { 1: __('Active'), 0: __('Inactive') }) },
                { name: 'is_email_verified', label: __('E-mail'), options: choices(__('Every e-mail'), { 1: __('Confirmed'), 0: __('Not confirmed') }) },
            ]}
            sorts={[...sortByDate(), { value: 'first_name', label: __('First name') }, { value: 'last_name', label: __('Last name') }]}
            row={(user, list) => (
                <>
                    <Main
                        title={`${user.first_name} ${user.last_name}`}
                        href={`/admin/users/${user.id}`}
                        badges={(
                            <>
                                {user.role === 1 && <Badge>{__('Platform administrator')}</Badge>}
                                {!user.is_email_verified && <Badge variant="warning">{__('E-mail not confirmed')}</Badge>}
                            </>
                        )}
                    >
                        {user.email}
                    </Main>
                    <Meta>{dateOf(user.created_at)}</Meta>
                    <div className="flex items-center gap-1">
                        <Switch
                            checked={user.status !== 0}
                            disabled={user.id === me.id}
                            onCheckedChange={() => toggle(user, list)}
                            aria-label={__('Account of :name active', { name: user.first_name })}
                            className="mr-2"
                        />
                        <EditLink href={`/admin/users/${user.id}`} label={__('Edit')} />
                        {user.id !== me.id && (
                            <ConfirmDialog
                                trigger={<Button variant="ghost" size="icon" aria-label={__('Delete')}><Trash2 /></Button>}
                                title={__('Delete :name?', { name: `${user.first_name} ${user.last_name}` })}
                                description={__('The account and all its data are deleted for good. This cannot be undone.')}
                                confirm={__('Delete')}
                                onConfirm={() => remove(user, list)}
                            />
                        )}
                    </div>
                </>
            )}
        />
    );
}

export function WorkspacesList() {
    return (
        <DataTable
            title={__('Companies')}
            path="/workspaces"
            exportable
            empty={__('There are no companies yet.')}
            filters={[
                { name: 'with_subscription', label: __('Subscription'), options: choices(__('With or without a subscription'), { 1: __('With subscription'), 0: __('Without subscription') }) },
            ]}
            sorts={[...sortByDate(), { value: 'name', label: __('Name') }]}
            row={(company) => (
                <>
                    <Main
                        title={company.name}
                        href={`/admin/workspaces/${company.id}`}
                        badges={(
                            <>
                                <Badge variant="outline">{company.kind === 'personal' ? __('Individual') : __('Shared')}</Badge>
                                {company.kind_review_required && <Badge variant="warning">{__('Kind to check')}</Badge>}
                            </>
                        )}
                    >
                        {company.owner ? `${company.owner.first_name} ${company.owner.last_name}` : ''}
                    </Main>
                    <span className="text-sm sm:w-40">{company.subscription ? company.subscription.plan.title : <span className="text-[var(--ds-text-secondary)]">{__('No subscription')}</span>}</span>
                    <Meta>{dateOf(company.created_at)}</Meta>
                </>
            )}
        />
    );
}

export function PlansList() {
    return (
        <DataTable
            title={__('Plans')}
            path="/plans"
            empty={__('There are no plans yet.')}
            actions={<Button asChild><Link to="/admin/plans/new"><Plus />{__('New plan')}</Link></Button>}
            filters={[
                { name: 'billing_cycle', label: __('Billing cycle'), options: choices(__('Every cycle'), billingCycleLabels()) },
                { name: 'status', label: __('Status'), options: choices(__('Every status'), planStatusLabels()) },
            ]}
            sorts={[{ value: 'superiority', label: __('Superiority') }, ...sortByDate(), { value: 'price', label: __('Price') }]}
            row={(plan, list) => (
                <>
                    <div className="flex min-w-0 flex-1 items-center gap-3">
                        <PlanIcon icon={plan.icon} boxed />
                        <Main
                            title={plan.title}
                            href={`/admin/plans/${plan.id}`}
                            badges={(
                                <>
                                    <Badge variant={plan.status === 1 ? 'success' : 'default'}>{planStatusLabels()[plan.status]}</Badge>
                                    {plan.billing_cycle !== 'one-time' && plan.tier && (
                                        <Badge variant={planTierVariant(plan.tier)}>{planTierLabels()[plan.tier] || plan.tier}</Badge>
                                    )}
                                    {plan.is_featured && <Badge variant="outline">{__('Featured')}</Badge>}
                                </>
                            )}
                        >
                            {billingCycleLabels()[plan.billing_cycle]}
                        </Main>
                    </div>
                    <Meta>{price(plan.price)}</Meta>
                    <div className="flex items-center gap-1">
                        <EditLink href={`/admin/plans/${plan.id}`} label={__('Edit')} />
                        <Button asChild variant="ghost" size="icon" aria-label={__('Duplicate')}><Link to={`/admin/plans/duplicate/${plan.id}`}><Copy /></Link></Button>
                        <ConfirmDialog
                            trigger={<Button variant="ghost" size="icon" aria-label={__('Delete')}><Trash2 /></Button>}
                            title={__('Delete the plan :title?', { title: plan.title })}
                            description={__('Companies already subscribed keep their subscription. This cannot be undone.')}
                            confirm={__('Delete')}
                            onConfirm={async () => {
                                await adminApi('DELETE', `/plans/${plan.id}`);
                                toast.success(__('Plan deleted.'));
                                await list.reload();
                            }}
                        />
                    </div>
                </>
            )}
        />
    );
}

export function SubscriptionsList() {
    const plans = usePlans();
    return (
        <DataTable
            title={__('Subscriptions')}
            path="/subscriptions"
            exportable
            empty={__('There are no subscriptions yet.')}
            filters={[
                { name: 'status', label: __('Status'), options: choices(__('Every status'), subscriptionStatusLabels()) },
                { name: 'plan', label: __('Plan'), options: choices(__('Every plan'), Object.fromEntries(plans.map((p) => [p.id, p.title]))) },
            ]}
            sorts={sortByDate()}
            row={(sub) => (
                <>
                    <Main
                        title={sub.workspace?.name || '—'}
                        href={`/admin/subscriptions/${sub.id}`}
                        badges={<Badge variant={statusVariant(sub.status)}>{subscriptionStatusLabels()[sub.status] || sub.status}</Badge>}
                    >
                        {[sub.plan?.title, billingCycleLabels()[sub.plan?.billing_cycle]].filter(Boolean).join(' · ')}
                    </Main>
                    <Meta>{dateOf(sub.created_at)}</Meta>
                </>
            )}
        />
    );
}

export function OrdersList() {
    const plans = usePlans();
    return (
        <DataTable
            title={__('Orders')}
            path="/orders"
            exportable
            empty={__('There are no orders yet.')}
            filters={[
                { name: 'status', label: __('Status'), options: choices(__('Every status'), orderStatusLabels()) },
                { name: 'billing_cycle', label: __('Billing cycle'), options: choices(__('Every cycle'), billingCycleLabels()) },
                { name: 'plan', label: __('Plan'), options: choices(__('Every plan'), Object.fromEntries(plans.map((p) => [p.id, p.title]))) },
            ]}
            sorts={sortByDate()}
            row={(order) => (
                <>
                    <Main
                        title={order.workspace?.name || '—'}
                        href={`/admin/orders/${order.id}`}
                        badges={<Badge variant={statusVariant(order.status)}>{orderStatusLabels()[order.status] || order.status}</Badge>}
                    >
                        {[order.plan?.title, billingCycleLabels()[order.plan?.billing_cycle]].filter(Boolean).join(' · ')}
                    </Main>
                    <span className="text-sm font-medium tabular-nums sm:w-32 sm:text-right">{price(order.total, order.currency?.code)}</span>
                    <Meta>{dateOf(order.created_at)}</Meta>
                </>
            )}
        />
    );
}

export function CouponsList() {
    const toggle = async (coupon, list) => {
        const status = coupon.status === 1 ? 0 : 1;
        list.patch(coupon.id, { status });
        try {
            await adminApi('PATCH', `/coupons/${coupon.id}`, { status });
        } catch (error) {
            list.patch(coupon.id, { status: coupon.status });
            toast.error(humanError(error));
        }
    };

    return (
        <DataTable
            title={__('Coupons')}
            path="/coupons"
            empty={__('There are no coupons yet.')}
            actions={<Button asChild><Link to="/admin/coupons/new"><Plus />{__('New coupon')}</Link></Button>}
            filters={[
                { name: 'status', label: __('Status'), options: choices(__('Every status'), { 1: __('Active'), 0: __('Inactive') }) },
            ]}
            sorts={[...sortByDate(), { value: 'title', label: __('Title') }]}
            row={(coupon, list) => (
                <>
                    <Main title={coupon.title} href={`/admin/coupons/${coupon.id}`} badges={<code className="rounded-sm bg-[var(--ds-fill-nav-active)] px-1.5 text-xs">{coupon.code}</code>}>
                        {coupon.discount_type === 'percentage'
                            ? __(':amount % off', { amount: coupon.amount / 100 })
                            : __(':amount off', { amount: price(coupon.amount) })}
                    </Main>
                    <div className="flex items-center gap-1">
                        <Switch checked={coupon.status === 1} onCheckedChange={() => toggle(coupon, list)} aria-label={__('Coupon :code active', { code: coupon.code })} className="mr-2" />
                        <EditLink href={`/admin/coupons/${coupon.id}`} label={__('Edit')} />
                        <ConfirmDialog
                            trigger={<Button variant="ghost" size="icon" aria-label={__('Delete')}><Trash2 /></Button>}
                            title={__('Delete the coupon :code?', { code: coupon.code })}
                            description={__('Orders that already used it keep their discount. This cannot be undone.')}
                            confirm={__('Delete')}
                            onConfirm={async () => {
                                await adminApi('DELETE', `/coupons/${coupon.id}`);
                                toast.success(__('Coupon deleted.'));
                                await list.reload();
                            }}
                        />
                    </div>
                </>
            )}
        />
    );
}

