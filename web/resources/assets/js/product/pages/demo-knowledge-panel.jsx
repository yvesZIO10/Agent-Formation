import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconBook2 as BookOpenText, IconCheck as Check, IconExternalLink as ExternalLink, IconFileText as FileText, IconFileUpload as FileUp, IconFolder as Folder, IconFolderPlus as FolderPlus, IconWorld as Globe, IconInfoCircle as Info, IconPlus as Plus, IconDeviceFloppy as Save, IconSearch as Search, IconSparkles as Sparkles, IconTypography as Type, IconUpload as Upload, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, humanError, upload, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label, SearchField, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

const ACCEPT_DOCS = '.pdf,.docx,.txt,.md,.markdown,.csv,.json,.html,.xml';

const KIND_ICON = {
    url: Globe,
    document: FileText,
    text: Type,
};

function formatBytes(bytes) {
    const n = Number(bytes || 0);
    if (n < 1024) return `${n} o`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1).replace('.', ',')} Ko`;
    return `${(n / (1024 * 1024)).toFixed(1).replace('.', ',')} Mo`;
}

/** Quick modal: add a public website page / doc URL directly to the central Knowledge Base. */
function QuickAddUrlDialog({ open, onOpenChange, base, folders, defaultFolderId, onCreated }) {
    const [url, setUrl] = useState('');
    const [title, setTitle] = useState('');
    const [folderId, setFolderId] = useState(defaultFolderId || '');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setUrl('');
            setTitle('');
            setFolderId(defaultFolderId || '');
        }
    }, [open, defaultFolderId]);

    const submit = async (e) => {
        e.preventDefault();
        if (!url.trim()) return;
        setBusy(true);
        try {
            const res = await api('POST', `${base}/url`, {
                url: url.trim(),
                title: title.trim() || null,
                folder_id: folderId || null,
                tags: [],
            });
            toast.success(__('URL added and indexed in Knowledge Base.'));
            onOpenChange(false);
            onCreated?.(res?.data ? [res.data] : []);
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
                        <Label htmlFor="demo-kb-url">{__('Web address (HTTPS)')}</Label>
                        <Input
                            id="demo-kb-url"
                            type="url"
                            required
                            autoFocus
                            value={url}
                            onChange={(e) => setUrl(e.target.value)}
                            placeholder="https://votre-produit.com/tarifs"
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="demo-kb-url-title">{__('Title (optional)')}</Label>
                            <Input
                                id="demo-kb-url-title"
                                value={title}
                                maxLength={255}
                                onChange={(e) => setTitle(e.target.value)}
                                placeholder={__('Detected automatically from the page')}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label>{__('Folder')}</Label>
                            <Select
                                value={folderId || '__root__'}
                                onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                                options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                            />
                        </div>
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!url.trim()}><Globe className="size-4" />{__('Crawl and index')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Quick modal: upload PDF / Word / Markdown / TXT documents directly to the central Knowledge Base. */
function QuickUploadDocDialog({ open, onOpenChange, base, folders, defaultFolderId, onCreated }) {
    const [files, setFiles] = useState([]);
    const [folderId, setFolderId] = useState(defaultFolderId || '');
    const [dragging, setDragging] = useState(false);
    const [busy, setBusy] = useState(false);
    const fileInput = useRef(null);

    useEffect(() => {
        if (open) {
            setFiles([]);
            setFolderId(defaultFolderId || '');
        }
    }, [open, defaultFolderId]);

    const addPicked = (list) => {
        const incoming = Array.from(list || []);
        setFiles((prev) => {
            const seen = new Set(prev.map((f) => `${f.name}:${f.size}`));
            return [...prev, ...incoming.filter((f) => !seen.has(`${f.name}:${f.size}`))].slice(0, 10);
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
            const res = await upload(`${base}/files`, form);
            const created = Array.isArray(res?.data) ? res.data : [];
            const count = created.length || files.length;
            toast.success(count === 1 ? __('1 file uploaded and indexed.') : __(':count files uploaded and indexed.', { count }));
            onOpenChange(false);
            onCreated?.(created);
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
                description={__('Upload PDF, DOCX, Markdown or text documentation directly into your central Knowledge Base.')}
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
                            'grid cursor-pointer place-items-center gap-2 rounded-xl border-2 border-dashed p-6 text-center transition-colors duration-150',
                            dragging ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/5' : 'border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 hover:border-[var(--ds-border-strong)] hover:bg-[var(--ds-fill-ghost-hover)]/80',
                        )}
                    >
                        <span className="grid size-10 place-items-center rounded-xl bg-[var(--ds-surface-1)] text-[var(--ds-brand)] ring-1 ring-[var(--ds-border)]">
                            <Upload className="size-4" aria-hidden />
                        </span>
                        <div className="grid gap-0.5">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Drop your files here, or click to browse')}</p>
                            <p className="text-xs text-[var(--ds-text-muted)]">PDF, DOCX, MD, TXT, CSV, JSON (max 25 Mo)</p>
                        </div>
                        <input
                            ref={fileInput}
                            type="file"
                            multiple
                            accept={ACCEPT_DOCS}
                            className="hidden"
                            onChange={(e) => { addPicked(e.target.files); e.target.value = ''; }}
                        />
                    </div>

                    {files.length > 0 && (
                        <ul className="subtle-scroll grid max-h-36 gap-1.5 overflow-y-auto rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/30 p-2">
                            {files.map((f, idx) => (
                                <li key={`${f.name}-${idx}`} className="flex items-center justify-between gap-2 rounded-md bg-[var(--ds-surface-1)] px-2.5 py-1.5 text-xs ring-1 ring-[var(--ds-border-divider)]">
                                    <span className="min-w-0 flex-1 truncate font-medium text-[var(--ds-text-primary)]">{f.name}</span>
                                    <span className="shrink-0 tabular-nums text-[var(--ds-text-muted)]">{formatBytes(f.size)}</span>
                                    <button
                                        type="button"
                                        onClick={() => setFiles((prev) => prev.filter((_, i) => i !== idx))}
                                        aria-label={__('Remove')}
                                        className="grid hit size-5 place-items-center rounded text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}

                    <div className="grid gap-1.5">
                        <Label>{__('Folder')}</Label>
                        <Select
                            value={folderId || '__root__'}
                            onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                            options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                        />
                    </div>

                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={files.length === 0}>
                            <FileUp className="size-4" />{files.length > 1 ? __('Upload :count files', { count: files.length }) : __('Upload')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Quick modal: author a pricing sheet, FAQ, or product note directly inside the central Knowledge Base. */
function QuickCreateNoteDialog({ open, onOpenChange, base, folders, defaultFolderId, onCreated }) {
    const [title, setTitle] = useState('');
    const [content, setContent] = useState('');
    const [folderId, setFolderId] = useState(defaultFolderId || '');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setTitle('');
            setContent('');
            setFolderId(defaultFolderId || '');
        }
    }, [open, defaultFolderId]);

    const submit = async (e) => {
        e.preventDefault();
        if (!title.trim() || !content.trim()) return;
        setBusy(true);
        try {
            const res = await api('POST', `${base}/text`, {
                title: title.trim(),
                content: content.trim(),
                folder_id: folderId || null,
                tags: [],
                pinned: false,
            });
            toast.success(__('Text document created and indexed.'));
            onOpenChange(false);
            onCreated?.(res?.data ? [res.data] : []);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Add a note or pricing sheet')}
                description={__('Paste your pricing, FAQ, integrations or key objections. Stored and indexed in your central Knowledge Base.')}
                className="max-w-xl"
            >
                <form className="grid gap-4" onSubmit={submit}>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="demo-kb-note-title">{__('Title')}</Label>
                            <Input
                                id="demo-kb-note-title"
                                required
                                autoFocus
                                maxLength={255}
                                value={title}
                                onChange={(e) => setTitle(e.target.value)}
                                placeholder={__('e.g. Pricing & Integrations FAQ')}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label>{__('Folder')}</Label>
                            <Select
                                value={folderId || '__root__'}
                                onValueChange={(v) => setFolderId(v === '__root__' ? '' : v)}
                                options={[{ value: '__root__', label: __('Root (no folder)') }, ...folders.map((f) => ({ value: f.id, label: f.name }))]}
                            />
                        </div>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="demo-kb-note-body">{__('Content (Markdown supported)')}</Label>
                        <Textarea
                            id="demo-kb-note-body"
                            required
                            rows={8}
                            value={content}
                            onChange={(e) => setContent(e.target.value)}
                            placeholder={__('Write rules, key figures, terminology, procedures, or talking points…')}
                        />
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!title.trim() || !content.trim()}><Type className="size-4" />{__('Save and index')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Quick modal: create a dedicated folder in the central Knowledge Base without leaving the demo agent. */
function QuickCreateFolderDialog({ open, onOpenChange, base, defaultName, onCreated }) {
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setName(defaultName || '');
        }
    }, [open, defaultName]);

    const submit = async (e) => {
        e.preventDefault();
        if (!name.trim()) return;
        setBusy(true);
        try {
            const res = await api('POST', `${base}/folders`, { name: name.trim(), description: null, parent_id: null });
            toast.success(__('Folder created.'));
            onOpenChange(false);
            onCreated?.(res?.data || null);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Create Folder')}
                description={__('Create a folder in your central Knowledge Base to group sources for this product.')}
            >
                <form className="grid gap-4" onSubmit={submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="demo-kb-folder-name">{__('Name of the folder')}</Label>
                        <Input
                            id="demo-kb-folder-name"
                            required
                            autoFocus
                            maxLength={120}
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder={__('e.g. Avatawork Product')}
                        />
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!name.trim()}><FolderPlus className="size-4" />{__('Create')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Step 2: Autonomous, Single-Source-of-Truth Knowledge Panel for a Demo Agent.
 * - Add URLs, documents, or pricing/FAQ notes right in place (stored in central `/app/knowledge`).
 * - Choose cleanly between Selected sources (exact whitelist), Dedicated folder, or Entire active KB.
 * - Live "Test what the agent retrieves" search box running the exact scoped RAG search.
 */
export function DemoKnowledgePanel({ workspace, webinar, meta, savedMeta, setMeta, onSave, saving }) {
    const kbBase = `/api/workspaces/${workspace.id}/knowledge`;
    const { data, loading, error, reload } = useResource(
        () => api('GET', `${kbBase}?kind=knowledge`),
        `demo-kb-${workspace.id}`,
    );

    const [urlModal, setUrlModal] = useState(false);
    const [docModal, setDocModal] = useState(false);
    const [noteModal, setNoteModal] = useState(false);
    const [folderModal, setFolderModal] = useState(false);
    const [filterText, setFilterText] = useState('');

    // Inline RAG test state
    const [testQuery, setTestQuery] = useState('');
    const [testing, setTesting] = useState(false);
    const [testResult, setTestResult] = useState(null);

    const kb = data?.data ?? null;
    const folders = kb?.folders ?? [];
    const allItems = useMemo(() => (kb?.items ?? []).filter((it) => it.active), [kb?.items]);

    // Determine active scope mode: 'selected' | 'folder' | 'all'
    const scopeMode = Array.isArray(meta.kb_item_ids)
        ? 'selected'
        : (meta.kb_folder_id ? 'folder' : 'all');

    const selectedSet = useMemo(
        () => new Set(Array.isArray(meta.kb_item_ids) ? meta.kb_item_ids : []),
        [meta.kb_item_ids],
    );

    const visibleItems = useMemo(() => {
        const baseList = scopeMode === 'folder' && meta.kb_folder_id
            ? allItems.filter((it) => it.folder_id === meta.kb_folder_id)
            : allItems;
        const q = filterText.trim().toLowerCase();
        if (!q) return baseList;
        return baseList.filter((it) => (
            (it.title || '').toLowerCase().includes(q)
            || (it.source_url || '').toLowerCase().includes(q)
            || (it.original_name || '').toLowerCase().includes(q)
            || (it.folder_name || '').toLowerCase().includes(q)
        ));
    }, [allItems, filterText, meta.kb_folder_id, scopeMode]);

    const authorizedItems = useMemo(() => {
        if (scopeMode === 'selected') {
            return allItems.filter((it) => selectedSet.has(it.id));
        }
        if (scopeMode === 'folder') {
            return meta.kb_folder_id ? allItems.filter((it) => it.folder_id === meta.kb_folder_id) : [];
        }
        return allItems;
    }, [allItems, meta.kb_folder_id, scopeMode, selectedSet]);

    const authorizedChunks = useMemo(
        () => authorizedItems.reduce((sum, it) => sum + Number(it.chunk_count || 0), 0),
        [authorizedItems],
    );

    const dirty = Boolean(savedMeta && (
        (meta.kb_folder_id || null) !== (savedMeta.kb_folder_id || null)
        || JSON.stringify(meta.kb_item_ids ?? null) !== JSON.stringify(savedMeta.kb_item_ids ?? null)
    ));

    const switchScope = (nextMode) => {
        setTestResult(null);
        if (nextMode === 'all') {
            setMeta((m) => ({ ...m, kb_folder_id: null, kb_item_ids: null }));
        } else if (nextMode === 'folder') {
            const firstFolderId = meta.kb_folder_id || folders[0]?.id || null;
            setMeta((m) => ({ ...m, kb_folder_id: firstFolderId, kb_item_ids: null }));
            if (!firstFolderId) {
                setFolderModal(true);
            }
        } else {
            const initialIds = Array.isArray(meta.kb_item_ids)
                ? meta.kb_item_ids
                : (meta.kb_folder_id
                    ? allItems.filter((it) => it.folder_id === meta.kb_folder_id).map((it) => it.id)
                    : []);
            setMeta((m) => ({ ...m, kb_folder_id: null, kb_item_ids: initialIds }));
        }
    };

    const toggleItem = (itemId) => {
        setTestResult(null);
        setMeta((m) => {
            const cur = Array.isArray(m.kb_item_ids) ? m.kb_item_ids : [];
            const next = cur.includes(itemId) ? cur.filter((x) => x !== itemId) : [...cur, itemId];
            return { ...m, kb_folder_id: null, kb_item_ids: next };
        });
    };

    const handleQuickCreated = async (createdItems) => {
        await reload();
        const newIds = (createdItems || []).map((it) => it?.id).filter(Boolean);
        if (scopeMode === 'selected' && newIds.length > 0) {
            const merged = Array.from(new Set([...(Array.isArray(meta.kb_item_ids) ? meta.kb_item_ids : []), ...newIds]));
            setMeta((m) => ({ ...m, kb_folder_id: null, kb_item_ids: merged }));
            onSave?.({ kb_folder_id: null, kb_item_ids: merged });
        }
    };

    const handleFolderCreated = async (folder) => {
        await reload();
        if (folder?.id) {
            setMeta((m) => ({ ...m, kb_folder_id: folder.id, kb_item_ids: null }));
        }
    };

    const runTestSearch = async (e) => {
        e.preventDefault();
        if (!testQuery.trim()) return;
        setTesting(true);
        try {
            const payload = {
                q: testQuery.trim(),
                kind: 'knowledge',
                limit: 4,
                verify_terms: true,
            };
            if (scopeMode === 'selected') {
                payload.item_ids = Array.isArray(meta.kb_item_ids) ? meta.kb_item_ids : [];
            } else if (scopeMode === 'folder' && meta.kb_folder_id) {
                payload.folder_id = meta.kb_folder_id;
            }
            const res = await api('POST', `${kbBase}/search`, payload);
            setTestResult(res?.data ?? { mode: 'empty', chunks: [], assets: [] });
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setTesting(false);
        }
    };

    const defaultFolderForQuickAdd = scopeMode === 'folder' ? (meta.kb_folder_id || '') : '';
    const agentName = webinar.agent_name || 'Aria';

    return (
        <div className="grid gap-5" data-testid="demo-knowledge-panel">
            {/* MAIN CARD: Quick-add + Scope selector + Source checklist */}
            <Card className="grid gap-5 p-5 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                            <BookOpenText className="size-4 text-[var(--ds-brand)]" />{__('Product knowledge base')}
                        </h2>
                        <p className="mt-1 text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                            {__('Add website pages, product docs or pricing notes right here. Everything is stored in your central Knowledge Base, while this agent reads only the sources you authorize below.')}
                        </p>
                    </div>
                    <Button variant="ghost" size="sm" asChild className="shrink-0 text-[var(--ds-text-secondary)]">
                        <Link to="/app/knowledge">
                            <ExternalLink className="size-3.5" />{__('Full Knowledge Base')}
                        </Link>
                    </Button>
                </div>

                {/* Quick-add bar right in place (zero context switching) */}
                <div className="flex flex-wrap items-center gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-2.5" data-testid="demo-kb-quick-add">
                    <span className="px-1.5 text-xs font-medium text-[var(--ds-text-secondary)]">{__('Add source:')}</span>
                    <Button type="button" variant="outline" size="sm" onClick={() => setUrlModal(true)} data-testid="demo-kb-add-url-btn">
                        <Globe className="size-3.5 text-[var(--ds-brand)]" />{__('Web page (URL)')}
                    </Button>
                    <Button type="button" variant="outline" size="sm" onClick={() => setDocModal(true)} data-testid="demo-kb-add-doc-btn">
                        <FileUp className="size-3.5 text-[var(--ds-brand)]" />{__('Document')}
                    </Button>
                    <Button type="button" variant="outline" size="sm" onClick={() => setNoteModal(true)} data-testid="demo-kb-add-note-btn">
                        <Type className="size-3.5 text-[var(--ds-brand)]" />{__('Note / Pricing')}
                    </Button>
                </div>

                {/* Clean 3-way scope selector */}
                <div className="grid gap-2">
                    <Label>{__('Sources authorized for :agent', { agent: agentName })}</Label>
                    <div className="grid gap-2 sm:grid-cols-3" role="radiogroup" aria-label={__('Knowledge scope for this agent')} data-testid="demo-kb-scope-selector">
                        {[
                            {
                                id: 'selected',
                                label: __('Selected sources'),
                                desc: __('Check exact docs & pages (recommended)'),
                                icon: Check,
                            },
                            {
                                id: 'folder',
                                label: __('A dedicated folder'),
                                desc: __('Everything inside one KB folder'),
                                icon: Folder,
                            },
                            {
                                id: 'all',
                                label: __('Entire active base'),
                                desc: __('All active company sources'),
                                icon: BookOpenText,
                            },
                        ].map((opt) => {
                            const Icon = opt.icon;
                            const active = scopeMode === opt.id;
                            return (
                                <button
                                    key={opt.id}
                                    type="button"
                                    role="radio"
                                    aria-checked={active}
                                    onClick={() => switchScope(opt.id)}
                                    data-testid={`kb-scope-${opt.id}`}
                                    className={cn(
                                        'flex items-start gap-2.5 rounded-xl border p-3 text-left transition-all',
                                        active
                                            ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/8 ring-1 ring-[var(--ds-brand)]/25'
                                            : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]/40',
                                    )}
                                >
                                    <span className={cn('mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg', active ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]')}>
                                        <Icon className="size-3.5" />
                                    </span>
                                    <div className="min-w-0">
                                        <p className="text-xs font-semibold text-[var(--ds-text-primary)]">{opt.label}</p>
                                        <p className="mt-0.5 text-[12px] leading-snug text-[var(--ds-text-muted)]">{opt.desc}</p>
                                    </div>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Folder selector when in 'folder' mode */}
                {scopeMode === 'folder' && (
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="min-w-[220px] flex-1 sm:max-w-sm">
                            <Select
                                value={meta.kb_folder_id || '__none__'}
                                onValueChange={(v) => {
                                    setTestResult(null);
                                    setMeta((m) => ({ ...m, kb_folder_id: v === '__none__' ? null : v, kb_item_ids: null }));
                                }}
                                options={[
                                    ...(folders.length === 0 ? [{ value: '__none__', label: __('No folder yet — create one') }] : []),
                                    ...folders.map((f) => ({ value: f.id, label: `${f.name} (${f.items_count ?? 0})` })),
                                ]}
                            />
                        </div>
                        <Button type="button" variant="outline" className="shrink-0" onClick={() => setFolderModal(true)} data-testid="demo-kb-new-folder-btn">
                            <FolderPlus className="size-4" />{__('New folder')}
                        </Button>
                    </div>
                )}

                {/* Gentle safety note when 'all' mode is active */}
                {scopeMode === 'all' && (
                    <div className="flex items-start gap-2.5 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/45 px-3.5 py-2.5 text-xs text-[var(--ds-text-secondary)]">
                        <Info className="mt-0.5 size-3.5 shrink-0 text-[var(--ds-brand)]" />
                        <span>
                            {__('All active sources in your Knowledge Base are accessible to prospects. Switch to "Selected sources" or "A dedicated folder" if your base also contains internal documents.')}
                        </span>
                    </div>
                )}

                {loading && !kb && <Loading />}
                {error && <LoadError error={error} retry={reload} />}

                {/* Source checklist / list */}
                {kb && (
                    <div className="grid gap-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                <span className="font-semibold text-[var(--ds-text-primary)]">
                                    {__(':n authorized source(s)', { n: authorizedItems.length })}
                                </span>
                                <span className="text-[var(--ds-text-muted)]/72" aria-hidden>·</span>
                                <span className="tabular-nums text-[var(--ds-text-muted)]">
                                    {__(':n indexed chunks', { n: authorizedChunks })}
                                </span>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {allItems.length > 4 && (
                                    <div className="relative w-48">
                                        <SearchField
                                            value={filterText}
                                            onChange={(e) => setFilterText(e.target.value)}
                                            placeholder={__('Filter sources…')}
                                            size="sm" inputClassName="text-xs"
                                        />
                                    </div>
                                )}
                                {scopeMode === 'selected' && allItems.length > 0 && (
                                    <div className="flex items-center gap-1.5 text-xs">
                                        <button
                                            type="button"
                                            onClick={() => setMeta((m) => ({ ...m, kb_folder_id: null, kb_item_ids: allItems.map((it) => it.id) }))}
                                            className="text-[var(--ds-brand)] hover:underline"
                                        >
                                            {__('Select all')}
                                        </button>
                                        <span className="text-[var(--ds-text-muted)]/72">·</span>
                                        <button
                                            type="button"
                                            onClick={() => setMeta((m) => ({ ...m, kb_folder_id: null, kb_item_ids: [] }))}
                                            className="text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)] hover:underline"
                                        >
                                            {__('Clear')}
                                        </button>
                                    </div>
                                )}
                            </div>
                        </div>

                        {visibleItems.length === 0 ? (
                            <div className="rounded-xl border border-[var(--ds-border)] p-6 text-center">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('No active document in this scope yet')}</p>
                                <p className="mt-1 text-xs text-[var(--ds-text-secondary)]">
                                    {__('Add a website page, upload a PDF or paste a pricing/FAQ note above so :agent can answer prospect questions accurately.', { agent: agentName })}
                                </p>
                            </div>
                        ) : (
                            <div className="subtle-scroll grid max-h-80 gap-1.5 overflow-y-auto overscroll-contain pr-1" data-testid="demo-kb-sources-list">
                                {visibleItems.map((it) => {
                                    const KindIcon = KIND_ICON[it.kind] || FileText;
                                    const checked = scopeMode === 'selected' ? selectedSet.has(it.id) : true;
                                    const selectable = scopeMode === 'selected';
                                    const RowTag = selectable ? 'button' : 'div';
                                    return (
                                        <RowTag
                                            key={it.id}
                                            type={selectable ? 'button' : undefined}
                                            onClick={selectable ? () => toggleItem(it.id) : undefined}
                                            data-testid={`demo-kb-item-${it.id}`}
                                            aria-pressed={selectable ? checked : undefined}
                                            className={cn(
                                                'flex w-full items-center justify-between gap-3 rounded-xl border px-3.5 py-2.5 text-left text-sm transition-colors',
                                                selectable
                                                    ? (checked
                                                        ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/5 hover:bg-[var(--ds-brand)]/8'
                                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]/40')
                                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]',
                                            )}
                                        >
                                            <div className="flex min-w-0 flex-1 items-center gap-3">
                                                {selectable && (
                                                    <span
                                                        aria-hidden
                                                        className={cn(
                                                            'grid size-4.5 shrink-0 place-items-center rounded border transition-colors',
                                                            checked
                                                                ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]'
                                                                : 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)]',
                                                        )}
                                                    >
                                                        {checked && <Check className="size-3 stroke-[2.5]" />}
                                                    </span>
                                                )}
                                                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]">
                                                    <KindIcon className="size-4" />
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center gap-2">
                                                        <p className="truncate font-medium text-[var(--ds-text-primary)]">{it.title}</p>
                                                        {it.folder_name && (
                                                            <span className="hidden shrink-0 rounded-full bg-[var(--ds-fill-ghost-hover)] px-2 py-0.5 text-[12px] text-[var(--ds-text-muted)] sm:inline">
                                                                {it.folder_name}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="truncate text-xs text-[var(--ds-text-muted)]">
                                                        {it.source_url || it.original_name || it.kind}
                                                        {it.chunk_count > 0 ? ` · ${it.chunk_count} seg.` : ''}
                                                    </p>
                                                </div>
                                            </div>
                                            <Badge variant={it.rag_status === 'indexed' && it.chunk_count > 0 ? 'success' : 'outline'} className="shrink-0">
                                                {it.rag_status === 'indexed' && it.chunk_count > 0 ? __('Indexed') : it.kind === 'sop' && !it.published_version ? __('Draft') : it.rag_status}
                                            </Badge>
                                        </RowTag>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                )}

                {/* Unified save footer */}
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] pt-4">
                    <div className="flex items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                        {dirty ? (
                            <>
                                <span className="size-2 shrink-0 rounded-full bg-[var(--ds-yellow)]" aria-hidden />
                                <span className="font-medium text-[var(--ds-text-primary)]">{__('Unsaved changes')}</span>
                            </>
                        ) : (
                            <>
                                <Check className="size-3.5 shrink-0 text-[var(--ds-green)]" aria-hidden />
                                <span>{__('All changes saved')}</span>
                            </>
                        )}
                    </div>
                    <Button
                        type="button"
                        variant={dirty ? 'default' : 'outline'}
                        busy={saving}
                        onClick={() => onSave?.()}
                        data-testid="save-kb-scope-btn"
                    >
                        <Save className="size-4" aria-hidden />{__('Save knowledge scope')}
                    </Button>
                </div>
            </Card>

            {/* COMPACT CARD 2: Instant Knowledge Search Test */}
            <Card className="grid gap-3.5 p-5 sm:p-6" data-testid="demo-kb-test-card">
                <div>
                    <h3 className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                        <Sparkles className="size-4 text-[var(--ds-brand)]" />{__('Test what :agent retrieves', { agent: agentName })}
                    </h3>
                    <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                        {__('Ask a real prospect question to verify the exact passages retrieved from the authorized sources above.')}
                    </p>
                </div>

                <form className="flex items-center gap-2" onSubmit={runTestSearch}>
                    <div className="relative flex-1">
                        <SearchField
                            value={testQuery}
                            onChange={(e) => setTestQuery(e.target.value)}
                            placeholder={__('e.g. What are your plans, pricing or integrations?')}
                            data-testid="demo-kb-test-input"
                        />
                    </div>
                    <Button type="submit" variant="outline" className="shrink-0" busy={testing} disabled={!testQuery.trim()} data-testid="demo-kb-test-btn">
                        {__('Test')}
                    </Button>
                </form>

                {testResult && (
                    <div className="grid gap-2 pt-1" data-testid="demo-kb-test-results">
                        {testResult.chunks?.length > 0 ? (
                            <>
                                <div className="flex items-center justify-between text-xs text-[var(--ds-text-muted)]">
                                    <span>{__(':n matching passage(s)', { n: testResult.chunks.length })}</span>
                                    <Badge variant="outline">
                                        {testResult.mode === 'hybrid' ? 'Par le sens et par les mots' : testResult.mode === 'sparse' ? 'Qdrant mots-clés' : 'Recherche lexicale'}
                                    </Badge>
                                </div>
                                {testResult.chunks.map((chunk) => (
                                    <div key={chunk.chunk_id} className="grid gap-1 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="truncate text-xs font-semibold text-[var(--ds-text-primary)]">{chunk.title || chunk.label}</span>
                                            <span className="shrink-0 rounded-full bg-[var(--ds-brand)]/10 px-2 py-0.5 text-[12px] font-medium tabular-nums text-[var(--ds-brand)]">
                                                {chunk.page ? `Page ${chunk.page}` : 'Extrait'}
                                            </span>
                                        </div>
                                        <p className="line-clamp-3 whitespace-pre-line text-xs leading-relaxed text-[var(--ds-text-secondary)]">{chunk.excerpt}</p>
                                    </div>
                                ))}
                            </>
                        ) : (
                            <p className="rounded-xl border border-[var(--ds-border)] px-4 py-4 text-center text-xs text-[var(--ds-text-muted)]">
                                {__('No relevant passage found in the authorized sources for this question.')}
                            </p>
                        )}
                    </div>
                )}
            </Card>

            {/* Quick-add modals (all persist directly into central Knowledge Base) */}
            <QuickAddUrlDialog
                open={urlModal}
                onOpenChange={setUrlModal}
                base={kbBase}
                folders={folders}
                defaultFolderId={defaultFolderForQuickAdd}
                onCreated={handleQuickCreated}
            />
            <QuickUploadDocDialog
                open={docModal}
                onOpenChange={setDocModal}
                base={kbBase}
                folders={folders}
                defaultFolderId={defaultFolderForQuickAdd}
                onCreated={handleQuickCreated}
            />
            <QuickCreateNoteDialog
                open={noteModal}
                onOpenChange={setNoteModal}
                base={kbBase}
                folders={folders}
                defaultFolderId={defaultFolderForQuickAdd}
                onCreated={handleQuickCreated}
            />
            <QuickCreateFolderDialog
                open={folderModal}
                onOpenChange={setFolderModal}
                base={kbBase}
                defaultName={webinar.title || ''}
                onCreated={handleFolderCreated}
            />
        </div>
    );
}
