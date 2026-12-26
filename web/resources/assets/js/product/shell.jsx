import { createContext, Suspense, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { IconAward as Award, IconBell as Bell, IconBookmark as BookMarked, IconBook as BookOpen, IconBook2 as BookOpenText, IconBuilding as Building2, IconChartBar as ChartNoAxesColumn, IconCheck as Check, IconChevronRight as ChevronRight, IconSelector as ChevronsUpDown, IconMenu2 as Equal, IconFolder as Folder, IconFolderPlus as FolderPlus, IconGauge as Gauge, IconSchool as GraduationCap, IconHome as House, IconBooks as LibraryBig, IconBulb as Lightbulb, IconLock as Lock, IconLogout as LogOut, IconMail as Mail, IconProgress as Progress, IconDots as MoreHorizontal, IconPalette as Palette, IconLayoutSidebar as PanelLeft, IconPencil as Pencil, IconPin as Pin, IconPinnedOff as PinOff, IconPlus as Plus, IconRadio as Radio, IconRoute as RouteIcon, IconSearch as Search, IconSettings as Settings, IconShieldCheck as ShieldCheck, IconShoppingBag as ShoppingBag, IconSparkles as Sparkles, IconTrash as Trash2, IconUser as UserRound, IconX as X } from '@tabler/icons-react';
import { __ } from '../base/translate';
import { LoadError, Loading } from './common';
import { CREDITS_EXHAUSTED, CREDITS_UPDATED, CREDITS_UPDATED_STORAGE_KEY, VIEW_KEY, api, canFollow, canManage, canSeeTeams, clearActiveView, cn, fetchAccount, getActiveView, humanError, keysOf, onPhone, readDraft, readPlanRequest, requestHeaders, roleLabels, setActiveView, useResource } from './lib';
import { MemoryDialog, SearchPalette, ShortcutsDialog } from './pages/ChatModals';
import { configurationTabs } from './pages/configuration';
import { toolLabel } from './pages/tool-labels';
import { VoiceProvider } from './pages/VoiceMode.jsx';
import { Dialog, DialogContent } from './ui/dialog';
import { Button } from './ui/button';
import { CreditsExhaustedDialog } from './ui/credits-exhausted';
import { Input } from './ui/input';
import {
    AdaptiveContextMenu, DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger, MenuPanel, MenuRowItem, createContextAnchor,
} from './ui/dropdown-menu';
import { FadeScrollView } from './components/ui/Surfaces';
import { IconButton } from './ui/icon-button';
import { Keys } from './ui/keys';
import { Tooltip } from './ui/tooltip';
import { Alert, badgeLink } from './ui/misc';
import { Logo, ThemeToggle } from './ui/brand';
import { requestLine } from './request-line';
import { describeWork } from './work.js';

export { Logo, ThemeToggle };

const Session = createContext(null);
export const useSession = () => useContext(Session);

/** The threads of the creator, shown in the sidebar and opened by the conversation page. */
const Conversations = createContext({
    threads: [],
    folders: [],
    hasMore: false,
    loadingMore: false,
    loadMore: () => {},
    reload: () => {},
    removeFolder: () => {},
    moveThread: () => {},
    create: () => {},
    creating: false,
    loaded: false,
    openSearch: () => {},
    openMemory: () => {},
    openShortcuts: () => {},
});
export const useConversations = () => useContext(Conversations);

/** Whether the sidebar is folded away, remembered on this browser. */
const Sidebar = createContext({ collapsed: false, toggle: () => {} });
export const useSidebar = () => useContext(Sidebar);

export const remembered = (key, fallback) => {
    try {
        return localStorage.getItem(key) ?? fallback;
    } catch {
        return fallback;
    }
};


export const logout = async () => {
    clearActiveView();
    await api('POST', '/logout').catch(() => {});
    window.location.href = '/login';
};

/**
 * The colour of a company over its whole space (lot 6, palier 7, PR 5): as chosen in the light theme, lightened in
 * the dark one when it is dark, so that it reads; the text on it black or white, whichever contrasts most.
 */
export function accentStyle(hex) {
    const rgb = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
    const luminance = (c) => {
        const [r, g, b] = c.map((v) => (v / 255 <= 0.03928 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4));
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    // Black and white contrast as much at a luminance of 0.179.
    const on = (c) => (luminance(c) > 0.179 ? '#0b0b0b' : '#ffffff');
    const dark = luminance(rgb) < 0.25 ? rgb.map((v) => Math.round(v + (255 - v) * 0.45)) : rgb;
    const css = (c) => `#${c.map((v) => v.toString(16).padStart(2, '0')).join('')}`;
    return `:root{--ds-brand:${css(rgb)};--ds-on-brand:${on(rgb)};--ds-on-brand-text:${on(rgb)};--accent:${css(rgb)};--on-accent:${on(rgb)}}[data-theme="dark"],[data-mode="dark"]{--ds-brand:${css(dark)};--ds-on-brand:${on(dark)};--ds-on-brand-text:${on(dark)};--accent:${css(dark)};--on-accent:${on(dark)}}`;
}

/** At the top of the menu: the logo of the company for its members (lot 6, palier 7, PR 5), or the platform's. */
export function Brand({ workspace }) {
    return workspace && !workspace.is_personal && workspace.logo_url
        ? <img src={workspace.logo_url} alt={workspace.name} className="h-8 w-auto max-w-40 rounded-md bg-white object-contain p-1" />
        : <Logo className="text-base" />;
}

/**
 * The views of the menu (the founder, 03/12): the platform (its back office, the super-admin only), the company
 * (what it creates, follows and runs) and the learner (what one follows). Each shows only its own entries; a person
 * switches between those open to them at the top of the menu. The platform is the administration, under /admin.
 */
export function viewsOf(user, role, leads) {
    return [
        user?.role === 'admin' && { key: 'platform', label: __('Administration'), hint: 'La plateforme : abonnements, entreprises, marché', icon: ShieldCheck, to: '/admin' },
        canSeeTeams(role) && !user?.workspace?.is_personal && { key: 'company', label: 'Espace entreprise', hint: 'Créer, suivre, gérer', icon: Building2, to: '/app' },
        { key: 'learner', label: 'Espace apprenant', hint: 'Apprendre', icon: BookOpen, to: '/app' },
    ].filter(Boolean);
}

/** The menu of a view, in groups. Home and My account are in both. */
function navigation(role, leads, view, isPersonal = false) {
    const home = { entries: [{ to: '/app', label: __('Home'), icon: House, end: true }] };
    if (isPersonal) {
        return [
            home,
            { entries: [
                { to: '/app/certificates', label: __('My certificates'), icon: Award, end: true },
                { to: '/formations/mes-achats', label: __('My purchases'), icon: ShoppingBag },
            ] },
        ];
    }
    const groups = view === 'learner' ? [
        { entries: [
            ...home.entries,
            // The assistant of the learners, for every member (lot 7, PR 2).
            { to: '/app/assistant', label: __('Assistant'), icon: Sparkles, feature: 'learner_assistant' },
        ] },
        { entries: [
            { to: '/app/catalogue', label: __('Catalogue'), icon: BookOpen },
            { to: '/app/my-courses', label: __('My courses'), icon: BookMarked },
            { to: '/app/live-agents', label: __('Live agents'), icon: Radio, feature: 'live_agents' },
            { to: '/app/knowledge', label: __('Knowledge Base'), icon: BookOpenText, match: ['/app/knowledge', '/app/sops'], feature: 'knowledge_base' },
            { to: '/app/certificates', label: __('My certificates'), icon: Award, end: true },
            // What one bought on the market place, outside the company (lot 6, palier 6, PR 3).
            { to: '/formations/mes-achats', label: __('My purchases'), icon: ShoppingBag },
            // A learner who leads a team follows it from here (lot 6, palier 7, PR 4).
            !canSeeTeams(role) && canFollow(role, leads) && {
                to: '/app/tracking',
                label: 'Suivi de mon équipe',
                icon: ChartNoAxesColumn,
                match: ['/app/tracking', '/app/assignments'],
            },
        ] },
    ] : [
        { title: __('Create'), entries: [
            canSeeTeams(role) && { to: '/app/courses', label: __('Courses'), icon: GraduationCap, feature: 'courses' },
            canSeeTeams(role) && { to: '/app/webinars', label: __('Live agents'), icon: Radio, match: ['/app/webinars', '/app/demos'], feature: 'live_agents' },
            canSeeTeams(role) && { to: '/app/paths', label: __('Paths'), icon: RouteIcon, more: true, feature: 'paths' },
            canSeeTeams(role) && { to: '/app/knowledge', label: __('Knowledge Base'), icon: BookOpenText, feature: 'knowledge_base' },
            canSeeTeams(role) && { to: '/app/brand-kit', label: __('Brand Kit'), icon: Palette, more: true, feature: 'brand_kit' },
            canSeeTeams(role) && { to: '/app/library', label: __('Library'), icon: LibraryBig },
            canSeeTeams(role) && { to: '/app/inspiration', label: __('Inspiration'), icon: Lightbulb, more: true },
        ] },
        // Who runs the company, its people and one's account: one page, Configuration (the founder, 03/12).
        { entries: [(() => {
            const tabs = configurationTabs(role, leads);
            return { to: tabs[0].key, label: 'Configuration', icon: Settings, match: tabs.flatMap((t) => t.match), more: true };
        })()] },
    ];
    return groups.map((group) => ({ ...group, entries: group.entries.filter(Boolean) })).filter((group) => group.entries.length > 0);
}

const isOpen = (pathname, { to, end, match = [to] }) => (end ? pathname === to : match.some((m) => pathname === m || pathname.startsWith(`${m}/`)));

/** Every page of the company a role may open, for the search. */
export const pagesOf = (role, leads) => [
    ...navigation(role, leads, 'company').flatMap((group) => group.entries).filter((entry) => entry.label !== 'Configuration'),
    ...configurationTabs(role, leads).map((tab) => ({ to: tab.key, label: tab.label, icon: Settings, words: 'Configuration' })),
];

/** Where a page lives: the company's pages first, so « /app/certificates/company » is not taken for the learner's. */
const ROUTED = {
    company: ['/app/chat', '/app/work', '/app/roles'],
    learner: ['/app/learn'],
};

function routedView(pathname, role, leads, keys) {
    const under = (m) => pathname === m || pathname.startsWith(`${m}/`);
    return ['company', 'learner'].filter((key) => keys.includes(key)).find((key) => [
        ...ROUTED[key],
        ...navigation(role, leads, key).flatMap((g) => g.entries)
            .flatMap((e) => [e.to, ...(e.match ?? [])])
            .filter((path) => path !== '/app' && path !== '/app/account'),
    ].some(under)) ?? null;
}

/** The view shown: once switched to Espace apprenant, stay strictly in learner mode until switched back. */
export function useView(user, role, leads) {
    const { pathname } = useLocation();
    const realRole = user?.workspace_role ?? role;
    const keys = viewsOf(user, realRole, leads).map((v) => v.key);
    const [chosen, setChosen] = useState(() => getActiveView());
    const routed = pathname.startsWith('/admin') ? 'platform' : routedView(pathname, realRole, leads, keys);

    let view;
    if (pathname.startsWith('/admin')) {
        view = 'platform';
    } else if (user?.workspace?.is_personal) {
        view = 'learner';
    } else if (chosen === 'learner') {
        view = 'learner';
    } else if (keys.includes(chosen) && chosen !== 'platform') {
        view = chosen;
    } else {
        view = routed ?? keys.find((k) => k !== 'platform') ?? 'learner';
    }

    useEffect(() => {
        const heard = () => setChosen(getActiveView());
        const onStorage = (e) => {
            if (!e.key || e.key === VIEW_KEY) heard();
        };
        window.addEventListener(VIEW_KEY, heard);
        window.addEventListener('storage', onStorage);
        return () => {
            window.removeEventListener(VIEW_KEY, heard);
            window.removeEventListener('storage', onStorage);
        };
    }, []);

    // Keep the SSR/middleware cookie aligned with the active view without overwriting
    // the user's explicit localStorage preference when temporarily forced by a personal
    // workspace or a learner-only company.
    useEffect(() => {
        if (!user) return;
        if (view === 'learner' || view === 'company') {
            try {
                document.cookie = `demobox_view=${view}; path=/; max-age=31536000; SameSite=Lax`;
            } catch { /* ignore */ }
        }
    }, [user, view]);

    const choose = useCallback((key) => {
        if (key === 'learner' || key === 'company') {
            setActiveView(key);
        }
    }, []);

    return [view, choose];
}

/** At the top of the menu: the view shown, and the others open to this person. Nothing when there is only one. */
export function ViewSwitcher({ user, role, leads, view, choose, onNavigate }) {
    const navigate = useNavigate();
    const views = viewsOf(user, role, leads);
    const current = views.find((v) => v.key === view) ?? views[0];
    if (views.length < 2) {
        return null;
    }
    const Icon = current.icon;
    return (
        <DropdownMenu>
            <DropdownMenuTrigger className={cn(entry(false), 'h-9 w-full justify-between border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]')} data-testid="view-switcher">
                <span className="flex min-w-0 items-center gap-2.5"><Icon aria-hidden /><span className="truncate font-medium">{current.label}</span></span>
                <ChevronsUpDown className="text-[var(--ds-text-muted)]" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="w-(--radix-dropdown-menu-trigger-width) min-w-60">
                <DropdownMenuLabel>Vue</DropdownMenuLabel>
                {views.map(({ key, label, hint, icon: ViewIcon, to }) => (
                    <DropdownMenuItem
                        key={key}
                        data-testid={`view-${key}`}
                        onSelect={() => {
                            choose(key);
                            if (key !== view) navigate(to);
                            onNavigate?.();
                        }}
                        className="h-auto items-start py-1.5"
                    >
                        <ViewIcon className="mt-0.5" />
                        <span className="grid min-w-0 flex-1">
                            <span className="truncate">{label}</span>
                            <span className="truncate text-xs text-[var(--ds-text-muted)]">{hint}</span>
                        </span>
                        {key === view && <Check className="mt-0.5 text-[var(--ds-text-secondary)]" aria-label="Vue actuelle" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** An entry of the sidebar: 32 px (Suite DS rhythm), 5% hover, 7%/10% active. */
export const entry = (active) => cn(
    'flex h-8 min-w-0 items-center gap-2.5 rounded-[var(--ds-radius-base)] px-2.5 text-[14px] text-[var(--ds-text-primary)] transition-colors duration-[var(--ds-dur-hover)] [&_svg]:size-[17px] [&_svg]:shrink-0 [&_svg]:text-[var(--ds-text-secondary)]',
    active ? 'bg-[var(--ds-fill-nav-active)] font-medium [&_svg]:text-[var(--ds-text-primary)]' : 'hover:bg-[var(--ds-fill-ghost-hover)]',
);

function Navigation({ role, leads, view, isPersonal, hasFeature, onNavigate }) {
    const { pathname } = useLocation();
    const groups = navigation(role, leads, view, isPersonal);
    // The pages opened less often wait under « Plus »: the height goes to the conversations.
    const more = groups.flatMap((group) => group.entries).filter((e) => e.more);
    const lockedPage = (feature) => Boolean(!isPersonal && feature && hasFeature && !hasFeature(feature));
    const lock = <Lock className="ml-auto !size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-label={__('Included in a higher plan')} />;
    return (
        <nav className="grid grid-cols-1 gap-3" aria-label={__('Main menu')}>
            {groups.map((group, index) => ({ ...group, index, entries: group.entries.filter((e) => !e.more) })).filter((group) => group.entries.length > 0).map((group) => (
                <div key={group.index} className="grid grid-cols-1 gap-px">
                    {group.entries.map((page) => (
                        <NavLink
                            key={page.to}
                            to={page.to}
                            end={page.end}
                            onClick={onNavigate}
                            data-locked={lockedPage(page.feature) ? 'true' : undefined}
                            className={cn(entry(isOpen(pathname, page)), lockedPage(page.feature) && 'text-[var(--ds-text-muted)]')}
                        >
                            <page.icon aria-hidden />
                            <span className="truncate">{page.label}</span>
                            {lockedPage(page.feature) && lock}
                        </NavLink>
                    ))}
                    {more.length > 0 && (
                        <DropdownMenu>
                            <DropdownMenuTrigger className={cn(entry(more.some((page) => isOpen(pathname, page))), 'w-full text-left')} data-testid="nav-more">
                                <MoreHorizontal aria-hidden />
                                <span className="truncate">Plus</span>
                                <ChevronRight aria-hidden className="ml-auto !size-3.5" />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start" side={onPhone() ? 'bottom' : 'right'} className="min-w-52">
                                {more.map((page) => (
                                    <DropdownMenuItem key={page.to} asChild>
                                        <Link to={page.to} onClick={onNavigate} aria-current={isOpen(pathname, page) ? 'page' : undefined} className="whitespace-nowrap">
                                            <page.icon aria-hidden />{page.label}{lockedPage(page.feature) && lock}
                                        </Link>
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            ))}
        </nav>
    );
}

function NewConversation({ onNavigate }) {
    const { create, creating, openSearch } = useConversations();
    return (
        <div className="grid gap-0.5">
            <button
                type="button"
                onClick={() => {
                    create();
                    onNavigate?.();
                }}
                disabled={creating}
                className="flex h-8 w-full min-w-0 items-center gap-2.5 overflow-hidden rounded-lg px-2.5 text-[13.5px] font-medium text-[var(--ds-text-primary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-60 [&_svg]:size-[17px] [&_svg]:shrink-0 [&_svg]:text-[var(--ds-text-secondary)]"
            >
                <Plus aria-hidden />
                <span className="min-w-0 truncate whitespace-nowrap">{__('New chat')}</span>
                <Keys keys={keysOf('Ctrl', 'Maj', 'O')} className="ml-auto hidden text-[var(--ds-text-muted)] lg:flex" />
            </button>
            <button
                type="button"
                onClick={() => {
                    openSearch();
                    onNavigate?.();
                }}
                className="flex h-8 w-full min-w-0 items-center gap-2.5 overflow-hidden rounded-lg px-2.5 text-[13.5px] text-[var(--ds-text-primary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-[17px] [&_svg]:shrink-0 [&_svg]:text-[var(--ds-text-secondary)]"
                data-testid="open-search"
            >
                <Search aria-hidden />
                <span className="min-w-0 truncate">Rechercher</span>
                <Keys keys={keysOf('Ctrl', 'K')} className="ml-auto hidden text-[var(--ds-text-muted)] lg:flex" />
            </button>
            <WorkLink onNavigate={onNavigate} />
        </div>
    );
}

/** « En cours », with one figure: what waits for the creator, or else, quieter, what is being made. */
function WorkLink({ onNavigate }) {
    const { work } = useConversations();
    const { pathname } = useLocation();
    const yours = work.filter((line) => line.group === 'you').length;
    const making = work.filter((line) => line.group === 'working').length;
    const here = /^\/app\/work(\/|$)/.test(pathname);
    return (
        <Link to="/app/work" onClick={onNavigate} aria-current={here ? 'page' : undefined} className={entry(here)} data-testid="nav-work">
            <Progress aria-hidden />
            <span className="min-w-0 truncate">En cours</span>
            {yours > 0 ? (
                <span className="ml-auto grid min-w-4 place-items-center rounded-full bg-[var(--ds-blue-dot)] px-1 text-[12px] font-semibold leading-4 text-[var(--ds-on-brand)] tabular-nums" aria-label={yours > 1 ? `${yours} attendent votre réponse` : 'Un attend votre réponse'}>{yours}</span>
            ) : making > 0 && <span className="ml-auto text-xs text-[var(--ds-text-muted)] tabular-nums" aria-label={`${making} en fabrication`}>{making}</span>}
        </Link>
    );
}

/** Names a new folder, or renames one. */
function FolderDialog({ open, onOpenChange, folder, onCreated }) {
    const { workspace } = useSession();
    const { reload } = useConversations();
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);
    useEffect(() => setName(folder?.name || ''), [folder, open]);

    const save = async (event) => {
        event.preventDefault();
        if (!name.trim()) {
            return;
        }
        setBusy(true);
        try {
            const base = `/api/workspaces/${workspace.id}/conversation-folders`;
            const saved = await (folder ? api('PATCH', `${base}/${folder.id}`, { name }) : api('POST', base, { name }));
            await reload();
            onOpenChange(false);
            if (!folder && saved?.id) {
                onCreated?.(saved);
            }
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={folder ? __('Rename the folder') : __('New folder')}>
                <form className="grid gap-4" onSubmit={save}>
                    <Input autoFocus aria-label={__('Name of the folder')} value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
                    <Button type="submit" busy={busy} disabled={!name.trim()} className="justify-self-end">{folder ? __('Rename') : __('Create')}</Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** The same lines behind the button and under the right click. */
function RowMenu({ items, trigger, align = 'start', ctxAnchor = null, onCloseCtx = null }) {
    return (
        <>
            <DropdownMenu>
                {trigger}
                <DropdownMenuContent align={align} className="w-max min-w-48" onClick={(e) => e.stopPropagation()}>
                    {items.map(({ icon: Glyph, label, danger, run }) => (
                        <DropdownMenuItem key={label} destructive={danger} onSelect={run}><Glyph />{label}</DropdownMenuItem>
                    ))}
                </DropdownMenuContent>
            </DropdownMenu>
            {onCloseCtx && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={onCloseCtx}>
                    <MenuPanel>
                        {items.map(({ icon, label, danger, run }) => (
                            <MenuRowItem key={label} icon={icon} label={label} danger={danger} onPress={() => { onCloseCtx(); run(); }} />
                        ))}
                    </MenuPanel>
                </AdaptiveContextMenu>
            )}
        </>
    );
}

/** Pin, rename, delete: the menu of a folder. */
function FolderActions({ folder, onRename, ctxAnchor, onCloseCtx }) {
    const { workspace } = useSession();
    const { reload, removeFolder } = useConversations();
    const pin = async () => {
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/conversation-folders/${folder.id}`, { pinned: !folder.pinned });
            await reload();
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    return (
        <RowMenu
            ctxAnchor={ctxAnchor}
            onCloseCtx={onCloseCtx}
            items={[
                { icon: folder.pinned ? PinOff : Pin, label: folder.pinned ? __('Unpin') : __('Pin to the top'), run: pin },
                { icon: Pencil, label: __('Rename'), run: onRename },
                { icon: Trash2, label: __('Delete the folder'), danger: true, run: () => removeFolder(folder) },
            ]}
            trigger={(
                <DropdownMenuTrigger
                    className="ml-auto grid size-7 place-items-center rounded-md text-[var(--ds-text-muted)] opacity-0 transition-opacity group-hover/folder:opacity-100 hover:bg-[var(--ds-fill-ghost-hover)] focus-visible:opacity-100 data-[state=open]:opacity-100 [&_svg]:size-4"
                    aria-label={__('Folder actions')}
                    onClick={(e) => e.stopPropagation()}
                >
                    <MoreHorizontal />
                </DropdownMenuTrigger>
            )}
        />
    );
}

/** The folder a conversation goes to, chosen in a list: the way to move it without dragging. */
function MoveDialog({ open, onOpenChange, thread }) {
    const { folders, moveThread } = useConversations();
    const [creating, setCreating] = useState(false);
    const choose = (folder) => {
        onOpenChange(false);
        moveThread(thread, folder);
    };
    const row = 'flex h-9 w-full min-w-0 items-center gap-2.5 rounded-[var(--ds-radius-base)] px-2.5 text-left text-sm text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-4 [&_svg]:shrink-0 [&_svg]:text-[var(--ds-text-secondary)]';
    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent title="Déplacer vers un dossier" className="max-w-sm">
                    <div className="-mx-2.5 grid grid-cols-1 gap-px" data-testid="move-to-folder">
                        {folders.map((folder) => (
                            <button key={folder.id} type="button" className={row} aria-current={folder.id === thread.folder_id || undefined} onClick={() => choose(folder)}>
                                <Folder aria-hidden /><span className="min-w-0 flex-1 truncate">{folder.name}</span>
                                {folder.id === thread.folder_id && <Check aria-hidden />}
                            </button>
                        ))}
                        {thread.folder_id && <button type="button" className={row} onClick={() => choose(null)}><X aria-hidden />Retirer du dossier</button>}
                        <button type="button" className={row} onClick={() => { onOpenChange(false); setCreating(true); }}><FolderPlus aria-hidden />{__('New folder')}</button>
                    </div>
                </DialogContent>
            </Dialog>
            <FolderDialog open={creating} onOpenChange={setCreating} onCreated={(folder) => moveThread(thread, folder)} />
        </>
    );
}

/** Pin, rename, move, delete: the menu of a thread, in the sidebar (click & right-click) and on its title. */
export function ThreadMenu({ thread, trigger, align = 'start', ctxAnchor = null, onCloseCtx = null }) {
    const { workspace } = useSession();
    const { reload, schedules } = useConversations();
    const planned = schedules.filter((s) => s.conversation_id === thread.id).length;
    const navigate = useNavigate();
    const { pathname } = useLocation();
    const [renaming, setRenaming] = useState(false);
    const [moving, setMoving] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [busyDelete, setBusyDelete] = useState(false);
    const [title, setTitle] = useState('');
    const path = `/api/workspaces/${workspace.id}/conversations/${thread.id}`;

    const patch = async (body) => {
        try {
            await api('PATCH', path, body);
            await reload();
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    const confirmRemove = async () => {
        setBusyDelete(true);
        try {
            await api('DELETE', path);
            await reload();
            setDeleting(false);
            if (pathname.endsWith(thread.id)) {
                navigate('/app/chat');
            }
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusyDelete(false);
        }
    };

    return (
        <>
            <RowMenu
                trigger={trigger}
                align={align}
                ctxAnchor={ctxAnchor}
                onCloseCtx={onCloseCtx}
                items={[
                    { icon: thread.pinned ? PinOff : Pin, label: thread.pinned ? __('Unpin') : __('Pin to the top'), run: () => patch({ pinned: !thread.pinned }) },
                    { icon: Pencil, label: __('Rename'), run: () => { setTitle(thread.title || ''); setRenaming(true); } },
                    { icon: Folder, label: 'Déplacer vers un dossier', run: () => setMoving(true) },
                    { icon: Trash2, label: __('Delete'), danger: true, run: () => setDeleting(true) },
                ]}
            />
            <MoveDialog open={moving} onOpenChange={setMoving} thread={thread} />
            <Dialog open={renaming} onOpenChange={setRenaming}>
                <DialogContent title={__('Rename the conversation')}>
                    <form className="grid gap-4" onSubmit={async (e) => { e.preventDefault(); await patch({ title }); setRenaming(false); }}>
                        <Input autoFocus aria-label={__('Title')} value={title} maxLength={200} onChange={(e) => setTitle(e.target.value)} />
                        <Button type="submit" disabled={!title.trim()} className="justify-self-end">{__('Rename')}</Button>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog open={deleting} onOpenChange={setDeleting}>
                <DialogContent title={__('Delete this conversation?')}>
                    <p className="text-sm text-[var(--ds-text-secondary)]">{__('Its messages and files go with it.')}</p>
                    {planned > 0 && <p className="mt-2 text-sm text-[var(--ds-text-secondary)]">{planned > 1 ? `Ses ${planned} rappels et tâches programmés aussi.` : 'Ce qui y est programmé aussi : cela ne sera plus fait.'}</p>}
                    <div className="mt-4 flex justify-end gap-2">
                        <Button variant="outline" size="sm" onClick={() => setDeleting(false)} disabled={busyDelete}>{__('Cancel')}</Button>
                        <Button variant="destructive" size="sm" busy={busyDelete} onClick={confirmRemove}>{__('Delete')}</Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

export const THREAD_DRAG_MIME = 'application/x-demobox-thread-id';

function ThreadLink({ thread, onNavigate, inset }) {
    const [dragging, setDragging] = useState(false);
    const [ctxAnchor, setCtxAnchor] = useState(null);
    return (
        <div
            draggable
            onDragStart={(e) => {
                e.dataTransfer.setData(THREAD_DRAG_MIME, thread.id);
                e.dataTransfer.setData('text/plain', thread.id);
                e.dataTransfer.effectAllowed = 'move';
                setDragging(true);
            }}
            onDragEnd={() => setDragging(false)}
            onContextMenu={(e) => setCtxAnchor(createContextAnchor(e))}
            data-testid={`sidebar-thread-${thread.id}`}
            className={cn('group/thread relative min-w-0', dragging && 'opacity-45')}
        >
            <NavLink to={`/app/chat/${thread.id}`} onClick={onNavigate} className={({ isActive }) => cn(entry(isActive), 'pr-8', inset && 'pl-8')}>
                {thread.pinned && <Pin aria-hidden className="!size-3.5 text-[var(--ds-text-muted)]" />}
                <span className="truncate">{thread.title || (thread.draft ? `Brouillon · ${thread.draft}` : __('New conversation'))}</span>
            </NavLink>
            <ThreadMenu
                thread={thread}
                ctxAnchor={ctxAnchor}
                onCloseCtx={() => setCtxAnchor(null)}
                trigger={(
                    <DropdownMenuTrigger
                        aria-label={__('Conversation actions')}
                        className="absolute top-1/2 right-1 grid size-7 -translate-y-1/2 place-items-center rounded-[var(--ds-radius-base)] text-[var(--ds-text-muted)] opacity-0 transition-opacity duration-[var(--ds-dur-hover)] group-hover/thread:opacity-100 focus-visible:opacity-100 hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:opacity-100 [&_svg]:size-4"
                    >
                        <MoreHorizontal />
                    </DropdownMenuTrigger>
                )}
            />
        </div>
    );
}

function groupThreadsByDate(list) {
    const now = new Date();
    const startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const startYesterday = startToday - 86400000;
    const startWeek = startToday - 7 * 86400000;

    const groups = { pinned: [], today: [], yesterday: [], week: [], older: [] };
    for (const t of list) {
        if (t.pinned) {
            groups.pinned.push(t);
            continue;
        }
        const ts = new Date(t.updated_at || t.created_at || 0).getTime();
        if (ts >= startToday) groups.today.push(t);
        else if (ts >= startYesterday) groups.yesterday.push(t);
        else if (ts >= startWeek) groups.week.push(t);
        else groups.older.push(t);
    }
    return [
        ['Épinglées', groups.pinned],
        ['Aujourd\'hui', groups.today],
        ['Hier', groups.yesterday],
        ['7 derniers jours', groups.week],
        ['Plus ancien', groups.older],
    ].filter(([, items]) => items.length > 0);
}

/** The folders, open or closed, with their threads; then the threads grouped by date with pagination. */
function Threads({ onNavigate }) {
    const { threads, folders, hasMore, loadingMore, loadMore, moveThread } = useConversations();
    const navigate = useNavigate();
    const [open, setOpen] = useState({});
    const [ctx, setCtx] = useState(null); // The right click on a folder.
    const [dialog, setDialog] = useState(null);
    const [dropFolderId, setDropFolderId] = useState(null);
    const [dropLoose, setDropLoose] = useState(false);
    // On a small screen the folders are one line: the recent conversations keep the room.
    const [unfolded, setUnfolded] = useState(() => remembered('sidebar_folders', window.innerHeight >= 900 ? '1' : '0') === '1');
    const unfold = (next) => {
        setUnfolded(next);
        try {
            localStorage.setItem('sidebar_folders', next ? '1' : '0');
        } catch {
            // For this page only.
        }
    };
    const loose = threads.filter((t) => !t.folder_id);
    const groups = groupThreadsByDate(loose);

    const moveThreadToFolder = async (threadId, folder) => {
        if (await moveThread(threads.find((t) => t.id === threadId), folder) && folder) {
            setOpen((prev) => ({ ...prev, [folder.id]: true }));
        }
    };

    return (
        <>
            <section className="grid grid-cols-1 gap-px" aria-label={__('Folders')}>
                <div className="flex h-8 items-center gap-1" onDragEnter={() => !unfolded && folders.length > 0 && setUnfolded(true)}>
                    {folders.length > 0 ? (
                        <button
                            type="button"
                            aria-expanded={unfolded}
                            onClick={() => unfold(!unfolded)}
                            data-testid="sidebar-folders"
                            className="flex h-full min-w-0 flex-1 items-center gap-1 rounded-[var(--ds-radius-base)] px-2 text-xs font-medium text-[var(--ds-text-muted)] transition-colors hover:text-[var(--ds-text-primary)]"
                        >
                            {__('Folders')}<span className="tabular-nums">{folders.length}</span>
                            <ChevronRight size={14} stroke={1.5} aria-hidden className={cn('transition-transform duration-150', unfolded && 'rotate-90')} />
                        </button>
                    ) : <p className="flex-1 px-2 text-xs font-medium text-[var(--ds-text-muted)]">{__('Folders')}</p>}
                    <IconButton size="sm" label={__('New folder')} onClick={() => setDialog({ folder: null })} data-testid="sidebar-new-folder"><FolderPlus /></IconButton>
                </div>
                {unfolded && folders.map((folder) => {
                    const inside = threads.filter((t) => t.folder_id === folder.id);
                    const shown = open[folder.id];
                    const isDropTarget = dropFolderId === folder.id;
                    return (
                        <div
                            key={folder.id}
                            className="grid grid-cols-1 gap-px"
                            onDragOver={(e) => {
                                if (e.dataTransfer?.types?.includes(THREAD_DRAG_MIME) || e.dataTransfer?.types?.includes('text/plain')) {
                                    e.preventDefault();
                                    e.dataTransfer.dropEffect = 'move';
                                    setDropFolderId(folder.id);
                                }
                            }}
                            onDragLeave={(e) => {
                                if (!e.currentTarget.contains(e.relatedTarget)) {
                                    setDropFolderId((cur) => (cur === folder.id ? null : cur));
                                }
                            }}
                            onDrop={(e) => {
                                e.preventDefault();
                                setDropFolderId(null);
                                const tid = e.dataTransfer?.getData(THREAD_DRAG_MIME) || e.dataTransfer?.getData('text/plain');
                                moveThreadToFolder(tid, folder);
                            }}
                        >
                            <div
                                onContextMenu={(e) => setCtx({ id: folder.id, anchor: createContextAnchor(e) })}
                                className={cn('group/folder relative flex min-w-0 items-center rounded-lg transition-colors', isDropTarget && 'bg-[var(--ds-brand)]/10 ring-1 ring-[var(--ds-brand)]/60')}
                            >
                                <NavLink
                                    to={`/app/chat/folders/${folder.id}`}
                                    onClick={onNavigate}
                                    data-testid={`sidebar-folder-${folder.id}`}
                                    className={({ isActive }) => cn(entry(isActive), 'flex-1 pr-8')}
                                >
                                    <button
                                        type="button"
                                        aria-label={shown ? __('Collapse folder') : __('Expand folder')}
                                        onClick={(e) => {
                                            e.preventDefault();
                                            e.stopPropagation();
                                            setOpen({ ...open, [folder.id]: !shown });
                                        }}
                                        className="-ml-1 grid hit size-5 shrink-0 place-items-center rounded text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <ChevronRight aria-hidden className={cn('!size-3.5 transition-transform duration-150', shown && 'rotate-90')} />
                                    </button>
                                    <Folder aria-hidden />
                                    <span className="truncate">{folder.name}</span>
                                    {folder.pinned && <Pin aria-hidden className="!size-3 shrink-0 text-[var(--ds-text-muted)]" />}
                                    {inside.length > 0 && <span className="text-xs text-[var(--ds-text-muted)]">{inside.length}</span>}
                                </NavLink>
                                <div className="absolute top-1/2 right-1 -translate-y-1/2">
                                    <FolderActions
                                        folder={folder}
                                        onRename={() => setDialog({ folder })}
                                        ctxAnchor={ctx?.id === folder.id ? ctx.anchor : null}
                                        onCloseCtx={() => setCtx(null)}
                                    />
                                </div>
                            </div>
                            {shown && inside.map((thread) => <ThreadLink key={thread.id} thread={thread} onNavigate={onNavigate} inset />)}
                        </div>
                    );
                })}
            </section>
            <div
                className={cn('grid grid-cols-1 gap-3 rounded-lg transition-colors', dropLoose && 'bg-[var(--ds-fill-ghost-hover)]/70 ring-1 ring-[var(--ds-border)]')}
                onDragOver={(e) => {
                    if (e.dataTransfer?.types?.includes(THREAD_DRAG_MIME) || e.dataTransfer?.types?.includes('text/plain')) {
                        e.preventDefault();
                        e.dataTransfer.dropEffect = 'move';
                        setDropLoose(true);
                    }
                }}
                onDragLeave={(e) => {
                    if (!e.currentTarget.contains(e.relatedTarget)) {
                        setDropLoose(false);
                    }
                }}
                onDrop={(e) => {
                    e.preventDefault();
                    setDropLoose(false);
                    const tid = e.dataTransfer?.getData(THREAD_DRAG_MIME) || e.dataTransfer?.getData('text/plain');
                    moveThreadToFolder(tid, null);
                }}
            >
                {groups.map(([label, items]) => (
                    <section key={label} className="grid grid-cols-1 gap-px" aria-label={label}>
                        <p className="flex h-8 items-center px-2 text-xs font-medium text-[var(--ds-text-muted)]">{label}</p>
                        {items.map((thread) => <ThreadLink key={thread.id} thread={thread} onNavigate={onNavigate} />)}
                    </section>
                ))}
            </div>
            {hasMore && (
                <button
                    type="button"
                    onClick={loadMore}
                    disabled={loadingMore}
                    className="mx-2 my-1 hit h-8 rounded-lg border border-[var(--ds-border)] text-xs text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-50"
                >
                    {loadingMore ? 'Chargement…' : 'Charger plus de conversations'}
                </button>
            )}
            <FolderDialog
                open={dialog !== null}
                onOpenChange={(next) => !next && setDialog(null)}
                folder={dialog?.folder}
                onCreated={(created) => {
                    navigate(`/app/chat/folders/${created.id}`);
                    onNavigate?.();
                }}
            />
        </>
    );
}

/** The companies of this account, in its menu, once there are two. Each account keeps a private space: not shown. */
function CompanyItems({ user, reload }) {
    const navigate = useNavigate();
    const companies = [...user.workspaces, ...user.owned_workspaces]
        .filter((company, index, all) => !company.is_personal && all.findIndex((c) => c.id === company.id) === index);
    if (companies.length < 2) {
        return null;
    }
    const choose = async (id) => {
        clearActiveView();
        await api('POST', '/api/account/workspace', { id });
        await reload();
        navigate('/app');
    };
    return (
        <>
            <DropdownMenuSeparator />
            <DropdownMenuLabel>{__('Your companies')}</DropdownMenuLabel>
            {companies.map((company) => (
                <DropdownMenuItem key={company.id} onSelect={() => choose(company.id)}>
                    <Building2 /><span className="min-w-0 flex-1 truncate">{company.name}</span>
                    {company.id === user.workspace?.id && <Check aria-label="Entreprise actuelle" />}
                </DropdownMenuItem>
            ))}
        </>
    );
}

// The shortcut between the administration and the application, as Avatawork: U, since ⇧⌘A is the tab search of Chrome.
const SwitchKeys = () => <Keys keys={keysOf('Ctrl', 'Maj', 'U')} className="ms-auto ps-4 text-[var(--ds-text-muted)]" />;

export function UserMenu({ user, role, reload }) {
    const inAdmin = useLocation().pathname.startsWith('/admin');
    const company = !inAdmin && (user.workspace?.is_personal ? __('No company') : user.workspace?.name);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger className={cn(entry(false), 'h-11 min-w-0 flex-1 text-left')}>
                <span className="grid size-7 shrink-0 place-items-center rounded-full bg-[var(--ds-brand)] text-xs font-semibold text-[var(--ds-on-brand-text)]">
                    {`${user.first_name?.[0] ?? ''}${user.last_name?.[0] ?? ''}`.toUpperCase()}
                </span>
                <span className="min-w-0">
                    <span className="block truncate">{user.name}</span>
                    {(company || role) && <span className="block truncate text-xs text-[var(--ds-text-muted)]">{company || roleLabels()[role]}</span>}
                </span>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" side="top">
                <DropdownMenuLabel>
                    <span className="block">{user.email}</span>
                    {(company || role) && <span className="block font-normal">{[company, role && roleLabels()[role]].filter(Boolean).join(' · ')}</span>}
                </DropdownMenuLabel>
                <DropdownMenuItem asChild><Link to="/app/account" className="whitespace-nowrap"><UserRound />{__('My account')}</Link></DropdownMenuItem>
                {!inAdmin && canManage(role) && <DropdownMenuItem asChild><Link to="/app/members" className="whitespace-nowrap"><Settings />Configuration</Link></DropdownMenuItem>}
                <DropdownMenuItem asChild><Link to="/app/account?tab=usage" className="whitespace-nowrap"><Gauge />{__('Usage')}</Link></DropdownMenuItem>
                {user.role === 'admin' && (
                    <DropdownMenuItem asChild>
                        {inAdmin
                            ? <Link to="/app"><House />{__('Switch to the application')}<SwitchKeys /></Link>
                            : <Link to="/admin"><ShieldCheck />{__('Platform administration')}<SwitchKeys /></Link>}
                    </DropdownMenuItem>
                )}
                {!inAdmin && <CompanyItems user={user} reload={reload} />}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={logout}><LogOut />{__('Sign out')}</DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** What a line of the bell says, in the language of whoever reads it. */
function noticeOf(n) {
    const prefixed = (key, rawTitle) => {
        const cleanTitle = String(rawTitle || '').trim();
        const prefix = __(key, { title: '' }).replace(/[:：\s]+$/, '').trim();
        if (prefix && cleanTitle.toLowerCase().startsWith(prefix.toLowerCase())) {
            return cleanTitle;
        }
        return __(key, { title: cleanTitle });
    };
    const day = (d) => {
        if (!d) return '';
        const parsed = new Date(`${d}T12:00:00`);
        return Number.isNaN(parsed.getTime()) ? String(d) : parsed.toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' });
    };
    if (n.kind === 'quiz_grant') {
        return [prefixed('One attempt more: :title', n.title), __('The quiz is open to you again.')];
    }
    if (n.kind === 'due_soon') {
        return [prefixed('Due soon: :title', n.title), n.body ? __('By :date', { date: day(n.body) }) : null];
    }
    if (n.kind === 'overdue') {
        return [prefixed('Late: :title', n.title), n.body ? __('It was due on :date', { date: day(n.body) }) : null];
    }
    if (n.kind === 'review_reply') {
        return [prefixed('Answer to your review: :title', n.title), n.body ? __('By :name', { name: n.body }) : null];
    }
    if (n.kind === 'listing_live') {
        return [prefixed('On sale: :title', n.title), __('The platform put it in the shop window.')];
    }
    if (n.kind === 'listing_rejected' || n.kind === 'listing_withdrawn') {
        return [n.kind === 'listing_rejected' ? prefixed('Sale refused: :title', n.title) : prefixed('Withdrawn from the sale: :title', n.title), n.body];
    }
    if (n.kind === 'report') {
        return [prefixed('A message is reported: :title', n.title), __('It waits in To moderate.')];
    }
    if (n.kind === 'question') {
        return [prefixed('New question: :title', n.title), n.body ? __('In « :course »', { course: n.body }) : null];
    }
    if (n.kind === 'question_answer') {
        return [prefixed('Answer to your question: :title', n.title), n.body ? __('By :name', { name: n.body }) : null];
    }
    if (n.kind === 'question_solved') {
        return [prefixed('Your question has its answer: :title', n.title), n.body ? __('Kept by :name', { name: n.body }) : null];
    }
    if (n.kind === 'answer_accepted') {
        return [prefixed('Your answer was kept: :title', n.title), n.body ? __('In « :course »', { course: n.body }) : null];
    }
    if (n.kind === 'announcement') {
        return [prefixed('Announcement: :title', n.title), n.body ? __('In « :course »', { course: n.body }) : null];
    }
    if (n.kind === 'certificate') {
        return [prefixed('Certificate obtained: :title', n.title), __('It is in My certificates.')];
    }
    if (n.kind === 'assignment') {
        return [prefixed('To follow: :title', n.title), n.body ? __('By :date', { date: day(n.body) }) : null];
    }
    if (n.kind === 'credits_low') {
        return [__('Low credits: :count left', { count: n.title }), n.body ? __('Next renewal: :date.', { date: day(n.body) }) : __('Recharge from Subscription.')];
    }
    if (n.kind === 'credits_exhausted') {
        return [__('Company credits exhausted'), n.body ? __('Next renewal: :date.', { date: day(n.body) }) : __('Recharge to resume AI and voice actions.')];
    }
    if (n.kind === 'credits_request') {
        return [__('Recharge requested by :name', { name: n.title }), __('Open Subscription to add credits.')];
    }
    if (n.kind === 'credits_cap_request') {
        return [__('Cap raise requested by :name', { name: n.title }), __('Open Subscription to adjust member caps.')];
    }
    return [n.title, n.body];
}

/** The bell (lot 6, palier 4): the latest lines, the unread counted; opened, they are read. */
function Notifications({ workspace, onNavigate }) {
    const navigate = useNavigate();
    const path = `/api/workspaces/${workspace.id}/notifications`;
    const { data, reload } = useResource(() => api('GET', path), workspace.id);
    // ponytail: asked again every minute while the page is open; a push channel if the bell must ring at once.
    useEffect(() => {
        const timer = setInterval(() => reload(), 60_000);
        return () => clearInterval(timer);
    }, [reload]);
    const lines = data?.data ?? [];
    const unread = data?.unread ?? 0;
    const wide = window.matchMedia('(min-width: 640px)').matches;
    const open = async (opened) => {
        if (!opened || unread === 0) {
            return;
        }
        try {
            await api('POST', `${path}/read`, {});
            reload();
        } catch {
            // Still unread: the bell says so at the next look.
        }
    };

    const clearAll = async () => {
        try {
            await api('DELETE', path);
            reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };
    const removeOne = async (event, id) => {
        event.preventDefault();
        event.stopPropagation();
        try {
            await api('DELETE', `${path}/${id}`);
            reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    return (
        <DropdownMenu onOpenChange={open}>
            <DropdownMenuTrigger
                aria-label={unread ? __('Notifications, :n unread', { n: unread }) : __('Notifications')}
                className="relative inline-flex size-9 shrink-0 items-center justify-center rounded-md text-[var(--ds-text-secondary)] transition-colors duration-300 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] [&_svg]:size-[18px]"
                data-testid="bell"
            >
                <Bell aria-hidden />
                {unread > 0 && (
                    <span className="absolute right-0.5 top-0.5 grid min-w-4 place-items-center rounded-full bg-[var(--ds-blue-dot)] px-1 text-[12px] font-semibold leading-4 text-[var(--ds-on-brand)] tabular-nums">{unread > 9 ? '9+' : unread}</span>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                // Beside its icon, on the page; on a phone there is no room beside it: above.
                side={wide ? 'right' : 'top'}
                sideOffset={12}
                className="max-h-[min(70vh,34rem)] w-72 max-w-[calc(100vw-1rem)]"
            >
                <div className="flex items-center justify-between gap-2 pr-1">
                    <DropdownMenuLabel>{__('Notifications')}</DropdownMenuLabel>
                    {lines.length > 0 && (
                        <button
                            type="button"
                            onClick={clearAll}
                            data-testid="notifications-clear-all"
                            className="rounded-md px-2 py-1 text-xs font-medium text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                        >
                            {__('Clear all')}
                        </button>
                    )}
                </div>
                {lines.length === 0 && <p className="px-2 py-3 text-sm text-[var(--ds-text-muted)]">{__('Nothing new.')}</p>}
                {lines.slice(0, 20).map((n) => {
                    const [title, detail] = noticeOf(n);
                    return (
                        <DropdownMenuItem key={n.id} onSelect={() => { onNavigate?.(); navigate(n.href); }} className="group flex h-auto items-start justify-between gap-2 py-2">
                            <span className="grid min-w-0 flex-1 gap-0.5">
                                <span className={cn('line-clamp-2 text-sm', !n.read && 'font-medium')}>{title}</span>
                                {detail && <span className="line-clamp-3 text-xs text-[var(--ds-text-muted)]">{detail}</span>}
                            </span>
                            <button
                                type="button"
                                aria-label={__('Delete')}
                                data-testid={`notification-delete-${n.id}`}
                                onClick={(e) => removeOne(e, n.id)}
                                className="mt-0.5 grid hit size-5 shrink-0 place-items-center rounded-md text-[var(--ds-text-muted)] opacity-0 transition-opacity hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)] group-hover:opacity-100 focus-visible:opacity-100"
                            >
                                <X className="size-3.5" />
                            </button>
                        </DropdownMenuItem>
                    );
                })}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function SidebarContent({ session, onNavigate, onCollapse }) {
    const { user, role, realRole, leads, reload } = session;
    const [view, choose] = useView(user, realRole ?? role, leads);
    const company = view === 'company';
    return (
        <div className="flex h-full flex-col gap-3 px-2 py-3">
            <div className="flex h-9 items-center justify-between pl-2">
                <Link to="/app" onClick={onNavigate}><Brand workspace={session.workspace} /></Link>
                {onCollapse && <IconButton label={__('Fold the sidebar')} tooltip="right" shortcut={keysOf('Ctrl', 'B')} onClick={onCollapse}><PanelLeft /></IconButton>}
            </div>
            <ViewSwitcher user={user} role={realRole ?? role} leads={leads} view={view} choose={choose} onNavigate={onNavigate} />
            {company && canSeeTeams(role) && <NewConversation onNavigate={onNavigate} />}
            <FadeScrollView surfaceColor="var(--ds-surface-sidebar)" fadeTop fadeBottom containerClassName="-mx-2 min-h-0 flex-1" className="grid grid-cols-1 content-start gap-3 px-2 py-2">
                <Navigation role={role} leads={leads} view={view} isPersonal={Boolean(session.workspace?.is_personal)} hasFeature={session.hasFeature} onNavigate={onNavigate} />
                {/* The conversations and their folders, for whoever may hold one: not a learner. */}
                {company && canSeeTeams(role) && <Threads onNavigate={onNavigate} />}
            </FadeScrollView>
            {/* The bottom of the sidebar keeps to its width: the name is cut short, the buttons stay in sight. */}
            <div className="grid grid-cols-[minmax(0,1fr)] gap-1">
                <div className="flex min-w-0 items-center gap-1">
                    <UserMenu user={user} role={role} reload={reload} />
                    {session.workspace && !session.workspace.is_personal && <Notifications workspace={session.workspace} onNavigate={onNavigate} />}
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
        <IconButton label={__('Unfold the sidebar')} tooltip="right" shortcut={keysOf('Ctrl', 'B')} onClick={toggle} className={cn('hidden lg:inline-flex', className)}>
            <PanelLeft />
        </IconButton>
    );
}

/**
 * A thread is named by its first message: without a name nothing was said in it. What waits in it on this device
 * (a draft, a request without a plan, the lesson it is for) still gives it a place in the list.
 */
const waitsIn = (t) => {
    let lesson = null;
    try {
        lesson = sessionStorage.getItem(`chat-target-lesson:${t.id}`);
    } catch { /* Storage unavailable. */ }
    return (readPlanRequest(t.id)?.text || readDraft(t.id) || (lesson ? 'Vidéo pour une leçon' : '')).trim();
};
const isBlank = (t) => !t.title && !t.folder_id && !t.pinned;

function useThreads(session) {
    // A draft left behind takes its place in the list when the page changes.
    const { pathname } = useLocation();
    const allowed = Boolean(session) && canSeeTeams(session.role) && !session.workspace?.is_personal;
    const base = session ? `/api/workspaces/${session.workspace.id}/conversations` : '';
    const threadKey = `${base}:${allowed ? '1' : '0'}`;
    const { data, reload: reloadThreads } = useResource(() => (allowed ? api('GET', `${base}?limit=60`) : null), threadKey);
    const folders = useResource(() => (allowed ? api('GET', `/api/workspaces/${session.workspace.id}/conversation-folders`) : null), threadKey);
    // « En cours »: read again as long as the page is looked at, for its figure in the sidebar, and for what comes to the thread open here.
    const open = pathname.match(/^\/app\/chat\/([0-9a-f-]{36})/)?.[1];
    const doing = useResource(() => (allowed ? api('GET', `/api/workspaces/${session.workspace.id}/work${open ? `?thread=${open}` : ''}`).then((read) => ({ ...read, open })) : null), threadKey);
    const reloadWork = doing.reload;
    useEffect(() => {
        if (!allowed) {
            return undefined;
        }
        const read = () => document.visibilityState === 'visible' && reloadWork();
        const timer = setInterval(read, 20000);
        document.addEventListener('visibilitychange', read);
        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', read);
        };
    }, [allowed, reloadWork]);
    const work = useMemo(() => (doing.data?.data || []).map((line) => describeWork(line, { question: line.question ? toolLabel(line.question, '') : '', said: requestLine })).filter(Boolean), [doing.data]);
    const [gone, setGone] = useState([]); // The folders deleted, as long as one may still change one's mind.
    const [extra, setExtra] = useState([]);
    const [nextOffset, setNextOffset] = useState(null);
    const [loadingMore, setLoadingMore] = useState(false);
    const [searchOpen, setSearchOpen] = useState(false);
    const [memoryOpen, setMemoryOpen] = useState(false);
    const [shortcutsOpen, setShortcutsOpen] = useState(false);

    useEffect(() => {
        setExtra([]);
        setNextOffset(data?.has_more ? (data.next_offset ?? 60) : null);
    }, [data]);

    const reload = useCallback(() => Promise.all([reloadThreads(), folders.reload()]), [reloadThreads, folders.reload]);
    const navigate = useNavigate();
    const [creating, setCreating] = useState(false);

    const loadMore = useCallback(async () => {
        if (!allowed || loadingMore || nextOffset === null) {
            return;
        }
        setLoadingMore(true);
        try {
            const page = await api('GET', `${base}?limit=60&offset=${nextOffset}`);
            setExtra((prev) => [...prev, ...(page.data || [])]);
            setNextOffset(page.has_more ? (page.next_offset ?? nextOffset + 60) : null);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setLoadingMore(false);
        }
    }, [allowed, base, loadingMore, nextOffset]);

    const all = [...(data?.data || []), ...extra].filter((t, idx, list) => list.findIndex((x) => x.id === t.id) === idx);
    const threads = all.map((t) => (gone.includes(t.folder_id) ? { ...t, folder_id: null } : t)).map((t) => (isBlank(t) ? { ...t, draft: waitsIn(t) } : t)).filter((t) => !isBlank(t) || t.draft);
    // « New chat » opens the page still empty rather than one more.
    const blankId = all.find((t) => isBlank(t) && !waitsIn(t))?.id;

    /** A new thread; `draft` is written in its composer, and `extraState` passes creationMode / targetLesson. */
    const create = useCallback(async (draft = '', extraState = null, { replace = false } = {}) => {
        if (!allowed || creating) {
            return;
        }
        if (blankId && !(typeof draft === 'string' && draft) && !(extraState && typeof extraState === 'object' && !extraState.nativeEvent)) {
            navigate(`/app/chat/${blankId}`, { replace });
            return blankId;
        }
        setCreating(true);
        try {
            const thread = await api('POST', base, {});
            await reload();
            navigate(`/app/chat/${thread.id}`, {
                replace,
                state: {
                    draft: typeof draft === 'string' ? draft : '',
                    ...(extraState && typeof extraState === 'object' ? extraState : {}),
                },
            });
            return thread.id;
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setCreating(false);
        }
    }, [allowed, base, blankId, creating, navigate, reload]);

    /** Out of sight at once, deleted for good once the notification is gone or the page is left. */
    const removeFolder = (folder) => {
        const path = `/api/workspaces/${session.workspace.id}/conversation-folders/${folder.id}`;
        let settled = false;
        const settle = () => {
            const first = !settled;
            settled = true;
            window.removeEventListener('pagehide', leave);
            return first;
        };
        const leave = () => settle() && fetch(path, { method: 'DELETE', headers: requestHeaders({ Accept: 'application/json' }), credentials: 'same-origin', keepalive: true });
        const back = () => setGone((list) => list.filter((one) => one !== folder.id));
        const remove = async () => {
            if (!settle()) {
                return;
            }
            try {
                await api('DELETE', path);
            } catch (e) {
                toast.error(humanError(e));
            }
            await reload();
            back();
        };
        setGone((list) => [...list, folder.id]);
        if (pathname.endsWith(`/chat/folders/${folder.id}`)) {
            navigate('/app/chat');
        }
        window.addEventListener('pagehide', leave);
        toast(`Dossier « ${folder.name} » supprimé. Ses conversations sont gardées.`, {
            duration: 8000,
            action: { label: __('Cancel'), onClick: () => settle() && back() },
            onAutoClose: remove,
            onDismiss: remove,
        });
    };

    /** Into a folder, or out of any without one. */
    const moveThread = async (thread, folder) => {
        if (!thread || (thread.folder_id ?? null) === (folder?.id ?? null)) {
            return false;
        }
        try {
            await api('PATCH', `${base}/${thread.id}`, { folder_id: folder?.id ?? null });
            await reload();
            toast.success(folder ? __('Conversation moved to ":name".', { name: folder.name }) : __('Conversation removed from folder.'));
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        }
    };

    // ⌘K / Ctrl+K opens global search palette; ⇧⌘O / Ctrl+Shift+O creates a new chat; ⌘/ / Ctrl+/ opens shortcuts modal.
    useEffect(() => {
        const onKey = (event) => {
            const mod = event.ctrlKey || event.metaKey;
            if (!mod) return;
            if ((event.key === '/' || event.code === 'Slash') && !event.altKey) {
                event.preventDefault();
                setShortcutsOpen((v) => !v);
                return;
            }
            if (!allowed) return;
            if (!event.shiftKey && event.key.toLowerCase() === 'k' && !event.target.closest?.('[contenteditable]')) {
                event.preventDefault();
                setSearchOpen((v) => !v);
            } else if (event.shiftKey && event.key.toLowerCase() === 'o') {
                event.preventDefault();
                create();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [allowed, create]);


    return {
        threads,
        work,
        /** What is asked of the agent for later, and the last event of the thread open on the page. */
        schedules: doing.data?.schedules || [],
        heardOf: doing.data?.open,
        lastEvent: doing.data?.last_event ?? 0,
        /** Who holds the emergency stop, 'company' or 'platform': no agent works, and nothing can be asked of one. */
        agentStopped: doing.data?.agent_stopped ?? null,
        workLoaded: Boolean(doing.data),
        workError: doing.error,
        reloadWork,
        folders: (folders.data?.data || []).filter((folder) => !gone.includes(folder.id)),
        removeFolder,
        moveThread,
        hasMore: nextOffset !== null,
        loadingMore,
        loadMore,
        reload,
        create,
        creating,
        loaded: Boolean(data) || !allowed,
        searchOpen,
        setSearchOpen,
        openSearch: () => setSearchOpen(true),
        memoryOpen,
        setMemoryOpen,
        // `note`: the one to open, with what was just written in it. A click gives its event: the whole memory.
        openMemory: (note) => setMemoryOpen(note?.path ? note : true),
        shortcutsOpen,
        setShortcutsOpen,
        openShortcuts: () => setShortcutsOpen(true),
    };
}

/** The first thing Tab meets: straight to the message field, or to the page when it has none. */
function SkipLink() {
    const [toMessage, setToMessage] = useState(false);
    return (
        <a
            href="#content"
            data-testid="skip-link"
            onFocus={() => setToMessage(Boolean(document.querySelector('textarea[data-composer]')))}
            onClick={(event) => {
                event.preventDefault();
                (document.querySelector('textarea[data-composer]') || document.getElementById('content'))?.focus();
            }}
            className="fixed top-3 left-3 z-50 -translate-y-20 rounded-full bg-[var(--ds-fill-primary)] px-4 py-2 text-sm font-medium text-[var(--ds-text-on-primary)] focus:translate-y-0 focus:outline-none"
        >
            {toMessage ? 'Aller au message' : 'Aller au contenu'}
        </a>
    );
}

const SIDEBAR_DEFAULT_WIDTH = 248;
const SIDEBAR_MIN_WIDTH = 232;
const SIDEBAR_MAX_HARD = 320;
const maxSidebarWidth = () => {
    const vw = typeof window !== 'undefined' ? window.innerWidth : 1440;
    // Never let the sidebar take more than 28% of the viewport or leave less than 720px for content.
    return Math.max(SIDEBAR_MIN_WIDTH, Math.min(SIDEBAR_MAX_HARD, Math.floor(vw * 0.28), vw - 720));
};
const clampSidebarWidth = (value) => {
    const parsed = Number(value);
    if (!Number.isFinite(parsed)) {
        return SIDEBAR_DEFAULT_WIDTH;
    }
    return Math.min(maxSidebarWidth(), Math.max(SIDEBAR_MIN_WIDTH, Math.round(parsed)));
};

/**
 * The frame of every signed-in screen: the sidebar, folded with Ctrl+B and in a
 * sheet on a phone, and the white sheet of content. `sidebar` draws the
 * sidebar's content, given { onNavigate, onCollapse }.
 */
export function Frame({ sidebar, home, other, bare, ownHeader = false, wide, autoCollapse = false, brand, children }) {
    const navigate = useNavigate();
    const [menu, setMenu] = useState(false);
    const [collapsed, setCollapsed] = useState(() => Boolean(autoCollapse) || remembered('sidebar_collapsed', '0') === '1');
    const [sidebarWidth, setSidebarWidth] = useState(() => clampSidebarWidth(remembered('sidebar_width', String(SIDEBAR_DEFAULT_WIDTH))));
    const [resizing, setResizing] = useState(false);
    const dragRef = useRef(null);
    const { pathname } = useLocation();
    const prevAutoCollapseRef = useRef(Boolean(autoCollapse));
    const prevPathRef = useRef(pathname);

    useEffect(() => {
        document.getElementById('content')?.scrollTo(0, 0);
    }, [pathname]);

    // Lock document root scroll while the fixed h-dvh app shell is mounted so only
    // `main#content` scrolls internally and the outer window never exposes blank ground below.
    useEffect(() => {
        document.documentElement.classList.add('app-shell-locked');
        window.scrollTo(0, 0);
        return () => {
            document.documentElement.classList.remove('app-shell-locked');
        };
    }, []);

    // Auto-collapse sidebar when opening a document/presentation for maximum workspace,
    // and restore the user's preferred sidebar state upon leaving.
    useEffect(() => {
        const wasAuto = prevAutoCollapseRef.current;
        const isAuto = Boolean(autoCollapse);
        const pathChanged = prevPathRef.current !== pathname;
        prevAutoCollapseRef.current = isAuto;
        prevPathRef.current = pathname;

        if (isAuto && (!wasAuto || pathChanged)) {
            setCollapsed(true);
        } else if (!isAuto && wasAuto) {
            setCollapsed(remembered('sidebar_collapsed', '0') === '1');
        }
    }, [autoCollapse, pathname]);

    // Re-clamp sidebar width whenever the browser window narrows so views never break, and clear mobile drawer on desktop widths.
    useEffect(() => {
        const onWindowResize = () => {
            setSidebarWidth((cur) => clampSidebarWidth(cur));
            if (window.innerWidth >= 1024) {
                setMenu(false);
            }
        };
        window.addEventListener('resize', onWindowResize);
        return () => window.removeEventListener('resize', onWindowResize);
    }, []);

    const persistWidth = useCallback((nextWidth) => {
        const clamped = clampSidebarWidth(nextWidth);
        setSidebarWidth(clamped);
        try {
            localStorage.setItem('sidebar_width', String(clamped));
        } catch {
            // Remembered for this page only.
        }
    }, []);

    useEffect(() => {
        if (!resizing) {
            return undefined;
        }
        const prevCursor = document.body.style.cursor;
        const prevUserSelect = document.body.style.userSelect;
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';

        const onPointerMove = (event) => {
            if (!dragRef.current) {
                return;
            }
            const next = clampSidebarWidth(dragRef.current.startWidth + (event.clientX - dragRef.current.startX));
            dragRef.current.currentWidth = next;
            setSidebarWidth(next);
        };
        const stopResize = () => {
            const finalWidth = dragRef.current?.currentWidth;
            dragRef.current = null;
            setResizing(false);
            if (typeof finalWidth === 'number') {
                persistWidth(finalWidth);
            }
        };

        window.addEventListener('pointermove', onPointerMove);
        window.addEventListener('pointerup', stopResize);
        window.addEventListener('pointercancel', stopResize);
        return () => {
            document.body.style.cursor = prevCursor;
            document.body.style.userSelect = prevUserSelect;
            window.removeEventListener('pointermove', onPointerMove);
            window.removeEventListener('pointerup', stopResize);
            window.removeEventListener('pointercancel', stopResize);
        };
    }, [resizing, persistWidth]);

    const startResize = (event) => {
        if (event.button !== 0 && event.pointerType === 'mouse') {
            return;
        }
        event.preventDefault();
        dragRef.current = { startX: event.clientX, startWidth: sidebarWidth, currentWidth: sidebarWidth };
        setResizing(true);
    };

    const onResizeKeyDown = (event) => {
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            persistWidth(sidebarWidth - 16);
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            persistWidth(sidebarWidth + 16);
        } else if (event.key === 'Home') {
            event.preventDefault();
            persistWidth(SIDEBAR_MIN_WIDTH);
        } else if (event.key === 'End') {
            event.preventDefault();
            persistWidth(maxSidebarWidth());
        } else if (event.key === 'Enter' || event.key === '0') {
            event.preventDefault();
            persistWidth(SIDEBAR_DEFAULT_WIDTH);
        }
    };

    const toggle = () => setCollapsed((now) => {
        if (!autoCollapse) {
            try {
                localStorage.setItem('sidebar_collapsed', now ? '0' : '1');
            } catch {
                // Folded for this page only.
            }
        }
        return !now;
    });

    // Ctrl+B, or Cmd+B on a Mac: fold or unfold the sidebar. In a rich text it stays the bold.
    useEffect(() => {
        const onKey = (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'b' && !event.target.closest?.('[contenteditable]')) {
                event.preventDefault();
                toggle();
            }
            // Ctrl+Shift+U: from the administration to the application and back, for a super-admin only.
            if (other && (event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === 'u') {
                event.preventDefault();
                navigate(other);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    // Close mobile drawer on Escape or route change.
    useEffect(() => {
        setMenu(false);
    }, [pathname]);

    useEffect(() => {
        if (!menu) return undefined;
        const onEsc = (e) => {
            if (e.key === 'Escape') setMenu(false);
        };
        window.addEventListener('keydown', onEsc);
        return () => window.removeEventListener('keydown', onEsc);
    }, [menu]);

    return (
        <Sidebar.Provider value={{ collapsed, toggle }}>
            <div className="relative flex h-dvh overflow-hidden bg-[var(--ds-surface-sidebar)]">
                <SkipLink />
                {/* Mobile drawer positioned BEHIND the sliding main stage (DESIGN.md Section 4.4) */}
                <div
                    className={cn(
                        'fixed inset-y-0 left-0 z-10 w-[280px] max-w-[82vw] bg-[var(--ds-surface-sidebar)] transition-opacity duration-[var(--ds-dur-drawer)] lg:hidden',
                        menu ? 'pointer-events-auto opacity-100' : 'pointer-events-none opacity-0',
                    )}
                    aria-hidden={!menu}
                    inert={menu ? undefined : ''}
                >
                    {sidebar({ onNavigate: () => setMenu(false) })}
                </div>

                {/* Desktop sidebar */}
                <aside
                    style={{ width: collapsed ? '0px' : `${sidebarWidth}px` }}
                    className={cn(
                        'hidden shrink-0 overflow-hidden bg-[var(--ds-surface-sidebar)] lg:block',
                        !collapsed && 'lg:border-r lg:border-[var(--ds-border-divider)]',
                        !resizing && 'transition-[width] duration-[var(--ds-dur-drawer)] [transition-timing-function:var(--ds-ease-drawer)]',
                    )}
                    aria-hidden={collapsed}
                    inert={collapsed ? '' : undefined}
                >
                    <div className="h-full" style={{ width: `${sidebarWidth}px` }}>{sidebar({ onCollapse: toggle })}</div>
                </aside>
                {!collapsed && (
                    <div
                        role="separator"
                        aria-orientation="vertical"
                        aria-label={__('Resize the sidebar')}
                        aria-valuemin={SIDEBAR_MIN_WIDTH}
                        aria-valuemax={maxSidebarWidth()}
                        aria-valuenow={sidebarWidth}
                        tabIndex={0}
                        data-testid="sidebar-resizer"
                        onPointerDown={startResize}
                        onDoubleClick={() => persistWidth(SIDEBAR_DEFAULT_WIDTH)}
                        onKeyDown={onResizeKeyDown}
                        className="group relative z-30 -mx-1.5 hidden w-3 shrink-0 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none lg:flex"
                    >
                        <span
                            className={cn(
                                'h-full w-[3px] rounded-full transition-colors duration-150',
                                resizing
                                    ? 'bg-[var(--ds-brand)]'
                                    : 'bg-transparent group-hover:bg-[var(--ds-border-strong)] group-focus-visible:bg-[var(--ds-brand)]',
                            )}
                        />
                    </div>
                )}
                {/* Main stage: edge-to-edge on desktop (matches Suite DS), slides & scales on mobile when drawer is open */}
                <div
                    data-mobile-stage="true"
                    className={cn(
                        'relative z-20 flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden bg-[var(--ds-surface-1)]',
                        'transition-[transform,border-radius,box-shadow] duration-[var(--ds-dur-drawer)] [transition-timing-function:var(--ds-ease-drawer)] lg:transform-none lg:rounded-none lg:shadow-none',
                        menu && 'translate-x-[min(280px,80vw)] scale-[0.93] rounded-[var(--ds-radius-mobile-stage)] shadow-[var(--ds-shadow-popover)]',
                    )}
                >
                    {menu && (
                        <button
                            type="button"
                            aria-label={__('Close')}
                            onClick={() => setMenu(false)}
                            className="absolute inset-0 z-40 bg-transparent lg:hidden"
                        />
                    )}
                    {/* Mobile floating header with progressive feather (zero hard border-b) */}
                    <div className="pointer-events-none absolute inset-x-0 top-0 z-30 lg:hidden">
                        {!ownHeader && (
                            <div
                                aria-hidden="true"
                                className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                                style={{ height: 'var(--ds-header-feather-h)' }}
                            />
                        )}
                        <div className="relative flex h-14 items-center gap-2.5 px-3">
                            <button
                                type="button"
                                aria-label={__('Open the menu')}
                                onClick={() => setMenu((v) => !v)}
                                className="pointer-events-auto grid hit size-11 shrink-0 place-items-center rounded-full bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-panel-sm)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                            >
                                <Equal size={18} stroke={1.5} aria-hidden="true" />
                            </button>
                            {!ownHeader && <Link to={home} className="pointer-events-auto -my-2 min-w-0 truncate py-2">{brand ?? <Logo className="text-base" />}</Link>}
                        </div>
                    </div>
                    {/* Main content stage: full-bleed surface-1 (#fcfcfc / #151515) */}
                    <main
                        id="content"
                        tabIndex={-1}
                        className={cn(
                            'focus:outline-none flex min-h-0 flex-1 flex-col bg-[var(--ds-surface-1)]',
                            ownHeader ? 'overflow-hidden' : bare ? 'overflow-hidden pt-14 lg:pt-0' : 'overflow-y-auto overscroll-contain pt-14 lg:pt-0',
                        )}
                    >
                        {bare ? children : (
                            <div className={cn('mx-auto w-full min-w-0 px-4 py-6 sm:px-[26px] lg:py-8', wide === 'full' ? 'max-w-[1440px]' : wide ? 'max-w-[1052px]' : 'max-w-4xl')}>
                                <UnfoldSidebar className="-mt-4 mb-4" />
                                {children}
                            </div>
                        )}
                    </main>
                </div>
            </div>
        </Sidebar.Provider>
    );
}

function CreditsStatusBanner({ status, role, workspace, pathname }) {
    const [dismissedKey, setDismissedKey] = useState(null);
    const [asking, setAsking] = useState(false);

    if (!status || !workspace || workspace.is_personal) {
        return null;
    }
    if (pathname.startsWith('/app/billing') || pathname.startsWith('/app/account')) {
        return null;
    }

    const owner = role === 'owner';
    const { state } = status;
    const shouldShow = state === 'exhausted'
        || state === 'cap_exhausted'
        || (owner && (state === 'low' || state === 'no_subscription'));
    if (!shouldShow) {
        return null;
    }

    const key = `${workspace.id}:${state}`;
    if (dismissedKey === key) {
        return null;
    }

    const isCap = state === 'cap_exhausted';
    const isWarning = state === 'low' || state === 'no_subscription';
    const message = state === 'exhausted'
        ? (owner
            ? __('Company credits are exhausted. AI and voice actions are paused until you recharge.')
            : __('Company credits are exhausted for this cycle.'))
        : state === 'cap_exhausted'
            ? __('Your credit cap for these 30 days is reached.')
            : state === 'no_subscription'
                ? __('No active subscription on this company space.')
                : __('Less than 15% of monthly plan credits remain.');

    const askOwner = async () => {
        setAsking(true);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/credits/request`, { cap: isCap });
            toast.success(isCap ? __('The owner of the company was asked to raise your cap.') : __('The owner of the company was asked to recharge.'));
        } catch (err) {
            if (err.code === 'credits_request_sent') {
                toast.success(__('The owner was already asked this hour.'));
            } else {
                toast.error(humanError(err));
            }
        } finally {
            setAsking(false);
        }
    };

    return (
        <Alert variant={isWarning ? 'warning' : 'destructive'} className="mb-6 items-center" data-testid="credits-status-banner">
            <Gauge className="mt-0! shrink-0" aria-hidden />
            <div className="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-2.5">
                <span className="min-w-0 text-sm">{message}</span>
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                    {owner ? (
                        <Link
                            className={badgeLink}
                            to={state === 'no_subscription' ? '/app/billing/plans' : '/app/billing'}
                        >
                            {state === 'no_subscription'
                                ? __('Choose a plan')
                                : isCap
                                    ? __('See the caps')
                                    : __('Recharge')}
                        </Link>
                    ) : (
                        <button
                            type="button"
                            disabled={asking}
                            onClick={askOwner}
                            className={badgeLink}
                            data-testid="banner-ask-credits"
                        >
                            {isCap ? __('Ask to raise my cap') : __('Ask for a recharge')}
                        </button>
                    )}
                    <Link className={badgeLink} to="/app/account?tab=usage">
                        {__('View usage')}
                    </Link>
                    <button
                        type="button"
                        onClick={() => setDismissedKey(key)}
                        aria-label={__('Close')}
                        className="inline-flex hit size-6 items-center justify-center rounded-md text-current/70 transition-colors hover:bg-black/5 hover:text-current dark:hover:bg-white/10"
                    >
                        <X className="size-3.5" aria-hidden />
                    </button>
                </div>
            </div>
        </Alert>
    );
}

export function AppShell() {
    const { data: user, error, loading, reload } = useResource(() => fetchAccount());
    const { pathname } = useLocation();
    const [view] = useView(user, user?.workspace_role, user?.team_leads ?? []);
    // When in Espace apprenant (or on a personal workspace), treat the user as a real `learner`
    // member of the company across the whole UI (matching the server-side `X-DemoBox-View: learner` rule).
    const effectiveRole = (view === 'learner' || user?.workspace?.is_personal) ? 'learner' : user?.workspace_role;
    const planSnapshot = user?.workspace?.subscription?.is_entitled ? user.workspace.subscription.plan : null;
    const planFeatures = planSnapshot?.feature_flags && typeof planSnapshot.feature_flags === 'object' ? planSnapshot.feature_flags : null;
    const planQuotas = planSnapshot?.config?.quotas && typeof planSnapshot.config.quotas === 'object' ? planSnapshot.config.quotas : null;
    const hasFeature = (key) => {
        if (!key || !planFeatures) return true;
        return Object.prototype.hasOwnProperty.call(planFeatures, key) ? Boolean(planFeatures[key]) : true;
    };
    const planQuota = (key) => (planQuotas && Object.prototype.hasOwnProperty.call(planQuotas, key) ? planQuotas[key] : null);
    // The teams this person leads: their tracking and their assignments (lot 6, palier 7, PR 4).
    const session = user
        ? { user, role: effectiveRole, realRole: user.workspace_role, leads: user.team_leads ?? [], workspace: user.workspace, view, reload, planFeatures, planQuotas, hasFeature, planQuota }
        : null;
    const conversations = useThreads(session);
    const courseSplit = /^\/app\/learn\/(?!paths(?:\/|$))[^/]+$/.test(pathname)
        || /^\/app\/courses\/[^/]+\/preview$/.test(pathname)
        || /^\/app\/(webinars|demos)\/[^/]+\/rehearsal$/.test(pathname);
    const isDocumentRoute = pathname.startsWith('/app/knowledge/sop/')
        || pathname.startsWith('/app/sops/');
    // On a phone these pages put their own header on the line of the menu button.
    const ownHeader = pathname.startsWith('/app/chat') || pathname.startsWith('/app/assistant');
    const bare = ownHeader
        || isDocumentRoute
        || courseSplit;
    const wide = /^\/app\/(catalogue|my-courses|learn\/paths|work|live-agents|inspiration|webinars|demos|company|account|members|invitations|teams|roles|tracking|assignments|questions|moderation|certificates\/company|courses|paths|library|knowledge|brand-kit|sops|workstations|sales|billing|integrations|value|copilot|roleplay-reviews)/.test(pathname);
    // Keep credits_status (and the top banner) automatically in sync across tabs, after top-ups/cap updates,
    // after 402 events, and when returning to this tab (e.g. after a Stripe checkout or admin adjustment).
    const creditsState = user?.credits_status?.state ?? null;
    const lastAccountSyncRef = useRef(0);
    useEffect(() => {
        if (!user) {
            return undefined;
        }
        const sync = (minIntervalMs = 0) => {
            const now = Date.now();
            if (minIntervalMs > 0 && now - lastAccountSyncRef.current < minIntervalMs) {
                return;
            }
            lastAccountSyncRef.current = now;
            reload();
        };
        const onImmediate = () => sync(1000);
        const onStorage = (event) => {
            if (event.key === CREDITS_UPDATED_STORAGE_KEY) {
                sync(500);
            }
        };
        const isAlertState = creditsState === 'exhausted'
            || creditsState === 'cap_exhausted'
            || creditsState === 'low'
            || creditsState === 'no_subscription';
        const onResume = () => {
            if (document.visibilityState === 'hidden') {
                return;
            }
            sync(isAlertState ? 3000 : 30000);
        };
        window.addEventListener(CREDITS_UPDATED, onImmediate);
        window.addEventListener(CREDITS_EXHAUSTED, onImmediate);
        window.addEventListener('storage', onStorage);
        window.addEventListener('focus', onResume);
        document.addEventListener('visibilitychange', onResume);
        return () => {
            window.removeEventListener(CREDITS_UPDATED, onImmediate);
            window.removeEventListener(CREDITS_EXHAUSTED, onImmediate);
            window.removeEventListener('storage', onStorage);
            window.removeEventListener('focus', onResume);
            document.removeEventListener('visibilitychange', onResume);
        };
    }, [Boolean(user), creditsState, reload]);

    // Apply the account-persisted display theme when the browser has no explicit local override.
    const accountTheme = user?.preferences?.theme;
    useEffect(() => {
        if (!accountTheme) {
            return;
        }
        try {
            if (localStorage.getItem('mode_preference')) {
                return;
            }
        } catch {
            // Fall through and apply account theme.
        }
        const resolved = accountTheme === 'system'
            ? (window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
            : accountTheme;
        if (resolved === 'light' || resolved === 'dark') {
            document.documentElement.dataset.theme = resolved;
            document.documentElement.dataset.mode = resolved;
        }
    }, [accountTheme]);

    // The colour of the company, over its whole space, as long as one is in it.
    const accent = user?.workspace && !user.workspace.is_personal ? user.workspace.appearance?.accent : null;
    useEffect(() => {
        if (!accent) {
            return undefined;
        }
        const style = document.createElement('style');
        style.dataset.companyAccent = '';
        style.textContent = accentStyle(accent);
        document.head.append(style);
        return () => style.remove();
    }, [accent]);

    if (!user) {
        return (
            <div className="mx-auto max-w-3xl p-6">
                {loading ? <Loading /> : <LoadError error={error} retry={reload} />}
            </div>
        );
    }

    return (
        <Session.Provider value={session}>
            <Conversations.Provider value={conversations}>
                <VoiceProvider key={`${user.workspace?.id ?? 'none'}:${view}`} work={conversations.work} reloadWork={conversations.reloadWork}>
                    <Frame home="/app" brand={<Brand workspace={user.workspace} />} other={user.role === 'admin' ? '/admin' : null} bare={bare} ownHeader={ownHeader} wide={wide} autoCollapse={isDocumentRoute} sidebar={(props) => <SidebarContent session={session} {...props} />}>
                        {/* Once, on the home of who learns. The company has it among its first steps, in the chat. */}
                        {pathname === '/app' && view !== 'company' && user.is_email_verified === false && (
                            <Alert variant="warning" className="mb-6">
                                <Mail />
                                <span>
                                    {__('Your e-mail address is not confirmed yet.')}{' '}
                                    <Link className={badgeLink} to="/app/account">{__('Confirm it')}</Link>
                                </span>
                            </Alert>
                        )}
                        {!bare && (
                            <CreditsStatusBanner
                                status={user.credits_status}
                                role={session.role}
                                workspace={user.workspace}
                                pathname={pathname}
                            />
                        )}
                        <Suspense fallback={<div className={cn(ownHeader && 'px-6 pt-16')}><Loading /></div>}>
                            <Outlet />
                        </Suspense>
                    </Frame>
                    {user.workspace && <CreditsExhaustedDialog role={session.role} workspace={user.workspace} />}
                    {canSeeTeams(session.role) && (
                        <>
                            <SearchPalette
                                open={conversations.searchOpen}
                                onOpenChange={conversations.setSearchOpen}
                                workspace={user.workspace}
                                threads={conversations.threads}
                                onNewChat={conversations.create}
                                onOpenMemory={conversations.openMemory}
                                onOpenShortcuts={conversations.openShortcuts}
                            />
                            <MemoryDialog
                                open={Boolean(conversations.memoryOpen)}
                                note={conversations.memoryOpen?.path ? conversations.memoryOpen : null}
                                onOpenChange={conversations.setMemoryOpen}
                                workspace={user.workspace}
                            />
                        </>
                    )}
                    <ShortcutsDialog
                        open={conversations.shortcutsOpen}
                        onOpenChange={conversations.setShortcutsOpen}
                    />
                </VoiceProvider>
            </Conversations.Provider>
        </Session.Provider>
    );
}
