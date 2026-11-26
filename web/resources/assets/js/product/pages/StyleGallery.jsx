import { useMemo, useState } from 'react';
import { ArrowRight, Database, FileText, Film, Globe, Lightbulb, Music, Presentation, Search, Send, Sheet, Sparkles, X } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading } from '../common';
import { api, cn, useResource } from '../lib';
import { Button } from '../ui/button';
import { templates } from '../templates';

const SOFTWARE_ICONS = { FileText, Sheet, Presentation, Database, Globe };

export const MEDIUM_LABELS = {
    svg: 'Vectoriel',
    canvas: 'Canvas 2D',
    threejs: '3D Cinéma',
    hybrid_video: 'Vidéo + Motion',
    hybrid_images: 'Illustration',
};

/** Varied Pinterest-style aspect ratios per archetype so masonry columns stagger naturally. */
const ARCHETYPE_DIMENSIONS = {
    morph_pill: { w: 320, h: 380, aspectClass: 'aspect-[320/380]' },
    editorial_card: { w: 320, h: 420, aspectClass: 'aspect-[320/420]' },
    swiss_grid: { w: 320, h: 245, aspectClass: 'aspect-[320/245]' },
    liquid_glass: { w: 320, h: 390, aspectClass: 'aspect-[320/390]' },
    camera_rail: { w: 320, h: 250, aspectClass: 'aspect-[320/250]' },
    spatial_3d: { w: 320, h: 320, aspectClass: 'aspect-square' },
    photo_bento: { w: 320, h: 410, aspectClass: 'aspect-[320/410]' },
    data_curve: { w: 320, h: 240, aspectClass: 'aspect-[320/240]' },
    blueprint_flow: { w: 320, h: 260, aspectClass: 'aspect-[320/260]' },
    mobile_frame: { w: 320, h: 415, aspectClass: 'aspect-[320/415]' },
    split_wipe: { w: 320, h: 255, aspectClass: 'aspect-[320/255]' },
    cinema_overlay: { w: 320, h: 225, aspectClass: 'aspect-[320/225]' },
    editorial_ink: { w: 320, h: 395, aspectClass: 'aspect-[320/395]' },
    metamorphic_loop: { w: 320, h: 320, aspectClass: 'aspect-square' },
};

export function parseSwatch(swatch) {
    if (typeof swatch !== 'string') return ['#18181B', '#F4F4F5', '#2563EB'];
    const list = swatch.split(',').map((s) => s.trim()).filter(Boolean);
    return list.length >= 3 ? list : [list[0] || '#18181B', list[1] || '#F4F4F5', list[2] || '#2563EB'];
}

/**
 * Rich, sculptural, poster-grade SVG compositions tailored to each Style DNA
 * archetype and its natural Pinterest aspect ratio.
 */
