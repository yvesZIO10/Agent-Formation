import { useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconBrain as Brain, IconBuilding as Building2, IconFileText as FileText, IconSchool as GraduationCap, IconBooks as LibraryBig, IconLoader2 as Loader2, IconMessage as MessageSquare, IconMessagePlus as MessageSquarePlus, IconPin as Pin, IconPlus as Plus, IconDeviceFloppy as Save, IconSearch as Search, IconTrash as Trash2, IconUsersGroup as UsersRound } from '@tabler/icons-react';
import { toast } from 'sonner';
import { api, canManage, cn, humanError } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input } from '../ui/input';

const isMac = /Mac|iPhone|iPad/.test(navigator.platform);

function formatRelative(iso) {
    if (!iso) {
        return '';
    }
    const diff = Date.now() - new Date(iso).getTime();
    const min = Math.floor(diff / 60000);
    if (min < 1) return 'À l\'instant';
    if (min < 60) return `Il y a ${min} min`;
    const h = Math.floor(min / 60);
    if (h < 24) return `Il y a ${h} h`;
    const d = Math.floor(h / 24);
    if (d === 1) return 'Hier';
    if (d < 7) return `Il y a ${d} j`;
    return new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' });
}

function formatSize(bytes) {
    if (!bytes) return '0 o';
    return bytes >= 1024 ? `${(bytes / 1024).toFixed(1)} ko` : `${bytes} o`;
}

/**
 * Global Command & Conversation Search Palette (⌘K / Ctrl+K), Claude.ai / ChatGPT style.
 * Full-text searches both titles and message contents across the workspace's threads.
 */
