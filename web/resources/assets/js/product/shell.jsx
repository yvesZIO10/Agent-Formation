import { createContext, useContext, useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation } from 'react-router-dom';
import {
    Building2, ChevronsUpDown, CreditCard, FileVideo, House, LogOut, Mail, Menu, MessagesSquare, MonitorSmartphone, Moon, Sun, UserRound, Users, UsersRound,
} from 'lucide-react';
import { __ } from '../base/translate';
import { LoadError, Loading } from './common';
import { api, boot, canManage, canSeeTeams, cn, roleLabels, useResource } from './lib';
import { Button } from './ui/button';
import { Dialog, SheetContent } from './ui/dialog';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from './ui/dropdown-menu';
import { Alert } from './ui/misc';

const Session = createContext(null);
export const useSession = () => useContext(Session);

export const logout = async () => {
    await api('POST', '/logout').catch(() => {});
    window.location.href = '/login';
};

export function Logo({ className }) {
    return (
        <span className={cn('inline-flex items-center gap-2 font-serif text-lg font-semibold tracking-tight', className)}>
            <img src="/assets/favicon.svg" alt="" className="size-6" />
            {boot.site_name}
        </span>
    );
}

export function ThemeToggle() {
    const [mode, setMode] = useState(document.documentElement.dataset.mode);
    useEffect(() => {
        document.documentElement.dataset.mode = mode;
    }, [mode]);

    const toggle = () => {
        const next = mode === 'dark' ? 'light' : 'dark';
        try {
            localStorage.setItem('mode_preference', next);
        } catch {
            // Remembered for this page only.
        }
        setMode(next);
    };

    return (
        <Button variant="ghost" size="icon" onClick={toggle} aria-label={mode === 'dark' ? __('Light theme') : __('Dark theme')}>
            {mode === 'dark' ? <Sun /> : <Moon />}
        </Button>
    );
}

function navigation(role) {
    return [
        { to: '/app', label: __('Home'), icon: House, end: true },
        canManage(role) && { to: '/app/members', label: __('Members'), icon: Users },
        canManage(role) && { to: '/app/invitations', label: __('Invitations'), icon: Mail },
        canSeeTeams(role) && { to: '/app/chat', label: __('Conversation'), icon: MessagesSquare },
        canSeeTeams(role) && { to: '/app/teams', label: __('Teams'), icon: UsersRound },
        canSeeTeams(role) && { to: '/app/training', label: __('Training requests'), icon: FileVideo },
        canManage(role) && { to: '/app/workstations', label: __('Workstations'), icon: MonitorSmartphone },
        canManage(role) && { to: '/app/company', label: __('Company'), icon: Building2 },
        role === 'owner' && { to: '/app/billing', label: __('Subscription'), icon: CreditCard },
        { to: '/app/account', label: __('My account'), icon: UserRound },
    ].filter(Boolean);
}

function Navigation({ role, onNavigate }) {
    return (
        <nav className="grid gap-0.5" aria-label={__('Main menu')}>
            {navigation(role).map(({ to, label, icon: Icon, end }) => (
                <NavLink
                    key={to}
                    to={to}
                    end={end}
                    onClick={onNavigate}
                    className={({ isActive }) => cn(
                        'flex h-10 items-center gap-3 rounded-md px-3 text-sm transition-colors [&_svg]:size-4',
                        isActive ? 'bg-card font-medium text-primary shadow-xs' : 'text-muted-foreground hover:bg-card/60 hover:text-foreground',
                    )}
                >
                    <Icon aria-hidden />
                    {label}
                </NavLink>
            ))}
        </nav>
    );
}

