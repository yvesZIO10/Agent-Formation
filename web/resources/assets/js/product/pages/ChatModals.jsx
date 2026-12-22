import { useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconBrain as Brain, IconCheck as Check, IconCopy as Copy, IconFileText as FileText, IconSchool as GraduationCap, IconKeyboard as Keyboard, IconLoader2 as Loader2, IconMessage as MessageSquare, IconMessagePlus as MessageSquarePlus, IconMovie as Film, IconSparkles as Sparkles, IconPin as Pin, IconPlus as Plus, IconSearch as Search, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, dateOf, humanError, humanMemoryTitle, keysOf } from '../lib';
import { useUnsavedGuard } from '../ui/unsaved-guard';
import { pagesOf, useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { Input } from '../ui/input';
import { Keys } from '../ui/keys';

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

const folded = (text) => String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

const NOTHING = { conversations: [], documents: [], courses: [], videos: [], knowledge: [] };

/**
 * The search of the application (Ctrl+K): pages, courses, videos, documents and conversations, by kind. The top of
 * the window never moves, and what is not found can be asked.
 */
export function SearchPalette({ open, onOpenChange, workspace, threads, onNewChat, onOpenMemory, onOpenShortcuts = null }) {
    const navigate = useNavigate();
    const { role, leads, hasFeature } = useSession();
    const list = useRef(null);
    const courses = useRef(null); // Every course, read once per opening: its page has no search of its own.
    const enterSoon = useRef(false); // Enter pressed before the answer came.
    const [query, setQuery] = useState('');
    const [results, setResults] = useState(NOTHING);
    const [searching, setSearching] = useState(false);
    const [active, setActive] = useState(0);

    const asked = query.trim();
    useEffect(() => {
        if (!open) {
            setQuery('');
            courses.current = null;
        }
    }, [open]);

    useEffect(() => {
        setActive(0);
        enterSoon.current = false;
        if (!open || !asked) {
            setResults(NOTHING);
            setSearching(false);
            return undefined;
        }
        let alive = true;
        setSearching(true);
        const base = `/api/workspaces/${workspace.id}`;
        const q = encodeURIComponent(asked);
        // One source out of order never hides the others.
        const read = (allowed, path) => (allowed ? api('GET', `${base}${path}`).catch(() => null) : null);
        const timer = setTimeout(async () => {
            courses.current ??= read(hasFeature('courses'), '/courses');
            const [talks, known, videos, all] = await Promise.all([
                read(true, `/conversations?q=${q}&limit=8`),
                read(hasFeature('knowledge_base'), `/knowledge?q=${q}`),
                read(true, `/library?state=active&limit=5&q=${q}`),
                courses.current,
            ]);
            if (!alive) {
                return;
            }
            const words = folded(asked).split(/\s+/);
            setResults({
                conversations: talks?.data || [],
                documents: talks?.documents || [],
                courses: (all?.data || []).filter((course) => words.every((word) => folded(course.title).includes(word))).slice(0, 5),
                videos: videos?.data || [],
                knowledge: (known?.data?.items || []).slice(0, 5),
            });
            setSearching(false);
        }, 200);
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [open, asked, workspace?.id]); // eslint-disable-line react-hooks/exhaustive-deps

    const groups = useMemo(() => {
        const says = (...texts) => folded(asked).split(/\s+/).every((word) => folded(texts.join(' ')).includes(word));
        const actions = [
            { key: 'new', label: 'Nouvelle conversation', keys: keysOf('Ctrl', 'Maj', 'O'), icon: MessageSquarePlus, run: () => onNewChat() },
            { key: 'memory', label: 'Mémoire de l’entreprise', icon: Brain, run: () => onOpenMemory() },
            onOpenShortcuts && { key: 'shortcuts', label: 'Raccourcis clavier', keys: keysOf('Ctrl', '/'), icon: Keyboard, run: () => onOpenShortcuts() },
        ].filter((one) => one && says(one.label));
        const pages = pagesOf(role, leads).filter((page) => says(page.label, page.words || ''))
            .map((page) => ({ key: page.to, label: page.label, note: page.words, icon: page.icon, run: () => navigate(page.to) }));
        const talk = (t) => ({
            key: t.id,
            label: t.title || (t.draft ? `Brouillon · ${t.draft}` : 'Nouvelle conversation'),
            detail: t.snippet,
            note: formatRelative(t.updated_at),
            icon: t.pinned ? Pin : MessageSquare,
            run: () => navigate(`/app/chat/${t.id}`),
        });
        if (!asked) {
            return [['Conversations récentes', (threads || []).slice(0, 6).map(talk)], ['Actions', actions], ['Pages', pages]];
        }
        return [
            ['Pages et actions', [...pages.slice(0, 5), ...actions]],
            ['Formations', results.courses.map((c) => ({ key: c.id, label: c.title, icon: GraduationCap, run: () => navigate(`/app/courses/${c.id}`) }))],
            ['Vidéos', results.videos.map((v) => ({
                key: v.request_id,
                label: v.title,
                note: v.software?.name,
                icon: Film,
                run: () => navigate('/app/library', { state: { open: { id: v.request_id, title: v.title, video: Boolean(v.video_id) } } }),
            }))],
            ['Documents', [
                ...results.documents.map((d) => ({
                    key: d.id, label: d.title, note: d.conversation, icon: FileText, run: () => navigate(`/app/chat/${d.conversation_id}`, { state: { open: d.id } }),
                })),
                ...results.knowledge.map((d) => ({
                    key: d.id,
                    label: d.title,
                    note: __('Knowledge Base'),
                    icon: FileText,
                    run: () => (d.kind === 'sop' ? navigate(`/app/knowledge/sop/${d.id}`) : navigate('/app/knowledge', { state: { open: d.id } })),
                })),
            ]],
            ['Conversations', results.conversations.map(talk)],
            [null, searching ? [] : [{ key: 'ask', label: `Demander à DemoBox : « ${asked} »`, icon: Sparkles, ask: true, run: () => onNewChat(asked) }]],
        ];
    }, [asked, results, searching, threads, role, leads, navigate, onNewChat, onOpenMemory, onOpenShortcuts]);

    const items = groups.flatMap(([, lines]) => lines);
    const nothing = Boolean(asked) && !searching && items.length === 1;

    const choose = (item) => {
        if (item) {
            onOpenChange(false);
            item.run();
        }
    };

    useEffect(() => {
        if (!searching && enterSoon.current) {
            enterSoon.current = false;
            if (!items[0]?.ask) {
                choose(items[0]);
            }
        }
    }, [searching]); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        list.current?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
    }, [active]);

    const onKeyDown = (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            const step = e.key === 'ArrowDown' ? 1 : -1;
            setActive((i) => (items.length ? (i + step + items.length) % items.length : 0));
        } else if (e.key === 'Enter' && !e.nativeEvent.isComposing) {
            e.preventDefault();
            if (searching) {
                enterSoon.current = true;
            } else {
                choose(items[active]);
            }
        }
    };

    let index = -1;
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title="Rechercher" flush className="top-[min(12dvh,7rem)] max-w-xl translate-y-0">
                <div className="flex items-center gap-2.5 border-b border-[var(--ds-border-divider)] px-5 py-3">
                    <Search stroke={1.5} className="size-4 shrink-0 text-[var(--ds-text-muted)]" />
                    <input
                        type="text"
                        role="combobox"
                        aria-expanded="true"
                        aria-controls="search-results"
                        aria-activedescendant={items[active] ? `search-${active}` : undefined}
                        aria-label="Rechercher"
                        autoFocus
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        onKeyDown={onKeyDown}
                        placeholder="Formation, vidéo, document, page…"
                        className="w-full bg-transparent text-sm text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none"
                        data-testid="search-palette-input"
                    />
                    {searching && <Loader2 stroke={1.5} className="size-4 shrink-0 animate-spin text-[var(--ds-text-muted)]" />}
                </div>
                <div ref={list} id="search-results" role="listbox" aria-label="Résultats" className="chat-scroll max-h-[60dvh] overflow-y-auto overscroll-contain px-2.5 pt-2 pb-2.5 [--scroll-inset:10px]" data-testid="search-palette-results">
                    {nothing && <p className="px-2.5 py-2 text-sm text-[var(--ds-text-muted)]" role="status">Rien ne correspond à « {asked} ».</p>}
                    {groups.filter(([, lines]) => lines.length > 0).map(([title, lines]) => (
                        <div key={title || 'ask'} role="group" aria-label={title || undefined} className="mb-1.5 last:mb-0">
                            {title && <p className="px-2.5 py-1 text-xs font-medium text-[var(--ds-text-muted)]">{title}</p>}
                            {lines.map((item) => {
                                index += 1;
                                const at = index;
                                return (
                                    <button
                                        key={item.key}
                                        id={`search-${at}`}
                                        type="button"
                                        role="option"
                                        aria-selected={active === at}
                                        tabIndex={-1}
                                        onMouseMove={() => setActive(at)}
                                        onClick={() => choose(item)}
                                        className={cn('flex w-full min-w-0 items-start gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors', active === at && 'bg-[var(--ds-fill-ghost-hover)]')}
                                    >
                                        <item.icon stroke={1.5} className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-secondary)]" />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-sm text-[var(--ds-text-primary)]">{item.label}</span>
                                            {item.detail && <span className="mt-0.5 block truncate text-xs text-[var(--ds-text-muted)]">{item.detail}</span>}
                                        </span>
                                        {item.keys
                                            ? <Keys keys={item.keys} className="mt-0.5 hidden text-[var(--ds-text-muted)] md:flex" />
                                            : item.note && <span className="mt-0.5 max-w-[40%] shrink-0 truncate text-xs text-[var(--ds-text-muted)]">{item.note}</span>}
                                    </button>
                                );
                            })}
                        </div>
                    ))}
                </div>
            </DialogContent>
        </Dialog>
    );
}

