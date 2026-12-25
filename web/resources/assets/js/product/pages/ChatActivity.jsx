import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconBrain as Brain, IconCalendarClock as CalendarClock, IconCheck as Check, IconCircleCheck as CheckCircle2, IconChevronRight as ChevronRight, IconCircle as Circle, IconAlertCircle as CircleAlert, IconCopy as Copy, IconDownload as Download, IconExternalLink as ExternalLink, IconFileDownload as FileDown, IconFileSpreadsheet as FileSpreadsheet, IconFileText as FileText, IconMovie as Film, IconWorld as Globe, IconPhoto as ImageIcon, IconPlayerStop as StopIcon, IconPresentation as Presentation, IconCircleDashed as CircleDashed, IconCircleDot as CircleDot, IconLoader2 as Loader2, IconMessagePlus as MessagePlus, IconSearch as Search, IconSparkles as Sparkles, IconTerminal2 as Terminal2, IconUsers as Users, IconX as X } from '@tabler/icons-react';
import { cn, humanMemoryTitle } from '../lib';
import { failureReason } from './approval';
import { ClickOutsidePopover } from '../components/ui/Overlays';
import { fileSize } from '../course-files';
import { AudioFile, VideoFile } from '../media/VideoFile.jsx';
import { badgeLink } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';

/** Formats elapsed seconds calmly like Claude Duet: "3 s", "1 min 24 s". */
function formatElapsed(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    if (s < 60) {
        return `${s} s`;
    }
    const m = Math.floor(s / 60);
    const rem = s % 60;
    return rem > 0 ? `${m} min ${rem} s` : `${m} min`;
}

/** Picks a crisp contextual Tabler icon for a tool category. */
function toolCategoryIcon(name) {
    if (!name) return Sparkles;
    if (name === 'web_search' || name === 'web_fetch' || name === 'chrome_browser' || name === 'cloud_browser') return Globe;
    if (name === 'memory' || name === 'advisor') return Brain;
    if (name === 'delegate') return Users;
    if (name === 'open_conversation') return MessagePlus;
    if (name === 'review') return CheckCircle2;
    if (name === 'schedule') return CalendarClock;
    if (name === 'code_execution' || name === 'bash_code_execution' || name === 'text_editor_code_execution') return Terminal2;
    if (name.startsWith('search_') || name === 'find_tutorials' || name === 'find_connected_tools' || name === 'list_app_endpoints' || name === 'list_courses') return Search;
    if (name.includes('video') || name.includes('film') || name.includes('scene') || name.includes('voiceover') || name.includes('music') || name === 'mount_video' || name === 'start_recording') return Film;
    if (name.includes('document') || name.includes('scenario') || name.includes('sop')) return FileText;
    return Sparkles;
}

/** Human-readable French memory path & command label (never leaks raw "view · /memories"). */
function formatMemoryDetail(input) {
    const cmd = input.command || 'view';
    const rawPath = String(input.path || '').trim();
    const file = rawPath.replace(/^\/?memories\/?/i, '').trim();
    const cleanName = file ? `« ${humanMemoryTitle(file)} »` : '';
    const cmdLabels = {
        view: cleanName ? `Lecture · ${cleanName}` : 'Notes consultées',
        create: cleanName ? `Création · ${cleanName}` : 'Nouvelle note',
        str_replace: cleanName ? `Mise à jour · ${cleanName}` : 'Note mise à jour',
        insert: cleanName ? `Ajout · ${cleanName}` : 'Note complétée',
        delete: cleanName ? `Suppression · ${cleanName}` : 'Note supprimée',
        rename: cleanName ? `Renommage · ${cleanName}` : 'Note renommée',
    };
    return cmdLabels[cmd] || (cleanName ? cleanName : null);
}

/** Copy-to-clipboard miniature button for inspected tool JSON blocks (Claude Duet C3 style). */
function CopyPayloadButton({ text }) {
    const [copied, setCopied] = useState(false);
    const copy = async (e) => {
        e.stopPropagation();
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        } catch {
            // Clipboard unavailable.
        }
    };
    return (
        <Tooltip label={copied ? 'Copié' : 'Copier'} side="top">
            <button
                type="button"
                onClick={copy}
                aria-label={copied ? 'Copié' : 'Copier'}
                className="inline-flex hit h-6 items-center gap-1 rounded-[var(--ds-radius-xs)] px-1.5 text-[12px] text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
            >
                {copied ? <Check stroke={1.5} className="size-3 text-[var(--ds-green)]" /> : <Copy stroke={1.5} className="size-3" />}
                <span>{copied ? 'Copié' : 'Copier'}</span>
            </button>
        </Tooltip>
    );
}

