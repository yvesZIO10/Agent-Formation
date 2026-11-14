import { Link } from 'react-router-dom';
import { ArrowRight, Building2, CircleCheck, CreditCard, Package, Receipt, Repeat, Sparkles, Users } from 'lucide-react';
import { __ } from '../../base/translate';
import { PageHeader } from '../common';
import { dateOf, useResource } from '../lib';
import { Button } from '../ui/button';
import { Badge, Card, Skeleton, badgeLink } from '../ui/misc';
import { adminApi, orderStatusLabels, price, statusVariant, subscriptionStatusLabels } from './lib';
import { useAdmin } from './shell';

/** What the platform needs before it can sell: each step done, or its link. */
function Setup() {
    const { data } = useResource(() => adminApi('GET', '/dashboard'));
    if (!data) {
        return null;
    }
    const steps = [
        { key: 'plans', icon: Package, title: __('Setup membership plans'), text: __('Create pricing plans for your users.'), href: '/admin/plans/new', action: __('Add pricing plan') },
        { key: 'payments', icon: CreditCard, title: __('Configure payment gateways'), text: __('Setup your payment gateways for transactions.'), href: '/admin/settings/payments/paystack', action: __('Configure') },
        { key: 'company', icon: Building2, title: __('Set business details'), text: __('Set your business details'), href: '/admin/settings/general', action: __('Business details') },
        { key: 'claude', icon: Sparkles, title: __('Connect Claude'), text: __('The key of the API of Anthropic, for the conversation and the agent.'), href: '/admin/settings/claude', action: __('Configure') },
    ];
    if (steps.every((step) => data.setup[step.key])) {
        return null;
    }

    return (
        <Card className="mb-6 p-5 sm:p-6">
            <h2 className="mb-4 font-semibold">{__('Configure Agent-Formation')}</h2>
            <ul className="grid gap-4">
                {steps.map(({ key, icon: Icon, title, text, href, action }) => (
                    <li key={key} className="flex items-center gap-3">
                        <span className="grid size-9 shrink-0 place-items-center rounded-md bg-fill-2 [&_svg]:size-4"><Icon aria-hidden /></span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium">{title}</p>
                            <p className="text-sm text-muted-foreground">{text}</p>
                        </div>
                        {data.setup[key]
                            ? <span className="flex items-center gap-1.5 text-sm font-medium text-success"><CircleCheck className="size-4" aria-hidden />{__('Done')}</span>
                            : <Button asChild variant="outline" size="sm"><a href={href}>{action}</a></Button>}
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function Stat({ icon: Icon, label, path, to }) {
    const { data } = useResource(() => adminApi('GET', path));
    return (
        <Link to={to} className="rounded-lg border border-stroke bg-surface p-4 transition-shadow duration-150 hover:shadow-float">
            <span className="flex items-center gap-2 text-sm text-muted-foreground [&_svg]:size-4"><Icon aria-hidden />{label}</span>
            {data ? <span className="mt-2 block font-serif text-3xl font-semibold tabular-nums">{data.count}</span> : <Skeleton className="mt-2 h-9 w-16" />}
        </Link>
    );
}

/** The last five of a list, and the way to the whole list. */
function Recent({ title, path, to, row }) {
    const { data } = useResource(() => adminApi('GET', `${path}?sort=created_at:desc&limit=5`));
    return (
        <Card className="flex flex-col">
            <div className="flex items-center justify-between px-4 pt-4 pb-2">
                <h2 className="font-semibold">{title}</h2>
                <Link to={to} className={badgeLink}>{__('See all')}<ArrowRight className="size-3" aria-hidden /></Link>
            </div>
            {!data && <div className="grid gap-2 p-4">{[1, 2, 3].map((n) => <Skeleton key={n} className="h-10" />)}</div>}
            {data && data.data.length === 0 && <p className="px-4 pb-4 text-sm text-muted-foreground">{__('Nothing yet.')}</p>}
            {data && data.data.length > 0 && (
                <ul className="divide-y divide-border">
                    {data.data.map((item) => <li key={item.id} className="flex items-center gap-3 px-4 py-3 text-sm">{row(item)}</li>)}
                </ul>
            )}
        </Card>
    );
}

export function Dashboard() {
    const { user } = useAdmin();
    return (
        <>
            <PageHeader title={__('Hello, :name', { name: user.first_name })} description={__('The state of the platform at a glance.')} />
            <Setup />
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat icon={Users} label={__('Users')} path="/users/count" to="/admin/users" />
                <Stat icon={Building2} label={__('Companies')} path="/workspaces/count" to="/admin/workspaces" />
                <Stat icon={Repeat} label={__('Active subscriptions')} path="/subscriptions/count?status=active" to="/admin/subscriptions?status=active" />
                <Stat icon={Receipt} label={__('Completed orders')} path="/orders/count?status=completed" to="/admin/orders?status=completed" />
            </div>
            <div className="grid gap-4 lg:grid-cols-3">
                <Recent
                    title={__('New users')}
                    path="/users"
                    to="/admin/users"
                    row={(u) => (
                        <>
                            <Link to={`/admin/users/${u.id}`} className="min-w-0 flex-1 truncate hover:underline">{u.first_name} {u.last_name}</Link>
                            <span className="text-muted-foreground">{dateOf(u.created_at)}</span>
                        </>
                    )}
                />
                <Recent
                    title={__('Subscriptions')}
                    path="/subscriptions"
                    to="/admin/subscriptions"
                    row={(s) => (
                        <>
                            <Link to={`/admin/subscriptions/${s.id}`} className="min-w-0 flex-1 truncate hover:underline">{s.workspace?.name || s.plan.title}</Link>
                            <Badge variant={statusVariant(s.status)}>{subscriptionStatusLabels()[s.status] || s.status}</Badge>
                        </>
                    )}
                />
                <Recent
                    title={__('Orders')}
                    path="/orders"
                    to="/admin/orders"
                    row={(o) => (
                        <>
                            <Link to={`/admin/orders/${o.id}`} className="min-w-0 flex-1 truncate hover:underline">{o.workspace?.name || o.plan.title}</Link>
                            <span className="tabular-nums">{price(o.total, o.currency.code)}</span>
                            <Badge variant={statusVariant(o.status)}>{orderStatusLabels()[o.status] || o.status}</Badge>
                        </>
                    )}
                />
            </div>
        </>
    );
}
