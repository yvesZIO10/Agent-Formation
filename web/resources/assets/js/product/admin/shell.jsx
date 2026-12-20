import { Suspense, useEffect } from 'react';
import { Link, NavLink, Outlet, useLocation, useOutletContext } from 'react-router-dom';
import { IconActivity as Activity, IconBook as BookOpen, IconBuilding as Building2, IconInbox as Inbox, IconLayoutDashboard as LayoutDashboard, IconDevices as MonitorSmartphone, IconPackage as Package, IconLayoutSidebar as PanelLeft, IconReceipt as Receipt, IconRepeat as Repeat, IconFileDescription as ScrollText, IconSettings as Settings, IconShieldCheck as ShieldCheck, IconSparkles as Sparkles, IconBuildingStore as Store, IconTicket as TicketPercent, IconUsers as Users } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { fetchAccount, useResource } from '../lib';
import { Frame, Logo, ThemeToggle, UserMenu, ViewSwitcher, entry, useView } from '../shell';
import { FadeScrollView } from '../components/ui/Surfaces';
import { IconButton } from '../ui/icon-button';
import { adminApi } from './lib';

const isMac = /Mac|iPhone|iPad/.test(navigator.platform);

/** The signed-in super-admin, for the pages of the administration. */
export const useAdmin = () => useOutletContext();

/** The menu of the administration. */
const sections = () => [
    {
        items: [{ to: '/admin', label: __('Dashboard'), icon: LayoutDashboard, end: true }],
    },
    {
        label: __('Billing'),
        items: [
            { to: '/admin/plans', label: __('Plans'), icon: Package },
            { to: '/admin/orders', label: __('Orders'), icon: Receipt },
            { to: '/admin/subscriptions', label: __('Subscriptions'), icon: Repeat },
            { to: '/admin/coupons', label: __('Coupons'), icon: TicketPercent },
            { to: '/admin/market', label: __('Market place'), icon: Store },
        ],
    },
    {
        label: __('Accounts'),
        items: [
            { to: '/admin/users', label: __('Users'), icon: Users },
            { to: '/admin/workspaces', label: __('Companies'), icon: Building2 },
            { to: '/admin/moderation', label: __('Moderation'), icon: ShieldCheck },
        ],
    },
    {
        label: 'Site vitrine',
        items: [
            { to: '/admin/cms', label: 'CMS (Aide & Guides)', icon: BookOpen },
            { to: '/admin/contacts', label: 'Contacts', icon: Inbox, badgeKey: 'contacts_new' },
        ],
    },
    {
        label: __('Platform'),
        items: [
            { to: '/admin/models', label: __('AI models'), icon: Sparkles },
            { to: '/admin/settings', label: __('Settings'), icon: Settings },
            { to: '/admin/workstations', label: __('Workstations'), icon: MonitorSmartphone },
            { to: '/admin/audit', label: __('Audit journal'), icon: ScrollText },
            { to: '/admin/status', label: __('Status'), icon: Activity },
        ],
    },
];

function AdminSidebar({ user, onNavigate, onCollapse }) {
    const [, choose] = useView(user, user.workspace_role, user.team_leads ?? []);
    const { data: contactCounts, reload: reloadContacts } = useResource(() => adminApi('GET', '/contacts/counts').catch(() => null), 'admin-contacts-counts');
    useEffect(() => {
        const refresh = () => reloadContacts();
        window.addEventListener('demobox:contacts-updated', refresh);
        return () => window.removeEventListener('demobox:contacts-updated', refresh);
    }, [reloadContacts]);
    const newContacts = contactCounts?.counts?.new ?? 0;
    return (
        <div className="flex h-full flex-col gap-3 px-2 py-3">
            <div className="flex h-9 items-center justify-between pl-2">
                <Link to="/admin" onClick={onNavigate}><Logo className="text-base" /></Link>
                {onCollapse && <IconButton label={__('Fold the sidebar')} tooltip="right" shortcut={[isMac ? '⌘' : 'Ctrl', 'B']} onClick={onCollapse}><PanelLeft /></IconButton>}
            </div>
            <ViewSwitcher user={user} role={user.workspace_role} leads={user.team_leads ?? []} view="platform" choose={choose} onNavigate={onNavigate} />
            <FadeScrollView surfaceColor="var(--ds-surface-sidebar)" fadeTop fadeBottom containerClassName="-mx-2 min-h-0 flex-1" className="px-2">
                <nav className="grid grid-cols-1 content-start gap-4 pt-2 pb-10" aria-label={__('Administration menu')}>
                    {sections().map((section, index) => (
                        <div key={index} className="grid grid-cols-1 gap-px">
                            {section.label && <p className="flex h-8 items-center px-2 text-xs font-medium text-[var(--ds-text-muted)]">{section.label}</p>}
                            {section.items.map(({ to, label, icon: Icon, end, badgeKey }) => (
                                <NavLink key={to} to={to} end={end} onClick={onNavigate} className={({ isActive }) => entry(isActive)}>
                                    <Icon aria-hidden />
                                    <span className="min-w-0 flex-1 truncate">{label}</span>
                                    {badgeKey === 'contacts_new' && newContacts > 0 && (
                                        <span className="rounded-full bg-[var(--ds-blue-dot)] px-1.5 py-0.5 text-[11px] font-medium leading-none tabular-nums text-[var(--ds-on-brand)]">
                                            {newContacts}
                                        </span>
                                    )}
                                </NavLink>
                            ))}
                        </div>
                    ))}
                </nav>
            </FadeScrollView>
            <div className="grid grid-cols-[minmax(0,1fr)] gap-1">
                <div className="flex min-w-0 items-center gap-1">
                    <UserMenu user={user} />
                    <ThemeToggle />
                </div>
            </div>
        </div>
    );
}

export function AdminShell() {
    const { data: user, error, loading, reload } = useResource(() => fetchAccount());
    const { pathname } = useLocation();
    const bare = /^\/admin\/cms\/[^/]+$/.test(pathname);

    if (!user) {
        return (
            <div className="mx-auto max-w-3xl p-6">
                {loading ? <Loading /> : <LoadError error={error} retry={reload} />}
            </div>
        );
    }

    // The server already sends anyone else to the application.
    if (user.role !== 'admin') {
        window.location.href = '/app';
        return null;
    }

    return (
        <Frame home="/admin" other="/app" bare={bare} wide sidebar={(props) => <AdminSidebar user={user} {...props} />}>
            <Suspense fallback={<Loading />}>
                <Outlet context={{ user }} />
            </Suspense>
        </Frame>
    );
}