function CompanySwitcher({ user, reload }) {
    // Each account keeps a private space of its own: only companies show.
    const companies = [...user.workspaces, ...user.owned_workspaces]
        .filter((company, index, all) => !company.is_personal && all.findIndex((c) => c.id === company.id) === index);
    const current = user.workspace;

    if (companies.length < 2) {
        return <p className="truncate px-3 text-sm font-medium" title={current?.name}>{current?.is_personal ? __('No company') : current?.name}</p>;
    }

    const choose = async (id) => {
        await api('POST', '/api/account/workspace', { id });
        await reload();
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger className="flex w-full items-center justify-between gap-2 rounded-md px-3 py-2 text-sm font-medium hover:bg-card/60">
                <span className="truncate">{current?.name}</span>
                <ChevronsUpDown className="size-4 shrink-0 opacity-60" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                <DropdownMenuLabel>{__('Your companies')}</DropdownMenuLabel>
                {companies.map((company) => (
                    <DropdownMenuItem key={company.id} onSelect={() => choose(company.id)}>{company.name}</DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function UserMenu({ user, role }) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger className="flex min-w-0 flex-1 items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-card/60">
                <span className="grid size-8 shrink-0 place-items-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">
                    {`${user.first_name?.[0] ?? ''}${user.last_name?.[0] ?? ''}`.toUpperCase()}
                </span>
                <span className="min-w-0">
                    <span className="block truncate font-medium">{user.name}</span>
                    {role && <span className="block truncate text-xs text-muted-foreground">{roleLabels()[role]}</span>}
                </span>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" side="top">
                <DropdownMenuLabel>{user.email}</DropdownMenuLabel>
                <DropdownMenuItem asChild><Link to="/app/account"><UserRound />{__('My account')}</Link></DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={logout}><LogOut />{__('Sign out')}</DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function SidebarContent({ session, onNavigate }) {
    const { user, role, reload } = session;
    return (
        <div className="flex h-full flex-col gap-5 p-3">
            <Link to="/app" onClick={onNavigate} className="px-3 pt-2"><Logo /></Link>
            <CompanySwitcher user={user} reload={reload} />
            <Navigation role={role} onNavigate={onNavigate} />
            <div className="mt-auto flex items-center gap-1 border-t border-border pt-3">
                <UserMenu user={user} role={role} />
                <ThemeToggle />
            </div>
        </div>
    );
}

export function AppShell() {
    const { data: user, error, loading, reload } = useResource(() => api('GET', '/api/account'));
    const [menu, setMenu] = useState(false);
    const { pathname } = useLocation();

    useEffect(() => {
        document.getElementById('content')?.scrollTo(0, 0);
    }, [pathname]);

    if (!user) {
        return (
            <div className="mx-auto max-w-3xl p-6">
                {loading ? <Loading /> : <LoadError error={error} retry={reload} />}
            </div>
        );
    }

    const session = { user, role: user.workspace_role, workspace: user.workspace, reload };

    return (
        <Session.Provider value={session}>
            <div className="flex h-dvh">
                <aside className="hidden w-60 shrink-0 border-r border-border bg-sidebar lg:block">
                    <SidebarContent session={session} />
                </aside>
                <div className="flex min-w-0 flex-1 flex-col">
                    <div className="flex h-14 shrink-0 items-center gap-2 border-b border-border bg-sidebar px-2 lg:hidden">
                        <Dialog open={menu} onOpenChange={setMenu}>
                            <Button variant="ghost" size="icon" onClick={() => setMenu(true)} aria-label={__('Open the menu')}><Menu /></Button>
                            <SheetContent title={__('Main menu')} className="bg-sidebar">
                                <SidebarContent session={session} onNavigate={() => setMenu(false)} />
                            </SheetContent>
                        </Dialog>
                        <Link to="/app"><Logo className="text-base" /></Link>
                    </div>
                    {/* The conversation takes the whole height: its thread scrolls, its composer stays. */}
                    {pathname.startsWith('/app/chat') ? (
                        <main id="content" className="flex min-h-0 flex-1 flex-col">
                            <Outlet />
                        </main>
                    ) : (
                    <main id="content" className="flex-1 overflow-y-auto">
                        <div className="mx-auto w-full max-w-4xl px-4 py-6 sm:px-6 lg:py-10">
                            {user.is_email_verified === false && pathname !== '/app/account' && (
                                <Alert variant="warning" className="mb-6">
                                    <Mail />
                                    <span>
                                        {__('Your e-mail address is not confirmed yet.')}{' '}
                                        <Link className="underline" to="/app/account">{__('Confirm it')}</Link>
                                    </span>
                                </Alert>
                            )}
                            <Outlet />
                        </div>
                    </main>
                    )}
                </div>
            </div>
        </Session.Provider>
    );
}