/** What only a technician reads: folded, shown from its start, copied whole. */
export function TechnicalDetails({ parts, label = 'Détails techniques' }) {
    const [open, setOpen] = useState(false);
    const filled = parts.filter(([, text]) => text);
    if (filled.length === 0) {
        return null;
    }
    return (
        <div className="grid justify-items-start gap-2 text-xs">
            <button type="button" onClick={() => setOpen((v) => !v)} aria-expanded={open} data-testid="technical-details" className={badgeLink}>
                {label}
                <ChevronRight stroke={1.5} className={cn('size-3 transition-transform duration-150', open && 'rotate-90')} aria-hidden="true" />
            </button>
            {open && filled.map(([name, text]) => (
                <div key={name} className="grid w-full gap-1">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-[12px] font-medium text-[var(--ds-text-muted)]">{name}</span>
                        <CopyPayloadButton text={text} />
                    </div>
                    <pre className="chat-scroll max-h-48 overflow-auto rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-0)] px-3 py-2 font-mono text-[12px] leading-relaxed text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-card-flat)]">
                        {text.length > 1200 ? `${text.slice(0, 1200)}\n…` : text}
                    </pre>
                </div>
            ))}
        </div>
    );
}

const siteOf = (url) => (url ? String(url).replace(/^https?:\/\/(www\.)?/, '').split('/')[0] : null);

