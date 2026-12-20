import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconBrain as Brain, IconCircleCheck as CheckCircle2, IconChevronRight as ChevronRight, IconCircle as Circle, IconAlertCircle as CircleAlert, IconDownload as Download, IconExternalLink as ExternalLink, IconFileDownload as FileDown, IconMovie as Film, IconWorld as Globe, IconPhoto as ImageIcon, IconLoader2 as Loader2, IconSparkles as Sparkles, IconX as X } from '@tabler/icons-react';
import { cn } from '../lib';
import { badgeLink } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';

/** Formats elapsed seconds like Antigravity: "12s", "1m 24s". */
function formatElapsed(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    if (s < 60) {
        return `${s}s`;
    }
    const m = Math.floor(s / 60);
    const rem = s % 60;
    return `${m}m ${rem}s`;
}

/** Human-readable detail line for an inspected tool inside the collapsible activity drawer. */
function toolDetail(call) {
    const input = call.input || {};
    const result = call.result || {};
    switch (call.name) {
        case 'web_search':
            return input.query ? `« ${input.query} »${result.count ? ` · ${result.count} résultat${result.count > 1 ? 's' : ''}` : ''}` : null;
        case 'web_fetch':
            return input.url || result.url || null;
        case 'code_execution':
        case 'bash_code_execution':
            return result.stdout ? result.stdout.split('\n')[0].slice(0, 120) : (input.command ? input.command.split('\n')[0].slice(0, 100) : (input.code ? 'Exécution de calcul…' : null));
        case 'text_editor_code_execution':
            return input.path ? `${input.command || 'édition'} · ${input.path}` : null;
        case 'use_connected_tool':
            return input.summary || (input.toolkit && input.tool ? `${input.toolkit} · ${input.tool}` : null);
        case 'find_connected_tools':
            return input.toolkit ? `${input.toolkit}${input.search ? ` · « ${input.search} »` : ''}` : null;
        case 'call_app_api':
            if (input.summary) {
                return input.summary;
            }
            return input.method && input.path ? `${input.method} ${input.path}` : null;
        case 'list_app_endpoints':
            return input.query ? `Domaine « ${input.query} »` : (result.total_endpoints ? `${result.total_endpoints} actions disponibles` : null);
        case 'memory':
            return input.path ? `${input.command || 'lecture'} · ${input.path}` : null;
        case 'search_knowledge_base':
            return input.query
                ? `« ${input.query} »${result.chunks_count ? ` · ${result.chunks_count} extrait${result.chunks_count > 1 ? 's' : ''}` : ''}${result.assets_count ? ` · ${result.assets_count} asset${result.assets_count > 1 ? 's' : ''}` : ''}`
                : null;
        case 'use_knowledge_asset':
            if (input.action === 'import_to_video') {
                return result.imported_count ? `${result.imported_count} asset${result.imported_count > 1 ? 's' : ''} importé${result.imported_count > 1 ? 's' : ''}` : 'Importation d\'assets…';
            }
            return result.title || (input.action === 'list_assets' ? `${result.count ?? 0} asset(s)` : null);
        case 'draft_2d_scene':
            return input.scene_number ? `Scène ${input.scene_number}${input.title ? ` — ${input.title}` : ''}` : null;
        case 'generate_scene_videos':
            return Array.isArray(input.clips) ? `${input.clips.length} plan${input.clips.length > 1 ? 's' : ''} vidéo` : null;
        case 'generate_scene_images':
            return Array.isArray(input.images) ? `${input.images.length} visuel${input.images.length > 1 ? 's' : ''}` : null;
        case 'fetch_stock_media':
            return input.count ? `${input.count} photos réelles` : null;
        case 'prepare_voiceover':
            return Array.isArray(input.lines) ? `${input.lines.length} lignes + alignement audio` : null;
        case 'generate_music': {
            const parts = [];
            if (result.bpm) parts.push(`${Math.round(result.bpm)} BPM`);
            if (typeof result.drop_s === 'number') parts.push(`drop ${result.drop_s.toFixed(1)}s`);
            if (typeof result.duration_s === 'number') parts.push(`${Math.round(result.duration_s)}s`);
            return parts.length ? parts.join(' · ') : (input.duration_mode === 'full' ? 'piste complète' : 'piste 30s');
        }
        case 'search_style_references': {
            if (result.style?.name) {
                return `Style « ${result.style.name} »`;
            }
            if (input.query) {
                return `« ${input.query} »${result.count ? ` · ${result.count} piste${result.count > 1 ? 's' : ''}` : ''}`;
            }
            return result.count ? `${result.count} direction${result.count > 1 ? 's' : ''}` : null;
        }
        default:
            return null;
    }
}

