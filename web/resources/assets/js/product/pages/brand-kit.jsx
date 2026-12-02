import { useEffect, useRef, useState } from 'react';
import {
    Brush, Camera, Check, CircleCheck, ExternalLink, FileText, Globe, Image as ImageIcon, Laptop, LayoutGrid, Loader2, MessageSquare, Palette, Paperclip, Plus, Sparkles, Tag, Trash2, Type, Upload, X,
} from 'lucide-react';
import { toast } from 'sonner';
import { LoadError, Loading } from '../common';
import { api, cn, humanError, upload, useResource } from '../lib';
import { UnfoldSidebar, useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Textarea } from '../ui/input';

const EXTRACT_STEPS_WEB = [
    'Analyse du site web',
    'Extraction de la palette de couleurs',
    'Recherche du logo',
    'Collecte des visuels',
    'Détection des typographies',
    'Rédaction de la voix de marque',
    'Assemblage du Brand Kit',
    'Finalisation',
];

const EXTRACT_STEPS_PDF = [
    'Lecture de la charte graphique',
    'Extraction de la palette de couleurs',
    'Repérage des typographies',
    'Analyse du positionnement',
    'Rédaction de la voix de marque',
    'Extraction des règles et tons',
    'Assemblage du Brand Kit',
    'Finalisation',
];

const COLOR_ROLES = [
    { value: 'primary', label: 'Principale' },
    { value: 'secondary', label: 'Secondaire' },
    { value: 'accent', label: 'Accent' },
    { value: 'background', label: 'Fond' },
    { value: 'surface', label: 'Surface' },
    { value: 'text', label: 'Texte' },
];

const FONT_ROLES = [
    { value: 'heading', label: 'Titres' },
    { value: 'body', label: 'Corps de texte' },
    { value: 'mono', label: 'Code / Technique' },
];

const NAV_GROUPS = [
    {
        label: null,
        items: [{ id: 'overview', label: 'Vue d\'ensemble', icon: LayoutGrid }],
    },
    {
        label: 'Fondations',
        items: [{ id: 'sources', label: 'Sources', icon: Paperclip }],
    },
    {
        label: 'Identité',
        items: [
            { id: 'logos', label: 'Logos', icon: Sparkles },
            { id: 'colors', label: 'Couleurs', icon: Palette },
            { id: 'fonts', label: 'Typographies', icon: Type },
        ],
    },
    {
        label: 'Médias',
        items: [
            { id: 'photography', label: 'Photographies', icon: Camera },
            { id: 'backgrounds', label: 'Arrière-plans', icon: ImageIcon },
            { id: 'illustrations', label: 'Illustrations', icon: Brush },
            { id: 'product', label: 'Produit', icon: Laptop },
        ],
    },
    {
        label: 'Message',
        items: [
            { id: 'voice', label: 'Voix', icon: MessageSquare },
            { id: 'tones', label: 'Tons', icon: Tag },
        ],
    },
    {
        label: 'Éléments sur mesure',
        items: [{ id: 'custom', label: 'Règles de marque', icon: Plus }],
    },
];

