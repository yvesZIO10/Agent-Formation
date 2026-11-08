import { Link, NavLink, Outlet, useOutletContext } from 'react-router-dom';
import {
    Activity, ArrowLeft, Building2, LayoutDashboard, Package, PanelLeft, Receipt, Repeat, Settings, Sparkles, TicketPercent, Users,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, useResource } from '../lib';
import { Frame, Logo, ThemeToggle, UserMenu, entry } from '../shell';
import { IconButton } from '../ui/icon-button';

const isMac = /Mac|iPhone|iPad/.test(navigator.platform);

/** The signed-in super-admin, for the pages of the administration. */
export const useAdmin = () => useOutletContext();

/**
 * The menu of the administration. An entry with `reload` is still drawn by the
 * server: it is reached by a full page load.
 */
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
        ],
    },
    {
        label: __('Accounts'),
        items: [
            { to: '/admin/users', label: __('Users'), icon: Users },
            { to: '/admin/workspaces', label: __('Companies'), icon: Building2 },
        ],
    },
    {
        label: __('Platform'),
        items: [
            { to: '/admin/models', label: __('AI models'), icon: Sparkles },
            { to: '/admin/settings', label: __('Settings'), icon: Settings, reload: true },
            { to: '/admin/status', label: __('Status'), icon: Activity, reload: true },
        ],
    },
];

function AdminSidebar({ user, onNavigate, onCollapse }) {
    return (
        <div className="flex h-full flex-col gap-3 px-2 py-3">
            <div className="flex h-9 items-center justify-between pl-2">
                <Link to="/admin" onClick={onNavigate}><Logo className="text-base" /></Link>
                {onCollapse && <IconButton label={__('Fold the sidebar')} tooltip="right" shortcut={[isMac ? '⌘' : 'Ctrl', 'B']} onClick={onCollapse}><PanelLeft /></IconButton>}
            </div>
            <nav className="-mx-2 grid min-h-0 flex-1 grid-cols-1 content-start gap-4 overflow-y-auto px-2" aria-label={__('Administration menu')}>
                {sections().map((section, index) => (
                    <div key={index} className="grid grid-cols-1 gap-px">
                        {section.label && <p className="flex h-9 items-center px-2 text-sm text-label-3">{section.label}</p>}
                        {section.items.map(({ to, label, icon: Icon, end, reload }) => (
                            reload
                                ? <a key={to} href={to} className={entry(false)}><Icon aria-hidden /><span className="truncate">{label}</span></a>
                                : (
                                    <NavLink key={to} to={to} end={end} onClick={onNavigate} className={({ isActive }) => entry(isActive)}>
                                        <Icon aria-hidden />
                                        <span className="truncate">{label}</span>
                                    </NavLink>
                                )
                        ))}
                    </div>
                ))}
            </nav>
            <div className="grid gap-1">
                <Link to="/app" onClick={onNavigate} className={entry(false)}><ArrowLeft aria-hidden /><span className="truncate">{__('Back to the application')}</span></Link>
                <div className="flex items-center gap-1">
                    <UserMenu user={user} />
                    <ThemeToggle />
                </div>
            </div>
        </div>
    );
}

export function AdminShell() {
    const { data: user, error, loading, reload } = useResource(() => api('GET', '/api/account'));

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
        <Frame home="/admin" other="/app" wide sidebar={(props) => <AdminSidebar user={user} {...props} />}>
            <Outlet context={{ user }} />
        </Frame>
    );
}