export function SearchPalette({ open, onOpenChange, workspace, threads, onNewChat, onOpenMemory }) {
    const navigate = useNavigate();
    const session = useSession();
    const manager = canManage(session?.role);
    const inputRef = useRef(null);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState(null);
    const [searching, setSearching] = useState(false);
    const [active, setActive] = useState(0);

    useEffect(() => {
        if (!open) {
            setQuery('');
            setResults(null);
            setActive(0);
            return;
        }
        setTimeout(() => inputRef.current?.focus(), 30);
    }, [open]);

    useEffect(() => {
        if (!open || !workspace?.id) {
            return undefined;
        }
        const trimmed = query.trim();
        if (!trimmed) {
            setResults(null);
            setSearching(false);
            return undefined;
        }
        let alive = true;
        setSearching(true);
        const timer = setTimeout(() => {
            api('GET', `/api/workspaces/${workspace.id}/conversations?q=${encodeURIComponent(trimmed)}&limit=25`)
                .then((r) => alive && setResults(r.data || []))
                .catch(() => alive && setResults([]))
                .finally(() => alive && setSearching(false));
        }, 200);
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [open, query, workspace?.id]);

    const quickActions = useMemo(() => [
        { key: 'act:new', label: 'Nouvelle conversation', hint: isMac ? '⇧⌘O' : 'Ctrl+Maj+O', icon: MessageSquarePlus, run: () => onNewChat() },
        { key: 'act:memory', label: 'Mémoire de l\'entreprise', hint: 'Préférences retenues par l\'agent', icon: Brain, run: () => onOpenMemory() },
        { key: 'act:courses', label: 'Formations', hint: 'Aller aux formations', icon: GraduationCap, run: () => navigate('/app/courses') },
        { key: 'act:library', label: 'Bibliothèque de tutoriels', hint: 'Aller à la bibliothèque', icon: LibraryBig, run: () => navigate('/app/library') },
        { key: 'act:teams', label: 'Équipes', hint: 'Gérer les équipes', icon: UsersRound, run: () => navigate('/app/teams') },
        manager && { key: 'act:company', label: 'Paramètres de l\'entreprise', hint: 'Apparence, logo, thème', icon: Building2, run: () => navigate('/app/company') },
    ].filter(Boolean), [manager, navigate, onNewChat, onOpenMemory]);

    const trimmed = query.trim().toLowerCase();
    const visibleActions = trimmed
        ? quickActions.filter((a) => `${a.label} ${a.hint}`.toLowerCase().includes(trimmed))
        : quickActions.slice(0, 4);
    const threadList = trimmed ? (results ?? []) : (threads || []).slice(0, 8);

    const flatItems = useMemo(() => [
        ...threadList.map((t) => ({ type: 'thread', key: `t:${t.id}`, thread: t })),
        ...visibleActions.map((a) => ({ type: 'action', key: a.key, action: a })),
    ], [threadList, visibleActions]);

    useEffect(() => {
        setActive(0);
    }, [query, results?.length]);

    const choose = (item) => {
        if (!item) return;
        onOpenChange(false);
        if (item.type === 'thread') {
            navigate(`/app/chat/${item.thread.id}`);
        } else {
            item.action.run();
        }
    };

    const onKeyDown = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActive((i) => (flatItems.length ? (i + 1) % flatItems.length : 0));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => (flatItems.length ? (i - 1 + flatItems.length) % flatItems.length : 0));
        } else if (e.key === 'Enter' && flatItems[active]) {
            e.preventDefault();
            choose(flatItems[active]);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title="Rechercher" flush className="max-w-xl">
                <div className="flex items-center gap-2.5 border-b border-hairline px-5 py-3" onKeyDown={onKeyDown}>
                    <Search className="size-4 shrink-0 text-label-3" />
                    <input
                        ref={inputRef}
                        type="text"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Rechercher une conversation, un message ou une action…"
                        className="w-full bg-transparent text-sm text-label-1 placeholder:text-label-4 focus:outline-none"
                        data-testid="search-palette-input"
                    />
                    {searching && <Loader2 className="size-4 shrink-0 animate-spin text-label-3" />}
                </div>
                <div className="chat-scroll max-h-[60vh] overflow-y-auto overscroll-contain px-2.5 pt-2 pb-2.5 [--scroll-inset:10px]" data-testid="search-palette-results">
                    {threadList.length > 0 && (
                        <div className="mb-2">
                            <p className="px-2.5 py-1 text-xs font-medium text-label-3">
                                {trimmed ? `Conversations trouvées (${threadList.length})` : 'Conversations récentes'}
                            </p>
                            {threadList.map((t, idx) => (
                                <button
                                    key={t.id}
                                    type="button"
                                    onMouseEnter={() => setActive(idx)}
                                    onClick={() => choose(flatItems[idx])}
                                    className={cn(
                                        'flex w-full items-start gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors',
                                        active === idx ? 'bg-fill-1' : 'hover:bg-fill-1',
                                    )}
                                >
                                    <MessageSquare className="mt-0.5 size-4 shrink-0 text-label-3" />
                                    <span className="min-w-0 flex-1">
                                        <span className="flex items-center gap-1.5 text-sm font-medium text-label-1">
                                            {t.pinned && <Pin className="size-3 shrink-0 text-label-3" />}
                                            <span className="truncate">{t.title || 'Nouvelle conversation'}</span>
                                        </span>
                                        {t.snippet && <span className="mt-0.5 block line-clamp-1 text-xs text-label-3">{t.snippet}</span>}
                                    </span>
                                    <span className="shrink-0 text-xs text-label-4">{formatRelative(t.updated_at)}</span>
                                </button>
                            ))}
                        </div>
                    )}
                    {trimmed && !searching && threadList.length === 0 && (
                        <p className="px-3 py-4 text-center text-sm text-label-3">Aucune conversation ne correspond à « {query.trim()} ».</p>
                    )}
                    {visibleActions.length > 0 && (
                        <div>
                            <p className="px-2.5 py-1 text-xs font-medium text-label-3">Actions rapides</p>
                            {visibleActions.map((act, aIdx) => {
                                const flatIdx = threadList.length + aIdx;
                                return (
                                    <button
                                        key={act.key}
                                        type="button"
                                        onMouseEnter={() => setActive(flatIdx)}
                                        onClick={() => choose(flatItems[flatIdx])}
                                        className={cn(
                                            'flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-sm transition-colors',
                                            active === flatIdx ? 'bg-fill-1' : 'hover:bg-fill-1',
                                        )}
                                    >
                                        <act.icon className="size-4 shrink-0 text-label-2" />
                                        <span className="text-label-1">{act.label}</span>
                                        <span className="ml-auto text-xs text-label-3">{act.hint}</span>
                                    </button>
                                );
                            })}
                        </div>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Workspace Memory Manager Dialog (`/memories/...`): lets creators inspect, edit, create
 * and delete persistent preferences saved by Claude for their company.
 */
export function MemoryDialog({ open, onOpenChange, workspace }) {
    const [files, setFiles] = useState(null);
    const [selected, setSelected] = useState(null);
    const [content, setContent] = useState('');
    const [loadingFile, setLoadingFile] = useState(false);
    const [saving, setSaving] = useState(false);
    const [creating, setCreating] = useState(false);
    const [newName, setNewName] = useState('');

    const base = workspace ? `/api/workspaces/${workspace.id}/memories` : '';

    const loadList = async (keepSelected = true) => {
        if (!base) return;
        try {
            const { data } = await api('GET', base);
            const list = Array.isArray(data) ? data : [];
            setFiles(list);
            if (keepSelected && selected && list.some((f) => f.path === selected)) {
                return;
            }
            if (list.length > 0) {
                openFile(list[0].path);
            } else {
                setSelected(null);
                setContent('');
            }
        } catch (e) {
            setFiles([]);
            toast.error(humanError(e));
        }
    };

    const openFile = async (path) => {
        setSelected(path);
        setCreating(false);
        setLoadingFile(true);
        try {
            const res = await api('GET', `${base}?path=${encodeURIComponent(path)}`);
            setContent(res.content || '');
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setLoadingFile(false);
        }
    };

    useEffect(() => {
        if (open && base) {
            setFiles(null);
            loadList(false);
        }
    }, [open, base]); // eslint-disable-line react-hooks/exhaustive-deps

    const save = async () => {
        const target = creating
            ? `/memories/${newName.trim().replace(/^\/+/, '').replace(/^memories\//, '')}`
            : selected;
        if (!target || target === '/memories/') {
            toast.error('Indiquez un nom de fichier (ex. preferences.md).');
            return;
        }
        setSaving(true);
        try {
            const { data } = await api('PUT', base, { path: target, content });
            toast.success('Mémoire enregistrée.');
            setCreating(false);
            setNewName('');
            setSelected(data.path);
            await loadList(true);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setSaving(false);
        }
    };

    const remove = async (path) => {
        try {
            await api('DELETE', `${base}?path=${encodeURIComponent(path)}`);
            toast.success('Mémoire supprimée.');
            if (selected === path) {
                setSelected(null);
                setContent('');
            }
            await loadList(false);
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title="Mémoire de l'entreprise" className="max-w-3xl">
                <p className="text-sm text-label-2">
                    L'assistant conserve ici les préférences durables de votre entreprise (ton, charte graphique, voix off, public cible) entre toutes vos conversations.
                </p>
                <div className="mt-3 grid min-h-[340px] grid-cols-1 gap-3 sm:grid-cols-[220px_1fr]" data-testid="memory-dialog">
                    <div className="flex flex-col gap-1.5 rounded-xl border border-stroke bg-fill-1/40 p-2">
                        <Button
                            size="sm"
                            variant="outline"
                            className="w-full justify-start"
                            onClick={() => { setCreating(true); setSelected(null); setNewName('preferences.md'); setContent(''); }}
                            data-testid="memory-new"
                        >
                            <Plus className="size-3.5" />Nouvelle note
                        </Button>
                        <div className="chat-scroll min-h-0 flex-1 space-y-1 overflow-y-auto overscroll-contain pt-1">
                            {files === null ? (
                                <div className="flex justify-center py-6"><Loader2 className="size-4 animate-spin text-label-3" /></div>
                            ) : files.length === 0 ? (
                                <p className="px-2 py-4 text-xs text-label-3">Aucune note mémorisée pour le moment.</p>
                            ) : (
                                files.map((f) => (
                                    <button
                                        key={f.path}
                                        type="button"
                                        onClick={() => openFile(f.path)}
                                        className={cn(
                                            'flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-xs transition-colors',
                                            selected === f.path && !creating ? 'bg-surface font-medium text-label-1 shadow-xs' : 'text-label-2 hover:bg-fill-1',
                                        )}
                                    >
                                        <FileText className="size-3.5 shrink-0 text-label-3" />
                                        <span className="min-w-0 flex-1 truncate">{f.name}</span>
                                        <span className="shrink-0 text-[11px] text-label-4">{formatSize(f.size)}</span>
                                    </button>
                                ))
                            )}
                        </div>
                    </div>

                    <div className="flex flex-col gap-2.5 rounded-xl border border-stroke bg-surface p-3">
                        {creating ? (
                            <div className="flex items-center gap-2">
                                <span className="text-xs text-label-3">/memories/</span>
                                <Input
                                    value={newName}
                                    onChange={(e) => setNewName(e.target.value)}
                                    placeholder="charte.md"
                                    className="h-8 text-sm"
                                    data-testid="memory-filename"
                                />
                            </div>
                        ) : selected ? (
                            <div className="flex items-center justify-between gap-2">
                                <span className="truncate font-mono text-xs text-label-2">{selected}</span>
                                <Button size="xs" variant="ghost" className="px-2 text-destructive hover:text-destructive" onClick={() => remove(selected)}>
                                    <Trash2 className="size-3.5" />Supprimer
                                </Button>
                            </div>
                        ) : (
                            <div className="flex flex-1 flex-col items-center justify-center gap-2 p-6 text-center text-sm text-label-3">
                                <Brain className="size-8 text-label-4" />
                                <p>Sélectionnez une note à gauche ou créez-en une nouvelle pour guider l'assistant.</p>
                            </div>
                        )}

                        {(creating || selected) && (
                            <>
                                {loadingFile ? (
                                    <div className="flex flex-1 items-center justify-center"><Loader2 className="size-5 animate-spin text-label-3" /></div>
                                ) : (
                                    <textarea
                                        value={content}
                                        onChange={(e) => setContent(e.target.value)}
                                        placeholder="Ex. : Nous tutoyons toujours nos apprenants. Palette bleu nuit (#0f172a) et or (#f59e0b). Voix off chaleureuse et posée."
                                        className="min-h-[220px] flex-1 resize-none rounded-lg border border-stroke bg-fill-1/30 p-3 text-sm leading-6 text-label-1 placeholder:text-label-4 focus:border-separator focus:outline-none"
                                        data-testid="memory-content"
                                    />
                                )}
                                <div className="flex justify-end gap-2">
                                    {creating && <Button size="sm" variant="outline" onClick={() => setCreating(false)}>Annuler</Button>}
                                    <Button size="sm" busy={saving} onClick={save} data-testid="memory-save">
                                        <Save className="size-3.5" />Enregistrer
                                    </Button>
                                </div>
                            </>
                        )}
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
