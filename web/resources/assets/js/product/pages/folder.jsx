import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { IconBrain as Brain, IconCheck as Check, IconChevronDown as ChevronDown, IconFileText as FileText, IconFiles as Files, IconFolder as Folder, IconFolderPlus as FolderPlus, IconLock as Lock, IconDots as MoreHorizontal, IconPencil as Pencil, IconPin as Pin, IconPinnedOff as PinOff, IconSearch as Search, IconTrash as Trash2 } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { Forbidden, Loading, PageHeader } from '../common';
import { api, canSeeTeams, cn, humanError, upload, useResource } from '../lib';
import { THREAD_DRAG_MIME, ThreadMenu, UnfoldSidebar, useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { ChatHeader } from '../ui/chat-primitives';
import { Dialog, DialogContent } from '../ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Textarea } from '../ui/input';
import { Composer, usesVideoFormat, inferFileKind, readFilePreviewLines, useModels } from './chat';
import { useVoice } from './VoiceMode.jsx';

function formatRelativeDate(iso) {
    if (!iso) {
        return '';
    }
    const ts = new Date(iso).getTime();
    if (!Number.isFinite(ts)) {
        return '';
    }
    const diffMs = Date.now() - ts;
    const mins = Math.max(1, Math.floor(diffMs / 60_000));
    if (mins < 60) {
        return mins === 1 ? __('1 min ago') : __(':n min ago', { n: mins });
    }
    const hours = Math.floor(mins / 60);
    if (hours < 24) {
        return hours === 1 ? __('1 hr ago') : __(':n hrs ago', { n: hours });
    }
    const days = Math.floor(hours / 24);
    if (days < 8) {
        return days === 1 ? __('Yesterday') : __(':n days ago', { n: days });
    }
    const lang = document.documentElement.lang || 'fr';
    return new Date(ts).toLocaleDateString(lang, { day: 'numeric', month: 'short' });
}

function InstructionsDialog({ open, onOpenChange, folder, workspaceId, onSaved }) {
    const [instructions, setInstructions] = useState('');
    const [description, setDescription] = useState('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open && folder) {
            setInstructions(folder.instructions || '');
            setDescription(folder.description || '');
        }
    }, [open, folder]);

    const save = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            await api('PATCH', `/api/workspaces/${workspaceId}/conversation-folders/${folder.id}`, {
                description,
                instructions,
            });
            await onSaved();
            onOpenChange(false);
            toast.success(__('Folder instructions saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('Folder instructions')} className="max-w-xl">
                <form className="grid gap-4" onSubmit={save}>
                    <div className="grid gap-1.5">
                        <label htmlFor="folder-desc" className="text-xs font-medium text-[var(--ds-text-secondary)]">
                            {__('Short description')}
                        </label>
                        <Input
                            id="folder-desc"
                            value={description}
                            maxLength={500}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder={__('Ex. Onboarding sales team Q1 — CRM & scripts')}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <label htmlFor="folder-instructions" className="text-xs font-medium text-[var(--ds-text-secondary)]">
                            {__('Custom instructions applied to every chat in this folder')}
                        </label>
                        <Textarea
                            id="folder-instructions"
                            rows={7}
                            value={instructions}
                            maxLength={8000}
                            onChange={(e) => setInstructions(e.target.value)}
                            placeholder={__('Ex. Always speak to beginners, keep videos under 90s, cite our internal SOPs first…')}
                        />
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)} disabled={busy}>
                            {__('Cancel')}
                        </Button>
                        <Button type="submit" size="sm" busy={busy}>
                            {__('Save')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function ContextDialog({ open, onOpenChange, folder, workspaceId, kbItems, onSaved }) {
    const [selected, setSelected] = useState([]);
    const [query, setQuery] = useState('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open && folder) {
            setSelected(Array.isArray(folder.kb_item_ids) ? folder.kb_item_ids : []);
            setQuery('');
        }
    }, [open, folder]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q) {
            return kbItems;
        }
        return kbItems.filter((item) => (item.title || '').toLowerCase().includes(q));
    }, [kbItems, query]);

    const toggle = (id) => {
        setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const save = async () => {
        setBusy(true);
        try {
            await api('PATCH', `/api/workspaces/${workspaceId}/conversation-folders/${folder.id}`, {
                kb_item_ids: selected,
            });
            await onSaved();
            onOpenChange(false);
            toast.success(__('Folder context updated.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('Folder context')} className="max-w-lg">
                <div className="grid gap-3">
                    <p className="text-xs text-[var(--ds-text-secondary)]">
                        {__('Attach Knowledge Base documents or SOPs: every conversation in this folder will automatically receive them as reference context.')}
                    </p>
                    <Input
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={__('Filter documents and SOPs…')}
                        aria-label={__('Filter documents and SOPs…')}
                    />
                    <div className="chat-scroll max-h-72 divide-y divide-[var(--ds-border-divider)] overflow-y-auto rounded-xl border border-[var(--ds-border-divider)]">
                        {filtered.length === 0 ? (
                            <p className="px-3 py-6 text-center text-xs text-[var(--ds-text-muted)]">
                                {__('No Knowledge Base document found.')}
                            </p>
                        ) : filtered.map((item) => {
                            const checked = selected.includes(item.id);
                            return (
                                <button
                                    key={item.id}
                                    type="button"
                                    onClick={() => toggle(item.id)}
                                    className="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <span
                                        className={cn(
                                            'grid size-4 shrink-0 place-items-center rounded border transition-colors',
                                            checked ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)]',
                                        )}
                                    >
                                        {checked && <Check className="size-3" />}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-[var(--ds-text-primary)]">{item.title}</span>
                                        <span className="block truncate text-xs text-[var(--ds-text-muted)]">
                                            {item.kind === 'sop' ? __('SOP') : item.kind}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="flex items-center justify-between gap-2 pt-1">
                        <span className="text-xs text-[var(--ds-text-muted)]">
                            {selected.length === 0
                                ? __('No document selected')
                                : selected.length === 1
                                    ? __('1 document attached')
                                    : __(':n documents attached', { n: selected.length })}
                        </span>
                        <div className="flex gap-2">
                            <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)} disabled={busy}>
                                {__('Cancel')}
                            </Button>
                            <Button type="button" size="sm" busy={busy} onClick={save}>
                                {__('Save')}
                            </Button>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

export function FolderPage() {
    const { role } = useSession();
    if (!canSeeTeams(role)) {
        return (
            <div className="mx-auto w-full max-w-4xl px-4 py-6 sm:px-6 lg:py-8">
                <PageHeader title={__('Folders')} />
                <Forbidden />
            </div>
        );
    }
    return <FolderPageInner />;
}

function FolderPageInner() {
    const { folderId } = useParams();
    const navigate = useNavigate();
    const { workspace, user } = useSession();
    const { threads, folders, loaded, reload, removeFolder, openSearch, openMemory } = useConversations();
    const voiceSession = useVoice();
    const models = useModels(workspace);

    const [text, setText] = useState('');
    const [creationMode, setCreationMode] = useState(() => user?.preferences?.default_creation_mode || null);
    const [executionTarget, setExecutionTarget] = useState('workstation');
    const [aspectRatio, setAspectRatio] = useState(null);
    const [targetDurationS, setTargetDurationS] = useState(null);
    const [filmQuality, setFilmQuality] = useState('standard');
    const [model, setModel] = useState(null);
    const [effort, setEffort] = useState(null);
    const [files, setFiles] = useState([]);
    const [zoomFile, setZoomFile] = useState(null);
    const [sending, setSending] = useState(false);
    const [dropActive, setDropActive] = useState(false);
    const [instructionsOpen, setInstructionsOpen] = useState(false);
    const [contextOpen, setContextOpen] = useState(false);
    const [renaming, setRenaming] = useState(false);
    const [renameValue, setRenameValue] = useState('');
    const [creatingFolder, setCreatingFolder] = useState(false);
    const [newFolderName, setNewFolderName] = useState('');
    const [busyAction, setBusyAction] = useState(false);
    const composerRef = useRef(null);

    useEffect(() => {
        if (models?.length && !model) {
            setModel(models[0].key);
            setEffort(models[0].default_effort || null);
        }
    }, [models, model]);

    const kbResource = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/knowledge`),
        workspace.id,
    );
    const kbItems = Array.isArray(kbResource.data?.data?.items) ? kbResource.data.data.items : [];

    const folder = useMemo(
        () => folders.find((f) => f.id === folderId) || null,
        [folders, folderId],
    );

    const folderThreads = useMemo(
        () => threads
            .filter((t) => t.folder_id === folderId)
            .sort((a, b) => {
                if (Boolean(a.pinned) !== Boolean(b.pinned)) {
                    return a.pinned ? -1 : 1;
                }
                return new Date(b.updated_at || b.created_at || 0).getTime() - new Date(a.updated_at || a.created_at || 0).getTime();
            }),
        [threads, folderId],
    );

    const linkedKbItems = useMemo(() => {
        const ids = Array.isArray(folder?.kb_item_ids) ? folder.kb_item_ids : [];
        if (ids.length === 0) {
            return [];
        }
        const byId = new Map(kbItems.map((i) => [i.id, i]));
        return ids.map((id) => byId.get(id)).filter(Boolean);
    }, [folder, kbItems]);

    if (!loaded) {
        return <div className="p-8 max-lg:pt-16"><Loading /></div>;
    }

    if (!folder) {
        return (
            <div className="flex h-full flex-col items-center justify-center gap-3 p-8 text-center">
                <Folder className="size-10 text-[var(--ds-text-muted)]" />
                <p className="text-base font-medium text-[var(--ds-text-primary)]">{__('Folder not found.')}</p>
                <Button variant="outline" size="sm" onClick={() => navigate('/app/chat')}>
                    {__('Back to chat')}
                </Button>
            </div>
        );
    }

    const addFiles = (list) => {
        for (const file of list.slice(0, 10)) {
            if (file.size > 95 * 1024 * 1024) {
                toast.error(__(':name is too large: 95 MB at most.', { name: file.name }));
                continue;
            }
            const key = `${file.name}-${file.size}-${Math.random()}`;
            const kind = inferFileKind(file);
            const preview = kind === 'image' ? URL.createObjectURL(file) : null;
            setFiles((now) => [...now, { key, rawFile: file, name: file.name, kind, mime_type: file.type, size: file.size, preview, previewLines: [], uploading: false }]);
            readFilePreviewLines(file).then((lines) => {
                if (lines.length > 0) {
                    setFiles((now) => now.map((f) => (f.key === key ? { ...f, previewLines: lines } : f)));
                }
            });
        }
    };

    const removeFile = (key) => {
        setFiles((now) => {
            const target = now.find((f) => f.key === key);
            if (target?.preview) {
                URL.revokeObjectURL(target.preview);
            }
            return now.filter((f) => f.key !== key);
        });
    };

    const startSessionInFolder = async () => {
        const trimmed = text.trim();
        if ((!trimmed && files.length === 0) || sending) {
            return;
        }
        setSending(true);
        try {
            const offered = models?.find((m) => m.key === model) || models?.[0];
            const chosenEffort = offered && (offered.efforts?.includes(effort) ? effort : offered.default_effort);
            const payload = {
                folder_id: folder.id,
                ...(offered?.key ? { model: offered.key } : {}),
                ...(chosenEffort ? { effort: chosenEffort } : {}),
                ...(creationMode ? { creation_mode: creationMode } : {}),
                ...(creationMode === 'tutorial' ? { execution_target: executionTarget } : {}),
                ...(aspectRatio && usesVideoFormat(creationMode) ? { aspect_ratio: aspectRatio } : {}),
                ...(targetDurationS && usesVideoFormat(creationMode) ? { target_duration_s: targetDurationS } : {}),
                ...(usesVideoFormat(creationMode) ? { film_quality: filmQuality } : {}),
            };
            const thread = await api('POST', `/api/workspaces/${workspace.id}/conversations`, payload);
            const threadPath = `/api/workspaces/${workspace.id}/conversations/${thread.id}`;

            const uploadedIds = [];
            for (const f of files) {
                if (!f.rawFile) {
                    continue;
                }
                const form = new FormData();
                form.append('file', f.rawFile, f.name);
                const stored = await upload(`${threadPath}/files`, form);
                if (stored?.id) {
                    uploadedIds.push(stored.id);
                }
            }

            await api('POST', `${threadPath}/messages`, {
                text: trimmed,
                ...(offered?.key ? { model: offered.key } : {}),
                ...(chosenEffort ? { effort: chosenEffort } : {}),
                ...(creationMode ? { creation_mode: creationMode } : {}),
                ...(creationMode === 'tutorial' ? { execution_target: executionTarget } : {}),
                ...(aspectRatio && usesVideoFormat(creationMode) ? { aspect_ratio: aspectRatio } : {}),
                ...(targetDurationS && usesVideoFormat(creationMode) ? { target_duration_s: targetDurationS } : {}),
                ...(usesVideoFormat(creationMode) ? { film_quality: filmQuality } : {}),
                ...(uploadedIds.length > 0 ? { files: uploadedIds } : {}),
            });
            setText('');
            files.forEach((f) => f.preview && URL.revokeObjectURL(f.preview));
            setFiles([]);
            await reload();
            navigate(`/app/chat/${thread.id}`);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSending(false);
        }
    };

    const startVoiceInFolder = async () => {
        if (sending) {
            return;
        }
        setSending(true);
        try {
            const offered = models?.find((m) => m.key === model) || models?.[0];
            const thread = await api('POST', `/api/workspaces/${workspace.id}/conversations`, {
                folder_id: folder.id,
                ...(offered?.key ? { model: offered.key } : {}),
                ...(creationMode ? { creation_mode: creationMode } : {}),
            });
            const threadPath = `/api/workspaces/${workspace.id}/conversations/${thread.id}`;
            await reload();
            navigate(`/app/chat/${thread.id}`);
            voiceSession?.start({ id: thread.id, path: threadPath, title: folder.name });
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSending(false);
        }
    };

    const handleThreadDrop = async (e) => {
        const threadId = e.dataTransfer?.getData(THREAD_DRAG_MIME);
        if (!threadId) {
            return;
        }
        e.preventDefault();
        setDropActive(false);
        const existing = threads.find((t) => t.id === threadId);
        if (existing?.folder_id === folder.id) {
            return;
        }
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/conversations/${threadId}`, { folder_id: folder.id });
            await reload();
            toast.success(__('Conversation moved to ":name".', { name: folder.name }));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const togglePin = async () => {
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/conversation-folders/${folder.id}`, {
                pinned: !folder.pinned,
            });
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const submitRename = async (e) => {
        e.preventDefault();
        if (!renameValue.trim()) {
            return;
        }
        setBusyAction(true);
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/conversation-folders/${folder.id}`, {
                name: renameValue.trim(),
            });
            await reload();
            setRenaming(false);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyAction(false);
        }
    };

    const submitNewFolder = async (e) => {
        e.preventDefault();
        if (!newFolderName.trim()) {
            return;
        }
        setBusyAction(true);
        try {
            const created = await api('POST', `/api/workspaces/${workspace.id}/conversation-folders`, {
                name: newFolderName.trim(),
            });
            await reload();
            setCreatingFolder(false);
            setNewFolderName('');
            navigate(`/app/chat/folders/${created.id}`);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyAction(false);
        }
    };

    const prefillOrchestrate = () => {
        setText(__('Help me organize and produce the full training plan for ":name": propose the right mix of tutorials, SOPs, 2D videos or courses, then let us execute step by step.', { name: folder.name }));
        window.requestAnimationFrame(() => composerRef.current?.focus());
    };

    return (
        <div
            className={cn(
                'relative flex h-full min-h-0 flex-col bg-[var(--ds-surface-1)] transition-colors',
                dropActive && 'ring-2 ring-inset ring-[var(--ds-brand)]/50 bg-[var(--ds-brand)]/[0.02]',
            )}
            data-testid="folder-workspace-page"
            onDragOver={(e) => {
                if (e.dataTransfer?.types?.includes(THREAD_DRAG_MIME)) {
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'move';
                    setDropActive(true);
                }
            }}
            onDragLeave={(e) => {
                if (!e.currentTarget.contains(e.relatedTarget)) {
                    setDropActive(false);
                }
            }}
            onDrop={handleThreadDrop}
        >
            {/* Floating 48px breadcrumb header with 76px progressive feather (zero hard border-b) */}
            <ChatHeader
                page
                left={(
                    <div className="flex min-w-0 items-center gap-1.5 text-sm">
                        <UnfoldSidebar />
                        <span className="text-[var(--ds-text-muted)]">{__('Folders')}</span>
                        <span className="text-[var(--ds-text-muted)]/72">/</span>
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                className="inline-flex h-8 max-w-[260px] items-center gap-1 rounded-lg px-2 font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                data-testid="folder-switcher"
                            >
                                <span className="truncate">{folder.name}</span>
                                <ChevronDown className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" stroke={1.5} />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start" className="w-60">
                                <DropdownMenuLabel>{__('Folders')}</DropdownMenuLabel>
                                {folders.map((f) => (
                                    <DropdownMenuItem key={f.id} onSelect={() => navigate(`/app/chat/folders/${f.id}`)}>
                                        <Folder className="size-4 text-[var(--ds-text-muted)]" stroke={1.5} />
                                        <span className="truncate">{f.name}</span>
                                        {f.id === folder.id && <Check className="ml-auto size-3.5 text-[var(--ds-brand)]" stroke={1.5} />}
                                    </DropdownMenuItem>
                                ))}
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onSelect={() => { setNewFolderName(''); setCreatingFolder(true); }}>
                                    <FolderPlus stroke={1.5} />{__('New folder')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => { setRenameValue(folder.name); setRenaming(true); }}>
                                    <Pencil stroke={1.5} />{__('Rename')}
                                </DropdownMenuItem>
                                <DropdownMenuItem destructive onSelect={() => removeFolder(folder)}>
                                    <Trash2 stroke={1.5} />{__('Delete the folder')}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                )}
                right={(
                    <>
                        <IconButton size="sm" label={__('Search')} onClick={openSearch}>
                            <Search stroke={1.5} />
                        </IconButton>
                        <IconButton
                            size="sm"
                            label={folder.pinned ? __('Unpin') : __('Pin to the top')}
                            onClick={togglePin}
                            data-testid="folder-pin-btn"
                        >
                            {folder.pinned ? <PinOff className="text-[var(--ds-brand)]" stroke={1.5} /> : <Pin stroke={1.5} />}
                        </IconButton>
                    </>
                )}
            />

            {/* 2-column Claude-inspired Folder Workspace with FULL Creator Composer */}
            <div className="chat-scroll min-h-0 flex-1 overflow-y-auto">
                <div className="mx-auto grid w-full max-w-[1060px] grid-cols-1 gap-10 px-5 py-8 sm:px-8 lg:grid-cols-[minmax(0,1fr)_300px] lg:py-12">
                    {/* Main column: Title, Full Creator Composer, Recent threads */}
                    <div className="min-w-0">
                        <div className="mb-6">
                            <h1
                                style={{ fontFamily: 'var(--font-editorial)' }}
                                className="text-[30px] font-normal leading-tight tracking-tight text-[var(--ds-text-primary)] sm:text-[34px]"
                                data-testid="folder-title"
                            >
                                {folder.name}
                            </h1>
                            {folder.description && (
                                <p className="mt-1.5 text-sm text-[var(--ds-text-secondary)]">{folder.description}</p>
                            )}
                        </div>

                        <Composer
                            textareaRef={composerRef}
                            text={text}
                            setText={setText}
                            onSend={startSessionInFolder}
                            sending={sending}
                            models={models}
                            model={model}
                            effort={effort}
                            setModel={(nextModel, nextEffort) => {
                                setModel(nextModel);
                                setEffort(nextEffort || null);
                            }}
                            creationMode={creationMode}
                            setCreationMode={setCreationMode}
                            executionTarget={executionTarget}
                            setExecutionTarget={setExecutionTarget}
                            aspectRatio={aspectRatio}
                            setAspectRatio={setAspectRatio}
                            targetDurationS={targetDurationS}
                            setTargetDurationS={setTargetDurationS}
                            filmQuality={filmQuality}
                            setFilmQuality={setFilmQuality}
                            workspace={workspace}
                            files={files}
                            onFiles={addFiles}
                            onRemoveFile={removeFile}
                            onZoomFile={setZoomFile}
                            onVoice={startVoiceInFolder}
                            placeholderOverride={__('New session in :name', { name: folder.name })}
                        />

                        {(linkedKbItems.length > 0 || folder.instructions) && (
                            <div className="mt-2.5 flex items-center justify-end gap-3 px-1 text-xs text-[var(--ds-text-muted)]">
                                {linkedKbItems.length > 0 && (
                                    <span>
                                        {linkedKbItems.length === 1
                                            ? __('1 context doc')
                                            : __(':n context docs', { n: linkedKbItems.length })}
                                    </span>
                                )}
                                {folder.instructions && <span>· {__('Instructions active')}</span>}
                            </div>
                        )}

                        {/* Recent threads inside this folder */}
                        <section className="mt-10" aria-label={__('Recent')}>
                            <div className="mb-2 flex items-center justify-between">
                                <h2 className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Recent')}</h2>
                                {folderThreads.length > 0 && (
                                    <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{folderThreads.length}</span>
                                )}
                            </div>

                            {folderThreads.length === 0 ? (
                                <div className="rounded-xl border border-[var(--ds-border-divider)] px-5 py-8 text-center">
                                    <p className="text-sm text-[var(--ds-text-secondary)]">
                                        {__('No session in this folder yet.')}
                                    </p>
                                    <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                                        {__('Write your request above to start a conversation directly in this folder.')}
                                    </p>
                                </div>
                            ) : (
                                <div className="divide-y divide-[var(--ds-border-divider)] border-t border-[var(--ds-border-divider)]" data-testid="folder-threads-list">
                                    {folderThreads.map((thread) => (
                                        <div key={thread.id} className="group/row relative -mx-2.5 flex items-center gap-3 rounded-lg px-2.5 py-3 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/50">
                                            <Link
                                                to={`/app/chat/${thread.id}`}
                                                className="flex min-w-0 flex-1 items-center justify-between gap-4"
                                            >
                                                <span className="flex min-w-0 items-center gap-2">
                                                    {thread.pinned && <Pin className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />}
                                                    <span className="truncate text-[14.5px] font-medium text-[var(--ds-text-primary)]">
                                                        {thread.title || __('New conversation')}
                                                    </span>
                                                </span>
                                                <span className="shrink-0 text-xs text-[var(--ds-text-muted)]">
                                                    {formatRelativeDate(thread.updated_at || thread.created_at)}
                                                </span>
                                            </Link>
                                            <ThreadMenu
                                                thread={thread}
                                                align="end"
                                                trigger={(
                                                    <DropdownMenuTrigger
                                                        aria-label={__('Conversation actions')}
                                                        className="grid size-7 shrink-0 place-items-center rounded-md text-[var(--ds-text-muted)] opacity-0 transition-opacity hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)] group-hover/row:opacity-100 data-[state=open]:opacity-100 [&_svg]:size-4"
                                                    >
                                                        <MoreHorizontal />
                                                    </DropdownMenuTrigger>
                                                )}
                                            />
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>
                    </div>

                    {/* Right rail: Orchestrator card + Instructions / Context / Memory */}
                    <aside className="flex flex-col gap-6 lg:pt-14">
                        <div className="rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-0)] p-5 shadow-[var(--ds-shadow-card-flat)]">
                            <div className="flex flex-wrap items-center gap-2">
                                <h2 className="text-[14.5px] font-semibold leading-snug text-[var(--ds-text-primary)]">
                                    {__('Orchestrate this folder')}
                                </h2>
                                <span className="rounded-full bg-[var(--ds-tint-blue-bg)] px-2 py-0.5 text-[12px] font-medium text-[var(--ds-tint-blue-fg)]">
                                    {__('New')}
                                </span>
                            </div>
                            <p className="mt-2 text-[13px] leading-relaxed text-[var(--ds-text-secondary)]">
                                {__('Let the agent break your goal into tutorials, SOPs, 2D videos or courses inside this folder.')}
                            </p>
                            <Button
                                type="button"
                                size="sm"
                                className="mt-4"
                                onClick={prefillOrchestrate}
                                data-testid="folder-orchestrate-btn"
                            >
                                {__('Start')}
                            </Button>
                        </div>

                        <div className="divide-y divide-[var(--ds-border-divider)] border-b border-[var(--ds-border-divider)]">
                            <div className="py-3.5">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-2.5 text-sm text-[var(--ds-text-primary)]">
                                        <FileText className="size-4 text-[var(--ds-text-muted)]" />
                                        <span>{__('Instructions')}</span>
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setInstructionsOpen(true)}
                                        data-testid="folder-instructions-btn"
                                        className="rounded-md px-2 py-1 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        {folder.instructions ? __('Edit') : __('Add')}
                                    </button>
                                </div>
                                {folder.instructions && (
                                    <p className="mt-1.5 line-clamp-2 pl-6 text-xs text-[var(--ds-text-muted)]">
                                        {folder.instructions}
                                    </p>
                                )}
                            </div>

                            <div className="py-3.5">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-2.5 text-sm text-[var(--ds-text-primary)]">
                                        <Files className="size-4 text-[var(--ds-text-muted)]" />
                                        <span>{__('Context')}</span>
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setContextOpen(true)}
                                        data-testid="folder-context-btn"
                                        className="rounded-md px-2 py-1 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        {linkedKbItems.length > 0 ? __('Edit') : __('Add')}
                                    </button>
                                </div>
                                {linkedKbItems.length > 0 && (
                                    <div className="mt-2 flex flex-wrap gap-1.5 pl-6">
                                        {linkedKbItems.slice(0, 4).map((item) => (
                                            <span
                                                key={item.id}
                                                className="inline-flex max-w-full items-center rounded-md bg-[var(--ds-fill-ghost-hover)] px-2 py-0.5 text-[12px] text-[var(--ds-text-secondary)]"
                                            >
                                                <span className="truncate">{item.title}</span>
                                            </span>
                                        ))}
                                        {linkedKbItems.length > 4 && (
                                            <span className="text-[12px] text-[var(--ds-text-muted)]">+{linkedKbItems.length - 4}</span>
                                        )}
                                    </div>
                                )}
                            </div>

                            <div className="flex items-center justify-between gap-2 py-3.5">
                                <span className="flex items-center gap-2.5 text-sm text-[var(--ds-text-primary)]">
                                    <Brain className="size-4 text-[var(--ds-text-muted)]" />
                                    <span>{__('Memory')}</span>
                                </span>
                                <button
                                    type="button"
                                    onClick={openMemory}
                                    data-testid="folder-memory-btn"
                                    className="rounded-md px-2 py-1 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    {__('See')}
                                </button>
                            </div>
                        </div>

                        <p className="flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                            <Lock className="size-3.5" />
                            <span>{__('Private')}</span>
                        </p>
                    </aside>
                </div>
            </div>

            {zoomFile && (
                <button
                    type="button"
                    className="fixed inset-0 z-50 grid place-items-center bg-[var(--ds-scrim)] p-6"
                    onClick={() => setZoomFile(null)}
                    aria-label={__('Close')}
                >
                    <img src={zoomFile.preview || zoomFile.url} alt={zoomFile.name} className="max-h-full max-w-full rounded-[var(--ds-radius-card)] shadow-[var(--ds-shadow-popover)]" />
                </button>
            )}

            <InstructionsDialog
                open={instructionsOpen}
                onOpenChange={setInstructionsOpen}
                folder={folder}
                workspaceId={workspace.id}
                onSaved={reload}
            />
            <ContextDialog
                open={contextOpen}
                onOpenChange={setContextOpen}
                folder={folder}
                workspaceId={workspace.id}
                kbItems={kbItems}
                onSaved={reload}
            />

            <Dialog open={renaming} onOpenChange={setRenaming}>
                <DialogContent title={__('Rename the folder')}>
                    <form className="grid gap-4" onSubmit={submitRename}>
                        <Input
                            autoFocus
                            aria-label={__('Name of the folder')}
                            value={renameValue}
                            maxLength={100}
                            onChange={(e) => setRenameValue(e.target.value)}
                        />
                        <Button type="submit" busy={busyAction} disabled={!renameValue.trim()} className="justify-self-end">
                            {__('Rename')}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={creatingFolder} onOpenChange={setCreatingFolder}>
                <DialogContent title={__('New folder')}>
                    <form className="grid gap-4" onSubmit={submitNewFolder}>
                        <Input
                            autoFocus
                            aria-label={__('Name of the folder')}
                            value={newFolderName}
                            maxLength={100}
                            onChange={(e) => setNewFolderName(e.target.value)}
                        />
                        <Button type="submit" busy={busyAction} disabled={!newFolderName.trim()} className="justify-self-end">
                            {__('Create')}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
