import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconArrowDown as ArrowDown, IconArrowRight as ArrowRight, IconArrowUp as ArrowUp, IconWaveSine as AudioLines, IconBuilding as Building2, IconCircleCheck as CircleCheck, IconMovie as Clapperboard, IconCreditCard as CreditCard, IconPackage as Package, IconPlug as Plug, IconReceipt as Receipt, IconRepeat as Repeat, IconRoute as Route, IconSearch as Search, IconSparkles as Sparkles, IconUsers as Users } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { PageHeader } from '../common';
import { cn, dateOf, useResource } from '../lib';
import { SearchField } from '../ui/input';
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
        { key: 'films', icon: Clapperboard, title: __('Start the film studio'), text: __('Its key, and the studio running on the server: without both, no film is made.'), href: '/admin/status', action: __('See the status') },
        { key: 'openai', icon: AudioLines, title: __('Connect OpenAI (Voice, GPT-Live & Webinars)'), text: __('Powers tutorial voice-overs, voice chat, AI live webinars and Qdrant semantic search.'), href: '/admin/settings/voice', action: __('Configure') },
        { key: 'openrouter', icon: Route, title: __('Connect OpenRouter (AI Media & Models)'), text: __('Powers extra catalog LLMs, AI visuals, videos and Lyria 3 soundtracks.'), href: '/admin/settings/openrouter', action: __('Configure') },
        { key: 'composio', icon: Plug, title: __('Connect Composio (MCP external tools)'), text: __('Optional: lets companies connect HubSpot, Google Calendar, Slack or Notion to webinar funnels.'), href: '/admin/settings/composio', action: __('Configure') },
    ];
    if (steps.every((step) => data.setup[step.key])) {
        return null;
    }

    return (
        <Card className="mb-6 p-5 sm:p-6">
            <h2 className="mb-4 font-semibold">{__('Configure DemoBox')}</h2>
            <ul className="grid gap-4">
                {steps.map(({ key, icon: Icon, title, text, href, action }) => (
                    <li key={key} className="flex flex-wrap items-center gap-3 sm:flex-nowrap">
                        <span className="grid size-9 shrink-0 place-items-center rounded-md bg-[var(--ds-fill-nav-active)] [&_svg]:size-4"><Icon aria-hidden /></span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium">{title}</p>
                            <p className="text-sm text-[var(--ds-text-secondary)]">{text}</p>
                        </div>
                        {data.setup[key]
                            ? <span className="flex shrink-0 items-center gap-1.5 text-sm font-medium text-[var(--ds-green)]"><CircleCheck className="size-4" aria-hidden />{__('Done')}</span>
                            : <Button asChild variant="outline" size="sm" className="shrink-0"><a href={href}>{action}</a></Button>}
                    </li>
                ))}
            </ul>
        </Card>
    );
}

const formatCount = (value) => Number(value || 0).toLocaleString('fr-FR');

function Stat({ icon: Icon, label, path, to }) {
    const { data } = useResource(() => adminApi('GET', path));
    return (
        <Link to={to} className="rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] p-4 transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]" style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}>
            <span className="flex items-center gap-2 text-sm text-[var(--ds-text-secondary)] [&_svg]:size-4"><Icon aria-hidden />{label}</span>
            {data ? <span className="mt-2 block font-sans text-2xl font-semibold tracking-[-0.015em] text-[var(--ds-text-primary)] tabular-nums">{formatCount(data.count)}</span> : <Skeleton className="mt-2 h-8 w-16" />}
        </Link>
    );
}

/** The last five of a list, and the way to the whole list. */
function Recent({ title, path, to, row }) {
    const { data } = useResource(() => adminApi('GET', `${path}?sort=created_at:desc&limit=5`));
    return (
        <Card className="flex min-w-0 flex-col">
            <div className="flex items-center justify-between gap-2 px-4 pt-4 pb-2">
                <h2 className="min-w-0 truncate font-semibold">{title}</h2>
                <Link to={to} className={cn(badgeLink, 'shrink-0')}>{__('See all')}<ArrowRight className="size-3" aria-hidden /></Link>
            </div>
            {!data && <div className="grid gap-2 p-4">{[1, 2, 3].map((n) => <Skeleton key={n} className="h-10" />)}</div>}
            {data && data.data.length === 0 && <p className="px-4 pb-4 text-sm text-[var(--ds-text-secondary)]">{__('Nothing yet.')}</p>}
            {data && data.data.length > 0 && (
                <ul className="divide-y divide-[var(--ds-border)]">
                    {data.data.map((item) => <li key={item.id} className="flex min-w-0 items-center gap-2 px-4 py-3 text-sm sm:gap-3">{row(item)}</li>)}
                </ul>
            )}
        </Card>
    );
}

