import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { IconArrowDown as ArrowDown, IconArrowLeft as ArrowLeft, IconArrowUp as ArrowUp, IconArrowUpRight as ArrowUpRight, IconBook as BookOpen, IconCheck as Check, IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconClock as Clock, IconCode as Code2, IconCopy as Copy, IconEye as Eye, IconEyeOff as EyeOff, IconFileText as FileText, IconWorld as Globe, IconPhoto as ImageIcon, IconLifebuoy as LifeBuoy, IconLoader2 as Loader2, IconLayoutSidebarRight as PanelRight, IconPencil as Pencil, IconVideo as PlaySquare, IconPlus as Plus, IconRotate as RotateCcw, IconRss as Rss, IconDeviceFloppy as Save, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconStar as Star, IconTrash as Trash2, IconUpload as Upload, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { parseVideoEmbed } from '../../base/markdown';
import { ConfirmDialog, EmptyState, FormError, LoadError, Loading, PageHeader } from '../common';
import { cn, humanError, keysOf, upload, useResource, useSubmit } from '../lib';
import { VideoFile } from '../media/VideoFile.jsx';
import { Keys } from '../ui/keys';
import { UnfoldSidebar } from '../shell';
import { Button } from '../ui/button';
import { ChatMarkdown } from '../ui/chat-primitives';
import { DatePicker, longDay } from '../ui/date-picker';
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
import { Input, Label, NumberInput, SearchField, Textarea } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Tooltip } from '../ui/tooltip';
import { adminApi } from './lib';

const DocumentEditor = lazy(() => import('../document-editor.js').then((m) => ({ default: m.DocumentEditor })));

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

const CATEGORY_NONE = '__none__';
const CATEGORY_CUSTOM = '__custom__';

const SECTION_EDITORIAL = {
    guides: {
        categoryLabel: 'Rubrique',
        categoryPlaceholder: 'Ex. Méthode & Formation',
        featuredTitle: 'Mettre à la une',
        featuredDesc: 'Affiché en vedette en haut de /guides',
        coverLabel: 'Image de couverture 16:9 (carte & OpenGraph)',
        categories: [
            'Méthode & Formation',
            'Onboarding',
            'ERP & Logiciels',
            'Conformité & Qualité',
            'Produit & IA',
            'Retours d’expérience',
        ],
    },
    aide: {
        categoryLabel: 'Rubrique d’aide',
        categoryPlaceholder: 'Ex. Démarrage, Capture & Production',
        featuredTitle: 'Mettre en avant',
        featuredDesc: 'Mis en avant dans la page /aide',
        coverLabel: 'Capture ou visuel clé (optionnel)',
        categories: [
            'Démarrage',
            'Capture & Production',
            'Formation & Équipes',
            'IA & Intégrations',
            'Facturation & Sécurité',
        ],
    },
    nouveautes: {
        categoryLabel: 'Type de nouveauté',
        categoryPlaceholder: 'Ex. Nouveauté, Amélioration, IA & Voix',
        featuredTitle: 'Version majeure',
        featuredDesc: 'Badge « Version majeure » sur la page /nouveautes',
        coverLabel: 'Visuel de démonstration 16:9 (optionnel)',
        categories: [
            'Nouveauté',
            'Amélioration',
            'IA & Voix',
            'Sécurité',
            'Correctif',
        ],
    },
};

