import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    ArrowUpDown, BookOpenText, Check, ChevronRight, ClipboardList, Database, Download, ExternalLink, FileText, FileUp, Film, Folder, FolderOpen, FolderPlus, Globe, Image as ImageIcon, LayoutGrid, List, Loader2, MoreHorizontal, Music, Pencil, Pin, Plus, RefreshCw, Search, Sparkles, Tag, Trash2, Type, Upload, UserRound, X,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ActionMenuButton, ConfirmDialog, Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, cn, humanError, upload, useResource } from '../lib';
import { useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';
import { createBlankSop } from './sop-studio';

function formatBytes(bytes) {
    const n = Number(bytes || 0);
    if (n < 1024) return `${n} o`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1).replace('.', ',')} Ko`;
    if (n < 1024 * 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1).replace('.', ',')} Mo`;
    return `${(n / (1024 * 1024 * 1024)).toFixed(2).replace('.', ',')} Go`;
}

function formatDate(sqlDate) {
    if (!sqlDate) return '';
    const d = new Date(sqlDate.replace(' ', 'T') + 'Z');
    if (Number.isNaN(d.getTime())) return sqlDate;
    return d.toLocaleDateString(document.documentElement.lang || 'fr-FR', { day: '2-digit', month: 'short', year: 'numeric' });
}

const KIND_META = {
    sop: { label: 'Process SOP', icon: ClipboardList, tone: 'bg-[#FA5D19]/12 text-[#FA5D19]' },
    document: { label: 'Document', icon: FileText, tone: 'bg-blue-500/10 text-blue-600 dark:text-blue-400' },
    text: { label: 'Texte', icon: Type, tone: 'bg-primary/12 text-primary' },
    url: { label: 'URL', icon: Globe, tone: 'bg-violet-500/10 text-violet-600 dark:text-violet-400' },
    image: { label: 'Visuel', icon: ImageIcon, tone: 'bg-amber-500/12 text-amber-700 dark:text-amber-400' },
    audio: { label: 'Audio', icon: Music, tone: 'bg-pink-500/10 text-pink-600 dark:text-pink-400' },
    video: { label: 'Vidéo', icon: Film, tone: 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-400' },
};

const STATUS_BADGE = {
    indexed: { label: 'Indexé RAG', variant: 'success' },
    ready: { label: 'Prêt', variant: 'default' },
    pending: { label: 'En attente', variant: 'warning' },
    failed: { label: 'Erreur', variant: 'destructive' },
};

const ACCEPT_FILES = '.pdf,.docx,.txt,.md,.markdown,.csv,.json,.html,.xml,.png,.jpg,.jpeg,.webp,.gif,.svg,.mp3,.wav,.m4a,.ogg,.mp4,.webm,.mov';

/** Compact top-of-page action card matching the clean Knowledge Base workbench layout. */
function ActionTile({ icon: Icon, label, sublabel, onClick, busy = false, disabled = false, testId }) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={busy || disabled}
            data-testid={testId}
            className="group flex min-w-0 w-full flex-col items-start gap-2 rounded-2xl border border-stroke bg-surface p-4 text-left transition-all duration-200 hover:-translate-y-0.5 hover:border-primary/40 hover:bg-fill-1/50 hover:shadow-float focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:pointer-events-none disabled:opacity-60"
        >
            <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-fill-1 text-label-2 transition-colors duration-200 group-hover:bg-primary/12 group-hover:text-primary">
                <Icon className={cn('size-[18px]', busy && 'animate-spin')} aria-hidden />
            </span>
            <span className="grid min-w-0 w-full gap-0.5">
                <span className="break-words text-sm font-medium leading-snug text-label-1">{label}</span>
                {sublabel && <span className="break-words text-[11.5px] leading-4 text-label-3">{sublabel}</span>}
            </span>
        </button>
    );
}