/** Human-readable detail line for an inspected tool inside the collapsible activity drawer. */
function toolDetail(call) {
    const input = call.input || {};
    const result = call.result || {};
    switch (call.name) {
        case 'web_search':
            return input.query ? `« ${input.query} »${result.count ? ` · ${result.count} résultat${result.count > 1 ? 's' : ''}` : ''}` : null;
        case 'web_fetch':
            return siteOf(input.url || result.url);
        case 'cloud_browser':
            return result.did || siteOf(input.url);
        case 'chrome_browser':
            return result.clicked ? `Clique sur « ${result.clicked} »` : result.field ? `Écrit dans « ${result.field} »` : siteOf(input.url || result.url);
        case 'schedule':
            return result.deleted ? 'Supprimé' : result.when || null;
        case 'open_conversation':
            return input.title ? `« ${input.title} »` : null;
        case 'code_execution':
        case 'bash_code_execution':
            return null;
        case 'text_editor_code_execution':
            return input.path ? String(input.path).split('/').pop() : null;
        case 'use_connected_tool':
        case 'call_composio_tool':
            return input.summary || [call.connected_action?.app, call.connected_action?.label].filter(Boolean).join(' · ') || null;
        case 'find_connected_tools':
            return input.search ? `« ${input.search} »` : null;
        case 'call_app_api':
            // What the action does, then the sentence of the agent; of a reading, that sentence is enough.
            return [call.api_action?.method !== 'GET' && call.api_action?.label, call.api_action?.summary || input.summary].filter(Boolean).join(' · ') || null;
        case 'list_app_endpoints':
            return input.query ? `Domaine « ${input.query} »` : (result.total_endpoints ? `${result.total_endpoints} actions disponibles` : null);
        case 'memory':
            return formatMemoryDetail(input);
        case 'edit_presentation':
        case 'edit_slides':
            return result.summary || null;
        case 'look_at_files':
            return (input.names || []).map((n) => String(n).replace(/^controle-/, '')).join(', ') || null;
        case 'open_in_sandbox':
            return (result.files || []).map((f) => String(f.path || '').replace('$INPUT_DIR/', '')).join(', ') || null;
        case 'read_document':
        case 'edit_document':
            return result.title || null;
        case 'search_conversations':
            return input.query ? `« ${input.query} »` : null;
        case 'generate_visual':
        case 'insert_visual_diagram':
        case 'insert_sop_visual':
            return input.title || result.title || null;
        case 'search_knowledge_base':
        case 'search_company_knowledge':
        case 'search_knowledge':
            return input.query
                ? `« ${input.query} »${result.chunks_count ? ` · ${result.chunks_count} extrait${result.chunks_count > 1 ? 's' : ''}` : ''}${result.assets_count ? ` · ${result.assets_count} ressource${result.assets_count > 1 ? 's' : ''}` : ''}`
                : null;
        case 'use_knowledge_asset':
            if (input.action === 'import_to_video') {
                return result.imported_count ? `${result.imported_count} ressource${result.imported_count > 1 ? 's' : ''} importée${result.imported_count > 1 ? 's' : ''}` : 'Importation de ressources…';
            }
            return result.title || (input.action === 'list_assets' ? `${result.count ?? 0} ressource(s)` : null);
        // The former 2D engine (draft_2d_scene, prepare_voiceover, search_style_references): only read in old conversations.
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

/** A tool's input or result as text, whole: the row shows the start of it, « Copier » takes it all. */
export function formatStepPayload(obj) {
    if (!obj || typeof obj !== 'object') {
        return null;
    }
    const entries = Object.entries(obj).filter(([, v]) => v !== null && v !== undefined && v !== '');
    if (entries.length === 0) {
        return null;
    }
    try {
        return JSON.stringify(Object.fromEntries(entries), null, 2);
    } catch {
        return null;
    }
}

/** One step of the plan of the agent: to do, under way, done, failed, skipped or stopped, each with its own sign. */
function TaskRow({ step }) {
    const Icon = { done: CheckCircle2, failed: CircleAlert, skipped: CircleDashed, stopped: StopIcon }[step.status] || Circle;
    const aside = { skipped: 'sautée', stopped: 'arrêtée' }[step.status];
    return (
        <li className="flex items-center gap-2.5 text-[13px] leading-5" data-status={step.status}>
            <span className="grid size-4 shrink-0 place-items-center" aria-hidden>
                {step.status === 'in_progress'
                    ? <CircleDot stroke={1.5} className="size-3.5 text-[var(--ds-brand)]" />
                    : <Icon stroke={1.5} className={cn('size-3.5', step.status === 'failed' ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-text-muted)]', step.status === 'pending' && 'opacity-45')} />}
            </span>
            <span
                className={cn(
                    'min-w-0 truncate',
                    step.status === 'in_progress' ? 'font-medium text-[var(--ds-text-primary)]'
                        : step.status === 'failed' ? 'font-medium text-[var(--ds-danger)]'
                            : step.status === 'pending' ? 'text-[var(--ds-text-secondary)]' : 'text-[var(--ds-text-muted)]',
                )}
            >
                {step.title}
            </span>
            {aside && <span className="shrink-0 text-xs text-[var(--ds-text-muted)]">· {aside}</span>}
        </li>
    );
}

const stepsOf = (message) => (message.tool_calls || []).filter((c) => !c.confirm && c.name !== 'update_progress');

/** What the agent is doing in the answer it is at, in a line. */
export function doingNow(message, toolLabel) {
    const call = stepsOf(message).findLast((c) => c.status === 'running');
    if (message.writing) {
        return message.writing === 'update_scenario' ? 'Écriture du scénario…' : 'Écriture du document…';
    }
    if (message.progress?.focus) {
        return message.progress.focus;
    }
    if (call) {
        const detail = toolDetail(call);
        return detail ? `${toolLabel(call.name)} · ${detail}` : `${toolLabel(call.name)}…`;
    }
    return (message.text || '').trim() ? 'Rédaction de la réponse…' : 'Réflexion en cours…';
}

/**
 * Claude-style live task progress + natural summary accordion + inline-expandable steps
 * (Thinking, tool executions, thumbnails, request/response details) matching claude.ai.
 */
export function ActivityProgress({ message, toolLabel, pageTools, isRunning, live = false, suspended = false, stopped = false }) {
    const [open, setOpen] = useState(false);
    const [thinkingOpen, setThinkingOpen] = useState(false);
    const [expandedSteps, setExpandedSteps] = useState({});
    const [tasksOpen, setTasksOpen] = useState(false);
    const [elapsedSec, setElapsedSec] = useState(0);

    const visibleCalls = stepsOf(message);
    const thinking = (message.thinking || '').trim();
    const rawSteps = Array.isArray(message.progress?.steps) ? message.progress.steps : [];
    const liveFocus = message.progress?.focus || '';
    // `live`: between two steps, nothing runs and yet the agent is at it.
    const active = isRunning && (live || message.status === 'streaming' || visibleCalls.some((c) => c.status === 'running'));
    // Waiting for a click, or paused: the steps left are still to come.
    const settled = !isRunning && !suspended;
    // Over: a step begun is done if the answer went to its end, one never begun was skipped; stopped or failed, neither was made.
    const cut = stopped || message.status === 'failed';
    const steps = settled
        ? rawSteps.map((s) => (['in_progress', 'pending'].includes(s.status) ? { ...s, status: cut ? 'stopped' : s.status === 'pending' ? 'skipped' : 'done' } : s))
        : rawSteps;
    const seconds = message.duration_s ?? (elapsedSec || null);
    const hasDetails = thinking !== '' || visibleCalls.length > 0 || steps.length > 0;

    useEffect(() => {
        if (!active || !message._startedAt) {
            return undefined;
        }
        const update = () => setElapsedSec(Math.max(0, Math.floor((Date.now() - message._startedAt) / 1000)));
        update();
        const timer = setInterval(update, 1000);
        return () => clearInterval(timer);
    }, [active, message._startedAt]);

    useEffect(() => {
        if (active && rawSteps.length > 0) {
            setTasksOpen(true);
        } else if (settled) {
            setTasksOpen(false);
        }
    }, [active, settled, rawSteps.length]);

    if (steps.length === 0 && !hasDetails && !(active && liveFocus)) {
        return null;
    }

    const failedCount = visibleCalls.filter((c) => c.status === 'failed').length;
    const stepThumbs = visibleCalls.map(toolThumbnail).filter(Boolean).slice(0, 3);
    const runningCall = visibleCalls.findLast((c) => c.status === 'running') || null;
    const ActivePhaseIcon = runningCall
        ? toolCategoryIcon(runningCall.name)
        : (thinking !== '' && !(message.text || '').trim() ? Brain : null);

    // Claude-style natural summary: "Mémoire lue, recherche web et 3 étapes supplémentaires"
    let focusLine = '';
    if (active) {
        focusLine = doingNow(message, toolLabel);
    } else {
        const units = visibleCalls.length + (thinking !== '' ? 1 : 0);
        if (units === 1) {
            const only = visibleCalls[0];
            focusLine = only ? [toolLabel(only.name), toolDetail(only)].filter(Boolean).join(' · ') : 'Réflexion';
            focusLine += seconds >= 2 ? ` · ${formatElapsed(seconds)}` : '';
        } else if (units > 1) {
            focusLine = [seconds >= 1 && `A travaillé ${formatElapsed(seconds)}`, `${units} étapes`].filter(Boolean).join(' · ');
        }
        if (failedCount > 0 && units > 0) {
            focusLine += ` · ${failedCount} échec${failedCount > 1 ? 's' : ''}`;
        }
    }

    const quickLinks = visibleCalls.filter((c) => pageTools[c.name] && c.status === 'done' && c.result?.url);
    const doneTasksCount = steps.filter((s) => s.status === 'done').length;

    const toggleStep = (id) => setExpandedSteps((prev) => ({ ...prev, [id]: !prev[id] }));
    const settledLabel = focusLine || (steps.length > 0 ? `${doneTasksCount} étape${doneTasksCount > 1 ? 's' : ''} sur ${steps.length}` : 'Activité');

    return (
        <div className="mb-2 grid gap-2 last:mb-0" data-testid="activity-progress">
            {active ? (
                <div className="grid justify-items-start gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={() => hasDetails && setOpen((v) => !v)}
                            disabled={!hasDetails}
                            aria-expanded={open}
                            data-testid="activity-toggle"
                            className={cn(
                                'inline-flex max-w-full items-center gap-2 rounded-full bg-[var(--ds-surface-2)] px-3.5 py-1.5 text-left text-[13.5px] text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-card-flat)] transition-colors duration-150',
                                hasDetails ? 'cursor-pointer hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]' : 'cursor-default',
                            )}
                        >
                            {ActivePhaseIcon ? (
                                <ActivePhaseIcon stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-brand)] motion-reduce:animate-none" aria-hidden="true" />
                            ) : (
                                <span className="duet-wait-discs" aria-hidden="true"><span /><span /></span>
                            )}
                            <span className="truncate font-normal">{focusLine}</span>
                            {elapsedSec >= 2 && (
                                <span className="shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">· {formatElapsed(elapsedSec)}</span>
                            )}
                            {hasDetails && (
                                <ChevronRight stroke={1.5} className={cn('size-3.5 shrink-0 text-[var(--ds-text-muted)] transition-transform duration-150', open && 'rotate-90')} />
                            )}
                        </button>
                        {steps.length > 0 && (
                            <button
                                type="button"
                                onClick={() => setTasksOpen((v) => !v)}
                                aria-expanded={tasksOpen}
                                className="inline-flex hit h-7 items-center gap-1 rounded-full px-2.5 text-xs text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-secondary)]"
                            >
                                <span className="tabular-nums">{doneTasksCount}/{steps.length} étapes</span>
                                <ChevronRight stroke={1.5} className={cn('size-3 transition-transform duration-150', tasksOpen && 'rotate-90')} />
                            </button>
                        )}
                    </div>
                    {steps.length > 0 && tasksOpen && (
                        <div className="w-full max-w-[520px] overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] px-3.5 py-2.5 shadow-[var(--ds-shadow-card-flat)]" data-testid="progress-steps">
                            <ul className="grid gap-1.5">
                                {steps.map((step, i) => <TaskRow key={`${i}-${step.title}`} step={step} />)}
                            </ul>
                        </div>
                    )}
                </div>
            ) : (
                <div className="flex min-w-0 flex-wrap items-center gap-2 px-1">
                    <button
                        type="button"
                        onClick={() => hasDetails && setOpen((v) => !v)}
                        disabled={!hasDetails}
                        className={cn(
                            'group/focus inline-flex min-w-0 max-w-full items-center gap-1 py-0.5 text-left text-xs text-[var(--ds-text-muted)] transition-colors',
                            hasDetails ? 'cursor-pointer hover:text-[var(--ds-text-secondary)]' : 'cursor-default',
                        )}
                        aria-expanded={open}
                        data-testid="activity-toggle"
                    >
                        <span className="truncate">{settledLabel}</span>
                        {hasDetails && (
                            <ChevronRight stroke={1.5} className={cn('size-3 shrink-0 transition-transform duration-150', open && 'rotate-90')} />
                        )}
                    </button>
                    {!open && stepThumbs.length > 0 && (
                        <span className="flex shrink-0 items-center gap-1">
                            {stepThumbs.map((src) => (
                                <img key={src} src={src} alt="" className="size-5 rounded border border-[var(--ds-border-divider)] object-cover" />
                            ))}
                        </span>
                    )}
                    {quickLinks.map((c) => (
                        <Link key={c.tool_use_id} to={c.result.url} className={badgeLink}>
                            {pageTools[c.name]()}<ArrowUpRight stroke={1.5} className="size-3" aria-hidden />
                        </Link>
                    ))}
                </div>
            )}

            {open && hasDetails && (
                <div
                    className="motion-fade divide-y divide-[var(--ds-border-divider)] overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-card-flat)]"
                    data-testid="activity-drawer"
                >
                    {!active && steps.length > 0 && (
                        <div className="px-3.5 py-2.5" data-testid="progress-steps">
                            <p className="mb-1.5 text-[12px] font-medium text-[var(--ds-text-muted)]">
                                {doneTasksCount}/{steps.length} {steps.length > 1 ? 'étapes faites' : 'étape faite'}
                            </p>
                            <ul className="grid gap-1">
                                {steps.map((step, i) => <TaskRow key={`${i}-${step.title}`} step={step} />)}
                            </ul>
                        </div>
                    )}
                    {thinking !== '' && (
                        <div>
                            <button
                                type="button"
                                onClick={() => setThinkingOpen((v) => !v)}
                                aria-expanded={thinkingOpen}
                                className="flex w-full items-center gap-2 px-3.5 py-2.5 text-left text-[13.5px] text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Brain stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                <span className="font-medium text-[var(--ds-text-primary)]">Réflexion</span>
                                <ChevronRight stroke={1.5} className={cn('ml-auto size-3.5 shrink-0 text-[var(--ds-text-muted)] transition-transform duration-150', thinkingOpen && 'rotate-90')} />
                            </button>
                            {thinkingOpen && (
                                <div className="px-3.5 pb-3 pt-0.5">
                                    <p className="chat-scroll max-h-64 overflow-y-auto whitespace-pre-wrap rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-0)] px-3 py-2.5 text-[13px] leading-relaxed text-[var(--ds-text-secondary)]">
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
                        // Nothing runs any more: a tool still marked so was stopped with the answer.
                        const halted = call.status === 'running' && !isRunning;
                        const CategoryIcon = toolCategoryIcon(call.name);

                        return (
                            <div key={call.tool_use_id}>
                                <button
                                    type="button"
                                    disabled={!canInspect}
                                    onClick={() => canInspect && toggleStep(call.tool_use_id)}
                                    aria-expanded={canInspect ? isExpanded : undefined}
                                    className={cn(
                                        'flex w-full items-center gap-2 px-3.5 py-2.5 text-left text-[13.5px] transition-colors',
                                        canInspect ? 'cursor-pointer hover:bg-[var(--ds-fill-ghost-hover)]' : 'cursor-default',
                                    )}
                                >
                                    {halted ? (
                                        <StopIcon stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                    ) : call.status === 'running' ? (
                                        <Loader2 stroke={1.5} className="size-3.5 shrink-0 animate-spin text-[var(--ds-brand)]" />
                                    ) : call.status === 'failed' ? (
                                        <CircleAlert stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-danger)]" />
                                    ) : (
                                        <CategoryIcon stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                    )}
                                    <span className="shrink-0 font-medium text-[var(--ds-text-primary)]">{toolLabel(call.name)}</span>
                                    {detail && (
                                        <span className="min-w-0 truncate text-[13px] text-[var(--ds-text-secondary)]">{detail}</span>
                                    )}
                                    <span className="ml-auto flex shrink-0 items-center gap-2">
                                        {halted && <span className="text-xs text-[var(--ds-text-muted)]">arrêtée</span>}
                                        {thumb && (
                                            <img src={thumb} alt="" className="size-6 shrink-0 rounded-[var(--ds-radius-xs)] border border-[var(--ds-border-tile)] object-cover" />
                                        )}
                                        {canInspect && (
                                            <ChevronRight stroke={1.5} className={cn('size-3.5 shrink-0 text-[var(--ds-text-muted)] transition-transform duration-150', isExpanded && 'rotate-90')} />
                                        )}
                                    </span>
                                </button>
                                {isExpanded && canInspect && (
                                    <div className="grid gap-2.5 px-3.5 pb-3.5 pt-0.5 text-xs">
                                        {call.status === 'failed' && (
                                            <p className="rounded-[var(--ds-radius-base)] bg-[var(--ds-danger-bg)] px-3 py-2 text-[var(--ds-danger)]">
                                                {failureReason(call.result)}
                                            </p>
                                        )}
                                        {detail && <p className="text-[13px] leading-relaxed text-[var(--ds-text-secondary)]">{detail}</p>}
                                        {thumb && <img src={thumb} alt={detail || toolLabel(call.name)} loading="lazy" className="w-full max-w-md rounded-[var(--ds-radius-base)] border border-[var(--ds-border-tile)]" />}
                                        <TechnicalDetails parts={[['Entrée', reqPreview], ['Résultat', resPreview]]} />
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

/** Claude Duet compact SourcesPopover trigger + floating structured source list (C5). */
export function CitationsBar({ citations }) {
    const [open, setOpen] = useState(false);
    if (!Array.isArray(citations) || citations.length === 0) {
        return null;
    }
    return (
        <div className="mt-2.5 flex flex-wrap items-center gap-1.5 first:mt-0" data-testid="citations-bar">
            <ClickOutsidePopover
                open={open}
                onClose={() => setOpen(false)}
                side="bottom"
                align="start"
                popover={(
                    <div
                        className="chat-scroll max-h-80 w-[320px] max-w-[calc(100vw-24px)] overflow-y-auto rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-2 shadow-[var(--ds-shadow-popover)]"
                        data-testid="citations-popover"
                    >
                        <div className="flex items-center justify-between px-2 pt-1 pb-2 text-xs font-medium text-[var(--ds-text-muted)]">
                            <span>Sources</span>
                            <span className="tabular-nums">{citations.length}</span>
                        </div>
                        <ul className="grid gap-1">
                            {citations.map((src, i) => (
                                <li key={`${src.url}-${i}`}>
                                    <a
                                        href={src.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="group/src flex items-start gap-2.5 rounded-[var(--ds-radius-base)] px-2 py-2 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                    >
                                        <span className="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full bg-[var(--ds-fill-secondary)] text-[12px] font-semibold tabular-nums text-[var(--ds-text-secondary)]">
                                            {i + 1}
                                        </span>
                                        <span className="grid min-w-0 flex-1 gap-0.5">
                                            <span className="line-clamp-2 break-words text-[13px] font-medium leading-snug text-[var(--ds-text-primary)] group-hover/src:text-[var(--ds-accent)]">
                                                {src.title || src.domain || src.url}
                                            </span>
                                            {src.domain && (
                                                <span className="truncate text-[12px] text-[var(--ds-text-muted)]">
                                                    {src.domain}
                                                </span>
                                            )}
                                            {src.cited_text && (
                                                <span className="line-clamp-2 text-[12px] leading-snug text-[var(--ds-text-secondary)]">
                                                    {src.cited_text}
                                                </span>
                                            )}
                                        </span>
                                        <ExternalLink stroke={1.5} className="mt-1 size-3.5 shrink-0 text-[var(--ds-text-muted)] opacity-60 transition-opacity group-hover/src:opacity-100" />
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            >
                <button
                    type="button"
                    onClick={() => setOpen((v) => !v)}
                    aria-expanded={open}
                    data-testid="citations-trigger"
                    className={cn(
                        'inline-flex hit h-7 items-center gap-1.5 rounded-full bg-[var(--ds-surface-2)] px-3 text-xs font-medium text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-card-flat)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                        open && 'bg-[var(--ds-fill-ghost-selected)] text-[var(--ds-text-primary)]',
                    )}
                >
                    <Globe stroke={1.5} className="size-3.5 text-[var(--ds-text-muted)]" />
                    <span>Sources ({citations.length})</span>
                    <ChevronRight stroke={1.5} className={cn('size-3 text-[var(--ds-text-muted)] transition-transform duration-150', open && 'rotate-90')} />
                </button>
            </ClickOutsidePopover>
        </div>
    );
}

const MEMORY_MUTATION_COMMANDS = new Set(['create', 'str_replace', 'insert', 'rename']);

/** Claude Duet C7 MemoryPillToast: subtle clickable pill shown under an answer whenever the agent saves/updates company memory. */
export function MemoryPillToast({ calls, onOpenMemory }) {
    const writes = (calls || []).filter(
        (c) => c.name === 'memory' && c.status === 'done' && MEMORY_MUTATION_COMMANDS.has(c.input?.command),
    );
    if (writes.length === 0) {
        return null;
    }
    const latest = writes.at(-1);
    const { command, file_text: whole, new_str: replaced, insert_text: inserted, new_path: renamed } = latest.input || {};
    const path = String((command === 'rename' && renamed) || latest.input?.path || '');
    const label = path
        ? `${path.startsWith('/memories/savoir-faire/') ? 'Savoir-faire gardé' : 'Mémoire mise à jour'} · ${humanMemoryTitle(path)}`
        : 'Préférence mémorisée';

    return (
        <div className="mt-2 flex flex-wrap items-center gap-1.5 first:mt-0" data-testid="memory-pill-toast">
            <button
                type="button"
                onClick={() => onOpenMemory?.({ path, added: replaced || inserted || whole || '' })}
                className="inline-flex hit h-7 max-w-full items-center gap-1.5 rounded-full bg-[var(--ds-surface-2)] px-3 text-xs font-medium text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-card-flat)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
            >
                <Brain stroke={1.5} className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />
                <span className="truncate">{label}</span>
            </button>
        </div>
    );
}

/** Inline gallery of AI-generated images, cinema video clips and music right inside the conversation thread. */
export function GeneratedMediaGallery({ calls }) {
    const [zoom, setZoom] = useState(null);
    const images = [];
    const videos = [];
    const sounds = [];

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
        } else if (call.name === 'generate_music') {
            sounds.push(...call.result.generated.filter((item) => item?.url));
        }
    }

    if (images.length === 0 && videos.length === 0 && sounds.length === 0) {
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
                            className="group relative overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)] text-left transition hover:border-[var(--ds-border-strong)]"
                        >
                            <img src={img.url} alt={img.name} loading="lazy" className="aspect-video w-full object-cover transition duration-300 group-hover:scale-[1.02]" />
                            <span className="flex items-center gap-1.5 px-2.5 py-1.5 text-xs text-[var(--ds-text-secondary)]">
                                <ImageIcon className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                <span className="truncate">{img.name}</span>
                            </span>
                        </button>
                    ))}
                </div>
            )}
            {videos.length > 0 && (
                <div className={cn('grid gap-2', videos.length === 1 ? 'max-w-lg grid-cols-1' : 'grid-cols-1 sm:grid-cols-2')}>
                    {videos.map((vid) => (
                        <figure key={vid.name} className="overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-2)]">
                            <VideoFile src={vid.url} muted ratio={16 / 9} className="rounded-none border-0" />
                            <figcaption className="flex items-center justify-between gap-2 px-2.5 py-1.5 text-xs text-[var(--ds-text-secondary)]">
                                <span className="inline-flex min-w-0 items-center gap-1.5">
                                    <Film className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                    <span className="truncate">{vid.name}</span>
                                </span>
                                {vid.duration && <span className="shrink-0 font-mono text-[var(--ds-text-muted)]">{vid.duration}s</span>}
                            </figcaption>
                        </figure>
                    ))}
                </div>
            )}
            {/* Composed again, the music has the same name: only the last one is there to hear. */}
            {sounds.length > 0 && <div className="max-w-lg"><AudioFile src={sounds.at(-1).url} /></div>}
            {zoom && (
                <div
                    role="dialog"
                    aria-modal="true"
                    className="fixed inset-0 z-50 flex items-center justify-center bg-[var(--ds-scrim)] p-4 backdrop-blur-xs"
                    onClick={() => setZoom(null)}
                >
                    <div className="relative max-h-[90vh] max-w-5xl" onClick={(e) => e.stopPropagation()}>
                        <button
                            type="button"
                            onClick={() => setZoom(null)}
                            aria-label="Fermer"
                            className="absolute -top-10 right-0 grid hit size-8 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)] hover:bg-[var(--ds-surface-3)]"
                        >
                            <X stroke={1.5} className="size-4" />
                        </button>
                        <img src={zoom.url} alt={zoom.name} className="max-h-[85vh] max-w-full rounded-[var(--ds-radius-menu)] object-contain shadow-[var(--ds-shadow-popover)]" />
                    </div>
                </div>
            )}
        </div>
    );
}

const BLUE = 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]';
const AQUA = 'bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)]';

/** The office files the agent makes, as their owners call them. */
const MADE_FILES = {
    xlsx: [FileSpreadsheet, AQUA, 'Excel'],
    csv: [FileSpreadsheet, AQUA, 'Tableau CSV'],
    docx: [FileText, BLUE, 'Word'],
    pptx: [Presentation, 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]', 'PowerPoint'],
    pdf: [FileText, 'bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)]', 'PDF'],
};

/** The files the agent made in its sandbox, under the answer that made them: seen here or downloaded. */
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
                const isImage = /\.(png|jpe?g|webp|gif)$/.test(lower) || (/^image\/(?!svg)/.test(f.mime_type || '') && !lower.endsWith('.svg'));
                if (isVideo) {
                    return (
                        <figure key={f.file_id} className="max-w-lg overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-2)]">
                            <VideoFile src={f.url} ratio={16 / 9} className="rounded-none border-0" />
                            <figcaption className="flex items-center justify-between gap-2 px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                                <span className="inline-flex min-w-0 items-center gap-1.5">
                                    <Film className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                    <span className="truncate font-medium text-[var(--ds-text-primary)]">{name}</span>
                                </span>
                                <a href={f.download_url} download={f.filename || undefined} className="inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--ds-fill-ghost-hover)] px-2.5 py-1 text-xs font-medium text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-nav-active)]">
                                    <Download className="size-3" />Télécharger
                                </a>
                            </figcaption>
                        </figure>
                    );
                }
                if (isImage) {
                    return (
                        <figure key={f.file_id} className="max-w-md overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]">
                            <img src={f.url} alt={name} loading="lazy" className="max-h-80 w-full object-contain bg-[var(--ds-surface-1)]" />
                            <figcaption className="flex items-center justify-between gap-2 px-3 py-1.5 text-xs text-[var(--ds-text-secondary)]">
                                <span className="truncate">{name}</span>
                                <a href={f.download_url} download={f.filename || undefined} className="inline-flex shrink-0 items-center gap-1 text-[var(--ds-brand)] hover:underline">
                                    <Download className="size-3" />Télécharger
                                </a>
                            </figcaption>
                        </figure>
                    );
                }
                const extension = lower.includes('.') ? lower.split('.').pop() : '';
                const [Icon, tint, label] = MADE_FILES[extension] || [FileDown, BLUE, extension ? `Fichier ${extension.toUpperCase()}` : 'Fichier'];
                return (
                    <div
                        key={f.file_id}
                        className="flex w-full max-w-[448px] items-center gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] p-3 shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <span className={cn('grid size-10 shrink-0 place-items-center rounded-[var(--ds-radius-tile)]', tint)}>
                            <Icon stroke={1.5} className="size-[18px]" />
                        </span>
                        <a href={f.url} target="_blank" rel="noopener noreferrer" className="min-w-0 flex-1">
                            <span className="block truncate text-[14.5px] font-semibold leading-snug text-[var(--ds-text-primary)]">{name}</span>
                            <span className="mt-0.5 block truncate text-[12.5px] leading-snug text-[var(--ds-text-muted)]">
                                {[label, f.size > 0 ? fileSize(f.size) : null].filter(Boolean).join(' · ')}
                            </span>
                        </a>
                        <Tooltip label={`Télécharger ${name}`} side="top">
                            <a
                                href={f.download_url}
                                download={f.filename || undefined}
                                aria-label={`Télécharger ${name}`}
                                className="grid hit size-8 shrink-0 place-items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-secondary-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Download stroke={1.5} className="size-4" />
                            </a>
                        </Tooltip>
                    </div>
                );
            })}
        </div>
    );
}

/** Subtle divider shown when Anthropic's server-side compaction summarized an ultra-long thread. */
export function CompactionDivider() {
    return (
        <div className="my-2 flex items-center gap-3 text-xs text-[var(--ds-text-muted)]" data-testid="compaction-divider">
            <span className="h-px flex-1 bg-[var(--ds-border-divider)]" />
            <span className="inline-flex items-center gap-1"><Sparkles className="size-3" />Contexte synthétisé automatiquement</span>
            <span className="h-px flex-1 bg-[var(--ds-border-divider)]" />
        </div>
    );
}
