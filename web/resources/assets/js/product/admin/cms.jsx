import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    ArrowUpRight,
    BookOpen,
    Check,
    Code2,
    Eye,
    FileText,
    Globe,
    Image as ImageIcon,
    LifeBuoy,
    Loader2,
    PanelRight,
    Pencil,
    Plus,
    RotateCcw,
    Save,
    Search,
    SlidersHorizontal,
    Sparkles,
    Trash2,
} from 'lucide-react';
import { toast } from 'sonner';
import { markdownToProductHtml } from '../../base/markdown';
import { ConfirmDialog, EmptyState, FormError, LoadError, Loading, PageHeader } from '../common';
import { cn, humanError, upload, useResource, useSubmit } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { Input, Label, NumberInput, Textarea } from '../ui/input';
import { Alert, Badge, Card, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';
import { adminApi } from './lib';

const DocumentEditor = lazy(() => import('../canvas/Canvas.jsx').then((m) => ({ default: m.DocumentEditor })));

const SECTIONS = [
    { key: 'all', label: 'Tous', icon: FileText },
    { key: 'aide', label: 'Centre d’aide', path: '/aide', icon: LifeBuoy },
    { key: 'guides', label: 'Guides', path: '/guides', icon: BookOpen },
    { key: 'nouveautes', label: 'Nouveautés', path: '/nouveautes', icon: Sparkles },
];

const SECTION_META = {
    aide: { label: 'Centre d’aide', path: '/aide', icon: LifeBuoy },
    guides: { label: 'Guide', path: '/guides', icon: BookOpen },
    nouveautes: { label: 'Nouveauté', path: '/nouveautes', icon: Sparkles },
};

const TEMPLATES = [
    {
        id: 'blank',
        name: 'Page libre',
        section: 'aide',
        subtitle: 'Démarrez sur une page vierge et rédigez librement ou avec l’assistant IA.',
        content: '',
    },
    {
        id: 'help_step',
        name: 'Article Centre d’aide (pas à pas)',
        section: 'aide',
        subtitle: 'Structure claire pour guider un utilisateur étape par étape.',
        content: `## Prérequis

- Disposer d’un compte administrateur ou créateur sur DemoBox.
- Vérifier que votre espace entreprise est actif.

## Étapes

1. Ouvrez le menu latéral et accédez à la section concernée.
2. Configurez les paramètres essentiels puis validez.
3. Vérifiez le résultat directement depuis votre espace.

> **Conseil** : ajoutez une capture d’écran avec \`/image\` ou le bouton **Image** pour illustrer chaque étape clé.

## Questions fréquentes

**Que faire si le bouton n’apparaît pas ?**  
Vérifiez votre rôle dans **Membres** (Propriétaire, Administrateur ou Créateur).`,
    },
    {
        id: 'guide',
        name: 'Guide pratique B2B',
        section: 'guides',
        subtitle: 'Article de fond méthodologique pour les responsables formation et opérations.',
        content: `## Pourquoi ce sujet compte

Expliquez en quelques lignes l’enjeu concret pour une PME ou ETI qui déploie un logiciel métier.

## La méthode en 3 étapes

### 1. Cadrer les procédures critiques
Identifiez les 5 opérations où vos équipes perdent le plus de temps ou font le plus d’erreurs.

### 2. Filmer et publier rapidement
Utilisez l’agent DemoBox pour transformer chaque procédure réelle en capsule courte, guide interactif et quiz.

### 3. Mesurer et maintenir à jour
Suivez l’avancement par équipe et planifiez vos recertifications à chaque mise à jour logicielle.

## À retenir

- Privilégiez des capsules de 2 à 4 minutes centrées sur une seule tâche.
- Associez toujours un guide écrit et un contrôle rapide de compréhension.`,
    },
    {
        id: 'release_note',
        name: 'Note de version / Nouveauté',
        section: 'nouveautes',
        subtitle: 'Annonce concise des nouveautés et améliorations de DemoBox.',
        content: `### Ce qui change

- **Nouvelle fonctionnalité** : décrivez le bénéfice direct pour les créateurs et apprenants.
- **Amélioration** : précisez ce qui devient plus rapide ou plus simple.

### Comment l’activer

Disponible dès maintenant dans votre espace DemoBox, sans manipulation supplémentaire.`,
    },
];

const AI_PRESETS = [
    { label: 'Rédiger un article complet', prompt: 'Rédige une version complète, claire, structurée et prête à publier de cet article à partir du titre et de la description.' },
    { label: 'Structurer en étapes numérotées', prompt: 'Réorganise l’article en étapes numérotées très claires avec prérequis, actions concrètes et vérifications.' },
    { label: 'Enrichir & optimiser SEO', prompt: 'Enrichis le contenu pour qu’il réponde aux vraies questions des lecteurs, améliore les sous-titres et la lisibilité SEO.' },
    { label: 'Ajouter une FAQ', prompt: 'Conserve tout le contenu existant et ajoute en fin d’article une section ## Questions fréquentes avec 3 à 4 réponses concrètes.' },
    { label: 'Ajouter un schéma Mermaid', prompt: 'Conserve tout le contenu existant et ajoute un schéma de flux clair en bloc ```mermaid flowchart TD illustrant le parcours décrit.' },
];

const slugify = (input) => String(input || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 140) || 'article';

function NewArticleDialog({ open, onOpenChange, defaultSection, onCreated }) {
    const [section, setSection] = useState(defaultSection === 'all' ? 'aide' : defaultSection);
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [templateId, setTemplateId] = useState('help_step');

    useEffect(() => {
        if (open) {
            const sec = defaultSection === 'all' ? 'aide' : defaultSection;
            setSection(sec);
            setTitle('');
            setDescription('');
            setTemplateId(sec === 'guides' ? 'guide' : sec === 'nouveautes' ? 'release_note' : 'help_step');
        }
    }, [open, defaultSection]);

    const submission = useSubmit(async () => {
        const tpl = TEMPLATES.find((t) => t.id === templateId);
        const created = await adminApi('POST', '/cms/articles', {
            section,
            title: title.trim() || 'Nouvel article',
            description: description.trim(),
            content: tpl?.content || '',
            status: 'draft',
        });
        toast.success('Article créé en brouillon.');
        onOpenChange(false);
        onCreated(created.data);
    });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title="Nouvel article CMS" className="max-w-xl">
                <form className="grid gap-4" onSubmit={submission.submit}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-new-section">Section du site</Label>
                            <Select
                                id="cms-new-section"
                                value={section}
                                onValueChange={setSection}
                                options={[
                                    { value: 'aide', label: 'Centre d’aide (/aide)' },
                                    { value: 'guides', label: 'Guides (/guides)' },
                                    { value: 'nouveautes', label: 'Nouveautés (/nouveautes)' },
                                ]}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-new-title">Titre</Label>
                            <Input
                                id="cms-new-title"
                                required
                                maxLength={240}
                                value={title}
                                onChange={(e) => setTitle(e.target.value)}
                                placeholder="Ex. Déployer DemoBox sur un premier logiciel"
                            />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="cms-new-desc">Extrait / méta-description (optionnel)</Label>
                        <Input
                            id="cms-new-desc"
                            maxLength={500}
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder="Une phrase claire affichée sur la liste et dans les résultats Google."
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>Gabarit de départ</Label>
                        <div className="grid gap-2 sm:grid-cols-2">
                            {TEMPLATES.map((tpl) => {
                                const selected = templateId === tpl.id;
                                return (
                                    <button
                                        key={tpl.id}
                                        type="button"
                                        onClick={() => setTemplateId(tpl.id)}
                                        className={cn(
                                            'grid gap-1 rounded-lg border p-3 text-left transition-colors',
                                            selected ? 'border-primary bg-primary/8' : 'border-hairline hover:border-stroke hover:bg-fill-1',
                                        )}
                                    >
                                        <span className="text-sm font-medium text-label-1">{tpl.name}</span>
                                        <span className="text-xs leading-relaxed text-label-3">{tpl.subtitle}</span>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    <div className="flex justify-end gap-2 pt-2">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Annuler</Button>
                        <Button type="submit" busy={submission.busy}>Créer et ouvrir l’éditeur</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** CMS articles directory (`/admin/cms`): Help Centre, Guides & What's New. */
export function CmsList() {
    const navigate = useNavigate();
    const [section, setSection] = useState('all');
    const [status, setStatus] = useState('all');
    const [query, setQuery] = useState('');
    const [createOpen, setCreateOpen] = useState(false);
    const [busyId, setBusyId] = useState(null);

    const qs = useMemo(() => {
        const p = new URLSearchParams();
        if (section !== 'all') p.set('section', section);
        if (status !== 'all') p.set('status', status);
        if (query.trim()) p.set('q', query.trim());
        const s = p.toString();
        return s ? `?${s}` : '';
    }, [section, status, query]);

    const { data, error, loading, reload } = useResource(() => adminApi('GET', `/cms/articles${qs}`), qs);
    const items = data?.items ?? [];
    const counts = data?.counts ?? { all: 0, aide: 0, guides: 0, nouveautes: 0 };

    const togglePublish = async (item) => {
        setBusyId(item.id);
        try {
            const next = item.status === 'published' ? 'draft' : 'published';
            await adminApi('PATCH', `/cms/articles/${item.id}`, { status: next });
            toast.success(next === 'published' ? 'Article publié sur le site vitrine.' : 'Article repassé en brouillon.');
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusyId(null);
        }
    };

    const move = async (index, delta) => {
        if (section === 'all') return;
        const target = index + delta;
        if (target < 0 || target >= items.length) return;
        const next = [...items];
        const [moved] = next.splice(index, 1);
        next.splice(target, 0, moved);
        try {
            await adminApi('POST', '/cms/articles/reorder', { section, ids: next.map((i) => i.id) });
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const removeArticle = async (item) => {
        await adminApi('DELETE', `/cms/articles/${item.id}`);
        toast.success('Article supprimé.');
        await reload();
    };

    return (
        <>
            <PageHeader
                title="CMS Site vitrine"
                description="Rédigez, illustrez et publiez le Centre d’aide (/aide), les Guides (/guides) et les Nouveautés (/nouveautes) avec l’éditeur avancé."
                actions={(
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline" size="sm">
                            <a href="/aide" target="_blank" rel="noreferrer">
                                <Globe aria-hidden />Voir le site<ArrowUpRight aria-hidden />
                            </a>
                        </Button>
                        <Button size="sm" onClick={() => setCreateOpen(true)}>
                            <Plus aria-hidden />Nouvel article
                        </Button>
                    </div>
                )}
            />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Sections du CMS">
                    {SECTIONS.map(({ key, label, icon: Icon }) => {
                        const active = section === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                onClick={() => setSection(key)}
                                className={cn(
                                    'inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm font-medium transition-colors',
                                    active
                                        ? 'border-primary bg-primary/10 text-label-1'
                                        : 'border-hairline bg-surface text-label-2 hover:text-label-1',
                                )}
                            >
                                <Icon className="size-4" aria-hidden />
                                {label}
                                <span className="rounded-full bg-fill-2 px-1.5 py-0.5 text-xs tabular-nums text-label-2">{counts[key] ?? 0}</span>
                            </button>
                        );
                    })}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative w-56">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                        <Input
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Rechercher un article…"
                            className="pl-8"
                            aria-label="Rechercher un article"
                        />
                    </div>
                    <Select
                        aria-label="Filtrer par statut"
                        value={status}
                        onValueChange={setStatus}
                        options={[
                            { value: 'all', label: 'Tous les statuts' },
                            { value: 'published', label: 'Publiés' },
                            { value: 'draft', label: 'Brouillons' },
                        ]}
                    />
                </div>
            </div>

            {loading && !data && <Loading rows={5} />}
            {error && !data && <LoadError error={error} retry={reload} />}
            {data && items.length === 0 && (
                <EmptyState
                    icon={FileText}
                    title="Aucun article trouvé"
                    action={<Button onClick={() => setCreateOpen(true)}><Plus aria-hidden />Créer un article</Button>}
                >
                    Créez un premier guide ou article d’aide pour alimenter votre site vitrine.
                </EmptyState>
            )}

            {data && items.length > 0 && (
                <Card className="overflow-hidden">
                    <ul className="divide-y divide-border">
                        {items.map((item, idx) => {
                            const meta = SECTION_META[item.section] || SECTION_META.aide;
                            const Icon = meta.icon;
                            const published = item.status === 'published';
                            return (
                                <li key={item.id} className="flex flex-wrap items-center gap-3 px-4 py-3.5 hover:bg-fill-1/60 sm:flex-nowrap">
                                    {section === 'aide' && (
                                        <div className="flex flex-col gap-0.5">
                                            <IconButton size="xs" label="Monter" disabled={idx === 0} onClick={() => move(idx, -1)}><ArrowUp /></IconButton>
                                            <IconButton size="xs" label="Descendre" disabled={idx === items.length - 1} onClick={() => move(idx, 1)}><ArrowDown /></IconButton>
                                        </div>
                                    )}
                                    <Link to={`/admin/cms/${item.id}`} className="flex min-w-0 flex-1 items-start gap-3">
                                        <span className="mt-0.5 grid size-9 shrink-0 place-items-center rounded-md bg-fill-2 text-label-2">
                                            <Icon className="size-4" aria-hidden />
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="flex flex-wrap items-center gap-2">
                                                <span className="truncate text-sm font-semibold text-label-1">{item.title}</span>
                                                <Badge variant="outline">{meta.label}</Badge>
                                                <Badge variant={published ? 'success' : 'outline'}>{published ? 'Publié' : 'Brouillon'}</Badge>
                                            </span>
                                            {item.description && (
                                                <span className="mt-0.5 block truncate text-xs text-label-2">{item.description}</span>
                                            )}
                                            <span className="mt-1 block font-mono text-[11px] text-label-3">
                                                {item.public_path} {item.published_date ? `· ${item.published_date}` : ''}
                                            </span>
                                        </span>
                                    </Link>
                                    <div className="flex shrink-0 items-center gap-1.5">
                                        <Button
                                            size="xs"
                                            variant="outline"
                                            busy={busyId === item.id}
                                            onClick={() => togglePublish(item)}
                                        >
                                            {published ? 'Dépublier' : 'Publier'}
                                        </Button>
                                        {published && (
                                            <IconButton size="sm" label="Voir sur le site" onClick={() => window.open(item.public_path, '_blank', 'noopener,noreferrer')}>
                                                <ArrowUpRight />
                                            </IconButton>
                                        )}
                                        <IconButton size="sm" label="Éditer" onClick={() => navigate(`/admin/cms/${item.id}`)}>
                                            <Pencil />
                                        </IconButton>
                                        <ConfirmDialog
                                            trigger={<IconButton size="sm" label="Supprimer"><Trash2 /></IconButton>}
                                            title="Supprimer cet article ?"
                                            description={`« ${item.title} » sera retiré définitivement du CMS et du site vitrine.`}
                                            confirm="Supprimer"
                                            destructive
                                            onConfirm={() => removeArticle(item)}
                                        />
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            )}

            <NewArticleDialog
                open={createOpen}
                onOpenChange={setCreateOpen}
                defaultSection={section}
                onCreated={(article) => navigate(`/admin/cms/${article.id}`)}
            />
        </>
    );
}

/**
 * Advanced CMS Article Editor (`/admin/cms/:id`), powered by SOP Studio's rich `DocumentEditor`
 * (TipTap WYSIWYG + slash commands + inline AI rewrite + Mermaid + image uploads + live showcase preview + AI drafting drawer).
 */
export function CmsEditor() {
    const { id } = useParams();
    const navigate = useNavigate();
    const { data, error, loading, reload } = useResource(() => adminApi('GET', `/cms/articles/${id}`), id);
    const article = data?.data;

    const [form, setForm] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [viewMode, setViewMode] = useState('visual'); // 'visual' | 'preview' | 'markdown'
    const [sideTab, setSideTab] = useState('meta'); // 'meta' | 'ai' | null
    const [editorKey, setEditorKey] = useState(0);
    const [aiPrompt, setAiPrompt] = useState('');
    const [aiBusy, setAiBusy] = useState(false);
    const [previousContent, setPreviousContent] = useState(null);
    const [uploadingImage, setUploadingImage] = useState(false);
    const fileInputRef = useRef(null);
    const pendingEditorRef = useRef(null);

    useEffect(() => {
        if (article && (!form || form.id !== article.id)) {
            setForm({
                id: article.id,
                section: article.section,
                slug: article.slug,
                title: article.title,
                description: article.description,
                content: article.content || '',
                status: article.status,
                sort_order: String(article.sort_order ?? 100),
                published_date: article.published_date || '',
                public_path: article.public_path,
            });
            setDirty(false);
            setEditorKey((k) => k + 1);
        }
    }, [article]);

    const patchField = useCallback((key, value) => {
        setForm((now) => (now ? { ...now, [key]: value } : now));
        setDirty(true);
    }, []);

    const saveSubmission = useSubmit(async (overrideStatus) => {
        if (!form) return;
        const targetStatus = typeof overrideStatus === 'string' ? overrideStatus : form.status;
        const res = await adminApi('PATCH', `/cms/articles/${form.id}`, {
            section: form.section,
            slug: form.slug,
            title: form.title,
            description: form.description,
            content: form.content,
            status: targetStatus,
            sort_order: Number(form.sort_order) || 100,
            published_date: form.published_date,
        });
        const saved = res.data;
        setForm((now) => ({
            ...now,
            slug: saved.slug,
            status: saved.status,
            public_path: saved.public_path,
            published_date: saved.published_date,
            sort_order: String(saved.sort_order ?? 100),
        }));
        setDirty(false);
        toast.success(
            typeof overrideStatus === 'string'
                ? (targetStatus === 'published' ? 'Article publié sur le site vitrine !' : 'Article repassé en brouillon.')
                : 'Modifications enregistrées.',
        );
    });

    const handleInlineAssist = useCallback(async (body, onText) => {
        if (!form) return;
        const res = await adminApi('POST', `/cms/articles/${form.id}/assist`, {
            mode: 'selection',
            action: body.action || 'improve',
            selection: body.text || body.selection || '',
            instruction: body.instruction || '',
            language: body.language || 'français',
        });
        if (res?.text) {
            onText(res.text);
        }
    }, [form?.id]);

    const runDocumentAi = async (instructionText) => {
        const clean = (instructionText || aiPrompt).trim();
        if (!clean || !form || aiBusy) return;
        setAiBusy(true);
        try {
            const res = await adminApi('POST', `/cms/articles/${form.id}/assist`, {
                mode: 'document',
                instruction: clean,
                title: form.title,
                description: form.description,
                content: form.content,
            });
            if (res?.text) {
                setPreviousContent(form.content);
                setForm((now) => ({ ...now, content: res.text }));
                setDirty(true);
                setEditorKey((k) => k + 1);
                setAiPrompt('');
                toast.success('Contenu généré dans l’éditeur. Pensez à enregistrer.');
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setAiBusy(false);
        }
    };

    const triggerImageUpload = useCallback((editorInstance = null) => {
        pendingEditorRef.current = editorInstance;
        fileInputRef.current?.click();
    }, []);

    const onImageSelected = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file || !form) return;
        setUploadingImage(true);
        try {
            const fd = new FormData();
            fd.append('file', file);
            const res = await upload('/admin/api/cms/upload', fd);
            const alt = file.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').trim() || 'Illustration';
            if (pendingEditorRef.current) {
                pendingEditorRef.current.chain().focus().setImage({ src: res.url, alt }).run();
                pendingEditorRef.current = null;
            } else {
                const snippet = `\n\n![${alt}](${res.url})\n`;
                setForm((now) => ({ ...now, content: `${now.content || ''}${snippet}` }));
                setEditorKey((k) => k + 1);
            }
            setDirty(true);
            toast.success('Image insérée dans l’article.');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setUploadingImage(false);
        }
    };

    const slashItems = useMemo(() => [
        {
            key: 'cms-image',
            group: 'CMS',
            label: 'Image (téléverser)',
            description: 'Insérer une capture ou illustration depuis votre ordinateur',
            icon: ImageIcon,
            run: (ed, range) => {
                if (range) ed.chain().focus().deleteRange(range).run();
                triggerImageUpload(ed);
            },
        },
        {
            key: 'cms-ai',
            group: 'CMS',
            label: 'Rédiger avec l’IA',
            description: 'Ouvrir l’assistant IA rédactionnel pour générer ou enrichir l’article',
            icon: Sparkles,
            accent: true,
            run: (ed, range) => {
                if (range) ed.chain().focus().deleteRange(range).run();
                setSideTab('ai');
            },
        },
    ], [triggerImageUpload]);

    const handleDelete = async () => {
        if (!form) return;
        try {
            await adminApi('DELETE', `/cms/articles/${form.id}`);
            toast.success('Article supprimé.');
            navigate('/admin/cms');
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    if (loading && !form) return <Loading rows={6} />;
    if (error && !form) return <LoadError error={error} retry={reload} />;
    if (!form) return null;

    const published = form.status === 'published';
    const previewPath = form.section === 'nouveautes'
        ? `/nouveautes#${form.slug}`
        : `/${form.section}/${form.slug}`;

    return (
        <div className="grid gap-4">
            <input
                ref={fileInputRef}
                type="file"
                accept="image/png,image/jpeg,image/webp,image/gif"
                className="sr-only"
                onChange={onImageSelected}
            />

            {/* Top Studio Toolbar */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline pb-3">
                <div className="flex flex-wrap items-center gap-2">
                    <Link to="/admin/cms" className={badgeLink}>
                        <ArrowLeft className="size-4" aria-hidden />CMS
                    </Link>
                    <Badge variant={published ? 'success' : 'outline'}>
                        {published ? 'Publié' : 'Brouillon'}
                    </Badge>
                    {dirty && <span className="text-xs text-warning">Modifications non enregistrées</span>}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="inline-flex rounded-lg border border-hairline bg-fill-1 p-0.5 text-xs">
                        {[
                            { id: 'visual', label: 'Éditeur', icon: Pencil },
                            { id: 'preview', label: 'Aperçu vitrine', icon: Eye },
                            { id: 'markdown', label: 'Markdown', icon: Code2 },
                        ].map(({ id: m, label, icon: Icon }) => (
                            <button
                                key={m}
                                type="button"
                                onClick={() => {
                                    if (m === 'visual' && viewMode === 'markdown') {
                                        setEditorKey((k) => k + 1);
                                    }
                                    setViewMode(m);
                                }}
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 font-medium transition-colors',
                                    viewMode === m ? 'bg-surface text-label-1 shadow-xs' : 'text-label-3 hover:text-label-1',
                                )}
                            >
                                <Icon className="size-3.5" aria-hidden />
                                {label}
                            </button>
                        ))}
                    </div>

                    <Button type="button" variant="outline" size="sm" busy={uploadingImage} onClick={() => triggerImageUpload(null)}>
                        <ImageIcon aria-hidden />Image
                    </Button>

                    <Button
                        type="button"
                        variant={sideTab === 'ai' ? 'secondary' : 'outline'}
                        size="sm"
                        onClick={() => setSideTab((t) => (t === 'ai' ? null : 'ai'))}
                    >
                        <Sparkles aria-hidden />Assistant IA
                    </Button>

                    <Button
                        type="button"
                        variant={sideTab === 'meta' ? 'secondary' : 'outline'}
                        size="sm"
                        onClick={() => setSideTab((t) => (t === 'meta' ? null : 'meta'))}
                    >
                        <SlidersHorizontal aria-hidden />SEO
                    </Button>

                    {published && (
                        <Button asChild variant="outline" size="sm">
                            <a href={previewPath} target="_blank" rel="noreferrer">
                                Voir<ArrowUpRight aria-hidden />
                            </a>
                        </Button>
                    )}

                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        busy={saveSubmission.busy}
                        onClick={() => saveSubmission.submit(published ? 'draft' : 'published')}
                    >
                        {published ? 'Dépublier' : 'Publier'}
                    </Button>

                    <Button
                        type="button"
                        size="sm"
                        busy={saveSubmission.busy}
                        onClick={() => saveSubmission.submit()}
                    >
                        <Save aria-hidden />Enregistrer
                    </Button>
                </div>
            </div>

            <FormError submission={saveSubmission} />

            {/* Editor + Side Drawer Grid */}
            <div className={cn('grid gap-5', sideTab ? 'lg:grid-cols-[minmax(0,1fr)_340px]' : 'grid-cols-1')}>
                <Card className="min-w-0 overflow-hidden">
                    {viewMode === 'visual' && (
                        <Suspense fallback={<div className="p-6"><Loading rows={6} /></div>}>
                            <DocumentEditor
                                key={`${form.id}-${editorKey}`}
                                content={form.content}
                                onChange={(md) => patchField('content', md)}
                                onSave={() => saveSubmission.submit()}
                                assist={handleInlineAssist}
                                slashItems={slashItems}
                                autofocus={false}
                                placeholder="Rédigez votre article, ou tapez / pour insérer un bloc (titre, liste, tableau, schéma Mermaid, image)…"
                                pageHeader={(
                                    <div className="border-b border-hairline px-8 pt-6 pb-5">
                                        <p className="mb-2 font-mono text-xs uppercase tracking-wider text-primary">
                                            {SECTION_META[form.section]?.label || 'CMS'} · {previewPath}
                                        </p>
                                        <input
                                            type="text"
                                            value={form.title}
                                            onChange={(e) => patchField('title', e.target.value)}
                                            placeholder="Titre de l’article…"
                                            className="w-full bg-transparent font-editorial text-2xl font-medium tracking-tight text-label-1 outline-none placeholder:text-label-4 sm:text-3xl"
                                            aria-label="Titre de l’article"
                                        />
                                        <input
                                            type="text"
                                            value={form.description}
                                            onChange={(e) => patchField('description', e.target.value)}
                                            placeholder="Courte description affichée sur la page de liste et dans Google…"
                                            className="mt-2 w-full bg-transparent text-sm text-label-2 outline-none placeholder:text-label-4"
                                            aria-label="Description courte"
                                        />
                                    </div>
                                )}
                            />
                        </Suspense>
                    )}

                    {viewMode === 'preview' && (
                        <div className="mx-auto max-w-3xl px-6 py-8 sm:px-10">
                            <p className="font-mono text-xs uppercase tracking-wider text-primary">
                                {SECTION_META[form.section]?.label} {form.published_date ? `· ${form.published_date}` : ''}
                            </p>
                            <h1 className="mt-2 font-editorial text-3xl font-medium tracking-tight text-label-1 sm:text-4xl">
                                {form.title || 'Sans titre'}
                            </h1>
                            {form.description && (
                                <p className="mt-3 text-base leading-7 text-label-2">{form.description}</p>
                            )}
                            <hr className="my-6 border-hairline" />
                            {/* eslint-disable-next-line react/no-danger */}
                            <div
                                className="prose-thread min-w-0 break-words text-sm leading-relaxed sm:text-base"
                                dangerouslySetInnerHTML={{ __html: markdownToProductHtml(form.content || '') }}
                            />
                        </div>
                    )}

                    {viewMode === 'markdown' && (
                        <div className="grid gap-3 p-5">
                            <Label htmlFor="cms-raw-md">Source Markdown</Label>
                            <Textarea
                                id="cms-raw-md"
                                rows={24}
                                value={form.content}
                                onChange={(e) => patchField('content', e.target.value)}
                                className="font-mono text-xs leading-6"
                            />
                        </div>
                    )}
                </Card>

                {/* Side Panel: SEO / Metadata OR AI Editorial Assistant */}
                {sideTab === 'meta' && (
                    <Card className="grid h-fit gap-4 p-5">
                        <div className="flex items-center justify-between">
                            <h2 className="text-sm font-semibold">Métadonnées & SEO</h2>
                            <IconButton size="xs" label="Fermer le panneau" onClick={() => setSideTab(null)}><PanelRight /></IconButton>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-meta-section">Section</Label>
                            <Select
                                id="cms-meta-section"
                                value={form.section}
                                onValueChange={(val) => patchField('section', val)}
                                options={[
                                    { value: 'aide', label: 'Centre d’aide (/aide)' },
                                    { value: 'guides', label: 'Guides (/guides)' },
                                    { value: 'nouveautes', label: 'Nouveautés (/nouveautes)' },
                                ]}
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <div className="flex items-center justify-between">
                                <Label htmlFor="cms-meta-slug">Slug URL</Label>
                                <button
                                    type="button"
                                    className="text-xs text-primary hover:underline"
                                    onClick={() => patchField('slug', slugify(form.title))}
                                >
                                    Depuis le titre
                                </button>
                            </div>
                            <Input
                                id="cms-meta-slug"
                                value={form.slug}
                                onChange={(e) => patchField('slug', e.target.value)}
                                className="font-mono text-xs"
                            />
                            <p className="truncate font-mono text-[11px] text-label-3">{previewPath}</p>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-meta-desc">Méta-description ({form.description.length}/500)</Label>
                            <Textarea
                                id="cms-meta-desc"
                                rows={3}
                                maxLength={500}
                                value={form.description}
                                onChange={(e) => patchField('description', e.target.value)}
                            />
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="cms-meta-date">Date</Label>
                                <Input
                                    id="cms-meta-date"
                                    type="date"
                                    value={form.published_date}
                                    onChange={(e) => patchField('published_date', e.target.value)}
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="cms-meta-order">Ordre</Label>
                                <NumberInput
                                    id="cms-meta-order"
                                    min={1}
                                    max={9999}
                                    value={form.sort_order}
                                    onChange={(e) => patchField('sort_order', e.target.value)}
                                />
                            </div>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-meta-status">Statut de publication</Label>
                            <Select
                                id="cms-meta-status"
                                value={form.status}
                                onValueChange={(val) => patchField('status', val)}
                                options={[
                                    { value: 'draft', label: 'Brouillon (invisible sur le site)' },
                                    { value: 'published', label: 'Publié (visible sur la vitrine)' },
                                ]}
                            />
                        </div>

                        <div className="border-t border-hairline pt-4">
                            <ConfirmDialog
                                trigger={(
                                    <Button type="button" variant="outline" size="sm" className="w-full text-destructive">
                                        <Trash2 aria-hidden />Supprimer l’article
                                    </Button>
                                )}
                                title="Supprimer cet article ?"
                                description={`« ${form.title} » sera retiré définitivement du CMS et du site vitrine.`}
                                confirm="Supprimer"
                                destructive
                                onConfirm={handleDelete}
                            />
                        </div>
                    </Card>
                )}

                {sideTab === 'ai' && (
                    <Card className="grid h-fit gap-4 p-5">
                        <div className="flex items-center justify-between">
                            <h2 className="flex items-center gap-2 text-sm font-semibold">
                                <Sparkles className="size-4 text-primary" aria-hidden />
                                Assistant rédactionnel IA
                            </h2>
                            <IconButton size="xs" label="Fermer le panneau" onClick={() => setSideTab(null)}><PanelRight /></IconButton>
                        </div>

                        <p className="text-xs leading-relaxed text-label-2">
                            Générez un article complet, restructurez en étapes ou enrichissez le contenu. Vous pouvez aussi sélectionner un passage dans l’éditeur pour le réécrire en direct.
                        </p>

                        <div className="grid gap-1.5">
                            {AI_PRESETS.map((preset) => (
                                <button
                                    key={preset.label}
                                    type="button"
                                    disabled={aiBusy}
                                    onClick={() => runDocumentAi(preset.prompt)}
                                    className="flex items-center justify-between gap-2 rounded-lg border border-hairline px-3 py-2 text-left text-xs font-medium text-label-1 transition-colors hover:border-primary/40 hover:bg-fill-1 disabled:opacity-50"
                                >
                                    <span>{preset.label}</span>
                                    <Sparkles className="size-3.5 shrink-0 text-primary" aria-hidden />
                                </button>
                            ))}
                        </div>

                        <div className="grid gap-2 border-t border-hairline pt-3">
                            <Label htmlFor="cms-ai-custom">Instruction personnalisée</Label>
                            <Textarea
                                id="cms-ai-custom"
                                rows={3}
                                value={aiPrompt}
                                onChange={(e) => setAiPrompt(e.target.value)}
                                placeholder="Ex. Ajoute un exemple concret sur Sage Comptabilité avec 4 étapes…"
                            />
                            <Button
                                type="button"
                                size="sm"
                                busy={aiBusy}
                                disabled={!aiPrompt.trim() || aiBusy}
                                onClick={() => runDocumentAi(aiPrompt)}
                            >
                                {aiBusy ? <Loader2 className="animate-spin" aria-hidden /> : <Sparkles aria-hidden />}
                                Appliquer à l’article
                            </Button>
                        </div>

                        {previousContent !== null && (
                            <Alert>
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-xs">Version précédente conservée</span>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        onClick={() => {
                                            setForm((now) => ({ ...now, content: previousContent }));
                                            setPreviousContent(null);
                                            setEditorKey((k) => k + 1);
                                            toast.success('Version précédente restaurée.');
                                        }}
                                    >
                                        <RotateCcw aria-hidden />Annuler l’IA
                                    </Button>
                                </div>
                            </Alert>
                        )}
                    </Card>
                )}
            </div>
        </div>
    );
}