/** One figure of the learning or of the market place. */
function Figure({ label, value, hint }) {
    return (
        <Card className="grid min-w-0 content-start gap-1 p-4">
            <span className="text-sm text-[var(--ds-text-secondary)]">{label}</span>
            <span className="break-words font-sans text-2xl font-semibold tracking-[-0.015em] text-[var(--ds-text-primary)] tabular-nums">{value}</span>
            {hint && <span className="text-xs text-[var(--ds-text-muted)]">{hint}</span>}
        </Card>
    );
}

const columns = () => [
    ['name', __('Company'), false],
    ['members', __('Members'), true],
    ['courses', __('Courses published'), true],
    ['active', __('Active learners'), true],
    ['completed', __('Courses finished'), true],
    ['on_sale', __('On sale'), true],
    ['sold', __('Market sales'), true],
    ['commission', __('Commission'), true],
];

/**
 * The learning and the market place of the whole platform, then each company, sorted as asked (lot 6, palier 7, PR 1).
 */
function Learning() {
    const { data } = useResource(() => adminApi('GET', '/dashboard/figures'), 'dashboard-figures');
    const [sort, setSort] = useState(['active', 'desc']);
    const [search, setSearch] = useState('');
    const companies = useMemo(() => {
        const rows = (data?.data.companies ?? []).filter((c) => c.name.toLowerCase().includes(search.trim().toLowerCase()));
        const [key, way] = sort;
        return [...rows].sort((a, b) => (key === 'name' ? a.name.localeCompare(b.name) : a[key] - b[key]) * (way === 'asc' ? 1 : -1));
    }, [data, sort, search]);
    if (!data) {
        return <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">{[1, 2, 3, 4].map((n) => <Skeleton key={n} className="h-24" />)}</div>;
    }
    const p = data.data.platform;
    const days = data.data.active_days;
    const sortBy = (key) => setSort(([k, way]) => [key, k === key && way === 'desc' ? 'asc' : 'desc']);
    return (
        <section className="mb-6 grid min-w-0 gap-3" data-testid="platform-figures">
            <h2 className="font-semibold">{__('Learning and market place')}</h2>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Figure label={__('Companies that train')} value={formatCount(p.teaching)} hint={p.courses === 1 ? __('1 published course') : __(':n published courses', { n: formatCount(p.courses) })} />
                <Figure label={__('Active learners')} value={formatCount(p.active)} hint={__('Over the last :days days', { days })} />
                <Figure label={__('Courses finished')} value={formatCount(p.completed)} hint={__(':n over the last :days days', { n: formatCount(p.completed_recent), days })} />
                <Figure label={__('Courses on sale')} value={formatCount(p.on_sale)} hint={p.sales === 1 ? __('1 sale') : __(':n sales', { n: formatCount(p.sales) })} />
                <Figure label={__('Sold on the market place')} value={price(p.sold, 'XOF')} hint={__('Refunds deducted')} />
                <Figure label={__('Commission kept')} value={price(p.commission, 'XOF')} />
                <Figure label={__('To be paid to the companies')} value={price(p.due, 'XOF')} hint={__('Past the refund delay')} />
                <Figure label={__('Paid to the companies')} value={price(p.paid_out, 'XOF')} />
            </div>
            <Card className="min-w-0 overflow-hidden">
                <div className="flex flex-wrap items-center justify-between gap-3 px-4 pt-4 pb-2">
                    <h3 className="font-semibold">{__('Companies')}</h3>
                    <div className="relative w-full max-w-64">
                        <SearchField value={search} onChange={(e) => setSearch(e.target.value)} placeholder={__('Search a company')} aria-label={__('Search a company')} />
                    </div>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm" data-testid="companies-figures">
                        <thead className="text-xs text-[var(--ds-text-muted)]">
                            <tr className="border-b border-[var(--ds-border-divider)]">
                                {columns().map(([key, label, numeric]) => (
                                    <th key={key} className={cn('px-3 py-2 font-medium', numeric ? 'text-right' : 'text-left')} aria-sort={sort[0] === key ? (sort[1] === 'asc' ? 'ascending' : 'descending') : undefined}>
                                        <button type="button" onClick={() => sortBy(key)} className={cn('hit inline-flex items-center gap-1 hover:text-[var(--ds-text-primary)]', sort[0] === key && 'text-[var(--ds-text-primary)]')}>
                                            {label}
                                            {sort[0] === key && (sort[1] === 'asc' ? <ArrowUp className="size-3" aria-hidden /> : <ArrowDown className="size-3" aria-hidden />)}
                                        </button>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[var(--ds-border-divider)]">
                            {companies.map((c) => (
                                <tr key={c.id}>
                                    <td className="px-3 py-2"><Link to={`/admin/workspaces/${c.id}`} className="-my-1.5 block max-w-56 truncate py-1.5 font-medium hover:underline pointer-coarse:-my-3 pointer-coarse:py-3">{c.name}</Link></td>
                                    <td className="px-3 py-2 text-right tabular-nums">{formatCount(c.members)}</td>
                                    <td className="px-3 py-2 text-right tabular-nums">{formatCount(c.courses)}</td>
                                    <td className="px-3 py-2 text-right tabular-nums">{formatCount(c.active)}</td>
                                    <td className="px-3 py-2 text-right tabular-nums">{formatCount(c.completed)}</td>
                                    <td className="px-3 py-2 text-right tabular-nums">{formatCount(c.on_sale)}</td>
                                    <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">{price(c.sold, 'XOF')}</td>
                                    <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">{price(c.commission, 'XOF')}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {companies.length === 0 && <p className="px-4 py-6 text-center text-sm text-[var(--ds-text-secondary)]">{__('No company found.')}</p>}
                </div>
            </Card>
        </section>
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
            <Learning />
            <div className="grid min-w-0 gap-4 xl:grid-cols-3">
                <Recent
                    title={__('New users')}
                    path="/users"
                    to="/admin/users"
                    row={(u) => (
                        <>
                            <Link to={`/admin/users/${u.id}`} className="-my-1.5 min-w-0 flex-1 truncate py-1.5 hover:underline pointer-coarse:-my-3 pointer-coarse:py-3">{u.first_name} {u.last_name}</Link>
                            <span className="shrink-0 text-[var(--ds-text-secondary)]">{dateOf(u.created_at)}</span>
                        </>
                    )}
                />
                <Recent
                    title={__('Subscriptions')}
                    path="/subscriptions"
                    to="/admin/subscriptions"
                    row={(s) => (
                        <>
                            <Link to={`/admin/subscriptions/${s.id}`} className="-my-1.5 min-w-0 flex-1 truncate py-1.5 hover:underline pointer-coarse:-my-3 pointer-coarse:py-3">{s.workspace?.name || s.plan.title}</Link>
                            <Badge variant={statusVariant(s.status)} className="shrink-0">{subscriptionStatusLabels()[s.status] || s.status}</Badge>
                        </>
                    )}
                />
                <Recent
                    title={__('Orders')}
                    path="/orders"
                    to="/admin/orders"
                    row={(o) => (
                        <>
                            <div className="min-w-0 flex-1">
                                <Link to={`/admin/orders/${o.id}`} className="-my-1.5 block truncate py-1.5 hover:underline pointer-coarse:-my-3 pointer-coarse:py-3">{o.workspace?.name || o.plan?.title || '—'}</Link>
                                <p className="text-xs text-[var(--ds-text-secondary)] tabular-nums">{price(o.total, o.currency?.code)}</p>
                            </div>
                            <Badge variant={statusVariant(o.status)} className="shrink-0">{orderStatusLabels()[o.status] || o.status}</Badge>
                        </>
                    )}
                />
            </div>
        </>
    );
}
