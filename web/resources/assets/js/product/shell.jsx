import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import {
    Building2, ChevronsUpDown, CreditCard, FileVideo, House, LogOut, Mail, Menu, MessageSquarePlus, MonitorSmartphone, Moon, PanelLeft, Sun, UserRound, Users, UsersRound,
} from 'lucide-react';
import { __ } from '../base/translate';
import { LoadError, Loading } from './common';
import { api, boot, canManage, canSeeTeams, cn, humanError, roleLabels, useResource } from './lib';
import { Dialog, SheetContent } from './ui/dialog';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from './ui/dropdown-menu';
import { IconButton } from './ui/icon-button';
import { Alert } from './ui/misc';

const Session = createContext(null);
export const useSession = () => useContext(Session);

/** The threads of the creator, shown in the sidebar and opened by the conversation page. */
const Conversations = createContext({ threads: [], reload: () => {}, create: () => {}, creating: false, loaded: false });
export const useConversations = () => useContext(Conversations);

/** Whether the sidebar is folded away, remembered on this browser. */
const Sidebar = createContext({ collapsed: false, toggle: () => {} });
export const useSidebar = () => useContext(Sidebar);

const remembered = (key, fallback) => {
    try {
        return localStorage.getItem(key) ?? fallback;
    } catch {
        return fallback;
    }
};

const isMac = /Mac|iPhone|iPad/.test(navigator.platform);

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
        <IconButton onClick={toggle} label={mode === 'dark' ? __('Light theme') : __('Dark theme')} tooltip="top">
            {mode === 'dark' ? <Sun /> : <Moon />}
        </IconButton>
    );
}

function navigation(role) {
    return [
        { to: '/app', label: __('Home'), icon: House, end: true },
        canManage(role) && { to: '/app/members', label: __('Members'), icon: Users },
        canManage(role) && { to: '/app/invitations', label: __('Invitations'), icon: Mail },
        canSeeTeams(role) && { to: '/app/teams', label: __('Teams'), icon: UsersRound },
        canSeeTeams(role) && { to: '/app/training', label: __('Training requests'), icon: FileVideo },
        canManage(role) && { to: '/app/workstations', label: __('Workstations'), icon: MonitorSmartphone },
        canManage(role) && { to: '/app/company', label: __('Company'), icon: Building2 },
        role === 'owner' && { to: '/app/billing', label: __('Subscription'), icon: CreditCard },
        { to: '/app/account', label: __('My account'), icon: UserRound },
    ].filter(Boolean);
}

/** An entry of the sidebar: 36 px, fill-1 on hover, fill-2 when it is the page shown. */
const entry = (active) => cn(
    'flex h-9 min-w-0 items-center gap-2 rounded-md px-2 text-sm text-label-1 transition-colors duration-150 [&_svg]:size-[18px] [&_svg]:shrink-0',
    active ? 'bg-fill-2' : 'hover:bg-fill-1',
);

function Navigation({ role, onNavigate }) {
    return (
        <nav className="grid gap-px" aria-label={__('Main menu')}>
            {navigation(role).map(({ to, label, icon: Icon, end }) => (
                <NavLink key={to} to={to} end={end} onClick={onNavigate} className={({ isActive }) => entry(isActive)}>
                    <Icon aria-hidden />
                    <span className="truncate">{label}</span>
                </NavLink>
            ))}
        </nav>
    );
}

function NewConversation({ onNavigate }) {
    const { create, creating } = useConversations();
    return (
        <button
            type="button"
            onClick={() => {
                create();
                onNavigate?.();
            }}
            disabled={creating}
            className="flex h-[42px] w-full items-center gap-2 rounded-lg border border-separator bg-surface px-3 text-sm text-label-1 transition-[box-shadow,background-color] duration-150 hover:shadow-float disabled:opacity-60 [&_svg]:size-[18px]"
        >
            <MessageSquarePlus aria-hidden />
            <span className="truncate whitespace-nowrap">{__('New chat')}</span>
            <span className="ml-auto flex shrink-0 gap-1 text-xs text-label-3" aria-hidden>
                <kbd className="rounded-sm bg-fill-2 px-1.5 font-sans">{isMac ? '⌘' : 'Ctrl'}</kbd>
                <kbd className="rounded-sm bg-fill-2 px-1.5 font-sans">K</kbd>
            </span>
        </button>
    );
}

