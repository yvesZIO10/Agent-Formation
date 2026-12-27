import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import { IconAlignLeft as AlignLeft, IconArrowLeft as ArrowLeft, IconArrowUpRight as ArrowUpRight, IconAt as AtSign, IconWaveSine as AudioLines, IconBookmarkPlus as BookmarkPlus, IconBook as BookOpen, IconCheck as Check, IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconMovie as Clapperboard, IconClipboardList as ClipboardList, IconCopy as Copy, IconDownload as Download, IconEye as Eye, IconFileText as FileText, IconFileUpload as FileUp, IconMovie as Film, IconGitCompare as GitCompare, IconWorld as Globe, IconSchool as GraduationCap, IconHistory as History, IconPhoto as ImageIcon, IconLayoutGrid as LayoutGrid, IconLayout as LayoutTemplate, IconLink as Link2, IconList as List, IconLoader2 as Loader2, IconLock as Lock, IconMessage as MessageSquare, IconMinus as Minus, IconDeviceDesktop as Monitor, IconDots as MoreHorizontal, IconLayoutSidebarRight as PanelRight, IconPencil as Pencil, IconPlus as Plus, IconRadio as Radio, IconRotate as RotateCcw, IconSearch as Search, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconTarget as Target, IconTrash as Trash2, IconUserPlus as UserPlus, IconUsers as Users, IconUsersGroup as UsersRound, IconX as X, IconPlayerPlay as Play, IconPresentation as Presentation } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { getCsrfToken } from '../../helpers';
import { Forbidden, LoadError, Loading, PageHeader } from '../common';
import { announceCreditsExhausted, api, canManage, canSeeTeams, cn, humanError, isCreditsExhaustedCode, requestHeaders, upload, useResource } from '../lib';
import { UnfoldSidebar, useSession } from '../shell';
import {
    ChatAssistantTurn,
    ChatComposer,
    ChatDictation,
    ChatFollowUps,
    ChatHeader,
    ChatMarkdown,
    ChatMessageActions,
    ChatNoteCard,
    ChatStreamingDots,
    ChatThreadViewport,
    ChatUserActions,
    ChatUserBubble,
} from '../ui/chat-primitives';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import {
    AdaptiveContextMenu,
    ClickOutsidePopover,
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
    MenuPanel,
    MenuRowItem,
    createContextAnchor,
} from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Label } from '../ui/input';
import { Badge } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';
import { createDraftQueue } from '../canvas/draft-queue.js';
import { refreshDeckMarkdown, stripSlideDeckBlock, withDeckOf } from '../canvas/slide-deck.js';
import { downloadDocx, downloadSlidesPdf, downloadSlidesPptx } from '../canvas/slide-export.js';
import { RoleMentionPicker, roleColorStyle } from './roles';
import { VoiceConsole, useVoice } from './VoiceMode.jsx';

/** A procedure nobody has named yet, under its title of today or the one it had before. */
const untitled = (title) => title === 'Nouvelle procédure' || title === 'Nouveau process SOP';

const DocumentEditor = lazy(() => import('../canvas/Canvas.jsx').then((m) => ({ default: m.DocumentEditor })));
// A presentation: the same document read as 16:9 slides.
const SlidesEditor = lazy(() => import('../canvas/Slides.jsx').then((m) => ({ default: m.SlidesEditor })));
const SlidesView = lazy(() => import('../canvas/Slides.jsx').then((m) => ({ default: m.SlidesView })));
const Presenter = lazy(() => import('../canvas/Slides.jsx').then((m) => ({ default: m.Presenter })));

const SOURCE_LABELS = {
    live_interview: 'Interview vocale IA',
    chat_refine: 'Raffinage chat IA',
    manual: 'Édition manuelle',
    restore: 'Restauration',
};

const FOLLOW_UPS = [
    'Structurer clairement les étapes numérotées',
    'Ajouter les points de contrôle et cas limites',
    'Générer un schéma visuel',
];

const SOP_TOOL_FOCUS = {
    update_sop_meta: 'Mise à jour des informations de la procédure…',
    upsert_sop_section: 'Rédaction d’une section en direct…',
    append_sop_step: 'Ajout d’une étape numérotée…',
    replace_sop_document: 'Refonte complète de la procédure…',
    insert_sop_visual: 'Insertion du visuel dans le document…',
    insert_visual_diagram: 'Génération du schéma visuel…',
    edit_slides: 'Travail sur les diapositives…',
    capture_product_visual: 'Capture en direct de l’écran produit…',
    search_knowledge_base: 'Recherche dans la base de connaissances…',
    search_company_knowledge: 'Recherche dans la base de connaissances…',
    use_knowledge_asset: 'Lecture d’un document ou asset d’entreprise…',
    find_tutorials: 'Consultation de la bibliothèque…',
    memory: 'Consultation de la mémoire d’entreprise…',
};

const FALLBACK_TEMPLATES = [
    {
        id: 'blank',
        name: 'Création libre',
        subtitle: 'Page vierge sans trame imposée : rédigez librement ou construisez la procédure en direct avec l’IA.',
        fullWidth: true,
    },
    {
        id: 'operational',
        name: 'Procédure opérationnelle',
        subtitle: 'Procédure métier standard : objectif, étapes numérotées, contrôles qualité et escalade.',
    },
    {
        id: 'it_tool',
        name: 'Procédure IT / Logiciel',
        subtitle: 'Mode opératoire sur un outil interne (ERP, CRM, SIRH) avec sécurité et dépannage.',
    },
    {
        id: 'onboarding',
        name: 'Onboarding poste',
        subtitle: 'Parcours d\'intégration d\'un nouvel arrivant : accès, première semaine et validation.',
    },
    {
        id: 'sales_support',
        name: 'Script Commercial / Support',
        subtitle: 'Trame d\'exécution client : qualification, étapes clés, objections et SLA.',
    },
];

function decodeHtmlEntities(str) {
    return String(str || '')
        .replace(/&amp;/g, '&')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"')
        .replace(/&#39;/g, "'")
        .replace(/&nbsp;/g, ' ');
}

function extractHeadings(markdownText) {
    const lines = String(markdownText || '').split(/\r?\n/);
    const out = [];
    let inFence = false;
    for (const raw of lines) {
        if (/^\s*```/.test(raw)) {
            inFence = !inFence;
            continue;
        }
        if (inFence) continue;
        const m = raw.match(/^(#{1,3})\s+(.+?)\s*#*$/);
        if (m) {
            const text = decodeHtmlEntities(m[2].replace(/\*\*|__|`/g, '')).trim();
            if (text) {
                out.push({ level: m[1].length, text });
            }
        }
    }
    return out;
}