const MEMORY_TEMPLATES = [
    {
        label: 'Charte & ton',
        filename: 'charte-editoriale.md',
        content: 'Ton : vouvoiement ou tutoiement, style clair et direct.\nPublic cible : équipes opérationnelles.\nRègles : éviter le jargon technique non expliqué.',
    },
    {
        label: 'Voix off & vidéo',
        filename: 'preferences-video.md',
        content: 'Voix off : posée, chaleureuse et professionnelle.\nSous-titres : toujours activés en français.\nRythme : phrases courtes, une idée par écran.',
    },
    {
        label: 'Vocabulaire métier',
        filename: 'vocabulaire-entreprise.md',
        content: 'Termes officiels de l’entreprise :\n- Produit / outil :\n- Noms des équipes :\n- Formulations à éviter :',
    },
];

/**
 * Workspace Memory Manager Dialog (`/memories/...`): Claude Duet-inspired flush split-pane dialog
 * with fixed height (independent sidebar & editor scroll, zero nested boxes), instant search,
 * readable titles, Ctrl/⌘+S save, dirty indicator, safe 2-step delete, and starter templates.
 */
export function MemoryDialog({ open, onOpenChange, workspace, note = null }) {
    const [files, setFiles] = useState(null);
    const [selected, setSelected] = useState(null);
    const [content, setContent] = useState('');
    const [savedContent, setSavedContent] = useState('');
    const [loadingFile, setLoadingFile] = useState(false);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [creating, setCreating] = useState(false);
    const [newName, setNewName] = useState('');
    const [query, setQuery] = useState('');
    const [copied, setCopied] = useState(false);
    const [mobileEditor, setMobileEditor] = useState(false);
    const filenameInputRef = useRef(null);
    const editorRef = useRef(null);

    const base = workspace ? `/api/workspaces/${workspace.id}/memories` : '';
    const isDirty = creating
        ? Boolean(newName.trim() || content.trim())
        : (Boolean(selected) && content !== savedContent);
    // What was really typed: a new note that is still empty, or still its template, asks nothing.
    const unsaved = (creating || Boolean(selected)) && content !== savedContent;

    const openFile = async (path, show = true) => {
        setSelected(path);
        setCreating(false);
        setConfirmDelete(false);
        setMobileEditor(show);
        setLoadingFile(true);
        try {
            const res = await api('GET', `${base}?path=${encodeURIComponent(path)}`);
            const next = res.content || '';
            setContent(next);
            setSavedContent(next);
        } catch (e) {
            // The text on screen is the one of another note: it must not be saved under this name.
            setSelected(null);
            setContent('');
            setSavedContent('');
            toast.error(humanError(e));
        } finally {
            setLoadingFile(false);
        }
    };

    const loadList = async (keepSelected = true, preferPath = null) => {
        if (!base) return;
        try {
            const { data } = await api('GET', base);
            const list = Array.isArray(data) ? data : [];
            setFiles(list);
            if (!keepSelected && note && list.some((f) => f.path === note.path)) {
                openFile(note.path);
                return;
            }
            const target = preferPath || (keepSelected ? selected : null);
            if (target && list.some((f) => f.path === target)) {
                if (preferPath) {
                    setSelected(preferPath);
                }
                return;
            }
            if (list.length > 0) {
                // On a phone the list comes first: the note opens behind it.
                openFile(list[0].path, false);
            } else {
                setSelected(null);
                setContent('');
                setSavedContent('');
            }
        } catch (e) {
            setFiles([]);
            toast.error(humanError(e));
        }
    };

    useEffect(() => {
        if (open && base) {
            setFiles(null);
            setQuery('');
            setCreating(false);
            setConfirmDelete(false);
            setMobileEditor(false);
            loadList(false);
        }
    }, [open, base]); // eslint-disable-line react-hooks/exhaustive-deps

    // Opened from the thread: what was just written is selected, in sight.
    const shownNote = useRef(null);
    useEffect(() => {
        const area = editorRef.current;
        if (!open) {
            shownNote.current = null;
        } else if (area && note?.added && selected === note.path && !loadingFile && shownNote.current !== note) {
            shownNote.current = note;
            const added = note.added.trim();
            const at = content.indexOf(added);
            if (at >= 0 && added.length < content.trim().length) {
                area.focus();
                area.setSelectionRange(at, at + added.length);
                area.scrollTop = area.scrollHeight * (at / content.length) - area.clientHeight / 3;
            }
        }
    }, [open, note, selected, loadingFile, content]);

    const startCreating = (template = null) => {
        setCreating(true);
        setSelected(null);
        setConfirmDelete(false);
        setMobileEditor(true);
        setNewName(template ? template.label : '');
        setContent(template?.content || '');
        setSavedContent(template?.content || '');
        setTimeout(() => {
            if (template) {
                editorRef.current?.focus();
            } else {
                filenameInputRef.current?.focus();
                filenameInputRef.current?.select();
            }
        }, 25);
    };

    const save = async () => {
        if (saving) return false;
        // The person gives a name; the file behind it is ours.
        const file = newName.trim().replace(/\.md$/i, '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '');
        const target = creating ? `/memories/${file}.md` : selected;
        if (creating ? !file : !target) {
            toast.error('Donnez un nom à la note.');
            filenameInputRef.current?.focus();
            return false;
        }
        if (creating && files?.some((f) => f.path.toLowerCase() === target.toLowerCase() || humanMemoryTitle(f.name).toLowerCase() === humanMemoryTitle(`${file}.md`).toLowerCase())) {
            toast.error('Une note porte déjà ce nom. Choisissez un autre nom pour ne pas la remplacer.');
            filenameInputRef.current?.focus();
            return false;
        }
        setSaving(true);
        try {
            const { data } = await api('PUT', base, { path: target, content });
            toast.success('Mémoire enregistrée.');
            setCreating(false);
            setNewName('');
            setSelected(data.path);
            setSavedContent(content);
            await loadList(true, data.path);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        } finally {
            setSaving(false);
        }
    };
    const { ask, dialog: unsavedDialog } = useUnsavedGuard({ dirty: open && unsaved, save });

    const remove = async (path) => {
        if (!path || deleting) return;
        setDeleting(true);
        try {
            await api('DELETE', `${base}?path=${encodeURIComponent(path)}`);
            toast.success('Note supprimée.');
            setConfirmDelete(false);
            if (selected === path) {
                setSelected(null);
                setContent('');
                setSavedContent('');
                setMobileEditor(false);
            }
            await loadList(false);
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setDeleting(false);
        }
    };

    const copyContent = async () => {
        if (!content) return;
        try {
            await navigator.clipboard.writeText(content);
            setCopied(true);
            toast.success('Contenu copié.');
            setTimeout(() => setCopied(false), 1500);
        } catch {
            toast.error('Impossible de copier le texte.');
        }
    };

    const filteredFiles = useMemo(() => {
        if (!Array.isArray(files)) return [];
        const q = query.trim().toLowerCase();
        if (!q) return files;
        return files.filter((f) => {
            const hay = `${f.name || ''} ${humanMemoryTitle(f.name)} ${f.path || ''}`.toLowerCase();
            return hay.includes(q);
        });
    }, [files, query]);

    const selectedFile = useMemo(
        () => (Array.isArray(files) && selected ? files.find((f) => f.path === selected) || null : null),
        [files, selected],
    );

    const onEditorKeyDown = (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (isDirty || creating) {
                save();
            }
        }
    };

    return (
        <Dialog open={open} onOpenChange={(next) => (next ? onOpenChange(true) : ask(() => onOpenChange(false)))}>
            <DialogContent
                title="Mémoire de l'entreprise"
                description="Préférences durables retenues par l'assistant entre toutes vos conversations."
                flush
                headerClassName="shrink-0 border-b border-[var(--ds-border-divider)] px-5 py-3.5 pr-12"
                closeClassName="right-3.5 top-3.5"
                className="flex h-[min(660px,84dvh)] max-w-[920px] flex-col overflow-hidden"
            >
                {unsavedDialog}
                <div className="flex min-h-0 flex-1 overflow-hidden" data-testid="memory-dialog">
                    {/* Left Duet sidebar: search + new note + independently scrollable list */}
                    <aside
                        className={cn(
                            'flex w-full shrink-0 flex-col border-r border-[var(--ds-border-divider)] bg-[var(--ds-surface-sidebar)] sm:w-[260px]',
                            mobileEditor && 'hidden sm:flex',
                        )}
                    >
                        <div className="grid shrink-0 gap-2 p-3">
                            <div className="relative flex items-center">
                                <Search stroke={1.5} className="pointer-events-none absolute left-2.5 size-3.5 text-[var(--ds-text-muted)]" aria-hidden="true" />
                                <input
                                    type="text"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder="Rechercher une note…"
                                    aria-label="Rechercher une note"
                                    data-testid="memory-search"
                                    className="h-8 w-full rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] pl-8 pr-7 text-[13px] text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)]"
                                />
                                {query && (
                                    <button
                                        type="button"
                                        onClick={() => setQuery('')}
                                        aria-label="Effacer la recherche"
                                        className="absolute right-1.5 grid hit size-5 place-items-center rounded text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <X stroke={1.5} className="size-3.5" />
                                    </button>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => ask(() => startCreating())}
                                data-testid="memory-new"
                                className={cn(
                                    'flex hit h-8 w-full items-center gap-2 rounded-[var(--ds-radius-base)] px-2.5 text-left text-[13px] font-medium transition-colors duration-[var(--ds-dur-hover)]',
                                    creating
                                        ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                        : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <Plus stroke={1.5} className="size-4 shrink-0" />
                                <span>Nouvelle note</span>
                            </button>
                        </div>

                        <div className="chat-scroll min-h-0 flex-1 overflow-y-auto overscroll-contain px-2 pb-3">
                            {files === null ? (
                                <div className="flex justify-center py-8">
                                    <Loader2 stroke={1.5} className="size-4 animate-spin text-[var(--ds-text-muted)]" />
                                </div>
                            ) : files.length === 0 ? (
                                <p className="px-2.5 py-6 text-center text-xs leading-5 text-[var(--ds-text-muted)]">
                                    Aucune note mémorisée pour le moment.
                                </p>
                            ) : filteredFiles.length === 0 ? (
                                <p className="px-2.5 py-6 text-center text-xs leading-5 text-[var(--ds-text-muted)]">
                                    Aucune note trouvée pour « {query.trim()} ».
                                </p>
                            ) : (
                                <div className="grid gap-0.5">
                                    <p className="px-2.5 pb-1 pt-0.5 text-[12px] font-medium text-[var(--ds-text-muted)]">
                                        {filteredFiles.length} note{filteredFiles.length > 1 ? 's' : ''}
                                    </p>
                                    {filteredFiles.map((f) => {
                                        const active = selected === f.path && !creating;
                                        return (
                                            <button
                                                key={f.path}
                                                type="button"
                                                onClick={() => (active ? setMobileEditor(true) : ask(() => openFile(f.path)))}
                                                className={cn(
                                                    'flex w-full items-center gap-2 rounded-[var(--ds-radius-base)] px-2.5 py-2 text-left transition-colors duration-[var(--ds-dur-hover)]',
                                                    active
                                                        ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                                        : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                )}
                                            >
                                                <FileText stroke={1.5} className={cn('size-4 shrink-0', active ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]')} />
                                                <span className="min-w-0 flex-1">
                                                    <span className={cn('block truncate text-[13px] leading-snug', active ? 'font-medium' : 'font-normal')}>
                                                        {humanMemoryTitle(f.name)}
                                                    </span>
                                                    {f.preview && (
                                                        <span className="block truncate text-[12px] leading-4 text-[var(--ds-text-muted)]">
                                                            {f.preview.replace(/[#*_>`\s]+/g, ' ').trim()}
                                                        </span>
                                                    )}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    </aside>

                    {/* Right clean Duet editor pane: fixed top bar, full-bleed scrollable editor, always-visible footer */}
                    <section
                        className={cn(
                            'flex min-h-0 min-w-0 flex-1 flex-col bg-[var(--ds-surface-popover)]',
                            !mobileEditor && 'hidden sm:flex',
                        )}
                    >
                        {creating ? (
                            <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-[var(--ds-border-divider)] px-5 py-3">
                                <IconButton
                                    size="sm"
                                    label="Retour à la liste"
                                    onClick={() => ask(() => { setCreating(false); setMobileEditor(false); })}
                                    className="sm:hidden"
                                >
                                    <ArrowLeft stroke={1.5} />
                                </IconButton>
                                <Input
                                    ref={filenameInputRef}
                                    value={newName}
                                    onChange={(e) => setNewName(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            editorRef.current?.focus();
                                        }
                                    }}
                                    placeholder="Nom de la note"
                                    aria-label="Nom de la note"
                                    className="h-8 min-w-[160px] max-w-[260px] flex-1 text-[13px]"
                                    data-testid="memory-filename"
                                />
                                <div className="ml-auto flex flex-wrap items-center gap-1">
                                    {MEMORY_TEMPLATES.map((tpl) => (
                                        <button
                                            key={tpl.filename}
                                            type="button"
                                            onClick={() => ask(() => startCreating(tpl))}
                                            className="rounded-full bg-[var(--ds-fill-secondary)] px-2.5 py-1 text-[12px] font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-secondary-hover)] hover:text-[var(--ds-text-primary)]"
                                        >
                                            {tpl.label}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        ) : selected ? (
                            <div className="flex h-13 shrink-0 items-center justify-between gap-3 border-b border-[var(--ds-border-divider)] px-5">
                                <div className="flex min-w-0 items-center gap-2">
                                    <IconButton
                                        size="sm"
                                        label="Retour à la liste"
                                        onClick={() => setMobileEditor(false)}
                                        className="sm:hidden"
                                    >
                                        <ArrowLeft stroke={1.5} />
                                    </IconButton>
                                    <div className="min-w-0">
                                        <h3 className="truncate text-[14.5px] font-semibold leading-tight text-[var(--ds-text-primary)]">
                                            {humanMemoryTitle(selectedFile?.name || selected.split('/').pop())}
                                        </h3>
                                        {selectedFile?.updated_at && (
                                            <p className="truncate text-[12px] leading-4 text-[var(--ds-text-muted)]">
                                                Modifiée le {dateOf(selectedFile.updated_at)}
                                            </p>
                                        )}
                                    </div>
                                </div>
                                <div className="flex shrink-0 items-center gap-1">
                                    {confirmDelete ? (
                                        <div className="flex items-center gap-1.5">
                                            <Button
                                                size="xs"
                                                variant="secondary"
                                                disabled={deleting}
                                                onClick={() => setConfirmDelete(false)}
                                            >
                                                Annuler
                                            </Button>
                                            <Button
                                                size="xs"
                                                variant="danger"
                                                busy={deleting}
                                                onClick={() => remove(selected)}
                                                data-testid="memory-delete-confirm"
                                            >
                                                Supprimer
                                            </Button>
                                        </div>
                                    ) : (
                                        <>
                                            <IconButton size="sm" tooltip="bottom" label="Copier le contenu" onClick={copyContent}>
                                                {copied ? <Check stroke={1.5} className="text-[var(--ds-green)]" /> : <Copy stroke={1.5} />}
                                            </IconButton>
                                            <IconButton
                                                size="sm"
                                                tooltip="bottom"
                                                label="Supprimer cette note"
                                                onClick={() => setConfirmDelete(true)}
                                                data-testid="memory-delete"
                                                className="text-[var(--ds-text-secondary)] hover:bg-[var(--ds-danger-bg)] hover:text-[var(--ds-danger)]"
                                            >
                                                <Trash2 stroke={1.5} />
                                            </IconButton>
                                        </>
                                    )}
                                </div>
                            </div>
                        ) : null}

                        {creating || selected ? (
                            <>
                                <div className="min-h-0 flex-1 overflow-hidden">
                                    {loadingFile ? (
                                        <div className="flex h-full items-center justify-center">
                                            <Loader2 stroke={1.5} className="size-5 animate-spin text-[var(--ds-text-muted)]" />
                                        </div>
                                    ) : (
                                        <textarea
                                            ref={editorRef}
                                            value={content}
                                            onChange={(e) => setContent(e.target.value)}
                                            onKeyDown={onEditorKeyDown}
                                            placeholder="Ex. : Nous tutoyons toujours nos apprenants. Palette bleu nuit et or. Voix off chaleureuse et posée."
                                            className="chat-scroll size-full resize-none bg-transparent px-5 py-4 text-[14.5px] leading-7 text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none"
                                            data-testid="memory-content"
                                        />
                                    )}
                                </div>

                                <div className="flex h-13 shrink-0 items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] px-5">
                                    <span className="flex min-w-0 items-center gap-2 text-xs text-[var(--ds-text-muted)]">
                                        {isDirty ? (
                                            <>
                                                <span className="size-1.5 shrink-0 rounded-full bg-[var(--ds-brand)]" aria-hidden="true" />
                                                <span className="truncate">Modifications non enregistrées</span>
                                            </>
                                        ) : (
                                            <>
                                                <span className="truncate">Enregistré</span>
                                                <Keys keys={keysOf('Ctrl', 'S')} />
                                            </>
                                        )}
                                    </span>
                                    <div className="flex shrink-0 items-center gap-2">
                                        {creating ? (
                                            <Button
                                                size="sm"
                                                variant="secondary"
                                                disabled={saving}
                                                onClick={() => ask(() => {
                                                    setCreating(false);
                                                    if (files?.length > 0) {
                                                        openFile(files[0].path);
                                                    } else {
                                                        setMobileEditor(false);
                                                    }
                                                })}
                                            >
                                                Annuler
                                            </Button>
                                        ) : isDirty ? (
                                            <Button
                                                size="sm"
                                                variant="secondary"
                                                disabled={saving}
                                                onClick={() => setContent(savedContent)}
                                            >
                                                Rétablir
                                            </Button>
                                        ) : null}
                                        <Button
                                            size="sm"
                                            variant="primary"
                                            busy={saving}
                                            disabled={!creating && !isDirty}
                                            onClick={save}
                                            data-testid="memory-save"
                                        >
                                            {creating ? 'Créer la note' : 'Enregistrer'}
                                        </Button>
                                    </div>
                                </div>
                            </>
                        ) : (
                            <div className="flex flex-1 flex-col items-center justify-center gap-4 p-8 text-center">
                                <span className="grid size-11 place-items-center rounded-[var(--ds-radius-card)] bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)]">
                                    <Brain stroke={1.5} className="size-5" />
                                </span>
                                <div className="grid max-w-sm gap-1">
                                    <p className="text-[15px] font-semibold text-[var(--ds-text-primary)]">
                                        Guidez l&apos;assistant sur votre entreprise
                                    </p>
                                    <p className="text-[13px] leading-relaxed text-[var(--ds-text-secondary)]">
                                        Ajoutez votre ton éditorial, vos règles vidéo ou votre vocabulaire métier pour qu&apos;il les applique automatiquement.
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center justify-center gap-2">
                                    {MEMORY_TEMPLATES.map((tpl) => (
                                        <button
                                            key={tpl.filename}
                                            type="button"
                                            onClick={() => ask(() => startCreating(tpl))}
                                            className="inline-flex items-center gap-1.5 rounded-full bg-[var(--ds-surface-2)] px-3.5 py-1.5 text-xs font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                        >
                                            <Plus stroke={1.5} className="size-3.5 text-[var(--ds-text-secondary)]" />
                                            {tpl.label}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </section>
                </div>
            </DialogContent>
        </Dialog>
    );
}

const KEYBOARD_SHORTCUTS = () => [
    { label: 'Rechercher partout', keys: keysOf('Ctrl', 'K') },
    { label: 'Nouvelle conversation', keys: keysOf('Ctrl', 'Maj', 'O') },
    { label: 'Afficher / masquer la barre latérale', keys: keysOf('Ctrl', 'B') },
    { label: 'Raccourcis clavier', keys: keysOf('Ctrl', '/') },
    { label: 'Envoyer le message', keys: ['↵'] },
    { label: 'Nouvelle ligne', keys: keysOf('Maj', '↵') },
    { label: 'Éditer le dernier message (champ vide)', keys: ['↑'] },
    { label: 'Enregistrer (Mémoire ou Canevas)', keys: keysOf('Ctrl', 'S') },
    { label: 'Fermer un menu, une image ou le canevas', keys: ['Échap'] },
    { label: 'Finir la dictée ou l’appel', keys: ['Échap'] },
    { label: 'Arrêter une réponse', keys: ['Échap', 'Échap'] },
];

/** Claude Duet C8 Keyboard Shortcuts Modal (Ctrl+/ / ⌘/). */
export function ShortcutsDialog({ open, onOpenChange }) {
    const items = useMemo(() => KEYBOARD_SHORTCUTS(), []);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title="Raccourcis clavier" className="max-w-[500px]">
                <ul data-testid="shortcuts-dialog" className="divide-y divide-[var(--ds-border-divider)]">
                    {items.map((item) => (
                        <li key={item.label} className="flex items-center justify-between gap-4 py-2.5 first:pt-0.5 last:pb-0.5">
                            <span className="text-[13.5px] text-[var(--ds-text-primary)]">{item.label}</span>
                            <Keys keys={item.keys} className="text-[var(--ds-text-secondary)]" />
                        </li>
                    ))}
                </ul>
            </DialogContent>
        </Dialog>
    );
}
