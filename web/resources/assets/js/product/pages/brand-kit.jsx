import { useEffect, useRef, useState } from 'react';
import { IconBrush as Brush, IconCamera as Camera, IconCheck as Check, IconCircleCheck as CircleCheck, IconExternalLink as ExternalLink, IconFileText as FileText, IconWorld as Globe, IconPhoto as ImageIcon, IconDeviceLaptop as Laptop, IconLayoutGrid as LayoutGrid, IconLoader2 as Loader2, IconMessage as MessageSquare, IconPalette as Palette, IconPaperclip as Paperclip, IconPlus as Plus, IconSparkles as Sparkles, IconTag as Tag, IconTrash as Trash2, IconTypography as Type, IconUpload as Upload, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import {
    ActionMenuButton, EmptyState, Forbidden, LoadError, Loading, PageHeader, SideSubMenuLayout,
} from '../common';
import { api, canManage, canSeeTeams, cn, humanError, upload, useResource } from '../lib';
import { useSession } from '../shell';
import { notifyBrandKitUpdated } from '../visuals/use-brand-kit.js';
import { Button } from '../ui/button';
import { ColorPicker } from '../ui/color-picker';
import { Dialog, DialogContent } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { Input, Label, Textarea } from '../ui/input';
import { Alert, Badge, Card, Disclosure } from '../ui/misc';
import { Select } from '../ui/select';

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

const ASSET_META = {
    photography: { title: 'Photographies', hint: 'Photos d\'équipe, d\'environnement ou de clients réutilisables dans vos vidéos.' },
    backgrounds: { title: 'Arrière-plans', hint: 'Fonds neutres, textures et dégradés de marque pour vos scènes.' },
    illustrations: { title: 'Illustrations', hint: 'Icônes, schémas et visuels vectoriels issus de votre charte.' },
    product: { title: 'Produit', hint: 'Captures d\'écran produit, maquettes et interfaces de référence.' },
};

function formatBytes(bytes) {
    if (!bytes) return '';
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`;
    if (bytes >= 1024) return `${Math.round(bytes / 1024)} ko`;
    return `${bytes} o`;
}

function makeId() {
    return (typeof crypto !== 'undefined' && crypto.randomUUID)
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

function PaletteAudit({ colors }) {
    const [result, setResult] = useState(null);
    const [busy, setBusy] = useState(false);
    const sampleInput = useRef(null);
    const check = async (event) => {
        const file = event.target.files?.[0];
        if (!file) return;
        event.target.value = '';
        setBusy(true);
        setResult(null);
        try {
            const { samplePalette } = await import('./palette-audit');
            setResult({ name: file.name, frames: await samplePalette(file, colors) });
        } catch { setResult({ name: 'Lecture impossible. Essayez un PNG, un PDF non protégé, un MP4 ou un WebM compatible.' }); }
        finally { setBusy(false); }
    };
    return (
        <div className="grid gap-2 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span>Vérifier les couleurs sur une capture, un PDF ou un film</span>
                <Button type="button" variant="outline" size="sm" busy={busy} onClick={() => sampleInput.current?.click()}>Choisir un fichier</Button>
                <input ref={sampleInput} type="file" hidden accept="image/png,image/jpeg,image/webp,video/mp4,video/webm,application/pdf" onChange={check} />
            </div>
            <p className="text-xs text-[var(--ds-text-secondary)]">Analyse locale de 10 pages ou 3 images maximum. Une teinte voisine peut venir de la compression. Une correspondance ponctuelle ne garantit pas tout le style.</p>
            <div role="status">{busy ? 'Analyse en cours…' : result?.name}</div>
            {result?.frames?.map(({ label, colors: matches }) => (
                <Disclosure key={label} label={`${label} · Couleurs exactes ${matches.filter(m => m.exact).length}/${matches.length}`}>
                    {matches.map(({ hex, nearest, exact, delta }, index) => (
                        <p key={index}>{hex} · {exact ? `${exact} pixels exacts` : delta <= 12 ? `teinte proche ${nearest}` : 'absente de l’échantillon'}</p>
                    ))}
                </Disclosure>
            ))}
        </div>
    );
}

/** Arcade-inspired Brand Kit extraction dialog built strictly with DemoBox Dialog, Button, Input & semantic tokens. */
function BrandSetupModal({ open, onOpenChange, workspaceId, initialTab = 'website', onExtracted }) {
    const [tab, setTab] = useState(initialTab);
    const [url, setUrl] = useState('');
    const [authorized, setAuthorized] = useState(true);
    const [docFile, setDocFile] = useState(null);
    const [preview, setPreview] = useState(null);
    const [saving, setSaving] = useState(false);
    const [extracting, setExtracting] = useState(false);
    const [stepIdx, setStepIdx] = useState(0);
    const [error, setError] = useState(null);
    const fileInput = useRef(null);

    useEffect(() => {
        if (open) {
            setTab(initialTab);
            setPreview(null);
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
                res = await api('POST', `/api/workspaces/${workspaceId}/brand-kit/extract?preview=1`, { url: url.trim() });
            } else {
                const form = new FormData();
                form.append('file', docFile, docFile.name);
                res = await upload(`/api/workspaces/${workspaceId}/brand-kit/extract?preview=1`, form);
            }
            setStepIdx(EXTRACT_STEPS_WEB.length - 1);
            setPreview(res.data);
            setExtracting(false);
        } catch (err) {
            setError(humanError(err));
            setExtracting(false);
        }
    };

    const applyPreview = async () => {
        if (!preview || saving) return;
        setSaving(true);
        setError(null);
        try {
            const res = await api('PATCH', `/api/workspaces/${workspaceId}/brand-kit`, preview);
            onExtracted?.(res.data);
            toast.success('Brand Kit extrait et mis à jour.');
            setUrl('');
            setDocFile(null);
            onOpenChange(false);
        } catch (err) {
            setError(humanError(err));
        } finally {
            setSaving(false);
        }
    };

    const steps = tab === 'pdf' ? EXTRACT_STEPS_PDF : EXTRACT_STEPS_WEB;

    return (
        <Dialog open={open} onOpenChange={(next) => !extracting && !saving && onOpenChange(next)}>
            <DialogContent
                title={preview ? 'Vérifier le Brand Kit proposé' : extracting ? 'Extraction de votre marque' : 'Configurez votre marque'}
                description={preview ? "Voici le résultat de la fusion. La charte actuelle reste en place jusqu’à votre validation." : extracting
                    ? 'DemoBox analyse votre source pour assembler couleurs, typographies et voix éditoriale.'
                    : 'Indiquez votre site web ou importez votre charte graphique (PDF) pour alimenter automatiquement votre Brand Kit.'}
                className="max-w-lg"
                data-testid="brand-kit-setup-dialog"
            >
                {preview ? (
                    <div className="grid gap-4">
                        <div className="grid max-h-[50dvh] gap-3 overflow-y-auto">
                            <div className="flex flex-wrap gap-2">
                                {preview.colors.map((color) => (
                                    <span key={color.id || color.hex} className="flex items-center gap-1 text-sm">
                                        <span className="size-4 rounded-full" style={{ backgroundColor: color.hex }} />
                                        {color.name} {color.hex}
                                    </span>
                                ))}
                            </div>
                            <p className="text-sm">{preview.logos.length} logo(s) · {preview.fonts.map(f => f.family).join(', ') || 'Aucune typographie'}</p>
                            {[preview.messaging.summary, preview.messaging.voice, preview.messaging.audience].filter(Boolean).map((line, i) => <p key={i} className="text-sm">{line}</p>)}
                            {error && <p role="alert">{error}</p>}
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="ghost" disabled={saving} onClick={() => onOpenChange(false)}>Annuler</Button>
                            <Button busy={saving} onClick={applyPreview}>Appliquer à l’espace</Button>
                        </div>
                    </div>
                ) : extracting ? (
                    <div className="grid gap-5 py-2" data-testid="brand-kit-extracting">
                        <ul className="grid gap-3">
                            {steps.map((label, i) => {
                                const done = i < stepIdx;
                                const active = i === stepIdx;
                                return (
                                    <li key={label} className="flex items-center gap-3 text-sm">
                                        {done ? (
                                            <CircleCheck className="size-4 shrink-0 text-[var(--ds-green)]" />
                                        ) : active ? (
                                            <Loader2 className="size-4 shrink-0 animate-spin text-[var(--ds-brand)]" />
                                        ) : (
                                            <span className="size-4 shrink-0 rounded-full border border-[var(--ds-border)]" aria-hidden />
                                        )}
                                        <span className={cn(
                                            'transition-colors duration-150',
                                            done || active ? 'font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]/72',
                                        )}>
                                            {label}
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                        <div className="flex items-center gap-2 rounded-lg bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-xs font-medium text-[var(--ds-text-secondary)]">
                            <Check className="size-3.5 text-[var(--ds-green)]" aria-hidden />
                            <span>Extraction du Brand Kit en cours…</span>
                        </div>
                    </div>
                ) : (
                    <div className="grid gap-4">
                        <div className="inline-flex w-fit rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-1 text-xs font-medium" role="tablist">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={tab === 'website'}
                                onClick={() => { setTab('website'); setError(null); }}
                                data-testid="brand-kit-tab-website"
                                className={cn(
                                    'inline-flex hit h-7 items-center gap-1.5 rounded-[var(--ds-radius-xs)] px-3 transition-colors duration-[var(--ds-dur-hover)]',
                                    tab === 'website' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <Globe className="size-3.5" stroke={1.5} aria-hidden />
                                Site web
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={tab === 'pdf'}
                                onClick={() => { setTab('pdf'); setError(null); }}
                                data-testid="brand-kit-tab-pdf"
                                className={cn(
                                    'inline-flex hit h-7 items-center gap-1.5 rounded-[var(--ds-radius-xs)] px-3 transition-colors duration-[var(--ds-dur-hover)]',
                                    tab === 'pdf' ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <FileText className="size-3.5" stroke={1.5} aria-hidden />
                                Charte graphique (PDF)
                            </button>
                        </div>

                        {tab === 'website' ? (
                            <form className="grid gap-4" onSubmit={runExtract}>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="brand-kit-url">Adresse du site web</Label>
                                    <div className="flex items-center gap-2">
                                        <Input
                                            id="brand-kit-url"
                                            value={url}
                                            autoFocus
                                            onChange={(e) => setUrl(e.target.value)}
                                            placeholder="votre-entreprise.com"
                                            data-testid="brand-kit-url-input"
                                            className="flex-1"
                                        />
                                        <Button type="submit" data-testid="brand-kit-extract-btn">
                                            Générer
                                        </Button>
                                    </div>
                                </div>
                                <label className="flex cursor-pointer items-start gap-2.5 text-xs leading-5 text-[var(--ds-text-secondary)]">
                                    <button
                                        type="button"
                                        role="checkbox"
                                        aria-checked={authorized}
                                        onClick={() => setAuthorized((v) => !v)}
                                        className={cn(
                                            'mt-0.5 grid hit size-4 shrink-0 place-items-center rounded-sm border transition-colors',
                                            authorized ? 'border-[var(--ds-text-primary)] bg-[var(--ds-text-primary)] text-[var(--ds-surface-1)]' : 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)]',
                                        )}
                                    >
                                        {authorized && <Check className="size-3" />}
                                    </button>
                                    <span>Je confirme être autorisé à extraire et utiliser l&apos;identité visuelle de ce site dans mon espace DemoBox.</span>
                                </label>
                            </form>
                        ) : (
                            <form className="grid gap-4" onSubmit={runExtract}>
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
                                    className="flex flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-[var(--ds-border-strong)] bg-[var(--ds-fill-ghost-hover)]/60 px-6 py-8 text-center transition-colors duration-150 hover:border-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <span className="grid size-10 place-items-center rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)]">
                                        {docFile ? <FileText className="size-5 text-[var(--ds-brand)]" /> : <Upload className="size-5" />}
                                    </span>
                                    {docFile ? (
                                        <>
                                            <span className="max-w-full truncate text-sm font-medium text-[var(--ds-text-primary)]">{docFile.name}</span>
                                            <span className="text-xs text-[var(--ds-text-muted)]">{formatBytes(docFile.size)} · Cliquer pour remplacer</span>
                                        </>
                                    ) : (
                                        <>
                                            <span className="text-sm font-medium text-[var(--ds-text-primary)]">Déposez votre charte graphique ici</span>
                                            <span className="text-xs text-[var(--ds-text-muted)]">PDF, DOCX, Markdown ou texte (25 Mo max.)</span>
                                        </>
                                    )}
                                </button>
                                <div className="flex justify-end gap-2">
                                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Annuler</Button>
                                    <Button type="submit" disabled={!docFile} data-testid="brand-kit-extract-pdf-btn">
                                        Extraire les éléments de marque
                                    </Button>
                                </div>
                            </form>
                        )}

                        {error && <Alert variant="destructive">{error}</Alert>}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * Brand Kit Studio (`/app/brand-kit`): built strictly on DemoBox's PageHeader,
 * SideSubMenuLayout, Card, Badge, ColorPicker, Select, IconButton, and semantic tokens.
 */
export function BrandKitPage() {
    const { workspace, role } = useSession();
    const allowed = canSeeTeams(role);
    const canEdit = canManage(role);
    const { data, error, loading, reload } = useResource(
        () => (allowed ? api('GET', `/api/workspaces/${workspace.id}/brand-kit`) : null),
        `brand-kit-${workspace.id}:${allowed ? '1' : '0'}`,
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

    if (!allowed) {
        return <><PageHeader title="Brand Kit" /><Forbidden /></>;
    }

    const persist = async (nextKit, successMessage = 'Brand Kit enregistré.') => {
        if (!canEdit) return;
        setKit(nextKit);
        setSaving(true);
        try {
            const res = await api('PATCH', `/api/workspaces/${workspace.id}/brand-kit`, nextKit);
            if (res?.data) {
                setKit(res.data);
                notifyBrandKitUpdated(workspace.id, res.data);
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
                notifyBrandKitUpdated(workspace.id, res.data);
            }
            toast.success('Visuel ajouté au Brand Kit.');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setUploadingCat(null);
        }
    };

    const current = kit || {
        sources: { links: [], files: [] },
        logos: [],
        colors: [],
        fonts: [],
        assets: { photography: [], backgrounds: [], illustrations: [], product: [] },
        messaging: { summary: '', voice: '', audience: '', tones: [], pronunciations: [] },
        custom_elements: [],
    };

    const sourceCount = current.sources.links.length + current.sources.files.length;
    const isEmpty = sourceCount === 0
        && current.colors.length === 0
        && current.fonts.length === 0
        && !current.messaging.voice;

    const addColor = (e) => {
        e.preventDefault();
        if (!/^#[0-9a-f]{6}$/i.test((newColor.hex || '').trim())) {
            toast.error('Choisissez une couleur hexadécimale valide (#RRGGBB).');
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

    const navSections = [
        {
            label: null,
            items: [{ key: 'overview', icon: LayoutGrid, label: 'Vue d\'ensemble', testId: 'brand-kit-nav-overview' }],
        },
        {
            label: 'Fondations',
            items: [{ key: 'sources', icon: Paperclip, label: 'Sources', count: sourceCount || null, testId: 'brand-kit-nav-sources' }],
        },
        {
            label: 'Identité',
            items: [
                { key: 'logos', icon: Sparkles, label: 'Logos', count: current.logos.length || null, testId: 'brand-kit-nav-logos' },
                { key: 'colors', icon: Palette, label: 'Couleurs', count: current.colors.length || null, testId: 'brand-kit-nav-colors' },
                { key: 'fonts', icon: Type, label: 'Typographies', count: current.fonts.length || null, testId: 'brand-kit-nav-fonts' },
            ],
        },
        {
            label: 'Médias',
            items: [
                { key: 'photography', icon: Camera, label: 'Photographies', count: current.assets.photography.length || null, testId: 'brand-kit-nav-photography' },
                { key: 'backgrounds', icon: ImageIcon, label: 'Arrière-plans', count: current.assets.backgrounds.length || null, testId: 'brand-kit-nav-backgrounds' },
                { key: 'illustrations', icon: Brush, label: 'Illustrations', count: current.assets.illustrations.length || null, testId: 'brand-kit-nav-illustrations' },
                { key: 'product', icon: Laptop, label: 'Produit', count: current.assets.product.length || null, testId: 'brand-kit-nav-product' },
            ],
        },
        {
            label: 'Message',
            items: [
                { key: 'voice', icon: MessageSquare, label: 'Voix', testId: 'brand-kit-nav-voice' },
                { key: 'tones', icon: Tag, label: 'Tons', count: current.messaging.tones.length || null, testId: 'brand-kit-nav-tones' },
            ],
        },
        {
            label: 'Sur mesure',
            items: [
                { key: 'custom', icon: Plus, label: 'Règles de marque', count: current.custom_elements.length || null, testId: 'brand-kit-nav-custom' },
            ],
        },
    ];

    return (
        <div data-testid="brand-kit-page">
            <input ref={assetInput} type="file" accept="image/*" hidden onChange={handleAssetFile} />

            <header className="mb-6 flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                <div className="min-w-[min(100%,14rem)] flex-1">
                    <h1 className="font-editorial text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]">
                        Brand Kit
                    </h1>
                    <p className="mt-1 max-w-2xl text-[13.5px] leading-5 text-[var(--ds-text-secondary)]">
                        Couleurs, typographies, médias et voix éditoriale injectés automatiquement dans le chat et le studio vidéo.
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {!isEmpty && (
                        <Badge variant="success">
                            <span className="size-1.5 rounded-full bg-[var(--ds-green)]" aria-hidden />
                            Actif dans le studio
                        </Badge>
                    )}
                    {!canEdit && (
                        <Badge variant="outline">Lecture seule · Administrateur</Badge>
                    )}
                    {canEdit && (
                        <ActionMenuButton
                            label="Alimenter la marque"
                            testId="brand-kit-import-menu"
                            items={[
                                {
                                    key: 'website',
                                    icon: Globe,
                                    label: 'Extraire depuis un site web',
                                    testId: 'brand-kit-import-web-btn',
                                    onSelect: () => setSetupModal({ open: true, tab: 'website' }),
                                },
                                {
                                    key: 'pdf',
                                    icon: FileText,
                                    label: 'Importer une charte graphique (PDF)',
                                    testId: 'brand-kit-import-pdf-btn',
                                    onSelect: () => setSetupModal({ open: true, tab: 'pdf' }),
                                },
                            ]}
                        />
                    )}
                </div>
            </header>

            {loading && !kit ? (
                <Loading />
            ) : error && !kit ? (
                <LoadError error={error} retry={reload} />
            ) : (
                <SideSubMenuLayout
                    sections={navSections}
                    value={section}
                    onChange={setSection}
                    ariaLabel="Sections du Brand Kit"
                    testId="brand-kit-subnav"
                >
                    {section === 'overview' && (
                        <div className="grid gap-4">
                            {isEmpty && (
                                <EmptyState
                                    icon={Sparkles}
                                    title={canEdit ? 'Créez votre Brand Kit en quelques secondes' : 'Aucun Brand Kit configuré'}
                                    action={canEdit ? (
                                        <div className="flex flex-wrap justify-center gap-2">
                                            <Button
                                                type="button"
                                                onClick={() => setSetupModal({ open: true, tab: 'website' })}
                                                data-testid="brand-kit-empty-web"
                                            >
                                                <Globe />Analyser mon site web
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() => setSetupModal({ open: true, tab: 'pdf' })}
                                                data-testid="brand-kit-empty-pdf"
                                            >
                                                <FileText />Importer une charte PDF
                                            </Button>
                                        </div>
                                    ) : null}
                                >
                                    {canEdit
                                        ? 'Importez l\'adresse de votre site web ou votre charte graphique PDF : DemoBox extrait automatiquement vos couleurs, typographies, logos et votre ton pour toutes vos vidéos et formations.'
                                        : 'Demandez à un administrateur ou au propriétaire de configurer le Brand Kit de votre organisation.'}
                                </EmptyState>
                            )}

                            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <button
                                    type="button"
                                    onClick={() => setSection('colors')}
                                    className="flex flex-col justify-between gap-4 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">Couleurs</span>
                                        <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{current.colors.length}</span>
                                    </div>
                                    {current.colors.length > 0 ? (
                                        <div className="flex flex-wrap gap-2">
                                            {current.colors.slice(0, 6).map((c) => (
                                                <span
                                                    key={c.id}
                                                    aria-label={`${c.name} (${c.hex})`}
                                                    className="size-7 rounded-sm border border-[var(--ds-border)]"
                                                    style={{ backgroundColor: c.hex }}
                                                />
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-xs text-[var(--ds-text-muted)]">Aucune couleur définie</p>
                                    )}
                                </button>

                                <button
                                    type="button"
                                    onClick={() => setSection('fonts')}
                                    className="flex flex-col justify-between gap-4 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">Typographies</span>
                                        <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{current.fonts.length}</span>
                                    </div>
                                    {current.fonts.length > 0 ? (
                                        <div className="grid gap-0.5">
                                            {current.fonts.slice(0, 2).map((f) => (
                                                <span key={f.id} className="truncate text-sm font-medium text-[var(--ds-text-primary)]" style={{ fontFamily: f.family }}>
                                                    {f.family}
                                                </span>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-xs text-[var(--ds-text-muted)]">Aucune police définie</p>
                                    )}
                                </button>

                                <button
                                    type="button"
                                    onClick={() => setSection('logos')}
                                    className="flex flex-col justify-between gap-4 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">Logos</span>
                                        <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{current.logos.length}</span>
                                    </div>
                                    {current.logos.length > 0 ? (
                                        <div className="flex items-center gap-2">
                                            {current.logos.slice(0, 3).map((l) => (
                                                <img
                                                    key={l.id}
                                                    src={l.url}
                                                    alt={l.name}
                                                    className="h-8 max-w-20 rounded-sm border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] object-contain p-1"
                                                />
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-xs text-[var(--ds-text-muted)]">Aucun logo importé</p>
                                    )}
                                </button>

                                <button
                                    type="button"
                                    onClick={() => setSection('sources')}
                                    className="flex flex-col justify-between gap-4 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">Sources</span>
                                        <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{sourceCount}</span>
                                    </div>
                                    <p className="truncate text-xs text-[var(--ds-text-secondary)]">
                                        {current.sources.links[0]?.name || current.sources.files[0]?.name || 'Site web ou charte PDF'}
                                    </p>
                                </button>

                                <button
                                    type="button"
                                    onClick={() => setSection('voice')}
                                    className="flex flex-col justify-between gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] sm:col-span-2"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-medium text-[var(--ds-text-primary)]">Voix &amp; Tons</span>
                                        <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">
                                            {current.messaging.tones.length} {current.messaging.tones.length <= 1 ? 'ton' : 'tons'}
                                        </span>
                                    </div>
                                    <p className="line-clamp-2 text-xs leading-5 text-[var(--ds-text-secondary)]">
                                        {current.messaging.voice || current.messaging.summary || 'Définissez le style éditorial, l\'audience cible et les prononciations voix off.'}
                                    </p>
                                    {current.messaging.tones.length > 0 && (
                                        <div className="flex flex-wrap gap-1.5">
                                            {current.messaging.tones.slice(0, 5).map((t) => (
                                                <Badge key={t} variant="default">{t}</Badge>
                                            ))}
                                        </div>
                                    )}
                                </button>
                            </div>
                        </div>
                    )}

                    {section === 'sources' && (
                        <div className="grid gap-4" data-testid="brand-kit-sources">
                            <Card className="p-5 sm:p-6">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Liens web</h2>
                                        <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Site vitrine, pages produit, centre d&apos;aide ou documentation publique.</p>
                                    </div>
                                    {canEdit && (
                                        <Button type="button" size="sm" variant="outline" onClick={() => setSetupModal({ open: true, tab: 'website' })}>
                                            <Plus />Ajouter un site
                                        </Button>
                                    )}
                                </div>
                                {current.sources.links.length === 0 ? (
                                    <p className="mt-4 text-sm text-[var(--ds-text-muted)]">Aucun lien web ajouté pour le moment.</p>
                                ) : (
                                    <ul className="mt-4 divide-y divide-[var(--ds-border-divider)]">
                                        {current.sources.links.map((l) => (
                                            <li key={l.id} className="flex items-center justify-between gap-3 py-2.5 text-sm">
                                                <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                                    <Globe className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                                    <span className="truncate font-medium text-[var(--ds-text-primary)]">{l.name}</span>
                                                    <a
                                                        href={l.url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="hidden min-w-0 items-center gap-1 truncate text-xs text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)] sm:inline-flex"
                                                    >
                                                        <span className="truncate">{l.url}</span>
                                                        <ExternalLink className="size-3 shrink-0" />
                                                    </a>
                                                </div>
                                                {canEdit && (
                                                    <IconButton
                                                        size="sm"
                                                        label="Supprimer ce lien"
                                                        onClick={() => persist({
                                                            ...current,
                                                            sources: { ...current.sources, links: current.sources.links.filter((x) => x.id !== l.id) },
                                                        }, 'Lien retiré.')}
                                                    >
                                                        <Trash2 />
                                                    </IconButton>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Card>

                            <Card className="p-5 sm:p-6">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Fichiers (chartes graphiques &amp; guides)</h2>
                                        <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Charte graphique PDF, guide éditorial, pitch deck ou fiche produit.</p>
                                    </div>
                                    {canEdit && (
                                        <Button type="button" size="sm" variant="outline" onClick={() => setSetupModal({ open: true, tab: 'pdf' })}>
                                            <Plus />Importer un PDF
                                        </Button>
                                    )}
                                </div>
                                {current.sources.files.length === 0 ? (
                                    <p className="mt-4 text-sm text-[var(--ds-text-muted)]">Aucun fichier importé pour le moment.</p>
                                ) : (
                                    <ul className="mt-4 divide-y divide-[var(--ds-border-divider)]">
                                        {current.sources.files.map((f) => (
                                            <li key={f.id} className="flex items-center justify-between gap-3 py-2.5 text-sm">
                                                <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                                    <FileText className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                                    <span className="truncate font-medium text-[var(--ds-text-primary)]">{f.name}</span>
                                                    <span className="shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">{formatBytes(f.size)}</span>
                                                </div>
                                                {canEdit && (
                                                    <IconButton
                                                        size="sm"
                                                        label="Supprimer ce fichier"
                                                        onClick={() => persist({
                                                            ...current,
                                                            sources: { ...current.sources, files: current.sources.files.filter((x) => x.id !== f.id) },
                                                        }, 'Fichier retiré.')}
                                                    >
                                                        <Trash2 />
                                                    </IconButton>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Card>
                        </div>
                    )}

                    {section === 'logos' && (
                        <Card className="p-5 sm:p-6">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Logos</h2>
                                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Versions principales, icônes et déclinaisons de votre logo.</p>
                                </div>
                                {canEdit && (
                                    <Button type="button" size="sm" variant="outline" busy={uploadingCat === 'logos'} onClick={() => triggerUploadAsset('logos')}>
                                        <Upload />Ajouter un logo
                                    </Button>
                                )}
                            </div>
                            {current.logos.length === 0 ? (
                                <p className="mt-5 text-sm text-[var(--ds-text-muted)]">Aucun logo importé. Importez un PNG/SVG ou extrayez-le depuis votre site web.</p>
                            ) : (
                                <div className="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                    {current.logos.map((logo) => (
                                        <div key={logo.id} className="overflow-hidden rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                                            <div className="grid h-28 place-items-center bg-[var(--ds-fill-ghost-hover)] p-4">
                                                <img src={logo.url} alt={logo.name} className="max-h-18 max-w-full object-contain" />
                                            </div>
                                            <div className="flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] px-3 py-2">
                                                <span className="truncate text-xs font-medium text-[var(--ds-text-primary)]">{logo.name}</span>
                                                {canEdit && (
                                                    <IconButton
                                                        size="sm"
                                                        label="Retirer ce logo"
                                                        onClick={() => persist({ ...current, logos: current.logos.filter((x) => x.id !== logo.id) }, 'Logo retiré.')}
                                                    >
                                                        <Trash2 />
                                                    </IconButton>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </Card>
                    )}

                    {section === 'colors' && (
                        <Card className="grid gap-6 p-5 sm:p-6" data-testid="brand-kit-colors">
                            <div>
                                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Palette de couleurs</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Couleurs de référence pour les vidéos, diapositives et documents.</p>
                                {current.colors.length > 0 && <PaletteAudit key={JSON.stringify(current.colors)} colors={current.colors} />}
                            </div>

                            {current.colors.length > 0 && (
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    {current.colors.map((c) => (
                                        <div key={c.id} className="overflow-hidden rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                                            <div className="h-16 w-full border-b border-[var(--ds-border-divider)]" style={{ backgroundColor: c.hex }} />
                                            <div className="flex items-center justify-between gap-2 px-3 py-2">
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{c.name}</p>
                                                    <p className="font-mono text-xs uppercase text-[var(--ds-text-muted)]">
                                                        {c.hex} · <span className="font-sans normal-case">{COLOR_ROLES.find((r) => r.value === c.role)?.label || c.role}</span>
                                                    </p>
                                                </div>
                                                {canEdit && (
                                                    <IconButton
                                                        size="sm"
                                                        label="Supprimer cette couleur"
                                                        onClick={() => persist({ ...current, colors: current.colors.filter((x) => x.id !== c.id) }, 'Couleur retirée.')}
                                                    >
                                                        <Trash2 />
                                                    </IconButton>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {canEdit && (
                                <form onSubmit={addColor} className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-5 sm:grid-cols-[auto_1fr_150px_auto] sm:items-end">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-color-picker">Teinte</Label>
                                        <ColorPicker
                                            id="bk-color-picker"
                                            value={newColor.hex}
                                            onChange={(hex) => setNewColor((p) => ({ ...p, hex }))}
                                            aria-label="Choisir une teinte"
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-color-name">Nom</Label>
                                        <Input
                                            id="bk-color-name"
                                            value={newColor.name}
                                            onChange={(e) => setNewColor((p) => ({ ...p, name: e.target.value }))}
                                            placeholder="Ex. Bleu encre"
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-color-role">Rôle</Label>
                                        <Select
                                            id="bk-color-role"
                                            value={newColor.role}
                                            onValueChange={(v) => setNewColor((p) => ({ ...p, role: v }))}
                                            options={COLOR_ROLES}
                                        />
                                    </div>
                                    <Button type="submit" busy={saving}>
                                        <Plus />Ajouter
                                    </Button>
                                </form>
                            )}
                        </Card>
                    )}

                    {section === 'fonts' && (
                        <Card className="grid gap-6 p-5 sm:p-6">
                            <div>
                                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Typographies</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Polices utilisées pour vos titres, sous-titres et écrans vidéo.</p>
                            </div>

                            {current.fonts.length > 0 && (
                                <ul className="divide-y divide-[var(--ds-border-divider)]">
                                    {current.fonts.map((f) => (
                                        <li key={f.id} className="flex items-center justify-between gap-4 py-3.5 first:pt-0">
                                            <div className="min-w-0">
                                                <Badge variant="default">{FONT_ROLES.find((r) => r.value === f.role)?.label || f.role}</Badge>
                                                <p className="mt-1.5 truncate text-lg font-medium text-[var(--ds-text-primary)]" style={{ fontFamily: f.family }}>{f.family}</p>
                                                <p className="mt-0.5 truncate text-xs text-[var(--ds-text-secondary)]" style={{ fontFamily: f.family }}>
                                                    Aa Bb Cc — Formez vos équipes avec des vidéos toujours à jour.
                                                </p>
                                            </div>
                                            {canEdit && (
                                                <IconButton
                                                    size="sm"
                                                    label="Supprimer cette police"
                                                    onClick={() => persist({ ...current, fonts: current.fonts.filter((x) => x.id !== f.id) }, 'Typographie retirée.')}
                                                >
                                                    <Trash2 />
                                                </IconButton>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}

                            {canEdit && (
                                <form onSubmit={addFont} className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-5 sm:grid-cols-[1fr_180px_auto] sm:items-end">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-font-family">Famille de police</Label>
                                        <Input
                                            id="bk-font-family"
                                            value={newFont.family}
                                            onChange={(e) => setNewFont((p) => ({ ...p, family: e.target.value }))}
                                            placeholder="Ex. Inter, Source Serif 4, Instrument Serif…"
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-font-role">Usage</Label>
                                        <Select
                                            id="bk-font-role"
                                            value={newFont.role}
                                            onValueChange={(v) => setNewFont((p) => ({ ...p, role: v }))}
                                            options={FONT_ROLES}
                                        />
                                    </div>
                                    <Button type="submit" busy={saving}>
                                        <Plus />Ajouter
                                    </Button>
                                </form>
                            )}
                        </Card>
                    )}

                    {['photography', 'backgrounds', 'illustrations', 'product'].includes(section) && (
                        <Card className="p-5 sm:p-6">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{ASSET_META[section].title}</h2>
                                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{ASSET_META[section].hint}</p>
                                </div>
                                {canEdit && (
                                    <Button type="button" size="sm" variant="outline" busy={uploadingCat === section} onClick={() => triggerUploadAsset(section)}>
                                        <Upload />Importer une image
                                    </Button>
                                )}
                            </div>
                            {(current.assets[section] || []).length === 0 ? (
                                <p className="mt-5 text-sm text-[var(--ds-text-muted)]">Aucun visuel dans cette catégorie pour le moment.</p>
                            ) : (
                                <div className="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                    {(current.assets[section] || []).map((img) => (
                                        <div key={img.id} className="overflow-hidden rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                                            <div className="aspect-video w-full overflow-hidden bg-[var(--ds-fill-ghost-hover)]">
                                                <img src={img.url} alt={img.name} className="size-full object-cover" />
                                            </div>
                                            <div className="flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] px-3 py-2">
                                                <span className="truncate text-xs font-medium text-[var(--ds-text-primary)]">{img.name}</span>
                                                {canEdit && (
                                                    <IconButton
                                                        size="sm"
                                                        label="Supprimer cette image"
                                                        onClick={() => persist({
                                                            ...current,
                                                            assets: {
                                                                ...current.assets,
                                                                [section]: current.assets[section].filter((x) => x.id !== img.id),
                                                            },
                                                        }, 'Visuel retiré.')}
                                                    >
                                                        <Trash2 />
                                                    </IconButton>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </Card>
                    )}

                    {section === 'voice' && (
                        <div className="grid gap-4">
                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div>
                                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Voix de marque</h2>
                                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Guide éditorial suivi par l&apos;assistant et les voix off vidéo.</p>
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="bk-summary">Positionnement &amp; résumé</Label>
                                    <Textarea
                                        id="bk-summary"
                                        rows={3}
                                        readOnly={!canEdit}
                                        value={current.messaging.summary}
                                        onChange={(e) => canEdit && setKit({ ...current, messaging: { ...current.messaging, summary: e.target.value } })}
                                        placeholder="En 1 à 2 phrases, ce que fait votre marque et ce qui la distingue…"
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="bk-voice">Voix éditoriale</Label>
                                    <Textarea
                                        id="bk-voice"
                                        rows={4}
                                        readOnly={!canEdit}
                                        value={current.messaging.voice}
                                        onChange={(e) => canEdit && setKit({ ...current, messaging: { ...current.messaging, voice: e.target.value } })}
                                        placeholder="Ex. Clair, concret, orienté terrain ; phrases courtes et verbes d'action…"
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="bk-audience">Audience cible</Label>
                                    <Input
                                        id="bk-audience"
                                        readOnly={!canEdit}
                                        value={current.messaging.audience}
                                        onChange={(e) => canEdit && setKit({ ...current, messaging: { ...current.messaging, audience: e.target.value } })}
                                        placeholder="Ex. Équipes opérations, responsables formation et PME francophones…"
                                    />
                                </div>
                                {canEdit && (
                                    <div className="flex justify-end">
                                        <Button type="button" busy={saving} onClick={() => persist(current, 'Voix de marque enregistrée.')}>
                                            Enregistrer
                                        </Button>
                                    </div>
                                )}
                            </Card>

                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div>
                                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Prononciations voix off</h2>
                                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Indiquez comment prononcer votre marque, produits ou acronymes en audio.</p>
                                </div>
                                {current.messaging.pronunciations.length > 0 && (
                                    <ul className="divide-y divide-[var(--ds-border-divider)]">
                                        {current.messaging.pronunciations.map((p, idx) => (
                                            <li key={`${p.term}-${idx}`} className="flex items-center justify-between gap-3 py-2 text-sm">
                                                <span>
                                                    <strong className="font-medium text-[var(--ds-text-primary)]">{p.term}</strong>
                                                    <span className="mx-2 text-[var(--ds-text-muted)]/72">→</span>
                                                    <span className="text-[var(--ds-text-secondary)]">{p.phonetic}</span>
                                                </span>
                                                {canEdit && (
                                                    <IconButton
                                                        size="sm"
                                                        label="Retirer cette prononciation"
                                                        onClick={() => persist({
                                                            ...current,
                                                            messaging: {
                                                                ...current.messaging,
                                                                pronunciations: current.messaging.pronunciations.filter((_, i) => i !== idx),
                                                            },
                                                        }, 'Prononciation retirée.')}
                                                    >
                                                        <X />
                                                    </IconButton>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {canEdit && (
                                    <form onSubmit={addPronunciation} className="grid gap-2 sm:grid-cols-[180px_1fr_auto]">
                                        <Input
                                            value={newPron.term}
                                            onChange={(e) => setNewPron((p) => ({ ...p, term: e.target.value }))}
                                            placeholder="Terme (ex. DemoBox)"
                                        />
                                        <Input
                                            value={newPron.phonetic}
                                            onChange={(e) => setNewPron((p) => ({ ...p, phonetic: e.target.value }))}
                                            placeholder="Prononciation (ex. Démo-Box)"
                                        />
                                        <Button type="submit" variant="outline">Ajouter</Button>
                                    </form>
                                )}
                            </Card>
                        </div>
                    )}

                    {section === 'tones' && (
                        <Card className="grid gap-5 p-5 sm:p-6">
                            <div>
                                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Tons de marque</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Mots-clés de tonalité appliqués aux scripts, titres et narration.</p>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {current.messaging.tones.map((t) => (
                                    <Badge key={t} variant="outline" className="gap-1.5 py-1 pr-1.5 pl-2.5 text-xs text-[var(--ds-text-primary)]">
                                        <span>{t}</span>
                                        {canEdit && (
                                            <button
                                                type="button"
                                                aria-label={`Retirer ${t}`}
                                                onClick={() => persist({
                                                    ...current,
                                                    messaging: { ...current.messaging, tones: current.messaging.tones.filter((x) => x !== t) },
                                                }, 'Ton retiré.')}
                                                className="rounded-sm text-[var(--ds-text-muted)] transition-colors hover:text-[var(--ds-danger)]"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        )}
                                    </Badge>
                                ))}
                                {current.messaging.tones.length === 0 && (
                                    <p className="text-sm text-[var(--ds-text-muted)]">Aucun ton défini (ex. Clair, Pédagogue, Direct, Chaleureux).</p>
                                )}
                            </div>
                            {canEdit && (
                                <form onSubmit={addTone} className="flex max-w-md gap-2">
                                    <Input value={newTone} onChange={(e) => setNewTone(e.target.value)} placeholder="Ajouter un ton (ex. Expert, Direct…)" />
                                    <Button type="submit">Ajouter</Button>
                                </form>
                            )}
                        </Card>
                    )}

                    {section === 'custom' && (
                        <Card className="grid gap-5 p-5 sm:p-6">
                            <div>
                                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">Règles de marque sur mesure</h2>
                                <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">Promesses clés, slogans, formulations obligatoires ou termes à éviter.</p>
                            </div>
                            {current.custom_elements.length > 0 && (
                                <ul className="divide-y divide-[var(--ds-border-divider)]">
                                    {current.custom_elements.map((el) => (
                                        <li key={el.id} className="flex items-start justify-between gap-3 py-3 first:pt-0">
                                            <div className="min-w-0">
                                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{el.label}</p>
                                                <p className="mt-0.5 whitespace-pre-line text-sm text-[var(--ds-text-secondary)]">{el.value}</p>
                                            </div>
                                            {canEdit && (
                                                <IconButton
                                                    size="sm"
                                                    label="Supprimer cette règle"
                                                    onClick={() => persist({
                                                        ...current,
                                                        custom_elements: current.custom_elements.filter((x) => x.id !== el.id),
                                                    }, 'Élément retiré.')}
                                                >
                                                    <Trash2 />
                                                </IconButton>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {canEdit && (
                                <form onSubmit={addCustom} className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-5">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-custom-label">Titre</Label>
                                        <Input
                                            id="bk-custom-label"
                                            value={newCustom.label}
                                            onChange={(e) => setNewCustom((p) => ({ ...p, label: e.target.value }))}
                                            placeholder="Ex. Slogan, Mots interdits, Signature de fin…"
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="bk-custom-value">Consigne</Label>
                                        <Textarea
                                            id="bk-custom-value"
                                            rows={3}
                                            value={newCustom.value}
                                            onChange={(e) => setNewCustom((p) => ({ ...p, value: e.target.value }))}
                                            placeholder="Contenu ou règle éditoriale à respecter…"
                                        />
                                    </div>
                                    <div className="flex justify-end">
                                        <Button type="submit" busy={saving}>
                                            <Plus />Ajouter cet élément
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </Card>
                    )}
                </SideSubMenuLayout>
            )}

            <BrandSetupModal
                open={setupModal.open}
                onOpenChange={(open) => setSetupModal((s) => ({ ...s, open }))}
                workspaceId={workspace.id}
                initialTab={setupModal.tab}
                onExtracted={(nextKit) => {
                    setKit(nextKit);
                    notifyBrandKitUpdated(workspace.id, nextKit);
                    setSection('overview');
                }}
            />
        </div>
    );
}