export function StyleArtwork({ archetype, swatch, banner = false, className }) {
    const [c0, c1, c2] = parseSwatch(swatch);
    const dim = banner ? { w: 520, h: 210 } : (ARCHETYPE_DIMENSIONS[archetype] || { w: 320, h: 260 });
    const darkBg = ['#0', '#1', '#2'].some((p) => c0.startsWith(p));
    const fg = darkBg ? '#F8FAFC' : '#171717';
    const muted = darkBg ? 'rgba(255,255,255,0.14)' : 'rgba(23,23,23,0.11)';
    const uid = `${archetype || 's'}-${banner ? 'b' : 'c'}`;

    const scaleX = dim.w / 320;
    const scaleY = dim.h / (ARCHETYPE_DIMENSIONS[archetype]?.h || 260);
    const W = dim.w;
    const H = dim.h;

    return (
        <svg
            viewBox={`0 0 ${W} ${H}`}
            className={cn('block w-full select-none', !banner && (ARCHETYPE_DIMENSIONS[archetype]?.aspectClass || 'aspect-[4/3]'), className)}
            aria-hidden
        >
            <rect width={W} height={H} fill={c0} />

            {archetype === 'morph_pill' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.72 : 1)})`}>
                    <defs>
                        <radialGradient id={`g-${uid}`} cx="50%" cy="35%" r="65%">
                            <stop offset="0%" stopColor={c1} stopOpacity="0.22" />
                            <stop offset="100%" stopColor={c0} stopOpacity="0" />
                        </radialGradient>
                    </defs>
                    <rect x="-180" y="-220" width="360" height="440" fill={`url(#g-${uid})`} />
                    {/* Top micro status pill */}
                    <rect x="-54" y="-134" width="108" height="24" rx="12" fill="rgba(255,255,255,0.06)" stroke={muted} />
                    <circle cx="-36" cy="-122" r="3.5" fill={c1} />
                    <rect x="-24" y="-124.5" width="60" height="5" rx="2.5" fill={fg} opacity="0.6" />
                    {/* Hero morphing container */}
                    <rect x="-112" y="-82" width="224" height="122" rx="28" fill="#141824" stroke="rgba(255,255,255,0.13)" strokeWidth="1.5" />
                    <rect x="-92" y="-60" width="90" height="32" rx="16" fill={c1} />
                    <circle cx="-18" cy="-44" r="10.5" fill={c2} />
                    <rect x="12" y="-54" width="76" height="8" rx="4" fill={fg} opacity="0.9" />
                    <rect x="12" y="-39" width="52" height="6" rx="3" fill={fg} opacity="0.35" />
                    {/* Interactive slider track inside */}
                    <rect x="-92" y="2" width="184" height="18" rx="9" fill="rgba(255,255,255,0.06)" />
                    <rect x="-92" y="2" width="128" height="18" rx="9" fill={c1} opacity="0.85" />
                    <circle cx="34" cy="11" r="6" fill={c2} />
                    {/* Floating bottom command bar */}
                    <rect x="-86" y="64" width="172" height="42" rx="16" fill="#181D2B" stroke={muted} />
                    <rect x="-70" y="79" width="26" height="12" rx="4" fill="rgba(255,255,255,0.1)" />
                    <text x="-57" y="88" textAnchor="middle" fill={fg} fontSize="8.5" fontFamily="ui-monospace, monospace" opacity="0.75">⌘K</text>
                    <rect x="-34" y="81" width="96" height="7" rx="3.5" fill={fg} opacity="0.4" />
                    {/* Crisp physical cursor */}
                    <polygon points="32,12 32,42 40,34 49,45 54,41 45,30 56,29" fill="#FFFFFF" stroke="#0B0D12" strokeWidth="1.6" />
                </g>
            )}

            {archetype === 'editorial_card' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.68 : 1)})`}>
                    <line x1="-132" y1="-172" x2="132" y2="-172" stroke={muted} />
                    <text x="-132" y="-182" fill={c1} fontSize="9" fontWeight="600" letterSpacing="1.6" opacity="0.45" fontFamily="system-ui, sans-serif">N° 01 — ÉDITION</text>
                    <text x="132" y="-182" textAnchor="end" fill={c1} fontSize="9" opacity="0.4" fontFamily="ui-monospace, monospace">120 BPM</text>
                    {/* Editorial serif headline */}
                    <text x="-132" y="-122" fill={c1} fontSize="30" fontFamily="Georgia, serif" fontWeight="600">Des idées</text>
                    <text x="-132" y="-88" fill={c2} fontSize="30" fontFamily="Georgia, serif" fontStyle="italic">enfin claires.</text>
                    {/* Kinetic voice waveform */}
                    <g transform="translate(0, -32)">
                        {[-110, -96, -82, -68, -54, -40, -26, -12, 2, 16, 30, 44, 58, 72, 86, 100, 114].map((x, i) => {
                            const amp = [6, 12, 22, 14, 30, 42, 26, 48, 34, 20, 38, 28, 16, 24, 14, 10, 6][i];
                            return <rect key={x} x={x - 2.5} y={-amp / 2} width="5" height={amp} rx="2.5" fill={i >= 5 && i <= 9 ? c2 : c1} opacity={i >= 5 && i <= 9 ? 0.95 : 0.78} />;
                        })}
                    </g>
                    {/* Sage impact reveal card */}
                    <rect x="-132" y="22" width="264" height="148" rx="18" fill="#FFFFFF" stroke={muted} />
                    <rect x="-112" y="42" width="32" height="32" rx="16" fill={c2} />
                    <circle cx="-96" cy="58" r="6" fill={c0} />
                    <rect x="-68" y="48" width="96" height="8" rx="4" fill={c1} opacity="0.85" />
                    <rect x="-68" y="62" width="60" height="5" rx="2.5" fill={c1} opacity="0.3" />
                    <rect x="-112" y="92" width="224" height="58" rx="12" fill={c2} opacity="0.16" />
                    <rect x="-96" y="108" width="142" height="9" rx="4.5" fill={c1} opacity="0.82" />
                    <rect x="-96" y="125" width="96" height="6" rx="3" fill={c2} />
                </g>
            )}

            {archetype === 'swiss_grid' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.88 : 1)})`}>
                    <line x1="-54" y1="-150" x2="-54" y2="150" stroke={muted} />
                    <line x1="56" y1="-150" x2="56" y2="150" stroke={muted} />
                    <line x1="-180" y1="-6" x2="180" y2="-6" stroke={muted} />
                    <rect x="56" y="-122" width="104" height="116" fill={c2} />
                    <circle cx="108" cy="-64" r="24" fill={c0} />
                    <text x="-140" y="-76" fill={c1} fontSize="10" fontWeight="700" letterSpacing="1.8" fontFamily="ui-monospace, monospace">01 / GRID</text>
                    <text x="-140" y="-26" fill={c1} fontSize="42" fontWeight="900" letterSpacing="-1.5" fontFamily="system-ui, sans-serif">NET.</text>
                    <text x="-140" y="52" fill={c1} fontSize="46" fontWeight="900" letterSpacing="-2" fontFamily="system-ui, sans-serif">PRÉCIS.</text>
                    <rect x="-140" y="72" width="280" height="8" fill={c1} />
                    <rect x="-140" y="88" width="110" height="6" fill={c2} />
                </g>
            )}

            {archetype === 'liquid_glass' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.68 : 1)})`}>
                    <defs>
                        <radialGradient id={`lg1-${uid}`} cx="25%" cy="28%" r="65%">
                            <stop offset="0%" stopColor={c2} stopOpacity="0.92" />
                            <stop offset="100%" stopColor={c0} stopOpacity="0" />
                        </radialGradient>
                        <radialGradient id={`lg2-${uid}`} cx="80%" cy="76%" r="60%">
                            <stop offset="0%" stopColor="#818CF8" stopOpacity="0.65" />
                            <stop offset="100%" stopColor={c0} stopOpacity="0" />
                        </radialGradient>
                        <linearGradient id={`lg3-${uid}`} x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stopColor="rgba(255,255,255,0.34)" />
                            <stop offset="100%" stopColor="rgba(255,255,255,0.06)" />
                        </linearGradient>
                    </defs>
                    <rect x="-200" y="-220" width="400" height="440" fill={`url(#lg1-${uid})`} />
                    <rect x="-200" y="-220" width="400" height="440" fill={`url(#lg2-${uid})`} />
                    {/* Floating refractive lens orb */}
                    <circle cx="0" cy="-64" r="68" fill={`url(#lg3-${uid})`} stroke="rgba(255,255,255,0.52)" strokeWidth="1.5" />
                    <circle cx="-20" cy="-86" r="18" fill="#FFFFFF" opacity="0.22" />
                    <circle cx="0" cy="-64" r="36" fill="none" stroke="rgba(255,255,255,0.3)" strokeWidth="1" />
                    {/* Glass pill toolbar below */}
                    <rect x="-118" y="34" width="236" height="92" rx="28" fill={`url(#lg3-${uid})`} stroke="rgba(255,255,255,0.42)" strokeWidth="1.4" />
                    <circle cx="-74" cy="80" r="22" fill="rgba(255,255,255,0.22)" stroke="rgba(255,255,255,0.6)" />
                    <rect x="-36" y="64" width="124" height="11" rx="5.5" fill="#FFFFFF" opacity="0.92" />
                    <rect x="-36" y="84" width="84" height="7" rx="3.5" fill="#FFFFFF" opacity="0.52" />
                </g>
            )}

            {archetype === 'camera_rail' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.85 : 1)})`}>
                    {[-120, -80, -40, 0, 40, 80, 120].map((x) => (
                        [-90, -45, 0, 45, 90].map((y) => <circle key={`${x}-${y}`} cx={x} cy={y} r="1.2" fill="#FFFFFF" opacity="0.16" />)
                    ))}
                    <path d="M -112 46 C -48 46, -54 -44, 4 -44 C 66 -44, 62 46, 118 46" fill="none" stroke={c2} strokeWidth="2.8" strokeDasharray="5 5" opacity="0.8" />
                    <rect x="-136" y="18" width="82" height="54" rx="14" fill={c1} stroke="rgba(255,255,255,0.12)" />
                    <rect x="-122" y="35" width="46" height="7" rx="3.5" fill="#FFFFFF" opacity="0.7" />
                    <rect x="-122" y="48" width="30" height="5" rx="2.5" fill={c2} />
                    <rect x="-46" y="-74" width="102" height="60" rx="16" fill={c1} stroke={c2} strokeWidth="1.8" />
                    <rect x="-30" y="-54" width="64" height="8" rx="4" fill="#FFFFFF" />
                    <rect x="-30" y="-39" width="40" height="5" rx="2.5" fill="#FFFFFF" opacity="0.4" />
                    <rect x="64" y="18" width="76" height="54" rx="14" fill={c1} stroke="rgba(255,255,255,0.12)" />
                    <rect x="78" y="39" width="46" height="7" rx="3.5" fill="#FFFFFF" opacity="0.65" />
                    {/* Traveling white ball */}
                    <circle cx="4" cy="-44" r="10" fill="#FFFFFF" />
                    <circle cx="4" cy="-44" r="18" fill={c2} opacity="0.25" />
                </g>
            )}

            {archetype === 'spatial_3d' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.68 : 1)})`}>
                    <defs>
                        <radialGradient id={`sp-${uid}`} cx="50%" cy="40%" r="60%">
                            <stop offset="0%" stopColor="#FFFFFF" stopOpacity="1" />
                            <stop offset="100%" stopColor="#E2E8F0" stopOpacity="0.9" />
                        </radialGradient>
                    </defs>
                    <rect x="-220" y="-220" width="440" height="440" fill={`url(#sp-${uid})`} />
                    {/* Floor soft contact shadow */}
                    <ellipse cx="0" cy="108" rx="96" ry="24" fill="#0F172A" opacity="0.1" />
                    {/* Stacked sculptural architectural planes */}
                    <polygon points="0,-96 96,-50 0,-4 -96,-50" fill={c1} />
                    <polygon points="-96,-50 0,-4 0,40 -96,-6" fill="#1E293B" />
                    <polygon points="96,-50 0,-4 0,40 96,-6" fill={c2} />
                    {/* Lower floating glass plinth */}
                    <polygon points="0,12 112,64 0,114 -112,64" fill="#FFFFFF" stroke="#CBD5E1" strokeWidth="1.2" opacity="0.92" />
                    <polygon points="0,12 112,64 0,88 -112,64" fill={c2} opacity="0.14" />
                    {/* Accent floating sphere */}
                    <circle cx="96" cy="-76" r="14" fill={c2} />
                    <circle cx="-94" cy="-84" r="7" fill={c1} opacity="0.25" />
                </g>
            )}

            {archetype === 'photo_bento' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.66 : 1)})`}>
                    <defs>
                        <linearGradient id={`pb1-${uid}`} x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stopColor="#F59E0B" />
                            <stop offset="100%" stopColor="#7C2D12" />
                        </linearGradient>
                        <linearGradient id={`pb2-${uid}`} x1="0%" y1="100%" x2="100%" y2="0%">
                            <stop offset="0%" stopColor="#1E293B" />
                            <stop offset="100%" stopColor="#475569" />
                        </linearGradient>
                        <linearGradient id={`pb3-${uid}`} x1="0%" y1="0%" x2="0%" y2="100%">
                            <stop offset="0%" stopColor="#D97706" stopOpacity="0.85" />
                            <stop offset="100%" stopColor="#27272A" />
                        </linearGradient>
                    </defs>
                    <rect x="-136" y="-176" width="128" height="162" rx="16" fill={`url(#pb1-${uid})`} />
                    <rect x="4" y="-176" width="132" height="92" rx="16" fill={`url(#pb2-${uid})`} />
                    <rect x="4" y="-74" width="62" height="60" rx="14" fill="#27272A" />
                    <rect x="74" y="-74" width="62" height="60" rx="14" fill={c2} />
                    {/* Bold typographic cut */}
                    <rect x="-136" y="0" width="272" height="74" rx="16" fill="#FAFAFA" />
                    <text x="0" y="47" textAnchor="middle" fill="#111111" fontSize="28" fontWeight="800" letterSpacing="-0.8" fontFamily="system-ui, sans-serif">48 IMAGES.</text>
                    <rect x="-136" y="86" width="84" height="90" rx="14" fill={`url(#pb3-${uid})`} />
                    <rect x="-42" y="86" width="84" height="90" rx="14" fill="#27272A" />
                    <rect x="52" y="86" width="84" height="90" rx="14" fill="#3F3F46" />
                </g>
            )}

            {archetype === 'data_curve' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.88 : 1)})`}>
                    {[-72, -32, 8, 48, 88].map((y) => <line key={y} x1="-132" y1={y} x2="132" y2={y} stroke={muted} />)}
                    <path d="M -132 76 C -74 72, -46 42, 4 16 C 52 -10, 88 -50, 132 -60" fill="none" stroke={c2} strokeWidth="4.2" strokeLinecap="round" />
                    <path d="M -132 76 C -74 72, -46 42, 4 16 C 52 -10, 88 -50, 132 -60 L 132 88 L -132 88 Z" fill={c2} opacity="0.14" />
                    <circle cx="68" cy="-26" r="7.5" fill={c2} stroke={c0} strokeWidth="3" />
                    <rect x="26" y="-74" width="84" height="32" rx="10" fill={c1} />
                    <text x="68" y="-53" textAnchor="middle" fill={c0} fontSize="14" fontWeight="700" fontFamily="ui-monospace, monospace">+42 %</text>
                </g>
            )}

            {archetype === 'blueprint_flow' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.84 : 1)})`}>
                    {[-120, -60, 0, 60, 120].map((x) => <line key={x} x1={x} y1="-120" x2={x} y2="120" stroke="rgba(148,163,184,0.1)" />)}
                    {[-80, -20, 40, 100].map((y) => <line key={y} x1="-150" y1={y} x2="150" y2={y} stroke="rgba(148,163,184,0.1)" />)}
                    <rect x="-136" y="-34" width="76" height="68" rx="12" fill="rgba(15,23,42,0.8)" stroke={c1} strokeWidth="1.5" opacity="0.65" />
                    <rect x="-40" y="-48" width="82" height="96" rx="14" fill={c2} fillOpacity="0.16" stroke={c2} strokeWidth="2" />
                    <rect x="64" y="-34" width="74" height="68" rx="12" fill="rgba(15,23,42,0.8)" stroke={c1} strokeWidth="1.5" opacity="0.65" />
                    <line x1="-60" y1="0" x2="-40" y2="0" stroke={c2} strokeWidth="2.5" />
                    <line x1="42" y1="0" x2="64" y2="0" stroke={c2} strokeWidth="2.5" />
                    <circle cx="-50" cy="0" r="4.5" fill={c2} />
                    <circle cx="53" cy="0" r="4.5" fill={c2} />
                    <rect x="-24" y="-14" width="50" height="8" rx="4" fill="#FFFFFF" />
                    <rect x="-16" y="2" width="34" height="5" rx="2.5" fill={c2} />
                    <rect x="-122" y="-6" width="46" height="6" rx="3" fill={c1} opacity="0.6" />
                    <rect x="78" y="-6" width="44" height="6" rx="3" fill={c1} opacity="0.6" />
                </g>
            )}

            {archetype === 'mobile_frame' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.66 : 1)})`}>
                    {[-120, -60, 0, 60, 120].map((x) => <line key={x} x1={x} y1="-200" x2={x} y2="200" stroke={muted} opacity="0.5" />)}
                    {[-140, -70, 0, 70, 140].map((y) => <line key={y} x1="-160" y1={y} x2="160" y2={y} stroke={muted} opacity="0.5" />)}
                    {/* Top title */}
                    <text x="0" y="-154" textAnchor="middle" fill={c1} fontSize="18" fontWeight="800" fontFamily="system-ui, sans-serif">1 geste. Validé.</text>
                    {/* Matte phone bezel */}
                    <rect x="-78" y="-128" width="156" height="288" rx="30" fill={c1} />
                    <rect x="-68" y="-118" width="136" height="268" rx="22" fill="#FFFFFF" />
                    <rect x="-24" y="-110" width="48" height="7" rx="3.5" fill={c1} opacity="0.85" />
                    {/* Receipt / scan zone */}
                    <rect x="-50" y="-82" width="100" height="114" rx="12" fill={c0} stroke={muted} />
                    <rect x="-34" y="-62" width="68" height="7" rx="3.5" fill={c1} opacity="0.7" />
                    <rect x="-34" y="-46" width="52" height="5" rx="2.5" fill={c1} opacity="0.3" />
                    <rect x="-34" y="-34" width="60" height="5" rx="2.5" fill={c1} opacity="0.3" />
                    {/* Optical scan beam */}
                    <rect x="-58" y="-14" width="116" height="3.5" rx="1.75" fill={c2} />
                    <rect x="-50" y="-14" width="100" height="26" fill={c2} opacity="0.14" />
                    {/* Confirmed pill button */}
                    <rect x="-46" y="54" width="92" height="30" rx="15" fill={c2} />
                    <text x="0" y="73" textAnchor="middle" fill="#FFFFFF" fontSize="11.5" fontWeight="700" fontFamily="system-ui, sans-serif">✓ Extrait</text>
                    {/* Pop-out floating card */}
                    <rect x="44" y="12" width="98" height="46" rx="12" fill="#FFFFFF" stroke={c2} strokeWidth="1.5" />
                    <rect x="56" y="25" width="48" height="6" rx="3" fill={c1} opacity="0.8" />
                    <rect x="56" y="37" width="72" height="7" rx="3.5" fill={c2} />
                </g>
            )}

            {archetype === 'split_wipe' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.86 : 1)})`}>
                    <rect x="-180" y="-140" width="174" height="280" fill={c0} />
                    <rect x="-6" y="-140" width="186" height="280" fill={c1} />
                    <rect x="-8" y="-140" width="4" height="280" fill={c2} />
                    <circle cx="-6" cy="0" r="15" fill={c2} />
                    <text x="-6" y="4" textAnchor="middle" fill="#FFFFFF" fontSize="11" fontWeight="700">↔</text>
                    {/* Left "before" clutter */}
                    <rect x="-136" y="-58" width="104" height="14" rx="5" fill="#FFFFFF" opacity="0.22" />
                    <rect x="-136" y="-34" width="86" height="14" rx="5" fill="#FFFFFF" opacity="0.16" />
                    <rect x="-136" y="-10" width="98" height="14" rx="5" fill="#FFFFFF" opacity="0.14" />
                    <rect x="-136" y="14" width="78" height="14" rx="5" fill="#FFFFFF" opacity="0.12" />
                    <rect x="-136" y="38" width="92" height="14" rx="5" fill="#FFFFFF" opacity="0.1" />
                    {/* Right "after" clarity */}
                    <rect x="24" y="-44" width="116" height="88" rx="16" fill="#FFFFFF" stroke={c2} strokeWidth="1.8" />
                    <circle cx="48" cy="-16" r="10" fill={c2} />
                    <rect x="66" y="-21" width="58" height="8" rx="4" fill={c0} />
                    <rect x="40" y="10" width="84" height="18" rx="9" fill={c2} opacity="0.16" />
                </g>
            )}

            {archetype === 'cinema_overlay' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.88 : 1)})`}>
                    <defs>
                        <linearGradient id={`co-${uid}`} x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stopColor={c2} stopOpacity="0.52" />
                            <stop offset="55%" stopColor="#13222A" stopOpacity="0.92" />
                            <stop offset="100%" stopColor={c0} stopOpacity="1" />
                        </linearGradient>
                    </defs>
                    <rect x="-180" y="-130" width="360" height="260" fill={`url(#co-${uid})`} />
                    <circle cx="84" cy="-22" r="46" fill="#FFFFFF" opacity="0.09" />
                    <circle cx="84" cy="-22" r="24" fill="#FFFFFF" opacity="0.12" />
                    {/* Editorial top pill */}
                    <rect x="-136" y="-82" width="66" height="20" rx="10" fill={c2} />
                    <text x="-103" y="-69" textAnchor="middle" fill="#042F2E" fontSize="8.5" fontWeight="800" fontFamily="system-ui, sans-serif">TERRAIN</text>
                    {/* Lower-third frosted glass card */}
                    <rect x="-136" y="14" width="196" height="66" rx="14" fill="rgba(12,15,20,0.72)" stroke="rgba(255,255,255,0.18)" />
                    <rect x="-118" y="32" width="128" height="10" rx="5" fill={c1} />
                    <rect x="-118" y="50" width="82" height="6" rx="3" fill={c2} />
                </g>
            )}

            {archetype === 'editorial_ink' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.66 : 1)})`}>
                    <rect x="-126" y="-164" width="252" height="328" rx="4" fill="none" stroke={c1} strokeWidth="1.2" opacity="0.35" />
                    <rect x="-118" y="-156" width="236" height="312" rx="2" fill="none" stroke={c1} strokeWidth="0.6" opacity="0.2" />
                    <text x="0" y="-114" textAnchor="middle" fill={c1} fontSize="22" fontFamily="Georgia, serif" fontWeight="600">L&apos;art du récit</text>
                    <line x1="-36" y1="-98" x2="36" y2="-98" stroke={c2} strokeWidth="1.5" />
                    {/* Engraved contour waves */}
                    {[-28, -14, 0, 14, 28, 42].map((dy, i) => (
                        <path
                            key={dy}
                            d={`M -96 ${dy + 36} Q -32 ${dy - 36}, 24 ${dy + 14} T 96 ${dy - 14}`}
                            fill="none"
                            stroke={i === 2 ? c2 : c1}
                            strokeWidth={i === 2 ? '2.2' : '1.3'}
                            opacity={i === 2 ? 0.9 : 0.55 - i * 0.05}
                        />
                    ))}
                    <circle cx="0" cy="-34" r="24" fill={c2} opacity="0.22" stroke={c2} strokeWidth="1.2" />
                    <text x="0" y="132" textAnchor="middle" fill={c1} fontSize="9" letterSpacing="2.4" opacity="0.5" fontFamily="system-ui, sans-serif">CHAPITRE I · GRAVURE</text>
                </g>
            )}

            {archetype === 'metamorphic_loop' && (
                <g transform={`translate(${W / 2}, ${H / 2}) scale(${Math.min(scaleX, banner ? 0.72 : 1)})`}>
                    <line x1="-130" y1="0" x2="130" y2="0" stroke={c2} strokeWidth="1.5" strokeDasharray="4 5" opacity="0.65" />
                    <circle cx="-86" cy="0" r="36" fill="none" stroke={c2} strokeWidth="3.5" />
                    <rect x="-36" y="-36" width="72" height="72" rx="18" fill={c2} fillOpacity="0.24" stroke={c1} strokeWidth="2.5" />
                    <polygon points="88,-38 130,36 46,36" fill="none" stroke={c1} strokeWidth="3" />
                    <circle cx="0" cy="0" r="6" fill={c1} />
                    <text x="0" y="92" textAnchor="middle" fill={c1} fontSize="10" letterSpacing="2.4" opacity="0.55" fontFamily="ui-monospace, monospace">LOOP · 120 BPM</text>
                </g>
            )}
        </svg>
    );
}

/** Clean miniature artwork for software tutorial templates when browsing the "Modèles logiciels" category. */
function TemplateArtwork({ software, icon }) {
    const palette = {
        Word: ['#EFF6FF', '#1D4ED8', '#93C5FD'],
        Excel: ['#ECFDF5', '#047857', '#6EE7B7'],
        PowerPoint: ['#FFF7ED', '#C2410C', '#FDBA74'],
        Access: ['#FEF2F2', '#B91C1C', '#FCA5A5'],
    }[software] || ['#F4F4F5', '#18181B', '#A1A1AA'];
    const Icon = SOFTWARE_ICONS[icon] || Globe;

    return (
        <div
            className="relative flex aspect-[4/3] w-full flex-col justify-between overflow-hidden p-5"
            style={{ backgroundColor: palette[0] }}
        >
            <div className="flex items-center justify-between">
                <span
                    className="grid size-10 place-items-center rounded-xl text-white shadow-xs"
                    style={{ backgroundColor: palette[1] }}
                >
                    <Icon className="size-5" />
                </span>
                <span className="rounded-full bg-white/80 px-2.5 py-0.5 text-[11px] font-medium text-neutral-700">
                    {software}
                </span>
            </div>
            <div className="grid gap-1.5 rounded-xl bg-white/90 p-3 shadow-xs">
                <span className="h-2 w-24 rounded-full" style={{ backgroundColor: palette[1], opacity: 0.85 }} />
                <span className="h-1.5 w-36 rounded-full bg-neutral-300" />
                <span className="h-1.5 w-28 rounded-full" style={{ backgroundColor: palette[2] }} />
            </div>
        </div>
    );
}

/**
 * Shared Pinterest-style Masonry Inspiration gallery with category pills and
 * Style DNA detail/injection modal. Used both on the empty chat home screen
 * and on `/app/inspiration`.
 */
export function InspirationMasonry({
    workspace,
    onApplyPrompt,
    showHeader = true,
    showSearch = false,
    includeTemplates = true,
    greeting = null,
    bottomPaddingClass = 'pb-12',
    actionLabel = 'Utiliser ce style',
    allowDirectSend = false,
}) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/style-references`),
        `style-refs-${workspace.id}`,
    );
    const [category, setCategory] = useState('featured');
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState(null);
    const [intention, setIntention] = useState('');

    const styles = data?.data || [];
    const categories = data?.categories || [];
    const softwareTemplates = useMemo(() => templates(), []);

    const filteredStyles = useMemo(() => {
        if (category === 'templates') {
            return [];
        }
        const q = query.trim().toLowerCase();
        return styles.filter((s) => {
            if (category !== 'featured' && s.category !== category) {
                return false;
            }
            if (!q) {
                return true;
            }
            const haystack = `${s.name} ${s.category} ${s.tagline} ${(s.best_for || []).join(' ')} ${MEDIUM_LABELS[s.recommended_medium] || ''}`.toLowerCase();
            return haystack.includes(q);
        });
    }, [styles, category, query]);

    const filteredTemplates = useMemo(() => {
        if (!includeTemplates || category !== 'templates') {
            return [];
        }
        const q = query.trim().toLowerCase();
        if (!q) {
            return softwareTemplates;
        }
        return softwareTemplates.filter((t) => `${t.software} ${t.title} ${t.prompt}`.toLowerCase().includes(q));
    }, [includeTemplates, category, query, softwareTemplates]);

    const buildStylePrompt = (style, customIntention) => {
        const cleanIntent = (customIntention || '').trim();
        return cleanIntent
            ? `Crée une vidéo dans la direction artistique « ${style.name} » (réf. style_id: ${style.id}) — injecte uniquement son style visuel, cinétique et sonore dans mon sujet : ${cleanIntent}`
            : `Je veux créer une vidéo dans la direction artistique « ${style.name} » (réf. style_id: ${style.id}). Voici mon sujet : `;
    };

    const handleLaunch = (style, customIntention, sendImmediately = false) => {
        const prompt = buildStylePrompt(style, customIntention);
        setSelected(null);
        setIntention('');
        onApplyPrompt?.(prompt, { sendImmediately });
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

    const categoryPills = [
        { id: 'featured', label: 'À la une' },
        ...categories.map((c) => ({ id: c, label: c })),
        ...(includeTemplates ? [{ id: 'templates', label: 'Modèles logiciels' }] : []),
    ];

    if (loading && !data) {
        return <div className="py-12"><Loading /></div>;
    }
    if (error && !data) {
        return <div className="py-8"><LoadError error={error} retry={reload} /></div>;
    }

    return (
        <div className={cn('grid gap-4', bottomPaddingClass)} data-testid="style-dna-gallery">
            {showHeader && (
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Lightbulb className="size-4 text-warning" />
                        <h2 className="text-[15px] font-semibold text-label-1">Inspiration</h2>
                    </div>
                    {greeting && <p className="text-xs text-label-3">{greeting}</p>}
                </div>
            )}

            {/* Category filter bar (Kimi / Pinterest style horizontal pills) */}
            <div className="flex flex-wrap items-center gap-1.5">
                {categoryPills.map((pill) => (
                    <button
                        key={pill.id}
                        type="button"
                        onClick={() => setCategory(pill.id)}
                        data-testid={`style-cat-${pill.id}`}
                        className={cn(
                            'h-8 rounded-full px-3.5 text-sm transition-colors duration-150',
                            category === pill.id
                                ? 'bg-fill-2 font-medium text-label-1'
                                : 'text-label-3 hover:bg-fill-1 hover:text-label-1',
                        )}
                    >
                        {pill.label}
                    </button>
                ))}
                {showSearch && (
                    <div className="relative ml-auto min-w-52">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-3.5 -translate-y-1/2 text-label-3" />
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Filtrer par usage, style…"
                            data-testid="style-search-input"
                            className="h-8 w-full rounded-full border border-stroke bg-surface pr-3 pl-8 text-xs text-label-1 placeholder:text-label-4 focus:border-separator focus:outline-none"
                        />
                    </div>
                )}
            </div>

            {/* Pinterest-style multi-column masonry grid */}
            {category === 'templates' ? (
                <div className="columns-1 gap-4 sm:columns-2 lg:columns-3 xl:columns-4" data-testid="pinterest-masonry">
                    {filteredTemplates.map((t) => (
                        <button
                            key={t.title}
                            type="button"
                            onClick={() => onApplyPrompt?.(t.prompt, { sendImmediately: false })}
                            className="group mb-4 block w-full break-inside-avoid overflow-hidden rounded-2xl border border-hairline bg-surface text-left shadow-[0_1px_4px_rgba(0,0,0,0.04)] transition-all duration-200 hover:-translate-y-0.5 hover:border-separator hover:shadow-[0_12px_28px_rgba(0,0,0,0.09)]"
                        >
                            <TemplateArtwork software={t.software} icon={t.icon} />
                            <div className="grid gap-1 p-3.5">
                                <p className="text-sm font-semibold text-label-1">{t.title}</p>
                                <p className="line-clamp-2 text-xs leading-relaxed text-label-3">{t.prompt}</p>
                            </div>
                        </button>
                    ))}
                </div>
            ) : filteredStyles.length === 0 ? (
                <EmptyState icon={Sparkles} title="Aucune direction ne correspond">
                    Essayez un autre mot-clé ou affichez la sélection « À la une ».
                </EmptyState>
            ) : (
                <div className="columns-1 gap-4 sm:columns-2 lg:columns-3 xl:columns-4" data-testid="pinterest-masonry">
                    {filteredStyles.map((style) => {
                        const colors = parseSwatch(style.swatch);
                        return (
                            <button
                                key={style.id}
                                type="button"
                                onClick={() => { setSelected(style); setIntention(''); }}
                                data-testid={`style-card-${style.id}`}
                                className="group relative mb-4 block w-full break-inside-avoid overflow-hidden rounded-2xl border border-hairline/90 bg-surface text-left shadow-[0_1px_4px_rgba(0,0,0,0.04)] transition-all duration-200 hover:-translate-y-0.5 hover:border-separator hover:shadow-[0_14px_30px_rgba(0,0,0,0.11)]"
                            >
                                <div className="overflow-hidden">
                                    <StyleArtwork
                                        archetype={style.visual_archetype}
                                        swatch={style.swatch}
                                        className="transition-transform duration-300 ease-out group-hover:scale-[1.03]"
                                    />
                                </div>

                                {/* Subtle top-right swatch pill on hover */}
                                <span
                                    className="pointer-events-none absolute top-2.5 right-2.5 inline-flex items-center -space-x-1 rounded-full bg-black/45 p-1 opacity-0 backdrop-blur-xs transition-opacity duration-200 group-hover:opacity-100"
                                    aria-hidden
                                >
                                    {colors.map((hex, i) => (
                                        <span key={`${hex}-${i}`} className="size-3 rounded-full ring-1 ring-white/80" style={{ backgroundColor: hex }} />
                                    ))}
                                </span>

                                {/* Clean caption footer */}
                                <div className="flex items-center gap-2 border-t border-hairline/70 bg-surface px-3.5 py-2.5">
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-[13.5px] font-semibold text-label-1">{style.name}</p>
                                        <p className="truncate text-[11.5px] text-label-3">
                                            {style.category} · {MEDIUM_LABELS[style.recommended_medium] || style.recommended_medium} · {style.recommended_aspect}
                                        </p>
                                    </div>
                                    <span className="grid size-7 shrink-0 place-items-center rounded-full bg-fill-1 text-label-2 transition-colors group-hover:bg-primary group-hover:text-primary-foreground">
                                        <ArrowRight className="size-3.5" />
                                    </span>
                                </div>
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Style DNA detail + subject injection modal */}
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
                        <div className="relative overflow-hidden border-b border-hairline">
                            <StyleArtwork archetype={selected.visual_archetype} swatch={selected.swatch} banner />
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

                        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-hairline bg-fill-1/30 px-5 py-3">
                            <Button type="button" variant="outline" size="sm" onClick={() => setSelected(null)}>
                                Fermer
                            </Button>
                            {allowDirectSend && intention.trim() !== '' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => handleLaunch(selected, intention, false)}
                                >
                                    Remplir le message
                                </Button>
                            )}
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => handleLaunch(selected, intention, allowDirectSend && intention.trim() !== '')}
                                data-testid="style-launch-btn"
                            >
                                {allowDirectSend && intention.trim() !== '' ? (
                                    <><Send className="size-3.5" />Lancer dans ce style</>
                                ) : (
                                    <><Sparkles className="size-3.5" />{actionLabel}</>
                                )}
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