function Threads({ onNavigate }) {
    const { threads } = useConversations();
    if (threads.length === 0) {
        return null;
    }
    return (
        <section className="grid gap-px" aria-label={__('Conversations')}>
            <p className="flex h-9 items-center px-2 text-sm text-label-3">{__('Conversations')}</p>
            {threads.map((thread) => (
                <NavLink key={thread.id} to={`/app/chat/${thread.id}`} onClick={onNavigate} className={({ isActive }) => cn(entry(isActive), 'rounded-lg')}>
                    <span className="truncate">{thread.title || __('New conversation')}</span>
                </NavLink>
            ))}
        </section>
    );
}

function CompanySwitcher({ user, reload }) {
    // Each account keeps a private space of its own: only companies show.
    const companies = [...user.workspaces, ...user.owned_workspaces]
        .filter((company, index, all) => !company.is_personal && all.findIndex((c) => c.id === company.id) === index);
    const current = user.workspace;

    if (companies.length < 2) {
        return <p className="truncate px-2 text-sm text-label-3" title={current?.name}>{current?.is_personal ? __('No company') : current?.name}</p>;
    }

    const choose = async (id) => {
        await api('POST', '/api/account/workspace', { id });
        await reload();
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger className={cn(entry(false), 'w-full justify-between')}>
                <span className="truncate">{current?.name}</span>
                <ChevronsUpDown className="text-label-3" />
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
            <DropdownMenuTrigger className={cn(entry(false), 'h-11 flex-1 text-left')}>
                <span className="grid size-7 shrink-0 place-items-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">
                    {`${user.first_name?.[0] ?? ''}${user.last_name?.[0] ?? ''}`.toUpperCase()}
                </span>
                <span className="min-w-0">
                    <span className="block truncate">{user.name}</span>
                    {role && <span className="block truncate text-xs text-label-3">{roleLabels()[role]}</span>}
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

function SidebarContent({ session, onNavigate, onCollapse }) {
    const { user, role, reload } = session;
    return (
        <div className="flex h-full flex-col gap-3 px-2 py-3">
            <div className="flex h-9 items-center justify-between pl-2">
                <Link to="/app" onClick={onNavigate}><Logo className="text-base" /></Link>
                {onCollapse && <IconButton label={__('Fold the sidebar')} onClick={onCollapse}><PanelLeft /></IconButton>}
            </div>
            {canSeeTeams(role) && <NewConversation onNavigate={onNavigate} />}
            <div className="-mx-2 grid min-h-0 flex-1 content-start gap-4 overflow-y-auto px-2">
                <Navigation role={role} onNavigate={onNavigate} />
                <Threads onNavigate={onNavigate} />
            </div>
            <div className="grid gap-1">
                <CompanySwitcher user={user} reload={reload} />
                <div className="flex items-center gap-1">
                    <UserMenu user={user} role={role} />
                    <ThemeToggle />
                </div>
            </div>
        </div>
    );
}

/** Shown in the page when the sidebar is folded: what brings it back. */
export function UnfoldSidebar({ className }) {
    const { collapsed, toggle } = useSidebar();
    if (!collapsed) {
        return null;
    }
    return (
        <IconButton label={__('Unfold the sidebar')} onClick={toggle} className={cn('hidden lg:inline-flex', className)}>
            <PanelLeft />
        </IconButton>
    );
}

function useThreads(session) {
    const allowed = Boolean(session) && canSeeTeams(session.role);
    const base = session ? `/api/workspaces/${session.workspace.id}/conversations` : '';
    const { data, reload } = useResource(() => (allowed ? api('GET', base) : null), base);
    const navigate = useNavigate();
    const [creating, setCreating] = useState(false);

    const create = useCallback(async () => {
        if (!allowed || creating) {
            return;
        }
        setCreating(true);
        try {
            const thread = await api('POST', base, {});
            await reload();
            navigate(`/app/chat/${thread.id}`);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setCreating(false);
        }
    }, [allowed, base, creating, navigate, reload]);

    // Ctrl+K, or Cmd+K on a Mac: a new conversation, from anywhere.
    useEffect(() => {
        if (!allowed) {
            return undefined;
        }
        const onKey = (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                create();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [allowed, create]);

    return { threads: data?.data || [], reload, create, creating, loaded: Boolean(data) || !allowed };
}

export function AppShell() {
    const { data: user, error, loading, reload } = useResource(() => api('GET', '/api/account'));
    const [menu, setMenu] = useState(false);
    const [collapsed, setCollapsed] = useState(() => remembered('sidebar_collapsed', '0') === '1');
    const { pathname } = useLocation();
    const session = user ? { user, role: user.workspace_role, workspace: user.workspace, reload } : null;
    const conversations = useThreads(session);

    useEffect(() => {
        document.getElementById('content')?.scrollTo(0, 0);
    }, [pathname]);

    const toggle = () => setCollapsed((now) => {
        try {
            localStorage.setItem('sidebar_collapsed', now ? '0' : '1');
        } catch {
            // Folded for this page only.
        }
        return !now;
    });

    if (!user) {
        return (
            <div className="mx-auto max-w-3xl p-6">
                {loading ? <Loading /> : <LoadError error={error} retry={reload} />}
            </div>
        );
    }

    const chat = pathname.startsWith('/app/chat');

    return (
        <Session.Provider value={session}>
            <Conversations.Provider value={conversations}>
                <Sidebar.Provider value={{ collapsed, toggle }}>
                    <div className="flex h-dvh bg-ground">
                        <aside
                            className={cn(
                                'hidden shrink-0 overflow-hidden transition-[width] duration-300 ease-in-out lg:block',
                                collapsed ? 'w-0' : 'w-60',
                            )}
                            aria-hidden={collapsed}
                        >
                            <div className="h-full w-60">
                                <SidebarContent session={session} onCollapse={toggle} />
                            </div>
                        </aside>
                        <div className={cn('flex min-w-0 flex-1 flex-col lg:py-1.5 lg:pr-1.5', collapsed && 'lg:pl-1.5')}>
                            <div className="flex h-14 shrink-0 items-center gap-2 px-2 lg:hidden">
                                <Dialog open={menu} onOpenChange={setMenu}>
                                    <IconButton label={__('Open the menu')} onClick={() => setMenu(true)}><Menu /></IconButton>
                                    <SheetContent title={__('Main menu')} className="w-72 max-w-[85vw] bg-ground">
                                        <SidebarContent session={session} onNavigate={() => setMenu(false)} />
                                    </SheetContent>
                                </Dialog>
                                <Link to="/app"><Logo className="text-base" /></Link>
                            </div>
                            {/* The sheet of content: white, 12 px corners, a hairline. */}
                            <main
                                id="content"
                                className={cn(
                                    'flex min-h-0 flex-1 flex-col bg-surface lg:rounded-lg lg:border lg:border-hairline',
                                    chat ? 'overflow-hidden' : 'overflow-y-auto',
                                )}
                            >
                                {chat ? <Outlet /> : (
                                    <div className="mx-auto w-full max-w-4xl px-4 py-6 sm:px-6 lg:py-10">
                                        <UnfoldSidebar className="-mt-4 mb-4" />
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
                                )}
                            </main>
                        </div>
                    </div>
                </Sidebar.Provider>
            </Conversations.Provider>
        </Session.Provider>
    );
}
