import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import {
    AlignLeft,
    ArrowLeft,
    ArrowUpRight,
    AtSign,
    AudioLines,
    BookmarkPlus,
    BookOpen,
    Check,
    CheckCircle2,
    ChevronDown,
    Clapperboard,
    ClipboardList,
    Copy,
    Download,
    Eye,
    FileText,
    FileUp,
    Film,
    GitCompare,
    Globe,
    GraduationCap,
    History,
    Image as ImageIcon,
    LayoutGrid,
    LayoutTemplate,
    Link2,
    List,
    Loader2,
    Lock,
    MessageSquare,
    Monitor,
    MoreHorizontal,
    PanelRight,
    Pencil,
    Plus,
    Radio,
    RotateCcw,
    Search,
    SlidersHorizontal,
    Sparkles,
    Target,
    Trash2,
    UserPlus,
    Users,
    UsersRound,
    Workflow,
    X, Play, Presentation,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { getCsrfToken } from '../../helpers';
import { Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, cn, humanError, upload, useResource } from '../lib';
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
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Label } from '../ui/input';
import { Badge } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';
import { splitSlides } from '../canvas/slide-split.js';
import { RoleMentionPicker, roleColorStyle } from './roles';
import { VoiceConsole, useVoice } from './VoiceMode.jsx';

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
    'Générer le schéma de flux Mermaid',
];