function formatBytes(bytes) {
    if (!bytes) return '';
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`;
    if (bytes >= 1024) return `${Math.round(bytes / 1024)} ko`;
    return `${bytes} o`;
}

function makeId() {
    return (typeof crypto !== 'undefined' && crypto.randomUUID) ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

/** Arcade-style Brand Kit setup & extraction modal (Website URL OR PDF/DOCX brand guidelines). */
function BrandSetupModal({ open, onOpenChange, workspaceId, initialTab = 'website', onExtracted }) {
    const [tab, setTab] = useState(initialTab);
    const [url, setUrl] = useState('');
    const [authorized, setAuthorized] = useState(true);
    const [docFile, setDocFile] = useState(null);
    const [extracting, setExtracting] = useState(false);
    const [stepIdx, setStepIdx] = useState(0);
    const [error, setError] = useState(null);
    const fileInput = useRef(null);

    useEffect(() => {
        if (open) {
            setTab(initialTab);
            setError(null);
            setExtracting(false);
            setStepIdx(0);
        }
    }, [open, initialTab]);

    useEffect(() => {
        if (!extracting) return undefined;
        const steps = tab === 'pdf' ? EXTRACT_STEPS_PDF : EXTRACT_STEPS_WEB;
        const timer = setInterval(() => {
            setStepIdx((cur) => (cur < steps.length - 2 ? cur + 1 : cur));
        }, 1100);
        return () => clearInterval(timer);
    }, [extracting, tab]);

    const runExtract = async (e) => {
        e?.preventDefault();
        setError(null);
        if (tab === 'website') {
            if (!url.trim()) {
                setError('Indiquez l\'adresse de votre site web (ex. votre-entreprise.com).');
                return;
            }
            if (!authorized) {
                setError('Veuillez confirmer l\'autorisation avant de lancer l\'extraction.');
                return;
            }
        } else if (!docFile) {
            setError('Sélectionnez un PDF, DOCX ou fichier texte de charte graphique.');
            return;
        }

        setExtracting(true);
        setStepIdx(0);
        try {
            let res;
            if (tab === 'website') {
                res = await api('POST', `/api/workspaces/${workspaceId}/brand-kit/extract`, { url: url.trim() });
            } else {
                const form = new FormData();
                form.append('file', docFile, docFile.name);
                res = await upload(`/api/workspaces/${workspaceId}/brand-kit/extract`, form);
            }
            setStepIdx(EXTRACT_STEPS_WEB.length - 1);
            await new Promise((r) => setTimeout(r, 350));
            onExtracted?.(res.data);
            toast.success('Brand Kit extrait et mis à jour !');
            setUrl('');
            setDocFile(null);
            onOpenChange(false);
        } catch (err) {
            setError(humanError(err));
            setExtracting(false);
        }
    };

    const steps = tab === 'pdf' ? EXTRACT_STEPS_PDF : EXTRACT_STEPS_WEB;

    return (
        <Dialog open={open} onOpenChange={(next) => !extracting && onOpenChange(next)}>
            <DialogContent title="" className="max-w-xl p-8 sm:p-10" data-testid="brand-kit-setup-dialog">
                {extracting ? (
                    <div className="mx-auto flex max-w-sm flex-col items-center py-6" data-testid="brand-kit-extracting">
                        <ul className="grid w-full gap-3.5">
                            {steps.map((label, i) => {
                                const done = i < stepIdx;
                                const active = i === stepIdx;
                                return (
                                    <li key={label} className="flex items-center gap-3 text-sm">
                                        {done ? (
                                            <CircleCheck className="size-4 shrink-0 text-label-1" />
                                        ) : active ? (
                                            <Loader2 className="size-4 shrink-0 animate-spin text-label-1" />
                                        ) : (
                                            <span className="size-4 shrink-0 rounded-full border border-stroke" aria-hidden />
                                        )}
                                        <span className={cn(
                                            'transition-colors',
                                            done || active ? 'font-medium text-label-1' : 'text-label-4',
                                        )}>
                                            {label}
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                        <div className="mt-8 inline-flex items-center gap-2 rounded-full bg-label-1 px-4 py-2 text-xs font-medium text-surface shadow-sm">
                            <Check className="size-3.5" />
                            Extraction du Brand Kit en cours…
                        </div>
                    </div>
                ) : (
                    <div className="mx-auto flex max-w-md flex-col items-center text-center">
                        <h2 className="font-editorial text-2xl font-medium tracking-[-0.02em] text-label-1 sm:text-3xl">
                            Configurez votre marque
                        </h2>
                        <p className="mt-2 text-sm leading-6 text-label-2">
                            Ajoutez votre site web ou votre charte graphique (PDF) pour générer automatiquement un Brand Kit réutilisé dans toutes vos vidéos et formations.
                        </p>

                        {/* Clean mode tabs: Website vs PDF Guidelines */}
                        <div className="mt-6 inline-flex rounded-lg bg-fill-1/80 p-0.5 text-xs font-medium" role="tablist">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={tab === 'website'}
                                onClick={() => { setTab('website'); setError(null); }}
                                data-testid="brand-kit-tab-website"
                                className={cn(
                                    'inline-flex h-7 items-center gap-1.5 rounded-md px-3 transition-colors',
                                    tab === 'website' ? 'bg-surface text-label-1 shadow-2xs ring-1 ring-hairline' : 'text-label-2 hover:text-label-1',
                                )}
                            >
                                <Globe className="size-3.5" />
                                Site web
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={tab === 'pdf'}
                                onClick={() => { setTab('pdf'); setError(null); }}
                                data-testid="brand-kit-tab-pdf"
                                className={cn(
                                    'inline-flex h-7 items-center gap-1.5 rounded-md px-3 transition-colors',
                                    tab === 'pdf' ? 'bg-surface text-label-1 shadow-2xs ring-1 ring-hairline' : 'text-label-2 hover:text-label-1',
                                )}
                            >
                                <FileText className="size-3.5" />
                                Charte graphique (PDF)
                            </button>
                        </div>

                        {tab === 'website' ? (
                            <form className="mt-6 grid w-full gap-4 text-left" onSubmit={runExtract}>
                                <div className="flex items-center gap-2 rounded-2xl border border-stroke bg-surface p-1.5 shadow-[0_1px_2px_rgba(17,17,19,0.04)] focus-within:border-label-1">
                                    <span className="ml-1.5 grid size-8 shrink-0 place-items-center rounded-lg bg-surface-2 text-label-2">
                                        <Globe className="size-4" />
                                    </span>
                                    <Input
                                        value={url}
                                        onChange={(e) => setUrl(e.target.value)}
                                        placeholder="votre-entreprise.com"
                                        aria-label="Adresse du site web"
                                        data-testid="brand-kit-url-input"
                                        className="h-9 border-0 bg-transparent px-1 shadow-none focus-visible:ring-0"
                                    />
                                    <Button type="submit" size="sm" variant="outline" data-testid="brand-kit-extract-btn">
                                        Générer
                                    </Button>
                                </div>
                                <label className="flex cursor-pointer items-start gap-2.5 px-1 text-xs leading-5 text-label-2">
                                    <button
                                        type="button"
                                        role="checkbox"
                                        aria-checked={authorized}
                                        onClick={() => setAuthorized((v) => !v)}
                                        className={cn(
                                            'mt-0.5 grid size-4 shrink-0 place-items-center rounded border transition-colors',
                                            authorized ? 'border-label-1 bg-label-1 text-surface' : 'border-stroke bg-surface',
                                        )}
                                    >
                                        {authorized && <Check className="size-3" />}
                                    </button>
                                    <span>Je confirme être autorisé à extraire et utiliser l&apos;identité visuelle de ce site dans mon espace DemoBox.</span>
                                </label>
                            </form>
                        ) : (
                            <form className="mt-6 grid w-full gap-4 text-left" onSubmit={runExtract}>
                                <input
                                    ref={fileInput}
                                    type="file"
                                    accept=".pdf,.docx,.md,.txt,application/pdf"
                                    hidden
                                    data-testid="brand-kit-pdf-input"
                                    onChange={(e) => {
                                        const f = e.target.files?.[0];
                                        if (f) {
                                            setDocFile(f);
                                            setError(null);
                                        }
                                        e.target.value = '';
                                    }}
                                />
                                <button
                                    type="button"
                                    onClick={() => fileInput.current?.click()}
                                    onDragOver={(e) => e.preventDefault()}
                                    onDrop={(e) => {
                                        e.preventDefault();
                                        const f = e.dataTransfer.files?.[0];
                                        if (f) {
                                            setDocFile(f);
                                            setError(null);
                                        }
                                    }}
                                    className="flex flex-col items-center justify-center gap-2 rounded-2xl border border-dashed border-stroke bg-surface-2/45 px-6 py-8 text-center transition-colors hover:border-label-2 hover:bg-surface-2/80"
                                >
                                    <span className="grid size-10 place-items-center rounded-xl border border-hairline bg-surface text-label-2">
                                        {docFile ? <FileText className="size-5 text-primary" /> : <Upload className="size-5" />}
                                    </span>
                                    {docFile ? (
                                        <>
                                            <span className="max-w-full truncate text-sm font-medium text-label-1">{docFile.name}</span>
                                            <span className="text-xs text-label-3">{formatBytes(docFile.size)} · Cliquez pour changer</span>
                                        </>
                                    ) : (
                                        <>
                                            <span className="text-sm font-medium text-label-1">Déposez votre charte graphique ici</span>
                                            <span className="text-xs text-label-3">PDF, DOCX, Markdown ou texte (25 Mo max.)</span>
                                        </>
                                    )}
                                </button>
                                <Button type="submit" disabled={!docFile} className="w-full" data-testid="brand-kit-extract-pdf-btn">
                                    Extraire les éléments de marque
                                </Button>
                            </form>
                        )}

                        {error && (
                            <p className="mt-3 w-full rounded-xl border border-destructive/20 bg-destructive/5 px-3 py-2 text-left text-xs text-destructive">
                                {error}
                            </p>
                        )}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** Main Brand Kit Studio page (`/app/brand-kit`), modeled directly on Arcade's Brand Kit in Claude Pure White. */
export function BrandKitPage() {
    const { workspace } = useSession();
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/brand-kit`),
        `brand-kit-${workspace.id}`,
    );
    const [kit, setKit] = useState(null);
    const [section, setSection] = useState('overview');
    const [setupModal, setSetupModal] = useState({ open: false, tab: 'website' });
    const [saving, setSaving] = useState(false);
    const [uploadingCat, setUploadingCat] = useState(null);
    const [newColor, setNewColor] = useState({ name: '', hex: '#fa5d19', role: 'primary' });
    const [newFont, setNewFont] = useState({ name: '', family: '', role: 'heading' });
    const [newTone, setNewTone] = useState('');
    const [newPron, setNewPron] = useState({ term: '', phonetic: '' });
    const [newCustom, setNewCustom] = useState({ label: '', value: '' });
    const assetInput = useRef(null);
    const pendingAssetCat = useRef('photography');

    useEffect(() => {
        if (data?.data) {
            setKit(data.data);
        }
    }, [data]);

    const persist = async (nextKit, successMessage = 'Brand Kit enregistré.') => {
        setKit(nextKit);
        setSaving(true);
        try {
            const res = await api('PATCH', `/api/workspaces/${workspace.id}/brand-kit`, nextKit);
            if (res?.data) {
                setKit(res.data);
            }
            if (successMessage) {
                toast.success(successMessage);
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSaving(false);
        }
    };

    const triggerUploadAsset = (category) => {
        pendingAssetCat.current = category;
        assetInput.current?.click();
    };

    const handleAssetFile = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        const category = pendingAssetCat.current;
        setUploadingCat(category);
        try {
            const form = new FormData();
            form.append('file', file, file.name);
            form.append('category', category);
            form.append('name', file.name);
            const res = await upload(`/api/workspaces/${workspace.id}/brand-kit/assets`, form);
            if (res?.data) {
                setKit(res.data);
            }
            toast.success('Visuel ajouté au Brand Kit.');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setUploadingCat(null);
        }
    };

    if (loading && !kit) {
        return <div className="flex flex-1 items-center justify-center"><Loading /></div>;
    }
    if (error && !kit) {
        return <div className="p-6"><LoadError error={error} retry={reload} /></div>;
    }

    const current = kit || {
        sources: { links: [], files: [] },
        logos: [],
        colors: [],
        fonts: [],
        assets: { photography: [], backgrounds: [], illustrations: [], product: [] },
        messaging: { summary: '', voice: '', audience: '', tones: [], pronunciations: [] },
        custom_elements: [],
    };

    const isEmpty = current.sources.links.length === 0
        && current.sources.files.length === 0
        && current.colors.length === 0
        && current.fonts.length === 0
        && !current.messaging.voice;

    const addColor = (e) => {
        e.preventDefault();
        if (!/^#[0-9a-f]{6}$/i.test(newColor.hex.trim())) {
            toast.error('Saisissez une couleur hexadécimale valide (#RRGGBB).');
            return;
        }
        const next = {
            ...current,
            colors: [...current.colors, { id: makeId(), name: newColor.name.trim() || newColor.hex.toUpperCase(), hex: newColor.hex.toLowerCase(), role: newColor.role }],
        };
        setNewColor({ name: '', hex: '#111113', role: 'accent' });
        persist(next, 'Couleur ajoutée.');
    };

    const addFont = (e) => {
        e.preventDefault();
        if (!newFont.family.trim()) return;
        const next = {
            ...current,
            fonts: [...current.fonts, { id: makeId(), name: newFont.name.trim() || newFont.family.trim(), family: newFont.family.trim(), role: newFont.role }],
        };
        setNewFont({ name: '', family: '', role: 'body' });
        persist(next, 'Typographie ajoutée.');
    };

    const addTone = (e) => {
        e.preventDefault();
        const t = newTone.trim();
        if (!t || current.messaging.tones.includes(t)) return;
        const next = { ...current, messaging: { ...current.messaging, tones: [...current.messaging.tones, t] } };
        setNewTone('');
        persist(next, 'Ton ajouté.');
    };

    const addPronunciation = (e) => {
        e.preventDefault();
        if (!newPron.term.trim() || !newPron.phonetic.trim()) return;
        const next = {
            ...current,
            messaging: {
                ...current.messaging,
                pronunciations: [...current.messaging.pronunciations, { term: newPron.term.trim(), phonetic: newPron.phonetic.trim() }],
            },
        };
        setNewPron({ term: '', phonetic: '' });
        persist(next, 'Prononciation ajoutée.');
    };

    const addCustom = (e) => {
        e.preventDefault();
        if (!newCustom.label.trim() && !newCustom.value.trim()) return;
        const next = {
            ...current,
            custom_elements: [...current.custom_elements, { id: makeId(), label: newCustom.label.trim() || 'Règle', value: newCustom.value.trim() }],
        };
        setNewCustom({ label: '', value: '' });
        persist(next, 'Élément ajouté.');
    };

    const assetTitleMap = {
        photography: { title: 'Photographies', hint: 'Photos d\'équipe, d\'environnement ou de clients utilisables dans vos vidéos.' },
        backgrounds: { title: 'Arrière-plans', hint: 'Fonds neutres, textures et dégradés de marque pour vos scènes.' },
        illustrations: { title: 'Illustrations', hint: 'Icônes, schémas et visuels vectoriels de votre charte.' },
        product: { title: 'Produit', hint: 'Captures d\'écran produit, maquettes et interfaces de référence.' },
    };

    return (
        <div className="flex min-h-0 flex-1 flex-col bg-surface" data-testid="brand-kit-page">
            <input ref={assetInput} type="file" accept="image/*" hidden onChange={handleAssetFile} />

            {/* Top header bar */}
            <header className="flex h-12 shrink-0 items-center justify-between gap-3 border-b border-hairline px-4 sm:px-6">
                <div className="flex min-w-0 items-center gap-2">
                    <UnfoldSidebar />
                    <Palette className="size-4 shrink-0 text-label-2" aria-hidden />
                    <h1 className="truncate font-editorial text-lg font-medium text-label-1">Brand Kit</h1>
                    {!isEmpty && (
                        <span className="hidden items-center gap-1.5 rounded-full bg-success/10 px-2.5 py-0.5 text-[11px] font-medium text-success sm:inline-flex">
                            <span className="size-1.5 rounded-full bg-success" />
                            Actif dans le chat &amp; studio vidéo
                        </span>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => setSetupModal({ open: true, tab: 'pdf' })}
                        data-testid="brand-kit-import-pdf-btn"
                    >
                        <FileText className="size-3.5" />
                        Importer un PDF
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        onClick={() => setSetupModal({ open: true, tab: 'website' })}
                        data-testid="brand-kit-import-web-btn"
                    >
                        <Globe className="size-3.5" />
                        Extraire d&apos;un site
                    </Button>
                </div>
            </header>

            <div className="grid min-h-0 flex-1 lg:grid-cols-[232px_minmax(0,1fr)]">
                {/* Left Arcade-style Brand Kit sidebar */}
                <aside className="chat-scroll border-b border-hairline bg-ground/60 p-3 lg:overflow-y-auto lg:border-r lg:border-b-0">
                    <nav className="grid gap-4" aria-label="Sections du Brand Kit">
                        {NAV_GROUPS.map((group, gi) => (
                            <div key={gi} className="grid gap-0.5">
                                {group.label && (
                                    <p className="px-2.5 pb-1 text-[11px] font-medium text-label-3">{group.label}</p>
                                )}
                                {group.items.map(({ id, label, icon: Icon }) => {
                                    const active = section === id;
                                    return (
                                        <button
                                            key={id}
                                            type="button"
                                            onClick={() => setSection(id)}
                                            data-testid={`brand-kit-nav-${id}`}
                                            className={cn(
                                                'flex h-8 w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-[13.5px] transition-colors',
                                                active
                                                    ? 'bg-fill-2 font-medium text-label-1'
                                                    : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                                            )}
                                        >
                                            <Icon className="size-4 shrink-0" aria-hidden />
                                            <span className="truncate">{label}</span>
                                        </button>
                                    );
                                })}
                            </div>
                        ))}
                    </nav>
                </aside>

                {/* Right detail canvas */}
                <main className="chat-scroll min-h-0 flex-1 overflow-y-auto px-5 py-7 sm:px-9">
                    <div className="mx-auto max-w-4xl">
                        {section === 'overview' && (
                            <div className="grid gap-6">
                                {isEmpty && (
                                    <div className="flex flex-col items-center rounded-2xl border border-hairline bg-surface-2/45 px-6 py-12 text-center" data-testid="brand-kit-empty">
                                        <span className="grid size-12 place-items-center rounded-2xl border border-hairline bg-surface text-label-2 shadow-2xs">
                                            <Sparkles className="size-5 text-primary" />
                                        </span>
                                        <h2 className="mt-4 font-editorial text-2xl font-medium text-label-1">
                                            Créez votre Brand Kit en quelques secondes
                                        </h2>
                                        <p className="mt-1.5 max-w-md text-sm text-label-2">
                                            Importez l&apos;URL de votre site web ou votre charte graphique PDF : DemoBox extrait vos couleurs, polices, logos et votre ton pour toutes vos vidéos et formations.
                                        </p>
                                        <div className="mt-6 flex flex-wrap justify-center gap-2.5">
                                            <Button type="button" onClick={() => setSetupModal({ open: true, tab: 'website' })}>
                                                <Globe className="size-4" />
                                                Analyser mon site web
                                            </Button>
                                            <Button type="button" variant="outline" onClick={() => setSetupModal({ open: true, tab: 'pdf' })}>
                                                <FileText className="size-4" />
                                                Importer une charte PDF
                                            </Button>
                                        </div>
                                    </div>
                                )}

                                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                    {/* Colors preview card */}
                                    <button
                                        type="button"
                                        onClick={() => setSection('colors')}
                                        className="flex flex-col justify-between gap-4 rounded-2xl border border-hairline bg-surface p-5 text-left transition-colors hover:border-stroke hover:bg-surface-2/30"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-label-1">Couleurs</span>
                                            <span className="text-xs text-label-3">{current.colors.length}</span>
                                        </div>
                                        {current.colors.length > 0 ? (
                                            <div className="flex flex-wrap gap-2">
                                                {current.colors.slice(0, 6).map((c) => (
                                                    <span
                                                        key={c.id}
                                                        title={`${c.name} (${c.hex})`}
                                                        className="size-8 rounded-lg border border-black/10 shadow-2xs"
                                                        style={{ backgroundColor: c.hex }}
                                                    />
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="text-xs text-label-3">Aucune couleur définie</p>
                                        )}
                                    </button>

                                    {/* Fonts preview card */}
                                    <button
                                        type="button"
                                        onClick={() => setSection('fonts')}
                                        className="flex flex-col justify-between gap-4 rounded-2xl border border-hairline bg-surface p-5 text-left transition-colors hover:border-stroke hover:bg-surface-2/30"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-label-1">Typographies</span>
                                            <span className="text-xs text-label-3">{current.fonts.length}</span>
                                        </div>
                                        {current.fonts.length > 0 ? (
                                            <div className="grid gap-1">
                                                {current.fonts.slice(0, 2).map((f) => (
                                                    <span key={f.id} className="truncate text-sm font-medium text-label-1" style={{ fontFamily: f.family }}>
                                                        {f.family}
                                                    </span>
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="text-xs text-label-3">Aucune police définie</p>
                                        )}
                                    </button>

                                    {/* Logos preview card */}
                                    <button
                                        type="button"
                                        onClick={() => setSection('logos')}
                                        className="flex flex-col justify-between gap-4 rounded-2xl border border-hairline bg-surface p-5 text-left transition-colors hover:border-stroke hover:bg-surface-2/30"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-label-1">Logos</span>
                                            <span className="text-xs text-label-3">{current.logos.length}</span>
                                        </div>
                                        {current.logos.length > 0 ? (
                                            <div className="flex items-center gap-2">
                                                {current.logos.slice(0, 3).map((l) => (
                                                    <img key={l.id} src={l.url} alt={l.name} className="h-8 max-w-20 rounded-md border border-hairline bg-white object-contain p-1" />
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="text-xs text-label-3">Aucun logo importé</p>
                                        )}
                                    </button>

                                    {/* Sources preview card */}
                                    <button
                                        type="button"
                                        onClick={() => setSection('sources')}
                                        className="flex flex-col justify-between gap-4 rounded-2xl border border-hairline bg-surface p-5 text-left transition-colors hover:border-stroke hover:bg-surface-2/30"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-label-1">Sources</span>
                                            <span className="text-xs text-label-3">{current.sources.links.length + current.sources.files.length}</span>
                                        </div>
                                        <p className="truncate text-xs text-label-2">
                                            {current.sources.links[0]?.name || current.sources.files[0]?.name || 'Site web ou charte PDF'}
                                        </p>
                                    </button>

                                    {/* Voice & Tones card */}
                                    <button
                                        type="button"
                                        onClick={() => setSection('voice')}
                                        className="flex flex-col justify-between gap-3 rounded-2xl border border-hairline bg-surface p-5 text-left transition-colors hover:border-stroke hover:bg-surface-2/30 sm:col-span-2"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-label-1">Voix &amp; Tons</span>
                                            <span className="text-xs text-label-3">{current.messaging.tones.length} ton(s)</span>
                                        </div>
                                        <p className="line-clamp-2 text-xs leading-5 text-label-2">
                                            {current.messaging.voice || current.messaging.summary || 'Définissez le style éditorial, l\'audience cible et les prononciations voix off.'}
                                        </p>
                                        {current.messaging.tones.length > 0 && (
                                            <div className="flex flex-wrap gap-1.5">
                                                {current.messaging.tones.slice(0, 5).map((t) => (
                                                    <span key={t} className="rounded-full bg-surface-2 px-2.5 py-0.5 text-[11px] font-medium text-label-2">{t}</span>
                                                ))}
                                            </div>
                                        )}
                                    </button>
                                </div>
                            </div>
                        )}

                        {section === 'sources' && (
                            <div className="grid gap-8" data-testid="brand-kit-sources">
                                <div className="border-b border-hairline pb-4">
                                    <h2 className="font-editorial text-2xl font-medium text-label-1">Sources de marque</h2>
                                    <p className="mt-1 text-sm text-label-2">Sites web et documents utilisés pour alimenter et enrichir votre Brand Kit.</p>
                                </div>

                                {/* Links table (exact Arcade layout) */}
                                <section className="grid gap-3">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <h3 className="text-sm font-semibold text-label-1">Liens web</h3>
                                            <p className="text-xs text-label-3">Site vitrine, pages produit, centre d&apos;aide, documentation…</p>
                                        </div>
                                        <Button type="button" size="sm" variant="outline" onClick={() => setSetupModal({ open: true, tab: 'website' })}>
                                            <Plus className="size-3.5" />Ajouter un site
                                        </Button>
                                    </div>
                                    <div className="overflow-hidden rounded-xl border border-hairline bg-surface">
                                        <div className="grid grid-cols-[1fr_1.4fr_auto] border-b border-hairline bg-surface-2/50 px-4 py-2 text-xs font-medium text-label-3">
                                            <span>Nom</span>
                                            <span>URL</span>
                                            <span className="sr-only">Actions</span>
                                        </div>
                                        {current.sources.links.length === 0 ? (
                                            <p className="px-4 py-6 text-center text-xs text-label-3">Aucun lien web ajouté</p>
                                        ) : current.sources.links.map((l) => (
                                            <div key={l.id} className="grid grid-cols-[1fr_1.4fr_auto] items-center gap-3 border-b border-hairline px-4 py-3 text-sm last:border-b-0">
                                                <span className="flex min-w-0 items-center gap-2 font-medium text-label-1">
                                                    <Globe className="size-4 shrink-0 text-label-3" />
                                                    <span className="truncate">{l.name}</span>
                                                </span>
                                                <a href={l.url} target="_blank" rel="noopener noreferrer" className="inline-flex min-w-0 items-center gap-1 truncate text-xs text-label-2 hover:text-label-1">
                                                    <span className="truncate">{l.url}</span>
                                                    <ExternalLink className="size-3 shrink-0" />
                                                </a>
                                                <button
                                                    type="button"
                                                    aria-label="Supprimer ce lien"
                                                    onClick={() => persist({ ...current, sources: { ...current.sources, links: current.sources.links.filter((x) => x.id !== l.id) } }, 'Lien retiré.')}
                                                    className="grid size-7 place-items-center rounded-lg text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </section>

                                {/* Files table (exact Arcade layout) */}
                                <section className="grid gap-3">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <h3 className="text-sm font-semibold text-label-1">Fichiers (chartes graphiques &amp; guides)</h3>
                                            <p className="text-xs text-label-3">Charte graphique PDF, guide éditorial, pitch deck, fiche produit…</p>
                                        </div>
                                        <Button type="button" size="sm" variant="outline" onClick={() => setSetupModal({ open: true, tab: 'pdf' })}>
                                            <Plus className="size-3.5" />Importer un PDF
                                        </Button>
                                    </div>
                                    <div className="overflow-hidden rounded-xl border border-hairline bg-surface">
                                        <div className="grid grid-cols-[1fr_auto_auto] border-b border-hairline bg-surface-2/50 px-4 py-2 text-xs font-medium text-label-3">
                                            <span>Fichier</span>
                                            <span>Taille</span>
                                            <span className="sr-only">Actions</span>
                                        </div>
                                        {current.sources.files.length === 0 ? (
                                            <p className="px-4 py-6 text-center text-xs text-label-3">Aucun fichier importé</p>
                                        ) : current.sources.files.map((f) => (
                                            <div key={f.id} className="grid grid-cols-[1fr_auto_auto] items-center gap-4 border-b border-hairline px-4 py-3 text-sm last:border-b-0">
                                                <span className="flex min-w-0 items-center gap-2 font-medium text-label-1">
                                                    <FileText className="size-4 shrink-0 text-primary" />
                                                    <span className="truncate">{f.name}</span>
                                                </span>
                                                <span className="text-xs text-label-3">{formatBytes(f.size)}</span>
                                                <button
                                                    type="button"
                                                    aria-label="Supprimer ce fichier"
                                                    onClick={() => persist({ ...current, sources: { ...current.sources, files: current.sources.files.filter((x) => x.id !== f.id) } }, 'Fichier retiré.')}
                                                    className="grid size-7 place-items-center rounded-lg text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </section>
                            </div>
                        )}

                        {section === 'logos' && (
                            <div className="grid gap-6">
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline pb-4">
                                    <div>
                                        <h2 className="font-editorial text-2xl font-medium text-label-1">Logos</h2>
                                        <p className="mt-1 text-sm text-label-2">Versions principales, icônes et déclinaisons de votre logo.</p>
                                    </div>
                                    <Button type="button" size="sm" busy={uploadingCat === 'logos'} onClick={() => triggerUploadAsset('logos')}>
                                        <Upload className="size-3.5" />Ajouter un logo
                                    </Button>
                                </div>
                                {current.logos.length === 0 ? (
                                    <p className="rounded-2xl border border-hairline bg-surface-2/40 py-10 text-center text-sm text-label-3">
                                        Aucun logo dans votre Brand Kit. Importez un PNG/SVG ou extrayez-le depuis votre site web.
                                    </p>
                                ) : (
                                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                        {current.logos.map((logo) => (
                                            <div key={logo.id} className="group relative overflow-hidden rounded-2xl border border-hairline bg-surface">
                                                <div className="grid h-32 place-items-center bg-surface-2/45 p-5">
                                                    <img src={logo.url} alt={logo.name} className="max-h-20 max-w-full object-contain" />
                                                </div>
                                                <div className="flex items-center justify-between gap-2 border-t border-hairline px-3.5 py-2.5">
                                                    <span className="truncate text-xs font-medium text-label-1">{logo.name}</span>
                                                    <button
                                                        type="button"
                                                        aria-label="Retirer ce logo"
                                                        onClick={() => persist({ ...current, logos: current.logos.filter((x) => x.id !== logo.id) }, 'Logo retiré.')}
                                                        className="grid size-6 shrink-0 place-items-center rounded-md text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        {section === 'colors' && (
                            <div className="grid gap-6" data-testid="brand-kit-colors">
                                <div className="border-b border-hairline pb-4">
                                    <h2 className="font-editorial text-2xl font-medium text-label-1">Palette de couleurs</h2>
                                    <p className="mt-1 text-sm text-label-2">Couleurs exactes injectées dans la génération de vos vidéos, diapositives et documents.</p>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    {current.colors.map((c) => (
                                        <div key={c.id} className="overflow-hidden rounded-2xl border border-hairline bg-surface">
                                            <div className="h-20 w-full border-b border-hairline" style={{ backgroundColor: c.hex }} />
                                            <div className="flex items-center justify-between gap-2 px-3.5 py-2.5">
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium text-label-1">{c.name}</p>
                                                    <p className="text-xs text-label-3">
                                                        {c.hex.toUpperCase()} · {COLOR_ROLES.find((r) => r.value === c.role)?.label || c.role}
                                                    </p>
                                                </div>
                                                <button
                                                    type="button"
                                                    aria-label="Supprimer cette couleur"
                                                    onClick={() => persist({ ...current, colors: current.colors.filter((x) => x.id !== c.id) }, 'Couleur retirée.')}
                                                    className="grid size-7 shrink-0 place-items-center rounded-lg text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                <form onSubmit={addColor} className="flex flex-wrap items-end gap-2.5 rounded-2xl border border-hairline bg-surface-2/40 p-4">
                                    <label className="grid gap-1 text-xs font-medium text-label-2">
                                        Teinte
                                        <input
                                            type="color"
                                            value={newColor.hex}
                                            onChange={(e) => setNewColor((p) => ({ ...p, hex: e.target.value }))}
                                            className="h-9 w-12 cursor-pointer rounded-lg border border-stroke bg-surface p-0.5"
                                        />
                                    </label>
                                    <label className="grid min-w-[110px] gap-1 text-xs font-medium text-label-2">
                                        Hex
                                        <Input value={newColor.hex} onChange={(e) => setNewColor((p) => ({ ...p, hex: e.target.value }))} className="h-9 w-28 font-mono text-xs" />
                                    </label>
                                    <label className="grid min-w-[150px] flex-1 gap-1 text-xs font-medium text-label-2">
                                        Nom
                                        <Input value={newColor.name} onChange={(e) => setNewColor((p) => ({ ...p, name: e.target.value }))} placeholder="Ex. Bleu encre" className="h-9" />
                                    </label>
                                    <label className="grid gap-1 text-xs font-medium text-label-2">
                                        Rôle
                                        <select
                                            value={newColor.role}
                                            onChange={(e) => setNewColor((p) => ({ ...p, role: e.target.value }))}
                                            className="h-9 rounded-lg border border-stroke bg-surface px-2.5 text-sm text-label-1"
                                        >
                                            {COLOR_ROLES.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
                                        </select>
                                    </label>
                                    <Button type="submit" size="sm" busy={saving}>
                                        <Plus className="size-3.5" />Ajouter
                                    </Button>
                                </form>
                            </div>
                        )}

                        {section === 'fonts' && (
                            <div className="grid gap-6">
                                <div className="border-b border-hairline pb-4">
                                    <h2 className="font-editorial text-2xl font-medium text-label-1">Typographies</h2>
                                    <p className="mt-1 text-sm text-label-2">Polices utilisées pour vos titres, sous-titres et écrans vidéo.</p>
                                </div>
                                <div className="grid gap-3">
                                    {current.fonts.map((f) => (
                                        <div key={f.id} className="flex items-center justify-between gap-4 rounded-2xl border border-hairline bg-surface px-5 py-4">
                                            <div className="min-w-0">
                                                <p className="text-xs font-medium text-label-3">{FONT_ROLES.find((r) => r.value === f.role)?.label || f.role}</p>
                                                <p className="mt-0.5 truncate text-xl font-medium text-label-1" style={{ fontFamily: f.family }}>{f.family}</p>
                                                <p className="mt-1 truncate text-xs text-label-2" style={{ fontFamily: f.family }}>
                                                    Aa Bb Cc — Formez vos équipes avec des vidéos toujours à jour.
                                                </p>
                                            </div>
                                            <button
                                                type="button"
                                                aria-label="Supprimer cette police"
                                                onClick={() => persist({ ...current, fonts: current.fonts.filter((x) => x.id !== f.id) }, 'Typographie retirée.')}
                                                className="grid size-8 shrink-0 place-items-center rounded-lg text-label-3 hover:bg-fill-1 hover:text-destructive"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                                <form onSubmit={addFont} className="flex flex-wrap items-end gap-2.5 rounded-2xl border border-hairline bg-surface-2/40 p-4">
                                    <label className="grid min-w-[200px] flex-1 gap-1 text-xs font-medium text-label-2">
                                        Famille de police
                                        <Input value={newFont.family} onChange={(e) => setNewFont((p) => ({ ...p, family: e.target.value }))} placeholder="Ex. Inter, Source Serif 4, Plus Jakarta Sans…" className="h-9" />
                                    </label>
                                    <label className="grid gap-1 text-xs font-medium text-label-2">
                                        Usage
                                        <select
                                            value={newFont.role}
                                            onChange={(e) => setNewFont((p) => ({ ...p, role: e.target.value }))}
                                            className="h-9 rounded-lg border border-stroke bg-surface px-2.5 text-sm text-label-1"
                                        >
                                            {FONT_ROLES.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
                                        </select>
                                    </label>
                                    <Button type="submit" size="sm" busy={saving}>
                                        <Plus className="size-3.5" />Ajouter
                                    </Button>
                                </form>
                            </div>
                        )}

                        {['photography', 'backgrounds', 'illustrations', 'product'].includes(section) && (
                            <div className="grid gap-6">
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline pb-4">
                                    <div>
                                        <h2 className="font-editorial text-2xl font-medium text-label-1">{assetTitleMap[section].title}</h2>
                                        <p className="mt-1 text-sm text-label-2">{assetTitleMap[section].hint}</p>
                                    </div>
                                    <Button type="button" size="sm" busy={uploadingCat === section} onClick={() => triggerUploadAsset(section)}>
                                        <Upload className="size-3.5" />Importer une image
                                    </Button>
                                </div>
                                {(current.assets[section] || []).length === 0 ? (
                                    <p className="rounded-2xl border border-hairline bg-surface-2/40 py-10 text-center text-sm text-label-3">
                                        Aucun visuel dans cette catégorie pour le moment.
                                    </p>
                                ) : (
                                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                        {(current.assets[section] || []).map((img) => (
                                            <div key={img.id} className="overflow-hidden rounded-2xl border border-hairline bg-surface">
                                                <div className="aspect-video w-full overflow-hidden bg-surface-2">
                                                    <img src={img.url} alt={img.name} className="size-full object-cover" />
                                                </div>
                                                <div className="flex items-center justify-between gap-2 border-t border-hairline px-3 py-2">
                                                    <span className="truncate text-xs font-medium text-label-1">{img.name}</span>
                                                    <button
                                                        type="button"
                                                        aria-label="Supprimer cette image"
                                                        onClick={() => persist({
                                                            ...current,
                                                            assets: {
                                                                ...current.assets,
                                                                [section]: current.assets[section].filter((x) => x.id !== img.id),
                                                            },
                                                        }, 'Visuel retiré.')}
                                                        className="grid size-6 shrink-0 place-items-center rounded-md text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        {section === 'voice' && (
                            <div className="grid gap-6">
                                <div className="border-b border-hairline pb-4">
                                    <h2 className="font-editorial text-2xl font-medium text-label-1">Voix de marque</h2>
                                    <p className="mt-1 text-sm text-label-2">Guide éditorial et prononciations suivis par l&apos;assistant et les voix off vidéo.</p>
                                </div>

                                <div className="grid gap-4">
                                    <label className="grid gap-1.5 text-sm font-medium text-label-1">
                                        Positionnement &amp; résumé
                                        <Textarea
                                            rows={3}
                                            value={current.messaging.summary}
                                            onChange={(e) => setKit({ ...current, messaging: { ...current.messaging, summary: e.target.value } })}
                                            placeholder="En 1 à 2 phrases, ce que fait votre marque et ce qui la distingue…"
                                        />
                                    </label>
                                    <label className="grid gap-1.5 text-sm font-medium text-label-1">
                                        Voix éditoriale
                                        <Textarea
                                            rows={4}
                                            value={current.messaging.voice}
                                            onChange={(e) => setKit({ ...current, messaging: { ...current.messaging, voice: e.target.value } })}
                                            placeholder="Ex. Clair, concret, orienté terrain ; tutoiement banni, phrases courtes et verbes d'action…"
                                        />
                                    </label>
                                    <label className="grid gap-1.5 text-sm font-medium text-label-1">
                                        Audience cible
                                        <Input
                                            value={current.messaging.audience}
                                            onChange={(e) => setKit({ ...current, messaging: { ...current.messaging, audience: e.target.value } })}
                                            placeholder="Ex. Équipes opérations, responsables formation et PME francophones…"
                                        />
                                    </label>
                                    <div className="flex justify-end">
                                        <Button type="button" size="sm" busy={saving} onClick={() => persist(current, 'Voix de marque enregistrée.')}>
                                            Enregistrer
                                        </Button>
                                    </div>
                                </div>

                                {/* Pronunciations */}
                                <div className="grid gap-3 border-t border-hairline pt-6">
                                    <div>
                                        <h3 className="text-sm font-semibold text-label-1">Prononciations voix off</h3>
                                        <p className="text-xs text-label-3">Indiquez comment prononcer votre nom de marque, produits ou acronymes en audio.</p>
                                    </div>
                                    {current.messaging.pronunciations.length > 0 && (
                                        <div className="divide-y divide-hairline overflow-hidden rounded-xl border border-hairline bg-surface">
                                            {current.messaging.pronunciations.map((p, idx) => (
                                                <div key={`${p.term}-${idx}`} className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                                                    <span>
                                                        <strong className="font-medium text-label-1">{p.term}</strong>
                                                        <span className="mx-2 text-label-4">→</span>
                                                        <span className="text-label-2">{p.phonetic}</span>
                                                    </span>
                                                    <button
                                                        type="button"
                                                        aria-label="Retirer"
                                                        onClick={() => persist({
                                                            ...current,
                                                            messaging: {
                                                                ...current.messaging,
                                                                pronunciations: current.messaging.pronunciations.filter((_, i) => i !== idx),
                                                            },
                                                        }, 'Prononciation retirée.')}
                                                        className="grid size-7 place-items-center rounded-lg text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                    >
                                                        <X className="size-3.5" />
                                                    </button>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                    <form onSubmit={addPronunciation} className="flex flex-wrap gap-2">
                                        <Input value={newPron.term} onChange={(e) => setNewPron((p) => ({ ...p, term: e.target.value }))} placeholder="Terme (ex. DemoBox)" className="h-9 max-w-[200px]" />
                                        <Input value={newPron.phonetic} onChange={(e) => setNewPron((p) => ({ ...p, phonetic: e.target.value }))} placeholder="Prononciation (ex. Démo-Box)" className="h-9 min-w-[200px] flex-1" />
                                        <Button type="submit" size="sm" variant="outline">Ajouter</Button>
                                    </form>
                                </div>
                            </div>
                        )}

                        {section === 'tones' && (
                            <div className="grid gap-6">
                                <div className="border-b border-hairline pb-4">
                                    <h2 className="font-editorial text-2xl font-medium text-label-1">Tons de marque</h2>
                                    <p className="mt-1 text-sm text-label-2">Mots-clés de tonalité appliqués aux scripts, titres et narration.</p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {current.messaging.tones.map((t) => (
                                        <span key={t} className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-surface-2/70 px-3 py-1 text-sm text-label-1">
                                            {t}
                                            <button
                                                type="button"
                                                aria-label={`Retirer ${t}`}
                                                onClick={() => persist({
                                                    ...current,
                                                    messaging: { ...current.messaging, tones: current.messaging.tones.filter((x) => x !== t) },
                                                }, 'Ton retiré.')}
                                                className="text-label-3 hover:text-destructive"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </span>
                                    ))}
                                    {current.messaging.tones.length === 0 && (
                                        <p className="text-sm text-label-3">Aucun ton défini (ex. Clair, Pédagogue, Direct, Chaleureux).</p>
                                    )}
                                </div>
                                <form onSubmit={addTone} className="flex max-w-md gap-2">
                                    <Input value={newTone} onChange={(e) => setNewTone(e.target.value)} placeholder="Ajouter un ton (ex. Expert, Direct, Accessible…)" className="h-9" />
                                    <Button type="submit" size="sm">Ajouter</Button>
                                </form>
                            </div>
                        )}

                        {section === 'custom' && (
                            <div className="grid gap-6">
                                <div className="border-b border-hairline pb-4">
                                    <h2 className="font-editorial text-2xl font-medium text-label-1">Éléments sur mesure</h2>
                                    <p className="mt-1 text-sm text-label-2">Promesses clés, slogans, formulations obligatoires ou termes à éviter.</p>
                                </div>
                                {current.custom_elements.length > 0 && (
                                    <div className="grid gap-3">
                                        {current.custom_elements.map((el) => (
                                            <div key={el.id} className="flex items-start justify-between gap-3 rounded-2xl border border-hairline bg-surface p-4">
                                                <div className="min-w-0">
                                                    <p className="text-sm font-semibold text-label-1">{el.label}</p>
                                                    <p className="mt-1 whitespace-pre-line text-sm text-label-2">{el.value}</p>
                                                </div>
                                                <button
                                                    type="button"
                                                    aria-label="Supprimer"
                                                    onClick={() => persist({
                                                        ...current,
                                                        custom_elements: current.custom_elements.filter((x) => x.id !== el.id),
                                                    }, 'Élément retiré.')}
                                                    className="grid size-7 shrink-0 place-items-center rounded-lg text-label-3 hover:bg-fill-1 hover:text-destructive"
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                )}
                                <form onSubmit={addCustom} className="grid gap-3 rounded-2xl border border-hairline bg-surface-2/40 p-4">
                                    <Input value={newCustom.label} onChange={(e) => setNewCustom((p) => ({ ...p, label: e.target.value }))} placeholder="Titre (ex. Slogan, Mots interdits, Signature de fin…)" />
                                    <Textarea rows={3} value={newCustom.value} onChange={(e) => setNewCustom((p) => ({ ...p, value: e.target.value }))} placeholder="Contenu ou consigne à suivre…" />
                                    <div className="flex justify-end">
                                        <Button type="submit" size="sm" busy={saving}>
                                            <Plus className="size-3.5" />Ajouter cet élément
                                        </Button>
                                    </div>
                                </form>
                            </div>
                        )}
                    </div>
                </main>
            </div>

            <BrandSetupModal
                open={setupModal.open}
                onOpenChange={(open) => setSetupModal((s) => ({ ...s, open }))}
                workspaceId={workspace.id}
                initialTab={setupModal.tab}
                onExtracted={(nextKit) => {
                    setKit(nextKit);
                    setSection('overview');
                }}
            />
        </div>
    );
}