/** Add URL Dialog */
function AddUrlDialog({ open, onOpenChange, base, folders, defaultFolderId, onCreated }) {
    const [url, setUrl] = useState('');
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [folderId, setFolderId] = useState(defaultFolderId || '');
    const [tagsInput, setTagsInput] = useState('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setUrl('');
            setTitle('');
            setDescription('');
            setFolderId(defaultFolderId || '');
            setTagsInput('');
        }
    }, [open, defaultFolderId]);

    const submit = async (e) => {
        e.preventDefault();
        if (!url.trim()) return;
        setBusy(true);
        try {
            const tags = tagsInput.split(',').map((t) => t.trim()).filter(Boolean);
            await api('POST', `${base}/url`, {
                url: url.trim(),
                title: title.trim() || null,
                description: description.trim() || null,
                folder_id: folderId || null,
                tags,
            });
            toast.success(__('URL added and indexed in Knowledge Base.'));
            onOpenChange(false);
            onCreated();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Add URL')}
                description={__('Import and index a documentation page, help article, or product page for your AI creations.')}
            >
                <form className="grid gap-4" onSubmit={submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-url">{__('Web address (HTTPS)')}</Label>
                        <Input id="kb-url" type="url" required autoFocus value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://docs.votre-entreprise.com/guide" />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-url-title">{__('Title (optional)')}</Label>
                        <Input id="kb-url-title" value={title} maxLength={255} onChange={(e) => setTitle(e.target.value)} placeholder={__('Detected automatically from the page')} />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label>{__('Folder')}</Label>
                            <Select
                                value={folderId || '__root__'}
                                onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                                options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="kb-url-tags">{__('Tags (comma-separated)')}</Label>
                            <Input id="kb-url-tags" value={tagsInput} onChange={(e) => setTagsInput(e.target.value)} placeholder="produit, tarifs, documentation" />
                        </div>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-url-desc">{__('Usage note for the AI (optional)')}</Label>
                        <Textarea id="kb-url-desc" rows={2} value={description} onChange={(e) => setDescription(e.target.value)} placeholder={__('Ex.: Reference pricing and features to cite in webinars and courses.')} />
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!url.trim()}><Globe />{__('Crawl and index')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Create Text / Brand Rule / Note Dialog */
function CreateTextDialog({ open, onOpenChange, base, folders, defaultFolderId, onCreated }) {
    const [title, setTitle] = useState('');
    const [content, setContent] = useState('');
    const [description, setDescription] = useState('');
    const [folderId, setFolderId] = useState(defaultFolderId || '');
    const [tagsInput, setTagsInput] = useState('');
    const [pinned, setPinned] = useState(false);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setTitle('');
            setContent('');
            setDescription('');
            setFolderId(defaultFolderId || '');
            setTagsInput('');
            setPinned(false);
        }
    }, [open, defaultFolderId]);

    const submit = async (e) => {
        e.preventDefault();
        if (!title.trim() || !content.trim()) return;
        setBusy(true);
        try {
            const tags = tagsInput.split(',').map((t) => t.trim()).filter(Boolean);
            await api('POST', `${base}/text`, {
                title: title.trim(),
                content: content.trim(),
                description: description.trim() || null,
                folder_id: folderId || null,
                tags,
                pinned,
            });
            toast.success(__('Text document created and indexed.'));
            onOpenChange(false);
            onCreated();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Create Text')}
                description={__('Author a brand charter, product sheet, glossary, or internal procedure in Markdown.')}
                className="max-w-2xl"
            >
                <form className="grid gap-4" onSubmit={submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-text-title">{__('Title')}</Label>
                        <Input id="kb-text-title" required autoFocus value={title} maxLength={255} onChange={(e) => setTitle(e.target.value)} placeholder={__('Ex.: Brand voice & editorial guidelines')} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-text-body">{__('Content (Markdown supported)')}</Label>
                        <Textarea
                            id="kb-text-body"
                            required
                            rows={9}
                            value={content}
                            onChange={(e) => setContent(e.target.value)}
                            placeholder={__('Write rules, key figures, terminology, procedures, or talking points…')}
                            className="font-mono text-[13px] leading-6"
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label>{__('Folder')}</Label>
                            <Select
                                value={folderId || '__root__'}
                                onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                                options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="kb-text-tags">{__('Tags (comma-separated)')}</Label>
                            <Input id="kb-text-tags" value={tagsInput} onChange={(e) => setTagsInput(e.target.value)} placeholder="charte, marque, ton" />
                        </div>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-text-desc">{__('Short summary (optional)')}</Label>
                        <Input id="kb-text-desc" value={description} maxLength={500} onChange={(e) => setDescription(e.target.value)} placeholder={__('Helps the AI decide when to consult this document')} />
                    </div>
                    <label className="flex items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/50 px-3.5 py-2.5 text-sm">
                        <span className="grid gap-0.5">
                            <span className="font-medium text-label-1">{__('Pin as priority context')}</span>
                            <span className="text-xs text-label-3">{__('Highlighted automatically in every creation conversation.')}</span>
                        </span>
                        <Switch checked={pinned} onCheckedChange={setPinned} />
                    </label>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!title.trim() || !content.trim()}><Type />{__('Save and index')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Upload Files & Company Assets Dialog */
function UploadFilesDialog({ open, onOpenChange, base, folders, defaultFolderId, onCreated }) {
    const [files, setFiles] = useState([]);
    const [folderId, setFolderId] = useState(defaultFolderId || '');
    const [description, setDescription] = useState('');
    const [tagsInput, setTagsInput] = useState('');
    const [dragging, setDragging] = useState(false);
    const [busy, setBusy] = useState(false);
    const fileInput = useRef(null);

    useEffect(() => {
        if (open) {
            setFiles([]);
            setFolderId(defaultFolderId || '');
            setDescription('');
            setTagsInput('');
        }
    }, [open, defaultFolderId]);

    const addPicked = (list) => {
        const incoming = Array.from(list || []);
        setFiles((prev) => {
            const seen = new Set(prev.map((f) => `${f.name}:${f.size}`));
            return [...prev, ...incoming.filter((f) => !seen.has(`${f.name}:${f.size}`))].slice(0, 20);
        });
    };

    const submit = async (e) => {
        e.preventDefault();
        if (files.length === 0) return;
        setBusy(true);
        try {
            const form = new FormData();
            files.forEach((f) => form.append('files[]', f, f.name));
            if (folderId) form.append('folder_id', folderId);
            if (description.trim()) form.append('description', description.trim());
            const tags = tagsInput.split(',').map((t) => t.trim()).filter(Boolean);
            if (tags.length > 0) form.append('tags', JSON.stringify(tags));
            const res = await upload(`${base}/files`, form);
            const count = res.data?.length ?? files.length;
            toast.success(count === 1 ? __('1 file uploaded and indexed.') : __(':count files uploaded and indexed.', { count }));
            onOpenChange(false);
            onCreated();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Add Files')}
                description={__('Upload PDF, DOCX, Markdown, CSV, or company visual & media assets (PNG, JPG, WebP, SVG logos, audio, video).')}
                className="max-w-xl"
            >
                <form className="grid gap-4" onSubmit={submit}>
                    <div
                        onDragOver={(e) => { e.preventDefault(); setDragging(true); }}
                        onDragLeave={() => setDragging(false)}
                        onDrop={(e) => {
                            e.preventDefault();
                            setDragging(false);
                            addPicked(e.dataTransfer.files);
                        }}
                        onClick={() => fileInput.current?.click()}
                        role="button"
                        tabIndex={0}
                        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileInput.current?.click(); } }}
                        className={cn(
                            'grid cursor-pointer place-items-center gap-2 rounded-2xl border-2 border-dashed p-7 text-center transition-colors duration-150',
                            dragging ? 'border-primary bg-primary/5' : 'border-stroke bg-fill-1/40 hover:border-separator hover:bg-fill-1/80',
                        )}
                    >
                        <span className="grid size-11 place-items-center rounded-xl bg-surface text-primary shadow-xs ring-1 ring-stroke">
                            <Upload className="size-5" aria-hidden />
                        </span>
                        <div className="grid gap-0.5">
                            <p className="text-sm font-medium text-label-1">{__('Drop your files or assets here, or click to browse')}</p>
                            <p className="text-xs text-label-3">PDF, DOCX, MD, TXT, CSV, JSON · PNG, JPG, WebP, SVG · MP3, WAV, MP4 (max 25 Mo/fichier)</p>
                        </div>
                        <input
                            ref={fileInput}
                            type="file"
                            multiple
                            accept={ACCEPT_FILES}
                            className="hidden"
                            onChange={(e) => { addPicked(e.target.files); e.target.value = ''; }}
                        />
                    </div>

                    {files.length > 0 && (
                        <ul className="chat-scroll grid max-h-40 min-w-0 gap-1.5 overflow-y-auto rounded-xl border border-hairline bg-fill-1/30 p-2">
                            {files.map((f, idx) => (
                                <li key={`${f.name}-${idx}`} className="flex min-w-0 items-center justify-between gap-2 overflow-hidden rounded-lg bg-surface px-2.5 py-1.5 text-xs ring-1 ring-hairline">
                                    <span title={f.name} className="min-w-0 flex-1 truncate font-medium text-label-1">{f.name}</span>
                                    <span className="shrink-0 whitespace-nowrap tabular-nums text-label-3">{formatBytes(f.size)}</span>
                                    <button
                                        type="button"
                                        onClick={() => setFiles((prev) => prev.filter((_, i) => i !== idx))}
                                        aria-label={__('Remove')}
                                        className="grid size-5 shrink-0 place-items-center rounded text-label-3 hover:bg-fill-2 hover:text-label-1"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label>{__('Folder')}</Label>
                            <Select
                                value={folderId || '__root__'}
                                onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                                options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="kb-up-tags">{__('Tags (comma-separated)')}</Label>
                            <Input id="kb-up-tags" value={tagsInput} onChange={(e) => setTagsInput(e.target.value)} placeholder="logo, capture, produit" />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-up-desc">{__('Description for the AI (optional)')}</Label>
                        <Textarea
                            id="kb-up-desc"
                            rows={2}
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder={__('Ex.: Main transparent company logo to use on video intros and covers.')}
                        />
                    </div>

                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={files.length === 0}>
                            <FileUp />{files.length > 1 ? __('Upload :count files', { count: files.length }) : __('Upload')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Create or Rename Folder Dialog */
function FolderDialog({ open, onOpenChange, base, folders, editing, defaultParentId, onSaved }) {
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [parentId, setParentId] = useState('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setName(editing?.name || '');
            setDescription(editing?.description || '');
            setParentId(editing ? (editing.parent_id || '') : (defaultParentId || ''));
        }
    }, [open, editing, defaultParentId]);

    const submit = async (e) => {
        e.preventDefault();
        if (!name.trim()) return;
        setBusy(true);
        try {
            const payload = {
                name: name.trim(),
                description: description.trim() || null,
                parent_id: parentId || null,
            };
            if (editing) {
                await api('PATCH', `${base}/folders/${editing.id}`, payload);
                toast.success(__('Folder updated.'));
            } else {
                await api('POST', `${base}/folders`, payload);
                toast.success(__('Folder created.'));
            }
            onOpenChange(false);
            onSaved();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const parentOptions = [
        { value: '__root__', label: __('Root (top level)') },
        ...folders.filter((f) => f.id !== editing?.id).map((f) => ({ value: f.id, label: f.name })),
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={editing ? __('Rename the folder') : __('Create Folder')}
                description={__('Organize your company documents, brand kits, and visual assets by topic or product.')}
            >
                <form className="grid gap-4" onSubmit={submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-folder-name">{__('Name of the folder')}</Label>
                        <Input id="kb-folder-name" required autoFocus maxLength={120} value={name} onChange={(e) => setName(e.target.value)} placeholder={__('Ex.: Brand assets & logos')} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>{__('Parent folder')}</Label>
                        <Select value={parentId || '__root__'} onValueChange={(v) => setParentId(v === '__root__' ? '' : v)} options={parentOptions} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kb-folder-desc">{__('Description (optional)')}</Label>
                        <Input id="kb-folder-desc" maxLength={500} value={description} onChange={(e) => setDescription(e.target.value)} placeholder={__('What goes inside this folder')} />
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!name.trim()}>{editing ? __('Save') : __('Create')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Interactive RAG Search Playground Dialog so companies can test exactly what the AI retrieves. */
function RagPlaygroundDialog({ open, onOpenChange, base, onOpenItem }) {
    const [q, setQ] = useState('');
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState(null);

    const run = async (e) => {
        e.preventDefault();
        if (!q.trim()) return;
        setBusy(true);
        try {
            const res = await api('POST', `${base}/search`, { q: q.trim(), limit: 8 });
            setResult(res.data);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Test AI search (RAG)')}
                description={__('Ask any question to inspect the exact passages and visual assets the AI will pull into your creations.')}
                className="max-w-2xl"
            >
                <form className="flex gap-2" onSubmit={run}>
                    <div className="relative flex-1">
                        <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                        <Input
                            autoFocus
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder={__('Ex.: What are our brand colors and logo rules?')}
                            className="pl-9"
                        />
                    </div>
                    <Button type="submit" busy={busy} disabled={!q.trim()}><Sparkles />{__('Search')}</Button>
                </form>

                {result && (
                    <div className="chat-scroll mt-2 grid max-h-[55vh] gap-4 overflow-y-auto pr-1">
                        <div className="flex items-center justify-between text-xs text-label-3">
                            <span>
                                {result.chunks.length} extrait(s) · {result.assets.length} asset(s)
                            </span>
                            <Badge variant="outline">
                                {result.mode === 'hybrid' ? 'RAG hybride (vecteurs + mots-clés)' : result.mode === 'sparse' ? 'Qdrant mots-clés' : 'Recherche lexicale'}
                            </Badge>
                        </div>

                        {result.assets.length > 0 && (
                            <div className="grid min-w-0 gap-2">
                                <p className="text-xs font-semibold text-label-2">{__('Matching company assets')}</p>
                                <div className="grid min-w-0 gap-2 sm:grid-cols-2">
                                    {result.assets.map((asset) => (
                                        <button
                                            key={asset.id}
                                            type="button"
                                            onClick={() => { onOpenChange(false); onOpenItem(asset.id); }}
                                            className="flex min-w-0 items-center gap-3 overflow-hidden rounded-xl border border-stroke bg-surface p-2 text-left transition-colors hover:border-primary/40 hover:bg-fill-1"
                                        >
                                            {asset.kind === 'image' && asset.file_url ? (
                                                <img src={asset.file_url} alt="" className="size-11 shrink-0 rounded-lg border border-hairline bg-fill-1 object-cover" />
                                            ) : (
                                                <span className="grid size-11 shrink-0 place-items-center rounded-lg bg-fill-1 text-label-2">
                                                    {asset.kind === 'video' ? <Film className="size-4" /> : <Music className="size-4" />}
                                                </span>
                                            )}
                                            <span className="grid min-w-0 flex-1 gap-0.5 overflow-hidden">
                                                <span title={asset.title} className="truncate text-xs font-medium text-label-1">{asset.title}</span>
                                                <span className="truncate text-[11px] text-label-3">
                                                    {[asset.width && asset.height ? `${asset.width}×${asset.height}` : null, asset.tags?.join(', ')].filter(Boolean).join(' · ')}
                                                </span>
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {result.chunks.length > 0 ? (
                            <div className="grid min-w-0 gap-2">
                                <p className="text-xs font-semibold text-label-2">{__('Retrieved RAG passages')}</p>
                                {result.chunks.map((chunk) => (
                                    <button
                                        key={chunk.chunk_id}
                                        type="button"
                                        onClick={() => { onOpenChange(false); onOpenItem(chunk.item_id); }}
                                        className="grid min-w-0 w-full gap-1.5 overflow-hidden rounded-xl border border-stroke bg-surface p-3 text-left transition-colors hover:border-primary/40 hover:bg-fill-1/60"
                                    >
                                        <div className="flex min-w-0 items-center justify-between gap-2">
                                            <span title={chunk.label} className="min-w-0 flex-1 truncate text-xs font-semibold text-label-1">{chunk.label}</span>
                                            <span className="shrink-0 rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium tabular-nums text-primary">
                                                {Math.round(Math.min(1, chunk.score) * 100)}%
                                            </span>
                                        </div>
                                        <p className="line-clamp-4 break-words whitespace-pre-line text-xs leading-5 text-label-2">{chunk.excerpt}</p>
                                    </button>
                                ))}
                            </div>
                        ) : (
                            <p className="py-6 text-center text-sm text-label-3">{__('No relevant passage found for this query.')}</p>
                        )}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** Right Inspector Drawer for viewing, editing, tagging, syncing, and using an item in AI creations. */
function ItemInspector({ itemId, base, folders, onClose, onChanged, onUseInChat }) {
    const { data, error, loading, reload } = useResource(
        () => (itemId ? api('GET', `${base}/items/${itemId}`) : null),
        itemId || 'none',
    );
    const item = data?.data || null;
    const [tab, setTab] = useState('details');
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [folderId, setFolderId] = useState('');
    const [tagsInput, setTagsInput] = useState('');
    const [extractedText, setExtractedText] = useState('');
    const [active, setActive] = useState(true);
    const [pinned, setPinned] = useState(false);
    const [saving, setSaving] = useState(false);
    const [syncing, setSyncing] = useState(false);

    useEffect(() => {
        if (!item) return;
        setTitle(item.title || '');
        setDescription(item.description || '');
        setFolderId(item.folder_id || '');
        setTagsInput((item.tags || []).join(', '));
        setExtractedText(item.extracted_text || '');
        setActive(Boolean(item.active));
        setPinned(Boolean(item.pinned));
        setTab('details');
    }, [item]);

    const save = async (e) => {
        e.preventDefault();
        if (!item || !title.trim()) return;
        setSaving(true);
        try {
            const payload = {
                title: title.trim(),
                description: description.trim() || null,
                folder_id: folderId || null,
                tags: tagsInput.split(',').map((t) => t.trim()).filter(Boolean),
                active,
                pinned,
            };
            if (item.kind === 'text') {
                payload.extracted_text = extractedText;
            }
            await api('PATCH', `${base}/items/${item.id}`, payload);
            toast.success(__('Saved and re-indexed.'));
            reload();
            onChanged();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSaving(false);
        }
    };

    const syncOne = async () => {
        if (!item) return;
        setSyncing(true);
        try {
            await api('POST', `${base}/sync`, { item_id: item.id });
            toast.success(__('Document synchronized.'));
            reload();
            onChanged();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSyncing(false);
        }
    };

    const remove = async () => {
        if (!item) return;
        try {
            await api('DELETE', `${base}/items/${item.id}`);
            toast.success(__('Item deleted from Knowledge Base.'));
            onClose();
            onChanged();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const kind = item ? (KIND_META[item.kind] || KIND_META.document) : null;
    const statusInfo = item ? (STATUS_BADGE[item.rag_status] || STATUS_BADGE.ready) : null;

    return (
        <Dialog open={Boolean(itemId)} onOpenChange={(next) => !next && onClose()}>
            <SheetContent
                side="right"
                title={item?.title || __('Details')}
                className="w-full max-w-xl overflow-hidden border-l border-stroke bg-surface"
            >
                <div className="min-w-0 border-b border-hairline px-6 py-4 pr-14">
                    <h2 title={item?.title || undefined} className="truncate text-base font-semibold text-label-1">
                        {item?.title || __('Details')}
                    </h2>
                    {item && (
                        <p className="mt-0.5 truncate text-xs text-muted-foreground">
                            {`${kind.label} · ${formatBytes(item.size_bytes)}${item.width && item.height ? ` · ${item.width}×${item.height}` : ''}`}
                        </p>
                    )}
                </div>
                <div className="min-w-0 flex-1 overflow-y-auto px-6 py-5">
                {loading && !item && <Loading rows={4} />}
                {error && <LoadError error={error} retry={reload} />}
                {item && (
                    <div className="grid min-w-0 gap-5 pb-4">
                        {/* Top status & quick actions */}
                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                            <Badge variant={statusInfo.variant} className="shrink-0 whitespace-nowrap">{statusInfo.label}</Badge>
                            <Badge variant="outline" className="shrink-0 whitespace-nowrap">{item.chunk_count} fragment{item.chunk_count > 1 ? 's' : ''} RAG</Badge>
                            {item.source_url && (
                                <a
                                    href={item.source_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex max-w-[14rem] items-center gap-1 truncate text-xs font-medium text-primary hover:underline"
                                >
                                    <ExternalLink className="size-3 shrink-0" />
                                    <span className="truncate">{(() => { try { return new URL(item.source_url).hostname; } catch { return item.source_url; } })()}</span>
                                </a>
                            )}
                            <div className="ml-auto flex items-center gap-1.5">
                                <Button type="button" size="sm" onClick={() => onUseInChat(item)}>
                                    <Sparkles />{__('Use in a creation')}
                                </Button>
                                {item.kind === 'url' && (
                                    <Tooltip label={__('Sync now')} side="bottom">
                                        <Button type="button" size="sm" variant="outline" busy={syncing} onClick={syncOne}>
                                            <RefreshCw className="size-3.5" />
                                        </Button>
                                    </Tooltip>
                                )}
                                {item.has_file && item.file_url && (
                                    <Tooltip label={__('Download')} side="bottom">
                                        <Button asChild size="sm" variant="outline">
                                            <a href={`${item.file_url}?download=1`} download={item.original_name || true}>
                                                <Download className="size-3.5" />
                                            </a>
                                        </Button>
                                    </Tooltip>
                                )}
                            </div>
                        </div>

                        {item.rag_error && (
                            <p className="rounded-xl border border-destructive/25 bg-destructive/5 px-3 py-2 text-xs text-destructive">
                                {item.rag_error}
                            </p>
                        )}

                        {/* Live visual / media preview */}
                        {item.kind === 'image' && item.file_url && (
                            <div
                                className="flex max-h-64 items-center justify-center overflow-hidden rounded-2xl border border-stroke p-4"
                                style={{
                                    backgroundImage: 'repeating-conic-gradient(var(--fill-1) 0% 25%, transparent 0% 50%)',
                                    backgroundSize: '16px 16px',
                                }}
                            >
                                <img src={item.file_url} alt={item.title} className="max-h-56 max-w-full rounded-lg object-contain shadow-xs" />
                            </div>
                        )}
                        {item.kind === 'audio' && item.file_url && (
                            <div className="rounded-xl border border-stroke bg-fill-1/50 p-3">
                                <audio controls src={item.file_url} className="w-full" />
                            </div>
                        )}
                        {item.kind === 'video' && item.file_url && (
                            <div className="overflow-hidden rounded-xl border border-stroke bg-black">
                                <video controls src={item.file_url} className="max-h-64 w-full" />
                            </div>
                        )}

                        {/* Sub-tabs: Details & Settings vs RAG Chunks */}
                        <div className="flex gap-1 border-b border-hairline">
                            {[
                                ['details', __('Settings & content')],
                                ['chunks', `${__('RAG chunks')} (${item.chunks?.length || 0})`],
                            ].map(([key, label]) => (
                                <button
                                    key={key}
                                    type="button"
                                    onClick={() => setTab(key)}
                                    className={cn(
                                        'relative px-3 py-2 text-xs font-medium transition-colors',
                                        tab === key
                                            ? 'text-label-1 after:absolute after:inset-x-0 after:bottom-0 after:h-[2px] after:bg-primary'
                                            : 'text-label-3 hover:text-label-1',
                                    )}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>

                        {tab === 'details' ? (
                            <form className="grid gap-4" onSubmit={save}>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="ins-title">{__('Title')}</Label>
                                    <Input id="ins-title" required value={title} maxLength={255} onChange={(e) => setTitle(e.target.value)} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="ins-desc">{__('AI usage description')}</Label>
                                    <Textarea
                                        id="ins-desc"
                                        rows={2}
                                        value={description}
                                        onChange={(e) => setDescription(e.target.value)}
                                        placeholder={__('Describe what this asset depicts or when the AI should cite it…')}
                                    />
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label>{__('Folder')}</Label>
                                        <Select
                                            value={folderId || '__root__'}
                                            onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                                            options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="ins-tags">{__('Tags')}</Label>
                                        <Input id="ins-tags" value={tagsInput} onChange={(e) => setTagsInput(e.target.value)} placeholder="logo, charte, produit" />
                                    </div>
                                </div>

                                <div className="grid gap-2">
                                    <label className="flex items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/40 px-3 py-2 text-xs">
                                        <span className="grid gap-0.5">
                                            <span className="font-medium text-label-1">{__('Active for AI creations')}</span>
                                            <span className="text-label-3">{__('Disable to keep stored without feeding the AI.')}</span>
                                        </span>
                                        <Switch checked={active} onCheckedChange={setActive} />
                                    </label>
                                    <label className="flex items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/40 px-3 py-2 text-xs">
                                        <span className="grid gap-0.5">
                                            <span className="font-medium text-label-1">{__('Pin as priority context')}</span>
                                            <span className="text-label-3">{__('Always surfaced first to the Creator AI.')}</span>
                                        </span>
                                        <Switch checked={pinned} onCheckedChange={setPinned} />
                                    </label>
                                </div>

                                {item.kind === 'text' ? (
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="ins-body">{__('Text content')}</Label>
                                        <Textarea
                                            id="ins-body"
                                            rows={8}
                                            value={extractedText}
                                            onChange={(e) => setExtractedText(e.target.value)}
                                            className="font-mono text-xs leading-5"
                                        />
                                    </div>
                                ) : item.extracted_text ? (
                                    <div className="grid min-w-0 gap-1.5">
                                        <Label>{__('Extracted text preview')}</Label>
                                        <pre className="chat-scroll max-h-56 overflow-y-auto whitespace-pre-wrap break-words rounded-xl border border-hairline bg-fill-1/50 p-3 font-sans text-xs leading-5 text-label-2">
                                            {item.extracted_text.slice(0, 6000)}
                                            {item.extracted_text.length > 6000 ? '\n…' : ''}
                                        </pre>
                                    </div>
                                ) : null}

                                <div className="flex items-center justify-between gap-2 border-t border-hairline pt-4">
                                    <ConfirmDialog
                                        trigger={<Button type="button" variant="outline" size="sm" className="text-destructive"><Trash2 />{__('Delete')}</Button>}
                                        title={__('Delete « :name »?', { name: item.title })}
                                        description={__('This removes the item, its stored asset, and its RAG vectors permanently.')}
                                        confirm={__('Delete')}
                                        onConfirm={remove}
                                    />
                                    <Button type="submit" size="sm" busy={saving} disabled={!title.trim()}>
                                        <Check />{__('Save')}
                                    </Button>
                                </div>
                            </form>
                        ) : (
                            <div className="grid min-w-0 gap-2.5">
                                {(item.chunks || []).length === 0 ? (
                                    <p className="py-8 text-center text-xs text-label-3">{__('No RAG chunk generated for this item yet.')}</p>
                                ) : item.chunks.map((chunk) => (
                                    <div key={chunk.id} className="grid min-w-0 gap-1 overflow-hidden rounded-xl border border-hairline bg-fill-1/40 p-3">
                                        <div className="flex min-w-0 items-center justify-between gap-2 text-[11px]">
                                            <span title={chunk.label} className="min-w-0 flex-1 truncate font-semibold text-label-1">
                                                #{chunk.position + 1} · {chunk.label}
                                            </span>
                                            <Badge variant={chunk.indexed ? 'success' : 'outline'} className="shrink-0 whitespace-nowrap">
                                                {chunk.indexed ? 'Qdrant' : 'Local'}
                                            </Badge>
                                        </div>
                                        <p className="break-words whitespace-pre-line text-xs leading-5 text-label-2">{chunk.body}</p>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}
                </div>
            </SheetContent>
        </Dialog>
    );
}

/** Enterprise Knowledge Base & Company Assets workbench (/app/knowledge). */
export function KnowledgeBase() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const { create: createChat } = useConversations();
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}/knowledge`;

    const [query, setQuery] = useState('');
    const [debouncedQ, setDebouncedQ] = useState('');
    const [kind, setKind] = useState('');
    const [creatorId, setCreatorId] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [tagFilter, setTagFilter] = useState('');
    const [sort, setSort] = useState('recent');
    const [folderId, setFolderId] = useState(null);
    const [viewMode, setViewMode] = useState('list');

    const [creatingSop, setCreatingSop] = useState(false);
    const [urlOpen, setUrlOpen] = useState(false);
    const [filesOpen, setFilesOpen] = useState(false);
    const [textOpen, setTextOpen] = useState(false);
    const [folderDialog, setFolderDialog] = useState(null); // null | { editing: folder | null }
    const [ragOpen, setRagOpen] = useState(false);
    const [inspectId, setInspectId] = useState(null);
    const [syncing, setSyncing] = useState(false);
    const [pageDrag, setPageDrag] = useState(false);

    useEffect(() => {
        const t = setTimeout(() => setDebouncedQ(query.trim()), 220);
        return () => clearTimeout(t);
    }, [query]);

    const params = useMemo(() => {
        const sp = new URLSearchParams();
        if (debouncedQ) sp.set('q', debouncedQ);
        if (kind) sp.set('kind', kind);
        if (creatorId) sp.set('created_by', creatorId);
        if (statusFilter) sp.set('status', statusFilter);
        if (tagFilter) sp.set('tag', tagFilter);
        if (sort && sort !== 'recent') sp.set('sort', sort);
        // Only filter by folder when not actively searching globally.
        if (!debouncedQ && !kind && !creatorId && !statusFilter && !tagFilter) {
            sp.set('folder_id', folderId || 'root');
        } else if (folderId) {
            sp.set('folder_id', folderId);
        }
        return sp.toString();
    }, [debouncedQ, kind, creatorId, statusFilter, tagFilter, sort, folderId]);

    const { data, error, loading, reload } = useResource(
        () => (allowed ? api('GET', `${base}${params ? `?${params}` : ''}`) : null),
        `${workspace.id}:${params}`,
    );

    const overview = data?.data;
    const stats = overview?.stats || { used_bytes: 0, quota_bytes: 250 * 1024 * 1024, items_count: 0, indexed_chunks: 0, assets_count: 0, urls_count: 0, vector_reachable: false };
    const folders = overview?.folders || [];
    const items = overview?.items || [];
    const creators = overview?.creators || [];
    const tags = overview?.tags || [];

    const breadcrumbs = useMemo(() => {
        if (!folderId) return [];
        const byId = new Map(folders.map((f) => [f.id, f]));
        const trail = [];
        let cursor = byId.get(folderId);
        let guard = 0;
        while (cursor && guard < 12) {
            trail.unshift(cursor);
            cursor = cursor.parent_id ? byId.get(cursor.parent_id) : null;
            guard++;
        }
        return trail;
    }, [folders, folderId]);

    const visibleFolders = useMemo(() => {
        if (debouncedQ || kind || creatorId || statusFilter || tagFilter) return [];
        return folders.filter((f) => (f.parent_id || null) === (folderId || null));
    }, [folders, folderId, debouncedQ, kind, creatorId, statusFilter, tagFilter]);

    const handleSync = async () => {
        setSyncing(true);
        try {
            const res = await api('POST', `${base}/sync`, {});
            const d = res.data || {};
            toast.success(__('Synchronization complete: :urls URL(s) checked, :reindexed item(s) indexed.', {
                urls: d.urls_checked ?? 0,
                reindexed: d.items_reindexed ?? 0,
            }));
            reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSyncing(false);
        }
    };

    const handleDirectDrop = useCallback(async (e) => {
        e.preventDefault();
        setPageDrag(false);
        const dropped = Array.from(e.dataTransfer?.files || []);
        if (dropped.length === 0) return;
        const form = new FormData();
        dropped.slice(0, 20).forEach((f) => form.append('files[]', f, f.name));
        if (folderId) form.append('folder_id', folderId);
        const toastId = toast.loading(__('Uploading and indexing…'));
        try {
            const res = await upload(`${base}/files`, form);
            const count = res.data?.length ?? dropped.length;
            toast.success(count === 1 ? __('1 file uploaded and indexed.') : __(':count files uploaded and indexed.', { count }), { id: toastId });
            reload();
        } catch (err) {
            toast.error(humanError(err), { id: toastId });
        }
    }, [base, folderId, reload]);

    const toggleItemFlag = async (item, field) => {
        try {
            await api('PATCH', `${base}/items/${item.id}`, { [field]: !item[field] });
            reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const deleteItemQuick = async (item) => {
        try {
            await api('DELETE', `${base}/items/${item.id}`);
            toast.success(__('Item deleted from Knowledge Base.'));
            reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const deleteFolderQuick = async (folder) => {
        try {
            await api('DELETE', `${base}/folders/${folder.id}`);
            if (folderId === folder.id) setFolderId(folder.parent_id || null);
            toast.success(__('Folder deleted.'));
            reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const openItem = useCallback((item) => {
        if (item?.kind === 'sop') {
            navigate(`/app/knowledge/sop/${item.id}`);
            return;
        }
        setInspectId(item.id);
    }, [navigate]);

    const useInChat = (item) => {
        const prompt = ['image', 'audio', 'video'].includes(item.kind)
            ? `Crée une vidéo / formation en utilisant notre asset d'entreprise « ${item.title} » issu de la base de connaissances.`
            : `En t'appuyant sur notre document « ${item.title} » dans la base de connaissances, aide-moi à créer une formation claire et fidèle à nos procédures.`;
        setInspectId(null);
        createChat(prompt);
    };

    if (!allowed) {
        return <Forbidden />;
    }

    const usedPct = Math.min(100, Math.round((100 * stats.used_bytes) / Math.max(1, stats.quota_bytes)));
    const hasFilters = Boolean(debouncedQ || kind || creatorId || statusFilter || tagFilter);

    const sortLabels = { recent: __('Most recent'), title: __('Title'), size: __('Size'), kind: __('Type') };
    const kindLabels = {
        '': __('All types'),
        sop: __('Process SOP'),
        knowledge: __('Documents, URLs & Texts'),
        assets: __('Visual & media assets'),
        document: __('Files (PDF, DOCX, MD…)'),
        url: __('Web URLs'),
        text: __('Text notes'),
        image: __('Images & Logos'),
        audio: __('Audio'),
        video: __('Video'),
    };

    return (
        <div
            className="relative grid min-w-0 gap-5"
            onDragOver={(e) => { if (e.dataTransfer?.types?.includes('Files')) { e.preventDefault(); setPageDrag(true); } }}
            onDragLeave={(e) => { if (e.currentTarget === e.target) setPageDrag(false); }}
            onDrop={handleDirectDrop}
            data-testid="knowledge-base-page"
        >
            {/* Full-page drag-and-drop veil */}
            {pageDrag && (
                <div
                    onDragLeave={() => setPageDrag(false)}
                    onDrop={handleDirectDrop}
                    className="fixed inset-4 z-50 grid place-items-center rounded-3xl border-2 border-dashed border-primary bg-surface/90 backdrop-blur-sm"
                >
                    <div className="grid place-items-center gap-2 text-center">
                        <span className="grid size-14 place-items-center rounded-2xl bg-primary/12 text-primary">
                            <Upload className="size-7" />
                        </span>
                        <p className="text-base font-semibold text-label-1">{__('Drop to add to Knowledge Base')}</p>
                        <p className="text-xs text-label-2">{__('Documents are auto-indexed for RAG; images & media become reusable creation assets.')}</p>
                    </div>
                </div>
            )}

            {/* Serene Claude-style header: calm serif title + quiet storage badge + single "Add ▾" grouped menu */}
            <PageHeader title={__('Knowledge Base')}>
                <Tooltip
                    label={`${stats.indexed_chunks} fragment(s) vectorisés · ${stats.assets_count} asset(s) médias · ${usedPct}% du quota`}
                    side="bottom"
                >
                    <div
                        className="inline-flex h-9 max-w-full items-center gap-2 whitespace-nowrap rounded-lg px-2.5 text-xs text-label-2"
                        data-testid="kb-rag-storage"
                    >
                        <span
                            className={cn(
                                'size-1.5 shrink-0 rounded-full',
                                stats.vector_reachable ? 'bg-success' : 'bg-warning',
                            )}
                            aria-hidden
                        />
                        <span className="font-medium tabular-nums text-label-1">{formatBytes(stats.used_bytes)}</span>
                        <span className="tabular-nums text-label-3">/ {formatBytes(stats.quota_bytes)}</span>
                    </div>
                </Tooltip>

                <ActionMenuButton
                    label={__('Add')}
                    testId="kb-add-menu"
                    items={[
                        {
                            key: 'sop',
                            icon: ClipboardList,
                            label: __('Add Process (SOP)'),
                            disabled: creatingSop,
                            testId: 'kb-action-sop',
                            onSelect: async () => {
                                if (creatingSop) return;
                                setCreatingSop(true);
                                try {
                                    const created = await createBlankSop(base, { folderId });
                                    if (created?.id) navigate(`/app/knowledge/sop/${created.id}`, { state: { openInterview: true } });
                                } catch (err) {
                                    toast.error(humanError(err));
                                } finally {
                                    setCreatingSop(false);
                                }
                            },
                        },
                        {
                            key: 'files',
                            icon: FileUp,
                            label: __('Add Files'),
                            testId: 'kb-action-files',
                            onSelect: () => setFilesOpen(true),
                        },
                        {
                            key: 'url',
                            icon: Globe,
                            label: __('Add URL'),
                            testId: 'kb-action-url',
                            onSelect: () => setUrlOpen(true),
                        },
                        {
                            key: 'text',
                            icon: Type,
                            label: __('Create Text'),
                            testId: 'kb-action-text',
                            onSelect: () => setTextOpen(true),
                        },
                        { type: 'separator' },
                        {
                            key: 'folder',
                            icon: FolderPlus,
                            label: __('Create Folder'),
                            testId: 'kb-action-folder',
                            onSelect: () => setFolderDialog({ editing: null }),
                        },
                        {
                            key: 'sync',
                            icon: RefreshCw,
                            label: __('Sync Documents'),
                            disabled: syncing,
                            testId: 'kb-action-sync',
                            onSelect: handleSync,
                        },
                        {
                            key: 'rag',
                            icon: Sparkles,
                            label: __('Test AI search'),
                            testId: 'kb-test-rag',
                            onSelect: () => setRagOpen(true),
                        },
                    ]}
                />
            </PageHeader>

            {/* Search bar + Sort + View switcher */}
            <div className="grid min-w-0 gap-2.5">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <div className="relative min-w-[min(100%,15rem)] flex-1">
                        <Search className="pointer-events-none absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                        <Input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={__('Search Knowledge Base…')}
                            aria-label={__('Search Knowledge Base…')}
                            className="rounded-xl bg-surface pl-10 pr-9"
                        />
                        {query && (
                            <button
                                type="button"
                                onClick={() => setQuery('')}
                                aria-label={__('Clear')}
                                className="absolute right-2.5 top-1/2 grid size-6 -translate-y-1/2 place-items-center rounded-md text-label-3 hover:bg-fill-1 hover:text-label-1"
                            >
                                <X className="size-3.5" />
                            </button>
                        )}
                    </div>

                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button type="button" variant="outline" className="px-3.5 text-xs font-medium text-label-2">
                                <ArrowUpDown className="size-3.5" />
                                <span>{sortLabels[sort]}</span>
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuLabel>{__('Sort by')}</DropdownMenuLabel>
                            {Object.entries(sortLabels).map(([key, label]) => (
                                <DropdownMenuItem key={key} onSelect={() => setSort(key)}>
                                    <Check className={cn('size-3.5', sort === key ? 'opacity-100 text-primary' : 'opacity-0')} />
                                    {label}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    <div className="inline-flex h-9 items-center rounded-xl border border-stroke bg-surface p-0.5" role="group" aria-label={__('View mode')}>
                        <Tooltip label={__('List view')} side="bottom">
                            <button
                                type="button"
                                onClick={() => setViewMode('list')}
                                aria-pressed={viewMode === 'list'}
                                className={cn('grid size-8 place-items-center rounded-lg transition-colors', viewMode === 'list' ? 'bg-fill-2 text-label-1' : 'text-label-3 hover:text-label-1')}
                            >
                                <List className="size-4" />
                            </button>
                        </Tooltip>
                        <Tooltip label={__('Asset gallery')} side="bottom">
                            <button
                                type="button"
                                onClick={() => setViewMode('grid')}
                                aria-pressed={viewMode === 'grid'}
                                className={cn('grid size-8 place-items-center rounded-lg transition-colors', viewMode === 'grid' ? 'bg-fill-2 text-label-1' : 'text-label-3 hover:text-label-1')}
                            >
                                <LayoutGrid className="size-4" />
                            </button>
                        </Tooltip>
                    </div>
                </div>

                {/* Filter pill row (+ Type, + Creator, + RAG Status, + Tag) */}
                <div className="flex flex-wrap items-center gap-1.5">
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                className={cn(
                                    'inline-flex h-7 items-center gap-1 rounded-full border px-2.5 text-xs font-medium transition-colors',
                                    kind ? 'border-primary/40 bg-primary/10 text-primary' : 'border-stroke bg-surface text-label-2 hover:bg-fill-1 hover:text-label-1',
                                )}
                            >
                                <Plus className="size-3" />
                                {kind ? kindLabels[kind] : __('Type')}
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start">
                            {Object.entries(kindLabels).map(([key, label]) => (
                                <DropdownMenuItem key={key || 'all'} onSelect={() => setKind(key)}>
                                    <Check className={cn('size-3.5', kind === key ? 'opacity-100 text-primary' : 'opacity-0')} />
                                    {label}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    {creators.length > 0 && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <button
                                    type="button"
                                    className={cn(
                                        'inline-flex h-7 items-center gap-1 rounded-full border px-2.5 text-xs font-medium transition-colors',
                                        creatorId ? 'border-primary/40 bg-primary/10 text-primary' : 'border-stroke bg-surface text-label-2 hover:bg-fill-1 hover:text-label-1',
                                    )}
                                >
                                    <UserRound className="size-3" />
                                    {creatorId ? (creators.find((c) => c.id === creatorId)?.name || __('Creator')) : __('Creator')}
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
                                <DropdownMenuItem onSelect={() => setCreatorId('')}>
                                    <Check className={cn('size-3.5', !creatorId ? 'opacity-100 text-primary' : 'opacity-0')} />
                                    {__('Everyone')}
                                </DropdownMenuItem>
                                {creators.map((c) => (
                                    <DropdownMenuItem key={c.id} onSelect={() => setCreatorId(c.id)}>
                                        <Check className={cn('size-3.5', creatorId === c.id ? 'opacity-100 text-primary' : 'opacity-0')} />
                                        {c.name}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}

                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                className={cn(
                                    'inline-flex h-7 items-center gap-1 rounded-full border px-2.5 text-xs font-medium transition-colors',
                                    statusFilter ? 'border-primary/40 bg-primary/10 text-primary' : 'border-stroke bg-surface text-label-2 hover:bg-fill-1 hover:text-label-1',
                                )}
                            >
                                <Database className="size-3" />
                                {statusFilter ? STATUS_BADGE[statusFilter]?.label : __('RAG status')}
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start">
                            <DropdownMenuItem onSelect={() => setStatusFilter('')}>
                                <Check className={cn('size-3.5', !statusFilter ? 'opacity-100 text-primary' : 'opacity-0')} />
                                {__('All statuses')}
                            </DropdownMenuItem>
                            {Object.entries(STATUS_BADGE).map(([key, meta]) => (
                                <DropdownMenuItem key={key} onSelect={() => setStatusFilter(key)}>
                                    <Check className={cn('size-3.5', statusFilter === key ? 'opacity-100 text-primary' : 'opacity-0')} />
                                    {meta.label}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    {tags.length > 0 && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <button
                                    type="button"
                                    className={cn(
                                        'inline-flex h-7 items-center gap-1 rounded-full border px-2.5 text-xs font-medium transition-colors',
                                        tagFilter ? 'border-primary/40 bg-primary/10 text-primary' : 'border-stroke bg-surface text-label-2 hover:bg-fill-1 hover:text-label-1',
                                    )}
                                >
                                    <Tag className="size-3" />
                                    {tagFilter || __('Tags')}
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
                                <DropdownMenuItem onSelect={() => setTagFilter('')}>
                                    <Check className={cn('size-3.5', !tagFilter ? 'opacity-100 text-primary' : 'opacity-0')} />
                                    {__('All tags')}
                                </DropdownMenuItem>
                                {tags.slice(0, 20).map((t) => (
                                    <DropdownMenuItem key={t} onSelect={() => setTagFilter(t)}>
                                        <Check className={cn('size-3.5', tagFilter === t ? 'opacity-100 text-primary' : 'opacity-0')} />
                                        {t}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}

                    {hasFilters && (
                        <button
                            type="button"
                            onClick={() => { setQuery(''); setKind(''); setCreatorId(''); setStatusFilter(''); setTagFilter(''); }}
                            className="inline-flex h-7 items-center gap-1 rounded-full px-2 text-xs text-label-3 transition-colors hover:bg-fill-1 hover:text-label-1"
                        >
                            <X className="size-3" />{__('Reset')}
                        </button>
                    )}
                </div>
            </div>

            {/* Folder Breadcrumb Trail */}
            {breadcrumbs.length > 0 && (
                <nav className="flex flex-wrap items-center gap-1 text-xs text-label-2" aria-label={__('Folder navigation')}>
                    <button type="button" onClick={() => setFolderId(null)} className="rounded-md px-1.5 py-0.5 font-medium hover:bg-fill-1 hover:text-label-1">
                        {__('Knowledge Base')}
                    </button>
                    {breadcrumbs.map((f, idx) => (
                        <span key={f.id} className="inline-flex items-center gap-1">
                            <ChevronRight className="size-3.5 text-label-3" aria-hidden />
                            <button
                                type="button"
                                onClick={() => setFolderId(f.id)}
                                className={cn('rounded-md px-1.5 py-0.5', idx === breadcrumbs.length - 1 ? 'font-semibold text-label-1' : 'hover:bg-fill-1 hover:text-label-1')}
                            >
                                {f.name}
                            </button>
                        </span>
                    ))}
                </nav>
            )}

            {/* Folders Grid (for current directory level) */}
            {visibleFolders.length > 0 && (
                <div className="grid min-w-0 grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                    {visibleFolders.map((folder) => (
                        <div
                            key={folder.id}
                            className="group flex min-w-0 items-center gap-3 overflow-hidden rounded-xl border border-stroke bg-surface px-3.5 py-3 transition-colors hover:border-primary/40 hover:bg-fill-1/50"
                        >
                            <button
                                type="button"
                                onClick={() => setFolderId(folder.id)}
                                className="flex min-w-0 flex-1 items-center gap-3 overflow-hidden text-left"
                            >
                                <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary">
                                    <Folder className="size-[18px]" aria-hidden />
                                </span>
                                <span className="grid min-w-0 flex-1 overflow-hidden">
                                    <span title={folder.name} className="truncate text-sm font-medium text-label-1">{folder.name}</span>
                                    <span className="truncate text-xs text-label-3">
                                        {folder.items_count === 1 ? '1 élément' : `${folder.items_count} éléments`}
                                    </span>
                                </span>
                            </button>
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <IconButton size="sm" label={__('Folder actions')} className="opacity-0 group-hover:opacity-100 data-[state=open]:opacity-100">
                                        <MoreHorizontal />
                                    </IconButton>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem onSelect={() => setFolderDialog({ editing: folder })}>
                                        <Pencil />{__('Rename')}
                                    </DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem className="text-destructive focus:text-destructive" onSelect={() => deleteFolderQuick(folder)}>
                                        <Trash2 />{__('Delete')}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    ))}
                </div>
            )}

            {/* Main Content: Loading / Error / Empty / List or Asset Gallery */}
            {loading && !data && <Loading rows={4} />}
            {error && <LoadError error={error} retry={reload} />}

            {data && items.length === 0 && visibleFolders.length === 0 && (
                <div
                    className="grid place-items-center gap-3 rounded-2xl border border-stroke bg-surface px-6 py-16 text-center"
                    data-testid="kb-empty"
                >
                    <span className="grid size-12 place-items-center rounded-2xl border border-hairline bg-fill-1 text-label-2">
                        <FolderOpen className="size-5" aria-hidden />
                    </span>
                    <div className="grid gap-1">
                        <h2 className="text-sm font-semibold text-label-1">
                            {hasFilters ? __('No document matches your filters') : __('No documents found')}
                        </h2>
                        <p className="max-w-md text-xs leading-5 text-label-3">
                            {hasFilters
                                ? __('Try another keyword or clear your active filters.')
                                : __('Upload PDFs, Word docs, web pages, notes, or your company logos & visuals to power every AI creation.')}
                        </p>
                    </div>
                    {!hasFilters && (
                        <div className="flex flex-wrap justify-center gap-2 pt-1">
                            <Button type="button" size="sm" onClick={() => setFilesOpen(true)}><FileUp />{__('Add Files')}</Button>
                            <Button type="button" size="sm" variant="outline" onClick={() => setTextOpen(true)}><Type />{__('Create Text')}</Button>
                            <Button type="button" size="sm" variant="outline" onClick={() => setUrlOpen(true)}><Globe />{__('Add URL')}</Button>
                        </div>
                    )}
                </div>
            )}

            {data && items.length > 0 && viewMode === 'list' && (
                <div className="min-w-0 overflow-hidden rounded-2xl border border-stroke bg-surface" data-testid="kb-list">
                    <ul className="divide-y divide-hairline">
                        {items.map((item) => {
                            const meta = KIND_META[item.kind] || KIND_META.document;
                            const Icon = meta.icon;
                            const st = STATUS_BADGE[item.rag_status] || STATUS_BADGE.ready;
                            return (
                                <li
                                    key={item.id}
                                    className={cn(
                                        'group flex min-w-0 flex-col gap-2.5 px-4 py-3 transition-colors hover:bg-fill-1/60 sm:flex-row sm:items-center sm:gap-3',
                                        !item.active && 'opacity-60',
                                    )}
                                >
                                    <button
                                        type="button"
                                        onClick={() => openItem(item)}
                                        className="flex min-w-0 flex-1 items-center gap-3 overflow-hidden text-left"
                                    >
                                        {item.kind === 'image' && item.file_url ? (
                                            <span
                                                className="grid size-10 shrink-0 place-items-center overflow-hidden rounded-xl border border-hairline"
                                                style={{
                                                    backgroundImage: 'repeating-conic-gradient(var(--fill-1) 0% 25%, transparent 0% 50%)',
                                                    backgroundSize: '10px 10px',
                                                }}
                                            >
                                                <img src={item.file_url} alt="" loading="lazy" className="size-full object-cover" />
                                            </span>
                                        ) : (
                                            <span className={cn('grid size-10 shrink-0 place-items-center rounded-xl', meta.tone)}>
                                                <Icon className="size-[18px]" aria-hidden />
                                            </span>
                                        )}

                                        <span className="grid min-w-0 flex-1 gap-0.5 overflow-hidden">
                                            <span className="flex min-w-0 items-center gap-1.5">
                                                {item.pinned && <Pin className="size-3 shrink-0 text-primary" aria-hidden />}
                                                <span
                                                    title={item.title}
                                                    className="min-w-0 truncate text-sm font-medium text-label-1 group-hover:text-primary"
                                                >
                                                    {item.title}
                                                </span>
                                                {item.kind === 'sop' && (
                                                    <Badge variant={item.published_version > 0 ? 'success' : 'warning'} className="shrink-0 whitespace-nowrap">
                                                        {item.published_version > 0 ? `v${item.published_version}` : __('Draft')}
                                                    </Badge>
                                                )}
                                            </span>
                                            <span className="flex min-w-0 items-center gap-1.5 truncate text-xs text-label-3">
                                                <span className="shrink-0">{meta.label}</span>
                                                {item.folder_name && <span className="max-w-[14rem] truncate">· {item.folder_name}</span>}
                                                {item.creator_name && <span className="hidden max-w-[12rem] truncate md:inline">· {item.creator_name}</span>}
                                                <span className="hidden shrink-0 lg:inline">· {formatDate(item.updated_at)}</span>
                                            </span>
                                        </span>
                                    </button>

                                    <div className="flex shrink-0 items-center justify-end gap-2.5 sm:ml-auto">
                                        <span className="hidden whitespace-nowrap text-xs tabular-nums text-label-3 md:inline">{formatBytes(item.size_bytes)}</span>
                                        <Badge variant={st.variant} className="shrink-0 whitespace-nowrap">{st.label}</Badge>
                                        <Tooltip label={item.active ? __('Active in AI creations') : __('Excluded from AI creations')} side="top">
                                            <span>
                                                <Switch
                                                    checked={item.active}
                                                    onCheckedChange={() => toggleItemFlag(item, 'active')}
                                                    aria-label={__('Active in AI creations')}
                                                />
                                            </span>
                                        </Tooltip>
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <IconButton size="sm" label={__('Actions')}>
                                                    <MoreHorizontal />
                                                </IconButton>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                <DropdownMenuItem onSelect={() => openItem(item)}>
                                                    <Pencil />{__('Inspect & edit')}
                                                </DropdownMenuItem>
                                                <DropdownMenuItem onSelect={() => useInChat(item)}>
                                                    <Sparkles />{__('Use in a creation')}
                                                </DropdownMenuItem>
                                                <DropdownMenuItem onSelect={() => toggleItemFlag(item, 'pinned')}>
                                                    <Pin />{item.pinned ? __('Unpin') : __('Pin')}
                                                </DropdownMenuItem>
                                                {item.has_file && item.file_url && (
                                                    <DropdownMenuItem asChild>
                                                        <a href={`${item.file_url}?download=1`} download={item.original_name || true}>
                                                            <Download />{__('Download')}
                                                        </a>
                                                    </DropdownMenuItem>
                                                )}
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem className="text-destructive focus:text-destructive" onSelect={() => deleteItemQuick(item)}>
                                                    <Trash2 />{__('Delete')}
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}

            {data && items.length > 0 && viewMode === 'grid' && (
                <div className="grid min-w-0 grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="kb-grid">
                    {items.map((item) => {
                        const meta = KIND_META[item.kind] || KIND_META.document;
                        const Icon = meta.icon;
                        const st = STATUS_BADGE[item.rag_status] || STATUS_BADGE.ready;
                        return (
                            <div
                                key={item.id}
                                className={cn(
                                    'group flex min-w-0 flex-col overflow-hidden rounded-2xl border border-stroke bg-surface transition-all duration-200 hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-float',
                                    !item.active && 'opacity-60',
                                )}
                            >
                                <button
                                    type="button"
                                    onClick={() => openItem(item)}
                                    className="relative flex aspect-[16/10] w-full items-center justify-center overflow-hidden border-b border-hairline bg-fill-1/40"
                                    style={item.kind === 'image' ? {
                                        backgroundImage: 'repeating-conic-gradient(var(--fill-1) 0% 25%, transparent 0% 50%)',
                                        backgroundSize: '14px 14px',
                                    } : undefined}
                                >
                                    {item.kind === 'image' && item.file_url ? (
                                        <img src={item.file_url} alt={item.title} loading="lazy" className="max-h-full max-w-full object-contain p-2 transition-transform duration-300 group-hover:scale-[1.03]" />
                                    ) : (
                                        <span className={cn('grid size-12 place-items-center rounded-2xl', meta.tone)}>
                                            <Icon className="size-6" aria-hidden />
                                        </span>
                                    )}
                                    <span className="absolute left-2.5 top-2.5 flex items-center gap-1">
                                        <Badge variant={st.variant} className="whitespace-nowrap bg-surface/95 shadow-2xs backdrop-blur-sm">{st.label}</Badge>
                                    </span>
                                    {item.pinned && (
                                        <span className="absolute right-2.5 top-2.5 grid size-6 place-items-center rounded-full bg-surface/95 text-primary shadow-2xs">
                                            <Pin className="size-3" />
                                        </span>
                                    )}
                                </button>
                                <div className="flex min-w-0 flex-1 flex-col gap-2 p-3.5">
                                    <button type="button" onClick={() => openItem(item)} className="grid min-w-0 gap-1 overflow-hidden text-left">
                                        <span title={item.title} className="truncate text-sm font-semibold text-label-1 group-hover:text-primary">{item.title}</span>
                                    </button>
                                    <div className="mt-auto flex min-w-0 items-center justify-between gap-2 border-t border-hairline pt-2.5 text-xs text-label-3">
                                        <span className="min-w-0 truncate tabular-nums">
                                            {[meta.label, item.width && item.height ? `${item.width}×${item.height}` : formatBytes(item.size_bytes)].join(' · ')}
                                        </span>
                                        <div className="flex shrink-0 items-center gap-1">
                                            <IconButton size="sm" tooltip="top" label={__('Use in a creation')} onClick={() => useInChat(item)}>
                                                <Sparkles className="text-primary" />
                                            </IconButton>
                                            <Tooltip label={item.active ? __('Active in AI creations') : __('Excluded from AI creations')} side="top">
                                                <span>
                                                    <Switch
                                                        checked={item.active}
                                                        onCheckedChange={() => toggleItemFlag(item, 'active')}
                                                        aria-label={__('Active in AI creations')}
                                                    />
                                                </span>
                                            </Tooltip>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {/* Modals & Right Inspector */}
            <AddUrlDialog open={urlOpen} onOpenChange={setUrlOpen} base={base} folders={folders} defaultFolderId={folderId} onCreated={reload} />
            <UploadFilesDialog open={filesOpen} onOpenChange={setFilesOpen} base={base} folders={folders} defaultFolderId={folderId} onCreated={reload} />
            <CreateTextDialog open={textOpen} onOpenChange={setTextOpen} base={base} folders={folders} defaultFolderId={folderId} onCreated={reload} />
            <FolderDialog
                open={folderDialog !== null}
                onOpenChange={(next) => !next && setFolderDialog(null)}
                base={base}
                folders={folders}
                editing={folderDialog?.editing || null}
                defaultParentId={folderId}
                onSaved={reload}
            />
            <RagPlaygroundDialog open={ragOpen} onOpenChange={setRagOpen} base={base} onOpenItem={setInspectId} />
            <ItemInspector
                itemId={inspectId}
                base={base}
                folders={folders}
                onClose={() => setInspectId(null)}
                onChanged={reload}
                onUseInChat={useInChat}
            />
        </div>
    );
}
