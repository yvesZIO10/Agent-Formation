import { useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { ArrowRight, Database, FileText, FileVideo, Film, Globe, Lightbulb, MessageCircleQuestion, Music, Presentation, Search, Sheet, Sparkles, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader } from '../common';
import { api, cn, dateOf, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { useConversations, useSession } from '../shell';
import { examples, templates } from '../templates';

const icons = { FileText, Sheet, Presentation, Database, Globe };

const MEDIUM_LABELS = {
    svg: 'Vectoriel',
    canvas: 'Canvas 2D',
    threejs: '3D Cinéma',
    hybrid_video: 'Vidéo + Motion',
    hybrid_images: 'Illustration',
};

function parseSwatch(swatch) {
    if (typeof swatch !== 'string') return ['#18181B', '#F4F4F5', '#2563EB'];
    const list = swatch.split(',').map((s) => s.trim()).filter(Boolean);
    return list.length >= 3 ? list : [list[0] || '#18181B', list[1] || '#F4F4F5', list[2] || '#2563EB'];
}

/** Crisp, zero-dependency compositional SVG preview reflecting each Style DNA archetype and palette. */
function StyleArtwork({ archetype, swatch }) {
    const [c0, c1, c2] = parseSwatch(swatch);
    const darkBg = ['#0', '#1', '#2'].some((p) => c0.startsWith(p));
    const fg = darkBg ? '#F8FAFC' : '#171717';
    const muted = darkBg ? 'rgba(255,255,255,0.16)' : 'rgba(23,23,23,0.12)';

    return (
        <svg viewBox="0 0 320 132" className="h-32 w-full rounded-t-xl border-b border-hairline" aria-hidden>
            <rect width="320" height="132" fill={c0} />
            {archetype === 'morph_pill' && (
                <>
                    <rect x="64" y="34" width="192" height="64" rx="22" fill={darkBg ? '#161B26' : '#FFFFFF'} stroke={muted} strokeWidth="1.5" />
                    <rect x="82" y="54" width="68" height="24" rx="12" fill={c1} />
                    <circle cx="138" cy="66" r="8" fill={c2} />
                    <rect x="164" y="57" width="70" height="7" rx="3.5" fill={fg} opacity="0.85" />
                    <rect x="164" y="70" width="46" height="5" rx="2.5" fill={fg} opacity="0.35" />
                    <polygon points="150,74 150,96 156,90 163,98 166,95 159,87 167,86" fill={fg} stroke={c0} strokeWidth="1.2" />
                </>
            )}
            {archetype === 'editorial_card' && (
                <>
                    <line x1="20" y1="22" x2="300" y2="22" stroke={muted} />
                    <rect x="20" y="13" width="44" height="4" rx="2" fill={c1} opacity="0.35" />
                    <rect x="266" y="13" width="34" height="4" rx="2" fill={c1} opacity="0.35" />
                    <rect x="38" y="38" width="128" height="12" rx="4" fill={c1} />
                    <rect x="38" y="56" width="94" height="9" rx="3" fill={c2} opacity="0.9" />
                    <rect x="192" y="34" width="100" height="76" rx="10" fill={c2} />
                    <circle cx="242" cy="72" r="20" fill={c0} opacity="0.9" />
                    <rect x="38" y="84" width="124" height="18" rx="9" fill={c1} opacity="0.1" />
                    {[48, 58, 68, 78, 88, 98, 108, 118, 128, 138, 148].map((x, i) => (
                        <rect key={x} x={x} y={93 - ((i % 4) + 1) * 3} width="4" height={((i % 4) + 1) * 6} rx="2" fill={c1} />
                    ))}
                </>
            )}
            {archetype === 'swiss_grid' && (
                <>
                    <line x1="112" y1="0" x2="112" y2="132" stroke={muted} />
                    <line x1="224" y1="0" x2="224" y2="132" stroke={muted} />
                    <line x1="0" y1="66" x2="320" y2="66" stroke={muted} />
                    <rect x="224" y="0" width="96" height="66" fill={c2} />
                    <rect x="18" y="20" width="80" height="18" fill={c1} />
                    <rect x="18" y="44" width="54" height="10" fill={c1} opacity="0.45" />
                    <rect x="128" y="80" width="170" height="22" fill={c1} />
                    <circle cx="272" cy="33" r="14" fill={c0} />
                </>
            )}
            {archetype === 'liquid_glass' && (
                <>
                    <defs>
                        <radialGradient id="lg1" cx="30%" cy="35%" r="60%">
                            <stop offset="0%" stopColor={c2} stopOpacity="0.85" />
                            <stop offset="100%" stopColor={c0} stopOpacity="0" />
                        </radialGradient>
                        <radialGradient id="lg2" cx="75%" cy="70%" r="55%">
                            <stop offset="0%" stopColor={c1} stopOpacity="0.55" />
                            <stop offset="100%" stopColor={c0} stopOpacity="0" />
                        </radialGradient>
                    </defs>
                    <rect width="320" height="132" fill="url(#lg1)" />
                    <rect width="320" height="132" fill="url(#lg2)" />
                    <rect x="74" y="28" width="172" height="76" rx="28" fill="rgba(255,255,255,0.16)" stroke="rgba(255,255,255,0.45)" strokeWidth="1.5" />
                    <circle cx="122" cy="66" r="22" fill="rgba(255,255,255,0.22)" stroke="rgba(255,255,255,0.6)" strokeWidth="1.2" />
                    <rect x="158" y="54" width="66" height="9" rx="4.5" fill="#FFFFFF" opacity="0.9" />
                    <rect x="158" y="70" width="44" height="6" rx="3" fill="#FFFFFF" opacity="0.5" />
                </>
            )}
            {archetype === 'camera_rail' && (
                <>
                    {[28, 60, 92, 124, 156, 188, 220, 252, 284].map((x) => (
                        [24, 56, 88, 114].map((y) => <circle key={`${x}-${y}`} cx={x} cy={y} r="1" fill="#FFFFFF" opacity="0.18" />)
                    ))}
                    <path d="M 46 82 C 110 82, 110 44, 174 44 C 228 44, 232 84, 274 84" fill="none" stroke={c2} strokeWidth="2.5" strokeDasharray="4 4" opacity="0.65" />
                    <rect x="26" y="66" width="68" height="32" rx="10" fill={c1} stroke={muted} />
                    <rect x="136" y="28" width="76" height="32" rx="10" fill={c1} stroke={c2} strokeWidth="1.5" />
                    <rect x="234" y="68" width="64" height="32" rx="10" fill={c1} stroke={muted} />
                    <circle cx="174" cy="44" r="7" fill="#FFFFFF" />
                </>
            )}
            {archetype === 'spatial_3d' && (
                <>
                    <polygon points="160,18 232,52 160,86 88,52" fill={c1} opacity="0.9" />
                    <polygon points="88,52 160,86 160,118 88,84" fill={c1} opacity="0.6" />
                    <polygon points="232,52 160,86 160,118 232,84" fill={c2} opacity="0.9" />
                    <line x1="160" y1="18" x2="160" y2="118" stroke={c0} strokeWidth="1" opacity="0.35" />
                    <circle cx="246" cy="34" r="8" fill={c2} opacity="0.85" />
                    <circle cx="72" cy="96" r="5" fill={c1} opacity="0.35" />
                </>
            )}
            {archetype === 'photo_bento' && (
                <>
                    <rect x="22" y="18" width="82" height="96" rx="10" fill={c1} opacity="0.18" />
                    <rect x="112" y="18" width="96" height="50" rx="10" fill={c2} />
                    <rect x="112" y="76" width="44" height="38" rx="8" fill={c1} opacity="0.28" />
                    <rect x="164" y="76" width="44" height="38" rx="8" fill={c1} opacity="0.14" />
                    <rect x="216" y="18" width="82" height="42" rx="10" fill={c1} opacity="0.24" />
                    <rect x="216" y="68" width="82" height="46" rx="10" fill={c1} opacity="0.15" />
                    <rect x="128" y="37" width="64" height="10" rx="5" fill={c0} />
                </>
            )}
            {archetype === 'data_curve' && (
                <>
                    {[30, 58, 86, 114].map((y) => <line key={y} x1="28" y1={y} x2="292" y2={y} stroke={muted} />)}
                    <path d="M 32 104 C 86 102, 114 82, 166 64 C 208 50, 240 28, 286 24" fill="none" stroke={c2} strokeWidth="3.5" strokeLinecap="round" />
                    <path d="M 32 104 C 86 102, 114 82, 166 64 C 208 50, 240 28, 286 24 L 286 114 L 32 114 Z" fill={c2} opacity="0.14" />
                    <circle cx="222" cy="40" r="6" fill={c2} stroke={c0} strokeWidth="2.5" />
                    <rect x="194" y="14" width="56" height="18" rx="6" fill={c1} />
                    <rect x="204" y="21" width="36" height="4" rx="2" fill={c0} />
                </>
            )}
            {archetype === 'blueprint_flow' && (
                <>
                    <rect x="24" y="44" width="68" height="44" rx="8" fill="none" stroke={c1} strokeWidth="1.5" opacity="0.55" />
                    <rect x="126" y="34" width="72" height="64" rx="10" fill={c2} opacity="0.18" stroke={c2} strokeWidth="1.8" />
                    <rect x="230" y="44" width="66" height="44" rx="8" fill="none" stroke={c1} strokeWidth="1.5" opacity="0.55" />
                    <line x1="92" y1="66" x2="126" y2="66" stroke={c2} strokeWidth="2" />
                    <line x1="198" y1="66" x2="230" y2="66" stroke={c2} strokeWidth="2" />
                    <circle cx="109" cy="66" r="4" fill={c2} />
                    <circle cx="214" cy="66" r="4" fill={c2} />
                    <rect x="142" y="58" width="40" height="6" rx="3" fill="#FFFFFF" />
                    <rect x="148" y="70" width="28" height="4" rx="2" fill={c2} />
                </>
            )}
            {archetype === 'mobile_frame' && (
                <>
                    <rect x="116" y="14" width="88" height="104" rx="18" fill={c1} />
                    <rect x="124" y="22" width="72" height="88" rx="12" fill={c0} />
                    <rect x="148" y="26" width="24" height="4" rx="2" fill={c1} opacity="0.35" />
                    <rect x="134" y="42" width="52" height="32" rx="6" fill={c2} opacity="0.2" stroke={c2} strokeWidth="1.2" />
                    <line x1="130" y1="58" x2="190" y2="58" stroke={c2} strokeWidth="2" />
                    <rect x="142" y="84" width="36" height="12" rx="6" fill={c2} />
                    <rect x="30" y="48" width="66" height="36" rx="10" fill="#FFFFFF" stroke={muted} />
                    <rect x="224" y="54" width="66" height="28" rx="10" fill={c2} opacity="0.16" stroke={c2} />
                </>
            )}
            {archetype === 'split_wipe' && (
                <>
                    <rect x="0" y="0" width="146" height="132" fill={c0} />
                    <rect x="146" y="0" width="174" height="132" fill={c1} />
                    <rect x="144" y="0" width="4" height="132" fill={c2} />
                    <circle cx="146" cy="66" r="11" fill={c2} />
                    <rect x="26" y="40" width="90" height="8" rx="4" fill="#FFFFFF" opacity="0.3" />
                    <rect x="26" y="56" width="72" height="8" rx="4" fill="#FFFFFF" opacity="0.2" />
                    <rect x="26" y="72" width="84" height="8" rx="4" fill="#FFFFFF" opacity="0.18" />
                    <rect x="176" y="42" width="112" height="48" rx="12" fill="#FFFFFF" stroke={c2} strokeWidth="1.5" />
                    <rect x="190" y="58" width="64" height="8" rx="4" fill={c0} />
                    <rect x="190" y="72" width="42" height="5" rx="2.5" fill={c2} />
                </>
            )}
            {archetype === 'cinema_overlay' && (
                <>
                    <defs>
                        <linearGradient id="co1" x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stopColor={c2} stopOpacity="0.45" />
                            <stop offset="100%" stopColor={c0} stopOpacity="0.95" />
                        </linearGradient>
                    </defs>
                    <rect width="320" height="132" fill="url(#co1)" />
                    <circle cx="228" cy="54" r="24" fill="#FFFFFF" opacity="0.14" />
                    <rect x="24" y="68" width="146" height="42" rx="10" fill="rgba(12,15,20,0.68)" stroke="rgba(255,255,255,0.18)" />
                    <rect x="36" y="80" width="86" height="8" rx="4" fill={c1} />
                    <rect x="36" y="94" width="54" height="5" rx="2.5" fill={c2} />
                    <rect x="24" y="20" width="44" height="14" rx="7" fill={c2} />
                </>
            )}
            {archetype === 'editorial_ink' && (
                <>
                    <rect x="24" y="18" width="272" height="96" rx="4" fill="none" stroke={c1} strokeWidth="1.2" opacity="0.35" />
                    <path d="M 48 92 Q 112 24 176 74 T 274 42" fill="none" stroke={c1} strokeWidth="2.5" />
                    <path d="M 48 98 Q 112 34 176 82 T 274 52" fill="none" stroke={c2} strokeWidth="1.5" opacity="0.8" />
                    <circle cx="176" cy="74" r="14" fill={c2} opacity="0.22" />
                    <rect x="44" y="30" width="92" height="9" rx="2" fill={c1} />
                    <rect x="44" y="45" width="58" height="5" rx="2" fill={c2} />
                </>
            )}
            {archetype === 'metamorphic_loop' && (
                <>
                    <circle cx="96" cy="66" r="28" fill="none" stroke={c2} strokeWidth="3" />
                    <rect x="132" y="38" width="56" height="56" rx="14" fill={c2} opacity="0.25" stroke={c1} strokeWidth="2" />
                    <polygon points="224,38 258,94 190,94" fill="none" stroke={c1} strokeWidth="2.5" opacity="0.85" />
                    <line x1="68" y1="66" x2="256" y2="66" stroke={c2} strokeWidth="1.5" strokeDasharray="3 4" />
                </>
            )}
        </svg>
    );
}

/** A tab of the page, in the pills of the reference design. */
function Tabs({ value, onChange, tabs }) {
    return (
        <div className="mb-6 flex flex-wrap gap-2" role="tablist">
            {tabs.map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.id}
                    onClick={() => onChange(tab.id)}
                    data-testid={`inspiration-tab-${tab.id}`}
                    className={cn(
                        'h-9 rounded-full border px-4 text-sm transition-colors duration-150',
                        value === tab.id ? 'border-transparent bg-fill-2 font-medium text-label-1' : 'border-stroke text-label-2 hover:bg-fill-1',
                    )}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

function Tile({ icon: Icon, title, meta, text, onClick, action }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="grid content-start gap-2 rounded-lg border border-stroke bg-surface p-4 text-left transition-[box-shadow,border-color] duration-150 hover:border-separator hover:shadow-float"
        >
            <span className="flex items-center gap-2 text-xs text-label-3">
                {Icon && <Icon className="size-4" />}
                {meta}
            </span>
            <span className="text-sm font-semibold text-label-1">{title}</span>
            {text && <span className="line-clamp-3 text-sm text-label-2">{text}</span>}
            {action && <span className="mt-1 text-sm text-primary">{action}</span>}
        </button>
    );
}

function StyleDnaGallery({ workspace, create }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/style-references`),
        `style-refs-${workspace.id}`,
    );
    const [category, setCategory] = useState('all');
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState(null);
    const [intention, setIntention] = useState('');

    const styles = data?.data || [];
    const categories = data?.categories || [];

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return styles.filter((s) => {
            if (category !== 'all' && s.category !== category) {
                return false;
            }
            if (!q) {
                return true;
            }
            const haystack = `${s.name} ${s.category} ${s.tagline} ${(s.best_for || []).join(' ')} ${MEDIUM_LABELS[s.recommended_medium] || ''}`.toLowerCase();
            return haystack.includes(q);
        });
    }, [styles, category, query]);

    if (loading && !data) {
        return <Loading />;
    }
    if (error && !data) {
        return <LoadError error={error} retry={reload} />;
    }

    const launchWithStyle = (style, customIntention) => {
        const cleanIntent = (customIntention || '').trim();
        const prompt = cleanIntent
            ? `Crée une vidéo dans la direction artistique « ${style.name} » (réf. style_id: ${style.id}) — injecte uniquement son style visuel, cinétique et sonore dans mon sujet : ${cleanIntent}`
            : `Je veux créer une vidéo dans la direction artistique « ${style.name} » (réf. style_id: ${style.id}). Voici mon sujet : `;
        setSelected(null);
        setIntention('');
        create(prompt);
    };

    const dnaFields = selected?.style_dna ? [
        ['Concept & fil conducteur', selected.style_dna.concept_pattern],
        ['Palette & surfaces', selected.style_dna.palette_and_surface],
        ['Typographie', selected.style_dna.typography],
        ['Continuité & caméra', selected.style_dna.camera_and_continuity],
        ['Physique du mouvement', selected.style_dna.motion_physics],
        ['Son & musique', selected.style_dna.audio_and_music],
        ['Anti-clichés', selected.style_dna.anti_cliches],
    ].filter(([, v]) => Boolean(v)) : [];

    return (
        <div className="grid gap-5" data-testid="style-dna-gallery">
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative min-w-56 flex-1 sm:max-w-xs">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-label-3" />
                    <input
                        type="search"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Filtrer par usage, style, ambiance…"
                        data-testid="style-search-input"
                        className="h-9 w-full rounded-full border border-stroke bg-surface pr-3 pl-9 text-sm text-label-1 placeholder:text-label-4 focus:border-separator focus:outline-none"
                    />
                </div>
                <div className="flex flex-wrap gap-1.5">
                    {['all', ...categories].map((cat) => (
                        <button
                            key={cat}
                            type="button"
                            onClick={() => setCategory(cat)}
                            data-testid={`style-cat-${cat}`}
                            className={cn(
                                'h-8 rounded-full px-3 text-xs font-medium transition-colors',
                                category === cat ? 'bg-primary text-primary-foreground' : 'bg-fill-1 text-label-2 hover:bg-fill-2 hover:text-label-1',
                            )}
                        >
                            {cat === 'all' ? `Toutes (${styles.length})` : cat}
                        </button>
                    ))}
                </div>
            </div>

            {filtered.length === 0 ? (
                <EmptyState icon={Sparkles} title="Aucune direction ne correspond">
                    Essayez un autre mot-clé ou affichez toutes les directions vidéo.
                </EmptyState>
            ) : (
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {filtered.map((style) => {
                        const colors = parseSwatch(style.swatch);
                        return (
                            <button
                                key={style.id}
                                type="button"
                                onClick={() => { setSelected(style); setIntention(''); }}
                                data-testid={`style-card-${style.id}`}
                                className="group flex flex-col overflow-hidden rounded-xl border border-stroke bg-surface text-left transition-[box-shadow,border-color,transform] duration-150 hover:border-separator hover:shadow-float"
                            >
                                <StyleArtwork archetype={style.visual_archetype} swatch={style.swatch} />
                                <div className="flex flex-1 flex-col gap-2 p-4">
                                    <div className="flex items-center gap-2 text-[11px] text-label-3">
                                        <span className="rounded-full bg-fill-1 px-2 py-0.5 font-medium text-label-2">{style.category}</span>
                                        <span>{MEDIUM_LABELS[style.recommended_medium] || style.recommended_medium}</span>
                                        <span>· {style.recommended_aspect}</span>
                                        <span className="ml-auto inline-flex items-center -space-x-1" aria-hidden>
                                            {colors.map((hex, i) => (
                                                <span key={`${hex}-${i}`} className="size-3.5 rounded-full ring-2 ring-surface" style={{ backgroundColor: hex }} />
                                            ))}
                                        </span>
                                    </div>
                                    <p className="text-[15px] font-semibold text-label-1">{style.name}</p>
                                    <p className="line-clamp-2 flex-1 text-xs leading-5 text-label-2">{style.tagline}</p>
                                    <span className="mt-1 inline-flex items-center gap-1 text-xs font-medium text-primary">
                                        Injecter ce style dans mon sujet
                                        <ArrowRight className="size-3.5 transition-transform group-hover:translate-x-0.5" />
                                    </span>
                                </div>
                            </button>
                        );
                    })}
                </div>
            )}

            {selected && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={selected.name}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
                    onClick={() => setSelected(null)}
                    data-testid="style-dna-modal"
                >
                    <div
                        className="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl border border-stroke bg-surface shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="relative">
                            <StyleArtwork archetype={selected.visual_archetype} swatch={selected.swatch} />
                            <button
                                type="button"
                                onClick={() => setSelected(null)}
                                aria-label={__('Close')}
                                className="absolute top-3 right-3 grid size-8 place-items-center rounded-full bg-black/60 text-white hover:bg-black/80"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <div className="grid min-h-0 flex-1 gap-4 overflow-y-auto p-5">
                            <div className="grid gap-1">
                                <div className="flex flex-wrap items-center gap-2 text-xs text-label-3">
                                    <span className="rounded-full bg-fill-1 px-2.5 py-0.5 font-medium text-label-2">{selected.category}</span>
                                    <span className="inline-flex items-center gap-1"><Film className="size-3.5" />{MEDIUM_LABELS[selected.recommended_medium] || selected.recommended_medium}</span>
                                    <span>· Format {selected.recommended_aspect}</span>
                                    <span className="inline-flex items-center gap-1"><Music className="size-3.5" />{selected.bpm_range}</span>
                                </div>
                                <h2 className="text-lg font-semibold text-label-1">{selected.name}</h2>
                                <p className="text-sm text-label-2">{selected.tagline}</p>
                            </div>

                            <div className="grid gap-2 rounded-xl border border-hairline bg-fill-1/50 p-3.5">
                                <p className="text-xs font-semibold text-label-1">ADN artistique injecté dans votre sujet</p>
                                <dl className="grid gap-2 text-xs">
                                    {dnaFields.map(([label, value]) => (
                                        <div key={label} className="grid gap-0.5">
                                            <dt className="font-medium text-label-2">{label}</dt>
                                            <dd className="leading-relaxed text-label-3">{value}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </div>

                            <div className="grid gap-1.5">
                                <label htmlFor="style-intention" className="text-xs font-medium text-label-1">
                                    Votre sujet ou intention (optionnel — modifiable ensuite dans le chat)
                                </label>
                                <textarea
                                    id="style-intention"
                                    rows={2}
                                    value={intention}
                                    onChange={(e) => setIntention(e.target.value)}
                                    placeholder="Ex. Présenter notre nouvel outil de validation des notes de frais en 20 secondes…"
                                    data-testid="style-intention-input"
                                    className="w-full resize-none rounded-xl border border-stroke bg-surface px-3.5 py-2.5 text-sm text-label-1 placeholder:text-label-4 focus:border-primary focus:outline-none"
                                />
                            </div>
                        </div>

                        <div className="flex items-center justify-end gap-2 border-t border-hairline bg-fill-1/30 px-5 py-3">
                            <Button type="button" variant="outline" size="sm" onClick={() => setSelected(null)}>
                                Fermer
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => launchWithStyle(selected, intention)}
                                data-testid="style-launch-btn"
                            >
                                <Sparkles className="size-3.5" />
                                Créer dans ce style
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

/** What the creator asks the agent, written for them: they read it, then send it. */
function askedPrompt(group) {
    const others = group.phrasings.length > 0 ? ` (${group.phrasings.map((p) => `« ${p} »`).join(', ')})` : '';
    return group.people > 1
        ? __(':people employees asked the assistant « :question »:others. None of our courses answers it. Prepare a tutorial that does.', { people: group.people, question: group.question, others })
        : __('An employee asked the assistant « :question »:others. None of our courses answers it. Prepare a tutorial that does.', { question: group.question, others });
}

/** A group of questions alike: what was asked, how often, by whom if the company shows it. */
function AskedCard({ group, busy, actions }) {
    const asked = group.people === 1 ? __('1 person') : __(':count people', { count: group.people });
    return (
        <li className="grid content-start gap-3 rounded-lg border border-stroke bg-surface p-4" data-testid="asked-group">
            <span className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-label-3">
                <MessageCircleQuestion className="size-4" aria-hidden />
                <span>{asked}</span>
                {group.count > group.people && <span>· {__(':n times', { n: group.count })}</span>}
                <span>· {dateOf(group.last_at)}</span>
            </span>
            <span className="break-words text-sm font-semibold text-label-1">{group.question}</span>
            {group.phrasings.length > 0 && (
                <ul className="grid gap-1 text-sm text-label-2">
                    {group.phrasings.map((p) => <li key={p} className="break-words">« {p} »</li>)}
                </ul>
            )}
            {group.names && group.names.length > 0 && <span className="text-xs text-label-2">{__('Asked by :names', { names: group.names.join(', ') })}</span>}
            {group.buyers > 0 && <span className="text-xs text-label-2">{group.buyers === 1 ? __('Including 1 buyer of the market place') : __('Including :n buyers of the market place', { n: group.buyers })}</span>}
            <span className="flex flex-wrap gap-2">{actions(busy)}</span>
        </li>
    );
}

/**
 * The questions the assistant could not answer (lot 7, PR 3), gathered when alike: each group an idea of tutorial.
 * « Make it a tutorial » writes the request in a new conversation; the group waits there as « in progress ».
 */
function Asked({ workspace, create }) {
    const base = `/api/workspaces/${workspace.id}/assistant/unanswered`;
    const { data, error, loading, reload } = useResource(() => api('GET', base), `asked-${workspace.id}`);
    const [fresh, setFresh] = useState(null);
    const [busy, setBusy] = useState(null);
    const lists = fresh ?? data?.data;
    const act = async (group, action) => {
        setBusy(group.id);
        try {
            setFresh((await api('POST', `${base}/${action}`, { ids: group.ids })).data);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        } finally {
            setBusy(null);
        }
    };

    if (loading && !data) {
        return <Loading />;
    }
    if (error && !data) {
        return <LoadError error={error} retry={reload} />;
    }
    return (
        <div className="grid gap-8">
            {lists.open.length === 0
                ? (
                    <EmptyState icon={Sparkles} title={__('No question left unanswered')}>
                        {__('When the assistant does not find the answer in your courses, the question comes here: an idea of tutorial.')}
                    </EmptyState>
                )
                : (
                    <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.open.map((group) => (
                            <AskedCard
                                key={group.id}
                                group={group}
                                actions={() => (
                                    <>
                                        <Button
                                            size="sm"
                                            busy={busy === group.id}
                                            onClick={async () => {
                                                if (await act(group, 'request')) {
                                                    create(askedPrompt(group));
                                                }
                                            }}
                                        >
                                            {__('Make it a tutorial')}
                                        </Button>
                                        <Button size="sm" variant="ghost" disabled={busy === group.id} onClick={async () => (await act(group, 'dismiss')) && toast.success(__('Set aside.'))}>{__('Set it aside')}</Button>
                                    </>
                                )}
                            />
                        ))}
                    </ul>
                )}
            {lists.requested.length > 0 && (
                <section className="grid gap-3">
                    <h2 className="text-sm font-semibold text-label-2">{__('A tutorial asked')}</h2>
                    <ul className="grid gap-3 opacity-80 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.requested.map((group) => (
                            <AskedCard
                                key={group.id}
                                group={group}
                                actions={() => <Button size="sm" variant="ghost" busy={busy === group.id} onClick={() => act(group, 'reopen')}>{__('Open again')}</Button>}
                            />
                        ))}
                    </ul>
                </section>
            )}
        </div>
    );
}

/** The tutorials of the company already made: one click asks for a new one from the same request. */
function Made({ workspace, onUse }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/training-requests`),
        workspace.id,
    );
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    const made = data.data.filter((r) => r.status === 'completed');
    if (made.length === 0) {
        return (
            <EmptyState icon={FileVideo} title={__('No tutorial yet')}>
                {__('Your finished tutorials will show here, to watch again or to start a new request from them.')}
            </EmptyState>
        );
    }
    return (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {made.map((r) => (
                <Tile
                    key={r.id}
                    icon={FileVideo}
                    meta={dateTimeOf(r.created_at)}
                    title={r.prompt}
                    action={__('Start a request from it')}
                    onClick={() => onUse(r.prompt)}
                />
            ))}
        </div>
    );
}

export function Inspiration() {
    const { workspace } = useSession();
    const { create } = useConversations();
    const [search] = useSearchParams();
    const initialTab = search.get('tab');
    const [tab, setTab] = useState(
        ['styles', 'templates', 'made', 'examples', 'asked'].includes(initialTab) ? initialTab : 'styles',
    );

    return (
        <>
            <PageHeader title={__('Inspiration')} description="Directions artistiques vidéo prêtes à injecter dans vos sujets, modèles logiciels et idées de vos équipes." />
            <Tabs
                value={tab}
                onChange={setTab}
                tabs={[
                    { id: 'styles', label: 'Directions vidéo' },
                    { id: 'templates', label: __('Templates') },
                    { id: 'made', label: __('Your tutorials') },
                    { id: 'examples', label: __('Examples') },
                    // What the employees asked the assistant, left unanswered (lot 7, PR 3).
                    { id: 'asked', label: __('Asked by your employees') },
                ]}
            />
            {tab === 'styles' && <StyleDnaGallery workspace={workspace} create={create} />}
            {tab === 'templates' && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {templates().map((t) => (
                        <Tile
                            key={t.title}
                            icon={icons[t.icon]}
                            meta={t.software}
                            title={t.title}
                            text={t.prompt}
                            action={__('Use this template')}
                            onClick={() => create(t.prompt)}
                        />
                    ))}
                </div>
            )}
            {tab === 'made' && <Made workspace={workspace} onUse={(prompt) => create(prompt)} />}
            {tab === 'asked' && <Asked workspace={workspace} create={create} />}
            {tab === 'examples' && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {examples().map((e) => (
                        <Tile key={e.title} icon={Lightbulb} meta={__('Example')} title={e.title} text={e.text} />
                    ))}
                </div>
            )}
        </>
    );
}

/** The entry to the page, under the empty composer, as in the reference design. */
export function InspirationButton({ onClick }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="mx-auto flex h-9 items-center gap-1.5 rounded-full bg-warning/10 px-4 text-sm text-warning transition-colors duration-150 hover:bg-warning/15 [&_svg]:size-4"
        >
            <Lightbulb />
            {__('Explore inspiration')}
        </button>
    );
}