/** Extracts an optional thumbnail URL from a tool call result (e.g. product capture or generated preview). */
function toolThumbnail(call) {
    const res = call?.result;
    if (!res || typeof res !== 'object') {
        return null;
    }
    if (typeof res.preview_url === 'string' && res.preview_url) {
        return res.preview_url;
    }
    if (typeof res.url === 'string' && /\.(png|jpe?g|webp)(\?|$)/i.test(res.url)) {
        return res.url;
    }
    if (Array.isArray(res.frames) && typeof res.frames[0] === 'string') {
        return res.frames[0];
    }
    return null;
}

/** Compact JSON/text preview of a tool's input or result when a step row is expanded inline. */
function formatStepPayload(obj) {
    if (!obj || typeof obj !== 'object') {
        return null;
    }
    const entries = Object.entries(obj).filter(([, v]) => v !== null && v !== undefined && v !== '');
    if (entries.length === 0) {
        return null;
    }
    try {
        const str = JSON.stringify(Object.fromEntries(entries), null, 2);
        return str.length > 1200 ? `${str.slice(0, 1200)}\n…` : str;
    } catch {
        return null;
    }
}

/**
 * Claude-style live task progress + natural summary accordion + inline-expandable steps
 * (Thinking, tool executions, thumbnails, request/response details) matching claude.ai.
 */
