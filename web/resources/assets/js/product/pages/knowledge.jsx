import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { IconArrowsUpDown as ArrowUpDown, IconBook2 as BookOpenText, IconCheck as Check, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconClipboardList as ClipboardList, IconPresentation as Presentation, IconDatabase as Database, IconDownload as Download, IconExternalLink as ExternalLink, IconEye as Eye, IconEyeOff as EyeOff, IconFileText as FileText, IconFileUpload as FileUp, IconMovie as Film, IconFolder as Folder, IconFolderOpen as FolderOpen, IconFolderPlus as FolderPlus, IconWorld as Globe, IconPhoto as ImageIcon, IconLayoutGrid as LayoutGrid, IconLayout as LayoutTemplate, IconList as List, IconLoader2 as Loader2, IconDots as MoreHorizontal, IconMusic as Music, IconPencil as Pencil, IconPin as Pin, IconPlus as Plus, IconRefresh as RefreshCw, IconSearch as Search, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconTag as Tag, IconTrash as Trash2, IconTypography as Type, IconUpload as Upload, IconUser as UserRound, IconUsers as Users, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { AudioFile, VideoFile } from '../media/VideoFile.jsx';
import { ConfirmDialog, EmptyState, LoadError, Loading, NextStep } from '../common';
import { api, canSeeTeams, cn, humanError, upload, useResource } from '../lib';
import { downloadDocx, downloadSlidesPdf, downloadSlidesPptx } from '../canvas/slide-export.js';
import { useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import {
    AdaptiveContextMenu, DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger, MenuDivider, MenuPanel, MenuRowItem, createContextAnchor,
} from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Label, SearchField, Textarea } from '../ui/input';
import { Badge } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';
import { ARTIFACT_CREATION_TILES, createBlankSop } from './sop-studio';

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
    sop: { label: 'Procédure', icon: ClipboardList, tone: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' },
    presentation: { label: 'Présentation', icon: Presentation, tone: 'bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)]' },
    document: { label: 'Document', icon: FileText, tone: 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]' },
    text: { label: 'Texte', icon: Type, tone: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' },
    url: { label: 'URL', icon: Globe, tone: 'bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)]' },
    image: { label: 'Visuel', icon: ImageIcon, tone: 'bg-[var(--ds-tint-yellow-bg)] text-[var(--ds-tint-yellow-fg)]' },
    audio: { label: 'Audio', icon: Music, tone: 'bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)]' },
    video: { label: 'Vidéo', icon: Film, tone: 'bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)]' },
};

const STATUS_BADGE = {
    indexed: { label: 'Lu par l’agent', variant: 'success', dot: 'bg-[var(--ds-green)]' },
    ready: { label: 'Prêt', variant: 'default', dot: 'bg-[var(--ds-text-muted)]' },
    pending: { label: 'En attente', variant: 'warning', dot: 'bg-[var(--ds-yellow)]' },
    failed: { label: 'Erreur', variant: 'destructive', dot: 'bg-[var(--ds-danger)]' },
};

const ACCEPT_FILES = '.pdf,.docx,.txt,.md,.markdown,.csv,.json,.html,.xml,.png,.jpg,.jpeg,.webp,.gif,.svg,.mp3,.wav,.m4a,.ogg,.mp4,.webm,.mov';

function decodeHtmlEntities(str) {
    if (!str || !String(str).includes('&')) return str || '';
    return String(str)
        .replace(/&amp;/g, '&')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"')
        .replace(/&#0?39;|&apos;/g, "'")
        .replace(/&nbsp;/g, ' ');
}

/** A presentation is a document of the SOP editor read as slides: its own badge, tab and colour. */
function knowledgeStatus(item) {
    if (item.kind === 'sop' && !item.published_version) {
        return { ...STATUS_BADGE.ready, label: __('Draft') };
    }
    if (item.rag_status === 'indexed' && !(item.chunk_count > 0)) return STATUS_BADGE.ready;
    return STATUS_BADGE[item.rag_status] || STATUS_BADGE.ready;
}

function kindKey(item) {
    return item?.kind === 'sop' && item.sop_meta?.layout === 'slides' ? 'presentation' : item?.kind;
}

function kbCoverWash(item) {
    if (kindKey(item) === 'presentation') return 'bg-[var(--ds-tint-violet-tile)]';
    if (item.kind === 'sop') {
        return item.published_version > 0
            ? 'bg-[var(--ds-tint-blue-tile)]'
            : 'bg-[var(--ds-tint-orange-tile)]';
    }
    if (item.kind === 'document') return 'bg-[var(--ds-tint-blue-tile)]';
    if (item.kind === 'url') return 'bg-[var(--ds-tint-aqua-tile)]';
    if (item.kind === 'text') return 'bg-[var(--ds-tint-violet-tile)]';
    if (item.kind === 'audio') return 'bg-[var(--ds-tint-yellow-tile)]';
    if (item.kind === 'video') return 'bg-[var(--ds-tint-aqua-tile)]';
    return 'bg-[var(--ds-surface-0)]';
}

function urlDomain(sourceUrl) {
    if (!sourceUrl) return '';
    try {
        return new URL(sourceUrl).hostname.replace(/^www\./, '');
    } catch {
        return sourceUrl;
    }
}

/** Two-sheet stacked paper miniature echoing Claude Artifacts & /app/sops cards. */
function KbPaperMiniature({ item }) {
    const lines = Array.isArray(item.preview_lines) ? item.preview_lines : [];
    const meta = KIND_META[kindKey(item)] || KIND_META.document;
    const Icon = meta.icon;
    const host = item.kind === 'url' ? urlDomain(item.source_url) : '';

    return (
        <div className="relative h-full w-full overflow-hidden">
            {/* Back tilted ghost sheet for subtle depth */}
            <div
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-7 top-4 bottom-[-14px] origin-bottom-left rotate-[-2deg] rounded-t-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)]/70"
            />
            {/* Front live document miniature sheet (pure paper, zero vertical bounce, 36px bottom fade) */}
            <div className="relative mx-5 mt-4 flex h-[calc(100%-8px)] flex-col overflow-hidden rounded-t-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-4 pb-4 pt-3.5">
                <p
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="mb-1.5 line-clamp-1 text-[12.5px] font-semibold leading-snug text-[var(--ds-text-primary)]"
                >
                    {decodeHtmlEntities(item.title)}
                </p>

                {lines.length > 0 ? (
                    <div className="grid gap-1 overflow-hidden">
                        {lines.slice(0, 5).map((ln, idx) => (
                            ln.type === 'h' ? (
                                <p key={idx} className="mt-0.5 truncate text-[12px] font-semibold leading-[1.35] text-[var(--ds-text-primary)]/90">
                                    {decodeHtmlEntities(ln.text)}
                                </p>
                            ) : ln.type === 'li' ? (
                                <p key={idx} className="flex items-start gap-1.5 truncate text-[12px] leading-[1.4] text-[var(--ds-text-secondary)]">
                                    <span className="mt-[4px] size-1 shrink-0 rounded-full bg-[var(--ds-text-muted)]/70" aria-hidden />
                                    <span className="truncate">{decodeHtmlEntities(ln.text)}</span>
                                </p>
                            ) : (
                                <p key={idx} className="truncate text-[12px] leading-[1.4] text-[var(--ds-text-secondary)]/90">
                                    {decodeHtmlEntities(ln.text)}
                                </p>
                            )
                        ))}
                    </div>
                ) : (
                    <div className="mt-1 grid gap-1.5">
                        <div className="flex items-center gap-1.5 text-[12px] font-medium text-[var(--ds-text-secondary)]">
                            <Icon className="size-3 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                            <span className="truncate">
                                {host || item.original_name || meta.label}
                            </span>
                        </div>
                        <span className="h-1.5 w-4/5 rounded-full bg-[var(--ds-fill-nav-active)]" />
                        <span className="h-1.5 w-3/5 rounded-full bg-[var(--ds-fill-nav-active)]/70" />
                    </div>
                )}

                {/* Soft bottom paper fade (36 px, DESIGN.md Section 4.3) */}
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 h-9 bg-gradient-to-t from-[var(--ds-surface-2)] via-[var(--ds-surface-2)]/85 to-transparent"
                />
            </div>
        </div>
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
                    <label className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 px-3.5 py-2.5 text-sm">
                        <span className="grid gap-0.5">
                            <span className="font-medium text-[var(--ds-text-primary)]">{__('Pin as priority context')}</span>
                            <span className="text-xs text-[var(--ds-text-muted)]">{__('Highlighted automatically in every creation conversation.')}</span>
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
                            dragging ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/5' : 'border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 hover:border-[var(--ds-border-strong)] hover:bg-[var(--ds-fill-ghost-hover)]/80',
                        )}
                    >
                        <span className="grid size-11 place-items-center rounded-xl bg-[var(--ds-surface-1)] text-[var(--ds-brand)] ring-1 ring-[var(--ds-border)]">
                            <Upload className="size-5" aria-hidden />
                        </span>
                        <div className="grid gap-0.5">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Drop your files or assets here, or click to browse')}</p>
                            <p className="text-xs text-[var(--ds-text-muted)]">PDF, DOCX, MD, TXT, CSV, JSON · PNG, JPG, WebP, SVG · MP3, WAV, MP4 (max 25 Mo/fichier)</p>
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
                        <ul className="chat-scroll grid max-h-40 min-w-0 gap-1.5 overflow-y-auto rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/30 p-2">
                            {files.map((f, idx) => (
                                <li key={`${f.name}-${idx}`} className="flex min-w-0 items-center justify-between gap-2 overflow-hidden rounded-lg bg-[var(--ds-surface-1)] px-2.5 py-1.5 text-xs ring-1 ring-[var(--ds-border-divider)]">
                                    <span className="min-w-0 flex-1 truncate font-medium text-[var(--ds-text-primary)]">{f.name}</span>
                                    <span className="shrink-0 whitespace-nowrap tabular-nums text-[var(--ds-text-muted)]">{formatBytes(f.size)}</span>
                                    <button
                                        type="button"
                                        onClick={() => setFiles((prev) => prev.filter((_, i) => i !== idx))}
                                        aria-label={__('Remove')}
                                        className="grid hit size-5 shrink-0 place-items-center rounded text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]"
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
                        <SearchField
                            autoFocus
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder={__('Ex.: What are our brand colors and logo rules?')}
                        />
                    </div>
                    <Button type="submit" busy={busy} disabled={!q.trim()}><Sparkles />{__('Search')}</Button>
                </form>

                {result && (
                    <div className="chat-scroll mt-2 grid max-h-[55vh] gap-4 overflow-y-auto pr-1">
                        <div className="flex items-center justify-between text-xs text-[var(--ds-text-muted)]">
                            <span>
                                {result.chunks.length} extrait(s) · {result.assets.length} asset(s)
                            </span>
                            <Badge variant="outline">
                                {result.mode === 'hybrid' ? 'Par le sens et par les mots' : result.mode === 'sparse' ? 'Qdrant mots-clés' : 'Recherche lexicale'}
                            </Badge>
                        </div>

                        {result.assets.length > 0 && (
                            <div className="grid min-w-0 gap-2">
                                <p className="text-xs font-semibold text-[var(--ds-text-secondary)]">{__('Matching company assets')}</p>
                                <div className="grid min-w-0 gap-2 sm:grid-cols-2">
                                    {result.assets.map((asset) => (
                                        <button
                                            key={asset.id}
                                            type="button"
                                            onClick={() => { onOpenChange(false); onOpenItem(asset.id); }}
                                            className="flex min-w-0 items-center gap-3 overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-2 text-left transition-colors hover:border-[var(--ds-brand)]/40 hover:bg-[var(--ds-fill-ghost-hover)]"
                                        >
                                            {asset.kind === 'image' && asset.file_url ? (
                                                <img src={asset.file_url} alt="" className="size-11 shrink-0 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] object-cover" />
                                            ) : (
                                                <span className="grid size-11 shrink-0 place-items-center rounded-lg bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]">
                                                    {asset.kind === 'video' ? <Film className="size-4" /> : <Music className="size-4" />}
                                                </span>
                                            )}
                                            <span className="grid min-w-0 flex-1 gap-0.5 overflow-hidden">
                                                <span className="truncate text-xs font-medium text-[var(--ds-text-primary)]">{asset.title}</span>
                                                <span className="truncate text-[12px] text-[var(--ds-text-muted)]">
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
                                <p className="text-xs font-semibold text-[var(--ds-text-secondary)]">{__('Retrieved RAG passages')}</p>
                                {result.chunks.map((chunk) => (
                                    <button
                                        key={chunk.chunk_id}
                                        type="button"
                                        onClick={() => { onOpenChange(false); onOpenItem(chunk.item_id); }}
                                        className="grid min-w-0 w-full gap-1.5 overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-3 text-left transition-colors hover:border-[var(--ds-brand)]/40 hover:bg-[var(--ds-fill-ghost-hover)]/60"
                                    >
                                        <div className="flex min-w-0 items-center justify-between gap-2">
                                            <span className="min-w-0 flex-1 truncate text-xs font-semibold text-[var(--ds-text-primary)]">{chunk.label}</span>
                                            <span className="shrink-0 rounded-full bg-[var(--ds-brand)]/10 px-2 py-0.5 text-[12px] font-medium tabular-nums text-[var(--ds-brand)]">
                                                {Math.round(Math.min(1, chunk.score) * 100)}%
                                            </span>
                                        </div>
                                        <p className="line-clamp-4 break-words whitespace-pre-line text-xs leading-5 text-[var(--ds-text-secondary)]">{chunk.excerpt}</p>
                                    </button>
                                ))}
                            </div>
                        ) : (
                            <p className="py-6 text-center text-sm text-[var(--ds-text-muted)]">{__('No relevant passage found for this query.')}</p>
                        )}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** Right Inspector Drawer for viewing (and, for creators, editing, tagging, syncing, and using an item in AI creations). */
function ItemInspector({ itemId, base, folders, onClose, onChanged, onUseInChat, readOnly = false }) {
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
    const [learnerVisible, setLearnerVisible] = useState(false);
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
        setLearnerVisible(Boolean(item.learner_visible));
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
            if (item.kind !== 'sop') {
                payload.learner_visible = learnerVisible;
            }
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

    const kind = item ? (KIND_META[kindKey(item)] || KIND_META.document) : null;
    const statusInfo = item ? (knowledgeStatus(item)) : null;
    const sourceHost = item?.source_url ? (() => {
        try { return new URL(item.source_url).hostname.replace(/^www\./, ''); } catch { return item.source_url; }
    })() : null;

    return (
        <Dialog open={Boolean(itemId)} onOpenChange={(next) => !next && onClose()}>
            <SheetContent
                side="right"
                title={item?.title || __('Details')}
                className="w-full max-w-xl overflow-hidden border-l border-[var(--ds-border)] bg-[var(--ds-surface-1)]"
            >
                <div className="min-w-0 shrink-0 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                    <div className="min-w-0 px-6 pt-5 pb-3 pr-14">
                        <h2 className="truncate text-[16px] font-semibold tracking-tight text-[var(--ds-text-primary)]">
                            {item?.title || __('Details')}
                        </h2>
                        {item && (
                            <div className="mt-1 flex min-w-0 items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                {!readOnly && statusInfo && (
                                    <>
                                        <span className="inline-flex shrink-0 items-center gap-1.5 font-medium text-[var(--ds-text-secondary)]">
                                            <span className={cn('size-1.5 rounded-full', statusInfo.dot)} aria-hidden />
                                            {statusInfo.label}
                                        </span>
                                        <span aria-hidden>·</span>
                                    </>
                                )}
                                <span className="shrink-0">
                                    {`${kind.label} · ${formatBytes(item.size_bytes)}${item.width && item.height ? ` · ${item.width}×${item.height}` : ''}`}
                                </span>
                                {item.source_url && sourceHost && (
                                    <>
                                        <span aria-hidden>·</span>
                                        <a
                                            href={item.source_url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex min-w-0 items-center gap-1 text-[var(--ds-text-secondary)] transition-colors hover:text-[var(--ds-brand)]"
                                        >
                                            <span className="truncate">{sourceHost}</span>
                                            <ExternalLink className="size-3 shrink-0" aria-hidden />
                                        </a>
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                    {item && (
                        <div className="flex min-w-0 flex-nowrap items-center justify-between gap-2 px-6 pb-2.5">
                            {!readOnly ? (
                                <div className="-mb-2.5 flex min-w-0 shrink-0 items-center gap-1">
                                    {[
                                        ['details', __('Settings')],
                                        ['chunks', `Extraits (${item.chunks?.length || 0})`],
                                    ].map(([key, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            onClick={() => setTab(key)}
                                            className={cn(
                                                'relative whitespace-nowrap px-2 py-2 text-xs font-medium transition-colors',
                                                tab === key
                                                    ? 'text-[var(--ds-text-primary)] after:absolute after:inset-x-0 after:bottom-0 after:h-[2px] after:bg-[var(--ds-brand)]'
                                                    : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                            )}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>
                            ) : <div />}
                            <div className="flex shrink-0 items-center gap-1.5">
                                {!readOnly && item.kind === 'url' && (
                                    <IconButton
                                        size="sm"
                                        label={__('Sync now')}
                                        tooltip="bottom"
                                        disabled={syncing}
                                        onClick={syncOne}
                                    >
                                        <RefreshCw className={cn(syncing && 'animate-spin')} />
                                    </IconButton>
                                )}
                                {item.has_file && item.file_url && (
                                    readOnly ? (
                                        <Button asChild size="sm" variant="outline">
                                            <a href={`${item.file_url}?download=1`} download={item.original_name || true}>
                                                <Download className="size-3.5" />{__('Download')}
                                            </a>
                                        </Button>
                                    ) : (
                                        <Tooltip label={__('Download')} side="bottom">
                                            <Button asChild size="icon-sm" variant="ghost" className="text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]">
                                                <a href={`${item.file_url}?download=1`} download={item.original_name || true} aria-label={__('Download')}>
                                                    <Download className="size-4" />
                                                </a>
                                            </Button>
                                        </Tooltip>
                                    )
                                )}
                                {readOnly && item.source_url && (
                                    <Button asChild size="sm" variant="outline">
                                        <a href={item.source_url} target="_blank" rel="noopener noreferrer">
                                            <ExternalLink className="size-3.5" />{__('Open link')}
                                        </a>
                                    </Button>
                                )}
                                {!readOnly && (
                                    <Button type="button" size="sm" onClick={() => onUseInChat(item)} className="whitespace-nowrap">
                                        <Sparkles />{__('Use in a creation')}
                                    </Button>
                                )}
                            </div>
                        </div>
                    )}
                </div>
                <div className="min-w-0 flex-1 overflow-y-auto px-6 py-5">
                {loading && !item && <Loading rows={4} />}
                {error && <LoadError error={error} retry={reload} />}
                {item && (
                    <div className="grid min-w-0 gap-5 pb-4">
                        {!readOnly && item.rag_error && (
                            <p className="rounded-xl border border-[var(--ds-danger)]/25 bg-[var(--ds-danger)]/5 px-3 py-2 text-xs text-[var(--ds-danger)]">
                                {item.rag_error}
                            </p>
                        )}

                        {/* Live visual / media preview */}
                        {item.kind === 'image' && item.file_url && (
                            <div
                                className="flex max-h-64 items-center justify-center overflow-hidden rounded-2xl border border-[var(--ds-border)] p-4"
                                style={{
                                    backgroundImage: 'repeating-conic-gradient(var(--ds-fill-ghost-hover) 0% 25%, transparent 0% 50%)',
                                    backgroundSize: '16px 16px',
                                }}
                            >
                                <img src={item.file_url} alt={item.title} className="max-h-56 max-w-full rounded-lg object-contain" />
                            </div>
                        )}
                        {item.kind === 'audio' && item.file_url && (
                            <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/50 p-3">
                                <AudioFile src={item.file_url} />
                            </div>
                        )}
                        {item.kind === 'video' && item.file_url && (
                            <div className="overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-0)]">
                                <VideoFile src={item.file_url} ratio={16 / 9} className="rounded-none border-0" />
                            </div>
                        )}

                        {readOnly ? (
                            <div className="grid min-w-0 gap-4">
                                {(item.folder_name || (item.tags && item.tags.length > 0)) && (
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {item.folder_name && (
                                            <Badge variant="outline" className="gap-1">
                                                <Folder className="size-3" />
                                                {item.folder_name}
                                            </Badge>
                                        )}
                                        {(item.tags || []).map((t) => (
                                            <Badge key={t} variant="outline" className="gap-1">
                                                <Tag className="size-3" />
                                                {t}
                                            </Badge>
                                        ))}
                                    </div>
                                )}
                                {item.description && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Description')}</p>
                                        <p className="whitespace-pre-line text-sm leading-6 text-[var(--ds-text-secondary)]">{item.description}</p>
                                    </div>
                                )}
                                {item.extracted_text ? (
                                    <div className="grid min-w-0 gap-1.5">
                                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Content')}</p>
                                        <pre className="chat-scroll max-h-[55vh] overflow-y-auto whitespace-pre-wrap break-words rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-3.5 font-sans text-xs leading-5 text-[var(--ds-text-secondary)]">
                                            {item.extracted_text.slice(0, 12000)}
                                            {item.extracted_text.length > 12000 ? '\n…' : ''}
                                        </pre>
                                    </div>
                                ) : null}
                            </div>
                        ) : (
                            <>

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
                                            <label className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2 text-xs">
                                                <span className="grid gap-0.5">
                                                    <span className="font-medium text-[var(--ds-text-primary)]">{__('Active for AI creations')}</span>
                                                    <span className="text-[var(--ds-text-muted)]">{__('Disable to keep stored without feeding the AI.')}</span>
                                                </span>
                                                <Switch checked={active} onCheckedChange={setActive} />
                                            </label>
                                            <label className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2 text-xs">
                                                <span className="grid gap-0.5">
                                                    <span className="font-medium text-[var(--ds-text-primary)]">{__('Pin as priority context')}</span>
                                                    <span className="text-[var(--ds-text-muted)]">{__('Always surfaced first to the Creator AI.')}</span>
                                                </span>
                                                <Switch checked={pinned} onCheckedChange={setPinned} />
                                            </label>
                                            {item.kind !== 'sop' && (
                                                <label className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2 text-xs">
                                                    <span className="grid gap-0.5">
                                                        <span className="font-medium text-[var(--ds-text-primary)]">{__('Visible to collaborators')}</span>
                                                        <span className="text-[var(--ds-text-muted)]">{__('Private by default (AI only). Enable to share in the learners’ Knowledge Base.')}</span>
                                                    </span>
                                                    <Switch checked={learnerVisible} onCheckedChange={setLearnerVisible} />
                                                </label>
                                            )}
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
                                                <pre className="chat-scroll max-h-56 overflow-y-auto whitespace-pre-wrap break-words rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-3 font-sans text-xs leading-5 text-[var(--ds-text-secondary)]">
                                                    {item.extracted_text.slice(0, 6000)}
                                                    {item.extracted_text.length > 6000 ? '\n…' : ''}
                                                </pre>
                                            </div>
                                        ) : null}

                                        <div className="flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-4">
                                            <ConfirmDialog
                                                trigger={<Button type="button" variant="outline" size="sm" className="text-[var(--ds-danger)]"><Trash2 />{__('Delete')}</Button>}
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
                                            <p className="py-8 text-center text-xs text-[var(--ds-text-muted)]">{__('No RAG chunk generated for this item yet.')}</p>
                                        ) : item.chunks.map((chunk) => (
                                            <div key={chunk.id} className="grid min-w-0 gap-1 overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3">
                                                <div className="flex min-w-0 items-center justify-between gap-2 text-[12px]">
                                                    <span className="min-w-0 flex-1 truncate font-semibold text-[var(--ds-text-primary)]">
                                                        #{chunk.position + 1} · {chunk.label}
                                                    </span>
                                                    <Badge variant={chunk.indexed ? 'success' : 'outline'} className="shrink-0 whitespace-nowrap">
                                                        {chunk.indexed ? 'Qdrant' : 'Local'}
                                                    </Badge>
                                                </div>
                                                <p className="break-words whitespace-pre-line text-xs leading-5 text-[var(--ds-text-secondary)]">{chunk.body}</p>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </>
                        )}
                    </div>
                )}
                </div>
            </SheetContent>
        </Dialog>
    );
}

/** Enterprise Knowledge Base & Company Assets workbench (/app/knowledge). Shared by Creators (full management) and Learners (read-only + invited co-editing). */
export function KnowledgeBase() {
    const { role, view, workspace } = useSession();
    const navigate = useNavigate();
    const { create: createChat } = useConversations();
    const isCreator = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}/knowledge`;

    const [query, setQuery] = useState('');
    const [debouncedQ, setDebouncedQ] = useState('');
    const [kind, setKind] = useState('');
    const [creatorId, setCreatorId] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [tagFilter, setTagFilter] = useState('');
    const [sort, setSort] = useState('recent');
    const [folderId, setFolderId] = useState(null);
    const [viewMode, setViewMode] = useState('grid');
    const [searchOpen, setSearchOpen] = useState(false);
    const searchInputRef = useRef(null);

    const [creatingSop, setCreatingSop] = useState(false);
    const [urlOpen, setUrlOpen] = useState(false);
    const [filesOpen, setFilesOpen] = useState(false);
    const [textOpen, setTextOpen] = useState(false);
    const [folderDialog, setFolderDialog] = useState(null); // null | { editing: folder | null }
    const [ragOpen, setRagOpen] = useState(false);
    const [inspectId, setInspectId] = useState(null);
    // From the search of the application: the page opens on the document chosen there.
    const { state: asked, key: visit } = useLocation();
    useEffect(() => {
        if (asked?.open) {
            setInspectId(asked.open);
        }
    }, [visit]); // eslint-disable-line react-hooks/exhaustive-deps
    const [syncing, setSyncing] = useState(false);
    const [pageDrag, setPageDrag] = useState(false);

    const { data: sopTemplatesData } = useResource(
        () => (isCreator ? api('GET', `${base}/sop/templates`).then((r) => r.data || []).catch(() => []) : []),
        `kb-sop-templates-${workspace.id}-${isCreator ? 'c' : 'l'}`,
    );
    const customSopTemplates = useMemo(
        () => (sopTemplatesData || []).filter((t) => t.is_custom),
        [sopTemplatesData],
    );
    const sopTemplateItems = useMemo(() => ARTIFACT_CREATION_TILES(), []);

    useEffect(() => {
        if (searchOpen) {
            searchInputRef.current?.focus();
        }
    }, [searchOpen]);

    useEffect(() => {
        const t = setTimeout(() => setDebouncedQ(query.trim()), 220);
        return () => clearTimeout(t);
    }, [query]);

    const params = useMemo(() => {
        const sp = new URLSearchParams();
        if (debouncedQ) sp.set('q', debouncedQ);
        if (kind) sp.set('kind', kind);
        if (creatorId) sp.set('created_by', creatorId);
        if (isCreator && statusFilter) sp.set('status', statusFilter);
        if (tagFilter) sp.set('tag', tagFilter);
        if (sort && sort !== 'recent') sp.set('sort', sort);
        // Only filter by folder when not actively searching globally.
        if (!debouncedQ && !kind && !creatorId && !(isCreator && statusFilter) && !tagFilter) {
            sp.set('folder_id', folderId || 'root');
        } else if (folderId) {
            sp.set('folder_id', folderId);
        }
        return sp.toString();
    }, [debouncedQ, kind, creatorId, isCreator, statusFilter, tagFilter, sort, folderId]);

    const { data, error, loading, reload } = useResource(
        () => api('GET', `${base}${params ? `?${params}` : ''}`),
        `${workspace.id}:${view || role}:${params}`,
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
            navigate(
                isCreator ? `/app/knowledge/sop/${item.id}` : `/app/sops/${item.id}`,
                { state: { from: '/app/knowledge' } },
            );
            return;
        }
        setInspectId(item.id);
    }, [isCreator, navigate]);

    const useInChat = (item) => {
        const prompt = ['image', 'audio', 'video'].includes(item.kind)
            ? `Crée une vidéo / formation en utilisant notre asset d'entreprise « ${item.title} » issu de la base de connaissances.`
            : `En t'appuyant sur notre document « ${item.title} » dans la base de connaissances, aide-moi à créer une formation claire et fidèle à nos procédures.`;
        setInspectId(null);
        createChat(prompt);
    };

    const handleCreatePresentation = async () => {
        if (creatingSop) return;
        setCreatingSop(true);
        try {
            const created = await createBlankSop(base, { folderId, layout: 'slides' });
            if (created?.id) navigate(`/app/knowledge/sop/${created.id}`);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingSop(false);
        }
    };

    const handleCreateSop = async (templateId = 'blank') => {
        if (creatingSop) return;
        const tpl = typeof templateId === 'string' ? templateId : 'blank';
        setCreatingSop(true);
        try {
            const created = await createBlankSop(base, { folderId, template: tpl });
            if (created?.id) navigate(`/app/knowledge/sop/${created.id}`, { state: { openInterview: tpl === 'blank' } });
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingSop(false);
        }
    };

    const usedPct = Math.min(100, Math.round((100 * stats.used_bytes) / Math.max(1, stats.quota_bytes)));
    const activeStatusFilter = isCreator ? statusFilter : '';
    const hasFilters = Boolean(debouncedQ || kind || creatorId || activeStatusFilter || tagFilter);
    const hasPopoverFilter = Boolean(
        (kind && !['', 'knowledge', 'sop', 'presentation', 'assets'].includes(kind))
        || creatorId
        || activeStatusFilter
        || tagFilter
        || sort !== 'recent',
    );

    const sortLabels = { recent: __('Most recent'), title: __('Title'), size: __('Size'), kind: __('Type') };
    const kindLabels = {
        '': __('All types'),
        sop: 'Procédures',
        presentation: __('Presentations'),
        knowledge: __('Documents, URLs & Texts'),
        assets: __('Visual & media assets'),
        document: __('Files (PDF, DOCX, MD…)'),
        url: __('Web URLs'),
        text: __('Text notes'),
        image: __('Images & Logos'),
        audio: __('Audio'),
        video: __('Video'),
    };

    const [ctxMenu, setCtxMenu] = useState(null);

    const creationTiles = [
        {
            id: 'files',
            label: __('Add Files'),
            icon: FileUp,
            tileBg: 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)] hover:bg-[var(--ds-tint-blue-tile)]',
            onClick: () => setFilesOpen(true),
            busy: false,
            testId: 'kb-tile-files',
        },
        {
            id: 'sop',
            label: 'Procédure',
            icon: ClipboardList,
            tileBg: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)] hover:bg-[var(--ds-tint-orange-tile)]',
            onClick: handleCreateSop,
            busy: creatingSop,
            testId: 'kb-tile-sop',
        },
        {
            id: 'presentation',
            label: __('Create a presentation'),
            icon: Presentation,
            tileBg: 'bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)] hover:bg-[var(--ds-tint-violet-tile)]',
            onClick: handleCreatePresentation,
            busy: creatingSop,
            testId: 'kb-tile-presentation',
        },
        {
            id: 'url',
            label: __('Add URL'),
            icon: Globe,
            tileBg: 'bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)] hover:bg-[var(--ds-tint-aqua-tile)]',
            onClick: () => setUrlOpen(true),
            busy: false,
            testId: 'kb-tile-url',
        },
        {
            id: 'text',
            label: __('Create Text'),
            icon: Type,
            tileBg: 'bg-[var(--ds-tint-yellow-bg)] text-[var(--ds-tint-yellow-fg)] hover:bg-[var(--ds-tint-yellow-tile)]',
            onClick: () => setTextOpen(true),
            busy: false,
            testId: 'kb-tile-text',
        },
        {
            id: 'folder',
            label: __('Create Folder'),
            icon: FolderPlus,
            tileBg: 'bg-[var(--ds-orange-bg)] text-[var(--ds-orange)] hover:bg-[var(--ds-tint-orange-tile)]',
            onClick: () => setFolderDialog({ editing: null }),
            busy: false,
            testId: 'kb-tile-folder',
        },
    ];

    const triggerDownload = (href, filename) => {
        const a = document.createElement('a');
        a.href = href;
        if (filename) a.download = filename;
        else a.setAttribute('download', '');
        document.body.appendChild(a);
        a.click();
        a.remove();
    };

    const renderContextMenuPanel = (ctx, close) => {
        if (!ctx) return null;
        if (ctx.type === 'folder' && ctx.folder) {
            return (
                <MenuPanel minWidth={184}>
                    <MenuRowItem
                        icon={Pencil}
                        label={__('Rename')}
                        onClick={() => {
                            close();
                            setFolderDialog({ editing: ctx.folder });
                        }}
                    />
                    <MenuDivider />
                    <MenuRowItem
                        icon={Trash2}
                        danger
                        label={__('Delete')}
                        onClick={() => {
                            close();
                            deleteFolderQuick(ctx.folder);
                        }}
                    />
                </MenuPanel>
            );
        }
        const item = ctx.item;
        if (!item) return null;
        return (
            <MenuPanel minWidth={220}>
                {isCreator && !item.read_only ? (
                    <>
                        <MenuRowItem
                            icon={Pencil}
                            label={__('Inspect & edit')}
                            onClick={() => { close(); openItem(item); }}
                        />
                        <MenuRowItem
                            icon={Sparkles}
                            label={__('Use in a creation')}
                            onClick={() => { close(); useInChat(item); }}
                        />
                        <MenuRowItem
                            icon={item.active ? EyeOff : Eye}
                            label={item.active ? __('Exclude from AI') : __('Activate for AI')}
                            onClick={() => { close(); toggleItemFlag(item, 'active'); }}
                        />
                        <MenuRowItem
                            icon={Pin}
                            label={item.pinned ? __('Unpin') : __('Pin')}
                            onClick={() => { close(); toggleItemFlag(item, 'pinned'); }}
                        />
                        {item.kind !== 'sop' && (
                            <MenuRowItem
                                icon={Users}
                                label={item.learner_visible ? __('Hide from collaborators') : __('Share with collaborators')}
                                onClick={() => { close(); toggleItemFlag(item, 'learner_visible'); }}
                            />
                        )}
                        {item.kind === 'sop' && kindKey(item) !== 'presentation' && (
                            <MenuRowItem
                                icon={Download}
                                label={__('Export SOP as PDF')}
                                onClick={() => { close(); window.location.assign(`${base}/sop/${item.id}/pdf`); }}
                            />
                        )}
                        {kindKey(item) === 'presentation' && (
                            <MenuRowItem
                                icon={Download}
                                label={__('Export as PDF (16:9)')}
                                onClick={() => { close(); downloadSlidesPdf(`${base}/sop/${item.id}/pdf`); }}
                            />
                        )}
                        {item.kind === 'sop' && kindKey(item) !== 'presentation' && (
                            <MenuRowItem
                                icon={FileText}
                                label={__('Export to Word')}
                                onClick={() => { close(); downloadDocx({ url: `${base}/sop/${item.id}`, title: item.title }); }}
                            />
                        )}
                        {kindKey(item) === 'presentation' && (
                            <MenuRowItem
                                icon={Presentation}
                                label={__('Export to PowerPoint')}
                                onClick={() => { close(); downloadSlidesPptx({ url: `${base}/sop/${item.id}`, title: item.title }); }}
                            />
                        )}
                        {item.has_file && item.file_url && (
                            <MenuRowItem
                                icon={Download}
                                label={__('Download')}
                                onClick={() => { close(); triggerDownload(`${item.file_url}?download=1`, item.original_name); }}
                            />
                        )}
                        <MenuDivider />
                        <MenuRowItem
                            icon={Trash2}
                            danger
                            label={__('Delete')}
                            onClick={() => { close(); deleteItemQuick(item); }}
                        />
                    </>
                ) : (
                    <>
                        <MenuRowItem
                            icon={item.kind === 'sop' && item.my_access === 'edit' ? Pencil : Eye}
                            label={item.kind === 'sop' && item.my_access === 'edit' ? __('Open to edit') : __('Open')}
                            onClick={() => { close(); openItem(item); }}
                        />
                        {item.kind === 'sop' && kindKey(item) !== 'presentation' && (
                            <MenuRowItem
                                icon={Download}
                                label={__('Export SOP as PDF')}
                                onClick={() => { close(); window.location.assign(`${base}/sop/${item.id}/pdf`); }}
                            />
                        )}
                        {kindKey(item) === 'presentation' && (
                            <MenuRowItem
                                icon={Download}
                                label={__('Export as PDF (16:9)')}
                                onClick={() => { close(); downloadSlidesPdf(`${base}/sop/${item.id}/pdf`); }}
                            />
                        )}
                        {item.has_file && item.file_url && (
                            <MenuRowItem
                                icon={Download}
                                label={__('Download')}
                                onClick={() => { close(); triggerDownload(`${item.file_url}?download=1`, item.original_name); }}
                            />
                        )}
                        {item.source_url && (
                            <MenuRowItem
                                icon={ExternalLink}
                                label={__('Open link')}
                                onClick={() => { close(); window.open(item.source_url, '_blank', 'noopener,noreferrer'); }}
                            />
                        )}
                    </>
                )}
            </MenuPanel>
        );
    };

    const renderItemMenu = (item, triggerClassName = '') => (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <IconButton
                    size="xs"
                    label={__('Actions')}
                    data-testid={`kb-item-actions-${item.id}`}
                    className={triggerClassName}
                >
                    <MoreHorizontal />
                </IconButton>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-auto min-w-[13.5rem]">
                {isCreator && !item.read_only ? (
                    <>
                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => openItem(item)}>
                            <Pencil /><span>{__('Inspect & edit')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => useInChat(item)}>
                            <Sparkles /><span>{__('Use in a creation')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => toggleItemFlag(item, 'active')}>
                            {item.active ? <EyeOff /> : <Eye />}
                            <span>{item.active ? __('Exclude from AI') : __('Activate for AI')}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => toggleItemFlag(item, 'pinned')}>
                            <Pin /><span>{item.pinned ? __('Unpin') : __('Pin')}</span>
                        </DropdownMenuItem>
                        {item.kind !== 'sop' && (
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => toggleItemFlag(item, 'learner_visible')}>
                                <Users />
                                <span>{item.learner_visible ? __('Hide from collaborators') : __('Share with collaborators')}</span>
                            </DropdownMenuItem>
                        )}
                        {item.kind === 'sop' && kindKey(item) !== 'presentation' && (
                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                <a href={`${base}/sop/${item.id}/pdf`}>
                                    <Download /><span>{__('Export SOP as PDF')}</span>
                                </a>
                            </DropdownMenuItem>
                        )}
                        {kindKey(item) === 'presentation' && (
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => downloadSlidesPdf(`${base}/sop/${item.id}/pdf`)}>
                                <Download /><span>{__('Export as PDF (16:9)')}</span>
                            </DropdownMenuItem>
                        )}
                        {item.kind === 'sop' && kindKey(item) !== 'presentation' && (
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => downloadDocx({ url: `${base}/sop/${item.id}`, title: item.title })}>
                                <FileText /><span>{__('Export to Word')}</span>
                            </DropdownMenuItem>
                        )}
                        {kindKey(item) === 'presentation' && (
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => downloadSlidesPptx({ url: `${base}/sop/${item.id}`, title: item.title })}>
                                <Presentation /><span>{__('Export to PowerPoint')}</span>
                            </DropdownMenuItem>
                        )}
                        {item.has_file && item.file_url && (
                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                <a href={`${item.file_url}?download=1`} download={item.original_name || true}>
                                    <Download /><span>{__('Download')}</span>
                                </a>
                            </DropdownMenuItem>
                        )}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            destructive
                            className="whitespace-nowrap"
                            onSelect={() => deleteItemQuick(item)}
                            data-testid={`kb-item-delete-${item.id}`}
                        >
                            <Trash2 /><span>{__('Delete')}</span>
                        </DropdownMenuItem>
                    </>
                ) : (
                    <>
                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => openItem(item)}>
                            {item.kind === 'sop' && item.my_access === 'edit' ? (
                                <><Pencil /><span>{__('Open to edit')}</span></>
                            ) : (
                                <><Eye /><span>{__('Open')}</span></>
                            )}
                        </DropdownMenuItem>
                        {item.kind === 'sop' && kindKey(item) !== 'presentation' && (
                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                <a href={`${base}/sop/${item.id}/pdf`}>
                                    <Download /><span>{__('Export SOP as PDF')}</span>
                                </a>
                            </DropdownMenuItem>
                        )}
                        {kindKey(item) === 'presentation' && (
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => downloadSlidesPdf(`${base}/sop/${item.id}/pdf`)}>
                                <Download /><span>{__('Export as PDF (16:9)')}</span>
                            </DropdownMenuItem>
                        )}
                        {item.has_file && item.file_url && (
                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                <a href={`${item.file_url}?download=1`} download={item.original_name || true}>
                                    <Download /><span>{__('Download')}</span>
                                </a>
                            </DropdownMenuItem>
                        )}
                        {item.source_url && (
                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                <a href={item.source_url} target="_blank" rel="noopener noreferrer">
                                    <ExternalLink /><span>{__('Open link')}</span>
                                </a>
                            </DropdownMenuItem>
                        )}
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );

    const activeTab = ['', 'knowledge', 'sop', 'presentation', 'assets'].includes(kind) ? kind : '';

    return (
        <div
            className="relative mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10"
            onDragOver={isCreator ? (e) => { if (e.dataTransfer?.types?.includes('Files')) { e.preventDefault(); setPageDrag(true); } } : undefined}
            onDragLeave={isCreator ? (e) => { if (e.currentTarget === e.target) setPageDrag(false); } : undefined}
            onDrop={isCreator ? handleDirectDrop : undefined}
            data-testid="knowledge-base-page"
        >
            {/* Full-page drag-and-drop veil (creators only) */}
            {isCreator && pageDrag && (
                <div
                    onDragLeave={() => setPageDrag(false)}
                    onDrop={handleDirectDrop}
                    className="fixed inset-4 z-50 grid place-items-center rounded-3xl border-2 border-dashed border-[var(--ds-brand)] bg-[var(--ds-surface-1)]/90 backdrop-blur-sm"
                >
                    <div className="grid place-items-center gap-2 text-center">
                        <span className="grid size-14 place-items-center rounded-2xl bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]">
                            <Upload className="size-7" />
                        </span>
                        <p className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Drop to add to Knowledge Base')}</p>
                        <p className="text-xs text-[var(--ds-text-secondary)]">{__('Documents are auto-indexed for RAG; images & media become reusable creation assets.')}</p>
                    </div>
                </div>
            )}

            {/* Header */}
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                >
                    {__('Knowledge Base')}
                </h1>
                {isCreator && (
                    <Tooltip
                        label={`${stats.indexed_chunks} fragment(s) vectorisés · ${stats.assets_count} asset(s) médias · ${usedPct}% du quota`}
                        side="bottom"
                    >
                        <div
                            className="inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs text-[var(--ds-text-muted)]"
                            data-testid="kb-rag-storage"
                        >
                            <span
                                className={cn(
                                    'size-1.5 shrink-0 rounded-full',
                                    stats.vector_reachable ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-yellow)]',
                                )}
                                aria-hidden
                            />
                            <span className="font-medium tabular-nums text-[var(--ds-text-secondary)]">{formatBytes(stats.used_bytes)}</span>
                            <span className="tabular-nums text-[var(--ds-text-muted)]">/ {formatBytes(stats.quota_bytes)}</span>
                        </div>
                    </Tooltip>
                )}
            </div>

            {/* Sticky compact tab + utility icon bar with progressive ds-header-feather (zero hard border-b) */}
            <div className="sticky top-0 z-20 -mx-1 -mt-3">
                <div
                    aria-hidden="true"
                    className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                    style={{ height: 'var(--ds-header-feather-h)' }}
                />
                <div className="relative flex min-h-12 flex-wrap items-center justify-between gap-x-2 gap-y-1 px-1 py-2">
                    <div className="flex flex-wrap items-center gap-1" role="tablist" aria-label={__('Knowledge Base')}>
                        {[
                            { id: '', label: __('All') },
                            { id: 'knowledge', label: __('Documents') },
                            { id: 'sop', label: 'Procédures' },
                            { id: 'presentation', label: __('Presentations') },
                            { id: 'assets', label: __('Media') },
                        ].map((t) => {
                            const active = activeTab === t.id && kind === t.id;
                            return (
                                <button
                                    key={t.id || 'all'}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={() => setKind(t.id)}
                                    data-testid={`kb-tab-${t.id || 'all'}`}
                                    className={cn(
                                        'hit h-8 whitespace-nowrap rounded-lg px-3 text-[13px] font-medium transition-colors',
                                        active
                                            ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                            : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    {t.label}
                                </button>
                            );
                        })}
                    </div>

                    <div className="flex shrink-0 items-center gap-1">
                        {/* Expandable inline Search */}
                        {searchOpen ? (
                            <SearchField
                                ref={searchInputRef}
                                size="sm"
                                className="w-48 sm:w-60"
                                inputClassName="pr-8"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Escape') {
                                        setQuery('');
                                        setSearchOpen(false);
                                    }
                                }}
                                placeholder={__('Search Knowledge Base…')}
                                aria-label={__('Search Knowledge Base…')}
                                data-testid="kb-search-input"
                            >
                                <IconButton
                                    size="xs"
                                    label={__('Clear')}
                                    className="absolute top-1/2 right-0.5 -translate-y-1/2"
                                    onClick={() => {
                                        if (query) {
                                            setQuery('');
                                            searchInputRef.current?.focus();
                                        } else {
                                            setSearchOpen(false);
                                        }
                                    }}
                                >
                                    <X />
                                </IconButton>
                            </SearchField>
                        ) : (
                            <IconButton
                                size="xs"
                                label={__('Search')}
                                tooltip="bottom"
                                onClick={() => setSearchOpen(true)}
                                data-testid="kb-search-trigger"
                            >
                                <Search />
                            </IconButton>
                        )}

                        {/* Filter & Sort popover */}
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <IconButton
                                    size="xs"
                                    label={__('Filter and sort')}
                                    tooltip="bottom"
                                    data-testid="kb-filter-trigger"
                                    className={cn(hasPopoverFilter && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-brand)]')}
                                >
                                    <SlidersHorizontal />
                                </IconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-56 max-h-[70vh] overflow-y-auto">
                                <DropdownMenuLabel>{__('Sort by')}</DropdownMenuLabel>
                                {Object.entries(sortLabels).map(([key, label]) => (
                                    <DropdownMenuItem key={key} onSelect={() => setSort(key)}>
                                        <Check className={cn('size-3.5', sort === key ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                        <span>{label}</span>
                                    </DropdownMenuItem>
                                ))}
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel>{__('Type')}</DropdownMenuLabel>
                                {Object.entries(kindLabels).map(([key, label]) => (
                                    <DropdownMenuItem key={key || 'all'} onSelect={() => setKind(key)}>
                                        <Check className={cn('size-3.5', kind === key ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                        <span>{label}</span>
                                    </DropdownMenuItem>
                                ))}
                                {isCreator && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuLabel>{__('RAG status')}</DropdownMenuLabel>
                                        <DropdownMenuItem onSelect={() => setStatusFilter('')}>
                                            <Check className={cn('size-3.5', !statusFilter ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                            <span>{__('All statuses')}</span>
                                        </DropdownMenuItem>
                                        {Object.entries(STATUS_BADGE).map(([key, meta]) => (
                                            <DropdownMenuItem key={key} onSelect={() => setStatusFilter(key)}>
                                                <Check className={cn('size-3.5', statusFilter === key ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                                <span>{meta.label}</span>
                                            </DropdownMenuItem>
                                        ))}
                                    </>
                                )}
                                {creators.length > 0 && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuLabel>{__('Creator')}</DropdownMenuLabel>
                                        <DropdownMenuItem onSelect={() => setCreatorId('')}>
                                            <Check className={cn('size-3.5', !creatorId ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                            <span>{__('Everyone')}</span>
                                        </DropdownMenuItem>
                                        {creators.map((c) => (
                                            <DropdownMenuItem key={c.id} onSelect={() => setCreatorId(c.id)}>
                                                <Check className={cn('size-3.5', creatorId === c.id ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                                <span className="truncate">{c.name}</span>
                                            </DropdownMenuItem>
                                        ))}
                                    </>
                                )}
                                {tags.length > 0 && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuLabel>{__('Tags')}</DropdownMenuLabel>
                                        <DropdownMenuItem onSelect={() => setTagFilter('')}>
                                            <Check className={cn('size-3.5', !tagFilter ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                            <span>{__('All tags')}</span>
                                        </DropdownMenuItem>
                                        {tags.slice(0, 15).map((t) => (
                                            <DropdownMenuItem key={t} onSelect={() => setTagFilter(t)}>
                                                <Check className={cn('size-3.5', tagFilter === t ? 'opacity-100 text-[var(--ds-brand)]' : 'opacity-0')} />
                                                <span className="truncate">{t}</span>
                                            </DropdownMenuItem>
                                        ))}
                                    </>
                                )}
                                {hasFilters && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            onSelect={() => {
                                                setQuery('');
                                                setKind('');
                                                setCreatorId('');
                                                setStatusFilter('');
                                                setTagFilter('');
                                                setSort('recent');
                                            }}
                                        >
                                            <X className="size-3.5" />
                                            <span>{__('Reset')}</span>
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {/* Grid / List toggle */}
                        <IconButton
                            size="xs"
                            label={viewMode === 'grid' ? __('List view') : __('Grid view')}
                            tooltip="bottom"
                            onClick={() => setViewMode((v) => (v === 'grid' ? 'list' : 'grid'))}
                            data-testid="kb-view-toggle"
                        >
                            {viewMode === 'grid' ? <List /> : <LayoutGrid />}
                        </IconButton>

                        {/* Primary compact `+` add dropdown (creators only) */}
                        {isCreator && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button size="sm" data-testid="kb-add-menu" className="ml-1">
                                    {creatingSop ? <Loader2 className="animate-spin" /> : <Plus />}{__('Add')}
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-auto min-w-[14rem]">
                                <DropdownMenuSub>
                                    <DropdownMenuSubTrigger className="whitespace-nowrap" disabled={creatingSop} data-testid="kb-action-sop">
                                        <ClipboardList /><span>{__('Add Process (SOP)')}</span>
                                    </DropdownMenuSubTrigger>
                                    <DropdownMenuSubContent className="w-auto min-w-[14rem]">
                                        {sopTemplateItems.map((tpl) => {
                                            const TplIcon = tpl.icon;
                                            return (
                                                <DropdownMenuItem
                                                    key={tpl.id}
                                                    className="whitespace-nowrap"
                                                    disabled={creatingSop}
                                                    data-testid={`kb-action-sop-${tpl.id}`}
                                                    onSelect={() => handleCreateSop(tpl.id)}
                                                >
                                                    <TplIcon /><span>{tpl.label}</span>
                                                </DropdownMenuItem>
                                            );
                                        })}
                                        {customSopTemplates.length > 0 && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuLabel>{__('Team templates')}</DropdownMenuLabel>
                                                {customSopTemplates.map((tpl) => (
                                                    <DropdownMenuItem
                                                        key={tpl.id}
                                                        className="whitespace-nowrap"
                                                        disabled={creatingSop}
                                                        onSelect={() => handleCreateSop(tpl.id)}
                                                    >
                                                        <LayoutTemplate />
                                                        <span className="truncate">{tpl.name}</span>
                                                    </DropdownMenuItem>
                                                ))}
                                            </>
                                        )}
                                    </DropdownMenuSubContent>
                                </DropdownMenuSub>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={handleCreatePresentation} disabled={creatingSop} data-testid="kb-action-presentation">
                                    <Presentation /><span>{__('Create a presentation')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setFilesOpen(true)} data-testid="kb-action-files">
                                    <FileUp /><span>{__('Add Files')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setUrlOpen(true)} data-testid="kb-action-url">
                                    <Globe /><span>{__('Add URL')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setTextOpen(true)} data-testid="kb-action-text">
                                    <Type /><span>{__('Create Text')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setFolderDialog({ editing: null })} data-testid="kb-action-folder">
                                    <FolderPlus /><span>{__('Create Folder')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={handleSync} disabled={syncing} data-testid="kb-action-sync">
                                    <RefreshCw className={cn(syncing && 'animate-spin')} /><span>{__('Sync Documents')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setRagOpen(true)} data-testid="kb-test-rag">
                                    <Sparkles /><span>{__('Test AI search')}</span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        )}
                    </div>
                </div>
            </div>

            {/* Claude Artifacts Pastel Creation Strip (creators only) */}
            {isCreator && (
            <section className="grid gap-2.5" aria-label={__('Add to Knowledge Base')}>
                <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Add to Knowledge Base')}</p>
                <div className="no-scrollbar flex items-start gap-2.5 overflow-x-auto pb-1">
                    {creationTiles.map((t) => {
                        const Icon = t.icon;
                        const tileBody = (
                            <>
                                <span
                                    className={cn(
                                        'relative grid h-[84px] w-full place-items-center overflow-hidden rounded-xl transition-all duration-150 group-hover:scale-[1.015] group-active:scale-[0.98] group-focus-visible:ring-2 group-focus-visible:ring-[var(--ds-brand)]',
                                        t.tileBg,
                                    )}
                                >
                                    <span
                                        aria-hidden="true"
                                        className="pointer-events-none absolute inset-0 opacity-[0.09]"
                                        style={{
                                            backgroundImage: 'radial-gradient(circle at 22% 28%, currentColor 1px, transparent 1px), radial-gradient(circle at 78% 74%, currentColor 1px, transparent 1px)',
                                            backgroundSize: '18px 18px',
                                        }}
                                    />
                                    {t.busy
                                        ? <Loader2 className="relative size-6 animate-spin" />
                                        : <Icon className="relative size-6 " aria-hidden />}
                                </span>
                                <span className="flex items-center justify-between gap-1 px-0.5 text-[13px] font-medium leading-snug text-[var(--ds-text-primary)]">
                                    <span className="truncate">{t.label}</span>
                                    {t.id === 'sop' && <ChevronDown className="size-3.5 shrink-0 text-[var(--ds-text-muted)] transition-transform group-data-[state=open]:rotate-180" aria-hidden />}
                                </span>
                            </>
                        );
                        if (t.id === 'sop') {
                            return (
                                <DropdownMenu key={t.id}>
                                    <DropdownMenuTrigger asChild>
                                        <button
                                            type="button"
                                            disabled={t.busy}
                                            data-testid={t.testId}
                                            className="group flex w-[158px] shrink-0 flex-col gap-1.5 text-left focus-visible:outline-none disabled:opacity-60"
                                        >
                                            {tileBody}
                                        </button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start" className="w-auto min-w-[14.5rem]">
                                        <DropdownMenuLabel>{__('SOP Templates')}</DropdownMenuLabel>
                                        {sopTemplateItems.map((tpl) => {
                                            const TplIcon = tpl.icon;
                                            return (
                                                <DropdownMenuItem
                                                    key={tpl.id}
                                                    className="whitespace-nowrap"
                                                    disabled={creatingSop}
                                                    data-testid={`kb-sop-tpl-${tpl.id}`}
                                                    onSelect={() => handleCreateSop(tpl.id)}
                                                >
                                                    <TplIcon /><span>{tpl.label}</span>
                                                </DropdownMenuItem>
                                            );
                                        })}
                                        {customSopTemplates.length > 0 && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuLabel>{__('Team templates')}</DropdownMenuLabel>
                                                {customSopTemplates.map((tpl) => (
                                                    <DropdownMenuItem
                                                        key={tpl.id}
                                                        className="whitespace-nowrap"
                                                        disabled={creatingSop}
                                                        onSelect={() => handleCreateSop(tpl.id)}
                                                    >
                                                        <LayoutTemplate />
                                                        <span className="truncate">{tpl.name}</span>
                                                    </DropdownMenuItem>
                                                ))}
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            );
                        }
                        return (
                            <button
                                key={t.id}
                                type="button"
                                disabled={t.busy}
                                onClick={t.onClick}
                                data-testid={t.testId}
                                className="group flex w-[158px] shrink-0 flex-col gap-1.5 text-left focus-visible:outline-none disabled:opacity-60"
                            >
                                {tileBody}
                            </button>
                        );
                    })}
                </div>
            </section>
            )}

            {/* Folder Breadcrumb Trail */}
            {breadcrumbs.length > 0 && (
                <nav className="flex flex-wrap items-center gap-1 text-xs text-[var(--ds-text-secondary)]" aria-label={__('Folder navigation')}>
                    <button type="button" onClick={() => setFolderId(null)} className="rounded-md px-1.5 py-0.5 font-medium hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                        {__('Knowledge Base')}
                    </button>
                    {breadcrumbs.map((f, idx) => (
                        <span key={f.id} className="inline-flex items-center gap-1">
                            <ChevronRight className="size-3.5 text-[var(--ds-text-muted)]" aria-hidden />
                            <button
                                type="button"
                                onClick={() => setFolderId(f.id)}
                                className={cn('rounded-md px-1.5 py-0.5', idx === breadcrumbs.length - 1 ? 'font-semibold text-[var(--ds-text-primary)]' : 'hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]')}
                            >
                                {f.name}
                            </button>
                        </span>
                    ))}
                </nav>
            )}

            {/* Folders Strip (for current directory level) */}
            {visibleFolders.length > 0 && (
                <div className="grid min-w-0 grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                    {visibleFolders.map((folder) => (
                        <div
                            key={folder.id}
                            onContextMenu={isCreator ? (e) => setCtxMenu({ type: 'folder', folder, anchor: createContextAnchor(e) }) : undefined}
                            className="group flex min-w-0 items-center gap-3 overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3.5 py-2.5 transition-colors hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]/50"
                        >
                            <button
                                type="button"
                                onClick={() => setFolderId(folder.id)}
                                className="flex min-w-0 flex-1 items-center gap-3 overflow-hidden text-left"
                            >
                                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)] group-hover:text-[var(--ds-text-primary)]">
                                    <Folder className="size-4" aria-hidden />
                                </span>
                                <span className="grid min-w-0 flex-1 overflow-hidden">
                                    <span className="truncate text-[13.5px] font-medium text-[var(--ds-text-primary)]">{folder.name}</span>
                                    <span className="truncate text-[12px] text-[var(--ds-text-muted)]">
                                        {folder.items_count === 1 ? '1 élément' : `${folder.items_count} éléments`}
                                    </span>
                                </span>
                            </button>
                            {isCreator && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <IconButton size="xs" label={__('Folder actions')} className="opacity-0 group-hover:opacity-100 data-[state=open]:opacity-100">
                                            <MoreHorizontal />
                                        </IconButton>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-auto min-w-[11rem]">
                                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setFolderDialog({ editing: folder })}>
                                            <Pencil /><span>{__('Rename')}</span>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem className="whitespace-nowrap text-[var(--ds-danger)] focus:text-[var(--ds-danger)]" onSelect={() => deleteFolderQuick(folder)}>
                                            <Trash2 /><span>{__('Delete')}</span>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {/* Main Content: Loading / Error / Empty / Claude Artifacts Grid or Compact List */}
            {loading && !data && <Loading rows={4} />}
            {error && <LoadError error={error} retry={reload} />}

            {data && items.length === 0 && visibleFolders.length === 0 && (
                <div data-testid="kb-empty">
                    <EmptyState
                        icon={FolderOpen}
                        title={hasFilters ? __('No document matches your filters') : (isCreator ? __('No documents found') : __('No shared documents yet'))}
                        action={hasFilters ? null : (isCreator
                            ? <Button onClick={() => setFilesOpen(true)}>{__('Add Files')}</Button>
                            : <NextStep to="/app/assistant" variant="outline">Poser une question à l’assistant</NextStep>)}
                    >
                        {hasFilters
                            ? __('Try another keyword or clear your active filters.')
                            : (isCreator
                                ? __('Upload PDFs, Word docs, web pages, notes, or your company logos & visuals to power every AI creation.')
                                : __('Documents, SOP procedures, presentations, and resources shared by your company will appear here.'))}
                    </EmptyState>
                </div>
            )}

            {data && items.length > 0 && viewMode === 'grid' && (
                <div className="grid min-w-0 grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="kb-grid">
                    {items.map((item) => {
                        const resolvedKind = kindKey(item);
                        const meta = KIND_META[resolvedKind] || KIND_META.document;
                        const st = knowledgeStatus(item);
                        const typeLabel = item.kind === 'sop' && item.published_version > 0 ? meta.label + ' v' + item.published_version : meta.label;
                        const subtitleParts = [
                            typeLabel,
                            isCreator ? (item.active ? st.label : __('Inactive')) : null,
                            isCreator && item.kind !== 'sop' && item.learner_visible ? __('Shared') : null,
                            item.folder_name || formatDate(item.updated_at),
                        ].filter(Boolean);
                        const canCollaborateEdit = !isCreator && item.kind === 'sop' && item.my_access === 'edit';

                        return (
                            <article
                                key={item.id}
                                onContextMenu={(e) => setCtxMenu({ type: 'item', item, anchor: createContextAnchor(e) })}
                                className={cn(
                                    'group -m-1.5 flex min-w-0 flex-col gap-2.5 rounded-[var(--ds-radius-tile-halo)] p-1.5 transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-tile-halo-hover)]',
                                    isCreator && !item.active && 'opacity-65',
                                )}
                                data-testid={`kb-card-${item.id}`}
                            >
                                {/* Soft pastel cover frame with two-sheet miniature (or image) + hover-only ⋯ */}
                                <div className="relative">
                                    <button
                                        type="button"
                                        onClick={() => openItem(item)}
                                        className={cn(
                                            'block aspect-[16/10] w-full overflow-hidden rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-brand)]',
                                            kbCoverWash(item),
                                        )}
                                        style={item.kind === 'image' ? {
                                            backgroundImage: 'repeating-conic-gradient(var(--ds-fill-ghost-hover) 0% 25%, transparent 0% 50%)',
                                            backgroundSize: '14px 14px',
                                        } : undefined}
                                    >
                                        {item.kind === 'image' && item.file_url ? (
                                            <span className="grid h-full w-full place-items-center p-3">
                                                <img
                                                    src={item.file_url}
                                                    alt={item.title}
                                                    loading="lazy"
                                                    className="max-h-full max-w-full rounded-lg object-contain"
                                                />
                                            </span>
                                        ) : (
                                            <KbPaperMiniature item={item} />
                                        )}
                                    </button>

                                    {isCreator && item.pinned && (
                                        <span
                                            aria-label={__('Pinned')}
                                            className="pointer-events-none absolute left-2 top-2 grid size-6 place-items-center rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-glass)] text-[var(--ds-brand)] shadow-[var(--ds-shadow-card-flat)] backdrop-blur-sm"
                                        >
                                            <Pin className="size-3" />
                                        </span>
                                    )}

                                    {canCollaborateEdit && (
                                        <span className="pointer-events-none absolute left-2 top-2 inline-flex items-center gap-1 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-glass)] px-2 py-0.5 text-[12px] font-medium text-[var(--ds-brand)] shadow-[var(--ds-shadow-card-flat)] backdrop-blur-sm">
                                            <Pencil className="size-2.5" aria-hidden />
                                            {__('Can edit')}
                                        </span>
                                    )}

                                    <div className="absolute right-2 top-2 opacity-0 transition-opacity duration-150 group-hover:opacity-100 group-focus-within:opacity-100 [&:has([data-state=open])]:opacity-100">
                                        {renderItemMenu(item, 'bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-tile-more)] hover:bg-[var(--ds-surface-popover)]')}
                                    </div>
                                </div>

                                {/* Crisp 2-line footer */}
                                <div className="flex min-w-0 items-start justify-between gap-2 px-1">
                                    <button
                                        type="button"
                                        onClick={() => openItem(item)}
                                        className="grid min-w-0 flex-1 gap-0.5 text-left focus-visible:outline-none"
                                    >
                                        <span className="ds-fade-right block w-0 min-w-full overflow-hidden whitespace-nowrap text-[14px] font-normal leading-5 text-[var(--ds-text-primary)]">
                                            {decodeHtmlEntities(item.title)}
                                        </span>
                                        <span className="flex items-center gap-1.5 truncate text-[13px] text-[var(--ds-text-secondary)]">
                                            {isCreator && item.active && item.rag_status === 'indexed' && (
                                                <span className="size-1.5 shrink-0 rounded-full bg-[var(--ds-green)]" aria-hidden />
                                            )}
                                            <span className="truncate">{subtitleParts.join(' · ')}</span>
                                        </span>
                                    </button>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}

            {data && items.length > 0 && viewMode === 'list' && (
                <div className="min-w-0 overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]" data-testid="kb-list">
                    <ul className="divide-y divide-[var(--ds-border-divider)]">
                        {items.map((item) => {
                            const resolvedKind = kindKey(item);
                            const meta = KIND_META[resolvedKind] || KIND_META.document;
                            const Icon = meta.icon;
                            const st = knowledgeStatus(item);
                            const typeLabel = item.kind === 'sop' && item.published_version > 0 ? meta.label + ' v' + item.published_version : meta.label;
                            const canCollaborateEdit = !isCreator && item.kind === 'sop' && item.my_access === 'edit';
                            return (
                                <li
                                    key={item.id}
                                    onContextMenu={(e) => setCtxMenu({ type: 'item', item, anchor: createContextAnchor(e) })}
                                    className={cn(
                                        'group flex min-h-[54px] min-w-0 items-center justify-between gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/60',
                                        isCreator && !item.active && 'opacity-60',
                                    )}
                                >
                                    <button
                                        type="button"
                                        onClick={() => openItem(item)}
                                        className="flex min-w-0 flex-1 items-center gap-3 overflow-hidden text-left"
                                    >
                                        {item.kind === 'image' && item.file_url ? (
                                            <span
                                                className="grid size-8 shrink-0 place-items-center overflow-hidden rounded-lg border border-[var(--ds-border-divider)]"
                                                style={{
                                                    backgroundImage: 'repeating-conic-gradient(var(--ds-fill-ghost-hover) 0% 25%, transparent 0% 50%)',
                                                    backgroundSize: '8px 8px',
                                                }}
                                            >
                                                <img src={item.file_url} alt="" loading="lazy" className="size-full object-cover" />
                                            </span>
                                        ) : (
                                            <span className={cn('grid size-8 shrink-0 place-items-center rounded-lg', meta.tone)}>
                                                <Icon className="size-4" aria-hidden />
                                            </span>
                                        )}

                                        <span className="grid min-w-0 flex-1 gap-0.5 overflow-hidden">
                                            <span className="flex min-w-0 items-center gap-1.5">
                                                {isCreator && item.pinned && <Pin className="size-3 shrink-0 text-[var(--ds-brand)]" aria-hidden />}
                                                <span className="min-w-0 truncate text-[13.5px] font-medium text-[var(--ds-text-primary)] group-hover:text-[var(--ds-brand)]">
                                                    {decodeHtmlEntities(item.title)}
                                                </span>
                                                {canCollaborateEdit && (
                                                    <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--ds-brand)]/10 px-1.5 py-0.5 text-[12px] font-medium text-[var(--ds-brand)]">
                                                        <Pencil className="size-2.5" aria-hidden />
                                                        {__('Can edit')}
                                                    </span>
                                                )}
                                            </span>
                                            <span className="flex min-w-0 items-center gap-1.5 truncate text-[12px] text-[var(--ds-text-muted)]">
                                                <span className="shrink-0">{typeLabel}</span>
                                                {isCreator && <span className="shrink-0">· {st.label}</span>}
                                                {item.folder_name && <span className="max-w-[14rem] truncate">· {item.folder_name}</span>}
                                                <span className="hidden shrink-0 sm:inline">· {formatDate(item.updated_at)}</span>
                                            </span>
                                        </span>
                                    </button>

                                    <div className="flex shrink-0 items-center gap-2.5">
                                        <span className="hidden whitespace-nowrap text-xs tabular-nums text-[var(--ds-text-muted)] md:inline">{formatBytes(item.size_bytes)}</span>
                                        {isCreator && !item.read_only && (
                                            <Tooltip label={item.active ? __('Active in AI creations') : __('Excluded from AI creations')} side="top">
                                                <span>
                                                    <Switch
                                                        checked={item.active}
                                                        onCheckedChange={() => toggleItemFlag(item, 'active')}
                                                        aria-label={__('Active in AI creations')}
                                                    />
                                                </span>
                                            </Tooltip>
                                        )}
                                        {renderItemMenu(item)}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}

            <AdaptiveContextMenu anchor={ctxMenu?.anchor || null} onClose={() => setCtxMenu(null)}>
                {renderContextMenuPanel(ctxMenu, () => setCtxMenu(null))}
            </AdaptiveContextMenu>

            {/* Modals (creators only) & Right Inspector */}
            {isCreator && (
                <>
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
                </>
            )}
            <ItemInspector
                itemId={inspectId}
                base={base}
                folders={folders}
                onClose={() => setInspectId(null)}
                onChanged={reload}
                onUseInChat={useInChat}
                readOnly={!isCreator || Boolean(items.find((item) => item.id === inspectId)?.read_only)}
            />
        </div>
    );
}