const SOP_TOOL_FOCUS = {
    update_sop_meta: 'Mise à jour des métadonnées du SOP…',
    upsert_sop_section: 'Rédaction d’une section en direct…',
    append_sop_step: 'Ajout d’une étape numérotée…',
    upsert_sop_mermaid: 'Génération du schéma de flux Mermaid…',
    replace_sop_document: 'Refonte complète du document SOP…',
    insert_sop_visual: 'Insertion du visuel dans le document…',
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
        subtitle: 'Page vierge sans trame imposée : rédigez librement ou construisez le process en direct avec l’IA.',
        fullWidth: true,
    },
    {
        id: 'operational',
        name: 'SOP Opérationnel',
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

/**
 * Separates any Mermaid flowchart section (`## Schéma du flux` + ```mermaid ... ```)
 * from the SOP's prose Markdown so the document body stays clean editorial text while
 * the flowchart powers the dedicated "Schéma du flux" view mode.
 */
function splitFlowchart(markdownText) {
    const raw = String(markdownText || '');
    const sectionRe = /(?:^|\n)(#{1,3}\s+[^\n]*(?:sch[eé]ma|flux|flowchart|diagramme)[^\n]*\n[\s\S]*?```mermaid[\s\S]*?```(?:\s*\n)?)/i;
    const sectionMatch = raw.match(sectionRe);
    if (sectionMatch) {
        const block = sectionMatch[1].trim();
        const fenceMatch = block.match(/```mermaid[\s\S]*?```/i);
        const docMarkdown = raw.replace(sectionMatch[0], '\n').replace(/\n{3,}/g, '\n\n').trim();
        return {
            docMarkdown,
            flowBlock: block,
            mermaidFence: fenceMatch ? fenceMatch[0] : null,
        };
    }
    const bareRe = /(?:^|\n)(```mermaid[\s\S]*?```(?:\s*\n)?)/i;
    const bareMatch = raw.match(bareRe);
    if (bareMatch) {
        const fence = bareMatch[1].trim();
        const docMarkdown = raw.replace(bareMatch[0], '\n').replace(/\n{3,}/g, '\n\n').trim();
        return {
            docMarkdown,
            flowBlock: `## Schéma du flux\n\n${fence}`,
            mermaidFence: fence,
        };
    }
    return { docMarkdown: raw, flowBlock: '', mermaidFence: null };
}

function joinDocAndFlowchart(docMarkdown, flowBlock) {
    const cleanDoc = String(docMarkdown || '').trim();
    const cleanFlow = String(flowBlock || '').trim();
    if (!cleanFlow) return cleanDoc;
    if (!cleanDoc) return cleanFlow;
    return `${cleanDoc}\n\n${cleanFlow}`;
}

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
        title: layout === 'slides' ? 'Nouvelle présentation' : 'Nouveau process SOP',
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
                    <p className="text-xs leading-5 text-label-2">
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
function PropertiesDialog({ open, onOpenChange, workspaceId, orgRoles, onRoleCreated, meta, tagsInput, learnerVisible, onSave }) {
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
        setSaving(true);
        try {
            await onSave({
                sop_meta: localMeta,
                tags: localTags.split(',').map((t) => t.trim()).filter(Boolean),
                learner_visible: localLearner,
            });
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
                            <Input value={localMeta.owner || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, owner: e.target.value }))} placeholder={__('Ex. Marie Dupont')} />
                        </div>
                        <div className="grid gap-1">
                            <Label>{__('Tools / Software')}</Label>
                            <Input value={localMeta.tools || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, tools: e.target.value }))} placeholder={__('Ex. Odoo, Slack')} />
                        </div>
                        <div className="grid gap-1">
                            <Label>{__('Frequency')}</Label>
                            <Input value={localMeta.frequency || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, frequency: e.target.value }))} placeholder={__('Ex. On each invoice')} />
                        </div>
                        <div className="grid gap-1">
                            <Label>{__('Target SLA')}</Label>
                            <Input value={localMeta.sla || ''} onChange={(e) => setLocalMeta((m) => ({ ...m, sla: e.target.value }))} placeholder={__('Ex. Under 24h')} />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label>{__('Target roles')} (@)</Label>
                        <RoleMentionPicker
                            workspaceId={workspaceId}
                            roles={orgRoles}
                            value={localMeta.roles || ''}
                            onChange={(roles) => setLocalMeta((m) => ({ ...m, roles }))}
                            onRoleCreated={onRoleCreated}
                        />
                    </div>

                    <div className="grid gap-1">
                        <Label>{__('Tags')}</Label>
                        <Input value={localTags} onChange={(e) => setLocalTags(e.target.value)} placeholder="sop, erp, finance" />
                    </div>

                    <div className="flex items-center justify-between rounded-xl border border-stroke bg-fill-1/50 px-3.5 py-2.5">
                        <div className="grid gap-0.5">
                            <span className="text-sm font-medium text-label-1">{__('Share with learners once published')}</span>
                            <span className="text-xs text-label-3">{__('Allows employees to read this SOP and ask their AI assistant about it.')}</span>
                        </div>
                        <Switch checked={localLearner} onCheckedChange={setLocalLearner} data-testid="sop-learner-toggle" />
                    </div>

                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Cancel')}</Button>
                        <Button type="submit" disabled={saving}>
                            {saving && <Loader2 className="size-4 animate-spin" />}
                            {__('Save')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Granular Organization Access & Collaborative Sharing Dialog (2 tabs: Share | Export) */
function ShareAccessDialog({ open, onOpenChange, directory, rules, learnerVisible, onSaveAccess, onToggleLearner, pdfUrl = '', markdown = '' }) {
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
            await onSaveAccess(localRules.map((r) => ({
                grantee_type: r.grantee_type,
                grantee_id: r.grantee_id,
                level: r.level,
            })));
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
                <div className="mb-1 inline-flex w-fit items-center rounded-full bg-fill-1 p-0.5 text-xs font-medium" role="tablist">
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
                                'inline-flex h-7 items-center gap-1.5 rounded-full px-3.5 transition-colors [&_svg]:size-3.5',
                                tab === key ? 'bg-surface text-label-1 shadow-2xs' : 'text-label-2 hover:text-label-1',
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
                            className="group flex items-center justify-between gap-3 rounded-xl border border-stroke bg-surface p-4 transition-colors hover:border-primary/40 hover:bg-fill-1/50"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/[0.08] text-primary">
                                    <Download className="size-4" />
                                </span>
                                <div className="min-w-0">
                                    <p className="text-sm font-semibold text-label-1">{__('Export SOP as PDF')}</p>
                                    <p className="text-xs text-label-2">{__('Formatted corporate PDF with cover page, metadata, and structured steps.')}</p>
                                </div>
                            </div>
                            <ArrowUpRight className="size-4 shrink-0 text-label-3 group-hover:text-primary" />
                        </a>

                        <button
                            type="button"
                            onClick={() => {
                                navigator.clipboard?.writeText(markdown || '');
                                toast.success(__('Copied'));
                            }}
                            className="group flex items-center justify-between gap-3 rounded-xl border border-stroke bg-surface p-4 text-left transition-colors hover:border-primary/40 hover:bg-fill-1/50"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-fill-1 text-label-2 group-hover:text-label-1">
                                    <Copy className="size-4" />
                                </span>
                                <div className="min-w-0">
                                    <p className="text-sm font-semibold text-label-1">{__('Copy Markdown')}</p>
                                    <p className="text-xs text-label-2">{__('Copy the clean Markdown source to reuse in another tool or document.')}</p>
                                </div>
                            </div>
                            <Copy className="size-4 shrink-0 text-label-3 group-hover:text-label-1" />
                        </button>

                        <div className="flex justify-end pt-1">
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Close')}</Button>
                        </div>
                    </div>
                ) : (
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-3 rounded-xl border border-stroke bg-fill-1/40 p-3.5">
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
                                            'inline-flex h-8 items-center gap-1.5 whitespace-nowrap rounded-full border px-3 text-xs font-medium transition-colors',
                                            active
                                                ? 'border-primary/40 bg-primary/10 text-primary'
                                                : 'border-stroke bg-surface text-label-2 hover:bg-fill-1 hover:text-label-1',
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
                                <div className="flex h-10 min-w-0 items-center gap-2 rounded-xl border border-stroke bg-surface px-3 text-xs font-medium text-label-2">
                                    <Globe className="size-3.5 shrink-0 text-label-3" />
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
                        <p className="rounded-xl border border-dashed border-stroke px-4 py-5 text-center text-xs text-label-3">
                            {__('Only workspace admins, the creator, and default creators have access. Add @roles, teams, or members above to collaborate.')}
                        </p>
                    ) : (
                        <ul className="divide-y divide-hairline rounded-xl border border-stroke bg-surface" data-testid="sop-access-list">
                            {localRules.map((r) => {
                                const st = r.grantee_type === 'role' ? roleColorStyle(r.color) : null;
                                return (
                                    <li key={`${r.grantee_type}:${r.grantee_id || 'all'}`} className="flex flex-wrap items-center gap-2.5 px-3.5 py-2.5 sm:flex-nowrap">
                                        {r.grantee_type === 'workspace' && <Globe className="size-4 shrink-0 text-label-3" />}
                                        {r.grantee_type === 'team' && <UsersRound className="size-4 shrink-0 text-label-3" />}
                                        {r.grantee_type === 'user' && <Users className="size-4 shrink-0 text-label-3" />}
                                        {r.grantee_type === 'role' && (
                                            <span className={cn('size-2.5 shrink-0 rounded-full', st.dot)} />
                                        )}
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-medium text-label-1">{r.label}</div>
                                            {r.subtitle && <div className="truncate text-xs text-label-3">{r.subtitle}</div>}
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

                    <div className="flex items-center justify-between gap-4 rounded-xl border border-stroke bg-fill-1/50 px-3.5 py-2.5">
                        <div className="grid gap-0.5">
                            <span className="text-sm font-medium text-label-1">{__('Share with learners once published')}</span>
                            <span className="text-xs text-label-3">{__('Allows employees to read this SOP and ask their AI assistant about it.')}</span>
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
                            className="gap-1.5 text-xs text-label-2 hover:text-label-1"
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
                    <p className="text-sm text-label-2">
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
        () => (activeVersion ? computeLineDiff(activeVersion.content_markdown, currentDraft) : []),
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
                    <p className="py-6 text-center text-sm text-label-3">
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
                                            selected ? 'border-primary bg-primary/[0.06]' : 'border-stroke bg-surface hover:bg-fill-1',
                                        )}
                                    >
                                        <span className="flex w-full items-center justify-between gap-2">
                                            <span className="text-sm font-semibold text-label-1">v{v.version_number}</span>
                                            <Badge variant={v.status === 'published' ? 'success' : 'secondary'}>
                                                {v.status === 'published' ? __('Published') : __('Archived')}
                                            </Badge>
                                        </span>
                                        {v.changelog && <span className="line-clamp-2 text-xs text-label-2">{v.changelog}</span>}
                                        <span className="text-[11px] text-label-3">
                                            {[SOURCE_LABELS[v.source] || v.source, formatDateTime(v.created_at)].filter(Boolean).join(' · ')}
                                        </span>
                                    </Button>
                                );
                            })}
                        </div>

                        {activeVersion && (
                            <div className="flex min-h-0 flex-col gap-3 overflow-hidden">
                                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-stroke pb-2.5">
                                    <div>
                                        <div className="text-sm font-semibold text-label-1">v{activeVersion.version_number} — {activeVersion.title}</div>
                                        <div className="text-xs text-label-3">{activeVersion.author_name ? `${activeVersion.author_name} · ` : ''}{formatDateTime(activeVersion.created_at)}</div>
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
                                        <Button type="button" size="sm" variant="outline" disabled={restoring} onClick={doRestore}>
                                            <RotateCcw className="size-3.5" />
                                            {__('Load into draft')}
                                        </Button>
                                    </div>
                                </div>

                                <div className="subtle-scroll flex-1 overflow-y-auto rounded-xl border border-stroke bg-ground p-3 font-mono text-xs leading-relaxed">
                                    {showDiff ? diffLines.map((row, idx) => (
                                        <div
                                            key={idx}
                                            className={cn(
                                                'whitespace-pre-wrap px-2 py-0.5',
                                                row.type === 'add' && 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300',
                                                row.type === 'del' && 'bg-rose-500/12 text-rose-700 line-through dark:text-rose-300',
                                                row.type === 'same' && 'text-label-2',
                                            )}
                                        >
                                            <span className="mr-2 inline-block w-3 select-none opacity-60">
                                                {row.type === 'add' ? '+' : row.type === 'del' ? '-' : ' '}
                                            </span>
                                            {row.line || ' '}
                                        </div>
                                    )) : (
                                        <pre className="whitespace-pre-wrap text-label-1">{activeVersion.content_markdown}</pre>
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
    const { id: sopId } = useParams();
    const location = useLocation();
    const navigate = useNavigate();
    const { workspace, user } = useSession();
    const voice = useVoice();
    const base = `/api/workspaces/${workspace.id}/knowledge`;

    const { data, error, reload } = useResource(
        () => (sopId ? api('GET', `${base}/sop/${sopId}`).then((r) => r.data) : null),
        `sop-studio-${workspace.id}-${sopId}`,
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
    const [shownVersion, setShownVersion] = useState('draft'); // 'draft' | number
    const [aiOpen, setAiOpen] = useState(() => Boolean(location.state?.openInterview));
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

    const saveTimerRef = useRef(null);
    const savingInFlightRef = useRef(false);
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
    const draftFlowBlockRef = useRef('');
    draftMdRef.current = draftMd;
    draftFlowBlockRef.current = splitFlowchart(draftMd).flowBlock;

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
        loadDirectory();
        loadTemplates();
        loadComments();
    }, [loadDirectory, loadTemplates, loadComments]);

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
            clearTimeout(saveTimerRef.current);
            if (isVoiceActiveHere) voice.stop();
            await api('DELETE', `${base}/sop/${sopId}`);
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

    const syncSopState = useCallback((next, { bumpEditor = false, highlight = null } = {}) => {
        if (!next) return;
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
    }, []);

    useEffect(() => {
        if (data && initializedIdRef.current !== data.id) {
            initializedIdRef.current = data.id;
            syncSopState(data, { bumpEditor: true });
            const canEditLoaded = !data.my_access || data.my_access === 'edit' || data.my_access === 'manage';
            if (canEditLoaded) {
                editOpenedAtRef.current = Date.now();
                setDocMode('edit');
            } else {
                setDocMode('read');
            }
        }
    }, [data, syncSopState]);

    useEffect(() => () => {
        clearTimeout(saveTimerRef.current);
        clearTimeout(noteTimerRef.current);
        streamAbortRef.current?.abort();
    }, []);

    // Live collaborative presence & sync heartbeat (3.5s)
    useEffect(() => {
        if (!sopId || !sop) return undefined;
        let cancelled = false;
        const poll = async () => {
            if (cancelled || document.visibilityState === 'hidden' || savingInFlightRef.current || saveTimerRef.current) return;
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
                    if (savingInFlightRef.current || serverRev <= draftRevRef.current || serverMd === String(draftMdRef.current || '')) {
                        if (serverRev > draftRevRef.current) {
                            draftRevRef.current = serverRev;
                        }
                        return;
                    }
                    const recentlyTyped = Date.now() - lastLocalEditAtRef.current < 2500;
                    if (docMode === 'read' || !recentlyTyped) {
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
    }, [base, sopId, Boolean(sop), docMode, syncSopState]);

    const persistDraft = useCallback(async (patch, { force = false } = {}) => {
        if (!sopId) return;
        savingInFlightRef.current = true;
        setSaveState('saving');
        try {
            const payload = force ? { ...patch, force: true } : { ...patch, base_rev: draftRevRef.current };
            const res = await api('PATCH', `${base}/sop/${sopId}`, payload);
            setSop(res.data);
            if (res.data?.draft_rev) {
                draftRevRef.current = res.data.draft_rev;
            }
            setConflictInfo(null);
            setSaveState('saved');
        } catch (err) {
            if (err?.status === 409 && err?.data?.sop) {
                setConflictInfo({
                    updatedBy: err.data.draft_updated_by || __('a collaborator'),
                    serverSop: err.data.sop,
                });
                setSaveState('dirty');
                return;
            }
            setSaveState('dirty');
            toast.error(humanError(err));
        } finally {
            savingInFlightRef.current = false;
        }
    }, [base, sopId]);

    const handleEditorChange = useCallback((nextDocMd) => {
        // Re-attach the SOP's flowchart block seamlessly when prose edits are made in the clean document editor.
        const fullMd = joinDocAndFlowchart(nextDocMd, draftFlowBlockRef.current);
        // Ignore initial TipTap normalization updates right when switching into Modify mode.
        if (Date.now() - editOpenedAtRef.current < 400 || fullMd === draftMdRef.current) {
            return;
        }
        lastLocalEditAtRef.current = Date.now();
        setDraftMd(fullMd);
        setSaveState('dirty');
        clearTimeout(saveTimerRef.current);
        saveTimerRef.current = setTimeout(() => {
            saveTimerRef.current = null;
            persistDraft({ draft_markdown: fullMd });
        }, 1000);
    }, [persistDraft]);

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
                        bumpEditor: true,
                        highlight: payload.result.changed_sections || [payload.result.summary],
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
                syncSopState(res.data.sop, { bumpEditor: false });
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
            await voice.sendNote(clean);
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
            const headers = {
                Accept: 'text/event-stream',
                'Content-Type': 'application/json',
            };
            const csrf = getCsrfToken();
            if (csrf) {
                headers['X-CSRF-Token'] = decodeURIComponent(csrf);
            }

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
                        bumpEditor: true,
                        highlight: payload.changed_sections || (payload.summary ? [payload.summary] : []),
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
                            bumpEditor: (payload.changed_sections || []).length > 0 && !updatedDuringStream,
                            highlight: payload.changed_sections || [],
                        });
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
                    syncSopState(refreshed.data, { bumpEditor: false });
                }
            }
        } catch (err) {
            if (err?.name === 'AbortError') {
                api('GET', `${base}/sop/${sopId}`)
                    .then((r) => r?.data && syncSopState(r.data, { bumpEditor: false }))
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
            await persistDraft({
                title: title.trim() || 'Process SOP',
                sop_meta: meta,
                tags: tagsInput.split(',').map((t) => t.trim()).filter(Boolean),
                learner_visible: learnerVisible,
                draft_markdown: draftMd,
            });
            const res = await api('POST', `${base}/sop/${sopId}/publish`, {
                changelog,
                source: isVoiceActiveHere ? 'live_interview' : 'manual',
            });
            syncSopState(res.data, { bumpEditor: false });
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
        await persistDraft(patch);
        setMeta(patch.sop_meta);
        setTagsInput((patch.tags || []).join(', '));
        setLearnerVisible(Boolean(patch.learner_visible));
        toast.success(__('Saved'));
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
                const nextMd = `${draftMd.trim()}\n\n![${item.title || file.name}](${item.file_url})\n`;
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
            const nextMd = draftMd.trim() ? `${draftMd.trim()}\n\n${text}` : text;
            const cleanBaseName = file.name.replace(/\.[^.]+$/, '').trim();
            const nextTitle = (!title || title === 'Nouveau process SOP') && cleanBaseName ? cleanBaseName : title;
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
        await persistDraft({
            draft_markdown: nextMd,
            sop_meta: nextMeta,
            tags: nextTags,
        });
        toast.success(__('Template applied: :name', { name: tpl.name }));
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

    const slidesLayout = meta?.layout === 'slides';
    // Shown as a page or as slides: the same text, kept in the settings of the SOP.
    const setLayout = async (layout) => {
        if ((meta?.layout || 'document') === layout) return;
        const nextMeta = { ...meta, layout };
        setMeta(nextMeta);
        await persistDraft({ sop_meta: nextMeta });
    };
    const exportSlidesPdf = async () => {
        const { printSlides } = await import('../canvas/Slides.jsx');
        printSlides(splitSlides(displayedDocMd));
    };

    const handleInlineRolesChange = async (nextRolesStr) => {
        const nextMeta = { ...meta, roles: nextRolesStr };
        setMeta(nextMeta);
        await persistDraft({ sop_meta: nextMeta });
    };

    const produceFromSop = (mode) => {
        const sopTitle = title || sop?.title || 'ce process SOP';
        const prompts = {
            tutorial: `Appuie-toi sur notre process SOP « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour préparer un tutoriel vidéo filmé étape par étape fidèle à nos règles métier et outils.`,
            course: `Appuie-toi sur notre process SOP « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour concevoir une formation complète avec modules structurés, points de contrôle et quiz de validation.`,
            video: `Appuie-toi sur notre process SOP « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour créer une capsule vidéo explicative directe et dynamique pour nos équipes.`,
            webinar: `Appuie-toi sur notre process SOP « ${sopTitle} » (ID: ${sopId}) dans la base de connaissances pour préparer une session live interactive / agent de démo 24h/24 capable de guider nos équipes sur ce process.`,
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

    const myAccess = sop.my_access || 'manage';
    const canEdit = myAccess === 'edit' || myAccess === 'manage';
    const canManageSop = myAccess === 'manage';
    const otherCollaborators = presence.filter((p) => !p.is_self);

    const publishedVersion = sop.published_version || 0;
    const versions = sop.versions || [];
    const activePreviewVer = shownVersion === 'draft'
        ? null
        : versions.find((v) => v.version_number === shownVersion) || null;
    const displayedMarkdown = activePreviewVer ? activePreviewVer.content_markdown : draftMd;
    const { docMarkdown: draftDocMd } = splitFlowchart(draftMd);
    const { docMarkdown: displayedDocMd, mermaidFence: displayedMermaid } = splitFlowchart(displayedMarkdown);
    const isReadingHistorical = activePreviewVer !== null;
    const showAiPanel = canEdit && (aiOpen || isVoiceActiveHere);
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
        <div className="flex h-full min-h-0 overflow-hidden bg-surface" data-testid="sop-studio-page">
            {/* LEFT / PRIMARY VIEW: Document-first SOP Canvas */}
            <section
                ref={editorPaneRef}
                className={cn(
                    'flex min-w-0 flex-1 flex-col bg-surface',
                    hasRightPanel && 'hidden md:flex',
                )}
                data-testid="sop-editor-pane"
            >
                {/* Ultra-minimal Claude-style Top Bar: [← Title ▾ +] on left · [Share · Publish · Show chat] on right */}
                <header className="flex h-12 shrink-0 flex-nowrap items-center gap-2 border-b border-hairline px-3 sm:px-4">
                        <div className="flex min-w-0 flex-1 items-center gap-1 overflow-hidden">
                            <UnfoldSidebar />
                            <Tooltip
                                label={location.state?.from === '/app/sops' || location.pathname.startsWith('/app/sops/')
                                    ? __('Internal processes (SOP)')
                                    : __('Knowledge Base')}
                                side="bottom"
                            >
                                <Button asChild variant="ghost" size="icon-sm" className="shrink-0 text-label-2 hover:text-label-1">
                                    <Link
                                        to={location.state?.from === '/app/sops' || location.pathname.startsWith('/app/sops/') ? '/app/sops' : '/app/knowledge'}
                                        aria-label={__('Back')}
                                    >
                                        <ArrowLeft className="size-4" />
                                    </Link>
                                </Button>
                            </Tooltip>

                            {/* Document Title Menu (`Untitled ▾`) consolidating versions, metadata, roles, templates & production */}
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger
                                    className="inline-flex h-8 min-w-0 max-w-full items-center gap-1.5 rounded-lg px-2 text-sm font-medium text-label-1 transition-colors hover:bg-fill-1 data-[state=open]:bg-fill-1"
                                    data-testid="sop-title-menu"
                                >
                                    <FileText className="size-4 shrink-0 text-label-3" />
                                    <span className="truncate">{title || __('Untitled')}</span>
                                    <ChevronDown className="size-3.5 shrink-0 text-label-3" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="w-auto min-w-[240px] max-w-[calc(100vw-2rem)]">
                                    <DropdownMenuLabel className="flex items-center justify-between gap-3 text-xs font-normal text-label-3">
                                        <span className="inline-flex items-center gap-1.5">
                                            <span className={cn('size-2 rounded-full', publishedVersion > 0 ? 'bg-success' : 'bg-label-3')} />
                                            {publishedVersion > 0 ? `v${publishedVersion} · ${__('Published')}` : __('Draft')}
                                        </span>
                                        <span>{saveState === 'saving' ? __('Saving…') : saveState === 'dirty' ? __('Unsaved…') : __('Saved')}</span>
                                    </DropdownMenuLabel>
                                    <DropdownMenuSeparator />

                                    <DropdownMenuItem className="whitespace-nowrap" onSelect={toggleCommentsPane} data-testid="sop-comments-btn">
                                        <MessageSquare />
                                        <span>{__('Comments')}</span>
                                        {openCommentsCount > 0 && (
                                            <span className="ml-auto rounded-full bg-fill-2 px-1.5 text-[11px] text-label-2">{openCommentsCount}</span>
                                        )}
                                    </DropdownMenuItem>

                                    <DropdownMenuSub>
                                        <DropdownMenuSubTrigger className="whitespace-nowrap" data-testid="sop-version-badge">
                                            <History />
                                            <span>{__('SOP Version History')}</span>
                                        </DropdownMenuSubTrigger>
                                        <DropdownMenuSubContent className="w-72">
                                            <DropdownMenuItem onSelect={() => setShownVersion('draft')} className="h-auto py-2">
                                                <span className={cn('size-2 shrink-0 rounded-full', sop.has_unpublished_changes ? 'bg-primary' : 'bg-success')} />
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex items-center gap-2 text-label-1">
                                                        {publishedVersion > 0 ? `${__('Draft')} (v${publishedVersion})` : __('Draft')}
                                                        <span className="rounded-full bg-fill-2 px-1.5 text-[11px] text-label-2">{__('Current')}</span>
                                                    </span>
                                                    <span className="block text-xs text-label-3">
                                                        {sop.has_unpublished_changes ? __('Unpublished edits') : __('Saved')}
                                                    </span>
                                                </span>
                                                {shownVersion === 'draft' && <Check className="text-primary" />}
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
                                                    <span className={cn('size-2 shrink-0 rounded-full', v.status === 'published' ? 'bg-success' : 'bg-fill-3')} />
                                                    <span className="min-w-0 flex-1">
                                                        <span className="flex items-center gap-2 text-label-1">
                                                            {__('Version :n', { n: v.version_number })}
                                                            {v.status === 'published' && (
                                                                <span className="rounded-full bg-fill-2 px-1.5 text-[11px] text-label-2">{__('Published')}</span>
                                                            )}
                                                        </span>
                                                        <span className="block truncate text-xs text-label-3">
                                                            {[v.changelog, formatDateTime(v.created_at)].filter(Boolean).join(' · ')}
                                                        </span>
                                                    </span>
                                                    {shownVersion === v.version_number && <Check className="text-primary" />}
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

                                    <DropdownMenuSub>
                                        <DropdownMenuSubTrigger className="whitespace-nowrap" data-testid="sop-produce-menu">
                                            <Sparkles className="text-primary" />
                                            <span>{__('Produce from SOP')}</span>
                                        </DropdownMenuSubTrigger>
                                        <DropdownMenuSubContent className="w-auto min-w-[240px]">
                                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('tutorial')}>
                                                <Clapperboard /><span>{__('Filmed tutorial')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-label-3" />
                                            </DropdownMenuItem>
                                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('course')}>
                                                <GraduationCap /><span>{__('Full course + quiz')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-label-3" />
                                            </DropdownMenuItem>
                                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('video')}>
                                                <Film /><span>{__('Direct 2D video')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-label-3" />
                                            </DropdownMenuItem>
                                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => produceFromSop('webinar')}>
                                                <Radio /><span>{__('Live 24/7 Demo Agent')}</span><ArrowUpRight className="ml-auto size-3.5 shrink-0 text-label-3" />
                                            </DropdownMenuItem>
                                        </DropdownMenuSubContent>
                                    </DropdownMenuSub>

                                    {canEdit && (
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
                                        <DropdownMenuItem className="whitespace-nowrap" onSelect={exportSlidesPdf} data-testid="sop-export-slides-pdf">
                                            <Download /><span>{__('Export as PDF (16:9)')}</span>
                                        </DropdownMenuItem>
                                    ) : (
                                        <DropdownMenuItem asChild className="whitespace-nowrap">
                                            <a href={`${base}/sop/${sopId}/pdf`} data-testid="sop-export-pdf">
                                                <Download /><span>{__('Export SOP as PDF')}</span>
                                            </a>
                                        </DropdownMenuItem>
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
                                                className="whitespace-nowrap text-destructive focus:text-destructive"
                                                onSelect={() => setDeleteOpen(true)}
                                                data-testid="sop-delete-btn"
                                            >
                                                <Trash2 /><span>{__('Delete SOP')}</span>
                                            </DropdownMenuItem>
                                        </>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>

                            {/* Quick "+" button next to title (exact Claude header pattern) */}
                            <Tooltip label={__('New SOP process')} side="bottom">
                                <button
                                    type="button"
                                    disabled={creatingNew}
                                    onClick={handleCreateAnotherSop}
                                    aria-label={__('New SOP process')}
                                    data-testid="sop-new-btn"
                                    className="grid size-7 shrink-0 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1 disabled:opacity-40"
                                >
                                    {creatingNew ? <Loader2 className="size-3.5 animate-spin" /> : <Plus className="size-4" />}
                                </button>
                            </Tooltip>
                        </div>

                        {/* Right side: ONLY 3 quiet controls — Saved check · Share · Publish · Show chat */}
                        <div className="ml-auto flex shrink-0 items-center justify-end gap-1.5">
                            {liveNote ? (
                                <span className="hidden items-center gap-1 truncate text-xs font-medium text-primary 2xl:inline-flex" data-testid="sop-live-banner">
                                    <Sparkles className="size-3.5" />{liveNote}
                                </span>
                            ) : (
                                <Tooltip
                                    label={saveState === 'saving' ? __('Saving…') : saveState === 'dirty' ? __('Unsaved…') : __('Saved')}
                                    side="bottom"
                                >
                                    <span
                                        className="grid size-7 shrink-0 place-items-center text-label-3"
                                        aria-label={saveState === 'saving' ? __('Saving…') : saveState === 'dirty' ? __('Unsaved…') : __('Saved')}
                                    >
                                        {saveState === 'saving' ? (
                                            <Loader2 className="size-3.5 animate-spin text-label-2" />
                                        ) : saveState === 'dirty' ? (
                                            <span className="size-2 rounded-full bg-primary" />
                                        ) : (
                                            <CheckCircle2 className="size-4 text-success" />
                                        )}
                                    </span>
                                </Tooltip>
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
                                                        'grid size-6 place-items-center rounded-full border-2 border-surface text-[10px] font-semibold text-white',
                                                        p.mode === 'edit' ? 'bg-primary' : 'bg-label-2',
                                                    )}
                                                >
                                                    {initials}
                                                </span>
                                            </Tooltip>
                                        );
                                    })}
                                </div>
                            )}

                            {canManageSop && (
                                <Tooltip label={__('Share')} side="bottom">
                                    <button
                                        type="button"
                                        onClick={() => setShareOpen(true)}
                                        aria-label={__('Share')}
                                        data-testid="sop-share-btn"
                                        className="inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1 sm:px-2.5"
                                    >
                                        <Lock className="size-3.5" />
                                        <span className={cn(hasRightPanel ? 'hidden 2xl:inline' : 'hidden sm:inline')}>{__('Share')}</span>
                                        {(sop.access_rules?.length || 0) > 0 && (
                                            <span className="rounded-full bg-fill-2 px-1.5 text-[10px] font-semibold tabular-nums text-label-1">{sop.access_rules.length}</span>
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
                                        publishedVersion > 0 && !sop.has_unpublished_changes && 'text-label-2 hover:text-label-1',
                                    )}
                                >
                                    <Check className="size-3.5" />
                                    <span>{publishedVersion > 0 ? __('Publish v:n', { n: publishedVersion + 1 }) : __('Publish v1')}</span>
                                </Button>
                            )}

                            {canEdit && (
                                <Tooltip label={showAiPanel ? __('Hide chat') : __('Show chat')} side="bottom">
                                    <button
                                        type="button"
                                        onClick={toggleAiPane}
                                        aria-label={showAiPanel ? __('Hide chat') : __('Show chat')}
                                        aria-pressed={showAiPanel}
                                        data-testid="sop-toggle-ai"
                                        className={cn(
                                            'inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium transition-colors sm:px-2.5',
                                            showAiPanel
                                                ? 'bg-fill-2 text-label-1'
                                                : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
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

                {/* Collaborative conflict banner (when 2 editors save simultaneously) */}
                {conflictInfo && (
                    <div className="mx-auto mt-3 flex w-full max-w-[760px] px-4 sm:px-8">
                        <div className="flex w-full flex-wrap items-center gap-3 rounded-xl border border-primary/30 bg-primary/[0.06] px-3.5 py-2.5 text-xs text-label-1">
                            <span className="flex-1">{__(':name just updated this SOP. Choose how to sync:', { name: conflictInfo.updatedBy })}</span>
                            <Button
                                size="xs"
                                variant="outline"
                                onClick={() => {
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
                        <div className="flex w-full flex-wrap items-center gap-3 rounded-xl border border-hairline bg-fill-1/60 px-3.5 py-2.5 text-sm text-label-2">
                            <History className="size-4 shrink-0 text-label-3" />
                            <span className="flex-1">{__('You are reading version :n, an earlier one: it cannot be changed.', { n: activePreviewVer.version_number })}</span>
                            <Button size="sm" variant="outline" onClick={() => handleRestore(activePreviewVer.version_number, false)}>
                                {__('Load into draft')}
                            </Button>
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
                                value={title === 'Nouveau process SOP' && draftMd.trim() === '' ? '' : title}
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
                                    setTitle(e.target.value.replace(/\r?\n/g, ' '));
                                    setSaveState('dirty');
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        e.currentTarget.blur();
                                        document.querySelector('[data-testid="canvas-editor"]')?.focus();
                                    }
                                }}
                                onBlur={() => canEdit && persistDraft({ title: title.trim() || 'Nouveau process SOP' })}
                                aria-label={__('Process title')}
                                data-testid="sop-title-input"
                                style={{ fontFamily: 'var(--font-editorial)' }}
                                className="w-full resize-none overflow-hidden border-0 bg-transparent p-0 text-[36px] font-normal leading-[1.15] tracking-tight text-label-1 outline-none placeholder:text-label-4 focus:outline-none sm:text-[42px]"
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
                                                className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium"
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
                        {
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
                        },
                        {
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
                        },
                        ...availableTemplates.map((tpl) => ({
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
                                        const appended = `${draftMdRef.current.trimEnd()}\n\n${tpl.markdown.trimStart()}`;
                                        applyTemplate({ ...tpl, markdown: appended });
                                    }
                                }
                            },
                        })),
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
                            className="chat-scroll hidden w-60 shrink-0 overflow-x-hidden overflow-y-auto border-r border-hairline bg-surface px-3 py-3.5 sm:flex sm:flex-col"
                        >
                            <div className="mb-2 flex items-center justify-between px-2">
                                <span className="inline-flex items-center gap-1.5 text-xs font-medium text-label-2">
                                    <AlignLeft className="size-3.5 text-label-3" />
                                    <span>{__('Outline')}</span>
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setOutlineOpen(false)}
                                    aria-label={__('Close')}
                                    className="grid size-6 place-items-center rounded-md text-label-3 transition-colors hover:bg-fill-1 hover:text-label-1"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                            {headings.length === 0 ? (
                                <p className="px-2 py-3 text-xs leading-relaxed text-label-3">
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
                                                    'block w-full min-w-0 truncate rounded-md px-2 py-1.5 text-left text-[13px] text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1',
                                                    h.level === 1 && 'font-medium text-label-1',
                                                    h.level === 2 && 'pl-3',
                                                    h.level >= 3 && 'pl-5 text-xs text-label-3',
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

                    /* Claude-style floating anchored comment card next to highlighted text */
                    const floatingCommentNode = floatingComment ? (
                        <form
                            onSubmit={(e) => handleCreateComment(e, null)}
                            style={{ top: `${floatingComment.top}px` }}
                            data-testid="sop-floating-comment-card"
                            className="absolute right-4 z-30 w-[300px] max-w-[calc(100vw-2rem)] rounded-xl border border-stroke bg-surface p-3 shadow-float"
                        >
                            <div className="mb-2 flex items-center justify-between gap-2">
                                <div className="flex min-w-0 items-center gap-2">
                                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-label-1 text-[10px] font-semibold text-surface">
                                        {currentUserInitials}
                                    </span>
                                    <span className="truncate text-xs font-medium text-label-1">{currentUserName}</span>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setFloatingComment(null);
                                        setPendingQuote('');
                                        setCommentBody('');
                                    }}
                                    aria-label={__('Close')}
                                    className="grid size-6 place-items-center rounded-md text-label-3 hover:bg-fill-1 hover:text-label-1"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                            {floatingComment.quote && (
                                <div className="mb-2 line-clamp-2 border-l-2 border-primary/70 pl-2 text-xs italic text-label-3" data-testid="sop-comment-quote">
                                    « {floatingComment.quote} »
                                </div>
                            )}
                            <textarea
                                value={commentBody}
                                onChange={(e) => setCommentBody(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Escape') {
                                        setFloatingComment(null);
                                        setPendingQuote('');
                                    } else if (e.key === 'Enter' && !e.shiftKey) {
                                        e.preventDefault();
                                        handleCreateComment(e, null);
                                    }
                                }}
                                rows={2}
                                autoFocus
                                data-testid="sop-comment-input"
                                placeholder={__('Add a comment…')}
                                className="w-full resize-none rounded-lg border border-stroke bg-surface px-2.5 py-1.5 text-sm text-label-1 outline-none transition-colors placeholder:text-label-3 focus:border-primary"
                            />
                            <div className="mt-2 flex items-center justify-end gap-1.5">
                                <Button
                                    type="button"
                                    size="xs"
                                    variant="ghost"
                                    onClick={() => {
                                        setFloatingComment(null);
                                        setPendingQuote('');
                                        setCommentBody('');
                                    }}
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
                    ) : null;

                    /* Dedicated borderless corner bar above the scroll area: NEVER overlaps scrolled text, drag handles, or BubbleBar */
                    const cornerControlsNode = (
                        <div className="hidden h-12 shrink-0 items-center justify-between gap-2 px-4 pt-2 sm:flex">
                            <div>
                                {!outlineOpen && docMode !== 'flow' && (
                                    <Tooltip label={__('Document outline')} side="right">
                                        <button
                                            type="button"
                                            aria-label={__('Document outline')}
                                            aria-expanded={outlineOpen}
                                            data-testid="sop-outline-btn"
                                            onClick={() => setOutlineOpen(true)}
                                            className="grid size-8 place-items-center rounded-lg border border-stroke/80 bg-surface text-label-2 shadow-2xs transition-colors hover:bg-fill-1 hover:text-label-1"
                                        >
                                            <AlignLeft className="size-4" />
                                        </button>
                                    </Tooltip>
                                )}
                            </div>

                            <div className="flex items-center gap-2">
                            {slidesLayout && docMode !== 'flow' && (
                                <Button type="button" size="sm" variant="outline" className="h-8 rounded-lg text-xs" onClick={() => setPresenting(true)} data-testid="sop-present">
                                    <Play className="size-3.5" /><span>{__('Present')}</span>
                                </Button>
                            )}
                            <div className="inline-flex h-8 items-center divide-x divide-hairline rounded-lg border border-stroke/80 bg-surface text-xs font-medium text-label-1 shadow-2xs">
                                <DropdownMenu modal={false}>
                                    <DropdownMenuTrigger
                                        className="inline-flex h-full items-center gap-1.5 whitespace-nowrap rounded-l-lg px-2.5 transition-colors hover:bg-fill-1 data-[state=open]:bg-fill-1"
                                        data-testid="sop-mode-dropdown"
                                    >
                                        {docMode === 'flow' ? (
                                            <Workflow className="size-3.5 text-primary" />
                                        ) : docMode === 'edit' && canEdit ? (
                                            <Pencil className="size-3.5 text-label-2" />
                                        ) : (
                                            <BookOpen className="size-3.5 text-label-2" />
                                        )}
                                        <span>
                                            {docMode === 'flow'
                                                ? __('Flowchart')
                                                : docMode === 'edit' && canEdit
                                                    ? __('Editing')
                                                    : __('Reading')}
                                        </span>
                                        <ChevronDown className="size-3 text-label-3" />
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-48">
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
                                                <Pencil />
                                                <span>{__('Editing')}</span>
                                                {docMode === 'edit' && <Check className="ml-auto text-primary" />}
                                            </DropdownMenuItem>
                                        )}
                                        <DropdownMenuItem
                                            data-testid="sop-mode-read"
                                            onSelect={() => setDocMode('read')}
                                            className="whitespace-nowrap"
                                        >
                                            <BookOpen />
                                            <span>{__('Reading')}</span>
                                            {docMode === 'read' && <Check className="ml-auto text-primary" />}
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            data-testid="sop-mode-flow"
                                            onSelect={() => setDocMode('flow')}
                                            className="whitespace-nowrap"
                                        >
                                            <Workflow className="text-primary" />
                                            <span>{__('Flowchart')}</span>
                                            {docMode === 'flow' && <Check className="ml-auto text-primary" />}
                                        </DropdownMenuItem>
                                        {canEdit && (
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
                                                        <Icon />
                                                        <span>{label}</span>
                                                        {(meta?.layout || 'document') === key && <Check className="ml-auto text-primary" />}
                                                    </DropdownMenuItem>
                                                ))}
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>

                                <DropdownMenu modal={false}>
                                    <DropdownMenuTrigger
                                        className="inline-flex h-full items-center gap-1 whitespace-nowrap rounded-r-lg px-2.5 tabular-nums text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1"
                                        data-testid="sop-zoom-dropdown"
                                    >
                                        <span>{zoom}%</span>
                                        <ChevronDown className="size-3 text-label-3" />
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-28">
                                        {[75, 90, 100, 115, 125].map((pct) => (
                                            <DropdownMenuItem
                                                key={pct}
                                                onSelect={() => setZoom(pct)}
                                                className="tabular-nums"
                                            >
                                                <span>{pct}%</span>
                                                {zoom === pct && <Check className="ml-auto text-primary" />}
                                            </DropdownMenuItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                            </div>
                        </div>
                    );

                    const zoomStyle = zoom !== 100 ? { zoom: `${zoom}%` } : undefined;

                    const dockExtraItems = (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setPropsOpen(true)}>
                                <SlidersHorizontal /><span>{__('Metadata & @Roles')}</span>
                            </DropdownMenuItem>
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
                            {canManageSop && (
                                <>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        className="whitespace-nowrap text-destructive focus:text-destructive"
                                        onSelect={() => setDeleteOpen(true)}
                                    >
                                        <Trash2 /><span>{__('Delete SOP')}</span>
                                    </DropdownMenuItem>
                                </>
                            )}
                        </>
                    );

                    return docMode === 'flow' ? (
                        <div className="relative flex min-h-0 flex-1 flex-col overflow-hidden">
                            {cornerControlsNode}
                            <div
                                className="chat-scroll relative min-h-0 flex-1 overflow-y-auto overflow-x-hidden"
                                data-testid="sop-flow-view"
                            >
                                <div className="mx-auto w-full max-w-[920px] px-4 pb-24 pt-4 sm:px-10 sm:pt-6" style={zoomStyle}>
                                    <div className="mb-6 grid gap-1">
                                        <span className="inline-flex items-center gap-1.5 text-xs font-medium text-label-3">
                                            <Workflow className="size-3.5 text-primary" />
                                            <span>{__('Operational flowchart')}</span>
                                        </span>
                                        <h1
                                            style={{ fontFamily: 'var(--font-editorial)' }}
                                            className="text-[32px] font-normal leading-[1.15] tracking-tight text-label-1 sm:text-[38px]"
                                        >
                                            {title || __('Untitled')}
                                        </h1>
                                    </div>

                                    {displayedMermaid ? (
                                        <div className="grid gap-4">
                                            <div className="rounded-2xl border border-stroke bg-surface p-5 shadow-2xs sm:p-6">
                                                <ChatMarkdown
                                                    text={displayedMermaid}
                                                    scope={`sop-flow-${sopId}-${shownVersion}-${editorRevision}`}
                                                />
                                            </div>
                                            {canEdit && !isReadingHistorical && (
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => {
                                                            editOpenedAtRef.current = Date.now();
                                                            setDocMode('edit');
                                                        }}
                                                        className="rounded-lg text-xs text-label-2 hover:text-label-1"
                                                    >
                                                        <ArrowLeft className="size-3.5" />
                                                        <span>{__('Back to document')}</span>
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={sendingChat}
                                                        onClick={() => {
                                                            setCommentsOpen(false);
                                                            setAiOpen(true);
                                                            sendInterviewMessage('Régénère et mets à jour le schéma de flux Mermaid pour qu’il reflète exactement les étapes actuelles du SOP.');
                                                        }}
                                                        data-testid="sop-flow-regenerate"
                                                        className="rounded-lg text-xs"
                                                    >
                                                        {sendingChat ? <Loader2 className="size-3.5 animate-spin" /> : <Sparkles className="size-3.5 text-primary" />}
                                                        <span>{__('Regenerate flowchart with AI')}</span>
                                                    </Button>
                                                </div>
                                            )}
                                        </div>
                                    ) : (
                                        <div className="grid place-items-center gap-3 rounded-2xl border border-dashed border-stroke bg-surface px-6 py-14 text-center">
                                            <span className="grid size-11 place-items-center rounded-xl bg-primary/[0.08] text-primary">
                                                <Workflow className="size-5" />
                                            </span>
                                            <div className="grid gap-1">
                                                <p className="text-sm font-medium text-label-1">{__('No flowchart yet for this process')}</p>
                                                <p className="max-w-md text-xs leading-relaxed text-label-3">
                                                    {__('Generate a clear visual Mermaid diagram automatically from the steps and validation rules of your SOP.')}
                                                </p>
                                            </div>
                                            {canEdit && !isReadingHistorical && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    disabled={sendingChat}
                                                    onClick={() => {
                                                        setCommentsOpen(false);
                                                        setAiOpen(true);
                                                        sendInterviewMessage('Génère un schéma de flux Mermaid clair qui représente les étapes et décisions clés de ce process SOP.');
                                                    }}
                                                    data-testid="sop-flow-generate"
                                                    className="mt-1 rounded-lg"
                                                >
                                                    {sendingChat ? <Loader2 className="size-4 animate-spin" /> : <Sparkles className="size-4" />}
                                                    <span>{__('Generate flowchart with AI')}</span>
                                                </Button>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    ) : docMode === 'edit' && canEdit && !isReadingHistorical ? (
                        <div className="flex min-h-0 flex-1 overflow-hidden">
                            {outlineRailNode}
                            <div className="relative flex min-h-0 min-w-0 flex-1 flex-col">
                                {cornerControlsNode}
                                {floatingCommentNode}
                                <Suspense fallback={<Loading />}>
                                    {slidesLayout ? (
                                        <div className="flex min-h-0 flex-1 flex-col">
                                            <div className="shrink-0 px-8">{docHeaderNode}</div>
                                            <SlidesEditor
                                                key={`${sopId}-${editorRevision}`}
                                                content={draftDocMd}
                                                onChange={handleEditorChange}
                                                renderEditor={({ key, slashItems: slideItems, ...props }) => (
                                                    <DocumentEditor
                                                        key={key}
                                                        {...props}
                                                        assist={sopAssist}
                                                        onComment={handleOpenCommentWithQuote}
                                                        comments={openComments}
                                                        onOpenComment={openCommentFromPage}
                                                        hideTopBar
                                                        autofocus="end"
                                                        scenario={false}
                                                        mention={mentionConfig}
                                                        slashItems={[...slideItems, ...sopSlashItems]}
                                                        placeholder={__('Write the slide, or type / for a block…')}
                                                    />
                                                )}
                                            />
                                        </div>
                                    ) : (
                                    <DocumentEditor
                                        key={`${sopId}-${editorRevision}`}
                                        content={draftDocMd}
                                        onChange={handleEditorChange}
                                        onSave={() => {
                                            clearTimeout(saveTimerRef.current);
                                            saveTimerRef.current = null;
                                            persistDraft({
                                                title: title.trim() || 'Nouveau process SOP',
                                                draft_markdown: draftMdRef.current,
                                            });
                                        }}
                                        assist={sopAssist}
                                        onComment={handleOpenCommentWithQuote}
                                        comments={openComments}
                                        onOpenComment={openCommentFromPage}
                                        hideTopBar
                                        dock={{
                                            onInsertImage: () => imageInputRef.current?.click(),
                                            onOpenComments: toggleCommentsPane,
                                            commentsOpen: showCommentsPanel,
                                            commentsCount: openCommentsCount,
                                            onToggleAi: toggleAiPane,
                                            aiOpen: showAiPanel,
                                            moreItems: dockExtraItems,
                                        }}
                                        scenario={false}
                                        mention={mentionConfig}
                                        slashItems={sopSlashItems}
                                        pageClassName="mx-auto w-full max-w-[920px]"
                                        pageStyle={zoomStyle}
                                        pageHeader={<div className="px-8 pt-4 sm:pt-6">{docHeaderNode}</div>}
                                        placeholder={__('Start typing, or press / for templates, AI or blocks…')}
                                    />
                                    )}
                                </Suspense>
                            </div>
                        </div>
                    ) : (
                        <div className="flex min-h-0 flex-1 overflow-hidden">
                            {outlineRailNode}
                            <div className="relative flex min-h-0 min-w-0 flex-1 flex-col">
                                {cornerControlsNode}
                                {floatingCommentNode}
                                <div
                                    className="chat-scroll relative min-h-0 flex-1 overflow-y-auto overflow-x-hidden"
                                    data-testid="sop-tiptap-surface"
                                >
                                    <div className="mx-auto w-full max-w-[920px] px-4 pb-24 pt-4 sm:px-8 sm:pt-6" style={zoomStyle}>
                                        {docHeaderNode}
                                        {slidesLayout ? (
                                            <Suspense fallback={<Loading />}>
                                                <div className="-mx-4 sm:-mx-8"><SlidesView content={displayedDocMd} /></div>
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
                                            className="pointer-events-auto inline-flex items-center gap-0.5 rounded-xl border border-stroke bg-surface/95 p-1 shadow-float backdrop-blur-md"
                                            data-testid="sop-read-dock"
                                        >
                                            <Tooltip label={__('Comments')} side="top">
                                                <button
                                                    type="button"
                                                    onClick={toggleCommentsPane}
                                                    className={cn(
                                                        'inline-flex h-8 min-w-8 items-center justify-center gap-1 rounded-lg px-2 text-xs font-medium text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1',
                                                        showCommentsPanel && 'bg-primary/12 text-primary',
                                                    )}
                                                >
                                                    <MessageSquare className="size-4" />
                                                    {openCommentsCount > 0 && <span className="tabular-nums">{openCommentsCount}</span>}
                                                </button>
                                            </Tooltip>
                                            {canEdit && (
                                                <button
                                                    type="button"
                                                    onClick={toggleAiPane}
                                                    className={cn(
                                                        'ml-0.5 inline-flex h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-xs font-medium transition-colors',
                                                        showAiPanel
                                                            ? 'bg-primary text-white hover:bg-primary/90'
                                                            : 'bg-fill-2 text-label-1 hover:bg-fill-3',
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
                    className="relative flex min-h-0 w-full shrink-0 flex-col border-l border-hairline bg-surface md:w-[min(42vw,460px)] md:min-w-[320px] md:max-w-[calc(100%-460px)]"
                    style={drawerWidth ? { width: `${drawerWidth}px` } : undefined}
                    data-testid="sop-interview-pane"
                >
                    <div
                        role="separator"
                        aria-orientation="vertical"
                        onPointerDown={startResize}
                        className="group absolute inset-y-0 -left-1 z-10 hidden w-2 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none md:flex"
                    >
                        <span className="h-full w-0.5 rounded-full bg-transparent transition-colors duration-150 group-hover:bg-stroke group-active:bg-primary/60 group-focus-visible:bg-primary/60" />
                    </div>

                    <ChatHeader
                        compact
                        bordered
                        left={(
                            <div className="flex min-w-0 items-center gap-1.5">
                                <Sparkles className="size-4 shrink-0 text-primary" aria-hidden />
                                <span className="truncate text-sm font-semibold text-label-1">{__('AI SOP Interviewer')}</span>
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
                                        isVoiceActiveHere && 'border-primary/40 bg-primary/[0.08] text-primary hover:bg-primary/15',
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
                                            className="inline-flex w-fit items-center gap-2 rounded-full border border-stroke bg-fill-1/80 px-3 py-1 text-xs font-medium text-label-2"
                                            data-testid="sop-streaming-focus"
                                        >
                                            <Loader2 className="size-3.5 animate-spin text-primary" />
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
                                            className="grid gap-2.5 rounded-xl border border-primary/30 bg-primary/[0.04] p-3.5"
                                        >
                                            <div className="flex items-start gap-2">
                                                <Sparkles className="mt-0.5 size-4 shrink-0 text-primary" />
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-xs font-semibold text-label-1">{pc.summary || pc.name}</p>
                                                    <p className="mt-0.5 text-[11px] text-label-3">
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
                    className="relative flex min-h-0 w-full shrink-0 flex-col border-l border-hairline bg-surface md:w-[320px]"
                    style={drawerWidth ? { width: `${drawerWidth}px` } : undefined}
                    data-testid="sop-comments-pane"
                >
                    <div
                        role="separator"
                        aria-orientation="vertical"
                        onPointerDown={startResize}
                        className="group absolute inset-y-0 -left-1 z-10 hidden w-2 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none md:flex"
                    >
                        <span className="h-full w-0.5 rounded-full bg-transparent transition-colors duration-150 group-hover:bg-stroke group-active:bg-primary/60 group-focus-visible:bg-primary/60" />
                    </div>

                    {/* Minimal 48px header: Title · filter dropdown (Ouverts / Résolus) · + · × */}
                    <div className="flex h-12 shrink-0 items-center justify-between gap-2 border-b border-hairline px-3.5">
                        <div className="flex min-w-0 items-center gap-2">
                            <span className="text-sm font-medium text-label-1">{__('Comments')}</span>
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger className="inline-flex h-6 items-center gap-1 rounded-md px-1.5 text-xs text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1">
                                    <span>{commentFilter === 'resolved' ? __('Resolved comments') : __('Open comments')}</span>
                                    <span className="tabular-nums text-label-3">({commentFilter === 'resolved' ? resolvedCommentsCount : openCommentsCount})</span>
                                    <ChevronDown className="size-3 text-label-3" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="w-40">
                                    <DropdownMenuItem onSelect={() => setCommentFilter('open')}>
                                        <span>{__('Open comments')} ({openCommentsCount})</span>
                                        {commentFilter === 'open' && <Check className="ml-auto text-primary" />}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => setCommentFilter('resolved')}>
                                        <span>{__('Resolved comments')} ({resolvedCommentsCount})</span>
                                        {commentFilter === 'resolved' && <Check className="ml-auto text-primary" />}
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
                                    className="grid size-7 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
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
                                    className="grid gap-2 rounded-xl border border-stroke bg-surface p-3 shadow-2xs"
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
                                        className="w-full resize-none rounded-lg border border-stroke bg-surface px-2.5 py-1.5 text-sm text-label-1 outline-none transition-colors placeholder:text-label-3 focus:border-primary"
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
                                <p className="px-2 py-8 text-center text-xs leading-relaxed text-label-3">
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
                                                'group grid gap-2 rounded-xl border border-stroke/80 bg-surface p-3 shadow-2xs transition-colors hover:border-stroke',
                                                focusedComment === String(c.id) && 'border-primary/70 ring-2 ring-primary/15 hover:border-primary/70',
                                            )}
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex min-w-0 items-center gap-2">
                                                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-fill-2 text-[10px] font-semibold text-label-1">
                                                        {initials}
                                                    </span>
                                                    <div className="min-w-0">
                                                        <p className="truncate text-xs font-medium text-label-1">{c.author_name}</p>
                                                        <p className="text-[10.5px] text-label-3">{formatDateTime(c.created_at)}</p>
                                                    </div>
                                                </div>
                                                <div className="flex shrink-0 items-center gap-0.5 opacity-70 transition-opacity group-hover:opacity-100">
                                                    <Tooltip label={c.resolved ? __('Reopen') : __('Resolve')} side="bottom">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleToggleResolve(c)}
                                                            data-testid={`sop-comment-resolve-${c.id}`}
                                                            className={cn(
                                                                'grid size-6 place-items-center rounded-md transition-colors',
                                                                c.resolved
                                                                    ? 'bg-success/15 text-success hover:bg-success/25'
                                                                    : 'text-label-3 hover:bg-fill-1 hover:text-success',
                                                            )}
                                                        >
                                                            <Check className="size-3.5" />
                                                        </button>
                                                    </Tooltip>
                                                    <Tooltip label={__('Delete')} side="bottom">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleDeleteComment(c.id)}
                                                            className="grid size-6 place-items-center rounded-md text-label-3 transition-colors hover:bg-fill-1 hover:text-destructive"
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </button>
                                                    </Tooltip>
                                                </div>
                                            </div>

                                            {c.quote && (
                                                <button
                                                    type="button"
                                                    onClick={() => showCommentedPassage(c.id)}
                                                    disabled={c.resolved}
                                                    className="line-clamp-2 border-l-2 border-primary/60 pl-2 text-left text-xs italic text-label-3 transition-colors enabled:hover:text-label-1"
                                                >
                                                    « {c.quote} »
                                                </button>
                                            )}

                                            <p className="whitespace-pre-wrap text-[13px] leading-relaxed text-label-1">{c.body}</p>

                                            {/* Threaded replies */}
                                            {Array.isArray(c.replies) && c.replies.length > 0 && (
                                                <div className="grid gap-2 border-t border-hairline pt-2">
                                                    {c.replies.map((r) => (
                                                        <div key={r.id} className="grid gap-0.5 pl-2">
                                                            <div className="flex items-center justify-between gap-2">
                                                                <span className="text-xs font-medium text-label-1">{r.author_name}</span>
                                                                <span className="text-[10px] text-label-3">{formatDateTime(r.created_at)}</span>
                                                            </div>
                                                            <p className="whitespace-pre-wrap text-xs leading-relaxed text-label-2">{r.body}</p>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}

                                            {/* Compact inline reply field */}
                                            {replyingTo === c.id ? (
                                                <form onSubmit={(e) => handleCreateComment(e, c.id)} className="grid gap-1.5 border-t border-hairline pt-2">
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
                                                    className="w-fit text-xs text-label-3 transition-colors hover:text-label-1"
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
                onSave={handleSaveProperties}
            />

            <ShareAccessDialog
                open={shareOpen}
                onOpenChange={setShareOpen}
                directory={directory}
                rules={sop.access_rules || []}
                learnerVisible={learnerVisible}
                pdfUrl={`${base}/sop/${sopId}/pdf`}
                markdown={displayedMarkdown}
                onSaveAccess={handleSaveAccess}
                onToggleLearner={async (checked) => {
                    setLearnerVisible(checked);
                    await persistDraft({ learner_visible: checked });
                }}
            />

            <PublishSopDialog
                open={publishOpen}
                onOpenChange={setPublishOpen}
                nextVersion={publishedVersion + 1}
                busy={publishing}
                onPublish={handlePublish}
            />

            <VersionDiffDialog
                open={historyOpen}
                onOpenChange={setHistoryOpen}
                versions={versions}
                currentDraft={draftMd}
                base={base}
                sopId={sopId}
                onRestore={handleRestore}
            />

            {presenting && slidesLayout && (
                <Suspense fallback={null}>
                    <Presenter slides={splitSlides(displayedDocMd)} onClose={() => setPresenting(false)} />
                </Suspense>
            )}
            <SaveTemplateDialog
                open={templateDialogOpen}
                onOpenChange={setTemplateDialogOpen}
                base={base}
                initialName={title && title !== 'Nouveau process SOP' ? title : ''}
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

const ARTIFACT_CREATION_TILES = () => [
    {
        id: 'blank',
        label: __('Blank document'),
        icon: FileText,
        tileBg: 'bg-sky-100/90 text-sky-700 hover:bg-sky-100 dark:bg-sky-500/15 dark:text-sky-300 dark:hover:bg-sky-500/20',
    },
    {
        id: 'operational',
        label: __('Operational SOP'),
        icon: Target,
        tileBg: 'bg-orange-100/85 text-orange-700 hover:bg-orange-100 dark:bg-orange-500/15 dark:text-orange-300 dark:hover:bg-orange-500/20',
    },
    {
        id: 'it_tool',
        label: __('IT procedure'),
        icon: Monitor,
        tileBg: 'bg-emerald-100/80 text-emerald-700 hover:bg-emerald-100 dark:bg-emerald-500/15 dark:text-emerald-300 dark:hover:bg-emerald-500/20',
    },
    {
        id: 'onboarding',
        label: __('Role onboarding'),
        icon: UserPlus,
        tileBg: 'bg-violet-100/80 text-violet-700 hover:bg-violet-100 dark:bg-violet-500/15 dark:text-violet-300 dark:hover:bg-violet-500/20',
    },
    {
        id: 'sales_support',
        label: __('Sales / Support'),
        icon: MessageSquare,
        tileBg: 'bg-rose-100/80 text-rose-700 hover:bg-rose-100 dark:bg-rose-500/15 dark:text-rose-300 dark:hover:bg-rose-500/20',
    },
];

function sopCoverWash(sop) {
    if (sop.published_version > 0) {
        return 'bg-sky-100/75 dark:bg-sky-950/35';
    }
    const tpl = sop.sop_meta?.template;
    if (tpl === 'operational') return 'bg-orange-100/55 dark:bg-orange-950/25';
    if (tpl === 'it_tool') return 'bg-emerald-100/55 dark:bg-emerald-950/25';
    if (tpl === 'onboarding') return 'bg-violet-100/55 dark:bg-violet-950/25';
    if (tpl === 'sales_support') return 'bg-rose-100/55 dark:bg-rose-950/25';
    return 'bg-fill-1/90 dark:bg-fill-2/45';
}

/**
 * Claude Artifacts–inspired SOP catalog (`/app/sops`):
 * - Calm serif H1 + sticky compact tab/toolbar bar (`Tous` / `Les vôtres` / `Partagés avec vous` + Search, Filter/Sort, Grid/List, `+`).
 * - Pastel creation tile strip ("Créer quelque chose de nouveau") launching blank or templated SOPs in one click.
 * - 3-column artifact cards featuring a two-sheet stacked paper live miniature preview + crisp 2-line footer + hover-only `⋯` actions.
 */
export function LearnerSopsPage() {
    const navigate = useNavigate();
    const { workspace } = useSession();
    const [creatingId, setCreatingId] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [tab, setTab] = useState('all'); // 'all' | 'mine' | 'shared'
    const [searchOpen, setSearchOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState('all'); // 'all' | 'published' | 'draft'
    const [sortBy, setSortBy] = useState('recent'); // 'recent' | 'title'
    const [viewMode, setViewMode] = useState('grid'); // 'grid' | 'list'
    const searchInputRef = useRef(null);
    const base = `/api/workspaces/${workspace.id}/knowledge`;

    const { data: list, error: listErr, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/learner/sops`).then((r) => r.data || []),
        `learner-sops-${workspace.id}`,
    );

    const { data: templatesData } = useResource(
        () => api('GET', `${base}/sop/templates`).then((r) => r.data || []).catch(() => []),
        `sop-templates-${workspace.id}`,
    );
    const customTemplates = useMemo(
        () => (templatesData || []).filter((t) => t.is_custom),
        [templatesData],
    );

    useEffect(() => {
        if (searchOpen) {
            searchInputRef.current?.focus();
        }
    }, [searchOpen]);

    const handleCreateProcess = async (templateId = 'blank') => {
        if (creatingId) return;
        setCreatingId(templateId);
        try {
            const created = await createBlankSop(base, { template: templateId });
            if (created?.id) {
                navigate(`/app/knowledge/sop/${created.id}`, { state: { openInterview: templateId === 'blank', from: '/app/sops' } });
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingId(null);
        }
    };

    const handleDeleteSop = async () => {
        if (!deleteTarget || deleting) return;
        setDeleting(true);
        try {
            await api('DELETE', `${base}/sop/${deleteTarget.id}`);
            toast.success(__('SOP deleted.'));
            setDeleteTarget(null);
            reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDeleting(false);
        }
    };

    const copyLink = (sopId) => {
        const url = `${window.location.origin}/app/knowledge/sop/${sopId}`;
        navigator.clipboard?.writeText(url).then(() => toast.success(__('Link copied.'))).catch(() => {});
    };

    const filtered = useMemo(() => {
        if (!Array.isArray(list)) return [];
        const q = query.trim().toLowerCase();
        return list
            .filter((s) => {
                if (tab === 'mine' && !s.is_mine) return false;
                if (tab === 'shared' && s.is_mine && !s.learner_visible) return false;
                if (statusFilter === 'published' && !(s.published_version > 0)) return false;
                if (statusFilter === 'draft' && s.published_version > 0) return false;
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
    }, [list, tab, statusFilter, query, sortBy]);

    if (listErr) return <LoadError error={listErr} retry={reload} />;
    if (!list) return <Loading />;

    const tiles = ARTIFACT_CREATION_TILES();
    const hasActiveFilter = statusFilter !== 'all' || sortBy !== 'recent';

    const renderCardMenu = (s, triggerClassName = '') => (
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
                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => navigate(`/app/knowledge/sop/${s.id}`, { state: { from: '/app/sops' } })}>
                    <Pencil /><span>{__('Open')}</span>
                </DropdownMenuItem>
                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => copyLink(s.id)}>
                    <Link2 /><span>{__('Copy link')}</span>
                </DropdownMenuItem>
                <DropdownMenuItem asChild className="whitespace-nowrap">
                    <a href={`${base}/sop/${s.id}/pdf`}>
                        <Download /><span>{__('Export SOP as PDF')}</span>
                    </a>
                </DropdownMenuItem>
                {s.my_access === 'manage' && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            className="whitespace-nowrap text-destructive focus:text-destructive"
                            onSelect={() => setDeleteTarget(s)}
                            data-testid={`sop-card-delete-${s.id}`}
                        >
                            <Trash2 /><span>{__('Delete')}</span>
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <div className="mx-auto grid w-full max-w-[1000px] gap-6 pb-10" data-testid="learner-sops-list">
            {/* Header + Claude Artifacts sticky sub-toolbar */}
            <div className="grid gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-label-1"
                >
                    {__('Internal processes (SOP)')}
                </h1>

                <div className="sticky top-0 z-20 -mx-1 flex flex-wrap items-center justify-between gap-2 bg-surface/95 px-1 py-1.5 backdrop-blur-sm">
                    {/* Left: compact tab pills (`Tous` · `Les vôtres` · `Partagés avec vous`) */}
                    <div role="tablist" aria-label={__('Filter SOPs')} className="flex items-center gap-1">
                        {[
                            { id: 'all', label: __('All') },
                            { id: 'mine', label: __('Yours') },
                            { id: 'shared', label: __('Shared with you') },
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
                                        'inline-flex h-7 items-center rounded-md px-2.5 text-[13px] font-medium transition-colors',
                                        active
                                            ? 'bg-fill-2 text-label-1'
                                            : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                                    )}
                                >
                                    {t.label}
                                </button>
                            );
                        })}
                    </div>

                    {/* Right: Claude Artifacts 4 ghost icon tools (Search, Filter/Sort, View toggle, + Create) */}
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
                                    placeholder={__('Search processes…')}
                                    aria-label={__('Search processes…')}
                                    data-testid="sops-search-input"
                                    className="h-7 w-48 pr-7 text-xs sm:w-64"
                                />
                                {query && (
                                    <button
                                        type="button"
                                        aria-label={__('Clear')}
                                        onClick={() => setQuery('')}
                                        className="absolute right-1.5 grid size-5 place-items-center rounded text-label-3 hover:text-label-1"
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
                            className={cn(searchOpen && 'bg-fill-2 text-label-1')}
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
                                    className={cn('relative', hasActiveFilter && 'bg-fill-2 text-label-1')}
                                >
                                    <SlidersHorizontal />
                                    {hasActiveFilter && (
                                        <span className="absolute right-1 top-1 size-1.5 rounded-full bg-primary" />
                                    )}
                                </IconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-52">
                                <DropdownMenuLabel>{__('Sort by')}</DropdownMenuLabel>
                                <DropdownMenuItem onSelect={() => setSortBy('recent')}>
                                    <span>{__('Most recent')}</span>
                                    {sortBy === 'recent' && <Check className="ml-auto text-primary" />}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => setSortBy('title')}>
                                    <span>{__('Title (A–Z)')}</span>
                                    {sortBy === 'title' && <Check className="ml-auto text-primary" />}
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel>{__('Status')}</DropdownMenuLabel>
                                {[
                                    { id: 'all', label: __('All') },
                                    { id: 'published', label: __('Published') },
                                    { id: 'draft', label: __('Drafts') },
                                ].map((st) => (
                                    <DropdownMenuItem key={st.id} onSelect={() => setStatusFilter(st.id)}>
                                        <span>{st.label}</span>
                                        {statusFilter === st.id && <Check className="ml-auto text-primary" />}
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

                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <IconButton
                                    size="xs"
                                    label={__('Add a process')}
                                    tooltip="bottom"
                                    disabled={Boolean(creatingId)}
                                    data-testid="sops-create-btn"
                                >
                                    {creatingId ? <Loader2 className="animate-spin" /> : <Plus />}
                                </IconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-56">
                                {tiles.map((t) => {
                                    const Icon = t.icon;
                                    return (
                                        <DropdownMenuItem key={t.id} onSelect={() => handleCreateProcess(t.id)}>
                                            <Icon /><span>{t.label}</span>
                                        </DropdownMenuItem>
                                    );
                                })}
                                {customTemplates.length > 0 && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuLabel>{__('Team templates')}</DropdownMenuLabel>
                                        {customTemplates.map((tpl) => (
                                            <DropdownMenuItem key={tpl.id} onSelect={() => handleCreateProcess(tpl.id)}>
                                                <LayoutTemplate />
                                                <span className="truncate">{tpl.name}</span>
                                            </DropdownMenuItem>
                                        ))}
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                </div>
            </div>

            {/* Claude Artifacts Pastel Creation Strip ("Créer quelque chose de nouveau") */}
            <section className="grid gap-2.5" aria-label={__('Create something new')}>
                <p className="text-xs font-medium text-label-3">{__('Create something new')}</p>
                <div className="no-scrollbar flex items-start gap-2.5 overflow-x-auto pb-1">
                    {tiles.map((t) => {
                        const Icon = t.icon;
                        const busy = creatingId === t.id;
                        return (
                            <button
                                key={t.id}
                                type="button"
                                disabled={Boolean(creatingId)}
                                onClick={() => handleCreateProcess(t.id)}
                                data-testid={`sops-tile-${t.id}`}
                                className="group flex w-[158px] shrink-0 flex-col gap-1.5 text-left focus-visible:outline-none disabled:opacity-60"
                            >
                                <span
                                    className={cn(
                                        'relative grid h-[84px] w-full place-items-center overflow-hidden rounded-xl transition-all duration-150 group-hover:scale-[1.015] group-active:scale-[0.98] group-focus-visible:ring-2 group-focus-visible:ring-primary',
                                        t.tileBg,
                                    )}
                                >
                                    {/* Subtle diagonal watermark texture echoing Claude Artifacts tiles */}
                                    <span
                                        aria-hidden="true"
                                        className="pointer-events-none absolute inset-0 opacity-[0.09]"
                                        style={{
                                            backgroundImage: 'radial-gradient(circle at 22% 28%, currentColor 1px, transparent 1px), radial-gradient(circle at 78% 74%, currentColor 1px, transparent 1px)',
                                            backgroundSize: '18px 18px',
                                        }}
                                    />
                                    {busy
                                        ? <Loader2 className="relative size-6 animate-spin" />
                                        : <Icon className="relative size-6 stroke-[1.75]" aria-hidden />}
                                </span>
                                <span className="px-0.5 text-[13px] font-medium leading-snug text-label-1">
                                    {t.label}
                                </span>
                            </button>
                        );
                    })}
                </div>
            </section>

            {/* Artifacts Grid or Compact List */}
            {filtered.length === 0 ? (
                <div className="rounded-xl border border-dashed border-stroke bg-surface p-12 text-center">
                    <ClipboardList className="mx-auto mb-3 size-7 text-label-3" />
                    <p className="text-sm font-medium text-label-1">
                        {query || hasActiveFilter || tab !== 'all'
                            ? __('No process matches your filters')
                            : __('No shared SOP processes yet')}
                    </p>
                    <p className="mt-1 text-xs text-label-3">
                        {query || hasActiveFilter || tab !== 'all'
                            ? __('Try clearing your search or switching tabs.')
                            : __('Pick a card above to create your first process, or wait for procedures shared with your team.')}
                    </p>
                    {(query || hasActiveFilter || tab !== 'all') ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="mt-4"
                            onClick={() => {
                                setQuery('');
                                setStatusFilter('all');
                                setSortBy('recent');
                                setTab('all');
                            }}
                        >
                            {__('Reset filters')}
                        </Button>
                    ) : (
                        <Button
                            type="button"
                            className="mt-4"
                            busy={Boolean(creatingId)}
                            onClick={() => handleCreateProcess('blank')}
                        >
                            {!creatingId && <Plus />}
                            {__('Add a process')}
                        </Button>
                    )}
                </div>
            ) : viewMode === 'list' ? (
                <div className="overflow-hidden rounded-xl border border-stroke bg-surface" data-testid="sops-list-view">
                    <ul className="divide-y divide-hairline">
                        {filtered.map((s) => (
                            <li
                                key={s.id}
                                data-testid={`sop-card-${s.id}`}
                                className="group relative flex h-[54px] items-center justify-between gap-3 px-4 transition-colors hover:bg-fill-1/60"
                            >
                                <div className="flex min-w-0 flex-1 items-center gap-3">
                                    <span className={cn('grid size-8 shrink-0 place-items-center rounded-lg', sopCoverWash(s))}>
                                        <FileText className="size-4 text-label-2" aria-hidden />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <Link
                                            to={`/app/knowledge/sop/${s.id}`}
                                            state={{ from: '/app/sops' }}
                                            className="block truncate text-[13.5px] font-medium text-label-1 after:absolute after:inset-0 focus-visible:outline-none"
                                        >
                                            {s.title}
                                        </Link>
                                        <div className="flex items-center gap-1.5 text-xs text-label-3">
                                            <span>{s.published_version > 0 ? `SOP v${s.published_version}` : __('Draft')}</span>
                                            {s.updated_at && (
                                                <>
                                                    <span className="size-[3px] rounded-full bg-label-3/60" />
                                                    <span>{formatRelativeTime(s.updated_at)}</span>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                </div>
                                <div className="relative z-10 flex shrink-0 items-center gap-1.5">
                                    {s.learner_visible && (
                                        <Tooltip label={__('Shared with organization')} side="top">
                                            <Globe className="size-3.5 text-label-3" aria-label={__('Shared with organization')} />
                                        </Tooltip>
                                    )}
                                    {renderCardMenu(s, 'text-label-3 opacity-60 transition-opacity hover:text-label-1 group-hover:opacity-100 data-[state=open]:opacity-100')}
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : (
                <div
                    role="list"
                    aria-label={__('Internal processes (SOP)')}
                    className="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3"
                    data-testid="sops-grid-view"
                >
                    {filtered.map((s) => {
                        const previewLines = Array.isArray(s.preview_lines) ? s.preview_lines : [];
                        const displayTitle = s.title && s.title !== 'Nouveau process SOP'
                            ? s.title
                            : (previewLines.length > 0 ? s.title : __('Untitled'));
                        return (
                            <article
                                key={s.id}
                                role="listitem"
                                data-testid={`sop-card-${s.id}`}
                                className="group relative flex flex-col overflow-hidden rounded-xl border border-stroke/90 bg-surface transition-all duration-150 hover:border-label-1/20 hover:shadow-[0_4px_20px_-8px_rgba(0,0,0,0.12)] active:scale-[0.99] dark:hover:border-white/20"
                            >
                                {/* Top Preview: Claude Artifacts two-sheet stacked paper miniature */}
                                <div className={cn('relative aspect-[2/1] w-full overflow-hidden', sopCoverWash(s))}>
                                    {/* Rotated back sheet */}
                                    <div
                                        aria-hidden="true"
                                        className="pointer-events-none absolute left-[13.5%] top-[12%] h-[96%] w-[75%] rotate-[2.2deg] rounded-lg border border-black/[0.06] bg-white/75 dark:border-white/[0.06] dark:bg-surface/75"
                                    />
                                    {/* Front editorial miniature document sheet */}
                                    <div
                                        aria-hidden="true"
                                        className="pointer-events-none absolute left-[11%] top-[19%] h-[92%] w-[78%] overflow-hidden rounded-t-lg border border-black/[0.08] bg-white px-3.5 pt-3 shadow-[0_1px_2px_rgba(0,0,0,0.04)] transition-transform duration-200 group-hover:-translate-y-0.5 dark:border-white/[0.09] dark:bg-surface"
                                    >
                                        <p
                                            style={{ fontFamily: 'var(--font-editorial)' }}
                                            className="line-clamp-2 text-[12px] font-normal leading-[1.25] tracking-[-0.01em] text-label-1"
                                        >
                                            {displayTitle}
                                        </p>
                                        {previewLines.length > 0 && (
                                            <>
                                                <p className="mt-1 text-[8px] text-label-3">
                                                    {s.published_version > 0 ? `v${s.published_version} · ` : ''}{formatShortDate(s.updated_at)}
                                                </p>
                                                <div className="mt-1.5 grid gap-1">
                                                    {previewLines.slice(0, 3).map((line, idx) => (
                                                        <p
                                                            key={idx}
                                                            className={cn(
                                                                'line-clamp-1 text-[9px] leading-[1.35]',
                                                                line.heading ? 'font-semibold text-label-1' : 'text-label-2',
                                                            )}
                                                        >
                                                            {decodeHtmlEntities(line.text)}
                                                        </p>
                                                    ))}
                                                </div>
                                            </>
                                        )}
                                    </div>

                                    {/* Floating hover-only `⋯` action button (Claude Artifacts top-right pattern) */}
                                    <div className="absolute right-2.5 top-2.5 z-10">
                                        {renderCardMenu(
                                            s,
                                            'border border-stroke/80 bg-surface/95 text-label-2 opacity-0 shadow-xs backdrop-blur-sm transition-opacity hover:bg-surface hover:text-label-1 group-hover:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100',
                                        )}
                                    </div>
                                </div>

                                {/* Bottom Footer: crisp 2-line Claude Artifact metadata */}
                                <div className="flex flex-col gap-0.5 border-t border-hairline bg-surface px-3.5 py-2.5">
                                    <h2 className="truncate text-[13.5px] font-medium leading-5 text-label-1">
                                        <Link
                                            to={`/app/knowledge/sop/${s.id}`}
                                            state={{ from: '/app/sops' }}
                                            className="after:absolute after:inset-0 focus-visible:outline-none"
                                        >
                                            {s.title}
                                        </Link>
                                    </h2>
                                    <div className="flex items-center gap-1.5 text-xs text-label-3">
                                        <span className="truncate">
                                            {s.published_version > 0 ? `SOP v${s.published_version}` : __('Draft')}
                                        </span>
                                        {s.updated_at && (
                                            <>
                                                <span className="size-[3px] shrink-0 rounded-full bg-label-3/60" aria-hidden />
                                                <span className="shrink-0">{formatRelativeTime(s.updated_at)}</span>
                                            </>
                                        )}
                                        {s.has_flowchart && (
                                            <Tooltip label={__('Flowchart')} side="top">
                                                <Workflow className="ml-0.5 size-3 shrink-0 text-label-3" aria-label={__('Flowchart')} />
                                            </Tooltip>
                                        )}
                                        {s.learner_visible && (
                                            <Tooltip label={__('Shared with organization')} side="top">
                                                <Globe className="ml-auto size-3.5 shrink-0 text-label-3" aria-label={__('Shared with organization')} />
                                            </Tooltip>
                                        )}
                                    </div>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}

            <DeleteSopDialog
                open={Boolean(deleteTarget)}
                onOpenChange={(v) => {
                    if (!v) setDeleteTarget(null);
                }}
                title={deleteTarget?.title}
                busy={deleting}
                onConfirm={handleDeleteSop}
            />
        </div>
    );
}