export function ActivityProgress({ message, toolLabel, pageTools, isRunning, hasPendingCard = false }) {
    const [open, setOpen] = useState(false);
    const [thinkingOpen, setThinkingOpen] = useState(false);
    const [expandedSteps, setExpandedSteps] = useState({});
    const [tasksOpen, setTasksOpen] = useState(true);
    const [elapsed, setElapsed] = useState(0);

    const visibleCalls = (message.tool_calls || []).filter((c) => !c.confirm && c.name !== 'update_progress');
    const thinking = (message.thinking || '').trim();
    const rawSteps = Array.isArray(message.progress?.steps) ? message.progress.steps : [];
    const liveFocus = message.progress?.focus || '';
    const active = isRunning && (message.status === 'streaming' || visibleCalls.some((c) => c.status === 'running'));
    const settled = !isRunning && !hasPendingCard && message.status !== 'failed';
    const steps = settled
        ? rawSteps.map((s) => (s.status === 'in_progress' || s.status === 'pending' ? { ...s, status: 'done' } : s))
        : rawSteps;
    const hasDetails = thinking !== '' || visibleCalls.length > 0;

    useEffect(() => {
        if (!active) {
            return undefined;
        }
        const origin = message._startedAt || (message.created_at ? new Date(message.created_at).getTime() : Date.now());
        const tick = () => setElapsed(Math.max(0, Math.floor((Date.now() - origin) / 1000)));
        tick();
        const id = setInterval(tick, 1000);
        return () => clearInterval(id);
    }, [active, message._startedAt, message.created_at]);

    if (steps.length === 0 && !hasDetails && !(active && liveFocus)) {
        return null;
    }

    const failedCount = visibleCalls.filter((c) => c.status === 'failed').length;
    const stepThumbs = visibleCalls.map(toolThumbnail).filter(Boolean).slice(0, 3);

    // Claude-style natural summary: "Mémoire lue, recherche web et 3 étapes supplémentaires"
    let focusLine = '';
    if (active) {
        if (liveFocus) {
            focusLine = liveFocus;
        } else if (visibleCalls.some((c) => c.status === 'running')) {
            const current = visibleCalls.findLast((c) => c.status === 'running');
            const detail = toolDetail(current);
            focusLine = detail ? `${toolLabel(current.name)} · ${detail}` : `${toolLabel(current.name)}…`;
        } else if (thinking !== '' && !(message.text || '').trim()) {
            focusLine = 'Réflexion en cours…';
        } else {
            focusLine = 'Rédaction de la réponse…';
        }
    } else {
        const totalUnits = visibleCalls.length + (thinking !== '' ? 1 : 0);
        if (visibleCalls.length === 0 && thinking !== '') {
            focusLine = 'Réflexion';
        } else if (visibleCalls.length === 1 && thinking === '') {
            const d = toolDetail(visibleCalls[0]);
            focusLine = d ? `${toolLabel(visibleCalls[0].name)} · ${d}` : toolLabel(visibleCalls[0].name);
        } else if (visibleCalls.length <= 2) {
            const names = visibleCalls.map((c) => toolLabel(c.name));
            if (thinking !== '') {
                names.unshift('Réflexion');
            }
            focusLine = names.join(', ');
        } else {
            const firstTwo = visibleCalls.slice(0, 2).map((c) => toolLabel(c.name));
            const rest = totalUnits - 2;
            focusLine = `${firstTwo.join(', ')} et ${rest} étape${rest > 1 ? 's' : ''} supplémentaire${rest > 1 ? 's' : ''}`;
        }
        if (failedCount > 0) {
            focusLine += ` · ${failedCount} échec${failedCount > 1 ? 's' : ''}`;
        }
    }

    const quickLinks = visibleCalls.filter((c) => pageTools[c.name] && c.status === 'done' && c.result?.url);
    const doneTasksCount = steps.filter((s) => s.status === 'done').length;

    const toggleStep = (id) => setExpandedSteps((prev) => ({ ...prev, [id]: !prev[id] }));

    return (
        <div className="mb-3 grid gap-2 last:mb-0" data-testid="activity-progress">
            {steps.length > 0 && (
                <div className="overflow-hidden rounded-xl border border-hairline bg-surface" data-testid="progress-steps">
                    <button
                        type="button"
                        onClick={() => setTasksOpen((v) => !v)}
                        aria-expanded={tasksOpen}
                        className="flex w-full items-center justify-between gap-2 px-3.5 py-2 text-left text-xs font-medium text-label-2 transition-colors hover:bg-fill-1/50"
                    >
                        <span className="flex items-center gap-2">
                            <span>Liste des tâches</span>
                            <span className="tabular-nums text-label-3">{doneTasksCount}/{steps.length}</span>
                        </span>
                        <ChevronRight className={cn('size-3.5 text-label-3 transition-transform duration-150', tasksOpen && 'rotate-90')} />
                    </button>
                    {tasksOpen && (
                        <ul className="divide-y divide-hairline/70 border-t border-hairline">
                            {steps.map((step, i) => {
                                const isDone = step.status === 'done';
                                const isCurrent = step.status === 'in_progress';
                                const isFailed = step.status === 'failed';
                                const isSkipped = step.status === 'skipped';
                                return (
                                    <li key={`${i}-${step.title}`} className="flex items-center gap-2.5 px-3.5 py-2 text-[13.5px] leading-5">
                                        <span className="grid size-4 shrink-0 place-items-center" aria-hidden>
                                            {isDone ? (
                                                <CheckCircle2 className="size-3.5 text-label-3" />
                                            ) : isCurrent ? (
                                                <span className="step-dots"><span /><span /><span /><span /></span>
                                            ) : isFailed ? (
                                                <CircleAlert className="size-3.5 text-destructive" />
                                            ) : (
                                                <Circle className="size-3.5 text-label-4" />
                                            )}
                                        </span>
                                        <span
                                            className={cn(
                                                'min-w-0 truncate',
                                                isDone && 'text-label-3',
                                                isCurrent && 'font-medium text-label-1',
                                                isFailed && 'font-medium text-destructive',
                                                isSkipped && 'text-label-4 line-through',
                                                !isDone && !isCurrent && !isFailed && !isSkipped && 'text-label-2',
                                            )}
                                        >
                                            {step.title}
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}

            {(hasDetails || active) && (
                <div className="grid gap-1.5">
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={() => hasDetails && setOpen((v) => !v)}
                            disabled={!hasDetails}
                            className={cn(
                                'group/focus inline-flex min-w-0 max-w-full items-center gap-1.5 py-0.5 text-left text-[13.5px] transition-colors',
                                hasDetails ? 'cursor-pointer hover:text-label-1' : 'cursor-default',
                            )}
                            aria-expanded={open}
                            data-testid="activity-toggle"
                        >
                            <span className={cn('truncate', active ? 'focus-shimmer font-medium' : 'text-label-2 group-hover/focus:text-label-1')}>
                                {focusLine}
                            </span>
                            {(active || elapsed > 0) && (
                                <span className="shrink-0 font-mono text-xs text-label-4 tabular-nums">
                                    {formatElapsed(elapsed)}
                                </span>
                            )}
                            {hasDetails && (
                                <ChevronRight className={cn('size-3.5 shrink-0 text-label-3 transition-transform duration-150 group-hover/focus:text-label-1', open && 'rotate-90')} />
                            )}
                        </button>
                        {!open && stepThumbs.length > 0 && (
                            <span className="ml-auto flex shrink-0 items-center gap-1">
                                {stepThumbs.map((src) => (
                                    <img key={src} src={src} alt="" className="size-6 rounded border border-hairline object-cover" />
                                ))}
                            </span>
                        )}
                        {quickLinks.map((c) => (
                            <Link key={c.tool_use_id} to={c.result.url} className={badgeLink}>
                                {pageTools[c.name]()}<ArrowUpRight className="size-3" aria-hidden />
                            </Link>
                        ))}
                    </div>

                    {open && hasDetails && (
                        <div
                            className="motion-fade divide-y divide-hairline overflow-hidden rounded-xl border border-hairline bg-surface shadow-[0_1px_2px_rgba(0,0,0,0.03)]"
                            data-testid="activity-drawer"
                        >
                            {thinking !== '' && (
                                <div>
                                    <button
                                        type="button"
                                        onClick={() => setThinkingOpen((v) => !v)}
                                        aria-expanded={thinkingOpen}
                                        className="flex w-full items-center gap-2 px-3.5 py-2.5 text-left text-[13.5px] text-label-2 transition-colors hover:bg-fill-1/50 hover:text-label-1"
                                    >
                                        <Brain className="size-3.5 shrink-0 text-label-3" />
                                        <span>Réflexion</span>
                                        <ChevronRight className={cn('size-3.5 shrink-0 text-label-3 transition-transform duration-150', thinkingOpen && 'rotate-90')} />
                                    </button>
                                    {thinkingOpen && (
                                        <div className="px-3.5 pb-3 pt-0.5">
                                            <p className="max-h-64 overflow-y-auto whitespace-pre-wrap text-[13px] leading-relaxed text-label-2">
                                                {thinking}
                                            </p>
                                        </div>
                                    )}
                                </div>
                            )}

                            {visibleCalls.map((call) => {
                                const detail = toolDetail(call);
                                const thumb = toolThumbnail(call);
                                const stdout = (call.name === 'code_execution' || call.name === 'bash_code_execution') ? call.result?.stdout : null;
                                const reqPreview = formatStepPayload(call.input);
                                const resPreview = stdout || formatStepPayload(call.result);
                                const canInspect = Boolean(reqPreview || resPreview || call.status === 'failed');
                                const isExpanded = Boolean(expandedSteps[call.tool_use_id]);

                                return (
                                    <div key={call.tool_use_id}>
                                        <button
                                            type="button"
                                            disabled={!canInspect}
                                            onClick={() => canInspect && toggleStep(call.tool_use_id)}
                                            aria-expanded={canInspect ? isExpanded : undefined}
                                            className={cn(
                                                'flex w-full items-center gap-2 px-3.5 py-2.5 text-left text-[13.5px] transition-colors',
                                                canInspect ? 'cursor-pointer hover:bg-fill-1/50' : 'cursor-default',
                                            )}
                                        >
                                            {call.status === 'running' && (
                                                <Loader2 className="size-3.5 shrink-0 animate-spin text-primary" />
                                            )}
                                            {call.status === 'failed' && (
                                                <CircleAlert className="size-3.5 shrink-0 text-destructive" />
                                            )}
                                            <span className="shrink-0 text-label-2">{toolLabel(call.name)}</span>
                                            {detail && (
                                                <span className="min-w-0 truncate font-medium text-label-1">{detail}</span>
                                            )}
                                            {canInspect && (
                                                <ChevronRight className={cn('size-3.5 shrink-0 text-label-3 transition-transform duration-150', isExpanded && 'rotate-90')} />
                                            )}
                                            {thumb && (
                                                <img src={thumb} alt="" className="ml-auto size-6 shrink-0 rounded border border-hairline object-cover" />
                                            )}
                                        </button>
                                        {isExpanded && canInspect && (
                                            <div className="grid gap-2 px-3.5 pb-3 pt-0.5 text-xs">
                                                {call.status === 'failed' && (
                                                    <p className="rounded-lg bg-destructive/10 px-3 py-2 text-destructive">
                                                        {call.result?.shown || call.result?.error || 'Échec de l’exécution.'}
                                                    </p>
                                                )}
                                                {reqPreview && (
                                                    <div className="grid gap-1">
                                                        <span className="text-[11px] font-medium text-label-3">Requête</span>
                                                        <pre className="chat-scroll max-h-40 overflow-auto rounded-lg bg-fill-1/70 px-3 py-2 font-mono text-[11.5px] text-label-2">{reqPreview}</pre>
                                                    </div>
                                                )}
                                                {resPreview && (
                                                    <div className="grid gap-1">
                                                        <span className="text-[11px] font-medium text-label-3">Réponse</span>
                                                        <pre className="chat-scroll max-h-48 overflow-auto rounded-lg bg-fill-1/70 px-3 py-2 font-mono text-[11.5px] text-label-2">{resPreview}</pre>
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/** Clickable web sources strip rendered below an assistant answer when web_search / citations were used. */
export function CitationsBar({ citations }) {
    if (!Array.isArray(citations) || citations.length === 0) {
        return null;
    }
    return (
        <div className="mt-2.5 flex flex-wrap items-center gap-1.5 first:mt-0" data-testid="citations-bar">
            <span className="mr-1 inline-flex items-center gap-1 text-xs font-medium text-label-3">
                <Globe className="size-3.5" />
                Sources ({citations.length})
            </span>
            {citations.map((src, i) => (
                <Tooltip key={src.url} label={src.cited_text || src.title} side="top">
                    <a
                        href={src.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="inline-flex max-w-56 items-center gap-1.5 rounded-full border border-stroke bg-surface px-2.5 py-1 text-xs text-label-2 transition-colors hover:border-separator hover:bg-fill-1 hover:text-label-1"
                    >
                        <span className="grid size-4 shrink-0 place-items-center rounded-full bg-fill-2 text-[10px] font-semibold text-label-2">
                            {i + 1}
                        </span>
                        <span className="truncate">{src.title || src.domain}</span>
                        <ExternalLink className="size-3 shrink-0 text-label-4" />
                    </a>
                </Tooltip>
            ))}
        </div>
    );
}

/** Inline gallery of AI-generated images and cinema video clips right inside the conversation thread. */
export function GeneratedMediaGallery({ calls }) {
    const [zoom, setZoom] = useState(null);
    const images = [];
    const videos = [];

    for (const call of calls || []) {
        if (call.status !== 'done' || !Array.isArray(call.result?.generated)) {
            continue;
        }
        if (call.name === 'generate_scene_images') {
            for (const item of call.result.generated) {
                if (item?.url) {
                    images.push(item);
                }
            }
        } else if (call.name === 'generate_scene_videos') {
            for (const item of call.result.generated) {
                if (item?.url) {
                    videos.push(item);
                }
            }
        }
    }

    if (images.length === 0 && videos.length === 0) {
        return null;
    }

    return (
        <div className="mt-2.5 grid gap-2.5 first:mt-0" data-testid="generated-media">
            {images.length > 0 && (
                <div className={cn('grid gap-2', images.length === 1 ? 'max-w-md grid-cols-1' : 'grid-cols-2 sm:grid-cols-3')}>
                    {images.map((img) => (
                        <button
                            key={img.name}
                            type="button"
                            onClick={() => setZoom(img)}
                            className="group relative overflow-hidden rounded-xl border border-stroke bg-fill-1 text-left transition hover:border-separator"
                        >
                            <img src={img.url} alt={img.name} loading="lazy" className="aspect-video w-full object-cover transition duration-300 group-hover:scale-[1.02]" />
                            <span className="flex items-center gap-1.5 px-2.5 py-1.5 text-xs text-label-2">
                                <ImageIcon className="size-3.5 shrink-0 text-label-3" />
                                <span className="truncate">{img.name}</span>
                            </span>
                        </button>
                    ))}
                </div>
            )}
            {videos.length > 0 && (
                <div className={cn('grid gap-2', videos.length === 1 ? 'max-w-lg grid-cols-1' : 'grid-cols-1 sm:grid-cols-2')}>
                    {videos.map((vid) => (
                        <figure key={vid.name} className="overflow-hidden rounded-xl border border-stroke bg-surface-2">
                            <video src={vid.url} controls muted playsInline preload="metadata" className="aspect-video w-full bg-black object-cover" />
                            <figcaption className="flex items-center justify-between gap-2 px-2.5 py-1.5 text-xs text-label-2">
                                <span className="inline-flex min-w-0 items-center gap-1.5">
                                    <Film className="size-3.5 shrink-0 text-label-3" />
                                    <span className="truncate">{vid.name}</span>
                                </span>
                                {vid.duration && <span className="shrink-0 font-mono text-label-3">{vid.duration}s</span>}
                            </figcaption>
                        </figure>
                    ))}
                </div>
            )}
            {zoom && (
                <div
                    role="dialog"
                    aria-modal="true"
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4 backdrop-blur-xs"
                    onClick={() => setZoom(null)}
                >
                    <div className="relative max-h-[90vh] max-w-5xl" onClick={(e) => e.stopPropagation()}>
                        <button
                            type="button"
                            onClick={() => setZoom(null)}
                            aria-label="Fermer"
                            className="absolute -top-10 right-0 grid size-8 place-items-center rounded-full bg-white/15 text-white hover:bg-white/25"
                        >
                            <X className="size-4" />
                        </button>
                        <img src={zoom.url} alt={zoom.name} className="max-h-[85vh] max-w-full rounded-xl object-contain shadow-2xl" />
                    </div>
                </div>
            )}
        </div>
    );
}

/** Files produced inside the code execution sandbox (Anthropic Files API), with inline preview & direct download. */
export function GeneratedSandboxFiles({ files }) {
    if (!Array.isArray(files) || files.length === 0) {
        return null;
    }
    return (
        <div className="mt-2.5 grid gap-2 first:mt-0" data-testid="generated-sandbox-files">
            {files.map((f) => {
                const name = f.filename || `Fichier généré (${f.file_id.slice(-6)})`;
                const lower = name.toLowerCase();
                const isVideo = (f.mime_type || '').startsWith('video/') || /\.(mp4|webm|mov)$/.test(lower);
                const isImage = (f.mime_type || '').startsWith('image/') || /\.(png|jpe?g|webp|gif|svg)$/.test(lower);
                if (isVideo) {
                    return (
                        <figure key={f.file_id} className="max-w-lg overflow-hidden rounded-xl border border-stroke bg-surface-2">
                            <video src={f.url} controls playsInline preload="metadata" className="aspect-video w-full bg-black object-contain" />
                            <figcaption className="flex items-center justify-between gap-2 px-3 py-2 text-xs text-label-2">
                                <span className="inline-flex min-w-0 items-center gap-1.5">
                                    <Film className="size-3.5 shrink-0 text-label-3" />
                                    <span className="truncate font-medium text-label-1">{name}</span>
                                </span>
                                <a href={f.download_url} download={f.filename || undefined} className="inline-flex shrink-0 items-center gap-1 rounded-full bg-fill-1 px-2.5 py-1 text-xs font-medium text-label-1 hover:bg-fill-2">
                                    <Download className="size-3" />Télécharger
                                </a>
                            </figcaption>
                        </figure>
                    );
                }
                if (isImage) {
                    return (
                        <figure key={f.file_id} className="max-w-md overflow-hidden rounded-xl border border-stroke bg-fill-1">
                            <img src={f.url} alt={name} loading="lazy" className="max-h-80 w-full object-contain bg-surface" />
                            <figcaption className="flex items-center justify-between gap-2 px-3 py-1.5 text-xs text-label-2">
                                <span className="truncate">{name}</span>
                                <a href={f.download_url} download={f.filename || undefined} className="inline-flex shrink-0 items-center gap-1 text-primary hover:underline">
                                    <Download className="size-3" />Télécharger
                                </a>
                            </figcaption>
                        </figure>
                    );
                }
                return (
                    <div
                        key={f.file_id}
                        className="flex w-full max-w-[500px] items-center gap-3.5 rounded-2xl border border-hairline bg-surface p-2.5 pr-3.5 shadow-[0_1px_2px_rgba(17,17,19,0.04)] transition-[border-color,box-shadow] duration-150 hover:border-stroke hover:shadow-[0_4px_14px_-6px_rgba(17,17,19,0.10)]"
                    >
                        <span className="grid size-11 shrink-0 place-items-center rounded-xl border border-hairline bg-surface-2/85 text-label-2">
                            <FileDown className="size-4" />
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="block truncate text-[14.5px] font-medium leading-snug text-label-1">{name}</span>
                            <span className="mt-0.5 block truncate text-[12.5px] leading-snug text-label-3">
                                Fichier généré
                            </span>
                        </span>
                        <div className="flex shrink-0 items-center gap-1.5">
                            <a href={f.url} target="_blank" rel="noopener noreferrer" className="inline-flex h-8 items-center gap-1 rounded-lg border border-hairline bg-surface px-2.5 text-[13px] font-medium text-label-1 shadow-[0_1px_1px_rgba(17,17,19,0.03)] transition-colors hover:border-stroke hover:bg-surface-2">
                                Ouvrir
                            </a>
                            <a href={f.download_url} download={f.filename || undefined} aria-label={`Télécharger ${name}`} className="grid size-8 place-items-center rounded-lg border border-hairline bg-surface text-label-2 shadow-[0_1px_1px_rgba(17,17,19,0.03)] transition-colors hover:border-stroke hover:bg-surface-2 hover:text-label-1">
                                <Download className="size-3.5" />
                            </a>
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

/** Subtle divider shown when Anthropic's server-side compaction summarized an ultra-long thread. */
export function CompactionDivider() {
    return (
        <div className="my-2 flex items-center gap-3 text-xs text-label-3" data-testid="compaction-divider">
            <span className="h-px flex-1 bg-hairline" />
            <span className="inline-flex items-center gap-1"><Sparkles className="size-3" />Contexte synthétisé automatiquement</span>
            <span className="h-px flex-1 bg-hairline" />
        </div>
    );
}