const estimateReadingStats = (markdown) => {
    const plain = String(markdown || '')
        .replace(/```[\s\S]*?```/g, ' ')
        .replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
        .replace(/[#>*_`[\]()~|]/g, ' ')
        .trim();
    const words = plain ? plain.split(/\s+/).length : 0;
    return { words, minutes: Math.max(1, Math.ceil(words / 210)) };
};

function InsertVideoDialog({ open, onOpenChange, onInsert }) {
    const [url, setUrl] = useState('');
    const [caption, setCaption] = useState('');

    useEffect(() => {
        if (open) {
            setUrl('');
            setCaption('');
        }
    }, [open]);

    const parsed = useMemo(() => parseVideoEmbed(url), [url]);

    const submit = (e) => {
        e.preventDefault();
        if (!parsed) return;
        onInsert(url.trim(), caption.trim());
        onOpenChange(false);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title="Insérer une vidéo" className="max-w-lg">
                <form className="grid gap-4" onSubmit={submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="cms-video-url">Lien vidéo (YouTube, Vimeo, Loom, Dailymotion ou MP4)</Label>
                        <Input
                            id="cms-video-url"
                            required
                            autoFocus
                            value={url}
                            onChange={(e) => setUrl(e.target.value)}
                            placeholder="https://www.youtube.com/watch?v=…"
                        />
                        {url.trim() !== '' && (
                            parsed ? (
                                <p className="flex items-center gap-1.5 text-xs text-[var(--ds-green)]">
                                    <CheckCircle2 className="size-3.5" aria-hidden />
                                    Source reconnue : <strong>{parsed.provider}</strong> (lecteur intégré 16:9)
                                </p>
                            ) : (
                                <p className="text-xs text-[var(--ds-danger)]">
                                    URL non reconnue. Collez un lien YouTube, youtu.be, Vimeo, Loom, Dailymotion ou un fichier .mp4/.webm.
                                </p>
                            )
                        )}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="cms-video-caption">Légende (optionnel)</Label>
                        <Input
                            id="cms-video-caption"
                            maxLength={200}
                            value={caption}
                            onChange={(e) => setCaption(e.target.value)}
                            placeholder="Ex. Démonstration : filmer une procédure ERP en 2 minutes"
                        />
                    </div>

                    {parsed && (
                        <div className="overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)]">
                            <div className="relative aspect-video w-full">
                                {parsed.type === 'video' ? (
                                    <VideoFile src={parsed.src} ratio={16 / 9} className="absolute inset-0 rounded-none border-0" />
                                ) : (
                                    <iframe
                                        src={parsed.src}
                                        title={caption || parsed.provider}
                                        className="absolute inset-0 size-full border-0"
                                        loading="lazy"
                                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                        allowFullScreen
                                    />
                                )}
                            </div>
                        </div>
                    )}

                    <div className="flex justify-end gap-2 pt-1">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Annuler</Button>
                        <Button type="submit" disabled={!parsed}>
                            <PlaySquare aria-hidden />Insérer dans l’article
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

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
                                            selected ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/8' : 'border-[var(--ds-border-divider)] hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                        )}
                                    >
                                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">{tpl.name}</span>
                                        <span className="text-xs leading-relaxed text-[var(--ds-text-muted)]">{tpl.subtitle}</span>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    <FormError submission={submission} />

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
                            <a href="/guides/rss.xml" target="_blank" rel="noreferrer">
                                <Rss aria-hidden />Flux RSS
                            </a>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <a href="/guides" target="_blank" rel="noreferrer">
                                <Globe aria-hidden />Voir les guides<ArrowUpRight aria-hidden />
                            </a>
                        </Button>
                        <Button size="sm" onClick={() => setCreateOpen(true)}>
                            <Plus aria-hidden />Nouvel article
                        </Button>
                    </div>
                )}
            />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="no-scrollbar flex flex-wrap items-center gap-0.5" role="tablist" aria-label="Sections du CMS">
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
                                    'inline-flex hit h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-[13.5px] transition-colors duration-[var(--ds-dur-hover)]',
                                    active
                                        ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-[var(--ds-text-primary)]'
                                        : 'font-normal text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <Icon className="size-3.5 shrink-0" stroke={1.5} aria-hidden />
                                <span>{label}</span>
                                <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{counts[key] ?? 0}</span>
                            </button>
                        );
                    })}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <SearchField
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Rechercher un article…"
                        aria-label="Rechercher un article"
                        className="w-56"
                    />
                    <Select
                        aria-label="Filtrer par statut"
                        value={status}
                        onValueChange={setStatus}
                        className="w-44"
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
                    action={<Button variant="outline" onClick={() => setCreateOpen(true)}><Plus aria-hidden />Créer un article</Button>}
                >
                    Créez un premier guide ou article d’aide pour alimenter votre site vitrine.
                </EmptyState>
            )}

            {data && items.length > 0 && (
                <Card className="overflow-hidden">
                    <ul className="divide-y divide-[var(--ds-border)]">
                        {items.map((item, idx) => {
                            const meta = SECTION_META[item.section] || SECTION_META.aide;
                            const Icon = meta.icon;
                            const published = item.status === 'published';
                            return (
                                <li key={item.id} className="flex flex-wrap items-center gap-3 px-4 py-3.5 hover:bg-[var(--ds-fill-ghost-hover)]/60 sm:flex-nowrap">
                                    {section === 'aide' && status === 'all' && !query.trim() && (
                                        <div className="flex flex-col gap-0.5">
                                            <IconButton size="xs" label="Monter" disabled={idx === 0} onClick={() => move(idx, -1)}><ArrowUp /></IconButton>
                                            <IconButton size="xs" label="Descendre" disabled={idx === items.length - 1} onClick={() => move(idx, 1)}><ArrowDown /></IconButton>
                                        </div>
                                    )}
                                    <Link to={`/admin/cms/${item.id}`} className="flex min-w-0 flex-1 items-start gap-3">
                                        {item.cover_image ? (
                                            <img
                                                src={item.cover_image}
                                                alt=""
                                                className="mt-0.5 h-11 w-16 shrink-0 rounded-md border border-[var(--ds-border-divider)] object-cover"
                                            />
                                        ) : (
                                            <span className="mt-0.5 grid size-9 shrink-0 place-items-center rounded-md bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-secondary)]">
                                                <Icon className="size-4" aria-hidden />
                                            </span>
                                        )}
                                        <span className="min-w-0 flex-1">
                                            <span className="flex flex-wrap items-center gap-2">
                                                <span className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">{item.title}</span>
                                                <Badge variant="outline">{meta.label}</Badge>
                                                {item.category && <Badge variant="outline">{item.category}</Badge>}
                                                {item.featured && (
                                                    <Badge variant="warning">
                                                        <Star className="mr-1 size-3 fill-current" aria-hidden />À la une
                                                    </Badge>
                                                )}
                                                <Badge variant={published ? 'success' : 'outline'}>{published ? 'Publié' : 'Brouillon'}</Badge>
                                            </span>
                                            {item.description && (
                                                <span className="mt-0.5 block truncate text-xs text-[var(--ds-text-secondary)]">{item.description}</span>
                                            )}
                                            <span className="mt-1 block font-mono text-[12px] text-[var(--ds-text-muted)]">
                                                {item.public_path}
                                                {item.published_date ? ` · ${item.published_date}` : ''}
                                                {item.reading_time ? ` · ${item.reading_time} min` : ''}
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
 * Advanced CMS Article Editor (`/admin/cms/:id`), powered by SOP Studio's Claude-like
 * editorial workspace (ultra-minimal header, centered page, floating bottom dock,
 * TipTap WYSIWYG + slash commands + inline AI rewrite + Mermaid + image uploads + docked SEO & AI drawers).
 */
export function CmsEditor() {
    const { id } = useParams();
    const navigate = useNavigate();
    const { data, error, loading, reload } = useResource(() => adminApi('GET', `/cms/articles/${id}`), id);
    const article = data?.data;

    const [form, setForm] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [viewMode, setViewMode] = useState('visual'); // 'visual' | 'preview' | 'markdown'
    const [sideTab, setSideTab] = useState(null); // 'meta' | 'ai' | null
    const [editorKey, setEditorKey] = useState(0);
    const [aiPrompt, setAiPrompt] = useState('');
    const [aiBusy, setAiBusy] = useState(false);
    const [previousContent, setPreviousContent] = useState(null);
    const [uploadingImage, setUploadingImage] = useState(false);
    const [uploadingCover, setUploadingCover] = useState(false);
    const [videoOpen, setVideoOpen] = useState(false);
    const [createOpen, setCreateOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const fileInputRef = useRef(null);
    const coverInputRef = useRef(null);
    const pendingEditorRef = useRef(null);
    const pendingVideoEditorRef = useRef(null);
    const saveRef = useRef(null);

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
                category: article.category || '',
                tags_csv: article.tags_csv ?? (Array.isArray(article.tags) ? article.tags.join(', ') : ''),
                cover_image: article.cover_image || '',
                cover_alt: article.cover_alt || '',
                author_name: article.author_name || 'Équipe DemoBox',
                author_role: article.author_role || '',
                featured: Boolean(article.featured),
                seo_title: article.seo_title || '',
                seo_keywords: article.seo_keywords || '',
            });
            setDirty(false);
            setPreviousContent(null);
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
            category: form.category,
            tags: form.tags_csv,
            cover_image: form.cover_image,
            cover_alt: form.cover_alt,
            author_name: form.author_name,
            author_role: form.author_role,
            featured: form.featured,
            seo_title: form.seo_title,
            seo_keywords: form.seo_keywords,
        });
        const saved = res.data;
        setForm((now) => ({
            ...now,
            slug: saved.slug,
            status: saved.status,
            public_path: saved.public_path,
            published_date: saved.published_date,
            sort_order: String(saved.sort_order ?? 100),
            tags_csv: saved.tags_csv ?? now.tags_csv,
            cover_image: saved.cover_image ?? now.cover_image,
            featured: Boolean(saved.featured),
        }));
        setDirty(false);
        toast.success(
            typeof overrideStatus === 'string'
                ? (targetStatus === 'published' ? 'Article publié sur le site vitrine !' : 'Article repassé en brouillon.')
                : 'Modifications enregistrées.',
        );
    });

    saveRef.current = saveSubmission;

    useEffect(() => {
        const onKeyDown = (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                if (!saveRef.current?.busy) {
                    saveRef.current?.submit();
                }
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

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
        pendingEditorRef.current = editorInstance && typeof editorInstance.chain === 'function' ? editorInstance : null;
        fileInputRef.current?.click();
    }, []);

    const openVideoDialog = useCallback((editorInstance = null) => {
        pendingVideoEditorRef.current = editorInstance && typeof editorInstance.chain === 'function' ? editorInstance : null;
        setVideoOpen(true);
    }, []);

    const handleInsertVideo = useCallback((videoUrl, caption) => {
        const blockText = caption ? `${videoUrl}\n${caption}` : videoUrl;
        const ed = pendingVideoEditorRef.current;
        pendingVideoEditorRef.current = null;
        if (ed && !ed.isDestroyed) {
            ed.chain().focus().insertContent({
                type: 'codeBlock',
                attrs: { language: 'video' },
                content: [{ type: 'text', text: blockText }],
            }).run();
        } else {
            const snippet = `\n\n\`\`\`video\n${blockText}\n\`\`\`\n`;
            setForm((now) => (now ? { ...now, content: `${now.content || ''}${snippet}` } : now));
            setEditorKey((k) => k + 1);
        }
        setDirty(true);
        toast.success('Vidéo insérée dans l’article.');
    }, []);

    const onCoverSelected = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file || !form) return;
        setUploadingCover(true);
        try {
            const fd = new FormData();
            fd.append('file', file);
            const res = await upload('/admin/api/cms/upload', fd);
            patchField('cover_image', res.url);
            if (!form.cover_alt) {
                patchField('cover_alt', form.title || 'Image de couverture');
            }
            toast.success('Image de couverture téléversée.');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setUploadingCover(false);
        }
    };

    const onImageSelected = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file || !form) return;
        setUploadingImage(true);
        try {
            const fd = new FormData();
            fd.append('file', file);
            const res = await upload('/admin/api/cms/upload', fd);
            const alt = file.name.replace(/\.[^.]+$/, '').replace(/[\[\]()]+/g, '').replace(/[_-]+/g, ' ').trim() || 'Illustration';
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
            key: 'cms-video',
            group: 'CMS',
            label: 'Vidéo (YouTube, Vimeo, Loom, MP4)',
            description: 'Intégrer un lecteur vidéo 16:9 directement dans l’article',
            keywords: 'youtube vimeo loom dailymotion mp4 embed',
            icon: PlaySquare,
            run: (ed, range) => {
                if (range) ed.chain().focus().deleteRange(range).run();
                openVideoDialog(ed);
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
    ], [triggerImageUpload, openVideoDialog]);

    const handleDelete = async () => {
        if (!form || deleting) return;
        setDeleting(true);
        try {
            await adminApi('DELETE', `/cms/articles/${form.id}`);
            toast.success('Article supprimé.');
            setDeleteOpen(false);
            navigate('/admin/cms');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDeleting(false);
        }
    };

    const switchView = (next) => {
        if (next === 'visual' && viewMode === 'markdown') {
            setEditorKey((k) => k + 1);
        }
        setViewMode(next);
    };

    const copyMarkdown = () => {
        if (!form) return;
        navigator.clipboard?.writeText(form.content || '')
            .then(() => toast.success('Markdown copié.'))
            .catch(() => {});
    };

    if (loading && !form) {
        return <div className="mx-auto w-full max-w-4xl p-6"><Loading rows={6} /></div>;
    }
    if (error && !form) {
        return <div className="mx-auto w-full max-w-4xl p-6"><LoadError error={error} retry={reload} /></div>;
    }
    if (!form) return null;

    const published = form.status === 'published';
    const safeSection = form.section || 'aide';
    const sectionMeta = SECTION_META[safeSection] || SECTION_META.aide;
    const previewPath = safeSection === 'nouveautes'
        ? `/nouveautes#${form.slug || ''}`
        : `/${safeSection}/${form.slug || ''}`;
    const saveLabel = saveSubmission.busy
        ? 'Enregistrement…'
        : dirty
            ? 'Modifications non enregistrées'
            : 'Enregistré';

    const modeMeta = viewMode === 'preview'
        ? { label: 'Aperçu vitrine', icon: Eye }
        : viewMode === 'markdown'
            ? { label: 'Markdown', icon: Code2 }
            : { label: 'Éditeur', icon: Pencil };
    const ModeIcon = modeMeta.icon;

    const dockExtraItems = (
        <>
            <DropdownMenuSeparator />
            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => openVideoDialog(null)}>
                <PlaySquare /><span>Insérer une vidéo (YouTube, Vimeo…)</span>
            </DropdownMenuItem>
            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setSideTab((t) => (t === 'meta' ? null : 'meta'))}>
                <SlidersHorizontal /><span>Métadonnées & SEO</span>
            </DropdownMenuItem>
            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('preview')}>
                <Eye /><span>Aperçu vitrine</span>
            </DropdownMenuItem>
            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('markdown')}>
                <Code2 /><span>Source Markdown</span>
            </DropdownMenuItem>
            <DropdownMenuItem className="whitespace-nowrap" onSelect={copyMarkdown}>
                <Copy /><span>Copier le Markdown</span>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem destructive className="whitespace-nowrap" onSelect={() => setDeleteOpen(true)}>
                <Trash2 /><span>Supprimer l’article</span>
            </DropdownMenuItem>
        </>
    );

    const readingStats = estimateReadingStats(form.content);
    const parsedTags = String(form.tags_csv || '').split(',').map((t) => t.trim()).filter(Boolean);
    const effectiveSeoTitle = (form.seo_title || form.title || 'Sans titre').trim();
    const editorialCfg = SECTION_EDITORIAL[form.section] || SECTION_EDITORIAL.guides;
    const presetCategories = editorialCfg.categories;
    const isCustomCategory = Boolean(form.category) && !presetCategories.includes(form.category);
    const categoryOptions = [
        { value: CATEGORY_NONE, label: 'Aucune' },
        ...presetCategories.map((c) => ({ value: c, label: c })),
        { value: CATEGORY_CUSTOM, label: isCustomCategory ? `Personnalisée : ${form.category}` : 'Autre (personnalisée)…' },
    ];

    return (
        <div className="flex h-full min-h-0 overflow-hidden bg-[var(--ds-surface-1)]" data-testid="cms-studio">
            <input
                ref={fileInputRef}
                type="file"
                accept="image/png,image/jpeg,image/webp,image/gif"
                className="sr-only"
                onChange={onImageSelected}
            />
            <input
                ref={coverInputRef}
                type="file"
                accept="image/png,image/jpeg,image/webp,image/gif"
                className="sr-only"
                onChange={onCoverSelected}
            />

            {/* LEFT PANE: Ultra-minimal Claude-style Top Bar + Centered Editorial Canvas */}
            <section className={cn('flex min-w-0 flex-1 flex-col bg-[var(--ds-surface-1)]', sideTab && 'hidden md:flex')}>
                <header className="flex h-12 shrink-0 flex-nowrap items-center gap-2 border-b border-[var(--ds-border-divider)] px-3 sm:px-4">
                    <div className="flex min-w-0 flex-1 items-center gap-1 overflow-hidden">
                        <UnfoldSidebar />
                        <Tooltip label="CMS Site vitrine" side="bottom">
                            <Button asChild variant="ghost" size="icon-sm" className="shrink-0 text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]">
                                <Link to="/admin/cms" aria-label="Retour au CMS">
                                    <ArrowLeft className="size-4" />
                                </Link>
                            </Button>
                        </Tooltip>

                        {/* Document Title Menu (`Titre ▾`) consolidating view modes, image, SEO, live site, unpublish & delete */}
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger
                                className="hit inline-flex h-8 min-w-0 max-w-full items-center gap-1.5 rounded-lg px-2 text-sm font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                                data-testid="cms-title-menu"
                            >
                                <FileText className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                <span className="truncate">{form.title || 'Sans titre'}</span>
                                <ChevronDown className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start" className="w-auto min-w-[240px] max-w-[calc(100vw-2rem)]">
                                <DropdownMenuLabel className="flex items-center justify-between gap-3 text-xs font-normal text-[var(--ds-text-muted)]">
                                    <span className="inline-flex items-center gap-1.5">
                                        <span className={cn('size-2 rounded-full', published ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-text-muted)]')} />
                                        {published ? 'Publié' : 'Brouillon'} · {sectionMeta.label}
                                    </span>
                                    <span>{saveSubmission.busy ? 'Enregistrement…' : dirty ? 'Non enregistré' : 'Enregistré'}</span>
                                </DropdownMenuLabel>
                                <DropdownMenuSeparator />

                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('visual')}>
                                    <Pencil /><span>Éditeur visuel</span>
                                    {viewMode === 'visual' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('preview')}>
                                    <Eye /><span>Aperçu vitrine</span>
                                    {viewMode === 'preview' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('markdown')}>
                                    <Code2 /><span>Source Markdown</span>
                                    {viewMode === 'markdown' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>

                                <DropdownMenuSeparator />

                                <DropdownMenuItem className="whitespace-nowrap" disabled={uploadingImage} onSelect={() => triggerImageUpload(null)}>
                                    <ImageIcon /><span>{uploadingImage ? 'Téléversement…' : 'Insérer une image'}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => openVideoDialog(null)}>
                                    <PlaySquare /><span>Insérer une vidéo (YouTube, Vimeo…)</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setSideTab((t) => (t === 'meta' ? null : 'meta'))}>
                                    <SlidersHorizontal /><span>Métadonnées & SEO</span>
                                    {sideTab === 'meta' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={copyMarkdown}>
                                    <Copy /><span>Copier le Markdown</span>
                                </DropdownMenuItem>

                                <DropdownMenuSeparator />

                                {!published && (
                                    <DropdownMenuItem className="whitespace-nowrap" disabled={saveSubmission.busy} onSelect={() => saveSubmission.submit()}>
                                        <Save /><span>Enregistrer le brouillon</span>
                                        <Keys keys={keysOf('Ctrl', 'S')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
                                    </DropdownMenuItem>
                                )}
                                {published && (
                                    <>
                                        <DropdownMenuItem asChild className="whitespace-nowrap">
                                            <a href={previewPath} target="_blank" rel="noreferrer">
                                                <Globe /><span>Voir sur le site</span>
                                                <ArrowUpRight className="ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                            </a>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem className="whitespace-nowrap" disabled={saveSubmission.busy} onSelect={() => saveSubmission.submit('draft')}>
                                            <EyeOff /><span>Repasser en brouillon</span>
                                        </DropdownMenuItem>
                                    </>
                                )}

                                <DropdownMenuSeparator />

                                <DropdownMenuItem
                                    destructive
                                    className="whitespace-nowrap"
                                    onSelect={() => setDeleteOpen(true)}
                                    data-testid="cms-delete-btn"
                                >
                                    <Trash2 /><span>Supprimer l’article</span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {/* Quick "+" button next to title (exact Claude header pattern) */}
                        <Tooltip label="Nouvel article" side="bottom">
                            <button
                                type="button"
                                onClick={() => setCreateOpen(true)}
                                aria-label="Nouvel article"
                                data-testid="cms-new-btn"
                                className="grid hit size-7 shrink-0 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Plus className="size-4" />
                            </button>
                        </Tooltip>
                    </div>

                    {/* Right side: ONLY quiet Claude-like controls — Status · SEO · Save/Publish · Assistant IA */}
                    <div className="ml-auto flex shrink-0 items-center justify-end gap-1.5">
                        <Tooltip label={saveLabel} side="bottom">
                            <span className="grid size-7 shrink-0 place-items-center text-[var(--ds-text-muted)]" aria-label={saveLabel}>
                                {saveSubmission.busy ? (
                                    <Loader2 className="size-3.5 animate-spin text-[var(--ds-text-secondary)]" />
                                ) : dirty ? (
                                    <span className="size-2 rounded-full bg-[var(--ds-brand)]" />
                                ) : (
                                    <CheckCircle2 className="size-4 text-[var(--ds-green)]" />
                                )}
                            </span>
                        </Tooltip>

                        <Tooltip label="Métadonnées & SEO" side="bottom">
                            <button
                                type="button"
                                onClick={() => setSideTab((t) => (t === 'meta' ? null : 'meta'))}
                                aria-label="Métadonnées & SEO"
                                aria-pressed={sideTab === 'meta'}
                                data-testid="cms-toggle-seo"
                                className={cn(
                                    'inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium transition-colors sm:px-2.5',
                                    sideTab === 'meta'
                                        ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                        : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <SlidersHorizontal className="size-3.5" />
                                <span className={cn(sideTab ? 'hidden xl:inline' : 'hidden sm:inline')}>SEO</span>
                            </button>
                        </Tooltip>

                        {!published && dirty && (
                            <Tooltip label="Enregistrer le brouillon" shortcut={keysOf('Ctrl', 'S')} side="bottom">
                                <button
                                    type="button"
                                    disabled={saveSubmission.busy}
                                    onClick={() => saveSubmission.submit()}
                                    data-testid="cms-save-draft-btn"
                                    className="inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-40 sm:px-2.5"
                                >
                                    <span>Enregistrer</span>
                                </button>
                            </Tooltip>
                        )}

                        <Button
                            type="button"
                            size="sm"
                            variant={!published || dirty ? 'default' : 'ghost'}
                            busy={saveSubmission.busy}
                            onClick={() => saveSubmission.submit(published ? undefined : 'published')}
                            data-testid="cms-primary-save-btn"
                            className={cn(
                                'shrink-0 whitespace-nowrap',
                                published && !dirty && 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {!saveSubmission.busy && <Check className="size-3.5" aria-hidden />}
                            <span>{published ? 'Enregistrer' : 'Publier'}</span>
                        </Button>

                        <Tooltip label={sideTab === 'ai' ? 'Masquer l’assistant IA' : 'Assistant rédactionnel IA'} side="bottom">
                            <button
                                type="button"
                                onClick={() => setSideTab((t) => (t === 'ai' ? null : 'ai'))}
                                aria-label={sideTab === 'ai' ? 'Masquer l’assistant IA' : 'Assistant rédactionnel IA'}
                                aria-pressed={sideTab === 'ai'}
                                data-testid="cms-toggle-ai"
                                className={cn(
                                    'inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium transition-colors sm:px-2.5',
                                    sideTab === 'ai'
                                        ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]'
                                        : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <PanelRight className="size-3.5" />
                                <span className={cn(sideTab ? 'hidden xl:inline' : 'hidden sm:inline')}>
                                    {sideTab === 'ai' ? 'Masquer l’IA' : 'Assistant IA'}
                                </span>
                            </button>
                        </Tooltip>
                    </div>
                </header>

                {saveSubmission.error && (
                    <div className="mx-auto w-full max-w-[820px] px-4 pt-3 sm:px-8">
                        <FormError submission={saveSubmission} />
                    </div>
                )}

                {viewMode !== 'preview' && <h1 className="sr-only">{form.title || 'Sans titre'}</h1>}
                {/* Dedicated borderless corner bar above the scroll area: quiet route + single mode dropdown */}
                <div className="flex h-11 shrink-0 items-center justify-between gap-2 px-4 pt-2">
                    <div className="flex min-w-0 items-center gap-2 text-xs text-[var(--ds-text-muted)]">
                        <span className={cn('size-1.5 shrink-0 rounded-full', published ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-text-muted)]')} aria-hidden />
                        {published ? (
                            <a
                                href={previewPath}
                                target="_blank"
                                rel="noreferrer"
                                className="-my-3.5 inline-flex min-w-0 items-center gap-1 truncate py-3.5 font-mono transition-colors hover:text-[var(--ds-text-primary)]"
                            >
                                <span className="truncate">{sectionMeta.label} · {previewPath}</span>
                                <ArrowUpRight className="size-3 shrink-0" aria-hidden />
                            </a>
                        ) : (
                            <span className="truncate font-mono">Brouillon · {sectionMeta.label} · {previewPath}</span>
                        )}
                    </div>

                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger
                            className="hit inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-2)] px-2.5 text-xs font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                            data-testid="cms-mode-dropdown"
                        >
                            <ModeIcon className="size-3.5 text-[var(--ds-text-secondary)]" aria-hidden />
                            <span>{modeMeta.label}</span>
                            <ChevronDown className="size-3 text-[var(--ds-text-muted)]" aria-hidden />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-48">
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('visual')}>
                                <Pencil /><span>Éditeur visuel</span>
                                {viewMode === 'visual' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('preview')}>
                                <Eye /><span>Aperçu vitrine</span>
                                {viewMode === 'preview' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuItem className="whitespace-nowrap" onSelect={() => switchView('markdown')}>
                                <Code2 /><span>Source Markdown</span>
                                {viewMode === 'markdown' && <Check className="ml-auto text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>

                {/* Centered Document Surface */}
                <div className="relative flex min-h-0 flex-1 flex-col overflow-hidden">
                    {viewMode === 'visual' && (
                        <Suspense fallback={<div className="mx-auto w-full max-w-[820px] p-8"><Loading rows={6} /></div>}>
                            <DocumentEditor
                                key={`${form.id}-${editorKey}`}
                                content={form.content}
                                onChange={(md) => patchField('content', md)}
                                onSave={() => saveSubmission.submit()}
                                assist={handleInlineAssist}
                                hideTopBar
                                dock={{
                                    onInsertImage: () => triggerImageUpload(null),
                                    onToggleAi: () => setSideTab((t) => (t === 'ai' ? null : 'ai')),
                                    aiOpen: sideTab === 'ai',
                                    moreItems: dockExtraItems,
                                }}
                                slashItems={slashItems}
                                autofocus={false}
                                pageClassName="mx-auto w-full max-w-[820px]"
                                placeholder="Rédigez votre article, ou tapez / pour insérer un bloc (titre, liste, tableau, schéma Mermaid, image)…"
                                pageHeader={(
                                    <div className="grid gap-2 pb-2 pl-16 pr-5 pt-4 sm:pl-[68px] sm:pr-8 sm:pt-6" data-page-header>
                                        <textarea
                                            rows={1}
                                            value={form.title}
                                            ref={(el) => {
                                                if (!el) return;
                                                el.style.height = 'auto';
                                                el.style.height = `${el.scrollHeight}px`;
                                            }}
                                            onChange={(e) => {
                                                e.target.style.height = 'auto';
                                                e.target.style.height = `${e.target.scrollHeight}px`;
                                                patchField('title', e.target.value.replace(/\r?\n/g, ' '));
                                            }}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    e.currentTarget.blur();
                                                    document.querySelector('[data-testid="canvas-editor"]')?.focus();
                                                }
                                            }}
                                            placeholder="Titre de l’article…"
                                            aria-label="Titre de l’article"
                                            style={{ fontFamily: 'var(--font-editorial)' }}
                                            className="w-full resize-none overflow-hidden border-0 bg-transparent p-0 text-[32px] font-normal leading-[1.15] tracking-tight text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)]/72 sm:text-[38px]"
                                        />
                                        <input
                                            type="text"
                                            value={form.description}
                                            onChange={(e) => patchField('description', e.target.value)}
                                            placeholder="Courte description affichée sur la liste et dans les résultats Google…"
                                            className="w-full border-0 bg-transparent p-0 text-sm text-[var(--ds-text-secondary)] outline-none placeholder:text-[var(--ds-text-muted)]/72"
                                            aria-label="Description courte"
                                        />
                                        {/* Interactive inline editorial strip: every showcase attribute is visible & clickable */}
                                        <div className="mt-1 flex flex-wrap items-center gap-1.5 pt-1 text-xs">
                                            <button
                                                type="button"
                                                onClick={() => setSideTab('meta')}
                                                className={cn(
                                                    'hit inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 transition-colors',
                                                    form.category
                                                        ? 'border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/8 font-medium text-[var(--ds-brand)] hover:bg-[var(--ds-brand)]/14'
                                                        : 'border-dashed border-[var(--ds-border)] text-[var(--ds-text-muted)] hover:border-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                                )}
                                            >
                                                <span>{form.category || `+ ${editorialCfg.categoryLabel}`}</span>
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => (form.cover_image ? setSideTab('meta') : coverInputRef.current?.click())}
                                                className={cn(
                                                    'hit inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 transition-colors',
                                                    form.cover_image
                                                        ? 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]'
                                                        : 'border-dashed border-[var(--ds-border)] text-[var(--ds-text-muted)] hover:border-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                                )}
                                            >
                                                <ImageIcon className="size-3" aria-hidden />
                                                <span>{form.cover_image ? 'Couverture définie' : '+ Couverture'}</span>
                                            </button>
                                            {form.featured && (
                                                <button
                                                    type="button"
                                                    onClick={() => setSideTab('meta')}
                                                    className="hit inline-flex items-center gap-1 rounded-full border border-[var(--ds-yellow)]/40 bg-[var(--ds-yellow)]/10 px-2.5 py-0.5 font-medium text-[var(--ds-yellow)]"
                                                >
                                                    <Star className="size-3 fill-current" aria-hidden />
                                                    <span>{form.section === 'nouveautes' ? 'Version majeure' : 'À la une'}</span>
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() => setSideTab('meta')}
                                                className="hit inline-flex items-center gap-1 rounded-full border border-[var(--ds-border-divider)] px-2.5 py-0.5 text-[var(--ds-text-muted)] transition-colors hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]"
                                            >
                                                <Clock className="size-3" aria-hidden />
                                                <span>{readingStats.minutes} min</span>
                                                {form.author_name && <span>· {form.author_name}</span>}
                                            </button>
                                        </div>
                                        {form.cover_image && (
                                            <div className="relative mt-2 overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]">
                                                <img
                                                    src={form.cover_image}
                                                    alt={form.cover_alt || ''}
                                                    className="aspect-[21/9] w-full object-cover"
                                                />
                                            </div>
                                        )}
                                    </div>
                                )}
                            />
                        </Suspense>
                    )}

                    {viewMode === 'preview' && (
                        <div className="chat-scroll min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
                            <div className="mx-auto max-w-[780px] px-4 py-6 sm:px-10 sm:py-8">
                                <div className="flex flex-wrap items-center gap-2 font-mono text-xs uppercase tracking-wider text-[var(--ds-brand)]">
                                    <span>
                                        {form.section === 'aide'
                                            ? `Étape #${form.sort_order || 1}${form.category ? ` · ${form.category}` : ''}`
                                            : (form.category || sectionMeta.label)}
                                    </span>
                                    {form.featured && (
                                        <span className="rounded-full bg-[var(--ds-brand)]/12 px-2 py-0.5 text-[12px] font-semibold">
                                            {form.section === 'nouveautes' ? 'Version majeure' : 'À la une'}
                                        </span>
                                    )}
                                    {form.published_date && <span className="text-[var(--ds-text-muted)]">· {longDay(form.published_date) || form.published_date}</span>}
                                    <span className="text-[var(--ds-text-muted)]">· {readingStats.minutes} min de lecture</span>
                                </div>
                                <h1 className="mt-2 font-editorial text-3xl font-medium tracking-tight text-[var(--ds-text-primary)] sm:text-4xl">
                                    {form.title || 'Sans titre'}
                                </h1>
                                {form.description && (
                                    <p className="mt-3 text-base leading-7 text-[var(--ds-text-secondary)]">{form.description}</p>
                                )}
                                {form.author_name && form.section !== 'nouveautes' && (
                                    <div className="mt-4 flex items-center gap-2.5 text-xs text-[var(--ds-text-secondary)]">
                                        <span className="grid size-7 place-items-center rounded-full bg-[var(--ds-brand)]/12 font-semibold text-[var(--ds-brand)]">
                                            {form.author_name.split(/\s+/).map((w) => w[0]).join('').slice(0, 2).toUpperCase()}
                                        </span>
                                        <span className="font-medium text-[var(--ds-text-primary)]">{form.author_name}</span>
                                        {form.author_role && <span className="text-[var(--ds-text-muted)]">· {form.author_role}</span>}
                                    </div>
                                )}
                                {form.cover_image && (
                                    <figure className="mt-6 overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]">
                                        <img
                                            src={form.cover_image}
                                            alt={form.cover_alt || form.title}
                                            className="aspect-video w-full object-cover"
                                        />
                                        {form.cover_alt && (
                                            <figcaption className="border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2 text-center text-xs text-[var(--ds-text-muted)]">
                                                {form.cover_alt}
                                            </figcaption>
                                        )}
                                    </figure>
                                )}
                                <hr className="my-6 border-[var(--ds-border-divider)]" />
                                <div className="prose-editorial min-w-0">
                                    <ChatMarkdown text={form.content || ''} scope={`cms-preview-${form.id}`} localImages={false} />
                                </div>
                                {parsedTags.length > 0 && (
                                    <div className="mt-8 flex flex-wrap gap-1.5 border-t border-[var(--ds-border-divider)] pt-5">
                                        {parsedTags.map((tag) => (
                                            <Badge key={tag} variant="outline">#{tag}</Badge>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    )}

                    {viewMode === 'markdown' && (
                        <div className="chat-scroll min-h-0 flex-1 overflow-y-auto">
                            <div className="mx-auto grid max-w-[820px] gap-3 px-4 py-5 sm:px-8 sm:py-6">
                                <Label htmlFor="cms-raw-md">Source Markdown</Label>
                                <Textarea
                                    id="cms-raw-md"
                                    rows={26}
                                    value={form.content}
                                    onChange={(e) => patchField('content', e.target.value)}
                                    className="font-mono text-xs leading-6"
                                />
                            </div>
                        </div>
                    )}
                </div>
            </section>

            {/* RIGHT DOCKED DRAWER: Métadonnées & SEO OR Assistant rédactionnel IA */}
            {sideTab === 'meta' && (
                <aside className="flex min-h-0 w-full shrink-0 flex-col border-l border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] md:w-[380px]" data-testid="cms-seo-drawer">
                    <div className="flex h-12 shrink-0 items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] px-4">
                        <div className="flex min-w-0 items-center gap-2">
                            <SlidersHorizontal className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                            <h2 className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">Métadonnées & SEO</h2>
                        </div>
                        <IconButton size="sm" label="Fermer le panneau" onClick={() => setSideTab(null)}>
                            <X />
                        </IconButton>
                    </div>

                    <div className="chat-scroll grid min-h-0 flex-1 content-start gap-4 overflow-y-auto p-4">
                        {/* Reading stats pill */}
                        <div className="flex items-center justify-between rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                            <span className="inline-flex items-center gap-1.5">
                                <Clock className="size-3.5 text-[var(--ds-text-muted)]" aria-hidden />
                                {readingStats.minutes} min de lecture
                            </span>
                            <span className="font-mono text-[var(--ds-text-muted)]">{readingStats.words} mots</span>
                        </div>

                        {/* Cover image uploader */}
                        <div className="grid gap-2">
                            <Label>{editorialCfg.coverLabel}</Label>
                            {form.cover_image ? (
                                <div className="relative overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]">
                                    <img
                                        src={form.cover_image}
                                        alt={form.cover_alt || ''}
                                        className="aspect-video w-full object-cover"
                                    />
                                    <div className="flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2.5 py-1.5">
                                        <Button type="button" size="xs" variant="ghost" busy={uploadingCover} onClick={() => coverInputRef.current?.click()}>
                                            <Upload aria-hidden />Remplacer
                                        </Button>
                                        <Button type="button" size="xs" variant="ghost" className="text-[var(--ds-danger)]" onClick={() => patchField('cover_image', '')}>
                                            Retirer
                                        </Button>
                                    </div>
                                </div>
                            ) : (
                                <button
                                    type="button"
                                    disabled={uploadingCover}
                                    onClick={() => coverInputRef.current?.click()}
                                    className="flex flex-col items-center justify-center gap-1.5 rounded-xl border border-dashed border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-5 text-center text-xs text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-brand)]/50 hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    {uploadingCover ? <Loader2 className="size-4 animate-spin text-[var(--ds-brand)]" /> : <ImageIcon className="size-5 text-[var(--ds-text-muted)]" />}
                                    <span className="font-medium text-[var(--ds-text-primary)]">Téléverser une image 16:9</span>
                                    <span className="text-[12px] text-[var(--ds-text-muted)]">PNG, JPEG ou WebP · 1200×630 recommandé</span>
                                </button>
                            )}
                            <Input
                                value={form.cover_image}
                                onChange={(e) => patchField('cover_image', e.target.value)}
                                placeholder="Ou collez une URL d’image (/uploads/cms/…)"
                                aria-label="URL de l’image de couverture"
                                className="font-mono text-xs"
                            />
                            {form.cover_image && (
                                <Input
                                    value={form.cover_alt}
                                    onChange={(e) => patchField('cover_alt', e.target.value)}
                                    placeholder="Texte alternatif (SEO / accessibilité)"
                                    aria-label="Texte alternatif de la couverture"
                                    className="text-xs"
                                />
                            )}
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

                        {/* Rubrique / Type (curated presets + free custom creation) */}
                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-meta-category">{editorialCfg.categoryLabel}</Label>
                            <Select
                                id="cms-meta-category"
                                value={!form.category ? CATEGORY_NONE : (isCustomCategory ? CATEGORY_CUSTOM : form.category)}
                                onValueChange={(val) => {
                                    if (val === CATEGORY_NONE) {
                                        patchField('category', '');
                                    } else if (val === CATEGORY_CUSTOM) {
                                        if (!isCustomCategory) patchField('category', 'Nouvelle rubrique');
                                    } else {
                                        patchField('category', val);
                                    }
                                }}
                                options={categoryOptions}
                            />
                            <Input
                                value={form.category}
                                onChange={(e) => patchField('category', e.target.value)}
                                placeholder={editorialCfg.categoryPlaceholder}
                                aria-label={`${editorialCfg.categoryLabel} (saisie libre)`}
                                className="text-xs"
                            />
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="cms-meta-tags">Tags (séparés par des virgules)</Label>
                            <Input
                                id="cms-meta-tags"
                                value={form.tags_csv}
                                onChange={(e) => patchField('tags_csv', e.target.value)}
                                placeholder="onboarding, ERP, Sage, procédures"
                                className="text-xs"
                            />
                            {parsedTags.length > 0 && (
                                <div className="flex flex-wrap gap-1">
                                    {parsedTags.map((t) => (
                                        <span key={t} className="rounded-md bg-[var(--ds-fill-nav-active)] px-1.5 py-0.5 text-[12px] text-[var(--ds-text-secondary)]">#{t}</span>
                                    ))}
                                </div>
                            )}
                        </div>

                        {/* Author */}
                        <div className="grid grid-cols-2 gap-2.5">
                            <div className="grid gap-1.5">
                                <Label htmlFor="cms-meta-author">Auteur</Label>
                                <Input
                                    id="cms-meta-author"
                                    value={form.author_name}
                                    onChange={(e) => patchField('author_name', e.target.value)}
                                    placeholder="Équipe DemoBox"
                                    className="text-xs"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="cms-meta-author-role">Fonction</Label>
                                <Input
                                    id="cms-meta-author-role"
                                    value={form.author_role}
                                    onChange={(e) => patchField('author_role', e.target.value)}
                                    placeholder="Rédaction & Pédagogie"
                                    className="text-xs"
                                />
                            </div>
                        </div>

                        {/* Featured toggle */}
                        <button
                            type="button"
                            onClick={() => patchField('featured', !form.featured)}
                            aria-pressed={form.featured}
                            className={cn(
                                'flex items-center justify-between gap-3 rounded-lg border px-3 py-2.5 text-left text-xs transition-colors',
                                form.featured
                                    ? 'border-[var(--ds-brand)]/50 bg-[var(--ds-brand)]/8 text-[var(--ds-text-primary)]'
                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                            )}
                        >
                            <span className="flex items-center gap-2">
                                <Star className={cn('size-4', form.featured ? 'fill-[var(--ds-brand)] text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />
                                <span>
                                    <strong className="block font-medium text-[var(--ds-text-primary)]">{editorialCfg.featuredTitle}</strong>
                                    <span className="text-[12px] text-[var(--ds-text-muted)]">{editorialCfg.featuredDesc}</span>
                                </span>
                            </span>
                            <span className={cn('rounded-full px-2 py-0.5 text-[12px] font-semibold', form.featured ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                {form.featured ? 'Actif' : 'Non'}
                            </span>
                        </button>

                        <div className="grid grid-cols-[minmax(0,1fr)_108px] gap-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="cms-meta-date">Date</Label>
                                <DatePicker
                                    id="cms-meta-date"
                                    value={form.published_date}
                                    onChange={(val) => patchField('published_date', val)}
                                    placeholder="Choisir une date"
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

                        {/* Modern SEO & Live Google SERP Preview */}
                        <div className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-4">
                            <p className="text-xs font-semibold uppercase tracking-wider text-[var(--ds-text-muted)]">Référencement (SEO & OpenGraph)</p>

                            <div className="grid gap-1.5">
                                <div className="flex items-center justify-between">
                                    <Label htmlFor="cms-meta-slug">Slug URL</Label>
                                    <button
                                        type="button"
                                        className="text-xs text-[var(--ds-brand)] hover:underline"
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
                            </div>

                            <div className="grid gap-1.5">
                                <div className="flex items-center justify-between">
                                    <Label htmlFor="cms-meta-seo-title">Titre SEO</Label>
                                    <span className={cn('font-mono text-[12px]', effectiveSeoTitle.length > 65 ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-text-muted)]')}>
                                        {effectiveSeoTitle.length}/60
                                    </span>
                                </div>
                                <Input
                                    id="cms-meta-seo-title"
                                    maxLength={160}
                                    value={form.seo_title}
                                    onChange={(e) => patchField('seo_title', e.target.value)}
                                    placeholder={form.title || 'Utilise le titre de l’article par défaut'}
                                    className="text-xs"
                                />
                            </div>

                            <div className="grid gap-1.5">
                                <div className="flex items-center justify-between">
                                    <Label htmlFor="cms-meta-desc">Méta-description</Label>
                                    <span className={cn('font-mono text-[12px]', form.description.length > 165 ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-text-muted)]')}>
                                        {form.description.length}/160
                                    </span>
                                </div>
                                <Textarea
                                    id="cms-meta-desc"
                                    rows={3}
                                    maxLength={500}
                                    value={form.description}
                                    onChange={(e) => patchField('description', e.target.value)}
                                />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="cms-meta-keywords">Mots-clés SEO</Label>
                                <Input
                                    id="cms-meta-keywords"
                                    maxLength={400}
                                    value={form.seo_keywords}
                                    onChange={(e) => patchField('seo_keywords', e.target.value)}
                                    placeholder="formation logiciel, tutoriel ERP, onboarding"
                                    className="text-xs"
                                />
                            </div>

                            {/* Live Google SERP Preview */}
                            <div className="grid gap-1 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-3">
                                <span className="text-[12px] font-medium uppercase tracking-wider text-[var(--ds-text-muted)]">Aperçu Google</span>
                                <span className="truncate font-mono text-[12px] text-[var(--ds-text-muted)]">
                                    {window.location.host}{previewPath}
                                </span>
                                <span className="line-clamp-1 text-sm font-medium text-[var(--ds-brand)]">
                                    {effectiveSeoTitle} · DemoBox
                                </span>
                                <span className="line-clamp-2 text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                                    {form.description || 'Ajoutez une méta-description claire (130 à 160 caractères) pour maximiser le taux de clic.'}
                                </span>
                            </div>
                        </div>

                        <div className="border-t border-[var(--ds-border-divider)] pt-4">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="w-full text-[var(--ds-danger)]"
                                onClick={() => setDeleteOpen(true)}
                            >
                                <Trash2 aria-hidden />Supprimer l’article
                            </Button>
                        </div>
                    </div>
                </aside>
            )}

            {sideTab === 'ai' && (
                <aside className="flex min-h-0 w-full shrink-0 flex-col border-l border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] md:w-[380px]" data-testid="cms-ai-drawer">
                    <div className="flex h-12 shrink-0 items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] px-4">
                        <div className="flex min-w-0 items-center gap-2">
                            <Sparkles className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                            <h2 className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">Assistant rédactionnel IA</h2>
                        </div>
                        <IconButton size="sm" label="Fermer le panneau" onClick={() => setSideTab(null)}>
                            <X />
                        </IconButton>
                    </div>

                    <div className="chat-scroll grid min-h-0 flex-1 content-start gap-4 overflow-y-auto p-4">
                        <p className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                            Générez un article complet, restructurez en étapes ou enrichissez le contenu. Vous pouvez aussi sélectionner un passage dans l’éditeur pour le réécrire en direct.
                        </p>

                        <div className="grid gap-1.5">
                            {AI_PRESETS.map((preset) => (
                                <button
                                    key={preset.label}
                                    type="button"
                                    disabled={aiBusy}
                                    onClick={() => runDocumentAi(preset.prompt)}
                                    className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] px-3 py-2 text-left text-xs font-medium text-[var(--ds-text-primary)] transition-colors hover:border-[var(--ds-brand)]/40 hover:bg-[var(--ds-fill-ghost-hover)] disabled:opacity-50"
                                >
                                    <span>{preset.label}</span>
                                    <Sparkles className="size-3.5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                </button>
                            ))}
                        </div>

                        <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-3">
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
                                {!aiBusy && <Sparkles aria-hidden />}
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
                    </div>
                </aside>
            )}

            <InsertVideoDialog
                open={videoOpen}
                onOpenChange={setVideoOpen}
                onInsert={handleInsertVideo}
            />

            <NewArticleDialog
                open={createOpen}
                onOpenChange={setCreateOpen}
                defaultSection={form.section}
                onCreated={(created) => navigate(`/admin/cms/${created.id}`)}
            />

            <Dialog open={deleteOpen} onOpenChange={setDeleteOpen}>
                <DialogContent title="Supprimer cet article ?" className="max-w-md">
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        « {form.title || 'Sans titre'} » sera retiré définitivement du CMS et du site vitrine.
                    </p>
                    <div className="mt-4 flex justify-end gap-2">
                        <Button type="button" variant="outline" onClick={() => setDeleteOpen(false)}>Annuler</Button>
                        <Button type="button" variant="destructive" busy={deleting} onClick={handleDelete}>Supprimer</Button>
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}