function formatDateTime(sqlDate) {
    if (!sqlDate) return '';
    const d = new Date(String(sqlDate).replace(' ', 'T') + 'Z');
    if (Number.isNaN(d.getTime())) return String(sqlDate);
    return d.toLocaleString(document.documentElement.lang || 'fr-FR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function computeLineDiff(beforeText, afterText) {
    const a = String(beforeText || '').split(/\r?\n/);
    const b = String(afterText || '').split(/\r?\n/);
    const n = a.length;
    const m = b.length;
    if (n * m > 250000) {
        return [
            ...a.map((line) => ({ type: 'del', line })),
            ...b.map((line) => ({ type: 'add', line })),
        ];
    }
    const dp = Array.from({ length: n + 1 }, () => new Uint16Array(m + 1));
    for (let i = n - 1; i >= 0; i--) {
        for (let j = m - 1; j >= 0; j--) {
            dp[i][j] = a[i] === b[j] ? dp[i + 1][j + 1] + 1 : Math.max(dp[i + 1][j], dp[i][j + 1]);
        }
    }
    const out = [];
    let i = 0;
    let j = 0;
    while (i < n && j < m) {
        if (a[i] === b[j]) {
            out.push({ type: 'same', line: a[i] });
            i++;
            j++;
        } else if (dp[i + 1][j] >= dp[i][j + 1]) {
            out.push({ type: 'del', line: a[i++] });
        } else {
            out.push({ type: 'add', line: b[j++] });
        }
    }
    while (i < n) out.push({ type: 'del', line: a[i++] });
    while (j < m) out.push({ type: 'add', line: b[j++] });
    return out;
}

/**
 * Immediately creates a SOP draft (blank by default or from a chosen starter template)
 * so clicking a creation tile or `+` lands straight on the Studio canvas without modal friction.
 */
export async function createBlankSop(base, { folderId = null, template = 'blank', layout = 'document' } = {}) {
    const res = await api('POST', `${base}/sop`, {
        title: layout === 'slides' ? 'Nouvelle présentation' : 'Nouvelle procédure',
        template: template || 'blank',
        folder_id: folderId || null,
        layout,
    });
    return res.data;
}

/**
 * Lightweight 2-field dialog to save the current SOP document as a reusable team template
 * shown under "Partir d'un modèle". No separate editor or raw Markdown form.
 */
function SaveTemplateDialog({ open, onOpenChange, base, initialName = '', initialSubtitle = '', markdown = '', initialTags = ['sop'], onSaved }) {
    const [name, setName] = useState(initialName);
    const [subtitle, setSubtitle] = useState(initialSubtitle);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setName(initialName);
            setSubtitle(initialSubtitle);
        }
    }, [open, initialName, initialSubtitle]);

    const submit = async (e) => {
        e.preventDefault();
        if (!name.trim() || !markdown.trim()) return;
        setBusy(true);
        try {
            const res = await api('POST', `${base}/sop/templates`, {
                name: name.trim(),
                subtitle: subtitle.trim(),
                markdown: markdown.trim(),
                default_tags: initialTags,
            });
            toast.success(__('Team template saved.'));
            onSaved?.(res.data);
            onOpenChange(false);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('Save as team template')} className="max-w-md">
                <form onSubmit={submit} className="grid gap-3.5">
                    <p className="text-xs leading-5 text-[var(--ds-text-secondary)]">
                        {__('This template will appear under "Start from a template" for every member of your organization.')}
                    </p>
                    <div className="grid gap-1.5">
                        <Label htmlFor="sop-tpl-name">{__('Template name')}</Label>
                        <Input
                            id="sop-tpl-name"
                            data-testid="sop-tpl-name"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder={__('Ex. Monthly closing checklist')}
                            required
                            autoFocus
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="sop-tpl-subtitle">{__('Short description')}</Label>
                        <Input
                            id="sop-tpl-subtitle"
                            data-testid="sop-tpl-subtitle"
                            value={subtitle}
                            onChange={(e) => setSubtitle(e.target.value)}
                            placeholder={__('When and how the team should use this template')}
                        />
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {__('Cancel')}
                        </Button>
                        <Button type="submit" disabled={busy || !name.trim() || !markdown.trim()} data-testid="sop-tpl-submit">
                            {busy && <Loader2 className="size-4 animate-spin" />}
                            <BookmarkPlus className="size-4" />
                            {__('Share template with team')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Confirmation dialog before permanently deleting a SOP process. */
function DeleteSopDialog({ open, onOpenChange, title, busy, onConfirm }) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Delete « :name »?', { name: title || __('Untitled') })}
                description={__('This permanently deletes this SOP, its published versions, comments, access rules, and RAG index.')}
                className="max-w-md"
            >
                <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                    <Button type="button" variant="outline" disabled={busy} onClick={() => onOpenChange(false)}>
                        {__('Cancel')}
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        busy={busy}
                        onClick={onConfirm}
                        data-testid="sop-delete-confirm"
                    >
                        {!busy && <Trash2 />}
                        {__('Delete')}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** Compact Properties & Learner Sharing Dialog (keeps the main document clean & distraction-free). */
function PropertiesDialog({
    open,
    onOpenChange,
    workspaceId,
    orgRoles,
    onRoleCreated,
    meta,
    tagsInput,
    learnerVisible,
    canEdit = true,
    canManage = true,
    canCreateRoles = false,
    onSave,
}) {
    const [localMeta, setLocalMeta] = useState(meta);
    const [localTags, setLocalTags] = useState(tagsInput);
    const [localLearner, setLocalLearner] = useState(learnerVisible);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (open) {
            setLocalMeta(meta);
            setLocalTags(tagsInput);
            setLocalLearner(learnerVisible);
        }
    }, [open, meta, tagsInput, learnerVisible]);

    const submit = async (e) => {
        e.preventDefault();
        if (!canEdit) {
            onOpenChange(false);
            return;
        }
        setSaving(true);
        try {
            const payload = {
                sop_meta: localMeta,
                tags: localTags.split(',').map((t) => t.trim()).filter(Boolean),
            };
            if (canManage) {
                payload.learner_visible = localLearner;
            }
            await onSave(payload);
            onOpenChange(false);
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('Process metadata')} className="max-w-lg">
                <form onSubmit={submit} className="grid gap-3.5">
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="grid gap-1">
                            <Label>{__('Owner')}</Label>
                            <Input disabled={!canEdit} value={localMeta.owner || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, owner: e.target.value }))} placeholder={__('Ex. Marie Dupont')} />
                        </div>
                        <div className="grid gap-1">
                            <Label>{__('Tools / Software')}</Label>
                            <Input disabled={!canEdit} value={localMeta.tools || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, tools: e.target.value }))} placeholder={__('Ex. Odoo, Slack')} />
                        </div>
                        <div className="grid gap-1">
                            <Label>{__('Frequency')}</Label>
                            <Input disabled={!canEdit} value={localMeta.frequency || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, frequency: e.target.value }))} placeholder={__('Ex. On each invoice')} />
                        </div>
                        <div className="grid gap-1">
                            <Label>{__('Target SLA')}</Label>
                            <Input disabled={!canEdit} value={localMeta.sla || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, sla: e.target.value }))} placeholder={__('Ex. Under 24h')} />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label>{__('Target roles')} (@)</Label>
                        {canEdit ? (
                            <RoleMentionPicker
                                workspaceId={workspaceId}
                                roles={orgRoles}
                                value={localMeta.roles || ''}
                                onChange={(roles) => setLocalMeta((m) => ({ ...m, roles }))}
                                onRoleCreated={onRoleCreated}
                                canCreate={canCreateRoles}
                            />
                        ) : (
                            <Input disabled value={localMeta.roles || ''} placeholder="—" />
                        )}
                    </div>

                    <div className="grid gap-1">
                        <Label>{__('Tags')}</Label>
                        <Input disabled={!canEdit} value={localTags} onChange={(e) => setLocalTags(e.target.value)} placeholder="sop, erp, finance" />
                    </div>

                    {canManage && (
                        <div className="flex items-center justify-between rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/50 px-3.5 py-2.5">
                            <div className="grid gap-0.5">
                                <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Share with learners once published')}</span>
                                <span className="text-xs text-[var(--ds-text-muted)]">{__('Allows employees to read this SOP and ask their AI assistant about it.')}</span>
                            </div>
                            <Switch checked={localLearner} onCheckedChange={setLocalLearner} data-testid="sop-learner-toggle" />
                        </div>
                    )}

                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {canEdit ? __('Cancel') : __('Close')}
                        </Button>
                        {canEdit && (
                            <Button type="submit" disabled={saving}>
                                {saving && <Loader2 className="size-4 animate-spin" />}
                                {__('Save')}
                            </Button>
                        )}
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Granular Organization Access & Collaborative Sharing Dialog (2 tabs: Share | Export) */
function ShareAccessDialog({ open, onOpenChange, directory, rules, learnerVisible, onSaveAccess, onToggleLearner, pdfUrl = '', markdown = '', slides = false }) {
    const [tab, setTab] = useState('share'); // 'share' | 'export'
    const [localRules, setLocalRules] = useState([]);
    const [granteeType, setGranteeType] = useState('role');
    const [granteeId, setGranteeId] = useState('');
    const [level, setLevel] = useState('edit');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (open) {
            setTab('share');
            setLocalRules(Array.isArray(rules) ? rules : []);
            setGranteeType('role');
            setGranteeId('');
            setLevel('edit');
        }
    }, [open, rules]);

    const levelOptions = [
        { value: 'read', label: __('Reading') },
        { value: 'edit', label: __('Collaborative editing') },
        { value: 'manage', label: __('Manage & publish') },
    ];

    const typeOptions = [
        { value: 'role', label: __('Business role (@)') },
        { value: 'team', label: __('Team') },
        { value: 'user', label: __('Member') },
        { value: 'workspace', label: __('Entire organization') },
    ];

    const targetOptions = useMemo(() => {
        if (granteeType === 'role') {
            return (directory.roles || []).map((r) => ({ value: r.id, label: `@${r.name}` }));
        }
        if (granteeType === 'team') {
            return (directory.teams || []).map((t) => ({ value: t.id, label: t.name }));
        }
        if (granteeType === 'user') {
            return (directory.members || []).map((m) => ({ value: m.id, label: `${m.name} (${m.email})` }));
        }
        return [];
    }, [granteeType, directory]);

    const addRule = () => {
        if (granteeType !== 'workspace' && !granteeId) return;
        const key = `${granteeType}:${granteeType === 'workspace' ? 'all' : granteeId}`;
        if (localRules.some((r) => `${r.grantee_type}:${r.grantee_id || 'all'}` === key)) {
            setLocalRules((prev) => prev.map((r) => (
                `${r.grantee_type}:${r.grantee_id || 'all'}` === key ? { ...r, level } : r
            )));
            return;
        }
        let label = __('Entire organization');
        let color = null;
        if (granteeType === 'role') {
            const found = (directory.roles || []).find((r) => r.id === granteeId);
            label = found ? `@${found.name}` : granteeId;
            color = found?.color || 'orange';
        } else if (granteeType === 'team') {
            const found = (directory.teams || []).find((t) => t.id === granteeId);
            label = found?.name || granteeId;
        } else if (granteeType === 'user') {
            const found = (directory.members || []).find((m) => m.id === granteeId);
            label = found?.name || granteeId;
        }
        setLocalRules((prev) => [
            ...prev,
            {
                id: `tmp-${Date.now()}`,
                grantee_type: granteeType,
                grantee_id: granteeType === 'workspace' ? null : granteeId,
                level,
                label,
                color,
            },
        ]);
        setGranteeId('');
    };

    const submit = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            // If the user selected a target (e.g. "Toute l'organisation" or a member/team/role)
            // and clicked "Enregistrer les accès" directly without clicking "+ Ajouter" first,
            // include that pending rule automatically instead of silently discarding it.
            let nextRules = localRules.map((r) => ({
                grantee_type: r.grantee_type,
                grantee_id: r.grantee_id,
                level: r.level,
            }));
            if (granteeType === 'workspace' || granteeId) {
                const pendingGid = granteeType === 'workspace' ? null : granteeId;
                const pendingKey = `${granteeType}:${pendingGid || 'all'}`;
                const existingIdx = nextRules.findIndex((r) => `${r.grantee_type}:${r.grantee_id || 'all'}` === pendingKey);
                if (existingIdx >= 0) {
                    nextRules[existingIdx] = { ...nextRules[existingIdx], level };
                } else {
                    nextRules = [...nextRules, { grantee_type: granteeType, grantee_id: pendingGid, level }];
                }
            }
            await onSaveAccess(nextRules);
            onOpenChange(false);
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Share & export')}
                description={__('Control who in your organization can read, co-edit live, or publish this SOP.')}
                className="max-w-2xl"
            >
                <div className="mb-1 inline-flex w-fit items-center rounded-full bg-[var(--ds-fill-ghost-hover)] p-0.5 text-xs font-medium" role="tablist">
                    {[
                        ['share', Users, __('Share')],
                        ['export', Download, __('Export')],
                    ].map(([key, Icon, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            data-testid={`sop-share-tab-${key}`}
                            onClick={() => setTab(key)}
                            className={cn(
                                'inline-flex hit h-7 items-center gap-1.5 rounded-full px-3.5 transition-colors [&_svg]:size-3.5',
                                tab === key ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)] shadow-2xs' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <Icon /><span>{label}</span>
                        </button>
                    ))}
                </div>

                {tab === 'export' ? (
                    <div className="grid gap-3 pt-1" data-testid="sop-export-tab-panel">
                        <a
                            href={pdfUrl}
                            onClick={slides ? (e) => { e.preventDefault(); downloadSlidesPdf(pdfUrl); } : undefined}
                            className="group flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4 transition-colors hover:border-[var(--ds-brand)]/40 hover:bg-[var(--ds-fill-ghost-hover)]/50"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ds-brand)]/[0.08] text-[var(--ds-brand)]">
                                    <Download className="size-4" />
                                </span>
                                <div className="min-w-0">
                                    <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{slides ? __('Export as PDF (16:9)') : __('Export SOP as PDF')}</p>
                                    <p className="text-xs text-[var(--ds-text-secondary)]">{slides ? __('One slide per page, as you see it on the screen.') : __('Formatted corporate PDF with cover page, metadata, and structured steps.')}</p>
                                </div>
                            </div>
                            <ArrowUpRight className="size-4 shrink-0 text-[var(--ds-text-muted)] group-hover:text-[var(--ds-brand)]" />
                        </a>

                        <button
                            type="button"
                            onClick={() => {
                                navigator.clipboard?.writeText(stripSlideDeckBlock(markdown || ''));
                                toast.success(__('Copied'));
                            }}
                            className="group flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4 text-left transition-colors hover:border-[var(--ds-brand)]/40 hover:bg-[var(--ds-fill-ghost-hover)]/50"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)] group-hover:text-[var(--ds-text-primary)]">
                                    <Copy className="size-4" />
                                </span>
                                <div className="min-w-0">
                                    <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Copy Markdown')}</p>
                                    <p className="text-xs text-[var(--ds-text-secondary)]">{__('Copy the clean Markdown source to reuse in another tool or document.')}</p>
                                </div>
                            </div>
                            <Copy className="size-4 shrink-0 text-[var(--ds-text-muted)] group-hover:text-[var(--ds-text-primary)]" />
                        </button>

                        <div className="flex justify-end pt-1">
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Close')}</Button>
                        </div>
                    </div>
                ) : (
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                        {/* Row 1: Crisp 1-click target type pills (zero truncation) */}
                        <div className="flex flex-wrap gap-1.5" role="group" aria-label={__('Access target type')}>
                            {[
                                ['role', AtSign, __('Business role (@)')],
                                ['team', UsersRound, __('Team')],
                                ['user', Users, __('Member')],
                                ['workspace', Globe, __('Entire organization')],
                            ].map(([key, Icon, label]) => {
                                const active = granteeType === key;
                                return (
                                    <button
                                        key={key}
                                        type="button"
                                        aria-pressed={active}
                                        onClick={() => {
                                            setGranteeType(key);
                                            setGranteeId('');
                                        }}
                                        className={cn(
                                            'inline-flex hit h-8 items-center gap-1.5 whitespace-nowrap rounded-full border px-3 text-xs font-medium transition-colors',
                                            active
                                                ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]'
                                                : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <Icon className="size-3.5 shrink-0" />
                                        <span>{label}</span>
                                    </button>
                                );
                            })}
                        </div>

                        {/* Row 2: Generous Target Select + Full-Width Level Select + Add button */}
                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-[minmax(0,1fr)_215px_auto]">
                            {granteeType === 'workspace' ? (
                                <div className="flex h-10 min-w-0 items-center gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-3 text-xs font-medium text-[var(--ds-text-secondary)]">
                                    <Globe className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                    <span className="truncate whitespace-nowrap">{__('Every member of the workspace')}</span>
                                </div>
                            ) : (
                                <Select
                                    value={granteeId}
                                    onValueChange={setGranteeId}
                                    placeholder={__('Select…')}
                                    options={targetOptions}
                                    aria-label={__('Access target')}
                                />
                            )}
                            <Select
                                value={level}
                                onValueChange={setLevel}
                                options={levelOptions}
                                aria-label={__('Access level')}
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={addRule}
                                disabled={granteeType !== 'workspace' && !granteeId}
                                data-testid="sop-access-add-btn"
                                className="shrink-0"
                            >
                                <Plus className="size-4" />
                                <span>{__('Add')}</span>
                            </Button>
                        </div>
                    </div>

                    {localRules.length === 0 ? (
                        <p className="rounded-xl border border-[var(--ds-border)] px-4 py-5 text-center text-xs text-[var(--ds-text-muted)]">
                            {__('Only workspace admins, the creator, and default creators have access. Add @roles, teams, or members above to collaborate.')}
                        </p>
                    ) : (
                        <ul className="divide-y divide-[var(--ds-border-divider)] rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]" data-testid="sop-access-list">
                            {localRules.map((r) => {
                                const st = r.grantee_type === 'role' ? roleColorStyle(r.color) : null;
                                return (
                                    <li key={`${r.grantee_type}:${r.grantee_id || 'all'}`} className="flex flex-wrap items-center gap-2.5 px-3.5 py-2.5 sm:flex-nowrap">
                                        {r.grantee_type === 'workspace' && <Globe className="size-4 shrink-0 text-[var(--ds-text-muted)]" />}
                                        {r.grantee_type === 'team' && <UsersRound className="size-4 shrink-0 text-[var(--ds-text-muted)]" />}
                                        {r.grantee_type === 'user' && <Users className="size-4 shrink-0 text-[var(--ds-text-muted)]" />}
                                        {r.grantee_type === 'role' && (
                                            <span className={cn('size-2.5 shrink-0 rounded-full', st.dot)} />
                                        )}
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{r.label}</div>
                                            {r.subtitle && <div className="truncate text-xs text-[var(--ds-text-muted)]">{r.subtitle}</div>}
                                        </div>
                                        <Select
                                            className="h-9 w-52 shrink-0 text-xs"
                                            value={r.level}
                                            onValueChange={(nextLevel) => setLocalRules((prev) => prev.map((it) => (
                                                it === r ? { ...it, level: nextLevel } : it
                                            )))}
                                            options={levelOptions}
                                            aria-label={__('Access level')}
                                        />
                                        <IconButton
                                            size="sm"
                                            label={__('Remove')}
                                            onClick={() => setLocalRules((prev) => prev.filter((it) => it !== r))}
                                        >
                                            <Trash2 />
                                        </IconButton>
                                    </li>
                                );
                            })}
                        </ul>
                    )}

                    <div className="flex items-center justify-between gap-4 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/50 px-3.5 py-2.5">
                        <div className="grid gap-0.5">
                            <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Share with learners once published')}</span>
                            <span className="text-xs text-[var(--ds-text-muted)]">{__('Allows employees to read this SOP and ask their AI assistant about it.')}</span>
                        </div>
                        <Switch checked={learnerVisible} onCheckedChange={onToggleLearner} />
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => {
                                navigator.clipboard?.writeText(window.location.href);
                                toast.success(__('Link copied.'));
                            }}
                            className="gap-1.5 text-xs text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                        >
                            <Link2 className="size-3.5" />
                            <span>{__('Copy link')}</span>
                        </Button>
                        <div className="flex items-center gap-2">
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Cancel')}</Button>
                            <Button type="submit" disabled={saving} data-testid="sop-access-save-btn">
                                {saving && <Loader2 className="size-4 animate-spin" />}
                                {__('Save access')}
                            </Button>
                        </div>
                    </div>
                </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** Publish Version Modal */
function PublishSopDialog({ open, onOpenChange, nextVersion, busy, onPublish }) {
    const [changelog, setChangelog] = useState('');

    useEffect(() => {
        if (open) {
            setChangelog(nextVersion === 1 ? 'Version initiale publiée' : '');
        }
    }, [open, nextVersion]);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('Publish version :n', { n: nextVersion })} className="max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        onPublish(changelog.trim() || `Mise à jour v${nextVersion}`);
                    }}
                    className="grid gap-4"
                >
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        {__('Publishing saves an immutable v:n snapshot and immediately indexes this version in the Knowledge Base RAG (previous versions stay in history without polluting AI answers).', { n: nextVersion })}
                    </p>
                    <div className="grid gap-1.5">
                        <Label htmlFor="sop-changelog">{__('Change note')}</Label>
                        <Input
                            id="sop-changelog"
                            data-testid="sop-publish-changelog"
                            value={changelog}
                            onChange={(e) => setChangelog(e.target.value)}
                            placeholder={__('Ex. Added approval threshold and escalation rule')}
                            autoFocus
                        />
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Cancel')}</Button>
                        <Button type="submit" disabled={busy} data-testid="sop-publish-confirm">
                            {busy && <Loader2 className="size-4 animate-spin" />}
                            {__('Publish & index RAG')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Version Diff & History Modal */
function VersionDiffDialog({ open, onOpenChange, versions, currentDraft, base, sopId, onRestore }) {
    const [selectedVer, setSelectedVer] = useState(null);
    const [showDiff, setShowDiff] = useState(true);
    const [restoring, setRestoring] = useState(false);

    useEffect(() => {
        if (open && versions.length > 0) {
            setSelectedVer(versions[0].version_number);
        }
    }, [open, versions]);

    const activeVersion = versions.find((v) => v.version_number === selectedVer) || versions[0] || null;
    const diffLines = useMemo(
        () => (activeVersion ? computeLineDiff(stripSlideDeckBlock(activeVersion.content_markdown), stripSlideDeckBlock(currentDraft)) : []),
        [activeVersion, currentDraft],
    );

    const doRestore = async () => {
        if (!activeVersion) return;
        setRestoring(true);
        try {
            await onRestore(activeVersion.version_number, false);
            onOpenChange(false);
        } finally {
            setRestoring(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('SOP Version History')} className="max-w-4xl">
                {versions.length === 0 ? (
                    <p className="py-6 text-center text-sm text-[var(--ds-text-muted)]">
                        {__('No published versions yet. Click Publish to create v1 and index this SOP in RAG.')}
                    </p>
                ) : (
                    <div className="grid max-h-[70vh] grid-cols-1 gap-4 overflow-hidden md:grid-cols-[240px_1fr]">
                        <div className="subtle-scroll grid content-start gap-1.5 overflow-y-auto pr-1">
                            {versions.map((v) => {
                                const selected = v.version_number === activeVersion?.version_number;
                                return (
                                    <Button
                                        key={v.version_number}
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setSelectedVer(v.version_number)}
                                        className={cn(
                                            'h-auto flex-col items-start gap-1 whitespace-normal rounded-xl border p-3 text-left',
                                            selected ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/[0.06]' : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                        )}
                                    >
                                        <span className="flex w-full items-center justify-between gap-2">
                                            <span className="text-sm font-semibold text-[var(--ds-text-primary)]">v{v.version_number}</span>
                                            <Badge variant={v.status === 'published' ? 'success' : 'secondary'}>
                                                {v.status === 'published' ? __('Published') : __('Archived')}
                                            </Badge>
                                        </span>
                                        {v.changelog && <span className="line-clamp-2 text-xs text-[var(--ds-text-secondary)]">{v.changelog}</span>}
                                        <span className="text-[12px] text-[var(--ds-text-muted)]">
                                            {[SOURCE_LABELS[v.source] || v.source, formatDateTime(v.created_at)].filter(Boolean).join(' · ')}
                                        </span>
                                    </Button>
                                );
                            })}
                        </div>

                        {activeVersion && (
                            <div className="flex min-h-0 flex-col gap-3 overflow-hidden">
                                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--ds-border)] pb-2.5">
                                    <div>
                                        <div className="text-sm font-semibold text-[var(--ds-text-primary)]">v{activeVersion.version_number} — {activeVersion.title}</div>
                                        <div className="text-xs text-[var(--ds-text-muted)]">{activeVersion.author_name ? `${activeVersion.author_name} · ` : ''}{formatDateTime(activeVersion.created_at)}</div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <Button type="button" size="sm" variant={showDiff ? 'secondary' : 'outline'} onClick={() => setShowDiff((d) => !d)}>
                                            <GitCompare className="size-3.5" />
                                            {showDiff ? __('Diff vs draft') : __('Raw content')}
                                        </Button>
                                        <Button asChild size="sm" variant="outline">
                                            <a href={`${base}/sop/${sopId}/pdf?version=${activeVersion.version_number}`}>
                                                <Download className="size-3.5" />PDF
                                            </a>
                                        </Button>
                                        {onRestore && (
                                            <Button type="button" size="sm" variant="outline" disabled={restoring} onClick={doRestore}>
                                                <RotateCcw className="size-3.5" />
                                                {__('Load into draft')}
                                            </Button>
                                        )}
                                    </div>
                                </div>

                                <div className="subtle-scroll flex-1 overflow-y-auto rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-0)] p-3 font-mono text-xs leading-relaxed">
                                    {showDiff ? diffLines.map((row, idx) => (
                                        <div
                                            key={idx}
                                            className={cn(
                                                'whitespace-pre-wrap px-2 py-0.5',
                                                row.type === 'add' && 'bg-[var(--ds-green-bg)] text-[var(--ds-green)]',
                                                row.type === 'del' && 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)] line-through',
                                                row.type === 'same' && 'text-[var(--ds-text-secondary)]',
                                            )}
                                        >
                                            <span className="mr-2 inline-block w-3 select-none opacity-60">
                                                {row.type === 'add' ? '+' : row.type === 'del' ? '-' : ' '}
                                            </span>
                                            {row.line || ' '}
                                        </div>
                                    )) : (
                                        <pre className="whitespace-pre-wrap text-[var(--ds-text-primary)]">{stripSlideDeckBlock(activeVersion.content_markdown)}</pre>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * SOP Process Studio (`/app/knowledge/sop/:id`) built 100% with DemoBox's real native components:
 * - Left pane: Exact Chat + Live Voice stack (`ChatHeader`, `ChatThreadViewport`, `ChatUserBubble`,
 *   `ChatAssistantTurn`, `ChatNoteCard`, `ChatComposer` + `ChatDictation` + `AudioLines` → `VoiceConsole`)
 * - Right pane: Exact `Canvas.jsx` document surface (`DocumentEditor` in Modifier mode, `ChatMarkdown`
 *   with inline Mermaid SVGs in Lecture mode, draggable resize divider, `VersionPicker` pill,
 *   `Lecture / Modifier` segmented pill, 1 quiet `Publier` pill + clean `...` menu).
 */
export function SopStudioPage() {
    const { id } = useParams();
    // One page per document: what is still to be saved in one never mixes with the next.
    return <SopStudio key={id} sopId={id} />;
}

function SopStudio({ sopId }) {
    const location = useLocation();
    const navigate = useNavigate();
    const { workspace, user, role, view } = useSession();
    const isCreator = canSeeTeams(role);
    const voice = useVoice();
    const base = `/api/workspaces/${workspace.id}/knowledge`;

    const { data, error, reload } = useResource(
        () => (sopId ? api('GET', `${base}/sop/${sopId}`).then((r) => r.data) : null),
        `sop-studio-${workspace.id}-${sopId}-${view || role}`,
    );

    const [sop, setSop] = useState(null);
    const [directory, setDirectory] = useState({ roles: [], teams: [], members: [] });
    const [presence, setPresence] = useState([]);
    const [conflictInfo, setConflictInfo] = useState(null);
    const [title, setTitle] = useState('');
    const [meta, setMeta] = useState({ template: 'operational', owner: '', roles: '', tools: '', frequency: '', sla: '', objective: '' });
    const [tagsInput, setTagsInput] = useState('');
    const [learnerVisible, setLearnerVisible] = useState(false);
    const [draftMd, setDraftMd] = useState('');
    const [editorRevision, setEditorRevision] = useState(0);
    const [messages, setMessages] = useState([]);
    const [chatInput, setChatInput] = useState('');
    const [sendingChat, setSendingChat] = useState(false);
    const [streamingText, setStreamingText] = useState('');
    const [streamingFocus, setStreamingFocus] = useState('');
    const [pendingConfirmations, setPendingConfirmations] = useState([]);
    const [confirmingId, setConfirmingId] = useState(null);
    const [saveState, setSaveState] = useState('saved');
    const [liveNote, setLiveNote] = useState(null);

    // Document-first UX: land directly on the SOP document; open right drawer for AI Interview or Collaborative Comments.
    const [docMode, setDocMode] = useState('read'); // 'read' | 'edit'
    const [presenting, setPresenting] = useState(false);
    const [presentStart, setPresentStart] = useState(0);
    const [presentFullscreen, setPresentFullscreen] = useState(true);
    const [shownVersion, setShownVersion] = useState('draft'); // 'draft' | number
    const [aiOpen, setAiOpen] = useState(() => isCreator && Boolean(location.state?.openInterview));
    const [commentsOpen, setCommentsOpen] = useState(false);
    const [comments, setComments] = useState([]);
    const [commentFilter, setCommentFilter] = useState('open'); // 'open' | 'resolved'
    const [focusedComment, setFocusedComment] = useState(null); // the id of the comment whose passage was clicked
    const [pendingQuote, setPendingQuote] = useState('');
    const [floatingComment, setFloatingComment] = useState(null); // { quote, top } | null
    const [composerOpen, setComposerOpen] = useState(false);
    const [commentBody, setCommentBody] = useState('');
    const [submittingComment, setSubmittingComment] = useState(false);
    const [replyingTo, setReplyingTo] = useState(null);
    const [replyBody, setReplyBody] = useState('');
    const [outlineOpen, setOutlineOpen] = useState(false);
    const [docVisualStudioOpen, setDocVisualStudioOpen] = useState(false);
    const [zoom, setZoom] = useState(100);
    const [creatingNew, setCreatingNew] = useState(false);
    const [drawerWidth, setDrawerWidth] = useState(null);

    const [propsOpen, setPropsOpen] = useState(false);
    const [shareOpen, setShareOpen] = useState(false);
    const [publishOpen, setPublishOpen] = useState(false);
    const [publishing, setPublishing] = useState(false);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [uploadingImage, setUploadingImage] = useState(false);
    const [templates, setTemplates] = useState([]);
    const [rolesPickerOpen, setRolesPickerOpen] = useState(false);
    const [templateDialogOpen, setTemplateDialogOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);

    const noteTimerRef = useRef(null);
    const streamAbortRef = useRef(null);
    const viewportRef = useRef(null);
    const imageInputRef = useRef(null);
    const fileImportRef = useRef(null);
    const editorPaneRef = useRef(null);
    const initializedIdRef = useRef(null);
    const editOpenedAtRef = useRef(0);
    const lastLocalEditAtRef = useRef(0);
    const draftRevRef = useRef(1);
    const draftMdRef = useRef('');
    draftMdRef.current = draftMd;

    // Load workspace business roles, teams & members for `@` mentions and collaborative sharing.
    const loadDirectory = useCallback(() => {
        api('GET', `/api/workspaces/${workspace.id}/roles`)
            .then((res) => {
                if (res.data) {
                    setDirectory({
                        roles: res.data.roles || [],
                        teams: res.data.teams || [],
                        members: res.data.members || [],
                    });
                }
            })
            .catch(() => {});
    }, [workspace.id]);

    const loadTemplates = useCallback(() => {
        api('GET', `${base}/sop/templates`)
            .then((res) => {
                if (Array.isArray(res.data)) {
                    setTemplates(res.data);
                }
            })
            .catch(() => {});
    }, [base]);

    const loadComments = useCallback(() => {
        if (!sopId) return;
        api('GET', `${base}/sop/${sopId}/comments`)
            .then((res) => {
                if (Array.isArray(res.data)) {
                    setComments(res.data);
                }
            })
            .catch(() => {});
    }, [base, sopId]);

    useEffect(() => {
        if (isCreator) {
            loadDirectory();
            loadTemplates();
        }
        loadComments();
    }, [isCreator, loadDirectory, loadTemplates, loadComments]);

    const sopAssist = useCallback(async (body, onText, signal) => {
        const res = await api('POST', `${base}/sop/${sopId}/assist`, body, { signal });
        const rewritten = res.data?.text || '';
        if (rewritten) {
            onText(rewritten);
        }
    }, [base, sopId]);

    const handleOpenCommentWithQuote = useCallback((payload = '') => {
        const quote = typeof payload === 'string' ? payload : (payload?.quote || '');
        const rawTop = typeof payload === 'object' ? payload?.top : null;
        let relTop = 96;
        if (typeof rawTop === 'number' && editorPaneRef.current) {
            const rect = editorPaneRef.current.getBoundingClientRect();
            const headerH = 48;
            const maxTop = Math.max(80, rect.height - headerH - 210);
            relTop = Math.max(60, Math.min(maxTop, rawTop - rect.top - headerH));
        }
        setPendingQuote(quote);
        setCommentBody('');
        setFloatingComment({ quote, top: relTop });
    }, []);

    const handleCreateComment = async (e, parentId = null) => {
        e?.preventDefault?.();
        const text = (parentId ? replyBody : commentBody).trim();
        if (!text || submittingComment) return;
        setSubmittingComment(true);
        try {
            const activeQuote = parentId ? null : ((floatingComment?.quote ?? pendingQuote).trim() || null);
            const res = await api('POST', `${base}/sop/${sopId}/comments`, {
                body: text,
                quote: activeQuote,
                parent_id: parentId,
            });
            if (Array.isArray(res.data?.comments)) {
                setComments(res.data.comments);
            }
            if (parentId) {
                setReplyBody('');
                setReplyingTo(null);
            } else {
                const wasFloating = Boolean(floatingComment);
                setCommentBody('');
                setPendingQuote('');
                setFloatingComment(null);
                setComposerOpen(false);
                setCommentFilter('open');
                if (wasFloating) {
                    setAiOpen(false);
                    setCommentsOpen(true);
                }
            }
            toast.success(parentId ? __('Reply added.') : __('Comment added.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmittingComment(false);
        }
    };

    const handleToggleResolve = async (comment) => {
        try {
            const res = await api('PATCH', `${base}/sop/${sopId}/comments/${comment.id}`, {
                resolved: !comment.resolved,
            });
            if (Array.isArray(res.data?.comments)) {
                setComments(res.data.comments);
            }
            toast.success(comment.resolved ? __('Comment reopened.') : __('Comment resolved.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const handleDeleteComment = async (commentId) => {
        try {
            const res = await api('DELETE', `${base}/sop/${sopId}/comments/${commentId}`);
            if (Array.isArray(res.data?.comments)) {
                setComments(res.data.comments);
            }
            toast.success(__('Comment deleted.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const handleDeleteSop = async () => {
        if (deleting) return;
        setDeleting(true);
        try {
            if (isVoiceActiveHere) voice.stop();
            await api('DELETE', `${base}/sop/${sopId}`);
            queue.clear();
            toast.success(__('SOP deleted.'));
            setDeleteOpen(false);
            const dest = location.state?.from === '/app/sops' || location.pathname.startsWith('/app/sops/')
                ? '/app/sops'
                : '/app/knowledge';
            navigate(dest, { replace: true });
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDeleting(false);
        }
    };

    const sendDraft = async (patch, force) => {
        const res = await api('PATCH', `${base}/sop/${sopId}`, { ...patch, light: true, ...(force ? { force: true } : { base_rev: draftRevRef.current }) });
        // Without the history and the thread, which a save does not change.
        setSop((prev) => ({ ...prev, ...res.data }));
        if (res.data?.draft_rev) {
            draftRevRef.current = res.data.draft_rev;
        }
        setConflictInfo(null);
    };
    const onSaveError = (err) => {
        if (err?.status === 409 && err.data?.sop) {
            setConflictInfo({ updatedBy: err.data.draft_updated_by || __('a collaborator'), serverSop: err.data.sop });
            return;
        }
        toast.error(humanError(err));
    };
    const [queue] = useState(() => createDraftQueue({ send: sendDraft, onState: setSaveState, onError: onSaveError }));

    /** Saves now, with what was still waiting. False when it is not on the server. */
    const persistDraft = useCallback((patch, options) => {
        queue.push(patch);
        return queue.flush(options);
    }, [queue]);

    const slidesKeepRef = useRef(null);
    // `remote`: a state made elsewhere (the assistant, someone else). It never takes the place of a text not saved yet.
    // `slide`: the slide the assistant worked on, shown; what it did can be undone.
    const syncSopState = useCallback((next, { bumpEditor = false, highlight = null, remote = false, slide = undefined } = {}) => {
        if (!next) return;
        if (remote && queue.dirty) {
            if (Array.isArray(next.messages)) {
                setMessages(next.messages);
            }
            if (Array.isArray(next.versions)) {
                setSop((prev) => ({ ...prev, versions: next.versions, published_version: next.published_version }));
            }
            if (Number(next.draft_rev || 0) > draftRevRef.current && String(next.draft_markdown || '') !== draftMdRef.current) {
                setConflictInfo({ updatedBy: next.draft_updated_by || __('a collaborator'), serverSop: next });
            }
            return;
        }
        setSop(next);
        if (next.draft_rev) {
            draftRevRef.current = next.draft_rev;
        }
        setTitle(next.title || '');
        setMeta(next.sop_meta || { template: 'operational', owner: '', roles: '', tools: '', frequency: '', sla: '', objective: '' });
        setTagsInput(Array.isArray(next.tags) ? next.tags.join(', ') : '');
        setLearnerVisible(Boolean(next.learner_visible));
        setDraftMd(next.draft_markdown || '');
        if (Array.isArray(next.messages)) {
            setMessages(next.messages);
        }
        if (bumpEditor) {
            if (slide !== undefined && slidesKeepRef.current) {
                slidesKeepRef.current = { ...slidesKeepRef.current, undoable: true, index: slide ? slide - 1 : slidesKeepRef.current.index };
            }
            setEditorRevision((r) => r + 1);
            setShownVersion('draft');
        }
        if (highlight && highlight.length > 0) {
            const label = highlight.includes('__all__')
                ? __('Entire SOP refined live')
                : highlight.includes('__meta__')
                    ? __('SOP metadata updated live')
                    : __('Updated live: :sections', { sections: highlight.join(', ') });
            setLiveNote(label);
            clearTimeout(noteTimerRef.current);
            noteTimerRef.current = setTimeout(() => setLiveNote(null), 5000);
        }
    }, [queue]);

    useEffect(() => {
        if (data && initializedIdRef.current !== `${data.id}:${view || role}`) {
            initializedIdRef.current = `${data.id}:${view || role}`;
            syncSopState(data, { bumpEditor: true });
            const canEditLoaded = data.my_access === 'edit' || data.my_access === 'manage';
            if (canEditLoaded) {
                editOpenedAtRef.current = Date.now();
                setDocMode('edit');
            } else {
                setDocMode('read');
            }
        }
    }, [data, view, role, syncSopState]);

    useEffect(() => {
        const warn = (e) => {
            if (queue.dirty) e.preventDefault();
        };
        window.addEventListener('beforeunload', warn);
        return () => {
            window.removeEventListener('beforeunload', warn);
            queue.flush();
            clearTimeout(noteTimerRef.current);
            streamAbortRef.current?.abort();
        };
    }, [queue]);

    // Live collaborative presence & sync heartbeat (3.5s)
    useEffect(() => {
        if (!sopId || !sop) return undefined;
        let cancelled = false;
        const poll = async () => {
            if (cancelled || document.visibilityState === 'hidden' || queue.busy) return;
            const sentRev = draftRevRef.current;
            try {
                const res = await api(
                    'GET',
                    `${base}/sop/${sopId}/sync?since_rev=${sentRev}&mode=${docMode}`,
                );
                if (cancelled || !res.data) return;
                if (Array.isArray(res.data.presence)) {
                    setPresence(res.data.presence);
                }
                if (res.data.changed && res.data.sop) {
                    // Never remount the TipTap editor (which would wipe the Ctrl+Z undo stack)
                    // when the server revision is our own save or matches our current local draft.
                    const serverRev = Number(res.data.sop.draft_rev || 0);
                    const serverMd = String(res.data.sop.draft_markdown || '');
                    if (queue.busy || serverRev <= draftRevRef.current || serverMd === String(draftMdRef.current || '')) {
                        if (serverRev > draftRevRef.current) {
                            draftRevRef.current = serverRev;
                        }
                        return;
                    }
                    if (!queue.dirty && docMode !== 'read' && Date.now() - lastLocalEditAtRef.current < 2500) {
                        return; // Between two words: the next beat brings it.
                    }
                    if (!queue.dirty) {
                        syncSopState(res.data.sop, { bumpEditor: true });
                        if (res.data.draft_updated_by) {
                            setLiveNote(__('Updated by :name', { name: res.data.draft_updated_by }));
                            clearTimeout(noteTimerRef.current);
                            noteTimerRef.current = setTimeout(() => setLiveNote(null), 4000);
                        }
                    } else {
                        setConflictInfo({
                            updatedBy: res.data.draft_updated_by || __('a collaborator'),
                            serverSop: res.data.sop,
                        });
                    }
                }
            } catch {
                // Silent heartbeat retry on transient hiccups.
            }
        };
        poll();
        const timer = setInterval(poll, 3500);
        return () => {
            cancelled = true;
            clearInterval(timer);
        };
    }, [base, sopId, Boolean(sop), docMode, queue, syncSopState]);

    const slidesLayout = meta?.layout === 'slides';
    const handleEditorChange = useCallback((nextDocMd) => {
        const next = String(nextDocMd || '');
        // The page shows the text alone: the design of the slides stays with it.
        const fullMd = slidesLayout ? next : withDeckOf(next, draftMdRef.current);
        // Ignore initial TipTap normalization updates right when switching into Modify mode.
        if (Date.now() - editOpenedAtRef.current < 400 || fullMd === draftMdRef.current) {
            return;
        }
        lastLocalEditAtRef.current = Date.now();
        // At once: a save asked before the next render takes this text.
        draftMdRef.current = fullMd;
        setDraftMd(fullMd);
        queue.push({ draft_markdown: fullMd });
    }, [queue, slidesLayout]);

    const handleCreateRoleInline = useCallback(async (roleName) => {
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/roles`, {
                name: roleName,
                color: 'orange',
                upsert: true,
            });
            const created = res.data;
            setDirectory((prev) => (
                prev.roles.some((r) => r.id === created.id)
                    ? prev
                    : { ...prev, roles: [...prev.roles, created] }
            ));
            toast.success(__('Business role created.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    }, [workspace.id]);

    const handleSaveAccess = useCallback(async (rules) => {
        try {
            const res = await api('PUT', `${base}/sop/${sopId}/access`, { rules });
            setSop((prev) => (prev ? { ...prev, access_rules: res.data } : prev));
            toast.success(__('Access updated.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    }, [base, sopId]);

    const mentionConfig = useMemo(() => ({
        getItems: () => [
            ...(directory.roles || []).map((r) => ({
                key: `role-${r.id}`,
                kind: 'role',
                name: r.name,
                slug: r.slug,
                color: r.color,
                subtitle: `${(r.members || []).length} membre${(r.members || []).length > 1 ? 's' : ''}`,
            })),
            ...(directory.teams || []).map((t) => ({
                key: `team-${t.id}`,
                kind: 'team',
                name: t.name,
                slug: t.name.toLowerCase(),
                subtitle: __('Team'),
            })),
        ],
        onCreateRole: handleCreateRoleInline,
    }), [directory, handleCreateRoleInline]);

    // Real-time VoiceProvider sink: spoken answers & live tool edits sync straight into the Studio!
    const voiceTargetId = `sop:${sopId}`;
    const isVoiceActiveHere = voice.active && voice.owner?.id === voiceTargetId;

    useEffect(() => {
        if (!sopId || !voice.registerSink) return undefined;
        return voice.registerSink(voiceTargetId, {
            onEvent: (event, payload) => {
                if (event === 'tool-result' && payload?.result?.sop) {
                    syncSopState(payload.result.sop, {
                        remote: true,
                        bumpEditor: true,
                        highlight: payload.result.changed_sections || [payload.result.summary],
                        slide: payload.result.slide ?? null,
                    });
                } else if (event === 'user-message' && payload?.text) {
                    setMessages((prev) => [
                        ...prev,
                        { id: payload.message_id || `u-${Date.now()}`, role: 'user', content: payload.text, ops: [], created_at: new Date().toISOString() },
                    ]);
                } else if (event === 'message' && payload?.text) {
                    setMessages((prev) => [
                        ...prev,
                        { id: payload.message_id || `a-${Date.now()}`, role: 'assistant', content: payload.text, ops: [], created_at: new Date().toISOString() },
                    ]);
                }
            },
        });
    }, [sopId, voice, voiceTargetId, syncSopState]);

    const toggleVoiceInterview = () => {
        if (isVoiceActiveHere) {
            voice.stop();
            return;
        }
        voice.start({
            id: voiceTargetId,
            path: `${base}/sop/${sopId}`,
            mode: 'sop',
            returnTo: `/app/knowledge/sop/${sopId}`,
            title: title || 'SOP Studio',
        });
    };

    const stopInterviewStream = useCallback(() => {
        streamAbortRef.current?.abort();
        streamAbortRef.current = null;
    }, []);

    const handleConfirmCrossAction = async (item, confirmed) => {
        if (!item || confirmingId) return;
        setConfirmingId(item.id);
        try {
            const res = await api('POST', `${base}/sop/${sopId}/confirm-action`, {
                name: item.name,
                input: item.input || {},
                confirmed: Boolean(confirmed),
            });
            setPendingConfirmations((prev) => prev.filter((c) => c.id !== item.id));
            if (res.data?.sop) {
                syncSopState(res.data.sop, { bumpEditor: false, remote: true });
            }
            if (confirmed) {
                toast.success(res.data?.summary || __('Action executed.'));
            } else {
                toast(res.data?.summary || __('Action cancelled.'));
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setConfirmingId(null);
        }
    };

    const sendInterviewMessage = async (textOverride = null) => {
        const clean = String(typeof textOverride === 'string' ? textOverride : chatInput).trim();
        if (!clean || sendingChat) return;
        setChatInput('');

        if (isVoiceActiveHere) {
            voice.sendNote(clean);
            return;
        }

        const optimisticId = `tmp-${Date.now()}`;
        setMessages((prev) => [
            ...prev,
            { id: optimisticId, role: 'user', content: clean, ops: [], created_at: new Date().toISOString() },
        ]);
        setSendingChat(true);
        setStreamingText('');
        setStreamingFocus('');
        setPendingConfirmations([]);

        const controller = new AbortController();
        streamAbortRef.current = controller;
        let receivedDone = false;
        let updatedDuringStream = false;

        try {
            // The assistant works on what is on the screen.
            await queue.flush();
            const headers = requestHeaders({
                Accept: 'text/event-stream',
                'Content-Type': 'application/json',
            });

            const response = await fetch(`${base}/sop/${sopId}/interview/stream`, {
                method: 'POST',
                headers,
                credentials: 'same-origin',
                signal: controller.signal,
                body: JSON.stringify({ message: clean }),
            });

            if (!response.ok || !response.body) {
                let errData = {};
                try {
                    errData = await response.json();
                } catch {
                    // ignore non-JSON body
                }
                if (response.status === 402 && isCreditsExhaustedCode(errData?.code)) {
                    announceCreditsExhausted(errData.code);
                }
                const err = new Error(errData?.message || `HTTP ${response.status}`);
                err.status = response.status;
                err.code = errData?.code;
                throw err;
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';

            const handleSseBlock = (rawBlock) => {
                const lines = rawBlock.split(/\r?\n/);
                let evType = 'message';
                const dataLines = [];
                for (const line of lines) {
                    if (line.startsWith('event:')) {
                        evType = line.slice(6).trim();
                    } else if (line.startsWith('data:')) {
                        dataLines.push(line.slice(5).trimStart());
                    }
                }
                if (dataLines.length === 0) return;
                let payload = null;
                try {
                    payload = JSON.parse(dataLines.join('\n'));
                } catch {
                    return;
                }

                if (evType === 'text-delta' && typeof payload?.text === 'string') {
                    setStreamingText((prev) => prev + payload.text);
                } else if (evType === 'tool-call' && payload?.name) {
                    setStreamingFocus(SOP_TOOL_FOCUS[payload.name] || `Exécution de ${payload.name}…`);
                } else if (evType === 'progress' && payload?.focus) {
                    setStreamingFocus(String(payload.focus));
                } else if (evType === 'sop-updated' && payload?.sop) {
                    updatedDuringStream = true;
                    syncSopState(payload.sop, {
                        remote: true,
                        bumpEditor: true,
                        highlight: payload.changed_sections || (payload.summary ? [payload.summary] : []),
                        slide: payload.slide ?? null,
                    });
                } else if (evType === 'confirmation' && payload?.name) {
                    setPendingConfirmations((prev) => {
                        const id = payload.tool_use_id || `cf-${Date.now()}`;
                        if (prev.some((x) => x.id === id)) return prev;
                        return [...prev, {
                            id,
                            name: payload.name,
                            input: payload.input || {},
                            summary: payload.summary || payload.name,
                        }];
                    });
                } else if (evType === 'done' && payload) {
                    receivedDone = true;
                    setStreamingText('');
                    setStreamingFocus('');
                    if (Array.isArray(payload.pending_confirmations)) {
                        setPendingConfirmations(payload.pending_confirmations);
                    }
                    if (payload.sop) {
                        syncSopState(payload.sop, {
                            remote: true,
                            bumpEditor: (payload.changed_sections || []).length > 0 && !updatedDuringStream,
                            highlight: payload.changed_sections || [],
                        });
                        // The slides the assistant wrote are drawn here: saved so, it sees and moves their elements next time.
                        const text = String(payload.sop.draft_markdown || '');
                        const drawn = payload.sop.sop_meta?.layout === 'slides' ? refreshDeckMarkdown(text) : text;
                        if (drawn !== text && !queue.dirty) {
                            draftMdRef.current = drawn;
                            setDraftMd(drawn);
                            queue.push({ draft_markdown: drawn }, 0);
                        }
                    }
                } else if (evType === 'error') {
                    toast.error(payload?.message || __('Something went wrong on our side. Try again in a moment.'));
                }
            };

            while (true) {
                const { value, done } = await reader.read();
                if (done) break;
                buffer += decoder.decode(value, { stream: true });
                let sepIdx;
                while ((sepIdx = buffer.indexOf('\n\n')) !== -1) {
                    const block = buffer.slice(0, sepIdx).trim();
                    buffer = buffer.slice(sepIdx + 2);
                    if (block) handleSseBlock(block);
                }
            }
            if (buffer.trim()) {
                handleSseBlock(buffer.trim());
            }

            if (!receivedDone) {
                const refreshed = await api('GET', `${base}/sop/${sopId}`);
                if (refreshed?.data) {
                    syncSopState(refreshed.data, { bumpEditor: false, remote: true });
                }
            }
        } catch (err) {
            if (err?.name === 'AbortError') {
                api('GET', `${base}/sop/${sopId}`)
                    .then((r) => r?.data && syncSopState(r.data, { bumpEditor: false, remote: true }))
                    .catch(() => {});
            } else {
                toast.error(humanError(err));
                if (!updatedDuringStream) {
                    setMessages((prev) => prev.filter((m) => m.id !== optimisticId));
                    setChatInput(clean);
                }
            }
        } finally {
            streamAbortRef.current = null;
            setSendingChat(false);
            setStreamingText('');
            setStreamingFocus('');
        }
    };

    const handlePublish = async (changelog) => {
        setPublishing(true);
        try {
            const saved = await persistDraft({
                title: title.trim() || 'Procédure',
                sop_meta: meta,
                tags: tagsInput.split(',').map((t) => t.trim()).filter(Boolean),
                learner_visible: learnerVisible,
                draft_markdown: draftMdRef.current,
            });
            if (!saved) {
                // Never publish something else than what is on the screen: the banner or the message says why.
                setPublishOpen(false);
                return;
            }
            const res = await api('POST', `${base}/sop/${sopId}/publish`, {
                changelog,
                source: isVoiceActiveHere ? 'live_interview' : 'manual',
            });
            syncSopState(res.data, { bumpEditor: false, remote: true });
            setShownVersion('draft');
            setPublishOpen(false);
            toast.success(__('Version v:n published and indexed in Knowledge Base RAG.', { n: res.data.published_version }));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setPublishing(false);
        }
    };

    const handleRestore = async (versionNumber, publishImmediately = false) => {
        try {
            if (!(await queue.flush())) return;
            const res = await api('POST', `${base}/sop/${sopId}/versions/${versionNumber}/restore`, {
                publish: publishImmediately,
            });
            syncSopState(res.data, { bumpEditor: true, highlight: [`v${versionNumber}`] });
            setShownVersion('draft');
            toast.success(__('Version v:n loaded into your working draft.', { n: versionNumber }));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const handleSaveProperties = async (patch) => {
        const saved = await persistDraft(patch);
        setMeta(patch.sop_meta);
        setTagsInput((patch.tags || []).join(', '));
        if (Object.prototype.hasOwnProperty.call(patch, 'learner_visible')) {
            setLearnerVisible(Boolean(patch.learner_visible));
        }
        if (saved) toast.success(__('Saved'));
    };

    const handleInsertImage = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        setUploadingImage(true);
        try {
            const form = new FormData();
            form.append('files[]', file, file.name);
            form.append('title', `${title || 'SOP'} — ${file.name}`);
            const res = await upload(`${base}/files`, form);
            const item = res.data?.[0];
            if (item?.file_url) {
                const current = draftMdRef.current;
                const nextMd = withDeckOf(`${stripSlideDeckBlock(current)}\n\n![${item.title || file.name}](${item.file_url})\n`, current);
                syncSopState({ ...sop, draft_markdown: nextMd, title, sop_meta: meta, learner_visible: learnerVisible }, { bumpEditor: true });
                persistDraft({ draft_markdown: nextMd });
                toast.success(__('Screenshot added to Knowledge Base and inserted into SOP.'));
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setUploadingImage(false);
        }
    };

    const handleImportFile = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        if (file.type?.startsWith('image/')) {
            await handleInsertImage({ target: { files: [file], value: '' } });
            return;
        }
        // A Word file or a PDF is read by the platform, which gives back its structure; a scan is refused there.
        const isDocument = /\.(pdf|docx?)$/i.test(file.name) || file.type === 'application/pdf';
        const reading = isDocument ? toast.loading(__('Reading the document…')) : null;
        try {
            let text;
            if (isDocument) {
                const form = new FormData();
                form.append('file', file, file.name);
                const imported = (await upload(`${base}/sop/${sopId}/import`, form)).data;
                text = imported.markdown.trim();
                if (imported.images_dropped > 0) {
                    toast.message(__(':count image(s) of the document could not be brought in.', { count: imported.images_dropped }));
                }
            } else {
                text = (await file.text()).trim();
            }
            if (!text) {
                toast.error(__('The selected file is empty.'));
                return;
            }
            const current = draftMdRef.current;
            const nextMd = current.trim() ? withDeckOf(`${stripSlideDeckBlock(current)}\n\n${stripSlideDeckBlock(text)}`, current) : text;
            const cleanBaseName = file.name.replace(/\.[^.]+$/, '').trim();
            const nextTitle = (!title || untitled(title)) && cleanBaseName ? cleanBaseName : title;
            setTitle(nextTitle);
            syncSopState({ ...sop, title: nextTitle, draft_markdown: nextMd, sop_meta: meta, learner_visible: learnerVisible }, { bumpEditor: true });
            await persistDraft({ title: nextTitle, draft_markdown: nextMd });
            toast.success(__('File imported into SOP.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            if (reading !== null) {
                toast.dismiss(reading);
            }
        }
    };

    const applyTemplate = async (tpl) => {
        if (!tpl?.markdown) return;
        const nextMd = tpl.markdown;
        const nextTags = Array.isArray(tpl.default_tags) && tpl.default_tags.length > 0 ? tpl.default_tags : tagsList;
        const nextMeta = { ...meta, template: tpl.id };
        setMeta(nextMeta);
        setTagsInput(nextTags.join(', '));
        syncSopState({
            ...sop,
            draft_markdown: nextMd,
            sop_meta: nextMeta,
            tags: nextTags,
            title,
            learner_visible: learnerVisible,
        }, { bumpEditor: true });
        const saved = await persistDraft({
            draft_markdown: nextMd,
            // The design of the replaced text goes with it.
            draft_deck: null,
            sop_meta: nextMeta,
            tags: nextTags,
        });
        if (saved) toast.success(__('Template applied: :name', { name: tpl.name }));
    };

    const handleDeleteTemplate = async (e, tpl) => {
        e.stopPropagation();
        try {
            await api('DELETE', `${base}/sop/templates/${tpl.id}`);
            setTemplates((prev) => prev.filter((t) => t.id !== tpl.id));
            toast.success(__('Team template deleted.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    // Shown as a page or as slides: lossless switch preserving all live visual diagrams in both directions!
    const setLayout = async (layout) => {
        if ((meta?.layout || 'document') === layout) return;
        const nextMeta = { ...meta, layout };
        setMeta(nextMeta);
        editOpenedAtRef.current = Date.now();

        const payload = { sop_meta: nextMeta };
        if (layout === 'document') {
            const refreshed = refreshDeckMarkdown(draftMdRef.current);
            if (refreshed !== draftMdRef.current) {
                draftMdRef.current = refreshed;
                setDraftMd(refreshed);
                payload.draft_markdown = refreshed;
            }
        }
        setEditorRevision((r) => r + 1);
        await persistDraft(payload);
    };
    const saveVisualBoards = useCallback((boards) => {
        setMeta((prev) => {
            const nextMeta = { ...prev, visual_boards: boards };
            persistDraft({ sop_meta: nextMeta });
            return nextMeta;
        });
    }, [persistDraft]);
    const uploadSlideImage = async (file) => {
        if (!file) return '';
        setUploadingImage(true);
        try {
            const form = new FormData();
            form.append('files[]', file, file.name);
            form.append('title', `${title || 'Présentation'} — ${file.name}`);
            const res = await upload(`${base}/files`, form);
            const item = res.data?.[0];
            if (item?.file_url) {
                return item.file_url;
            }
            return '';
        } catch (err) {
            toast.error(humanError(err));
            return '';
        } finally {
            setUploadingImage(false);
        }
    };

    const exportSlidesPdf = async (deckOverride = null) => {
        const { printSlides } = await import('../canvas/Slides.jsx');
        printSlides(deckOverride || displayedDocMd);
    };

    const handleInlineRolesChange = async (nextRolesStr) => {
        const nextMeta = { ...meta, roles: nextRolesStr };
        setMeta(nextMeta);
        await persistDraft({ sop_meta: nextMeta });
    };

    const produceFromSop = (mode) => {
        const sopTitle = title || sop?.title || 'cette procédure';
        const prompts = {
            tutorial: `Appuie-toi sur notre procédure « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour préparer un tutoriel vidéo filmé étape par étape fidèle à nos règles métier et outils.`,
            course: `Appuie-toi sur notre procédure « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour concevoir une formation complète avec modules structurés, points de contrôle et quiz de validation.`,
            video: `Appuie-toi sur notre procédure « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour créer une capsule vidéo explicative directe et dynamique pour nos équipes.`,
            webinar: slidesLayout
                ? `Prépare un webinaire animé par l'agent à partir de notre présentation « ${sopTitle} » (ID: ${sopId}) de la base de connaissances : ses diapositives publiées sont le support montré à l'écran.`
                : `Appuie-toi sur notre procédure « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour préparer une session live interactive / agent de démo 24h/24 capable de guider nos équipes sur ce process.`,
        };
        navigate('/app/chat', { state: { draft: prompts[mode], creationMode: mode } });
    };

    const clampSopDrawerWidth = useCallback((candidate, containerEl) => {
        const containerW = containerEl?.clientWidth || editorPaneRef.current?.parentElement?.clientWidth || (window.innerWidth - 240);
        const minDrawer = 320;
        const minEditor = 460;
        const maxDrawer = Math.min(680, Math.max(minDrawer, containerW - minEditor));
        return Math.round(Math.max(minDrawer, Math.min(maxDrawer, candidate)));
    }, []);

    // Re-clamp right drawer automatically when the sidebar or browser window resizes.
    useEffect(() => {
        const container = editorPaneRef.current?.parentElement;
        if (!container) {
            return undefined;
        }
        const reclamp = () => setDrawerWidth((cur) => (cur === null ? null : clampSopDrawerWidth(cur, container)));
        if (typeof ResizeObserver !== 'undefined') {
            const ro = new ResizeObserver(reclamp);
            ro.observe(container);
            return () => ro.disconnect();
        }
        window.addEventListener('resize', reclamp);
        return () => window.removeEventListener('resize', reclamp);
    }, [clampSopDrawerWidth]);

    const startResize = (e) => {
        e.preventDefault();
        const startX = e.clientX;
        const aside = e.currentTarget.parentElement;
        const container = aside?.parentElement || editorPaneRef.current?.parentElement;
        const startW = aside ? aside.getBoundingClientRect().width : 440;
        const prevCursor = document.body.style.cursor;
        const prevSelect = document.body.style.userSelect;
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        const onMove = (ev) => {
            setDrawerWidth(clampSopDrawerWidth(startW + (startX - ev.clientX), container));
        };
        const onUp = () => {
            document.body.style.cursor = prevCursor;
            document.body.style.userSelect = prevSelect;
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
        };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    };

    if (error) return error?.status === 403 ? <Forbidden /> : <LoadError error={error} retry={reload} />;
    if (!data || !sop) return <Loading />;

    const myAccess = sop.my_access || (isCreator ? 'manage' : 'read');
    const canEdit = myAccess === 'edit' || myAccess === 'manage';
    const canManageSop = isCreator && myAccess === 'manage';
    const canUseDocAi = isCreator && canEdit;
    const otherCollaborators = presence.filter((p) => !p.is_self);

    const publishedVersion = sop.published_version || 0;
    const versions = sop.versions || [];
    const activePreviewVer = shownVersion === 'draft'
        ? null
        : versions.find((v) => v.version_number === shownVersion) || null;
    const displayedMarkdown = activePreviewVer ? activePreviewVer.content_markdown : draftMd;
    // Ensure legacy presentations viewed as Document automatically expose live ```visual blocks!
    const draftDocMd = !slidesLayout ? refreshDeckMarkdown(draftMd) : draftMd;
    const displayedDocMd = !slidesLayout ? refreshDeckMarkdown(displayedMarkdown) : displayedMarkdown;
    const isReadingHistorical = activePreviewVer !== null;
    const showAiPanel = canUseDocAi && (aiOpen || isVoiceActiveHere);
    const showCommentsPanel = !showAiPanel && commentsOpen;
    const hasRightPanel = showAiPanel || showCommentsPanel;
    const openComments = comments.filter((c) => !c.resolved);
    const openCommentsCount = openComments.length;
    const resolvedCommentsCount = comments.length - openCommentsCount;
    const filteredComments = comments.filter((c) => (commentFilter === 'resolved' ? c.resolved : !c.resolved));
    const headings = extractHeadings(displayedDocMd);

    const scrollToHeading = (headingText, index) => {
        const container = editorPaneRef.current;
        if (!container) return;
        const els = Array.from(container.querySelectorAll('h1, h2, h3'));
        const byIndex = els[index];
        const byText = els.find((el) => (el.textContent || '').trim().toLowerCase() === headingText.toLowerCase());
        (byText || byIndex)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        setOutlineOpen(false);
    };

    const toggleCommentsPane = () => {
        if (showCommentsPanel) {
            setCommentsOpen(false);
        } else {
            if (isVoiceActiveHere) voice.stop();
            setAiOpen(false);
            setCommentsOpen(true);
        }
    };

    // A passage underlined in the page opens its comment in the panel, and a comment's quote leads back to its passage.
    const openCommentFromPage = (id) => {
        if (isVoiceActiveHere) voice.stop();
        setAiOpen(false);
        setCommentFilter('open');
        setCommentsOpen(true);
        setFocusedComment(String(id));
        setTimeout(() => document.querySelector(`[data-testid="sop-comment-${id}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 80);
    };
    const showCommentedPassage = (id) => {
        setFocusedComment(String(id));
        const marks = document.querySelectorAll(`.comment-mark[data-comment-id="${id}"]`);
        marks[0]?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        marks.forEach((m) => {
            m.classList.add('comment-mark-flash');
            setTimeout(() => m.classList.remove('comment-mark-flash'), 1600);
        });
    };

    const toggleAiPane = () => {
        setCommentsOpen(false);
        setAiOpen((v) => !v);
    };

    const handleCreateAnotherSop = async () => {
        if (creatingNew) return;
        setCreatingNew(true);
        try {
            const created = await createBlankSop(base);
            if (created?.id) {
                navigate(`/app/knowledge/sop/${created.id}`, {
                    state: { openInterview: false, from: location.state?.from || '/app/sops' },
                });
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingNew(false);
        }
    };
    const tagsList = tagsInput.split(',').map((t) => t.trim()).filter(Boolean);
    const hasMeta = Boolean(meta.owner || meta.roles || meta.tools || meta.frequency || meta.sla);

    const scrollKey = `${messages.length}:${sendingChat}:${streamingText.length}:${streamingFocus}:${pendingConfirmations.length}`;

    const composerNode = isVoiceActiveHere ? (
        <VoiceConsole compact />
    ) : (
        <ChatComposer
            compact
            text={chatInput}
            setText={setChatInput}
            onSend={sendInterviewMessage}
            sending={sendingChat}
            running={sendingChat}
            onStop={stopInterviewStream}
            placeholder={__('Describe a step, rule, tool or ask the AI to refine the SOP…')}
            ariaLabel={__('Describe a step, rule, tool or ask the AI to refine the SOP…')}
            leftActions={(
                <IconButton
                    size="sm"
                    label={__('Insert screenshot')}
                    tooltip="top"
                    disabled={uploadingImage}
                    onClick={() => imageInputRef.current?.click()}
                    data-testid="sop-attach-screenshot"
                >
                    <Plus />
                </IconButton>
            )}
            rightActions={(
                <>
                    <ChatDictation
                        endpoint={`/api/workspaces/${workspace.id}/assistant/transcriptions`}
                        liveSessionEndpoint={`/api/workspaces/${workspace.id}/dictation/session`}
                        value={chatInput}
                        onChange={setChatInput}
                    />
                    <IconButton
                        size="sm"
                        label={__('Talk')}
                        tooltip="top"
                        onClick={toggleVoiceInterview}
                        disabled={sendingChat}
                        data-testid="sop-start-voice"
                    >
                        <AudioLines />
                    </IconButton>
                </>
            )}
        />
    );

    return (
        <div className="flex h-full min-h-0 overflow-hidden bg-[var(--ds-surface-1)]" data-testid="sop-studio-page">
            {/* LEFT / PRIMARY VIEW: Document-first SOP Canvas */}
            <section
                ref={editorPaneRef}
                className={cn(
                    'flex min-w-0 flex-1 flex-col bg-[var(--ds-surface-1)]',
                    hasRightPanel && 'hidden md:flex',
                )}
                data-testid="sop-editor-pane"
            >
                {/* Floating 48px top bar with 76px progressive feather (zero hard border-b) */}
                <div className="relative z-20 shrink-0">
                    <div
                        aria-hidden="true"
                        className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                        style={{ height: 'var(--ds-header-feather-h)' }}
                    />
                    <header className="relative flex h-12 shrink-0 flex-nowrap items-center gap-2 px-3 sm:px-4">
                        <div className="flex min-w-0 flex-1 items-center gap-1 overflow-hidden">
                            <UnfoldSidebar />
                            <Tooltip label={__('Knowledge Base')} side="bottom">
                                <Button asChild variant="ghost" size="icon-sm" className="shrink-0 text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]">
                                    <Link to="/app/knowledge" aria-label={__('Back')}>
                                        <ArrowLeft className="size-4" />
                                    </Link>
                                </Button>
                            </Tooltip>

                            {/* Document Title Menu (`Untitled ▾`) consolidating versions, metadata, roles, templates & production */}
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger
                                    className="inline-flex h-8 min-w-0 max-w-full items-center gap-1.5 rounded-lg px-2 text-sm font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                                    data-testid="sop-title-menu"
                                >
                                    <FileText className="size-4 shrink-0 text-[var(--ds-text-muted)]" />
                                    <span className="truncate">{title || __('Untitled')}</span>
                                    <ChevronDown className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="w-auto min-w-[240px] max-w-[calc(100vw-2rem)]">
                                    <DropdownMenuLabel className="flex items-center justify-between gap-3 text-xs font-normal text-[var(--ds-text-muted)]">
                                        <span className="inline-flex items-center gap-1.5">
                                            <span className={cn('size-2 rounded-full', publishedVersion > 0 ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-text-muted)]')} />
                                            {publishedVersion > 0 ? `v${publishedVersion} · ${__('Published')}` : __('Draft')}
                                        </span>
                                        <span>{saveState === 'saving' ? __('Saving…') : saveState === 'dirty' ? __('Unsaved…') : __('Saved')}</span>
                                    </DropdownMenuLabel>
                                    <DropdownMenuSeparator />

                                    <DropdownMenuItem className="whitespace-nowrap" onSelect={toggleCommentsPane} data-testid="sop-comments-btn">
                                        <MessageSquare />
                                        <span>{__('Comments')}</span>
                                        {openCommentsCount > 0 && (
                                            <span className="ml-auto rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] text-[var(--ds-text-secondary)]">{openCommentsCount}</span>
                                        )}
                                    </DropdownMenuItem>

                                    <DropdownMenuSub>
                                        <DropdownMenuSubTrigger className="whitespace-nowrap" data-testid="sop-version-badge">
                                            <History />
                                            <span>{__('SOP Version History')}</span>
                                        </DropdownMenuSubTrigger>
                                        <DropdownMenuSubContent className="w-72">
                                            <DropdownMenuItem onSelect={() => setShownVersion('draft')} className="h-auto py-2">
                                                <span className={cn('size-2 shrink-0 rounded-full', sop.has_unpublished_changes ? 'bg-[var(--ds-brand)]' : 'bg-[var(--ds-green)]')} />
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex items-center gap-2 text-[var(--ds-text-primary)]">
                                                        {publishedVersion > 0 ? `${__('Draft')} (v${publishedVersion})` : __('Draft')}
                                                        <span className="rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] text-[var(--ds-text-secondary)]">{__('Current')}</span>
                                                    </span>
                                                    <span className="block text-xs text-[var(--ds-text-muted)]">
                                                        {sop.has_unpublished_changes ? __('Unpublished edits') : __('Saved')}
                                                    </span>
                                                </span>
                                                {shownVersion === 'draft' && <Check className="text-[var(--ds-brand)]" />}
                                            </DropdownMenuItem>
                                            {versions.length > 0 && <DropdownMenuSeparator />}
                                            {versions.map((v) => (
                                                <DropdownMenuItem
                                                    key={v.version_number}
                                                    onSelect={() => {
                                                        setShownVersion(v.version_number);
                                                        setDocMode('read');
                                                    }}
                                                    className="h-auto py-2"
                                                >
                                                    <span className={cn('size-2 shrink-0 rounded-full', v.status === 'published' ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-border-strong)]')} />
                                                    <span className="min-w-0 flex-1">
                                                        <span className="flex items-center gap-2 text-[var(--ds-text-primary)]">
                                                            {__('Version :n', { n: v.version_number })}
                                                            {v.status === 'published' && (
                                                                <span className="rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] text-[var(--ds-text-secondary)]">{__('Published')}</span>
                                                            )}
                                                        </span>
                                                        <span className="block truncate text-xs text-[var(--ds-text-muted)]">
                                                            {[v.changelog, formatDateTime(v.created_at)].filter(Boolean).join(' · ')}
                                                        </span>
                                                    </span>
                                                    {shownVersion === v.version_number && <Check className="text-[var(--ds-brand)]" />}
                                                </DropdownMenuItem>
                                            ))}
                                            {versions.length > 0 && (
                                                <>
                                                    <DropdownMenuSeparator />
                                                    <DropdownMenuItem onSelect={() => setHistoryOpen(true)} className="whitespace-nowrap" data-testid="sop-history-btn">
                                                        <GitCompare /><span>{__('Diff vs draft')}</span>
                                                    </DropdownMenuItem>
                                                </>
                                            )}
                                        </DropdownMenuSubContent>
                                    </DropdownMenuSub>

                                    <DropdownMenuSeparator />

                                    <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setPropsOpen(true)} data-testid="sop-meta-btn">
                                        <SlidersHorizontal /><span>{__('Metadata & @Roles')}</span>
                                    </DropdownMenuItem>

                                    {isCreator && (
                                        <DropdownMenuSub>
                                            <DropdownMenuSubTrigger className="whitespace-nowrap" data-testid="sop-produce-menu">
                                                <Sparkles className="text-[var(--ds-brand)]" />
                                                <span>{__('Produce from SOP')}</span>
                                            </DropdownMenuSubTrigger>
                                            <DropdownMenuSubContent className="w-auto min-w-[240px]">
                                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('tutorial')}>
                                                    <Clapperboard /><span>{__('Filmed tutorial')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                                </DropdownMenuItem>
                                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('course')}>
                                                    <GraduationCap /><span>{__('Full course + quiz')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                                </DropdownMenuItem>
                                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('video')}>
                                                    <Film /><span>{__('Direct 2D video')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                                </DropdownMenuItem>
                                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('webinar')}>
                                                    <Radio /><span>{__('Live 24/7 Demo Agent')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                                </DropdownMenuItem>
                                            </DropdownMenuSubContent>
                                        </DropdownMenuSub>
                                    )}

                                    {isCreator && canEdit && (
                                        <DropdownMenuItem
                                            className="whitespace-nowrap"
                                            disabled={!draftMd.trim()}
                                            onSelect={() => setTemplateDialogOpen(true)}
                                            data-testid="sop-save-as-template-btn"
                                        >
                                            <BookmarkPlus /><span>{__('Save as team template')}</span>
                                        </DropdownMenuItem>
                                    )}

                                    <DropdownMenuSeparator />

                                    {slidesLayout ? (
                                        <>
                                            <DropdownMenuItem
                                                className="whitespace-nowrap"
                                                onSelect={() => (canEdit ? exportSlidesPdf() : downloadSlidesPdf(`${base}/sop/${sopId}/pdf`))}
                                                data-testid="sop-export-slides-pdf"
                                            >
                                                <Download /><span>{__('Export as PDF (16:9)')}</span>
                                            </DropdownMenuItem>
                                            {canEdit && (
                                                <DropdownMenuItem
                                                    className="whitespace-nowrap"
                                                    onSelect={() => downloadSlidesPptx({ content: displayedDocMd, title })}
                                                    data-testid="sop-export-slides-pptx"
                                                >
                                                    <Presentation /><span>{__('Export to PowerPoint')}</span>
                                                </DropdownMenuItem>
                                            )}
                                        </>
                                    ) : (
                                        <>
                                            <DropdownMenuItem asChild className="whitespace-nowrap">
                                                <a href={`${base}/sop/${sopId}/pdf`} data-testid="sop-export-pdf">
                                                    <Download /><span>{__('Export SOP as PDF')}</span>
                                                </a>
                                            </DropdownMenuItem>
                                            {canEdit && (
                                                <DropdownMenuItem
                                                    className="whitespace-nowrap"
                                                    onSelect={() => downloadDocx({ content: displayedDocMd, meta, title })}
                                                    data-testid="sop-export-docx"
                                                >
                                                    <FileText /><span>{__('Export to Word')}</span>
                                                </DropdownMenuItem>
                                            )}
                                        </>
                                    )}
                                    <DropdownMenuItem
                                        className="whitespace-nowrap"
                                        onSelect={() => {
                                            navigator.clipboard?.writeText(displayedMarkdown);
                                            toast.success(__('Copied'));
                                        }}
                                    >
                                        <Copy /><span>{__('Copy the text')}</span>
                                    </DropdownMenuItem>

                                    {canManageSop && (
                                        <>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                className="whitespace-nowrap text-[var(--ds-danger)] focus:text-[var(--ds-danger)]"
                                                onSelect={() => setDeleteOpen(true)}
                                                data-testid="sop-delete-btn"
                                            >
                                                <Trash2 /><span>{__('Delete SOP')}</span>
                                            </DropdownMenuItem>
                                        </>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>

                            {/* Quick "+" button next to title (creators/admins only) */}
                            {isCreator && (
                                <Tooltip label={__('New SOP process')} side="bottom">
                                    <button
                                        type="button"
                                        disabled={creatingNew}
                                        onClick={handleCreateAnotherSop}
                                        aria-label={__('New SOP process')}
                                        data-testid="sop-new-btn"
                                        className="grid hit size-7 shrink-0 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-40"
                                    >
                                        {creatingNew ? <Loader2 className="size-3.5 animate-spin" /> : <Plus className="size-4" />}
                                    </button>
                                </Tooltip>
                            )}

                            {/* Quiet ghost Outline toggle inside single header (Document mode only, hidden while Atelier Visuel is open) */}
                            {!slidesLayout && !docVisualStudioOpen && (
                                <Tooltip label={__('Document outline')} side="bottom">
                                    <button
                                        type="button"
                                        aria-label={__('Document outline')}
                                        aria-expanded={outlineOpen}
                                        data-testid="sop-outline-btn"
                                        onClick={() => setOutlineOpen((v) => !v)}
                                        className={cn(
                                            'hidden hit size-7 shrink-0 place-items-center rounded-lg transition-colors sm:grid',
                                            outlineOpen
                                                ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                                : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <AlignLeft className="size-4" />
                                    </button>
                                </Tooltip>
                            )}
                        </div>

                        {/* Right side: Claude-minimal quiet controls — Saved check · Mode/Zoom · Share · Publish · Show chat */}
                        <div className="ml-auto flex shrink-0 items-center justify-end gap-1.5">
                            {liveNote ? (
                                <span className="hidden items-center gap-1 truncate text-xs font-medium text-[var(--ds-brand)] 2xl:inline-flex" data-testid="sop-live-banner">
                                    <Sparkles className="size-3.5" />{liveNote}
                                </span>
                            ) : (
                                <Tooltip
                                    label={saveState === 'saving' ? __('Saving…') : saveState === 'dirty' ? __('Unsaved…') : __('Saved')}
                                    side="bottom"
                                >
                                    <span
                                        className="grid size-7 shrink-0 place-items-center text-[var(--ds-text-muted)]"
                                        aria-label={saveState === 'saving' ? __('Saving…') : saveState === 'dirty' ? __('Unsaved…') : __('Saved')}
                                    >
                                        {saveState === 'saving' ? (
                                            <Loader2 className="size-3.5 animate-spin text-[var(--ds-text-secondary)]" />
                                        ) : saveState === 'dirty' ? (
                                            <span className="size-2 rounded-full bg-[var(--ds-brand)]" />
                                        ) : (
                                            <CheckCircle2 className="size-4 text-[var(--ds-green)]" />
                                        )}
                                    </span>
                                </Tooltip>
                            )}

                            {/* Unified Claude-style Mode · Format · Zoom menu (zero secondary toolbar row!) */}
                            {!slidesLayout && !docVisualStudioOpen && (
                                <DropdownMenu modal={false}>
                                    <DropdownMenuTrigger
                                        className="hidden h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)] sm:inline-flex"
                                        data-testid="sop-mode-dropdown"
                                    >
                                        {docMode === 'edit' && canEdit ? (
                                            <Pencil className="size-3.5 shrink-0" />
                                        ) : (
                                            <BookOpen className="size-3.5 shrink-0" />
                                        )}
                                        <span className={cn(hasRightPanel ? 'hidden xl:inline' : 'inline')}>
                                            {docMode === 'edit' && canEdit ? __('Editing') : __('Reading')}
                                        </span>
                                        {zoom !== 100 && (
                                            <span className="text-[12px] tabular-nums text-[var(--ds-text-muted)]">{zoom}%</span>
                                        )}
                                        <ChevronDown className="size-3 shrink-0 text-[var(--ds-text-muted)]" />
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-auto min-w-[232px]">
                                        {canEdit && (
                                            <DropdownMenuItem
                                                disabled={isReadingHistorical}
                                                data-testid="sop-mode-edit"
                                                onSelect={() => {
                                                    editOpenedAtRef.current = Date.now();
                                                    setDocMode('edit');
                                                }}
                                                className="whitespace-nowrap"
                                            >
                                                <Pencil className="size-4 shrink-0" />
                                                <span className="whitespace-nowrap">{__('Editing')}</span>
                                                {docMode === 'edit' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                            </DropdownMenuItem>
                                        )}
                                        <DropdownMenuItem
                                            data-testid="sop-mode-read"
                                            onSelect={() => setDocMode('read')}
                                            className="whitespace-nowrap"
                                        >
                                            <BookOpen className="size-4 shrink-0" />
                                            <span className="whitespace-nowrap">{__('Reading')}</span>
                                            {docMode === 'read' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                        {isCreator && canEdit && (
                                            <>
                                                <DropdownMenuSeparator />
                                                {[['document', FileText, __('Document')], ['slides', Presentation, __('Presentation')]].map(([key, Icon, label]) => (
                                                    <DropdownMenuItem
                                                        key={key}
                                                        data-testid={`sop-layout-${key}`}
                                                        disabled={isReadingHistorical}
                                                        onSelect={() => setLayout(key)}
                                                        className="whitespace-nowrap"
                                                    >
                                                        <Icon className="size-4 shrink-0" />
                                                        <span className="whitespace-nowrap">{label}</span>
                                                        {(meta?.layout || 'document') === key && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                                    </DropdownMenuItem>
                                                ))}
                                            </>
                                        )}
                                        <DropdownMenuSeparator />
                                        <div
                                            className="flex h-8 items-center justify-between gap-3 whitespace-nowrap px-2"
                                            data-testid="sop-zoom-dropdown"
                                        >
                                            <span className="inline-flex items-center gap-2 text-xs font-medium text-[var(--ds-text-secondary)]">
                                                <Search className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                                <span>{__('Zoom')}</span>
                                            </span>
                                            <div className="inline-flex shrink-0 items-center gap-0.5 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-0.5">
                                                <button
                                                    type="button"
                                                    disabled={zoom <= 75}
                                                    aria-label={__('Zoom out')}
                                                    data-testid="sop-zoom-out"
                                                    onClick={() => {
                                                        const steps = [75, 90, 100, 115, 125];
                                                        const idx = steps.indexOf(zoom);
                                                        setZoom(idx > 0 ? steps[idx - 1] : Math.max(75, zoom - 15));
                                                    }}
                                                    className="grid hit size-6 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-surface-1)] hover:text-[var(--ds-text-primary)] disabled:opacity-30"
                                                >
                                                    <Minus className="size-3" />
                                                </button>
                                                <button
                                                    type="button"
                                                    aria-label={__('Reset')}
                                                    data-testid="sop-zoom-reset"
                                                    onClick={() => setZoom(100)}
                                                    className={cn(
                                                        'hit h-6 min-w-[44px] rounded-md px-1.5 text-center text-[12px] font-semibold tabular-nums transition-colors hover:bg-[var(--ds-surface-1)]',
                                                        zoom === 100 ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-brand)]',
                                                    )}
                                                >
                                                    {zoom}%
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={zoom >= 125}
                                                    aria-label={__('Zoom in')}
                                                    data-testid="sop-zoom-in"
                                                    onClick={() => {
                                                        const steps = [75, 90, 100, 115, 125];
                                                        const idx = steps.indexOf(zoom);
                                                        setZoom(idx >= 0 && idx < steps.length - 1 ? steps[idx + 1] : Math.min(125, zoom + 15));
                                                    }}
                                                    className="grid hit size-6 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-surface-1)] hover:text-[var(--ds-text-primary)] disabled:opacity-30"
                                                >
                                                    <Plus className="size-3" />
                                                </button>
                                            </div>
                                        </div>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}

                            {otherCollaborators.length > 0 && (
                                <div className="hidden items-center -space-x-1.5 xl:flex" data-testid="sop-presence-avatars">
                                    {otherCollaborators.slice(0, 4).map((p) => {
                                        const initials = p.name.split(/\s+/).map((w) => w[0]).join('').slice(0, 2).toUpperCase();
                                        return (
                                            <Tooltip
                                                key={p.user_id}
                                                label={`${p.name} · ${p.mode === 'edit' ? __('Editing') : __('Reading')}`}
                                                side="bottom"
                                            >
                                                <span
                                                    className={cn(
                                                        'grid size-6 place-items-center rounded-full border-2 border-[var(--ds-surface-1)] text-[12px] font-semibold',
                                                        p.mode === 'edit'
                                                            ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]'
                                                            : 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)]',
                                                    )}
                                                >
                                                    {initials}
                                                </span>
                                            </Tooltip>
                                        );
                                    })}
                                </div>
                            )}

                            {canManageSop && !slidesLayout && (
                                <Tooltip label={__('Share')} side="bottom">
                                    <button
                                        type="button"
                                        onClick={() => setShareOpen(true)}
                                        aria-label={__('Share')}
                                        data-testid="sop-share-btn"
                                        className="inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] sm:px-2.5"
                                    >
                                        <Lock className="size-3.5" />
                                        <span className={cn(hasRightPanel ? 'hidden 2xl:inline' : 'hidden sm:inline')}>{__('Share')}</span>
                                        {(sop.access_rules?.length || 0) > 0 && (
                                            <span className="rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] font-semibold tabular-nums text-[var(--ds-text-primary)]">{sop.access_rules.length}</span>
                                        )}
                                    </button>
                                </Tooltip>
                            )}

                            {canManageSop && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={publishedVersion === 0 || sop.has_unpublished_changes ? 'default' : 'ghost'}
                                    onClick={() => setPublishOpen(true)}
                                    data-testid="sop-publish-btn"
                                    className={cn(
                                        'h-8 shrink-0 whitespace-nowrap rounded-lg px-2.5 text-xs font-medium',
                                        publishedVersion > 0 && !sop.has_unpublished_changes && 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <Check className="size-3.5" />
                                    <span>{publishedVersion > 0 ? __('Publish v:n', { n: publishedVersion + 1 }) : __('Publish v1')}</span>
                                </Button>
                            )}

                            {canUseDocAi && (
                                <Tooltip label={showAiPanel ? __('Hide chat') : __('Show chat')} side="bottom">
                                    <button
                                        type="button"
                                        onClick={toggleAiPane}
                                        aria-label={showAiPanel ? __('Hide chat') : __('Show chat')}
                                        aria-pressed={showAiPanel}
                                        data-testid="sop-toggle-ai"
                                        className={cn(
                                            'inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium transition-colors sm:px-2.5',
                                            showAiPanel
                                                ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                                : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <PanelRight className="size-3.5" />
                                        <span className={cn(hasRightPanel ? 'hidden 2xl:inline' : 'hidden sm:inline')}>{showAiPanel ? __('Hide chat') : __('Show chat')}</span>
                                    </button>
                                </Tooltip>
                            )}

                            <input
                                ref={imageInputRef}
                                type="file"
                                accept="image/png,image/jpeg,image/webp,image/gif"
                                onChange={handleInsertImage}
                                className="hidden"
                            />
                            <input
                                ref={fileImportRef}
                                type="file"
                                accept=".pdf,.docx,.md,.markdown,.txt,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,text/plain,text/markdown,image/png,image/jpeg,image/webp"
                                onChange={handleImportFile}
                                className="hidden"
                            />
                        </div>
                    </header>
                </div>

                {/* Collaborative conflict banner (when 2 editors save simultaneously) */}
                {conflictInfo && (
                    <div className="mx-auto mt-3 flex w-full max-w-[760px] px-4 sm:px-8">
                        <div className="flex w-full flex-wrap items-center gap-3 rounded-xl border border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/[0.06] px-3.5 py-2.5 text-xs text-[var(--ds-text-primary)]">
                            <span className="flex-1">{__(':name just updated this SOP. Choose how to sync:', { name: conflictInfo.updatedBy })}</span>
                            <Button
                                size="xs"
                                variant="outline"
                                onClick={() => {
                                    queue.clear();
                                    syncSopState(conflictInfo.serverSop, { bumpEditor: true });
                                    setConflictInfo(null);
                                }}
                            >
                                {__('Load latest')}
                            </Button>
                            <Button
                                size="xs"
                                onClick={() => persistDraft({ draft_markdown: draftMdRef.current }, { force: true })}
                            >
                                {__('Keep mine')}
                            </Button>
                        </div>
                    </div>
                )}

                {/* Historical version read-only notice */}
                {isReadingHistorical && (
                    <div className="mx-auto mt-4 flex w-full max-w-[760px] flex-wrap items-center gap-3 px-4 sm:px-8">
                        <div className="flex w-full flex-wrap items-center gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-3.5 py-2.5 text-sm text-[var(--ds-text-secondary)]">
                            <History className="size-4 shrink-0 text-[var(--ds-text-muted)]" />
                            <span className="flex-1">{__('You are reading version :n, an earlier one: it cannot be changed.', { n: activePreviewVer.version_number })}</span>
                            {canManageSop && (
                                <Button size="sm" variant="outline" onClick={() => handleRestore(activePreviewVer.version_number, false)}>
                                    {__('Load into draft')}
                                </Button>
                            )}
                        </div>
                    </div>
                )}

                {/* Document Body: Reading mode & Editing mode share the exact same centered 760px Notion page */}
                {(() => {
                    const assignedRoleNames = String(meta.roles || '')
                        .split(',')
                        .map((s) => s.trim().replace(/^@+/, ''))
                        .filter(Boolean);

                    const docHeaderNode = (
                        <div className="grid gap-2 pb-2" data-page-header>
                            <textarea
                                rows={1}
                                value={untitled(title) && draftMd.trim() === '' ? '' : title}
                                readOnly={!canEdit}
                                placeholder={__('Title')}
                                ref={(el) => {
                                    if (!el) return;
                                    el.style.height = 'auto';
                                    el.style.height = `${el.scrollHeight}px`;
                                }}
                                onChange={(e) => {
                                    if (!canEdit) return;
                                    e.target.style.height = 'auto';
                                    e.target.style.height = `${e.target.scrollHeight}px`;
                                    const typed = e.target.value.replace(/\r?\n/g, ' ');
                                    setTitle(typed);
                                    if (typed.trim()) queue.push({ title: typed.trim() });
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        e.currentTarget.blur();
                                        document.querySelector('[data-testid="canvas-editor"]')?.focus();
                                    }
                                }}
                                onBlur={() => canEdit && persistDraft({ title: title.trim() || 'Nouvelle procédure' })}
                                aria-label={__('Process title')}
                                data-testid="sop-title-input"
                                style={{ fontFamily: 'var(--font-editorial)' }}
                                className="w-full resize-none overflow-hidden border-0 bg-transparent p-0 text-[36px] font-normal leading-[1.15] tracking-tight text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)]/72 focus:outline-none sm:text-[42px]"
                            />

                            {/* Only show quiet @Role pills if roles are already assigned (keep blank canvas 100% serene) */}
                            {assignedRoleNames.length > 0 && (
                                <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                                    {assignedRoleNames.map((name) => {
                                        const match = (directory.roles || []).find((r) => r.name.toLowerCase() === name.toLowerCase());
                                        const st = roleColorStyle(match?.color);
                                        return (
                                            <span
                                                key={name}
                                                className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[12px] font-medium"
                                                style={{ backgroundColor: st.bg, color: st.text }}
                                            >
                                                @{name}
                                                {canEdit && docMode === 'edit' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const next = assignedRoleNames.filter((n) => n !== name).map((n) => `@${n}`).join(', ');
                                                            handleInlineRolesChange(next);
                                                        }}
                                                        className="ml-0.5 rounded-full opacity-70 hover:opacity-100"
                                                        aria-label={__('Remove')}
                                                    >
                                                        <X className="size-3" />
                                                    </button>
                                                )}
                                            </span>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    );

                    const templateIconFor = (tpl) => {
                        if (tpl.is_custom) return LayoutTemplate;
                        if (tpl.id === 'operational') return Target;
                        if (tpl.id === 'it_tool') return Monitor;
                        if (tpl.id === 'onboarding') return UserPlus;
                        if (tpl.id === 'sales_support') return MessageSquare;
                        return ClipboardList;
                    };

                    const availableTemplates = templates.length > 0
                        ? templates
                        : FALLBACK_TEMPLATES.filter((t) => t.id !== 'blank');

                    const sopSlashItems = [
                        ...(canUseDocAi ? [{
                            key: 'sop-ai',
                            group: __('Quick actions'),
                            icon: Sparkles,
                            accent: true,
                            label: __('Write with AI'),
                            description: __('Describe what you need: the AI writes a first draft live.'),
                            keywords: 'ia ai rediger generer interview assistant chat',
                            testId: 'sop-slash-ai',
                            run: (editor, range) => {
                                editor.chain().focus().deleteRange(range).run();
                                setCommentsOpen(false);
                                setAiOpen(true);
                            },
                        }] : []),
                        ...(isCreator ? [{
                            key: 'sop-import',
                            group: __('Quick actions'),
                            icon: FileUp,
                            label: __('Import a file'),
                            description: __('PDF, Word, Markdown, plain text or screenshot to pre-fill this SOP.'),
                            keywords: 'importer fichier upload pdf word docx document md markdown texte image capture',
                            testId: 'sop-slash-import',
                            run: (editor, range) => {
                                editor.chain().focus().deleteRange(range).run();
                                fileImportRef.current?.click();
                            },
                        }] : []),
                        ...(isCreator ? availableTemplates.map((tpl) => ({
                            key: `sop-tpl-${tpl.id}`,
                            group: __('Start from a template'),
                            icon: templateIconFor(tpl),
                            label: tpl.name,
                            description: tpl.subtitle || '',
                            badge: tpl.is_custom ? __('Team') : null,
                            keywords: `modele template sop ${tpl.name || ''} ${tpl.subtitle || ''} ${tpl.id || ''}`,
                            testId: `sop-slash-tpl-${tpl.id}`,
                            onDelete: tpl.is_custom ? (e) => handleDeleteTemplate(e, tpl) : null,
                            run: (editor, range) => {
                                const parsed = editor.storage?.parseMarkdown?.(tpl.markdown || '');
                                if (parsed) {
                                    editor.chain().focus().deleteRange(range).insertContent(parsed).run();
                                } else {
                                    editor.chain().focus().deleteRange(range).run();
                                    const remaining = editor.getText().trim();
                                    if (!remaining) {
                                        applyTemplate(tpl);
                                    } else {
                                        const appended = withDeckOf(`${stripSlideDeckBlock(draftMdRef.current)}\n\n${stripSlideDeckBlock(tpl.markdown).trimStart()}`, draftMdRef.current);
                                        applyTemplate({ ...tpl, markdown: appended });
                                    }
                                }
                            },
                        })) : []),
                    ];

                    const currentUserName = user
                        ? `${user.first_name || ''} ${user.last_name || ''}`.trim() || user.email || 'Vous'
                        : 'Vous';
                    const currentUserInitials = currentUserName.split(/\s+/).map((w) => w[0]).join('').slice(0, 2).toUpperCase();

                    /* Docked left outline rail (Google Docs / Claude Docs style — never overlaps document text) */
                    const outlineRailNode = outlineOpen ? (
                        <nav
                            aria-label={__('Document outline')}
                            data-testid="sop-outline-panel"
                            className="chat-scroll hidden w-60 shrink-0 overflow-x-hidden overflow-y-auto border-r border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-3.5 sm:flex sm:flex-col"
                        >
                            <div className="mb-2 flex items-center justify-between px-2">
                                <span className="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-secondary)]">
                                    <AlignLeft className="size-3.5 text-[var(--ds-text-muted)]" />
                                    <span>{__('Outline')}</span>
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setOutlineOpen(false)}
                                    aria-label={__('Close')}
                                    className="grid hit size-6 place-items-center rounded-md text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                            {headings.length === 0 ? (
                                <p className="px-2 py-3 text-xs leading-relaxed text-[var(--ds-text-muted)]">
                                    {__('Add headings to generate an outline.')}
                                </p>
                            ) : (
                                <ul className="grid min-w-0 grid-cols-1 gap-0.5">
                                    {headings.map((h, idx) => (
                                        <li key={`${idx}-${h.text}`} className="min-w-0">
                                            <button
                                                type="button"
                                                aria-label={h.text}
                                                onClick={() => scrollToHeading(h.text, idx)}
                                                className={cn(
                                                    'block w-full min-w-0 truncate rounded-md px-2 py-1.5 text-left text-[13px] text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                    h.level === 1 && 'font-medium text-[var(--ds-text-primary)]',
                                                    h.level === 2 && 'pl-3',
                                                    h.level >= 3 && 'pl-5 text-xs text-[var(--ds-text-muted)]',
                                                )}
                                            >
                                                {h.text}
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </nav>
                    ) : null;

                    /* Floating anchored comment card via ClickOutsidePopover (fixed portal, 4-way auto-flip, 12px viewport margin) */
                    const closeFloatingComment = () => {
                        setFloatingComment(null);
                        setPendingQuote('');
                        setCommentBody('');
                    };
                    const floatingCommentNode = floatingComment ? (
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute right-4 size-px"
                            style={{ top: `${floatingComment.top}px` }}
                        >
                            <ClickOutsidePopover
                                open={Boolean(floatingComment)}
                                onClose={closeFloatingComment}
                                side="bottom"
                                align="end"
                                offset={0}
                                popover={(
                                    <form
                                        onSubmit={(e) => handleCreateComment(e, null)}
                                        data-testid="sop-floating-comment-card"
                                        className="w-[300px] max-w-[calc(100vw-24px)] rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-3 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]"
                                    >
                                        <div className="mb-2 flex items-center justify-between gap-2">
                                            <div className="flex min-w-0 items-center gap-2">
                                                <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--ds-text-primary)] text-[12px] font-semibold text-[var(--ds-surface-1)]">
                                                    {currentUserInitials}
                                                </span>
                                                <span className="truncate text-xs font-medium text-[var(--ds-text-primary)]">{currentUserName}</span>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={closeFloatingComment}
                                                aria-label={__('Close')}
                                                className="grid hit size-6 place-items-center rounded-md text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </div>
                                        {floatingComment.quote && (
                                            <div className="mb-2 line-clamp-2 border-l-2 border-[var(--ds-brand)]/70 pl-2 text-xs italic text-[var(--ds-text-muted)]" data-testid="sop-comment-quote">
                                                « {floatingComment.quote} »
                                            </div>
                                        )}
                                        <textarea
                                            value={commentBody}
                                            onChange={(e) => setCommentBody(e.target.value)}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Escape') {
                                                    closeFloatingComment();
                                                } else if (e.key === 'Enter' && !e.shiftKey) {
                                                    e.preventDefault();
                                                    handleCreateComment(e, null);
                                                }
                                            }}
                                            rows={2}
                                            autoFocus
                                            data-testid="sop-comment-input"
                                            placeholder={__('Add a comment…')}
                                            className="w-full resize-none rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-2)] px-2.5 py-1.5 text-sm text-[var(--ds-text-primary)] outline-none transition-colors placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)]"
                                        />
                                        <div className="mt-2 flex items-center justify-end gap-1.5">
                                            <Button
                                                type="button"
                                                size="xs"
                                                variant="ghost"
                                                onClick={closeFloatingComment}
                                            >
                                                {__('Cancel')}
                                            </Button>
                                            <Button
                                                type="submit"
                                                size="xs"
                                                disabled={submittingComment || !commentBody.trim()}
                                                data-testid="sop-comment-submit"
                                                className="px-3"
                                            >
                                                {submittingComment && <Loader2 className="size-3 animate-spin" />}
                                                {__('Comment')}
                                            </Button>
                                        </div>
                                    </form>
                                )}
                            >
                                <span className="block size-px" />
                            </ClickOutsidePopover>
                        </div>
                    ) : null;

                    /* Mode & Format menu items reused inside Claude Slides' unified "View" dropdown (no separate bar) */
                    const slidesViewMenuItems = (
                        <>
                            {canEdit && (
                                <DropdownMenuItem
                                    disabled={isReadingHistorical}
                                    data-testid="sop-mode-edit"
                                    onSelect={() => {
                                        editOpenedAtRef.current = Date.now();
                                        setDocMode('edit');
                                    }}
                                    className="whitespace-nowrap"
                                >
                                    <Pencil className="size-4" />
                                    <span>{__('Editing')}</span>
                                    {docMode === 'edit' && <Check className="ml-auto size-3.5 text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                            )}
                            <DropdownMenuItem
                                data-testid="sop-mode-read"
                                onSelect={() => setDocMode('read')}
                                className="whitespace-nowrap"
                            >
                                <BookOpen className="size-4" />
                                <span>{__('Reading')}</span>
                                {docMode === 'read' && <Check className="ml-auto size-3.5 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            {isCreator && canEdit && (
                                <>
                                    <DropdownMenuSeparator />
                                    {[['document', FileText, __('Document')], ['slides', Presentation, __('Presentation')]].map(([key, Icon, label]) => (
                                        <DropdownMenuItem
                                            key={key}
                                            data-testid={`sop-layout-${key}`}
                                            disabled={isReadingHistorical}
                                            onSelect={() => setLayout(key)}
                                            className="whitespace-nowrap"
                                        >
                                            <Icon className="size-4" />
                                            <span>{label}</span>
                                            {(meta?.layout || 'document') === key && <Check className="ml-auto size-3.5 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                    ))}
                                </>
                            )}
                        </>
                    );

                    const zoomStyle = zoom !== 100 ? { zoom: `${zoom}%` } : undefined;

                    const dockExtraItems = (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setPropsOpen(true)}>
                                <SlidersHorizontal /><span>{__('Metadata & @Roles')}</span>
                            </DropdownMenuItem>
                            {isCreator && (
                                <>
                                    <DropdownMenuItem
                                        className="whitespace-nowrap"
                                        disabled={!draftMd.trim()}
                                        onSelect={() => setTemplateDialogOpen(true)}
                                    >
                                        <BookmarkPlus /><span>{__('Save as team template')}</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setHistoryOpen(true)}>
                                        <GitCompare /><span>{__('SOP Version History')}</span>
                                    </DropdownMenuItem>
                                </>
                            )}
                            {canManageSop && (
                                <>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        className="whitespace-nowrap text-[var(--ds-danger)] focus:text-[var(--ds-danger)]"
                                        onSelect={() => setDeleteOpen(true)}
                                    >
                                        <Trash2 /><span>{__('Delete SOP')}</span>
                                    </DropdownMenuItem>
                                </>
                            )}
                        </>
                    );

                    return docMode === 'edit' && canEdit && !isReadingHistorical ? (
                        <div className="flex min-h-0 flex-1 overflow-hidden">
                            {!slidesLayout && !docVisualStudioOpen && outlineRailNode}
                            <div className="relative flex min-h-0 min-w-0 flex-1 flex-col">
                                {floatingCommentNode}
                                <Suspense fallback={<Loading />}>
                                    {slidesLayout ? (
                                        <SlidesEditor
                                            key={`${sopId}-${editorRevision}`}
                                            content={draftDocMd}
                                            onChange={handleEditorChange}
                                            workspaceId={isCreator ? workspace.id : null}
                                            docKey={`sop:${sopId}`}
                                            visualBoards={meta?.visual_boards || null}
                                            onSaveVisualBoards={saveVisualBoards}
                                            assist={canUseDocAi ? sopAssist : null}
                                            onComment={handleOpenCommentWithQuote}
                                            comments={openComments}
                                            onOpenComment={openCommentFromPage}
                                            onSave={() => {
                                                persistDraft({
                                                    title: title.trim() || 'Nouvelle présentation',
                                                    draft_markdown: draftMdRef.current,
                                                });
                                            }}
                                            onUploadImage={isCreator ? uploadSlideImage : null}
                                            onToggleAi={canUseDocAi ? toggleAiPane : null}
                                            aiOpen={showAiPanel}
                                            onPresent={(fromIdx = 0, opts = {}) => {
                                                setPresentStart(fromIdx);
                                                setPresentFullscreen(opts.fullscreen !== false);
                                                setPresenting(true);
                                            }}
                                            onExportPdf={(deck) => exportSlidesPdf(deck)}
                                            title={title}
                                            onOpenComments={toggleCommentsPane}
                                            commentsOpen={showCommentsPanel}
                                            commentsCount={openCommentsCount}
                                            onShare={canManageSop ? () => setShareOpen(true) : null}
                                            shareCount={sop.access_rules?.length || 0}
                                            viewMenuExtra={slidesViewMenuItems}
                                            keepRef={slidesKeepRef}
                                        />
                                    ) : (
                                    <DocumentEditor
                                        key={`${sopId}-${editorRevision}`}
                                        workspaceId={isCreator ? workspace.id : null}
                                        docKey={`sop:${sopId}`}
                                        visualBoards={meta?.visual_boards || null}
                                        onSaveVisualBoards={saveVisualBoards}
                                        onUploadImage={isCreator ? uploadSlideImage : null}
                                        onVisualStudioOpenChange={setDocVisualStudioOpen}
                                        content={draftDocMd}
                                        onChange={handleEditorChange}
                                        onSave={() => {
                                            persistDraft({
                                                title: title.trim() || 'Nouvelle procédure',
                                                draft_markdown: draftMdRef.current,
                                            });
                                        }}
                                        assist={canUseDocAi ? sopAssist : null}
                                        onComment={handleOpenCommentWithQuote}
                                        comments={openComments}
                                        onOpenComment={openCommentFromPage}
                                        hideTopBar
                                        dock={{
                                            onInsertImage: isCreator ? () => imageInputRef.current?.click() : null,
                                            onOpenComments: toggleCommentsPane,
                                            commentsOpen: showCommentsPanel,
                                            commentsCount: openCommentsCount,
                                            onToggleAi: canUseDocAi ? toggleAiPane : null,
                                            aiOpen: showAiPanel,
                                            moreItems: dockExtraItems,
                                        }}
                                        scenario={false}
                                        mention={mentionConfig}
                                        slashItems={sopSlashItems}
                                        pageClassName="mx-auto w-full max-w-[920px]"
                                        pageStyle={zoomStyle}
                                        pageHeader={<div className="pl-16 pr-5 pt-4 sm:pl-[68px] sm:pr-8 sm:pt-6">{docHeaderNode}</div>}
                                        placeholder={canUseDocAi ? __('Start typing, or press / for templates, AI or blocks…') : __('Start typing, or press / for blocks…')}
                                    />
                                    )}
                                </Suspense>
                            </div>
                        </div>
                    ) : (
                        <div className="flex min-h-0 flex-1 overflow-hidden">
                            {!slidesLayout && outlineRailNode}
                            <div className="relative flex min-h-0 min-w-0 flex-1 flex-col">
                                {floatingCommentNode}
                                {slidesLayout && (
                                    <div className="flex h-11 shrink-0 items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/85 px-3 backdrop-blur-sm">
                                        <DropdownMenu modal={false}>
                                            <DropdownMenuTrigger
                                                data-testid="slides-read-view-menu"
                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                                            >
                                                <span>{__('Display')}</span>
                                                <ChevronDown className="size-3.5 text-[var(--ds-text-muted)]" />
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="start" className="w-56">
                                                {slidesViewMenuItems}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                        <div className="flex items-center gap-1">
                                            <button
                                                type="button"
                                                onClick={() => { setPresentStart(0); setPresentFullscreen(true); setPresenting(true); }}
                                                data-testid="sop-present"
                                                className="inline-flex hit h-8 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                            >
                                                <Play className="size-3.5" />
                                                <span>{__('Present')}</span>
                                            </button>
                                            <span className="mx-1 h-4 w-px bg-[var(--ds-border-divider)]" />
                                            <Tooltip label={__('Comments')} side="bottom">
                                                <button
                                                    type="button"
                                                    aria-label={__('Comments')}
                                                    onClick={toggleCommentsPane}
                                                    className={cn(
                                                        'inline-flex hit h-8 min-w-8 items-center justify-center gap-1 rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                        showCommentsPanel && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]',
                                                    )}
                                                >
                                                    <MessageSquare className="size-4" />
                                                    {openCommentsCount > 0 && <span className="text-[12px] font-semibold tabular-nums">{openCommentsCount}</span>}
                                                </button>
                                            </Tooltip>
                                            {canManageSop && (
                                                <button
                                                    type="button"
                                                    onClick={() => setShareOpen(true)}
                                                    className="inline-flex hit h-8 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                                >
                                                    <Lock className="size-3.5" />
                                                    <span>{__('Share')}</span>
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                )}
                                <div
                                    className="chat-scroll relative min-h-0 flex-1 overflow-y-auto overflow-x-hidden"
                                    data-testid="sop-tiptap-surface"
                                >
                                    <div className={cn('mx-auto w-full pb-24', slidesLayout ? 'max-w-[1040px] px-4 pt-2 sm:px-8' : 'max-w-[920px] pl-16 pr-5 pt-4 sm:pl-[68px] sm:pr-8 sm:pt-6')} style={slidesLayout ? undefined : zoomStyle}>
                                        {!slidesLayout && docHeaderNode}
                                        {slidesLayout ? (
                                            <Suspense fallback={<Loading />}>
                                                <div className="-mx-4 sm:-mx-8">
                                                    <SlidesView
                                                        content={displayedDocMd}
                                                        onPresentSlide={(idx) => {
                                                            setPresentStart(idx);
                                                            setPresentFullscreen(true);
                                                            setPresenting(true);
                                                        }}
                                                    />
                                                </div>
                                            </Suspense>
                                        ) : (
                                            <div className="prose-thread canvas-doc pt-4">
                                                <ChatMarkdown
                                                    text={displayedDocMd}
                                                    scope={`sop-doc-${sopId}-${shownVersion}-${editorRevision}`}
                                                />
                                            </div>
                                        )}
                                    </div>

                                    {/* Compact bottom floating pill in Reading mode (Comments + Ask AI) */}
                                    <div className="pointer-events-none sticky bottom-4 z-20 flex justify-center px-4 pb-1">
                                        <div
                                            className="pointer-events-auto inline-flex items-center gap-0.5 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1 shadow-[var(--ds-shadow-popover)]"
                                            data-testid="sop-read-dock"
                                        >
                                            <Tooltip label={__('Comments')} side="top">
                                                <button
                                                    type="button"
                                                    onClick={toggleCommentsPane}
                                                    className={cn(
                                                        'inline-flex hit h-8 min-w-8 items-center justify-center gap-1 rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                        showCommentsPanel && 'bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]',
                                                    )}
                                                >
                                                    <MessageSquare className="size-4" />
                                                    {openCommentsCount > 0 && <span className="tabular-nums">{openCommentsCount}</span>}
                                                </button>
                                            </Tooltip>
                                            {canUseDocAi && (
                                                <button
                                                    type="button"
                                                    onClick={toggleAiPane}
                                                    className={cn(
                                                        'ml-0.5 inline-flex hit h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-xs font-medium transition-colors',
                                                        showAiPanel
                                                            ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)] hover:bg-[var(--ds-brand-emphasized)]'
                                                            : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-selected)]',
                                                    )}
                                                >
                                                    <span>{__('Ask the AI')}</span>
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    );
                })()}
            </section>

            {/* RIGHT PANE (optional): AI Live Interviewer — docked on the right like the document editor */}
            {showAiPanel && (
                <aside
                    className="relative flex min-h-0 w-full shrink-0 flex-col border-l border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] md:w-[min(42vw,460px)] md:min-w-[320px] md:max-w-[calc(100%-460px)]"
                    style={drawerWidth ? { width: `${drawerWidth}px` } : undefined}
                    data-testid="sop-interview-pane"
                >
                    <div
                        role="separator"
                        aria-orientation="vertical"
                        onPointerDown={startResize}
                        className="group absolute inset-y-0 -left-1 z-10 hidden w-2 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none md:flex"
                    >
                        <span className="h-full w-0.5 rounded-full bg-transparent transition-colors duration-150 group-hover:bg-[var(--ds-border)] group-active:bg-[var(--ds-brand)]/60 group-focus-visible:bg-[var(--ds-brand)]/60" />
                    </div>

                    <ChatHeader
                        compact
                        bordered
                        left={(
                            <div className="flex min-w-0 items-center gap-1.5">
                                <Sparkles className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                <span className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">{__('AI SOP Interviewer')}</span>
                            </div>
                        )}
                        right={(
                            <div className="flex items-center gap-1">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className={cn(
                                        'px-2.5 text-xs font-medium sm:px-3',
                                        isVoiceActiveHere && 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/[0.08] text-[var(--ds-brand)] hover:bg-[var(--ds-brand)]/15',
                                    )}
                                    onClick={toggleVoiceInterview}
                                    disabled={sendingChat}
                                    data-testid="sop-header-voice"
                                >
                                    <AudioLines className="size-3.5" />
                                    <span className="hidden sm:inline">{isVoiceActiveHere ? __('Stop voice') : __('Live Voice')}</span>
                                </Button>
                                <IconButton
                                    size="sm"
                                    label={__('Close')}
                                    onClick={() => {
                                        if (isVoiceActiveHere) voice.stop();
                                        setAiOpen(false);
                                    }}
                                    data-testid="sop-close-ai"
                                >
                                    <X />
                                </IconButton>
                            </div>
                        )}
                    />

                    <ChatThreadViewport
                        compact
                        viewportRef={viewportRef}
                        scrollKey={scrollKey}
                        composer={composerNode}
                        footerHint={__('Speak or type — the SOP updates live')}
                        testId="sop-interview-thread"
                    >
                        <div className="grid gap-4 py-1">
                            {messages.map((m, idx) => (
                                m.role === 'user' ? (
                                    <ChatUserBubble
                                        key={m.id || idx}
                                        compact
                                        text={m.content}
                                        actions={<ChatUserActions text={m.content} />}
                                    />
                                ) : (
                                    <div key={m.id || idx} className="grid gap-2">
                                        <ChatAssistantTurn
                                            compact
                                            text={m.content}
                                            scope={m.id || `sop-m-${idx}`}
                                            actions={(
                                                <ChatMessageActions
                                                    text={m.content}
                                                    last={idx === messages.length - 1}
                                                />
                                            )}
                                        />
                                        {Array.isArray(m.ops) && m.ops.length > 0 && (
                                            <ChatNoteCard tone="success" testId="sop-ops-note">
                                                {m.ops.map((op) => op.summary).filter(Boolean).join(' · ')}
                                            </ChatNoteCard>
                                        )}
                                    </div>
                                )
                            ))}

                            {sendingChat && (
                                <div className="grid gap-2" data-testid="sop-streaming-turn">
                                    {streamingFocus && (
                                        <div
                                            className="inline-flex w-fit items-center gap-2 rounded-full border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/80 px-3 py-1 text-xs font-medium text-[var(--ds-text-secondary)]"
                                            data-testid="sop-streaming-focus"
                                        >
                                            <Loader2 className="size-3.5 animate-spin text-[var(--ds-brand)]" />
                                            <span>{streamingFocus}</span>
                                        </div>
                                    )}
                                    {streamingText ? (
                                        <ChatAssistantTurn
                                            compact
                                            text={streamingText}
                                            scope="sop-stream-live"
                                        />
                                    ) : (
                                        <ChatStreamingDots label={streamingFocus || __('Updating your SOP document…')} />
                                    )}
                                </div>
                            )}

                            {pendingConfirmations.length > 0 && (
                                <div className="grid gap-2" data-testid="sop-confirmations">
                                    {pendingConfirmations.map((pc) => (
                                        <div
                                            key={pc.id}
                                            data-testid="sop-confirm-card"
                                            className="grid gap-2.5 rounded-xl border border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/[0.04] p-3.5"
                                        >
                                            <div className="flex items-start gap-2">
                                                <Sparkles className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" />
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-xs font-semibold text-[var(--ds-text-primary)]">{pc.summary || pc.name}</p>
                                                    <p className="mt-0.5 text-[12px] text-[var(--ds-text-muted)]">
                                                        {__('Confirmation required before launching this action.')}
                                                    </p>
                                                </div>
                                            </div>
                                            <div className="flex items-center justify-end gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    variant="outline"
                                                    disabled={confirmingId === pc.id}
                                                    onClick={() => handleConfirmCrossAction(pc, false)}
                                                    data-testid="sop-confirm-cancel"
                                                >
                                                    {__('Cancel')}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    disabled={confirmingId === pc.id}
                                                    onClick={() => handleConfirmCrossAction(pc, true)}
                                                    data-testid="sop-confirm-approve"
                                                >
                                                    {confirmingId === pc.id && <Loader2 className="size-3 animate-spin" />}
                                                    <Check className="size-3.5" />
                                                    {__('Confirm')}
                                                </Button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {!sendingChat && messages.length <= 2 && (
                                <ChatFollowUps
                                    compact
                                    items={FOLLOW_UPS}
                                    onPick={(prompt) => sendInterviewMessage(prompt)}
                                    disabled={sendingChat}
                                />
                            )}
                        </div>
                    </ChatThreadViewport>
                </aside>
            )}

            {/* RIGHT MARGIN (optional): Claude-style lightweight Comments stream */}
            {showCommentsPanel && (
                <aside
                    className="relative flex min-h-0 w-full shrink-0 flex-col border-l border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] md:w-[320px]"
                    style={drawerWidth ? { width: `${drawerWidth}px` } : undefined}
                    data-testid="sop-comments-pane"
                >
                    <div
                        role="separator"
                        aria-orientation="vertical"
                        onPointerDown={startResize}
                        className="group absolute inset-y-0 -left-1 z-10 hidden w-2 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none md:flex"
                    >
                        <span className="h-full w-0.5 rounded-full bg-transparent transition-colors duration-150 group-hover:bg-[var(--ds-border)] group-active:bg-[var(--ds-brand)]/60 group-focus-visible:bg-[var(--ds-brand)]/60" />
                    </div>

                    {/* Minimal 48px header: Title · filter dropdown (Ouverts / Résolus) · + · × */}
                    <div className="flex h-12 shrink-0 items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] px-3.5">
                        <div className="flex min-w-0 items-center gap-2">
                            <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Comments')}</span>
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger className="inline-flex h-6 items-center gap-1 rounded-md px-1.5 text-xs text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                    <span>{commentFilter === 'resolved' ? __('Resolved comments') : __('Open comments')}</span>
                                    <span className="tabular-nums text-[var(--ds-text-muted)]">({commentFilter === 'resolved' ? resolvedCommentsCount : openCommentsCount})</span>
                                    <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="w-40">
                                    <DropdownMenuItem onSelect={() => setCommentFilter('open')}>
                                        <span>{__('Open comments')} ({openCommentsCount})</span>
                                        {commentFilter === 'open' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => setCommentFilter('resolved')}>
                                        <span>{__('Resolved comments')} ({resolvedCommentsCount})</span>
                                        {commentFilter === 'resolved' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                        <div className="flex items-center gap-0.5">
                            <Tooltip label={__('New comment')} side="bottom">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setPendingQuote('');
                                        setCommentBody('');
                                        setComposerOpen((v) => !v);
                                    }}
                                    aria-label={__('New comment')}
                                    data-testid="sop-comments-new-btn"
                                    className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <Plus className="size-4" />
                                </button>
                            </Tooltip>
                            <IconButton
                                size="sm"
                                label={__('Close')}
                                onClick={() => setCommentsOpen(false)}
                                data-testid="sop-close-comments"
                            >
                                <X />
                            </IconButton>
                        </div>
                    </div>

                    {/* Clean stream of Claude-style comment cards */}
                    <div className="chat-scroll min-h-0 flex-1 overflow-y-auto p-3" data-testid="sop-comments-list">
                        <div className="grid gap-2.5">
                            {composerOpen && (
                                <form
                                    onSubmit={(e) => handleCreateComment(e, null)}
                                    className="grid gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-3 shadow-2xs"
                                >
                                    <textarea
                                        value={commentBody}
                                        onChange={(e) => setCommentBody(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Escape') {
                                                setComposerOpen(false);
                                            } else if (e.key === 'Enter' && !e.shiftKey) {
                                                e.preventDefault();
                                                handleCreateComment(e, null);
                                            }
                                        }}
                                        rows={2}
                                        autoFocus
                                        data-testid="sop-comment-input"
                                        placeholder={__('Add a comment…')}
                                        className="w-full resize-none rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 py-1.5 text-sm text-[var(--ds-text-primary)] outline-none transition-colors placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)]"
                                    />
                                    <div className="flex justify-end gap-1.5">
                                        <Button type="button" size="xs" variant="ghost" onClick={() => setComposerOpen(false)}>
                                            {__('Cancel')}
                                        </Button>
                                        <Button type="submit" size="xs" disabled={submittingComment || !commentBody.trim()} data-testid="sop-comment-submit" className="px-3">
                                            {__('Comment')}
                                        </Button>
                                    </div>
                                </form>
                            )}

                            {filteredComments.length === 0 && !composerOpen ? (
                                <p className="px-2 py-8 text-center text-xs leading-relaxed text-[var(--ds-text-muted)]">
                                    {commentFilter === 'resolved'
                                        ? __('No resolved comments')
                                        : __('Highlight text in the document and click Comment to start a discussion.')}
                                </p>
                            ) : (
                                filteredComments.map((c) => {
                                    const initials = (c.author_name || 'M').split(/\s+/).map((w) => w[0]).join('').slice(0, 2).toUpperCase();
                                    return (
                                        <div
                                            key={c.id}
                                            data-testid={`sop-comment-${c.id}`}
                                            className={cn(
                                                'group grid gap-2 rounded-xl border border-[var(--ds-border)]/80 bg-[var(--ds-surface-1)] p-3 shadow-2xs transition-colors hover:border-[var(--ds-border)]',
                                                focusedComment === String(c.id) && 'border-[var(--ds-brand)]/70 ring-2 ring-[var(--ds-brand)]/15 hover:border-[var(--ds-brand)]/70',
                                            )}
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex min-w-0 items-center gap-2">
                                                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--ds-fill-nav-active)] text-[12px] font-semibold text-[var(--ds-text-primary)]">
                                                        {initials}
                                                    </span>
                                                    <div className="min-w-0">
                                                        <p className="truncate text-xs font-medium text-[var(--ds-text-primary)]">{c.author_name}</p>
                                                        <p className="text-[12px] text-[var(--ds-text-muted)]">{formatDateTime(c.created_at)}</p>
                                                    </div>
                                                </div>
                                                <div className="flex shrink-0 items-center gap-0.5 opacity-70 transition-opacity group-hover:opacity-100">
                                                    {(c.author_id === user?.id || canEdit || canManageSop) && (
                                                        <Tooltip label={c.resolved ? __('Reopen') : __('Resolve')} side="bottom">
                                                            <button
                                                                type="button"
                                                                onClick={() => handleToggleResolve(c)}
                                                                data-testid={`sop-comment-resolve-${c.id}`}
                                                                className={cn(
                                                                    'grid hit size-6 place-items-center rounded-md transition-colors',
                                                                    c.resolved
                                                                        ? 'bg-[var(--ds-green)]/15 text-[var(--ds-green)] hover:bg-[var(--ds-green)]/25'
                                                                        : 'text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-green)]',
                                                                )}
                                                            >
                                                                <Check className="size-3.5" />
                                                            </button>
                                                        </Tooltip>
                                                    )}
                                                    {(c.author_id === user?.id || canManageSop) && (
                                                        <Tooltip label={__('Delete')} side="bottom">
                                                            <button
                                                                type="button"
                                                                onClick={() => handleDeleteComment(c.id)}
                                                                className="grid hit size-6 place-items-center rounded-md text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-danger)]"
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </button>
                                                        </Tooltip>
                                                    )}
                                                </div>
                                            </div>

                                            {c.quote && (
                                                <button
                                                    type="button"
                                                    onClick={() => showCommentedPassage(c.id)}
                                                    disabled={c.resolved}
                                                    className="line-clamp-2 border-l-2 border-[var(--ds-brand)]/60 pl-2 text-left text-xs italic text-[var(--ds-text-muted)] transition-colors enabled:hover:text-[var(--ds-text-primary)]"
                                                >
                                                    « {c.quote} »
                                                </button>
                                            )}

                                            <p className="whitespace-pre-wrap text-[13px] leading-relaxed text-[var(--ds-text-primary)]">{c.body}</p>

                                            {/* Threaded replies */}
                                            {Array.isArray(c.replies) && c.replies.length > 0 && (
                                                <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-2">
                                                    {c.replies.map((r) => (
                                                        <div key={r.id} className="grid gap-0.5 pl-2">
                                                            <div className="flex items-center justify-between gap-2">
                                                                <span className="text-xs font-medium text-[var(--ds-text-primary)]">{r.author_name}</span>
                                                                <span className="text-[12px] text-[var(--ds-text-muted)]">{formatDateTime(r.created_at)}</span>
                                                            </div>
                                                            <p className="whitespace-pre-wrap text-xs leading-relaxed text-[var(--ds-text-secondary)]">{r.body}</p>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}

                                            {/* Compact inline reply field */}
                                            {replyingTo === c.id ? (
                                                <form onSubmit={(e) => handleCreateComment(e, c.id)} className="grid gap-1.5 border-t border-[var(--ds-border-divider)] pt-2">
                                                    <Input
                                                        value={replyBody}
                                                        onChange={(e) => setReplyBody(e.target.value)}
                                                        placeholder={__('Write a reply…')}
                                                        autoFocus
                                                        className="h-8 text-xs"
                                                    />
                                                    <div className="flex justify-end gap-1">
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            variant="ghost"
                                                            className="px-2"
                                                            onClick={() => {
                                                                setReplyingTo(null);
                                                                setReplyBody('');
                                                            }}
                                                        >
                                                            {__('Cancel')}
                                                        </Button>
                                                        <Button
                                                            type="submit"
                                                            size="xs"
                                                            disabled={submittingComment || !replyBody.trim()}
                                                        >
                                                            {__('Reply')}
                                                        </Button>
                                                    </div>
                                                </form>
                                            ) : (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setReplyingTo(c.id);
                                                        setReplyBody('');
                                                    }}
                                                    className="w-fit text-xs text-[var(--ds-text-muted)] transition-colors hover:text-[var(--ds-text-primary)]"
                                                >
                                                    {__('Reply')}…
                                                </button>
                                            )}
                                        </div>
                                    );
                                })
                            )}
                        </div>
                    </div>
                </aside>
            )}

            <PropertiesDialog
                open={propsOpen}
                onOpenChange={setPropsOpen}
                workspaceId={workspace.id}
                orgRoles={directory.roles}
                onRoleCreated={(r) => setDirectory((prev) => ({ ...prev, roles: [...prev.roles, r] }))}
                meta={meta}
                tagsInput={tagsInput}
                learnerVisible={learnerVisible}
                canEdit={canEdit}
                canManage={canManageSop}
                canCreateRoles={canManage(role)}
                onSave={handleSaveProperties}
            />

            {canManageSop && (
                <ShareAccessDialog
                    open={shareOpen}
                    onOpenChange={setShareOpen}
                    directory={directory}
                    rules={sop.access_rules || []}
                    learnerVisible={learnerVisible}
                    pdfUrl={`${base}/sop/${sopId}/pdf`}
                    slides={slidesLayout}
                    markdown={displayedMarkdown}
                    onSaveAccess={handleSaveAccess}
                    onToggleLearner={async (checked) => {
                        setLearnerVisible(checked);
                        await persistDraft({ learner_visible: checked });
                    }}
                />
            )}

            {canManageSop && (
                <PublishSopDialog
                    open={publishOpen}
                    onOpenChange={setPublishOpen}
                    nextVersion={publishedVersion + 1}
                    busy={publishing}
                    onPublish={handlePublish}
                />
            )}

            <VersionDiffDialog
                open={historyOpen}
                onOpenChange={setHistoryOpen}
                versions={versions}
                currentDraft={draftMd}
                base={base}
                sopId={sopId}
                onRestore={canManageSop ? handleRestore : null}
            />

            {presenting && slidesLayout && (
                <Suspense fallback={null}>
                    <Presenter content={displayedDocMd} start={presentStart} fullscreen={presentFullscreen} onClose={() => setPresenting(false)} />
                </Suspense>
            )}
            <SaveTemplateDialog
                open={templateDialogOpen}
                onOpenChange={setTemplateDialogOpen}
                base={base}
                initialName={title && !untitled(title) ? title : ''}
                initialSubtitle={meta.objective || ''}
                markdown={draftMd}
                initialTags={tagsList.length > 0 ? tagsList : ['sop']}
                onSaved={(createdTpl) => setTemplates((prev) => [createdTpl, ...prev])}
            />

            <DeleteSopDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title={title}
                busy={deleting}
                onConfirm={handleDeleteSop}
            />
        </div>
    );
}

function formatRelativeTime(sqlDate) {
    if (!sqlDate) return '';
    const d = new Date(String(sqlDate).replace(' ', 'T') + 'Z');
    if (Number.isNaN(d.getTime())) return '';
    const diffSec = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
    if (diffSec < 60) return __('just now');
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) return __(':n min ago', { n: diffMin });
    const diffH = Math.floor(diffMin / 60);
    if (diffH < 24) return __(':n h ago', { n: diffH });
    const diffD = Math.floor(diffH / 24);
    if (diffD === 1) return __('yesterday');
    if (diffD < 7) return __(':n d ago', { n: diffD });
    return d.toLocaleDateString(document.documentElement.lang || 'fr-FR', {
        day: 'numeric',
        month: 'short',
    });
}

function formatShortDate(sqlDate) {
    if (!sqlDate) return '';
    const d = new Date(String(sqlDate).replace(' ', 'T') + 'Z');
    if (Number.isNaN(d.getTime())) return '';
    return d.toLocaleDateString(document.documentElement.lang || 'fr-FR', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

export const ARTIFACT_CREATION_TILES = () => [
    {
        id: 'blank',
        label: __('Blank document'),
        icon: FileText,
        tileBg: 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)] hover:bg-[var(--ds-tint-blue-tile)]',
    },
    {
        id: 'operational',
        label: __('Operational SOP'),
        icon: Target,
        tileBg: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)] hover:bg-[var(--ds-tint-orange-tile)]',
    },
    {
        id: 'it_tool',
        label: __('IT procedure'),
        icon: Monitor,
        tileBg: 'bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)] hover:bg-[var(--ds-tint-aqua-tile)]',
    },
    {
        id: 'onboarding',
        label: __('Role onboarding'),
        icon: UserPlus,
        tileBg: 'bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)] hover:bg-[var(--ds-tint-violet-tile)]',
    },
    {
        id: 'sales_support',
        label: __('Sales / Support'),
        icon: MessageSquare,
        tileBg: 'bg-[var(--ds-tint-yellow-bg)] text-[var(--ds-tint-yellow-fg)] hover:bg-[var(--ds-tint-yellow-tile)]',
    },
];

function sopCoverWash(sop) {
    if (sop.sop_meta?.layout === 'slides') {
        return 'bg-[var(--ds-tint-violet-tile)]';
    }
    if (sop.published_version > 0) {
        return 'bg-[var(--ds-tint-blue-tile)]';
    }
    const tpl = sop.sop_meta?.template;
    if (tpl === 'operational') return 'bg-[var(--ds-tint-orange-tile)]';
    if (tpl === 'it_tool') return 'bg-[var(--ds-tint-aqua-tile)]';
    if (tpl === 'onboarding') return 'bg-[var(--ds-tint-violet-tile)]';
    if (tpl === 'sales_support') return 'bg-[var(--ds-tint-yellow-tile)]';
    return 'bg-[var(--ds-surface-0)]';
}

/**
 * Shared Documents & Presentations library for learners (`/app/sops`):
 * - Strict read-and-collaborate portal (zero creation UI; all creation lives in Creator Knowledge Base).
 * - Displays both published/shared SOP Documents AND Presentations (`layout === 'slides'`).
 * - Highlights documents where the learner was explicitly invited to co-edit (`my_access === 'edit'`).
 */
export function LearnerSopsPage() {
    const navigate = useNavigate();
    const { workspace, view } = useSession();
    const [tab, setTab] = useState('all'); // 'all' | 'document' | 'slides'
    const [searchOpen, setSearchOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [accessFilter, setAccessFilter] = useState('all'); // 'all' | 'edit' | 'read'
    const [sortBy, setSortBy] = useState('recent'); // 'recent' | 'title'
    const [viewMode, setViewMode] = useState('grid'); // 'grid' | 'list'
    const [ctxMenu, setCtxMenu] = useState(null);
    const searchInputRef = useRef(null);
    const base = `/api/workspaces/${workspace.id}/knowledge`;

    const { data: list, error: listErr, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/learner/sops`).then((r) => r.data || []),
        `learner-sops-${workspace.id}-${view || 'learner'}`,
    );

    useEffect(() => {
        if (searchOpen) {
            searchInputRef.current?.focus();
        }
    }, [searchOpen]);

    const copyLink = (sopId) => {
        const url = `${window.location.origin}/app/sops/${sopId}`;
        navigator.clipboard?.writeText(url).then(() => toast.success(__('Link copied.'))).catch(() => {});
    };

    const filtered = useMemo(() => {
        if (!Array.isArray(list)) return [];
        const q = query.trim().toLowerCase();
        return list
            .filter((s) => {
                const isSlides = s.sop_meta?.layout === 'slides';
                if (tab === 'document' && isSlides) return false;
                if (tab === 'slides' && !isSlides) return false;
                const canCollab = s.my_access === 'edit' || s.my_access === 'manage';
                if (accessFilter === 'edit' && !canCollab) return false;
                if (accessFilter === 'read' && canCollab) return false;
                if (q) {
                    const hay = `${s.title || ''} ${s.folder_name || ''} ${(s.preview_lines || []).map((l) => l.text).join(' ')}`.toLowerCase();
                    if (!hay.includes(q)) return false;
                }
                return true;
            })
            .sort((a, b) => {
                if (sortBy === 'title') {
                    return String(a.title || '').localeCompare(String(b.title || ''), document.documentElement.lang || 'fr');
                }
                return String(b.updated_at || '').localeCompare(String(a.updated_at || ''));
            });
    }, [list, tab, accessFilter, query, sortBy]);

    if (listErr) return <LoadError error={listErr} retry={reload} />;
    if (!list) return <Loading />;

    const hasActiveFilter = accessFilter !== 'all' || sortBy !== 'recent';

    const renderCardMenu = (s, triggerClassName = '') => {
        const isSlides = s.sop_meta?.layout === 'slides';
        const isCollab = s.my_access === 'edit';
        return (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <IconButton
                        size="xs"
                        label={__('Actions')}
                        data-testid={`sop-card-actions-${s.id}`}
                        className={triggerClassName}
                    >
                        <MoreHorizontal />
                    </IconButton>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-auto min-w-[13.5rem]">
                    <DropdownMenuItem className="whitespace-nowrap" onSelect={() => navigate(`/app/sops/${s.id}`, { state: { from: '/app/sops' } })}>
                        {isCollab ? <Pencil /> : <BookOpen />}
                        <span>{isCollab ? __('Open to edit') : __('Open')}</span>
                    </DropdownMenuItem>
                    <DropdownMenuItem className="whitespace-nowrap" onSelect={() => copyLink(s.id)}>
                        <Link2 /><span>{__('Copy link')}</span>
                    </DropdownMenuItem>
                    {isSlides ? (
                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => downloadSlidesPdf(`${base}/sop/${s.id}/pdf`)}>
                            <Download /><span>{__('Export as PDF (16:9)')}</span>
                        </DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem asChild className="whitespace-nowrap">
                            <a href={`${base}/sop/${s.id}/pdf`}>
                                <Download /><span>{__('Export SOP as PDF')}</span>
                            </a>
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        );
    };

    const renderContextMenuPanel = (s, close) => {
        if (!s) return null;
        const isSlides = s.sop_meta?.layout === 'slides';
        const isCollab = s.my_access === 'edit';
        return (
            <MenuPanel minWidth={208}>
                <MenuRowItem
                    icon={isCollab ? Pencil : BookOpen}
                    label={isCollab ? __('Open to edit') : __('Open')}
                    onClick={() => {
                        close();
                        navigate(`/app/sops/${s.id}`, { state: { from: '/app/sops' } });
                    }}
                />
                <MenuRowItem
                    icon={Link2}
                    label={__('Copy link')}
                    onClick={() => {
                        close();
                        copyLink(s.id);
                    }}
                />
                <MenuRowItem
                    icon={Download}
                    label={isSlides ? __('Export as PDF (16:9)') : __('Export SOP as PDF')}
                    onClick={() => {
                        close();
                        if (isSlides) downloadSlidesPdf(`${base}/sop/${s.id}/pdf`);
                        else window.location.assign(`${base}/sop/${s.id}/pdf`);
                    }}
                />
            </MenuPanel>
        );
    };

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10" data-testid="learner-sops-list">
            {/* Header */}
            <h1
                style={{ fontFamily: 'var(--font-editorial)' }}
                className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
            >
                {__('Documents & SOP')}
            </h1>

            {/* Sticky sub-toolbar with ds-header-feather progressive fade */}
            <div className="sticky top-0 z-20 -mx-1 -mt-3">
                <div
                    aria-hidden="true"
                    className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                    style={{ height: 'var(--ds-header-feather-h)' }}
                />
                <div className="relative flex h-12 flex-wrap items-center justify-between gap-2 px-1">
                    {/* Left: compact tab pills (`Tous` · `Documents` · `Présentations`) */}
                    <div role="tablist" aria-label={__('Filter documents')} className="flex items-center gap-1">
                        {[
                            { id: 'all', label: __('All') },
                            { id: 'document', label: __('Documents') },
                            { id: 'slides', label: __('Presentations') },
                        ].map((t) => {
                            const active = tab === t.id;
                            return (
                                <button
                                    key={t.id}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    data-testid={`sops-tab-${t.id}`}
                                    onClick={() => setTab(t.id)}
                                    className={cn(
                                        'inline-flex hit h-7 items-center whitespace-nowrap rounded-md px-2.5 text-[13px] font-medium transition-colors',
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

                    {/* Right: Search, Filter/Sort, Grid/List */}
                    <div className="flex items-center gap-1">
                        {searchOpen && (
                            <div className="relative flex items-center">
                                <Input
                                    ref={searchInputRef}
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Escape') {
                                            setQuery('');
                                            setSearchOpen(false);
                                        }
                                    }}
                                    placeholder={__('Search documents…')}
                                    aria-label={__('Search documents…')}
                                    data-testid="sops-search-input"
                                    className="h-7 w-48 pr-7 text-xs sm:w-64"
                                />
                                {query && (
                                    <button
                                        type="button"
                                        aria-label={__('Clear')}
                                        onClick={() => setQuery('')}
                                        className="absolute right-1.5 grid hit size-5 place-items-center rounded text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                )}
                            </div>
                        )}

                        <IconButton
                            size="xs"
                            label={__('Search')}
                            tooltip="bottom"
                            data-testid="sops-search-toggle"
                            className={cn(searchOpen && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                            onClick={() => {
                                if (searchOpen) {
                                    setQuery('');
                                    setSearchOpen(false);
                                } else {
                                    setSearchOpen(true);
                                }
                            }}
                        >
                            <Search />
                        </IconButton>

                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <IconButton
                                    size="xs"
                                    label={__('Filter and sort')}
                                    tooltip="bottom"
                                    data-testid="sops-filter-btn"
                                    className={cn('relative', hasActiveFilter && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                                >
                                    <SlidersHorizontal />
                                    {hasActiveFilter && (
                                        <span className="absolute right-1 top-1 size-1.5 rounded-full bg-[var(--ds-brand)]" />
                                    )}
                                </IconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-auto min-w-[13rem]">
                                <DropdownMenuLabel>{__('Sort by')}</DropdownMenuLabel>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setSortBy('recent')}>
                                    <span>{__('Most recent')}</span>
                                    {sortBy === 'recent' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setSortBy('title')}>
                                    <span>{__('Title (A–Z)')}</span>
                                    {sortBy === 'title' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel>{__('Access')}</DropdownMenuLabel>
                                {[
                                    { id: 'all', label: __('All') },
                                    { id: 'read', label: __('Read-only') },
                                    { id: 'edit', label: __('Can edit') },
                                ].map((st) => (
                                    <DropdownMenuItem key={st.id} className="whitespace-nowrap" onSelect={() => setAccessFilter(st.id)}>
                                        <span>{st.label}</span>
                                        {accessFilter === st.id && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        <IconButton
                            size="xs"
                            label={viewMode === 'grid' ? __('List view') : __('Grid view')}
                            tooltip="bottom"
                            data-testid="sops-view-toggle"
                            onClick={() => setViewMode((v) => (v === 'grid' ? 'list' : 'grid'))}
                        >
                            {viewMode === 'grid' ? <List /> : <LayoutGrid />}
                        </IconButton>
                    </div>
                </div>
            </div>

            {/* Shared Documents & Presentations Grid or Compact List */}
            {filtered.length === 0 ? (
                <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-12 text-center">
                    <ClipboardList className="mx-auto mb-3 size-7 text-[var(--ds-text-muted)]" />
                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                        {query || hasActiveFilter || tab !== 'all'
                            ? __('No document matches your filters')
                            : __('No shared documents yet')}
                    </p>
                    <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                        {query || hasActiveFilter || tab !== 'all'
                            ? __('Try clearing your search or switching tabs.')
                            : __('Documents, SOP procedures, and presentations shared with your organization will appear here.')}
                    </p>
                    {(query || hasActiveFilter || tab !== 'all') && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="mt-4"
                            onClick={() => {
                                setQuery('');
                                setAccessFilter('all');
                                setSortBy('recent');
                                setTab('all');
                            }}
                        >
                            {__('Reset filters')}
                        </Button>
                    )}
                </div>
            ) : viewMode === 'list' ? (
                <div className="overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]" data-testid="sops-list-view">
                    <ul className="divide-y divide-[var(--ds-border-divider)]">
                        {filtered.map((s) => {
                            const isSlides = s.sop_meta?.layout === 'slides';
                            const isCollab = s.my_access === 'edit';
                            return (
                                <li
                                    key={s.id}
                                    data-testid={`sop-card-${s.id}`}
                                    onContextMenu={(e) => setCtxMenu({ item: s, anchor: createContextAnchor(e) })}
                                    className="group relative flex h-[54px] min-w-0 items-center justify-between gap-3 px-4 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/60"
                                >
                                    <div className="flex min-w-0 flex-1 items-center gap-3">
                                        <span className={cn('grid size-8 shrink-0 place-items-center rounded-lg', sopCoverWash(s))}>
                                            {isSlides
                                                ? <Presentation className="size-4 text-[var(--ds-tint-violet-fg)]" aria-hidden />
                                                : <FileText className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <Link
                                                to={`/app/sops/${s.id}`}
                                                state={{ from: '/app/sops' }}
                                                className="block truncate text-[13.5px] font-medium text-[var(--ds-text-primary)] after:absolute after:inset-0 focus-visible:outline-none"
                                            >
                                                {s.title}
                                            </Link>
                                            <div className="flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                                <span>
                                                    {isSlides
                                                        ? __('Presentation')
                                                        : (s.published_version > 0 ? `v${s.published_version}` : __('Document'))}
                                                </span>
                                                {s.updated_at && (
                                                    <>
                                                        <span className="size-[3px] rounded-full bg-[var(--ds-text-muted)]/60" />
                                                        <span>{formatRelativeTime(s.updated_at)}</span>
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="relative z-10 flex shrink-0 items-center gap-2">
                                        {isCollab && (
                                            <span
                                                data-testid={`sop-card-collab-${s.id}`}
                                                className="inline-flex items-center gap-1 rounded-full bg-[var(--ds-brand)]/10 px-2 py-0.5 text-[12px] font-medium text-[var(--ds-brand)]"
                                            >
                                                <Pencil className="size-3" />
                                                <span>{__('Editing')}</span>
                                            </span>
                                        )}
                                        {s.learner_visible && (
                                            <Tooltip label={__('Shared with organization')} side="top">
                                                <Globe className="size-3.5 text-[var(--ds-text-muted)]" aria-label={__('Shared with organization')} />
                                            </Tooltip>
                                        )}
                                        {renderCardMenu(s, 'text-[var(--ds-text-muted)] opacity-60 transition-opacity hover:text-[var(--ds-text-primary)] group-hover:opacity-100 data-[state=open]:opacity-100')}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ) : (
                <div
                    role="list"
                    aria-label={__('Documents & SOP')}
                    className="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3"
                    data-testid="sops-grid-view"
                >
                    {filtered.map((s) => {
                        const isSlides = s.sop_meta?.layout === 'slides';
                        const isCollab = s.my_access === 'edit';
                        const previewLines = Array.isArray(s.preview_lines) ? s.preview_lines : [];
                        const displayTitle = s.title && !untitled(s.title)
                            ? s.title
                            : (previewLines.length > 0 ? s.title : __('Untitled'));
                        return (
                            <article
                                key={s.id}
                                role="listitem"
                                data-testid={`sop-card-${s.id}`}
                                onContextMenu={(e) => setCtxMenu({ item: s, anchor: createContextAnchor(e) })}
                                className="group relative flex min-w-0 flex-col overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-tile-halo-hover)]"
                            >
                                {/* Top Preview: stacked paper miniature (dark-mode native via --ds-surface-2 & --ds-border-tile, zero bounce) */}
                                <div className={cn('relative aspect-[2/1] w-full overflow-hidden', sopCoverWash(s))}>
                                    {/* Rotated back sheet */}
                                    <div
                                        aria-hidden="true"
                                        className="pointer-events-none absolute left-[13.5%] top-[12%] h-[96%] w-[75%] rotate-[2.2deg] rounded-lg border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)]/75"
                                    />
                                    {/* Front miniature sheet */}
                                    <div
                                        aria-hidden="true"
                                        className="pointer-events-none absolute left-[11%] top-[19%] h-[92%] w-[78%] overflow-hidden rounded-t-lg border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-3.5 pt-3 shadow-[var(--ds-shadow-tile-more)]"
                                    >
                                        <p
                                            style={{ fontFamily: 'var(--font-editorial)' }}
                                            className="line-clamp-2 text-[12px] font-normal leading-[1.25] tracking-[-0.01em] text-[var(--ds-text-primary)]"
                                        >
                                            {displayTitle}
                                        </p>
                                        {previewLines.length > 0 && (
                                            <>
                                                <p className="mt-1 [font-size:8px] text-[var(--ds-text-muted)]">
                                                    {isSlides ? __('Presentation') : (s.published_version > 0 ? `v${s.published_version}` : '')}
                                                    {(isSlides || s.published_version > 0) && s.updated_at ? ' · ' : ''}
                                                    {formatShortDate(s.updated_at)}
                                                </p>
                                                <div className="mt-1.5 grid gap-1">
                                                    {previewLines.slice(0, 3).map((line, idx) => (
                                                        <p
                                                            key={idx}
                                                            className={cn(
                                                                'line-clamp-1 [font-size:9px] leading-[1.35]',
                                                                line.heading ? 'font-semibold text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)]',
                                                            )}
                                                        >
                                                            {decodeHtmlEntities(line.text)}
                                                        </p>
                                                    ))}
                                                </div>
                                            </>
                                        )}
                                    </div>

                                    {/* Floating hover-only `⋯` action button */}
                                    <div className="absolute right-2 top-2 z-10">
                                        {renderCardMenu(
                                            s,
                                            'bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] opacity-0 shadow-[var(--ds-shadow-tile-more)] transition-opacity hover:bg-[var(--ds-surface-popover)] group-hover:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100',
                                        )}
                                    </div>
                                </div>

                                {/* Bottom Footer: crisp 2-line Artifact metadata */}
                                <div className="flex flex-col gap-0.5 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3.5 py-2.5">
                                    <h2 className="truncate text-[13.5px] font-medium leading-5 text-[var(--ds-text-primary)]">
                                        <Link
                                            to={`/app/sops/${s.id}`}
                                            state={{ from: '/app/sops' }}
                                            className="after:absolute after:inset-0 focus-visible:outline-none"
                                        >
                                            {s.title}
                                        </Link>
                                    </h2>
                                    <div className="flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                        <span className="inline-flex items-center gap-1 truncate">
                                            {isSlides && <Presentation className="size-3 shrink-0 text-[var(--ds-tint-violet-fg)]" aria-hidden />}
                                            {isSlides
                                                ? __('Presentation')
                                                : (s.published_version > 0 ? `v${s.published_version}` : __('Document'))}
                                        </span>
                                        {s.updated_at && (
                                            <>
                                                <span className="size-[3px] shrink-0 rounded-full bg-[var(--ds-text-muted)]/60" aria-hidden />
                                                <span className="shrink-0">{formatRelativeTime(s.updated_at)}</span>
                                            </>
                                        )}
                                        {isCollab ? (
                                            <span
                                                data-testid={`sop-card-collab-${s.id}`}
                                                className="ml-auto inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--ds-brand)]/10 px-1.5 py-0.5 text-[12px] font-medium text-[var(--ds-brand)]"
                                            >
                                                <Pencil className="size-2.5" />
                                                <span>{__('Editing')}</span>
                                            </span>
                                        ) : s.learner_visible ? (
                                            <Tooltip label={__('Shared with organization')} side="top">
                                                <Globe className="ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-label={__('Shared with organization')} />
                                            </Tooltip>
                                        ) : null}
                                    </div>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}

            <AdaptiveContextMenu anchor={ctxMenu?.anchor || null} onClose={() => setCtxMenu(null)}>
                {renderContextMenuPanel(ctxMenu?.item || null, () => setCtxMenu(null))}
            </AdaptiveContextMenu>
        </div>
    );
}
