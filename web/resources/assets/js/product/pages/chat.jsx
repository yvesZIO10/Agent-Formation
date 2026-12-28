import { Suspense, lazy, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconBook as BookOpen, IconBox as Box, IconBrain as Brain, IconBuilding as Building2, IconCalendarClock as CalendarClock, IconCheck as Check, IconMovie as Clapperboard, IconClock as Clock, IconCloud as Cloud, IconCreditCard as CreditCard, IconDownload as Download, IconMovie as Film, IconWorld as Globe, IconSchool as GraduationCap, IconLink as Link2, IconListNumbers as ListOrdered, IconMessage as MessageSquare, IconDeviceDesktop as Monitor, IconPalette as Palette, IconPlayerPlay as Play, IconRectangle as RectangleHorizontal, IconRectangleVertical as RectangleVertical, IconSquare as Square, IconUpload as Upload, IconChevronDown as ChevronDown, IconAlertCircle as CircleAlert, IconCircleCheck as CircleCheck, IconFile as File, IconFileMusic as FileAudio, IconPhoto as FileImage, IconFileText as FileText, IconVideo as FileVideo, IconFolder as Folder, IconBulb as Lightbulb, IconLoader2 as Loader2, IconDevices as MonitorSmartphone, IconLayoutSidebarRight as PanelRight, IconPaperclip as Paperclip, IconPlus as Plus, IconRadio as Radio, IconSparkles as Sparkles, IconTrash as Trash2, IconWifiOff as WifiOff, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { askedAgain, onlyGathered, reportVideo, stableLink, useVideoProgress } from '../media/progress';
import { VideoFile } from '../media/VideoFile';
import { ObjectCanvas } from '../canvas/ObjectCanvas';
import { FilmFrame, VideoProgressCard } from '../media/VideoProgressCard';
import { appFields, connectedToolFields, connectedToolVerb, describeDeletion, failureReason, namesIn, webAct } from './approval';
import { ActivityProgress, doingNow, CitationsBar, CompactionDivider, GeneratedMediaGallery, GeneratedSandboxFiles, MemoryPillToast, TechnicalDetails, formatStepPayload } from './ChatActivity';
import { AddToCourseDialog } from './AddToCourseDialog';
import { ChromeTabCaptureDialog } from './ChromeTabCaptureDialog';
import { VideoUrlImportDialog } from './VideoUrlImportDialog';
import { QuestionCard } from './QuestionCard';
import { AgentStopped, Forbidden, LoadError, Loading } from '../common';
import { CREDITS_UPDATED, announceCreditsExhausted, api, canManage, canSeeTeams, cn, creditsText, focusComposer, humanError, humanMemoryTitle, isCreditsExhaustedCode, onPhone, readDraft, readPlanRequest, requestHeaders, saveDraft, savePlanRequest, timezone, upload, useResource } from '../lib';
import { EVENT_TYPES, applyEvent, costOf, foldSteps, fromServer, isBusy, stoppedTurn, turnStart } from './thread-events.js';
import { HELPER_TOOLS, HelpersCard } from './HelpersCard';
import { toolLabel, VIDEO_TOOLS } from './tool-labels';
import { missingDocumentsLine, requestLine } from '../request-line';
import { ACTIVE } from '../request-status.js';
import { Brand, ThreadMenu, UnfoldSidebar, useConversations, useSession } from '../shell';
import { BoxLoader } from '../ui/brand';
import { Button, buttonVariants } from '../ui/button';
import { Dialog, DialogContent, ImageView } from '../ui/dialog';
import { Input, Textarea } from '../ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '../ui/popover';
import {
    CHAT_COLUMN, ChatAssistantTurn, ChatComposer, ChatComposerPanel, ChatDateDivider, ChatDictation, ChatErrorBanner, ChatFollowUps, ChatHeader, ChatNoteCard, ChatThreadViewport, ChatUserBubble, ChatUserEditBox, DuetObjectLink, DuetPreviewCard, DuetProgressCard, DuetProposalCard, DuetSpecSheet, DuetSystemNotice, exportChatMarkdown, formatChatModel, formatThreadDateLabel,
} from '../ui/chat-primitives';
import { IconButton } from '../ui/icon-button';
import { Alert, Badge, badgeLink } from '../ui/misc';
import { PausedRequestCard } from '../ui/paused-request-card';
import { ARCADE_USE_CASE_PILLS } from '../templates';
import { parsePartial } from '../canvas/scenario-doc.js';
import { VoiceConsole, useVoice } from './VoiceMode.jsx';
import { FirstSteps } from './home';
// The editor of the canvas is loaded when the canvas opens, not with the thread.
const Canvas = lazy(() => import('../canvas/Canvas.jsx').then((m) => ({ default: m.Canvas })));
const VIDEO_READY = 'La vidéo est prête';
/** Video production tools whose draft, preview, and final playback live in the Canvas panel. */
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { Tooltip } from '../ui/tooltip';

/**
 * The thread of the creator. Design and interactions: docs/DESIGN.md. The page
 * only reads the events of the thread: Claude answers on the server, a closed
 * tab stops nothing, and coming back reads on from the last event.
 */



/** What the primary profiles are for: the three are always on top of the picker. */
const claudeModes = () => ({
    'demobox-fast': [__('Fast'), __('Short answers, at the lowest cost')],
    'demobox-standard': [__('Standard'), __('The balance, by default')],
    'demobox-deep': [__('Deep'), __('For complex software and long scenarios')],
});
const DEFAULT_MODEL = 'demobox-standard';

const effortLabels = () => ({
    none: __('None'),
    minimal: __('Minimal'),
    low: __('Low'),
    medium: __('Medium'),
    high: __('High'),
    xhigh: __('Very high'),
    max: __('Maximum'),
});

/** The models the plan offers (GET conversation-models); null while they load. */
export function useModels(workspace, plan = true) {
    const [models, setModels] = useState(null);
    useEffect(() => {
        api('GET', `/api/workspaces/${workspace.id}/conversation-models`)
            .then((r) => setModels(r.data))
            .catch(() => setModels([]));
    }, [workspace.id, plan]);
    return models;
}

function ModelItem({ model, current, onSelect }) {
    const [mode, hint] = claudeModes()[model.key] || [null, model.description];
    return (
        <DropdownMenuItem onSelect={onSelect} className="h-auto items-start py-2">
            <span className="grid min-w-0 flex-1 gap-0.5">
                <span><span className="text-[var(--ds-text-primary)]">{model.name}</span> {mode && <span className="text-[var(--ds-text-muted)]">{mode}</span>}</span>
                {hint && <span className="line-clamp-2 text-xs text-[var(--ds-text-muted)]">{hint}</span>}
            </span>
            {model.key === current && <Check className="mt-0.5 text-[var(--ds-brand)]" />}
        </DropdownMenuItem>
    );
}

/**
 * Claude first, the other models of the plan under "More models", and the
 * effort of the current model under its own submenu, as at Kimi.
 */
function ModelPicker({ models, value, effort, onChange, side = 'top' }) {
    if (!models || models.length === 0) {
        return null;
    }
    const current = models.find((m) => m.key === value) || models.find((m) => m.key === DEFAULT_MODEL) || models[0];
    const chosenEffort = current.efforts.includes(effort) ? effort : current.default_effort;
    const claude = models.filter((m) => claudeModes()[m.key]);
    const others = models.filter((m) => !claudeModes()[m.key]);
    const pick = (m) => onChange(m.key, m.efforts.includes(chosenEffort) ? chosenEffort : m.default_effort);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                className="flex h-8 min-w-0 max-w-[120px] items-center gap-1 rounded-md px-1.5 text-[13px] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] @[460px]:max-w-[168px] @[520px]:h-9 @[520px]:px-2 @[520px]:text-sm @[580px]:max-w-none"
                aria-label={`${__('Choose the model')} (${current.name}${chosenEffort ? ` · ${effortLabels()[chosenEffort] || chosenEffort}` : ''})`}
            >
                <span className="min-w-0 truncate text-[var(--ds-text-primary)]">{current.name}</span>
                {chosenEffort && <span className="hidden shrink-0 text-[var(--ds-text-muted)] @[580px]:inline">{effortLabels()[chosenEffort] || chosenEffort}</span>}
                <ChevronDown className="size-4 shrink-0 text-[var(--ds-text-muted)]" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" side={side} className="w-72">
                {claude.map((m) => <ModelItem key={m.key} model={m} current={current.key} onSelect={() => pick(m)} />)}
                {others.length > 0 && (
                    <DropdownMenuSub>
                        <DropdownMenuSubTrigger hint={!claudeModes()[current.key] ? current.name : null}>{__('More models')}</DropdownMenuSubTrigger>
                        <DropdownMenuSubContent className="max-h-80 w-72 overflow-y-auto">
                            {others.map((m) => <ModelItem key={m.key} model={m} current={current.key} onSelect={() => pick(m)} />)}
                        </DropdownMenuSubContent>
                    </DropdownMenuSub>
                )}
                {current.efforts.length > 1 && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuSub>
                            <DropdownMenuSubTrigger hint={effortLabels()[chosenEffort] || chosenEffort}>{__('Thinking effort')}</DropdownMenuSubTrigger>
                            <DropdownMenuSubContent>
                                {current.efforts.map((e) => (
                                    <DropdownMenuItem key={e} onSelect={() => onChange(current.key, e)}>
                                        <span className="flex-1">{effortLabels()[e] || e}</span>
                                        {e === chosenEffort && <Check className="text-[var(--ds-brand)]" />}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuSubContent>
                        </DropdownMenuSub>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Under the composer, in its tray: the folder the thread is sorted in. */
function FolderPicker({ workspace, thread }) {
    const { folders, reload } = useConversations();
    const current = folders.find((f) => f.id === thread?.folder_id);
    const move = async (folderId) => {
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/conversations/${thread.id}`, { folder_id: folderId });
            await reload();
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    return (
        <DropdownMenu>
            <Tooltip label={current ? current.name : __('Folder')} side="top">
                <DropdownMenuTrigger
                    className="flex h-8 min-w-0 max-w-32 shrink-0 items-center gap-1.5 rounded-lg px-1.5 text-xs text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-4 [&_svg]:shrink-0 @[520px]:h-9 @[520px]:px-2 @[520px]:text-sm @[560px]:max-w-44"
                    aria-label={__('Choose a folder')}
                >
                    <Folder /><span className="hidden truncate @[560px]:inline">{current ? current.name : __('Folder')}</span>
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" className="w-60">
                {folders.map((f) => (
                    <DropdownMenuItem key={f.id} onSelect={() => move(f.id)}>
                        <Folder />
                        <span className="flex-1 truncate">{f.name}</span>
                        {f.id === current?.id && <Check className="text-[var(--ds-brand)]" />}
                    </DropdownMenuItem>
                ))}
                {folders.length === 0 && <p className="px-2 py-2 text-sm text-[var(--ds-text-muted)]">{__('Create a folder in the sidebar.')}</p>}
                <DropdownMenuItem onSelect={() => move(null)}>
                    <X />
                    <span className="flex-1">{__('No folder')}</span>
                    {!current && <Check className="text-[var(--ds-brand)]" />}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The composer with its tray below, slightly narrower, as in the reference design. */

const fileIcons = { image: FileImage, pdf: FileText, text: FileText, office: FileText, audio: FileAudio, video: FileVideo, video_link: Link2, other: File };

const TEXT_PREVIEW_EXTS = new Set(['md', 'markdown', 'txt', 'csv', 'tsv', 'json', 'yml', 'yaml', 'xml', 'html', 'htm', 'css', 'js', 'jsx', 'ts', 'tsx', 'py', 'php', 'sql', 'log', 'ini', 'env']);

export function inferFileKind(file) {
    const type = (file?.type || '').toLowerCase();
    const ext = fileExtensionRaw(file?.name);
    if (type.startsWith('image/') || ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'bmp', 'avif'].includes(ext)) return 'image';
    if (type === 'application/pdf' || ext === 'pdf') return 'pdf';
    if (type.startsWith('audio/') || ['mp3', 'wav', 'm4a', 'ogg', 'flac', 'aac'].includes(ext)) return 'audio';
    if (type.startsWith('video/') || ['mp4', 'mov', 'webm', 'mkv', 'avi'].includes(ext)) return 'video';
    if (['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf'].includes(ext)) return 'office';
    if (type.startsWith('text/') || TEXT_PREVIEW_EXTS.has(ext)) return 'text';
    return 'other';
}

export async function readFilePreviewLines(rawFile) {
    if (!rawFile || typeof rawFile.slice !== 'function') return [];
    const ext = fileExtensionRaw(rawFile.name);
    const type = (rawFile.type || '').toLowerCase();
    if (!type.startsWith('text/') && !TEXT_PREVIEW_EXTS.has(ext)) return [];
    try {
        const chunk = await rawFile.slice(0, 1200).text();
        return chunk
            .replace(/\r\n?/g, '\n')
            .split('\n')
            .map((line) => line.replace(/^[#>*\-\s]+/, '').trim())
            .filter((line) => line.length > 0)
            .slice(0, 4)
            .map((line) => (line.length > 64 ? `${line.slice(0, 64)}…` : line));
    } catch {
        return [];
    }
}

function fileExtensionRaw(name) {
    if (!name || typeof name !== 'string') return '';
    const dot = name.lastIndexOf('.');
    if (dot <= 0 || dot === name.length - 1) return '';
    return name.slice(dot + 1).toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 6);
}

function fileExtensionLabel(file) {
    if (file?.kind === 'video_link') {
        const src = (file?.source || '').toUpperCase();
        return src || 'LIEN VIDÉO';
    }
    const ext = fileExtensionRaw(file?.name);
    if (ext) return ext.toUpperCase();
    return { image: 'IMG', pdf: 'PDF', office: 'DOC', text: 'TXT', audio: 'AUDIO', video: 'VIDÉO', video_link: 'LIEN VIDÉO', other: 'FICHIER' }[file?.kind] || 'FICHIER';
}

function fileDisplayStem(name) {
    if (!name || typeof name !== 'string') return 'Document';
    const dot = name.lastIndexOf('.');
    if (dot <= 0 || dot === name.length - 1) return name;
    return name.slice(0, dot);
}

function fileStageTone(kind) {
    switch (kind) {
        case 'pdf':
            return { stage: 'bg-[var(--ds-tint-orange-tile)]', badge: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' };
        case 'office':
            return { stage: 'bg-[var(--ds-tint-blue-tile)]', badge: 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]' };
        case 'audio':
            return { stage: 'bg-[var(--ds-tint-violet-tile)]', badge: 'bg-[var(--ds-tint-violet-bg)] text-[var(--ds-tint-violet-fg)]' };
        case 'video':
            return { stage: 'bg-[var(--ds-tint-aqua-tile)]', badge: 'bg-[var(--ds-tint-aqua-bg)] text-[var(--ds-tint-aqua-fg)]' };
        case 'video_link':
            return { stage: 'bg-[var(--ds-tint-orange-tile)]', badge: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' };
        case 'text':
            return { stage: 'bg-[var(--ds-surface-0)]', badge: 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)]' };
        default:
            return { stage: 'bg-[var(--ds-surface-0)]', badge: 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)]' };
    }
}

function formatBytes(bytes) {
    if (!bytes) return '';
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`;
    if (bytes >= 1024) return `${Math.round(bytes / 1024)} ko`;
    return `${bytes} o`;
}

/** Artifact-like file card shown in a message or waiting in the composer (uniform height for images & documents). */
function FileChip({ file, onRemove, onZoom }) {
    const kind = file.kind && file.kind !== 'other' ? file.kind : inferFileKind({ name: file.name, type: file.mime_type || file.type });
    const Icon = fileIcons[kind] || File;
    const thumb = kind === 'image' ? (file.preview || file.url) : (kind === 'video_link' ? file.thumbnail_url || null : null);
    const ext = fileExtensionLabel({ ...file, kind });
    const stem = kind === 'video_link' ? (file.name || 'Vidéo') : fileDisplayStem(file.name);
    const meta = kind === 'video_link'
        ? [ext, file.chapters_count > 0 ? `${file.chapters_count} chap.` : 'Chapitré'].filter(Boolean).join(' · ')
        : [ext, file.size > 0 ? formatBytes(file.size) : null].filter(Boolean).join(' · ');
    const tone = fileStageTone(kind);
    const lines = Array.isArray(file.previewLines) ? file.previewLines : [];

    return (
        <div
            className="group/file relative flex w-[138px] shrink-0 flex-col overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)]"
            data-testid={thumb ? 'file-thumb' : 'file-artifact-card'}
        >
            {/* Top visual stage: identical height (66px) for images and paper-miniature documents */}
            {thumb ? (
                <button
                    type="button"
                    onClick={() => onZoom?.({ url: thumb, name: file.name })}
                    className="relative block h-[66px] w-full overflow-hidden bg-[var(--ds-surface-0)] focus:outline-none"
                    aria-label={file.name}
                >
                    <img
                        src={thumb}
                        alt={file.name}
                        className={cn('size-full object-cover', file.uploading && 'opacity-60')}
                    />
                    <span className="pointer-events-none absolute bottom-1.5 left-1.5 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-glass)] px-1.5 py-[1px] text-[12px] font-semibold tracking-wide text-[var(--ds-text-primary)] uppercase shadow-[var(--ds-shadow-card-flat)] backdrop-blur-xs">
                        {ext}
                    </span>
                </button>
            ) : (
                <div className={cn('relative h-[66px] w-full overflow-hidden', tone.stage)}>
                    {/* Back tilted ghost sheet for stacked-artifact depth */}
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-x-3.5 top-2.5 bottom-[-10px] origin-bottom-left rotate-[-2.5deg] rounded-t-md border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] opacity-65"
                    />
                    {/* Front miniature paper sheet */}
                    <div
                        className="relative mx-2.5 mt-2 flex h-[calc(100%-6px)] flex-col overflow-hidden rounded-t-md border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-2 pt-1.5"
                        style={{ boxShadow: 'var(--ds-shadow-tile)' }}
                    >
                        <p
                            style={{ fontFamily: 'var(--font-editorial)' }}
                            className="mb-1 truncate [font-size:9.5px] font-semibold leading-tight text-[var(--ds-text-primary)]"
                        >
                            {stem}
                        </p>
                        {lines.length > 0 ? (
                            <div className="grid gap-[2px] overflow-hidden">
                                {lines.slice(0, 3).map((ln, idx) => (
                                    <p key={idx} className="truncate [font-size:7.5px] leading-[1.35] text-[var(--ds-text-secondary)]/90">
                                        {ln}
                                    </p>
                                ))}
                            </div>
                        ) : (
                            <div className="mt-0.5 grid gap-1">
                                <span className="flex items-center gap-1 [font-size:8px] text-[var(--ds-text-muted)]">
                                    <Icon className="size-2.5 shrink-0" aria-hidden />
                                    <span className="h-[3px] w-3/4 rounded-full bg-[var(--ds-fill-nav-active)]" />
                                </span>
                                <span className="h-[3px] w-4/5 rounded-full bg-[var(--ds-fill-nav-active)]/85" />
                                <span className="h-[3px] w-3/5 rounded-full bg-[var(--ds-fill-nav-active)]/65" />
                            </div>
                        )}
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 bottom-0 h-4 bg-gradient-to-t from-[var(--ds-surface-2)] via-[var(--ds-surface-2)]/85 to-transparent"
                        />
                    </div>
                    <span className={cn('pointer-events-none absolute bottom-1.5 left-1.5 rounded-[var(--ds-radius-xs)] px-1.5 py-[1px] text-[12px] font-semibold tracking-wide uppercase backdrop-blur-xs', tone.badge)}>
                        {ext}
                    </span>
                </div>
            )}

            {/* Uploading overlay */}
            {file.uploading && (
                <span className="pointer-events-none absolute inset-x-0 top-0 flex h-[66px] flex-col items-center justify-center gap-0.5 bg-[var(--ds-surface-1)]/75 backdrop-blur-[1px]">
                    <BoxLoader className="size-4" />
                    {typeof file.progress === 'number' && (
                        <span className="text-[12px] font-medium tabular-nums text-[var(--ds-text-primary)]">{file.progress} %</span>
                    )}
                </span>
            )}

            {/* Top-right remove or download action */}
            {onRemove && (
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={__('Remove the file')}
                    className="absolute top-1.5 right-1.5 grid hit size-5 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-tile-more)] transition-colors hover:bg-[var(--ds-fill-primary)] hover:text-[var(--ds-text-on-primary)]"
                >
                    <X className="size-3" />
                </button>
            )}
            {!onRemove && file.url && (
                <a
                    href={`${file.url}?download=1`}
                    download={file.name}
                    aria-label={`Télécharger ${file.name}`}
                    className="absolute top-1.5 right-1.5 grid hit size-5 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-secondary)] opacity-0 shadow-[var(--ds-shadow-tile-more)] transition-all group-hover/file:opacity-100 focus-visible:opacity-100 hover:bg-[var(--ds-fill-primary)] hover:text-[var(--ds-text-on-primary)] [@media(hover:none)]:opacity-100"
                >
                    <Download className="size-3" />
                </a>
            )}

            {/* Crisp bottom metadata footer */}
            <Tooltip label={file.name} side="top">
                <div className="flex flex-col justify-center gap-0.5 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2.5 py-2">
                    <span className="block truncate text-[12px] font-medium leading-tight text-[var(--ds-text-primary)]">
                        {stem}
                    </span>
                    <span className="block truncate text-[12px] leading-tight text-[var(--ds-text-muted)]">
                        {meta}
                    </span>
                </div>
            </Tooltip>
        </div>
    );
}

/** Shared width alias from ui/chat-primitives. */
const COLUMN = CHAT_COLUMN;
const PLANS = '/app/billing/plans';

/**
 * What a card about a course will do, read from the platform, not from what
 * Claude wrote: the titles of the tutorials, the course as it is now.
 */
/** The application did not answer: the card says what it can, and nothing is said to be missing. */
const UNREAD = { title: 'Contenu choisi par l’agent' };
/** Absent from a list that was read; a list that could not be read (null) proves nothing. */
const gone = (list, id) => Boolean(list) && !list[id];

/** The path build_path makes: its title, its courses by their names, in their order, and whether it is imposed. */
function PathOfCard({ input, workspace, onBlocked }) {
    const [names, setNames] = useState(null);
    useEffect(() => {
        api('GET', `/api/workspaces/${workspace.id}/courses`)
            .then((r) => setNames(Object.fromEntries(r.data.map((c) => [c.id, c.title]))))
            .catch(() => setNames({ failed: true }));
    }, [workspace.id]);
    const lost = names !== null && !names.failed && (input?.courses || []).some((id) => !names[id]);
    useEffect(() => onBlocked(lost ? 'Une formation de ce parcours est introuvable.' : null), [lost, onBlocked]);
    return (
        <div className="grid gap-2 text-sm" data-testid="path-plan">
            <p className="font-medium text-[var(--ds-text-primary)]">{input?.title}</p>
            <p className="text-[var(--ds-text-secondary)]">{input?.ordered ? __('In order: a course opens once the one before is finished.') : __('The order is a suggestion.')}</p>
            {input?.publish && <p className="text-[var(--ds-text-secondary)]">{__('Published once you confirm: every member sees it in the catalogue.')}</p>}
            <ol className="ml-5 list-decimal text-[var(--ds-text-muted)]">
                {(input?.courses || []).map((id, i) => (
                    <li key={i} className={cn(names && !names[id] && !names.failed && 'text-[var(--ds-danger)]')}>{names ? names[id] || (names.failed ? 'Formation' : __('This course does not exist.')) : '…'}</li>
                ))}
            </ol>
        </div>
    );
}

/** The plan of a big work, before it starts: what will be done, in order, and what the agent takes for granted. */
function PlanOfCard({ input }) {
    const steps = Array.isArray(input?.steps) ? input.steps : [];
    const assumptions = Array.isArray(input?.assumptions) ? input.assumptions : [];
    return (
        <div className="grid gap-3 text-sm" data-testid="work-plan">
            <ol className="ml-5 grid list-decimal gap-1.5 marker:text-[var(--ds-text-muted)]">
                {steps.map((step, i) => (
                    <li key={i} className="pl-1">
                        <span className="text-[var(--ds-text-primary)]">{step.title}</span>
                        {step.detail && <span className="block text-[13.5px] text-[var(--ds-text-secondary)]">{step.detail}</span>}
                    </li>
                ))}
            </ol>
            {assumptions.length > 0 && (
                <div className="grid gap-1 border-t border-[var(--ds-border-tile)] pt-2.5">
                    <p className="text-xs font-medium text-[var(--ds-text-secondary)]">Ce que je suppose</p>
                    <ul className="ml-5 list-disc text-[13.5px] text-[var(--ds-text-secondary)]">
                        {assumptions.map((line, i) => <li key={i}>{line}</li>)}
                    </ul>
                </div>
            )}
        </div>
    );
}

/** The announcement to publish: the course read from the server, the text as everyone enrolled will read it. */
function AnnouncementOfCard({ input, workspace, onBlocked }) {
    const [course, setCourse] = useState(null);
    useEffect(() => {
        api('GET', `/api/workspaces/${workspace.id}/courses/${input?.course}`).then((r) => setCourse(r.data)).catch((e) => setCourse(e.status === 404 ? false : UNREAD));
    }, [workspace.id, input?.course]);
    useEffect(() => onBlocked(course === false ? 'La formation de cette annonce est introuvable.' : null), [course, onBlocked]);
    return (
        <div className="grid gap-2 text-sm" data-testid="announcement-plan">
            {course === null
                ? <Loader2 className="size-4 animate-spin text-[var(--ds-text-muted)]" aria-label={__('Loading')} />
                : course
                    ? <p className="text-[var(--ds-text-secondary)]">{__('In « :course », to everyone enrolled, by the bell and by e-mail.', { course: course.title })}</p>
                    : <p className="text-[var(--ds-danger)]">{__('This course does not exist.')}</p>}
            <div className="grid gap-1 rounded-lg border border-[var(--ds-border)] p-3">
                <p className="font-medium text-[var(--ds-text-primary)]">{input?.title}</p>
                <div
                    className="prose-thread min-w-0 break-words text-[var(--ds-text-secondary)]"
                    // The Markdown is sanitised by markdownToHtml, as everywhere in the thread.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(input?.body ?? '', false, '', { localImages: true }) }}
                />
            </div>
        </div>
    );
}

/** What assign_course gives, to whom, and by when: read from the server, never from what Claude says of it. */
function AssignOfCard({ input, workspace, onBlocked }) {
    const [item, setItem] = useState(null);
    const base = `/api/workspaces/${workspace.id}`;
    useEffect(() => {
        const read = input?.course ? api('GET', `${base}/courses/${input.course}`) : api('GET', `${base}/paths/${input?.path}`);
        read.then((r) => setItem(r.data)).catch((e) => setItem(e.status === 404 ? false : UNREAD));
    }, [base, input?.course, input?.path]);
    const past = Boolean(input?.due_on) && input.due_on < new Date().toLocaleDateString('sv-SE');
    useEffect(() => onBlocked(item === false ? 'La formation ou le parcours à attribuer est introuvable.' : past ? 'La date limite est déjà passée.' : null), [item, past, onBlocked]);
    const to = input?.target === 'company'
        ? __('The whole company')
        : input?.target === 'team' ? __('Team :name', { name: input?.team ?? '' }) : input?.user;
    return (
        <div className="grid gap-1 text-sm" data-testid="assign-plan">
            {item === null
                ? <Loader2 className="size-4 animate-spin text-[var(--ds-text-muted)]" aria-label={__('Loading')} />
                : item
                    ? <p><span className="font-medium text-[var(--ds-text-primary)]">{item.title}</span> <span className="text-[var(--ds-text-muted)]">· {input?.path ? __('Path') : __('Course')}</span></p>
                    : <p className="text-[var(--ds-danger)]">{__('This course or path does not exist.')}</p>}
            <p className="text-[var(--ds-text-secondary)]">{__('To: :who', { who: to })}</p>
            <p className="text-[var(--ds-text-secondary)]">
                {input?.mandatory
                    ? __('Mandatory, to finish by :date', { date: input?.due_on ? new Date(`${input.due_on}T12:00:00`).toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' }) : '—' })
                    : __('Advised')}
            </p>
            {past && (
                <p className="text-[var(--ds-danger)]">{__('This due date is already past: the click will be refused. Ask for another one.')}</p>
            )}
        </div>
    );
}

function CourseOfCard({ call, workspace, onBlocked }) {
    const [known, setKnown] = useState(null);
    const base = `/api/workspaces/${workspace.id}`;
    const built = call.name === 'build_course';
    useEffect(() => {
        const read = built
            ? Promise.all([
                api('GET', `${base}/library`).catch(() => null),
                api('GET', `${base}/webinars`).catch(() => null),
            ]).then(([lib, wbs]) => ({
                tutorials: lib && Object.fromEntries((lib.data || []).map((t) => [t.request_id, t.title])),
                webinars: wbs && Object.fromEntries((wbs.data || []).map((w) => [w.id, w.title])),
            }))
            : api('GET', `${base}/courses/${call.input?.course}`).then((r) => r.data);
        read.then(setKnown).catch((e) => setKnown(e.status === 404 ? false : UNREAD));
    }, [base, built, call.input?.course]);
    const lessonLost = (l) => (l.type === 'tutorial' && gone(known?.tutorials, l.request_id)) || (l.type === 'webinar' && gone(known?.webinars, l.webinar_id));
    const lost = known === null ? 0 : (call.input?.sections || []).reduce((n, section) => n + (Array.isArray(section.lessons)
        ? section.lessons.filter(lessonLost).length
        : (section.tutorials || []).filter((id) => gone(known?.tutorials, id)).length), 0);
    const problem = known === null ? null : !built ? (known ? null : 'Cette formation est introuvable.') : lost > 0 ? (lost > 1 ? `${lost} leçons sont introuvables dans la bibliothèque.` : 'Une leçon est introuvable dans la bibliothèque.') : null;
    useEffect(() => onBlocked(problem), [problem, onBlocked]);

    if (known === null) {
        return <Loader2 className="size-4 animate-spin text-[var(--ds-text-muted)]" aria-label={__('Loading')} />;
    }
    if (!built) {
        return known
            ? <p className="text-sm"><span className="font-medium text-[var(--ds-text-primary)]">{known.title}</span> {known.lessons_count !== undefined && <span className="text-[var(--ds-text-muted)]">· {__(':n lessons', { n: known.lessons_count })}</span>}</p>
            : <p className="text-sm text-[var(--ds-danger)]">{__('This course does not exist.')}</p>;
    }
    const tutorialsMap = known?.tutorials || {};
    const webinarsMap = known?.webinars || {};
    const lessonBadge = { planned: __('À produire'), text: __('Texte'), quiz: __('Quiz'), link: __('Lien'), tutorial: __('Vidéo'), simulation: __('Simulation'), roleplay: __('Mise en situation orale'), webinar: __('Live agent') };
    return (
        <div className="grid gap-2 text-sm" data-testid="course-plan">
            <p className="font-medium text-[var(--ds-text-primary)]">{call.input?.title}</p>
            {(call.input?.sections || []).map((section, i) => (
                <div key={i}>
                    <p className="text-[var(--ds-text-secondary)]">{section.title}</p>
                    <ol className="ml-5 list-decimal text-[var(--ds-text-muted)]">
                        {Array.isArray(section.lessons)
                            ? section.lessons.map((l, j) => {
                                const missing = lessonLost(l);
                                const label = l.title || (
                                    l.type === 'tutorial'
                                        ? (tutorialsMap[l.request_id] || (missing ? __('Tutorial not found in the library') : __('Tutorial')))
                                        : l.type === 'webinar'
                                            ? (webinarsMap[l.webinar_id] || (missing ? __('Live agent not found') : __('Live agent')))
                                            : l.type
                                );
                                return (
                                    <li key={j} className={cn(missing && 'text-[var(--ds-danger)]')}>
                                        <span>{label}</span>
                                        {lessonBadge[l.type] && (
                                            <span className={cn('ml-1.5 text-[12px]', l.type === 'planned' ? 'font-medium text-[var(--ds-yellow)]' : 'text-[var(--ds-text-muted)]')}>
                                                · {lessonBadge[l.type]}
                                            </span>
                                        )}
                                    </li>
                                );
                            })
                            : (section.tutorials || []).map((id, j) => (
                                <li key={j} className={cn(gone(known.tutorials, id) && 'text-[var(--ds-danger)]')}>
                                    {tutorialsMap[id] || (gone(known.tutorials, id) ? __('Tutorial not found in the library') : __('Tutorial'))}
                                </li>
                            ))}
                    </ol>
                </div>
            ))}
        </div>
    );
}

/** What a quiz written in the thread will hold: its questions, or the AI that writes them. */
function QuizOfCard({ input }) {
    const questions = Array.isArray(input?.questions) ? input.questions : null;
    return (
        <div className="grid gap-1 text-sm" data-testid="quiz-plan">
            {questions
                ? (
                    <ol className="ml-5 list-decimal text-[var(--ds-text-secondary)]">
                        {questions.slice(0, 10).map((q, i) => <li key={i} className="truncate">{q.prompt}</li>)}
                        {questions.length > 10 && <li className="list-none text-[var(--ds-text-muted)]">{__('and :n more', { n: questions.length - 10 })}</li>}
                    </ol>
                )
                : input?.generate && <p className="text-[var(--ds-text-secondary)]">{__('The AI writes the questions from the lessons before the quiz.')}</p>}
            <p className="text-xs text-[var(--ds-text-muted)]">{__('The course is published: its learners see the change at once.')}</p>
        </div>
    );
}

/**
 * What the montage will look like (23/11): the preview the worker makes in a few seconds, read again until it is
 * there, and what changes.
 */
/** A text to read before saying yes: its start, and the whole of it in one click. */
function LongText({ text, open = 'Lire tout', close = 'Réduire', testId = 'long-text' }) {
    const [whole, setWhole] = useState(false);
    const long = text.length > 420 || text.split('\n').length > 6;
    return (
        <div className="grid gap-1.5">
            <p className={cn('whitespace-pre-line text-[var(--ds-text-secondary)] [overflow-wrap:anywhere]', long && !whole && 'line-clamp-6')} data-testid={testId}>{text}</p>
            {long && (
                <button type="button" onClick={() => setWhole((now) => !now)} aria-expanded={whole} data-testid={`${testId}-toggle`} className={cn(badgeLink, 'w-fit')}>
                    {whole ? close : open}
                </button>
            )}
        </div>
    );
}

/** What the click on « Confirmer » orders from the film studio: the whole brief can be read before, never cut for good. */
function FilmOrderOfCard({ input }) {
    return (
        <div className="grid gap-1.5 text-sm" data-testid="film-order">
            <p className="font-medium text-[var(--ds-text-primary)]">{input?.title}</p>
            <LongText text={String(input?.brief || '')} open="Lire tout le brief" close="Réduire le brief" testId="film-order-brief" />
            <p className="text-[var(--ds-text-secondary)]">
                {input?.retouch ? 'Retouche du dernier film de ce fil.' : input?.style ? `Style : ${input.style}.` : "Style choisi par l'atelier."}
                {' '}Format : {input?.aspect_ratio || '16:9'}.
            </p>
            <p className="rounded-lg bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-[var(--ds-text-primary)]" data-testid="film-order-warning">
                En confirmant, vous lancez la retouche : l&apos;atelier refait le film avec ce changement, ce qui dure de quelques minutes
                à plusieurs heures. Vous pourrez l&apos;annuler depuis le canevas. Un message dira ici quand le film sera prêt.
            </p>
        </div>
    );
}

function MountOfCard({ call, video, workspace, onOpen }) {
    const [media, setMedia] = useState(null);
    useEffect(() => {
        if (!video?.id) {
            return undefined;
        }
        let alive = true;
        let timer;
        const read = async () => {
            try {
                const { data } = await api('GET', `/api/workspaces/${workspace.id}/media/${video.id}`);
                if (!alive) {
                    return;
                }
                setMedia(data);
                if (data.retouch?.status === 'pending') {
                    timer = setTimeout(read, 2000);
                }
            } catch {
                alive && setMedia(false);
            }
        };
        read();
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [video?.id, workspace.id]);

    const retouch = media?.retouch;
    const frames = Array.isArray(retouch?.frames) ? retouch.frames : [];
    const images = [
        ...frames.map((url, i) => [url, __('Frame :n', { n: i + 1 })]),
        retouch?.title_url && [retouch.title_url, __('Title screen')],
        retouch?.caption_url && [retouch.caption_url, __('Subtitles')],
    ].filter(Boolean);
    const note = call.input?.summary || call.input?.changes;
    const openCanvasAt = (frameIndex = 0) => onOpen?.({ kind: 'video', mediaId: video?.id, tab: 'frames', frameIndex });
    return (
        <div className="grid gap-2 text-sm" data-testid="mount-plan">
            {note && <p className="text-[var(--ds-text-primary)]">{note}</p>}
            {(media === null && video?.id) || retouch?.status === 'pending'
                ? <p className="flex items-center gap-2 text-[var(--ds-text-secondary)]"><Loader2 className="size-4 animate-spin" />{__('The preview is being made…')}</p>
                : images.length > 0 && retouch?.status === 'ready'
                    ? (
                        <div className="grid gap-2">
                            <div
                                className={cn(
                                    images.length <= 5
                                        ? cn(
                                            'grid gap-1.5',
                                            images.length === 5
                                                ? 'grid-cols-5'
                                                : images.length === 4
                                                    ? 'grid-cols-4'
                                                    : images.length === 3
                                                        ? 'grid-cols-3'
                                                        : 'grid-cols-2',
                                        )
                                        : 'chat-scroll flex gap-1.5 overflow-x-auto pb-1',
                                )}
                            >
                                {images.map(([url, label], idx) => (
                                    <Tooltip key={`${label}-${idx}`} label={`Ouvrir ${label} dans le canevas`} side="top">
                                        <button
                                            type="button"
                                            onClick={() => openCanvasAt(idx)}
                                            className={cn(
                                                'relative overflow-hidden rounded-[var(--ds-radius-base)] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] transition hover:border-[var(--ds-border-strong)]',
                                                images.length > 5 && 'w-24 shrink-0',
                                            )}
                                        >
                                            <img src={url} alt={label} className="h-20 w-full object-contain" />
                                            <span className="pointer-events-none absolute right-1 bottom-1 rounded bg-[var(--ds-scrim)] px-1 text-[12px] leading-4 font-medium text-white tabular-nums backdrop-blur-xs">
                                                {idx + 1}
                                            </span>
                                        </button>
                                    </Tooltip>
                                ))}
                            </div>
                            {onOpen && (
                                <DuetObjectLink
                                    kind="video"
                                    title={images.length > 1
                                        ? `Voir les ${images.length} aperçus clés dans le canevas`
                                        : 'Voir l’aperçu dans le canevas'}
                                    onClick={() => openCanvasAt(0)}
                                    className="w-fit text-xs font-medium"
                                />
                            )}
                        </div>
                    )
                    : retouch?.status === 'failed' && <p className="text-[var(--ds-text-secondary)]">{__('The preview could not be made: the montage can still be made.')}</p>}
            {media?.captions && (
                <p className="text-xs text-[var(--ds-text-muted)]">
                    {media.captions.burned ? __('Subtitles burned into the image.') : __('Subtitles drawn by the player.')}
                </p>
            )}
            <p className="text-xs text-[var(--ds-text-muted)]">{__('The montage replaces the video its learners see.')}</p>
        </div>
    );
}

/**
 * An action in the application: what it touches and all it carries, read from the call itself, and for a deletion what goes
 * with it. The sentence of the agent comes after, as its own.
 */
function AppApiOfCard({ call, known }) {
    const action = call.api_action || {};
    const removes = action.category === 'suppression';
    const rows = [
        !known?.title && known?.unnamed && ['Concerne', 'Un élément dont DemoBox n’a pas pu lire le nom'],
        known?.inside && ['Dans', known.inside],
        ...appFields(call, known?.names),
    ].filter(Boolean);
    return (
        <div className="grid gap-2 text-sm" data-testid="app-api-plan">
            <FieldRows rows={rows} />
            {removes && known?.lost?.length > 0 && (
                <div className="grid gap-1">
                    <p className="font-medium text-[var(--ds-text-primary)]">Ce qui sera perdu</p>
                    <ul className="ml-5 list-disc text-[var(--ds-text-secondary)]" data-testid="deletion-lost">
                        {known.lost.map((line) => <li key={line}>{line}</li>)}
                    </ul>
                </div>
            )}
            {removes && <p className="text-[var(--ds-text-secondary)]">Cette action est définitive.</p>}
            {action.summary && <p className="text-xs text-[var(--ds-text-muted)] [overflow-wrap:anywhere]" data-testid="app-api-said">L’agent l’explique ainsi : « {action.summary} »</p>}
            <TechnicalDetails parts={[['Appel', [action.method, action.path].filter(Boolean).join(' ')], ['Contenu', [action.query, call.input?.body].filter((part) => part && Object.keys(part).length > 0).map((part) => JSON.stringify(part, null, 2)).join('\n')]]} />
        </div>
    );
}

/** A note of the company the agent wants to erase: its text, read before it goes. */
function MemoryOfCard({ input }) {
    return (
        <div className="grid gap-2 text-sm" data-testid="memory-plan">
            <p className="font-medium text-[var(--ds-text-primary)]">Ce qui sera perdu</p>
            <LongText text={input?.lost || '(note vide)'} testId="memory-lost" />
            <p className="text-xs text-[var(--ds-text-muted)]">Cette mémoire sert à tous les créateurs de votre entreprise. Cette action est définitive.</p>
        </div>
    );
}

/** What leaves, name by name: the long texts whole on demand. */
function FieldRows({ rows }) {
    return rows.length > 0 && (
        <dl className="grid grid-cols-[minmax(0,auto)_minmax(0,1fr)] gap-x-3 gap-y-1.5">
            {rows.map(([name, value], i) => (
                <div key={`${i}-${name}`} className="contents">
                    <dt className="max-w-40 text-[var(--ds-text-muted)] [overflow-wrap:anywhere]">{name}</dt>
                    <dd className="min-w-0 text-[var(--ds-text-primary)]">{value.length > 200 || value.includes('\n') ? <LongText text={value} /> : <span className="[overflow-wrap:anywhere]">{value}</span>}</dd>
                </div>
            ))}
        </dl>
    );
}

/** What the agent is about to do on a site, in its browser or in the Chrome of the creator. */
const WEB = ['cloud_browser', 'chrome_browser'];

function WebActOfCard({ call }) {
    const { parts, note } = webAct(call);
    return (
        <div className="grid gap-4 text-sm" data-testid="web-send">
            {parts.map((part) => (
                <div key={part.id} className="grid gap-2">
                    {part.about && <p className="text-[var(--ds-text-secondary)]">{part.about}</p>}
                    <FieldRows rows={part.rows} />
                    <TechnicalDetails label={part.added ? 'Ce que le site y joint' : 'Détails'} parts={[['Adresse', part.address], ['Champs cachés', part.added]]} />
                </div>
            ))}
            <p className="text-xs text-[var(--ds-text-muted)]">{note}</p>
        </div>
    );
}

/** A task the agent will do by itself, once or each time. */
function TaskOfCard({ input }) {
    return (
        <div className="grid gap-2 text-sm" data-testid="task-plan">
            <FieldRows rows={[['Demande', input?.text], [input?.repeats ? 'Première fois' : 'Quand', input?.next]].filter(([, value]) => value)} />
            <p className="text-xs text-[var(--ds-text-muted)]">
                {input?.repeats
                    ? 'L’agent la fera à chaque fois dans cette conversation, même en votre absence, et chaque passage consomme des crédits.'
                    : 'L’agent la fera une fois dans cette conversation, même en votre absence, et cela consomme des crédits.'}
                {' '}Vous pourrez la supprimer dans « En cours ».
            </p>
        </div>
    );
}

/** An action in an app of the company, waiting for the click (05/12): who receives it, what it says, the rest folded. */
function ConnectedToolOfCard({ call }) {
    const { app, label } = call.connected_action || {};
    const { rows, rest } = useMemo(() => connectedToolFields(call.input, app), [call.input, app]);
    return (
        <div className="grid gap-2 text-sm" data-testid="connected-tool-plan">
            <p className="text-[var(--ds-text-secondary)]">{[app, label].filter(Boolean).join(' · ')}</p>
            <FieldRows rows={rows} />
            <TechnicalDetails label={`Détails (${rest.length})`} parts={[['Autres réglages', rest.length > 0 ? formatStepPayload(Object.fromEntries(rest)) : null]]} />
            <p className="text-xs text-[var(--ds-text-muted)]">Compte dans votre forfait. L’action se fait avec le compte qui a branché l’application.</p>
        </div>
    );
}

function confirmationIcon(name) {
    if (['build_course', 'publish_course', 'write_quiz', 'set_course_rules', 'build_path', 'assign_course'].includes(name)) {
        return GraduationCap;
    }
    if (['mount_video', 'make_film'].includes(name)) {
        return Clapperboard;
    }
    if (['start_recording', 'validate_scenario'].includes(name)) {
        return Film;
    }
    if (name === 'post_announcement') {
        return MessageSquare;
    }
    if (name === 'propose_plan') {
        return ListOrdered;
    }
    if (WEB.includes(name)) {
        return Globe;
    }
    if (name === 'schedule') {
        return CalendarClock;
    }
    return Sparkles;
}

function confirmationScopeBadge(name) {
    if (['publish_course', 'post_announcement', 'assign_course', 'send_to_learners'].includes(name)) {
        return { label: 'Publication · Validation requise', tone: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' };
    }
    if (name === 'chrome_browser') {
        return { label: 'Dans votre Chrome · Validation requise', tone: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' };
    }
    if (['use_connected_tool', 'call_composio_tool', 'cloud_browser'].includes(name)) {
        return { label: 'Hors de DemoBox · Validation requise', tone: 'bg-[var(--ds-tint-orange-bg)] text-[var(--ds-tint-orange-fg)]' };
    }
    if (['mount_video', 'make_film'].includes(name)) {
        return { label: 'Rendu vidéo', tone: 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]' };
    }
    return { label: name === 'propose_plan' ? 'Plan de travail' : 'Validation requise', tone: 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-secondary)]' };
}

const DELETION_TONE = 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]';

/** The title and the button of a card: they say the act, with the words of the server where it has some. */
function cardWords(call, known) {
    const sentence = (call.input?.summary || '').trim().replace(/\.$/, '');
    if (call.name === 'call_app_api') {
        // Never the sentence of the agent: what an action does is read from the action.
        const removes = call.api_action?.category === 'suppression';
        return {
            title: known?.title || [call.api_action?.label || toolLabel(call.name), known?.target].filter(Boolean).join(' : '),
            verb: removes ? known?.verb || 'Supprimer' : call.api_action?.category === 'remboursement' ? 'Rembourser' : __('Confirm'),
            danger: removes,
        };
    }
    if (call.name === 'memory') {
        return { title: `Effacer « ${humanMemoryTitle(call.input?.path)} » de la mémoire de l’entreprise`, verb: 'Effacer', danger: true };
    }
    if (call.name === 'use_connected_tool') {
        const act = connectedToolVerb(call.input?.tool);
        return { title: sentence || call.connected_action?.label || toolLabel(call.name), verb: act?.label || __('Confirm'), danger: Boolean(act?.danger) };
    }
    if (call.name === 'propose_plan') {
        return { title: call.input?.title || toolLabel(call.name), verb: 'Lancer', danger: false };
    }
    if (WEB.includes(call.name)) {
        return webAct(call);
    }
    if (call.name === 'schedule') {
        // When, in the words of the server.
        return { title: `${call.input?.action === 'update' ? 'Changer' : 'Programmer'} une tâche ${call.input?.when || ''}`.trim(), verb: 'Programmer', danger: false };
    }
    return { title: toolLabel(call.name), verb: __('Confirm'), danger: false };
}

/** The click of the creator: Claude Duet Proposal Card when pending, quiet centered system log + inline object link when resolved. */
function ConfirmationCard({ call, onDecide, onAsk, onOpen, workspace, video }) {
    const navigate = useNavigate();
    const [busy, setBusy] = useState(null);
    // Why the click cannot work (something it needs is gone), and why the last one did not.
    const [blocked, setBlocked] = useState(null);
    const [problem, setProblem] = useState(null);
    // What an action of the application touches, by its name, and what a deletion takes away.
    const [known, setKnown] = useState(null);
    const path = call.name === 'call_app_api' ? (call.api_action?.path || '').replace('{workspace}', workspace.id) : null;
    const removes = call.api_action?.category === 'suppression';
    const waiting = call.status === 'pending';
    // No yes before what the action touches has been read (or could not be).
    const [reading, setReading] = useState(Boolean(path && waiting));
    useEffect(() => {
        if (!path || !waiting) {
            return undefined;
        }
        let alive = true;
        const asked = {};
        const read = (at) => (asked[at] ??= api('GET', at));
        Promise.all([
            namesIn(call, `/api/workspaces/${workspace.id}`, read).catch(() => null),
            removes ? describeDeletion(path, read).catch(() => null) : null,
        ]).then(([named, deletion]) => {
            if (!alive) {
                return;
            }
            setKnown({ ...named, ...deletion });
            setBlocked(deletion?.missing ? 'Cet élément n’existe plus : il n’y a rien à supprimer.' : null);
            setReading(false);
        });
        return () => { alive = false; };
    }, [path, waiting, removes]);
    const { title, verb, danger } = cardWords(call, known);
    const act = async (kind, action) => {
        setBusy(kind);
        setProblem(null);
        try {
            setProblem(await action() || null);
        } finally {
            setBusy(null);
        }
    };
    const decide = (decision, extra) => act(decision, () => onDecide(call, decision, extra));
    const askAgain = (reason) => act('ask', () => onAsk(`L’action « ${title} » ne peut pas aboutir. ${reason} Corrige-la et propose-la de nouveau.`));
    // What should change, said on the card: the agent reads it with the refusal.
    const [change, setChange] = useState(null);

    if (call.status === 'running') {
        return (
            <DuetSystemNotice testId="confirmation">
                <Loader2 stroke={1.5} className="size-3.5 animate-spin motion-reduce:animate-none" aria-hidden="true" />
                <span role="status">{title} · en cours…</span>
            </DuetSystemNotice>
        );
    }
    if (!waiting) {
        const done = call.status === 'done';
        const opened = done && String(call.result?.url || '').startsWith('/'); // A screen of the application, not a site.
        const summary = call.result?.course?.title || call.result?.path?.title || call.result?.assignment?.item?.title || call.result?.announcement?.title || (!done && call.name !== 'propose_plan' && call.input?.title);
        const linkTitle = summary || ({ build_path: __('Open the path'), assign_course: __('See the assignments') }[call.name] ?? __('Open the course'));
        if (call.status === 'failed') {
            const reason = failureReason(call.result);
            return (
                <ChatNoteCard tone="error" testId="confirmation" className="mt-3 max-w-[576px] first:mt-0">
                    <span className="block font-medium">{title} : l’action n’a pas été faite</span>
                    <span className="block text-[var(--ds-text-secondary)]" data-testid="confirmation-reason">{reason}</span>
                    {/* Once the agent has answered, its message is what comes next. */}
                    {onAsk && (/pas branchée|intégrations/i.test(reason)
                        ? <Button asChild variant="secondary" size="sm" className="mt-2"><Link to="/app/integrations">Ouvrir les intégrations</Link></Button>
                        : /forfait/i.test(reason)
                            ? <Button asChild variant="secondary" size="sm" className="mt-2"><Link to="/app/billing">Voir mon abonnement</Link></Button>
                            : <Button variant="secondary" size="sm" className="mt-2" busy={busy === 'ask'} disabled={busy !== null} onClick={() => askAgain(reason)}>Demander une correction</Button>)}
                </ChatNoteCard>
            );
        }
        const plan = call.name === 'propose_plan';
        const actionVerb = done
            ? `${plan ? 'Vous avez lancé le plan' : 'Vous avez confirmé'} · ${title}`
            : `${title} · ${call.result?.withdrawn ? 'Retirée par l’agent' : plan ? 'Plan non lancé' : __('Cancelled')}`;
        return (
            <DuetSystemNotice testId="confirmation">
                <span>
                    {actionVerb}
                    {call.input?.version ? ` (${__('Version :n', { n: call.input.version })})` : ''}
                </span>
                {opened ? (
                    <>
                        <span aria-hidden="true">·</span>
                        <DuetObjectLink
                            kind={call.name === 'build_path' ? 'path' : 'course'}
                            title={linkTitle}
                            href={call.result.url}
                            onClick={(e) => {
                                e.preventDefault();
                                navigate(call.result.url);
                            }}
                            className="text-xs font-medium"
                        />
                    </>
                ) : summary ? (
                    <span className="max-w-[300px] truncate">· {summary}</span>
                ) : null}
            </DuetSystemNotice>
        );
    }

    const hasSpecBody = COURSE_CARDS.includes(call.name)
        || ['propose_plan', 'write_quiz', 'set_course_rules', 'build_path', 'assign_course', 'post_announcement', 'mount_video', 'make_film', 'call_app_api', 'use_connected_tool', ...WEB, 'schedule', 'memory'].includes(call.name);
    const hasCreditEstimate = Boolean(call.credit_estimate && call.credit_estimate.estimated_credits > 0);
    const short = hasCreditEstimate && !call.credit_estimate.sufficient;
    const scopePill = removes || call.name === 'memory' ? { label: 'Suppression définitive', tone: DELETION_TONE } : confirmationScopeBadge(call.name);
    const headerRight = (
        <div className="flex flex-wrap items-center justify-end gap-1.5">
            <span className={cn('inline-flex items-center rounded-full px-2.5 py-0.5 text-[12px] font-medium', scopePill.tone)}>
                {scopePill.label}
            </span>
            {call.input?.version && <Badge variant="outline">{__('Version :n', { n: call.input.version })}</Badge>}
            {call.name === 'start_recording' && call.input?.execution_target === 'cloud' && (
                <Badge variant="outline" data-testid="confirmation-cloud-target">
                    <Cloud stroke={1.5} className="mr-1 size-3" aria-hidden />
                    {__('Cloud browser')}
                </Badge>
            )}
        </div>
    );

    return (
        <DuetProposalCard
            icon={danger ? Trash2 : confirmationIcon(call.name)}
            title={title}
            headerRight={headerRight}
            testId="confirmation"
            footerLeft={change !== null ? (
                <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => setChange(null)}>Retour</Button>
            ) : (
                <>
                    <Button variant="secondary" size="sm" busy={busy === 'cancel'} disabled={busy !== null} onClick={() => decide('cancel')} data-testid="confirmation-cancel">
                        {danger ? 'Annuler' : 'Pas maintenant'}
                    </Button>
                    <Button variant="ghost" size="sm" disabled={busy !== null} onClick={() => setChange('')} data-testid="confirmation-change">
                        Demander un changement
                    </Button>
                </>
            )}
            footerRight={change !== null ? (
                <Button variant="primary" size="sm" busy={busy === 'cancel'} disabled={busy !== null || !change.trim()} onClick={() => decide('cancel', { reason: change.trim() })} data-testid="confirmation-change-send">
                    Envoyer
                </Button>
            ) : blocked ? (
                <Button variant="primary" size="sm" busy={busy === 'ask'} disabled={busy !== null || !onAsk} onClick={() => askAgain(blocked)} data-testid="confirmation-ask">
                    Demander une correction
                </Button>
            ) : short ? (
                <Button variant="primary" size="sm" disabled={busy !== null} onClick={() => announceCreditsExhausted('credits_exhausted')} data-testid="confirmation-recharge">
                    {__('Recharge or request credits')}
                </Button>
            ) : (
                <Button variant={danger ? 'danger' : 'primary'} size="sm" busy={busy === 'confirm'} disabled={busy !== null || reading} onClick={() => decide('confirm')} data-testid="confirmation-confirm">
                    {verb}
                </Button>
            )}
        >
            {(hasSpecBody || hasCreditEstimate) && (
                <DuetSpecSheet>
                    {COURSE_CARDS.includes(call.name) && <CourseOfCard call={call} workspace={workspace} onBlocked={setBlocked} />}
                    {call.name === 'propose_plan' && <PlanOfCard input={call.input} />}
                    {call.name === 'write_quiz' && <QuizOfCard input={call.input} />}
                    {call.name === 'set_course_rules' && (
                        <p className="text-sm text-[var(--ds-text-secondary)]">
                            {call.input?.progressive ? __('Progressive unlocking on: a lesson opens once the one before is finished.') : __('Progressive unlocking off: every lesson is open.')}
                        </p>
                    )}
                    {call.name === 'build_path' && <PathOfCard input={call.input} workspace={workspace} onBlocked={setBlocked} />}
                    {call.name === 'assign_course' && <AssignOfCard input={call.input} workspace={workspace} onBlocked={setBlocked} />}
                    {call.name === 'post_announcement' && <AnnouncementOfCard input={call.input} workspace={workspace} onBlocked={setBlocked} />}
                    {call.name === 'mount_video' && <MountOfCard call={call} video={video} workspace={workspace} onOpen={onOpen} />}
                    {call.name === 'make_film' && <FilmOrderOfCard input={call.input} />}
                    {call.name === 'call_app_api' && <AppApiOfCard call={call} known={known} />}
                    {call.name === 'use_connected_tool' && <ConnectedToolOfCard call={call} />}
                    {WEB.includes(call.name) && <WebActOfCard call={call} />}
                    {call.name === 'schedule' && <TaskOfCard input={call.input} />}
                    {call.name === 'memory' && <MemoryOfCard input={call.input} />}
                    {hasCreditEstimate && (() => {
                        const locale = document.documentElement.lang;
                        const fmt = (n, digits = 2) => Number(n).toLocaleString(locale, { maximumFractionDigits: digits });
                        const est = call.credit_estimate.estimated_credits;
                        const avail = call.credit_estimate.available_credits;
                        const share = call.credit_estimate.share_pct;
                        return (
                            <div className="grid gap-2 border-t border-[var(--ds-border-tile)] pt-2.5" data-testid="credit-estimate">
                                <div className="flex flex-wrap items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                    <Badge variant={call.credit_estimate.sufficient ? 'outline' : 'warning'}>
                                        {est === 1
                                            ? __('~:n estimated credit', { n: fmt(est) })
                                            : __('~:n estimated credits', { n: fmt(est) })}
                                    </Badge>
                                    {share !== null && (
                                        <span className="tabular-nums text-[var(--ds-text-muted)]">
                                            {__(':pct% of available balance (:avail)', { pct: fmt(share, 1), avail: avail === 1 ? __(':n credit', { n: fmt(avail) }) : __(':n credits', { n: fmt(avail) }) })}
                                        </span>
                                    )}
                                </div>
                                {!call.credit_estimate.sufficient && (
                                    <Alert variant="warning">
                                        <CircleAlert stroke={1.5} className="size-4 shrink-0" />
                                        <span className="text-xs">{__('Not enough credits for this estimated action.')}</span>
                                    </Alert>
                                )}
                            </div>
                        );
                    })()}
                </DuetSpecSheet>
            )}
            {change !== null && (
                <Textarea
                    autoFocus
                    aria-label="Ce qui doit changer"
                    placeholder="Ce qui doit changer…"
                    maxLength={2000}
                    value={change}
                    onChange={(e) => setChange(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                            e.preventDefault();
                            if (change.trim() && busy === null) {
                                decide('cancel', { reason: change.trim() });
                            }
                        }
                    }}
                    className="min-h-20 py-2"
                    data-testid="confirmation-change-text"
                />
            )}
            {(blocked || problem) && (
                <p className="text-[13.5px] leading-relaxed text-[var(--ds-danger)]" role="alert" data-testid="confirmation-problem">{problem || `Impossible de confirmer. ${blocked}`}</p>
            )}
        </DuetProposalCard>
    );
}

function ToolChip({ call }) {
    return (
        <span className="mr-3 inline-flex h-6 items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
            {call.status === 'running'
                ? <Loader2 className="size-3.5 animate-spin" />
                : call.status === 'failed' ? <CircleAlert className="size-3.5 text-[var(--ds-danger)]" /> : <CircleCheck className="size-3.5 text-[var(--ds-green)]" />}
            {toolLabel(call.name)}
            {call.status === 'failed' && <span className="text-[var(--ds-danger)]">· {__('failed')}</span>}
            {PAGE_TOOLS[call.name] && call.status === 'done' && call.result?.url && (
                <Link to={call.result.url} className={cn(badgeLink, 'ml-1')}>{PAGE_TOOLS[call.name]()}<ArrowUpRight className="size-3" aria-hidden /></Link>
            )}
        </span>
    );
}

/** The read-only tools whose page opens from their line. */
const PAGE_TOOLS = { open_questions: () => __('See the questions'), who_is_late: () => __('See the tracking'), get_value_report: () => __('See Value & Audit'), list_learner_questions: () => __('Make them tutorials') };

/** The cards that show the course they make or publish. */
const COURSE_CARDS = ['build_course', 'publish_course', 'write_quiz', 'set_course_rules'];

/** The tools whose work opens in the canvas: a card in the thread, as « File created » in Avatawork. */
const DOCUMENT_TOOLS = ['write_document', 'edit_document', 'edit_presentation'];
const CANVAS_TOOLS = [...DOCUMENT_TOOLS, 'update_scenario'];

/** The tools that leave a course or a live agent behind them: its card opens it in the canvas. */
const OBJECT_TOOLS = { build_course: 'course', publish_course: 'course', manage_course_lessons: 'course', draft_webinar: 'webinar' };

/** A page of the application, or another thread, the agent leads to: a card opens it. */
const opensPage = (call) => ['navigate_app', 'open_conversation'].includes(call.name) && call.status === 'done' && call.result?.page !== 'chat';

const objectOf = (call) => (OBJECT_TOOLS[call.name] && call.status === 'done' ? call.result?.[OBJECT_TOOLS[call.name]] : null);
/** One card for each course or agent of the message, from the last tool that touched it. */
const objectsOf = (calls) => calls.filter((call, i) => objectOf(call)?.id && !calls.slice(i + 1).some((later) => objectOf(later)?.id === objectOf(call).id));

function ObjectCard({ call, sections = [], onOpen }) {
    const kind = OBJECT_TOOLS[call.name];
    const item = call.result?.[kind];
    if (!item?.id || !onOpen) {
        return null;
    }
    const lessons = typeof item.lessons === 'number' ? item.lessons : item.lessons_count;
    const said = kind === 'course'
        ? ['Formation', lessons > 0 && `${lessons} ${lessons > 1 ? 'leçons' : 'leçon'}`, call.result.published ? 'Publiée' : item.status === 'draft' && 'Brouillon']
        : ['Agent Live', item.duration_min > 0 && `${item.duration_min} min`, item.status === 'draft' && 'Brouillon'];
    return (
        <DuetPreviewCard
            kind={kind}
            title={item.title}
            subtitle={said.filter(Boolean).join(' · ')}
            excerpt={(kind === 'course' ? sections.flatMap((s) => (s.lessons || []).map((l) => l.title)) : (item.slides || []).map((s) => s.title)).filter(Boolean).slice(0, 6)}
            onClick={() => onOpen({ kind, id: item.id, title: item.title })}
            testId="object-card"
        />
    );
}

/** Under a request asked without a plan: it stays until the plan is there, then the request leaves by itself. */
function PlanNeededCard({ owner, workspace, onEdit }) {
    const [asked, setAsked] = useState(false);
    const [busy, setBusy] = useState(false);
    const askOwner = async () => {
        setBusy(true);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/credits/request`, { cap: false });
            setAsked(true);
        } catch (e) {
            if (e.code === 'credits_request_sent') {
                setAsked(true);
            } else {
                toast.error(humanError(e));
            }
        } finally {
            setBusy(false);
        }
    };
    return (
        <DuetProposalCard
            icon={CreditCard}
            title={owner ? 'Choisissez un forfait pour lancer votre demande' : 'Il faut un forfait pour lancer votre demande'}
            subtitle={owner
                ? 'Votre demande est gardée ici. Elle partira toute seule dès que le forfait sera actif.'
                : 'Seul le propriétaire de l’entreprise peut le choisir. Votre demande est gardée ici et partira dès que le forfait sera actif.'}
            testId="plan-needed"
            footerLeft={<Button variant="secondary" size="sm" onClick={onEdit} data-testid="plan-needed-edit">Modifier la demande</Button>}
            footerRight={owner
                ? <Button asChild variant="primary" size="sm"><Link to={PLANS} data-testid="plan-needed-choose">{__('Choose a plan')}</Link></Button>
                : <Button variant="primary" size="sm" busy={busy} disabled={asked} onClick={askOwner} data-testid="plan-needed-ask">{asked ? 'Demande envoyée' : 'Demander au propriétaire'}</Button>}
        />
    );
}

/** A page the agent proposes, or a conversation it opened: the thread is only left by a click. */
function PageCard({ call }) {
    const navigate = useNavigate();
    return (
        <div className="mt-2 flex w-full max-w-[420px] items-center gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] px-3.5 py-2.5 shadow-[var(--ds-shadow-card-flat)]" data-testid="page-card">
            <ArrowUpRight stroke={1.5} className="size-[18px] shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
            <span className="min-w-0 flex-1 truncate text-sm font-medium text-[var(--ds-text-primary)]">{call.result.label}</span>
            <Button variant="secondary" size="sm" onClick={() => navigate(call.result.route)}>Ouvrir</Button>
        </div>
    );
}

function DocumentCard({ call, onOpen }) {
    const scenario = call.name === 'update_scenario';
    const done = call.status === 'done';
    const running = call.status === 'running';
    const failed = call.status === 'failed';
    const title = scenario ? __('Scenario of the tutorial') : (call.result?.title || call.input?.title || __('Document'));
    const size = call.result?.size;
    const open = () => {
        if (scenario) {
            onOpen?.({ kind: 'scenario' });
        } else if (call.result?.id) {
            onOpen?.({ kind: 'document', id: call.result.id });
        }
    };
    const meta = failed
        ? failureReason(call.result)
        : running
            ? __('Being written…')
            : [
                scenario ? 'Scénario' : (call.result?.layout === 'slides' ? __('Presentation') : 'Page'),
                // The first says nothing, and would stay written once the document has moved on.
                call.result?.version > 1 ? __('Version :n', { n: call.result.version }) : null,
                size ? `${(size / 1000).toLocaleString(undefined, { maximumFractionDigits: 1 })} ko` : null,
            ].filter(Boolean).join(' · ');

    const plain = (line) => line.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
    const cleanExcerptLines = (raw) => {
        if (typeof raw !== 'string' || !raw.trim()) return null;
        const lines = raw
            .replace(/```[\s\S]*?```/g, '')
            .replace(/`([^`]+)`/g, '$1')
            .replace(/[*_~]+/g, '')
            .replace(/^[#>*\-\s]+/gm, '')
            .split(/\r?\n/)
            .map((l) => l.trim())
            .filter((l) => l.length > 0 && !/^[\{\[\}\],":|-]+$/.test(l) && plain(l) !== plain(title))
            .map((l) => l.replace(/^\[[ xX]\]\s*/, '').replace(/\s*\|\s*/g, '  ').trim());
        return lines.length > 0 ? lines.slice(0, 6) : null;
    };

    const excerpt = cleanExcerptLines(call.input?.summary)
        || cleanExcerptLines(call.result?.excerpt)
        // The slides of a presentation the assistant changed: « 2. Étapes — bullets, fond #fff ».
        || cleanExcerptLines((call.result?.slides || '').match(/^\d+\. .+$/gm)?.map((l) => l.replace(/^\d+\. | — [a-z-]+(, .*)?$/g, '')).join('\n'))
        || cleanExcerptLines(call.input?.content)
        // What a precise correction wrote.
        || cleanExcerptLines((Array.isArray(call.input?.edits) ? call.input.edits : []).map((edit) => edit?.new_text || '').join('\n'));

    return (
        <DuetPreviewCard
            kind={scenario ? 'scenario' : 'document'}
            title={title}
            subtitle={meta}
            excerpt={excerpt}
            status={failed ? 'failed' : running ? 'loading' : 'ready'}
            statusLabel={__('Being written…')}
            onClick={open}
            disabled={!done}
            testId="document-card"
        />
    );
}

function formatDurationShort(ms) {
    if (!ms || ms <= 0) {
        return null;
    }
    const s = Math.round(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/**
 * The film once made: the card that followed it, with the player where its pictures were. It plays in place; on a wide
 * screen where the canvas already shows it, the click goes there instead of playing it twice.
 */
function VideoCard({ video, workspace, canvasOpen, onOpen }) {
    const progress = useVideoProgress(video?.id);
    const [playing, setPlaying] = useState(false);
    if (!video?.id) {
        return null;
    }
    const ready = video.status === 'ready' && video.montage !== 'pending';
    const poster = stableLink(video.poster_url || video.preview_url);
    const duration = formatDurationShort(video.duration_ms);
    const open = () => onOpen?.({ kind: 'video', mediaId: video.id });

    return (
        <DuetProgressCard
            compact
            still
            testId="video-card"
            className="mt-2.5"
            eyebrow={['Vidéo', video.on_brand && 'À vos couleurs', duration, ready ? 'Prête' : progress?.short || 'En préparation'].filter(Boolean).join(' · ')}
            title={video.title || 'Vidéo studio'}
            action={<Button variant="outline" size="sm" onClick={open}>{__('Open')}</Button>}
            media={playing && !canvasOpen ? (
                <VideoFile master={`/api/workspaces/${workspace.id}/media/${video.id}/hls/master`} poster={poster} autoPlay />
            ) : (
                <FilmFrame pictures={poster ? [poster] : []}>
                    {ready && (
                        <button type="button" onClick={canvasOpen ? open : () => setPlaying(true)} aria-label={`Regarder « ${video.title || 'la vidéo'} »`} className="group/play absolute inset-0 grid place-items-center" data-testid="video-card-play">
                            <span className="grid size-12 place-items-center rounded-full bg-[var(--ds-surface-glass)] text-[var(--ds-text-primary)] backdrop-blur-xs transition-transform duration-150 group-hover/play:scale-105">
                                <Play stroke={1.5} className="ml-0.5 size-5 fill-current" aria-hidden />
                            </span>
                        </button>
                    )}
                </FilmFrame>
            )}
        />
    );
}

/** How a note of the platform looks: done, failed or on its way, by its first words. */
function noteTone(text) {
    if (/échou|n'a pas pu|arrêté|refus/i.test(text)) {
        return 'error';
    }
    if (/^(La vidéo est prête|Répétition réussie|Enregistrement terminé|Le scénario est prêt|Contrôle qualité terminé|Visionnage terminé)/.test(text)) {
        return 'success';
    }
    return 'info';
}

/** Parses a structured Video Vision QA completion note into a rich card model, or returns null. */
function parseQaNote(text) {
    if (typeof text !== 'string' || !text.startsWith('Contrôle qualité terminé pour ')) {
        return null;
    }
    const lines = text.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
    if (lines.length === 0) {
        return null;
    }
    const headerMatch = lines[0].match(/^Contrôle qualité terminé pour « (.+?) »(?:\s*\(([^)]+)\))?\s*:\s*(\d+)\/100\s*\(([^)]+)\)\.?$/);
    if (!headerMatch) {
        return null;
    }

    const title = headerMatch[1].trim();
    const duration = headerMatch[2] ? headerMatch[2].trim() : null;
    const score = Math.max(0, Math.min(100, Number.parseInt(headerMatch[3], 10) || 0));
    const verdict = headerMatch[4].trim();

    const summaryParts = [];
    const issues = [];
    let issuesCountLabel = null;
    let cleanNote = null;
    let extraLine = null;
    let footerLine = null;

    for (let i = 1; i < lines.length; i += 1) {
        const line = lines[i];
        if (line.startsWith('•')) {
            const m = line.match(/^•\s*([^\[]+?)\s*\[([^·\]]+?)\s*·\s*([^\]]+?)\]\s*:\s*(.+)$/);
            if (m) {
                const rawBody = m[4].trim();
                const splitIdx = rawBody.search(/\s+Correction\s*:\s*/);
                const description = splitIdx >= 0 ? rawBody.slice(0, splitIdx).trim() : rawBody;
                const fix = splitIdx >= 0 ? rawBody.slice(splitIdx).replace(/^\s*Correction\s*:\s*/, '').trim() : '';
                issues.push({
                    time: m[1].trim(),
                    severity: m[2].trim(),
                    category: m[3].trim(),
                    description,
                    fix,
                });
            } else {
                issues.push({
                    time: '',
                    severity: 'Mineur',
                    category: 'Qualité',
                    description: line.replace(/^•\s*/, '').trim(),
                    fix: '',
                });
            }
            continue;
        }
        if (/^\d+\s+points?\s+relevés?\s*:$/i.test(line)) {
            issuesCountLabel = line.replace(/:$/, '').trim();
            continue;
        }
        if (/^Aucun défaut détecté/i.test(line)) {
            cleanNote = line;
            continue;
        }
        if (/^Et \d+ autre/i.test(line)) {
            extraLine = line;
            continue;
        }
        if (/^Dis-moi si tu veux/i.test(line)) {
            footerLine = line;
            continue;
        }
        if (issues.length === 0 && issuesCountLabel === null) {
            summaryParts.push(line);
        }
    }

    return {
        title,
        duration,
        score,
        verdict,
        summary: summaryParts.join(' '),
        issuesCountLabel,
        cleanNote,
        issues,
        extraLine,
        footerLine,
    };
}

function VideoQaNoteCard({ note }) {
    const [expanded, setExpanded] = useState(false);
    const scoreVariant = note.score >= 85 ? 'success' : note.score >= 60 ? 'warning' : 'destructive';
    const scoreChipClass = note.score >= 85
        ? 'bg-[var(--ds-green)]/15 text-[var(--ds-green)]'
        : note.score >= 60
            ? 'bg-[var(--ds-yellow)]/15 text-[var(--ds-yellow)]'
            : 'bg-[var(--ds-danger)]/15 text-[var(--ds-danger)]';
    const visibleIssues = expanded ? note.issues : note.issues.slice(0, 4);
    const hiddenCount = Math.max(0, note.issues.length - visibleIssues.length);

    return (
        <section
            className="overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]"
            data-testid="video-qa-report-card"
        >
            <div className="grid gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-4 py-3">
                <div className="flex items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-1.5 text-[12px] font-medium uppercase tracking-wide text-[var(--ds-text-muted)]">
                        <CircleCheck stroke={1.5} className={cn('size-3.5 shrink-0', scoreVariant === 'success' ? 'text-[var(--ds-green)]' : scoreVariant === 'warning' ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-danger)]')} aria-hidden />
                        <span className="truncate">Contrôle qualité vidéo</span>
                        {note.duration && <span className="shrink-0 whitespace-nowrap tabular-nums">· {note.duration}</span>}
                    </div>
                    <span className={cn('inline-flex shrink-0 items-baseline gap-0.5 whitespace-nowrap rounded-md px-2 py-0.5 text-xs font-semibold tabular-nums', scoreChipClass)}>
                        {note.score}
                        <span className="text-[12px] font-normal opacity-75">/100</span>
                    </span>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h4 className="min-w-0 flex-1 text-sm font-semibold leading-snug text-[var(--ds-text-primary)]">{note.title}</h4>
                    <Badge variant={scoreVariant} className="shrink-0 whitespace-nowrap">{note.verdict}</Badge>
                </div>
            </div>

            <div className="space-y-3.5 px-4 py-3.5">
                {note.summary && (
                    <p className="text-sm leading-relaxed text-[var(--ds-text-secondary)]">{note.summary}</p>
                )}

                {note.issues.length === 0 ? (
                    <div className="flex items-center gap-2 rounded-xl bg-[var(--ds-green)]/10 px-3 py-2.5 text-xs font-medium text-[var(--ds-green)]">
                        <CircleCheck className="size-4 shrink-0" aria-hidden />
                        <span>{note.cleanNote || 'Aucun défaut détecté sur l’image, la synchronisation voix off ou l’audio.'}</span>
                    </div>
                ) : (
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between gap-2 pt-0.5">
                            <span className="text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">
                                {note.issuesCountLabel || `${note.issues.length} point${note.issues.length > 1 ? 's' : ''} relevé${note.issues.length > 1 ? 's' : ''}`}
                            </span>
                        </div>
                        <div className="space-y-2">
                            {visibleIssues.map((issue, idx) => {
                                const sevVariant = /^critique$/i.test(issue.severity)
                                    ? 'destructive'
                                    : /^majeur$/i.test(issue.severity)
                                        ? 'warning'
                                        : 'default';
                                return (
                                    <div key={`${issue.time}-${idx}`} className="rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 px-3.5 py-2.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {issue.time && (
                                                <span className="inline-flex items-center gap-1 rounded bg-[var(--ds-fill-nav-active)] px-1.5 py-0.5 font-mono text-[12px] font-medium text-[var(--ds-text-primary)]">
                                                    <Clock className="size-3 text-[var(--ds-text-muted)]" aria-hidden />
                                                    {issue.time}
                                                </span>
                                            )}
                                            <Badge variant={sevVariant}>{issue.severity}</Badge>
                                            <Badge variant="outline">{issue.category}</Badge>
                                        </div>
                                        <p className="mt-1.5 text-sm leading-relaxed text-[var(--ds-text-primary)]">{issue.description}</p>
                                        {issue.fix && (
                                            <div className="mt-2 flex items-start gap-2 rounded-lg border border-[var(--ds-border-divider)]/70 bg-[var(--ds-surface-1)] px-2.5 py-2 text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                                                <Lightbulb className="mt-0.5 size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                                <span>
                                                    <span className="font-semibold text-[var(--ds-text-primary)]">Correction : </span>
                                                    {issue.fix}
                                                </span>
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                        {(hiddenCount > 0 || (expanded && note.issues.length > 4)) && (
                            <div className="pt-0.5">
                                <Button type="button" variant="ghost" size="sm" onClick={() => setExpanded((v) => !v)}>
                                    {expanded
                                        ? 'Réduire la liste'
                                        : `Afficher ${hiddenCount} autre${hiddenCount > 1 ? 's' : ''} point${hiddenCount > 1 ? 's' : ''}`}
                                </Button>
                            </div>
                        )}
                    </div>
                )}

                {(note.extraLine || note.footerLine) && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-2.5 text-xs text-[var(--ds-text-muted)]">
                        {note.footerLine && <span>{note.footerLine}</span>}
                        {note.extraLine && <span className="font-medium text-[var(--ds-text-secondary)]">{note.extraLine}</span>}
                    </div>
                )}
            </div>
        </section>
    );
}

function hasMessageContent(message) {
    if (message.role === 'user' || message.note) {
        return true;
    }
    return Boolean(
        (message.text || '').trim()
        || message.compacted
        || message.status === 'streaming'
        || message.status === 'failed'
        || (message.thinking || '').trim()
        || message.progress?.steps?.length
        || (message.tool_calls || []).some((c) => c.confirm || c.name !== 'update_progress')
        || message.generated_files?.length
        || message.citations?.length,
    );
}

/** Whether a message shows nothing but the line of its steps: no words, no card, no file. */
function isCompactActivityMessage(message) {
    if (message.role !== 'assistant' || message.note) {
        return false;
    }
    if ((message.text || '').trim() || message.compacted || message.status === 'failed') {
        return false;
    }
    if (message.generated_files?.length || message.citations?.length) {
        return false;
    }
    return !(message.tool_calls || []).some((c) => c.confirm || CANVAS_TOOLS.includes(c.name) || HELPER_TOOLS.includes(c.name) || objectOf(c)?.id || opensPage(c) || (c.status === 'done' && c.result?.generated?.length > 0));
}

/** Whether a message renders as a Claude Duet assistant soft-gray reply sheet (for tight 4 px burst stacking & grouped corners). */
function isAgentBubbleMessage(message) {
    if (!message || message.role !== 'assistant') {
        return false;
    }
    if (message.note) {
        return !parseQaNote(message.text) && noteTone(message.text) !== 'error';
    }
    return Boolean((message.text || '').trim())
        && !(message.tool_calls || []).some((c) => c.confirm || CANVAS_TOOLS.includes(c.name));
}

const WAITING = { id: 'waiting', role: 'assistant', text: '', status: 'streaming', tool_calls: [], citations: [], files: [] };

function messageSpacing(prev, cur) {
    if (!prev) {
        return '';
    }
    if (cur.role === 'user') {
        return 'mt-5';
    }
    if (prev.role === 'user') {
        return 'mt-3';
    }
    const prevCompact = isCompactActivityMessage(prev);
    const curCompact = isCompactActivityMessage(cur);
    if (prevCompact && curCompact) {
        return 'mt-1';
    }
    if (isAgentBubbleMessage(prev) && isAgentBubbleMessage(cur)) {
        return 'mt-1';
    }
    if (prevCompact || curCompact) {
        return 'mt-2.5';
    }
    return 'mt-3';
}

function Message({ message, className, clusterPos = 'single', live = false, cost = null, onDecide, onAsk, onTryAgain = null, turnStopped = false, creditsBack, onReply, onOpenMemory, last, running, sending = false, models, suspended, onRegenerate, onRate, editing, onStartEdit, onCancelEdit, onSubmitEdit, onZoomFile, onOpen, onOpenAnswer, workspace, video, threadVideo, canvasVideoOpen = false }) {
    if (message.role === 'user') {
        if (editing) {
            return (
                <ChatUserEditBox
                    className={className}
                    initialText={message.text}
                    onCancel={onCancelEdit}
                    onSubmit={(nextText) => onSubmitEdit(message.id, nextText)}
                    running={running || sending}
                    hint={__('Following answers will be regenerated from this edit.')}
                />
            );
        }
        return (
            <ChatUserBubble
                className={className}
                text={message.text}
                timestamp={formatThreadDateLabel(message.created_at)}
                attachments={message.files?.length > 0 ? message.files.map((f) => <FileChip key={f.id} file={f} onZoom={onZoomFile} />) : null}
                onReply={message.awaiting ? null : onReply}
                onEdit={message.text && !message.awaiting ? () => onStartEdit(message) : null}
                editDisabled={running || Boolean(message.sending)}
            >
                {message.awaiting && <span className="pr-1 text-xs text-[var(--ds-text-muted)]" data-testid="message-awaiting-plan">En attente du forfait</span>}
                {message.sending && <span className="pr-1 text-xs text-[var(--ds-text-muted)]" role="status" data-testid="message-sending">Envoi…</span>}
                {message.unread && <span className="pr-1 text-xs text-[var(--ds-text-muted)]" data-testid="message-unread">L’agent le lira à sa prochaine étape</span>}
            </ChatUserBubble>
        );
    }
    const questionCards = message.tool_calls.filter((call) => call.name === 'ask_questions');
    const cards = message.tool_calls.filter((call) => call.confirm && call.name !== 'ask_questions');
    // A correction that did not match is the agent's own business: it reads again and corrects, no card says so.
    const documents = message.tool_calls.filter((call) => !call.confirm && CANVAS_TOOLS.includes(call.name) && !(call.name === 'edit_document' && call.status === 'failed'));
    const helped = message.tool_calls.filter((call) => HELPER_TOOLS.includes(call.name));
    // What the helpers wrote is in this thread: it opens from here, as what the agent wrote.
    const written = helped.flatMap((call) => call.result?.reports || []).flatMap((report) => report.documents || []);
    const finished = message.status === 'complete' || message.status === 'waiting';
    const fromVideo = message.tool_calls.some((call) => call.name === 'build_course' && call.input?.video_job_id);
    const hasActivity = Boolean(message.thinking?.trim()) || Boolean(message.progress?.focus) || Boolean(message.progress?.steps?.length) || message.tool_calls.some((c) => !c.confirm && c.name !== 'update_progress');

    // Platform updates speak naturally as clustered Claude Duet assistant turns (only QA reports & hard errors use special cards).
    if (message.note) {
        const qaNote = parseQaNote(message.text);
        if (qaNote) {
            return (
                <div className={cn('motion-message', className)} data-testid="assistant-message">
                    <VideoQaNoteCard note={qaNote} />
                </div>
            );
        }
        if (noteTone(message.text) === 'error') {
            return (
                <div className={cn('motion-message', className)} data-testid="assistant-message">
                    <ChatErrorBanner heading="Cette étape n’a pas abouti" message={message.text} onRetry={onTryAgain} disabled={running} creditsBack={creditsBack} />
                </div>
            );
        }
        return (
            <ChatAssistantTurn
                className={className}
                clusterPos={clusterPos}
                text={message.text}
                scope={message.id}
                timestamp={formatThreadDateLabel(message.created_at)}
                onReply={onReply}
                afterText={message.text.startsWith(VIDEO_READY) && video?.id ? (
                    <VideoCard video={video} workspace={workspace} canvasOpen={canvasVideoOpen} onOpen={onOpen} />
                ) : null}
            />
        );
    }

    return (
        <ChatAssistantTurn
            className={className}
            clusterPos={clusterPos}
            leading={(
                <>
                    {message.compacted && <CompactionDivider />}
                    <ActivityProgress message={message} toolLabel={toolLabel} pageTools={PAGE_TOOLS} isRunning={running} live={live} suspended={suspended} stopped={turnStopped} />
                    {helped.map((call) => <HelpersCard key={call.tool_use_id} call={call} />)}
                </>
            )}
            text={message.text}
            scope={message.id}
            streaming={message.status === 'streaming'}
            streamingLabel={__('The assistant is answering')}
            hasActivity={hasActivity}
            timestamp={formatThreadDateLabel(message.created_at)}
            meta={[formatChatModel(message.model, models), cost && `${creditsText(cost.credits)}${cost.whole ? ' pour cette demande' : ''}`].filter(Boolean).join(' · ') || null}
            onReply={onReply}
            onOpenCanvas={finished && !fromVideo && onOpenAnswer ? () => onOpenAnswer(message) : null}
            feedback={message.feedback}
            onRate={finished && !fromVideo ? (next) => onRate(message, next) : null}
            canRegenerate={Boolean(last && finished && !fromVideo)}
            retryModels={models}
            onRetryWithModel={onRegenerate}
            afterText={(
                <>
                    <GeneratedMediaGallery calls={message.tool_calls} />
                    <GeneratedSandboxFiles files={message.generated_files} />
                    {message.tool_calls.filter(opensPage).map((call) => <PageCard key={call.tool_use_id} call={call} />)}
                    {objectsOf(message.tool_calls).map((call) => <ObjectCard key={`object-${call.tool_use_id}`} call={call} sections={message.tool_calls.findLast((c) => c.result?.sections && objectOf(c)?.id === objectOf(call).id)?.result.sections} onOpen={onOpen} />)}
                    {documents.map((call) => <DocumentCard key={call.tool_use_id} call={call} onOpen={onOpen} />)}
                    {written.map((made) => <DocumentCard key={made.id} call={{ name: 'write_document', status: 'done', result: made }} onOpen={onOpen} />)}
                    {questionCards.map((call) => (
                        <QuestionCard
                            key={call.tool_use_id}
                            call={call}
                            onSubmit={(payload) => onDecide(call, 'confirm', payload)}
                            onSkip={() => onDecide(call, 'confirm', { skipped: true })}
                        />
                    ))}
                    {cards.map((call) => <ConfirmationCard key={call.tool_use_id} call={call} onDecide={onDecide} onAsk={last ? onAsk : null} onOpen={onOpen} workspace={workspace} video={threadVideo} />)}
                    {message.stopped && <p className="text-xs text-[var(--ds-text-muted)]" data-testid="message-stopped">Arrêtée</p>}
                    <MemoryPillToast calls={message.tool_calls} onOpenMemory={onOpenMemory} />
                    <CitationsBar citations={message.citations} />
                </>
            )}
            error={message.status === 'failed' ? (message.error || __('The answer could not be finished.')) : null}
            onRetry={message.status !== 'failed' || last ? () => onRegenerate() : null}
            retryDisabled={running}
            creditsBack={creditsBack}
        />
    );
}

/** While the agent works, the bar asks often; otherwise it only follows what the turns change. */
/** The steps of a tutorial filmed on a workstation or in the cloud browser, lit by the status of its request. */
function buildProgressSpec(request) {
    const steps = [
        { icon: Sparkles, label: 'Exploration' },
        { icon: FileText, label: 'Scénario' },
        { icon: Play, label: 'Répétition' },
        { icon: Film, label: 'Enregistrement' },
        { icon: Clapperboard, label: 'Montage' },
        { icon: CircleCheck, label: 'Prête' },
    ];
    const indexByStatus = {
        submitted: 0,
        exploring: 0,
        proposed: 1,
        rehearsal_queued: 2,
        rehearsing: 2,
        validated: 3,
        recording_queued: 3,
        recording: 3,
        retouch_queued: 4,
        retouching: 4,
    };
    const activeIndex = indexByStatus[request.status] ?? 0;
    const hint = workstationLine(request) || 'Un message vous préviendra ici dès que l’étape suivante sera prête.';
    return {
        eyebrow: request.execution_target === 'cloud' ? 'Navigateur cloud' : 'Agent en cours',
        title: requestLine(request),
        steps,
        activeIndex,
        description: hint,
    };
}

/** While the agent works on a workstation: a web tutorial runs behind the windows, Office takes the mouse. */
const ON_WORKSTATION = ['exploring', 'rehearsing', 'recording'];

function workstationLine(request) {
    if (!ON_WORKSTATION.includes(request.status)) {
        return null;
    }
    return request.software === 'web'
        ? __('You can keep using your computer.')
        : __('The agent uses this workstation: do not touch its mouse or keyboard.');
}

/**
 * Under the thread: where the work is, while something is under way or waits for its creator. The video says it itself
 * (media/progress.js, shared with the canvas); before it, the status of the request does.
 */
function RequestProgress({ path, workspace, onChange, onRequest, onOpenVideo, canvasVideoOpen = false, tick, noted = false, onRetry, creditsBack }) {
    const [request, setRequest] = useState(null);
    const last = useRef(null);
    const video = useVideoProgress(request?.video?.id);

    useEffect(() => {
        let alive = true;
        let timer;
        const read = async () => {
            const askedAt = Date.now();
            try {
                const { data } = await api('GET', `${path}/request`);
                if (!alive) {
                    return;
                }
                reportVideo(data?.video?.id, data?.video?.progress, askedAt);
                setRequest(data);
                onRequest?.(data);
                // A video prepared or a voice-over mounted writes in the thread too: it is read as soon as it lands.
                const { phase, film } = data?.video?.progress || {};
                const key = data ? `${data.status}:${data.version}:${data.run?.status}:${data.video?.id}:${phase}:${film?.stage}` : null;
                if (last.current !== null && key !== last.current) {
                    onChange();
                }
                last.current = key;
                const busy = phase && !['failed', 'montage_failed', 'cancelled'].includes(phase);
                timer = setTimeout(read, data && (ACTIVE.includes(data.status) || busy) ? 4000 : 15000);
            } catch {
                timer = alive ? setTimeout(read, 15000) : undefined;
            }
        };
        read();
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [path, onChange, onRequest, tick]);

    if (!request || typeof request !== 'object' || Array.isArray(request) || !request.status) {
        return null;
    }
    if (request.status === 'needs_code' || request.status === 'needs_decision') {
        return (
            <div className="grid min-w-0 flex-1 gap-2" data-testid="request-progress">
                {workspace && <PausedRequestCard item={request} workspace={workspace} onDone={onChange} />}
            </div>
        );
    }
    const filming = !['animation_2d', 'ingested_video'].includes(request.software) && ACTIVE.includes(request.status);
    if (video && ['working', 'waiting', 'review'].includes(video.state)) {
        const open = !canvasVideoOpen && onOpenVideo ? () => onOpenVideo(request.video.id) : null;
        const review = video.state === 'review';
        return (
            <VideoProgressCard
                compact
                progress={video}
                pictures={video.pictures}
                onBrand={request?.video?.on_brand}
                hint={review && !open ? 'Relisez-le à côté, puis validez-le en bas du canevas.' : video.hint}
                testId="request-progress"
                action={open && (review
                    ? <Button variant="primary" size="sm" onClick={open} data-testid="film-review-open">Relire le scénario</Button>
                    : <DuetObjectLink kind="video" title="Canevas" nowrap onClick={open} className="text-xs font-medium" />)}
            />
        );
    }
    if (filming) {
        const spec = buildProgressSpec(request);
        return (
            <DuetProgressCard
                compact
                eyebrow={spec.eyebrow}
                title={spec.title}
                steps={spec.steps}
                activeIndex={spec.activeIndex}
                description={spec.description}
                testId="request-progress"
            />
        );
    }
    // A failure is written in the thread, with its way out: said here only when it is not.
    if (!noted && (video?.state === 'failed' || request.status === 'failed')) {
        return (
            <ChatErrorBanner
                heading={video?.title || requestLine(request)}
                message={video?.reason || request.reason || 'L’agent s’est arrêté avant la fin.'}
                onRetry={video?.asked ? null : onRetry}
                creditsBack={creditsBack}
            />
        );
    }
    const missing = missingDocumentsLine(request);
    return missing && <p role="status" className="text-xs text-[var(--ds-text-secondary)]" data-testid="request-progress">{missing}</p>;
}

/**
 * Two or three things to say next, from where the request is: no call to
 * Claude. A click only sends the words; validating still needs its card.
 */
function suggestionsFor(request, courseLabel) {
    if (!request) {
        return [];
    }
    const n = request.version;
    switch (request.status) {
        case 'proposed':
            return request.rehearsed
                ? [__('Show me the scenario'), __('I validate version :n', { n })]
                : [__('Correct the step that failed'), __('Rehearse the scenario again')];
        case 'validated':
            return [__('Start the recording')];
        case 'completed':
            if (request.video?.progress && request.video.progress.phase !== 'documents') {
                return [];
            }
            return request.software === 'ingested_video'
                ? [__('Adjust the voice-over or visual cues'), courseLabel].filter(Boolean)
                : [__('Make another tutorial')];
        case 'failed':
        case 'rejected':
            return [__('Start the request again')];
        default:
            return [];
    }
}

/** Unified Claude Duet horizontal quick-reply pills below the latest message (combines video/course actions + text follow-ups on one clean row). */
function Suggestions({ request, videoJobs, messages, onPick, disabled, targetLesson = null, onPlaceInTarget = null, placingTarget = false, onAddToCourse = null }) {
    const video = request?.video;
    const videoReady = Boolean(video?.id && video.status === 'ready' && video.montage !== 'pending');
    const job = video?.status === 'ready' && !video.review_status && videoJobs.find(
        (entry) => entry.mode === 'training' && entry.status === 'completed' && entry.asset_id === video.id,
    );
    const assembled = job && messages.some((message) => message.tool_calls?.some(
        (call) => call.name === 'build_course' && call.status === 'done' && call.input?.video_job_id === job.id,
    ));
    const courseLabel = job && !assembled
        ? (job.quiz_count ? __('Assemble the course with the quiz') : __('Assemble the course'))
        : null;

    const actionPills = [];
    if (videoReady && request?.id) {
        if (targetLesson && onPlaceInTarget) {
            actionPills.push({
                key: 'place-in-target',
                label: __('Place in ":lesson"', { lesson: targetLesson.lessonTitle }),
                icon: GraduationCap,
                busy: placingTarget,
                testId: 'video-place-in-target-btn',
                onClick: () => onPlaceInTarget(request.id),
            });
        }
        if (onAddToCourse) {
            actionPills.push({
                key: 'add-to-course',
                label: __('Add to a course'),
                icon: GraduationCap,
                testId: 'video-add-to-course-btn',
                onClick: () => onAddToCourse({ requestId: request.id, title: video.title || __('Tutorial') }),
            });
        }
    }

    const allItems = [...actionPills, ...suggestionsFor(request, courseLabel)];
    return (
        <ChatFollowUps
            items={allItems}
            onPick={(said) => onPick(said, said === courseLabel ? job.id : undefined)}
            disabled={disabled}
        />
    );
}

const CREATION_MODES = () => [
    { key: 'tutorial', label: __('Software tutorial'), icon: MonitorSmartphone, placeholder: 'Demandez un tutoriel sur un logiciel…' },
    { key: 'capsule', label: __('Video capsule'), icon: Film, placeholder: __('Describe your animated capsule or documentary training…') },
    { key: 'webinar', label: __('Live webinar'), icon: Radio, placeholder: __('Describe your live webinar: topic, duration, audience and offer…') },
    { key: 'course', label: __('Full course'), icon: GraduationCap, placeholder: __('Describe the full course you want to build (audience, goal, modules)…') },
];

/** The format and the duration only go to the film workshop: shown with no mode or in Film, never sent elsewhere. */
export const usesVideoFormat = (mode) => !mode || mode === 'capsule';

function KnowledgeBasePickerDialog({ open, onOpenChange, workspace, onAttachFiles }) {
    const [items, setItems] = useState([]);
    const [loading, setLoading] = useState(false);
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState([]);
    const [attaching, setAttaching] = useState(false);

    useEffect(() => {
        if (!open || !workspace?.id) return;
        let alive = true;
        setQuery('');
        setSelected([]);
        setLoading(true);
        api('GET', `/api/workspaces/${workspace.id}/knowledge`)
            .then((res) => {
                if (!alive) return;
                const list = Array.isArray(res?.data?.items)
                    ? res.data.items
                    : Array.isArray(res?.items)
                        ? res.items
                        : Array.isArray(res?.data)
                            ? res.data
                            : [];
                setItems(list);
            })
            .catch(() => alive && setItems([]))
            .finally(() => alive && setLoading(false));
        return () => { alive = false; };
    }, [open, workspace?.id]);

    const filtered = items.filter((item) => {
        const q = query.trim().toLowerCase();
        if (!q) return true;
        const hay = `${item.title || ''} ${item.original_name || ''} ${item.kind || ''}`.toLowerCase();
        return hay.includes(q);
    });

    const toggle = (id) => {
        setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const attach = async () => {
        if (selected.length === 0 || attaching) return;
        setAttaching(true);
        try {
            const chosen = items.filter((it) => selected.includes(it.id));
            const built = [];
            for (const item of chosen) {
                const isBinaryKind = ['document', 'image', 'audio', 'video', 'file'].includes(item.kind) || Boolean(item.file_url || item.original_name);
                let fileObj = null;
                if (isBinaryKind) {
                    try {
                        const res = await fetch(`/api/workspaces/${workspace.id}/knowledge/items/${item.id}/file`, {
                            credentials: 'same-origin',
                            headers: requestHeaders({}, false),
                        });
                        if (res.ok) {
                            const blob = await res.blob();
                            const fname = item.original_name || item.title || 'fichier';
                            fileObj = new globalThis.File([blob], fname, { type: blob.type || item.mime_type || 'application/octet-stream' });
                        }
                    } catch {
                        // Fall through to text/markdown export below.
                    }
                }
                if (!fileObj) {
                    let body = '';
                    try {
                        const detail = await api('GET', `/api/workspaces/${workspace.id}/knowledge/items/${item.id}`);
                        const d = detail?.data || detail || {};
                        body = d.content || d.body_markdown || d.text || d.extracted_text || (d.source_url ? `Source : ${d.source_url}` : '');
                    } catch {
                        body = item.source_url ? `Source : ${item.source_url}` : '';
                    }
                    const title = item.title || 'Document';
                    const mdBody = body ? `# ${title}\n\n${body}` : `# ${title}\n`;
                    const safeName = title.replace(/[\\/:*?"<>|]+/g, '-').slice(0, 80) || 'document';
                    const fname = safeName.toLowerCase().endsWith('.md') ? safeName : `${safeName}.md`;
                    fileObj = new globalThis.File([mdBody], fname, { type: 'text/markdown' });
                }
                if (fileObj) built.push(fileObj);
            }
            if (built.length > 0) {
                onAttachFiles?.(built);
            }
            onOpenChange(false);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setAttaching(false);
        }
    };

    const kindLabel = (kind) => ({
        sop: 'Procédure',
        document: 'Document',
        image: 'Image',
        audio: 'Audio',
        video: 'Vidéo',
        url: 'Lien web',
        text: 'Note texte',
    }[kind] || kind || 'Document');

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent title={__('Add from Knowledge Base')} className="max-w-lg" data-testid="kb-picker-dialog">
                <div className="grid gap-3">
                    <Input
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={__('Filter documents and SOPs…')}
                        aria-label={__('Filter documents and SOPs…')}
                        data-testid="kb-picker-search"
                    />
                    <div className="chat-scroll max-h-72 divide-y divide-[var(--ds-border-divider)] overflow-y-auto rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                        {loading ? (
                            <div className="grid place-items-center py-8 text-[var(--ds-text-muted)]">
                                <Loader2 className="size-4 animate-spin" />
                            </div>
                        ) : filtered.length === 0 ? (
                            <p className="px-3 py-8 text-center text-xs text-[var(--ds-text-muted)]">
                                {__('No Knowledge Base document found.')}
                            </p>
                        ) : filtered.map((item) => {
                            const checked = selected.includes(item.id);
                            const Icon = fileIcons[inferFileKind({ name: item.original_name || item.title, type: item.mime_type })] || FileText;
                            return (
                                <button
                                    key={item.id}
                                    type="button"
                                    onClick={() => toggle(item.id)}
                                    data-testid={`kb-picker-item-${item.id}`}
                                    className="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <span
                                        className={cn(
                                            'grid size-4 shrink-0 place-items-center rounded border transition-colors',
                                            checked ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'border-[var(--ds-border)] bg-[var(--ds-surface-1)]',
                                        )}
                                    >
                                        {checked && <Check className="size-3" />}
                                    </span>
                                    <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/80 text-[var(--ds-text-secondary)]">
                                        <Icon className="size-4" />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-[var(--ds-text-primary)]">{item.title || item.original_name}</span>
                                        <span className="block truncate text-xs text-[var(--ds-text-muted)]">
                                            {[kindLabel(item.kind), item.size > 0 ? formatBytes(item.size) : null].filter(Boolean).join(' · ')}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="flex items-center justify-between gap-2 pt-1">
                        <span className="text-xs text-[var(--ds-text-muted)]">
                            {selected.length === 0
                                ? __('No document selected')
                                : selected.length === 1
                                    ? __('1 document attached')
                                    : __(':n documents attached', { n: selected.length })}
                        </span>
                        <div className="flex gap-2">
                            <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)} disabled={attaching}>
                                {__('Cancel')}
                            </Button>
                            <Button type="button" size="sm" busy={attaching} disabled={selected.length === 0} onClick={attach} data-testid="kb-picker-confirm">
                                {__('Add')}
                            </Button>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

const ASPECT_RATIOS = [
    { key: '16:9', label: '16:9', hint: 'Paysage · 1920×1080', icon: RectangleHorizontal },
    { key: '1:1', label: '1:1', hint: 'Carré · 1440×1440', icon: Square },
    { key: '9:16', label: '9:16', hint: 'Vertical · 1080×1920', icon: RectangleVertical },
];

const DURATION_PRESETS = [
    { seconds: 15, label: '15s' },
    { seconds: 30, label: '30s' },
    { seconds: 60, label: '1m' },
    { seconds: 120, label: '2m' },
    { seconds: 180, label: '3m' },
];

function formatDurationPill(seconds) {
    if (!seconds || seconds <= 0) return null;
    if (seconds >= 60 && seconds % 60 === 0) return `${seconds / 60}m`;
    return `${seconds}s`;
}

const COMPOSER_TRIGGER = 'inline-flex h-8 shrink-0 items-center gap-1 rounded-md px-1.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-nav-active)] data-[state=open]:text-[var(--ds-text-primary)] @[520px]:gap-1.5 @[520px]:px-2';

/** Arcade-style circular Brand Kit color dot in the composer bar, styled with DemoBox Popover & tokens. */
function BrandKitDotPicker({ workspace, side, open, onOpenChange }) {
    const navigate = useNavigate();
    const { data } = useResource(
        () => (workspace?.id ? api('GET', `/api/workspaces/${workspace.id}/brand-kit`) : Promise.resolve({ data: null })),
        workspace?.id ? `brand-kit-${workspace.id}` : null,
    );
    const kit = data?.data || null;
    const colors = Array.isArray(kit?.colors) ? kit.colors : [];
    const fonts = Array.isArray(kit?.fonts) ? kit.fonts : [];
    const configured = colors.length > 0 || fonts.length > 0 || Boolean(kit?.messaging?.voice) || (kit?.sources?.links?.length || 0) > 0 || (kit?.sources?.files?.length || 0) > 0;

    return (
        <Popover open={open} onOpenChange={onOpenChange}>
            <Tooltip label={configured ? 'Brand Kit actif' : 'Configurer le Brand Kit'} side="top">
                <PopoverTrigger
                    type="button"
                    aria-label="Brand Kit"
                    data-testid="composer-brand-kit"
                    className="grid size-8 shrink-0 place-items-center rounded-md transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-nav-active)]"
                >
                    {colors.length > 0 ? (
                        <span className="flex -space-x-1.5" aria-hidden data-testid="brand-colors">
                            {colors.slice(0, 3).map((c) => (
                                <span key={c.id || c.hex} className="size-3.5 rounded-full border border-[var(--ds-border-strong)]" style={{ backgroundColor: c.hex }} />
                            ))}
                        </span>
                    ) : (
                        <Palette className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />
                    )}
                </PopoverTrigger>
            </Tooltip>
            <PopoverContent align="start" side={side} className="w-72 p-4" data-testid="composer-brand-kit-popover">
                <div className="grid gap-3">
                    <div className="flex items-center justify-between gap-2">
                        <span className="flex items-center gap-1.5 text-sm font-medium text-[var(--ds-text-primary)]">
                            <Palette className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />
                            Brand Kit
                        </span>
                        <Badge variant={configured ? 'success' : 'outline'}>
                            {configured ? 'Actif' : 'Non configuré'}
                        </Badge>
                    </div>
                    {configured ? (
                        <div className="grid gap-2.5">
                            {colors.length > 0 && (
                                <div className="flex flex-wrap gap-1.5">
                                    {colors.slice(0, 6).map((c) => (
                                        <span
                                            key={c.id || c.hex}
                                            aria-label={`${c.name || c.hex} (${c.hex})`}
                                            className="size-6 rounded-sm border border-[var(--ds-border)]"
                                            style={{ backgroundColor: c.hex }}
                                        />
                                    ))}
                                </div>
                            )}
                            {fonts.length > 0 && (
                                <p className="truncate text-xs text-[var(--ds-text-secondary)]">
                                    Polices : {fonts.slice(0, 2).map((f) => f.family).join(', ')}
                                </p>
                            )}
                            {kit?.messaging?.voice && (
                                <p className="line-clamp-2 text-xs leading-5 text-[var(--ds-text-muted)]">
                                    {kit.messaging.voice}
                                </p>
                            )}
                        </div>
                    ) : (
                        <p className="text-xs leading-5 text-[var(--ds-text-secondary)]">
                            Extrayez vos couleurs, typographies et voix éditoriale depuis votre site web ou votre charte graphique PDF.
                        </p>
                    )}
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="w-full"
                        onClick={() => navigate('/app/brand-kit')}
                        data-testid="composer-brand-kit-open"
                    >
                        <Palette className="size-3.5" aria-hidden />
                        {configured ? 'Modifier le Brand Kit' : 'Configurer le Brand Kit'}
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}

/** Lot 12, PR 12.3: Execution target picker shown only in Software tutorial mode (Windows PC vs Cloud browser). */
function ExecutionTargetPicker({ value = 'workstation', onChange, side }) {
    const isCloud = value === 'cloud';
    const Icon = isCloud ? Cloud : Monitor;
    return (
        <DropdownMenu>
            <Tooltip label={isCloud ? __('Execution target: Cloud browser') : __('Execution target: Windows PC')} side="top">
                <DropdownMenuTrigger
                    className={cn(COMPOSER_TRIGGER, isCloud && 'text-[var(--ds-brand)]')}
                    aria-label={__('Execution target')}
                    data-testid="composer-execution-target"
                >
                    <Icon className="size-4 shrink-0" aria-hidden />
                    <span className="hidden @[440px]:inline">
                        {isCloud ? __('Cloud browser') : __('Windows PC')}
                    </span>
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" side={side} className="w-max min-w-64 max-w-[min(22rem,calc(100vw-2rem))]" data-testid="composer-execution-target-menu">
                <DropdownMenuItem
                    onSelect={() => onChange?.('workstation')}
                    className="h-auto items-start gap-2.5 py-2"
                    data-testid="execution-target-workstation"
                >
                    <Monitor className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                    <span className="grid min-w-0 flex-1 gap-0.5">
                        <span className="font-medium text-[var(--ds-text-primary)]">{__('Windows PC')}</span>
                        <span className="text-xs text-[var(--ds-text-muted)]">{__('Paired workstation (Desktop & Web)')}</span>
                    </span>
                    <span className="ml-2 mt-0.5 grid size-4 shrink-0 place-items-center">
                        {!isCloud && <Check className="size-4 text-[var(--ds-brand)]" />}
                    </span>
                </DropdownMenuItem>
                <DropdownMenuItem
                    onSelect={() => onChange?.('cloud')}
                    className="h-auto items-start gap-2.5 py-2"
                    data-testid="execution-target-cloud"
                >
                    <Cloud className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                    <span className="grid min-w-0 flex-1 gap-0.5">
                        <span className="font-medium text-[var(--ds-text-primary)]">{__('Cloud browser')}</span>
                        <span className="text-xs text-[var(--ds-text-muted)]">{__('No install · Web apps')}</span>
                    </span>
                    <span className="ml-2 mt-0.5 grid size-4 shrink-0 place-items-center">
                        {isCloud && <Check className="size-4 text-[var(--ds-brand)]" />}
                    </span>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

const FILM_QUALITIES = [
    { key: 'standard', label: 'Standard', hint: 'Images simples, moins cher' },
    { key: 'advanced', label: 'Avancé', hint: 'Images plus travaillées, plus cher' },
];

/** The format, the length and the quality of the film, in one pill that says what is really set: « Auto », « 16:9 · Auto · Avancé ». */
function FilmFormatPicker({ ratio, onRatio, duration, onDuration, quality, onQuality, side }) {
    const [custom, setCustom] = useState(null);
    const current = ASPECT_RATIOS.find((r) => r.key === ratio) || null;
    const length = formatDurationPill(duration);
    const label = (current || length ? `${current?.label || 'Auto'} · ${length || 'Auto'}` : 'Auto') + (quality === 'advanced' ? ' · Avancé' : '');
    const Icon = current?.icon || RectangleHorizontal;
    const preset = !duration || DURATION_PRESETS.some((p) => p.seconds === duration);
    const applyCustom = (e) => {
        e.preventDefault();
        e.stopPropagation();
        const seconds = parseInt(custom, 10);
        if (seconds >= 5 && seconds <= 600) {
            onDuration(seconds);
            setCustom(null);
        }
    };
    const said = `Format ${current?.label || 'automatique'}, durée ${length || 'automatique'}, qualité ${quality === 'advanced' ? 'Avancé' : 'Standard'}`;
    return (
        <DropdownMenu onOpenChange={(o) => !o && setCustom(null)}>
            <Tooltip label={said} side="top">
                <DropdownMenuTrigger className={COMPOSER_TRIGGER} aria-label={said} data-testid="composer-film-format">
                    <Icon className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />
                    <span className="whitespace-nowrap tabular-nums">{label}</span>
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" side={side} className="w-72" data-testid="composer-film-format-menu">
                <DropdownMenuLabel>Format</DropdownMenuLabel>
                {[...ASPECT_RATIOS, { key: null, label: 'Automatique', hint: '', icon: Sparkles }].map((r) => (
                    <DropdownMenuItem key={r.label} onSelect={(e) => { e.preventDefault(); onRatio(r.key); }} className="gap-2.5 whitespace-nowrap" data-testid={`aspect-ratio-${r.key || 'auto'}`}>
                        <r.icon className="size-4 shrink-0 text-[var(--ds-text-secondary)]" />
                        <span className="flex flex-1 items-baseline gap-2">
                            <span className={cn('tabular-nums text-[var(--ds-text-primary)]', r.key && 'w-8')}>{r.label}</span>
                            <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{r.hint}</span>
                        </span>
                        {(ratio || null) === r.key && <Check className="size-4 shrink-0 text-[var(--ds-brand)]" />}
                    </DropdownMenuItem>
                ))}
                <DropdownMenuSeparator />
                <DropdownMenuLabel>Durée</DropdownMenuLabel>
                <div className="flex flex-wrap gap-1 px-1 pb-1">
                    {[{ seconds: null, label: 'Auto' }, ...DURATION_PRESETS, { seconds: 'custom', label: preset ? 'Autre…' : length }].map((p) => {
                        const on = p.seconds === 'custom' ? !preset : (duration || null) === p.seconds;
                        return (
                            <DropdownMenuItem
                                key={p.label}
                                onSelect={(e) => {
                                    e.preventDefault();
                                    if (p.seconds === 'custom') {
                                        setCustom(String(duration || 45));
                                    } else {
                                        onDuration(p.seconds);
                                        setCustom(null);
                                    }
                                }}
                                aria-current={on || undefined}
                                className={cn('h-8 px-2.5 tabular-nums', on && 'bg-[var(--ds-fill-nav-active)] font-medium text-[var(--ds-text-primary)]')}
                                data-testid={`duration-${p.seconds || 'auto'}`}
                            >
                                {p.label}
                            </DropdownMenuItem>
                        );
                    })}
                </div>
                {custom !== null && (
                    <div className="flex items-center gap-1.5 px-1 pb-1">
                        <Input
                            inputMode="numeric"
                            autoFocus
                            value={custom}
                            onChange={(e) => setCustom(e.target.value.replace(/\D/g, '').slice(0, 3))}
                            onKeyDown={(e) => {
                                e.stopPropagation();
                                if (e.key === 'Enter') {
                                    applyCustom(e);
                                }
                            }}
                            aria-label="Durée en secondes, de 5 à 600"
                            className="h-8 w-20 px-2 text-sm tabular-nums"
                        />
                        <span className="flex-1 text-xs text-[var(--ds-text-muted)]">secondes</span>
                        <Button type="button" size="xs" onClick={applyCustom} data-testid="duration-custom-apply">OK</Button>
                    </div>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuLabel>Qualité</DropdownMenuLabel>
                {FILM_QUALITIES.map((q) => (
                    <DropdownMenuItem key={q.key} onSelect={(e) => { e.preventDefault(); onQuality(q.key); }} className="h-auto gap-2.5 py-1.5" data-testid={`film-quality-${q.key}`}>
                        <span className="grid flex-1">
                            <span className="text-[var(--ds-text-primary)]">{q.label}</span>
                            <span className="text-xs text-[var(--ds-text-muted)]">{q.hint}</span>
                        </span>
                        {quality === q.key && <Check className="size-4 shrink-0 text-[var(--ds-brand)]" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** What waits for the creator today, three lines at most, each with its action. */
function HomeBrief({ workspace, currentThreadId }) {
    const navigate = useNavigate();
    const { threads, work } = useConversations();
    const base = `/api/workspaces/${workspace.id}`;
    const questions = useResource(() => api('GET', `${base}/questions`), `home-questions-${workspace.id}`).data?.data;
    const tracking = useResource(() => api('GET', `${base}/tracking`), `home-tracking-${workspace.id}`).data?.data;

    // First what waits for the creator, then what is ready to watch.
    const waiting = work.find((w) => w.group === 'you');
    const ready = work.find((w) => w.group === 'ready');
    const open = (w) => ({ action: w.action, to: `/app/chat/${w.id}`, state: w.canvas ? { canvas: w.canvas } : null });
    const late = new Set((tracking?.rows || []).filter((r) => r.overdue).map((r) => r.user)).size;
    const last = threads.find((t) => t.id !== currentThreadId && t.title && ![waiting?.id, ready?.id].includes(t.id));
    const lines = [
        waiting && { key: 'waiting', icon: Clock, text: `${waiting.title} : à vous de jouer`, ...open(waiting) },
        ready && { key: 'film', icon: Film, text: `« ${ready.title} » est prête`, ...open(ready) },
        questions?.length > 0 && { key: 'questions', icon: MessageSquare, text: questions.length > 1 ? `${questions.length} questions d’apprenants` : 'Une question d’apprenant', action: 'Répondre', to: '/app/questions' },
        late > 0 && { key: 'late', icon: Clock, text: late > 1 ? `${late} personnes en retard` : 'Une personne en retard', action: 'Voir qui', to: '/app/tracking' },
        last && { key: 'last', icon: MessageSquare, text: last.title, action: 'Reprendre', to: `/app/chat/${last.id}` },
    ].filter(Boolean).slice(0, 3);
    if (lines.length === 0) {
        return null;
    }
    return (
        <ul className="motion-fade mt-8 divide-y divide-[var(--ds-border-divider)] rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-card-flat)]" aria-label="Aujourd’hui" data-testid="home-brief">
            {lines.map((line) => (
                <li key={line.key} className="flex items-center gap-3 py-2 pr-2 pl-3.5">
                    <line.icon stroke={1.5} className="size-[18px] shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                    <span className="min-w-0 flex-1 truncate text-sm text-[var(--ds-text-primary)]">{line.text}</span>
                    <Button variant="ghost" size="sm" onClick={() => navigate(line.to, { state: line.state })}>{line.action}</Button>
                </li>
            ))}
        </ul>
    );
}

/** An empty thread: a greeting, the composer, subjects to start from, and what waits today. */
function ArcadeChatHome({ user, workspace, currentThreadId, composer, onPickPill }) {
    const { role } = useSession();
    const firstName = user?.first_name || (user?.name ? String(user.name).split(' ')[0] : '');
    return (
        <div className="@container chat-scroll min-h-0 flex-1 overflow-x-hidden overflow-y-auto" data-testid="chat-home-arcade">
            <section className={cn(CHAT_COLUMN, 'pt-[clamp(20px,14vh,150px)] pb-10')}>
                <div className="mb-6 text-center">
                    <h1
                        className="font-serif text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)] @[640px]:text-[32px]"
                        data-testid="chat-home-greeting"
                    >
                        {firstName ? `Bonjour ${firstName},` : 'Bonjour,'}
                    </h1>
                    <p className="mt-1 font-serif text-[20px] font-normal leading-snug tracking-[-0.015em] text-[var(--ds-text-muted)] @[640px]:text-[24px]">
                        Que créons-nous aujourd&apos;hui ?
                    </p>
                </div>

                <div>{composer}</div>

                <div className="mt-3.5 flex flex-wrap items-center justify-center gap-1.5" data-testid="arcade-quick-pills">
                    {ARCADE_USE_CASE_PILLS().map((pill) => (
                        <button
                            key={pill.id}
                            type="button"
                            data-testid={`arcade-pill-${pill.id}`}
                            onClick={() => onPickPill(pill)}
                            className="inline-flex hit h-8 items-center whitespace-nowrap rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors duration-150 hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                        >
                            {pill.label}
                        </button>
                    ))}
                </div>
                {workspace?.id && <HomeBrief workspace={workspace} currentThreadId={currentThreadId} />}
                {workspace?.id && <FirstSteps workspace={workspace} user={user} role={role} />}
            </section>
        </div>
    );
}

export function Composer({ text, setText, onSend, onStop, running = false, sending = false, models, model, effort, setModel, creationMode, setCreationMode, executionTarget = 'workstation', setExecutionTarget = null, aspectRatio = null, setAspectRatio = null, targetDurationS = null, setTargetDurationS = null, filmQuality = 'standard', setFilmQuality = null, selectedTemplate = null, onSelectTemplate = null, workspace, conversationId = null, files = [], onFiles, onVideoUrlImported = null, onRemoveFile, onZoomFile, onEditLast, onPause = null, stopping = false, runHint = null, folder = null, onVoice, planLink = false, quote = '', onClearQuote = null, placeholderOverride = null, textareaRef = null, menuSide = 'top' }) {
    const innerArea = useRef(null);
    const area = textareaRef || innerArea;
    const picker = useRef(null);
    const navigate = useNavigate();
    const [plus, setPlus] = useState(false);
    const [kbOpen, setKbOpen] = useState(false);
    const [videoUrlOpen, setVideoUrlOpen] = useState(false);
    const [chromeCaptureOpen, setChromeCaptureOpen] = useState(false);
    const [active, setActive] = useState(-1);
    const [localTemplate, setLocalTemplate] = useState(null);
    const [cloudInfo, setCloudInfo] = useState(null);
    const activeTemplate = onSelectTemplate ? selectedTemplate : localTemplate;
    const setActiveTemplate = onSelectTemplate || setLocalTemplate;
    const activeModeObj = creationMode ? CREATION_MODES().find((m) => m.key === creationMode) : null;
    const [kitOpen, setKitOpen] = useState(false);
    const videoFormat = usesVideoFormat(creationMode) && setAspectRatio && setTargetDurationS;
    const showExecutionTarget = creationMode === 'tutorial' && Boolean(setExecutionTarget);
    const cloudTargetSelected = showExecutionTarget && executionTarget === 'cloud';

    useEffect(() => {
        if (!cloudTargetSelected || !workspace?.id) return;
        let alive = true;
        api('GET', `/api/workspaces/${workspace.id}/cloud-sessions`)
            .then((res) => {
                if (!alive) return;
                const list = Array.isArray(res?.data) ? res.data : [];
                setCloudInfo({
                    activeCount: list.filter((s) => s.status === 'active').length,
                    quota: res?.quota || null,
                });
            })
            .catch(() => {
                if (alive) setCloudInfo({ activeCount: 0, quota: null });
            });
        return () => { alive = false; };
    }, [cloudTargetSelected, workspace?.id]);

    const modeItems = setCreationMode ? CREATION_MODES().map((m) => ({
        key: `mode-${m.key}`,
        label: m.label,
        selected: creationMode === m.key,
        icon: m.icon,
        action: 'mode',
        modeKey: m.key,
    })) : [];
    const items = plus
            ? [
                { key: 'files', label: 'Fichiers et images', hint: 'PDF, Office, images, vidéo', icon: Paperclip, action: 'files' },
                { key: 'chrome-capture', label: __('Record a Chrome tab'), hint: 'Capture 60 ips · montage IA', icon: Monitor, action: 'chrome-capture' },
                ...(workspace?.id && conversationId ? [{ key: 'video-url', label: __('Import a video from a link'), hint: 'YouTube, Loom, Vimeo, MP4', icon: Link2, action: 'video-url' }] : []),
                ...(workspace?.id ? [{ key: 'knowledge', label: 'Base de connaissances', hint: 'Procédures et documents internes', icon: BookOpen, action: 'knowledge' }] : []),
                ...(workspace?.id ? [{ key: 'brand-kit', label: 'Brand Kit', hint: 'Charte, couleurs, polices, voix', icon: Palette, action: 'brand-kit' }] : []),
                { key: 'inspiration', label: __('Explore inspiration'), hint: 'Styles de film et exemples', icon: Lightbulb, action: 'inspiration' },
                ...(modeItems.length > 0 ? [{ section: __('Creation mode') }, ...modeItems] : []),
            ]
            : [];
    const choosable = items.map((item, index) => (item.section ? -1 : index)).filter((i) => i >= 0);
    const open = items.length > 1;

    useEffect(() => {
        setActive(open ? choosable[0] ?? -1 : -1);
    }, [open, plus]); // eslint-disable-line react-hooks/exhaustive-deps

    const { hasFeature: sessionHasFeature } = useSession() || {};
    const canUse = (key) => (typeof sessionHasFeature === 'function' ? sessionHasFeature(key) : true);

    const choose = (item) => {
        setPlus(false);
        if (item.action === 'files') {
            picker.current?.click();
        } else if (item.action === 'chrome-capture') {
            if (!canUse('chrome_capture')) {
                toast.error(__('Direct Chrome capture is not included in your current plan.'));
                return;
            }
            setChromeCaptureOpen(true);
        } else if (item.action === 'video-url') {
            if (!canUse('chrome_capture')) {
                toast.error(__('Video URL import is not included in your current plan.'));
                return;
            }
            setVideoUrlOpen(true);
        } else if (item.action === 'knowledge') {
            if (!canUse('knowledge_base')) {
                toast.error(__('Knowledge Base is not included in your current plan.'));
                return;
            }
            setKbOpen(true);
        } else if (item.action === 'brand-kit') {
            setKitOpen(true);
        } else if (item.action === 'inspiration') {
            navigate('/app/inspiration');
        } else if (item.action === 'mode') {
            setCreationMode?.(creationMode === item.modeKey ? null : item.modeKey);
            area.current?.focus();
        }
    };

    // Esc closes the menu wherever the focus is, and nothing else.
    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                setPlus(false);
            }
        };
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, [open]);

    const uploading = files.some((f) => f.uploading);
    const hasContent = text.trim() !== '' || files.length > 0;
    const ready = hasContent && !sending && !uploading;
    const showModeChip = Boolean(activeModeObj) && !activeTemplate;
    const showCloudGuide = cloudTargetSelected && cloudInfo !== null && cloudInfo.activeCount === 0;
    const hasTopTray = Boolean(activeTemplate) || showCloudGuide || files.length > 0;

    return (
        <>
        <ChatComposer
            textareaRef={area}
            text={text}
            setText={(value) => { setText(value); setPlus(false); }}
            onSend={onSend}
            onStop={onStop}
            onVoice={onVoice}
            running={running}
            sending={sending}
            canSend={ready}
            onPause={onPause}
            stopping={stopping}
            runHint={runHint}
            quote={quote}
            onClearQuote={onClearQuote}
            ariaLabel={__('Your message')}
            placeholder={running ? 'Précisez, corrigez : l’agent vous lit en travaillant…' : activeModeObj?.placeholder || placeholderOverride || 'Décrivez ce que vous voulez créer…'}
            onBlur={() => setTimeout(() => setPlus(false), 150)}
            onDropFiles={onFiles}
            onPaste={(e) => {
                if (e.clipboardData.files.length > 0) {
                    e.preventDefault();
                    onFiles([...e.clipboardData.files]);
                }
            }}
            onKeyDownExtra={(e) => {
                if (!open && e.key === 'ArrowUp' && text === '' && !running && onEditLast) {
                    e.preventDefault();
                    onEditLast();
                    return true;
                }
                if (open && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                    e.preventDefault();
                    const at = choosable.indexOf(active);
                    const next = e.key === 'ArrowDown' ? (at + 1) % choosable.length : (at - 1 + choosable.length) % choosable.length;
                    setActive(choosable[next]);
                    return true;
                }
                if (open && e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing && items[active]) {
                    e.preventDefault();
                    choose(items[active]);
                    return true;
                }
                return false;
            }}
            topTray={hasTopTray ? (
                <div className="grid gap-2.5 px-3.5 pt-3 pb-1" data-testid="composer-files-tray">
                    {activeTemplate && (
                        <div className="flex flex-wrap items-center gap-2" data-testid="composer-template-bar">
                            <div
                                className="inline-flex h-10 max-w-[260px] items-center gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] pl-1.5 pr-1 text-xs font-medium text-[var(--ds-text-primary)]"
                                data-testid="composer-selected-template"
                            >
                                {activeTemplate.thumbnail && (
                                    <img
                                        src={activeTemplate.thumbnail}
                                        alt=""
                                        className="size-7 shrink-0 rounded-md border border-[var(--ds-border-tile)] object-cover"
                                    />
                                )}
                                <span className="truncate">{activeTemplate.title || activeTemplate.label}</span>
                                <span className="h-4 w-px shrink-0 bg-[var(--ds-border-divider)]" aria-hidden />
                                <Box className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                <button
                                    type="button"
                                    aria-label="Retirer ce modèle"
                                    onClick={() => setActiveTemplate(null)}
                                    data-testid="composer-clear-template"
                                    className="grid hit size-6 shrink-0 place-items-center rounded-md text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                            <button
                                type="button"
                                onClick={() => picker.current?.click()}
                                data-testid="composer-add-recording"
                                className="inline-flex hit h-10 items-center gap-2 rounded-lg border border-dashed border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-3 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-border-strong)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <span>Ajouter un média</span>
                                <span className="h-4 w-px bg-[var(--ds-border-divider)]" aria-hidden />
                                <Plus className="size-3.5" aria-hidden />
                            </button>
                        </div>
                    )}
                    {showCloudGuide && (
                        <div
                            className="flex min-w-0 flex-col gap-2 rounded-lg border border-[var(--ds-brand)]/25 bg-[var(--ds-fill-ghost-hover)]/70 px-3 py-2 text-xs text-[var(--ds-text-secondary)] sm:flex-row sm:items-center sm:justify-between"
                            data-testid="composer-cloud-guide"
                        >
                            <div className="flex min-w-0 flex-1 items-start gap-2">
                                <Cloud className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                <span className="min-w-0 leading-relaxed">
                                    {__('No cloud web session connected yet. Connect a site once to record without installing anything.')}
                                </span>
                            </div>
                            <Link
                                to="/app/workstations"
                                className={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'shrink-0 self-start sm:self-auto')}
                            >
                                {__('Connect a website')}
                            </Link>
                        </div>
                    )}
                    {files.length > 0 && (
                        <div className="flex flex-wrap items-stretch gap-2.5">
                            {files.map((f) => <FileChip key={f.key} file={f} onRemove={() => onRemoveFile(f.key)} onZoom={onZoomFile} />)}
                        </div>
                    )}
                </div>
            ) : null}
            leftActions={(
                <>
                    <input ref={picker} type="file" multiple hidden onChange={(e) => { onFiles([...e.target.files]); e.target.value = ''; }} />
                    <IconButton
                        size="sm"
                        label={plus ? __('Close') : __('Add')}
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => { setPlus((now) => !now); area.current?.focus(); }}
                        aria-expanded={plus}
                    >
                        <Plus className={cn('transition-transform duration-150', plus && 'rotate-45')} />
                    </IconButton>
                    {showModeChip && (
                        <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                            <span className="inline-flex h-7 items-center gap-1.5 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] pl-2.5 pr-1 text-xs font-medium text-[var(--ds-text-primary)]">
                                <activeModeObj.icon className="size-3.5 text-[var(--ds-text-secondary)]" aria-hidden />
                                <span>{activeModeObj.label}</span>
                                <button
                                    type="button"
                                    aria-label="Retirer le mode"
                                    onClick={() => setCreationMode?.(null)}
                                    className="grid hit size-5 place-items-center rounded-sm text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X className="size-3" />
                                </button>
                            </span>
                            {cloudTargetSelected && cloudInfo?.quota?.discovery_mode && (
                                <Badge
                                    variant={(cloudInfo.quota.remaining ?? 0) === 0 ? 'warning' : 'outline'}
                                    data-testid="composer-cloud-trial-badge"
                                >
                                    {__('Free trial: :remaining/:limit captures left', {
                                        remaining: cloudInfo.quota.remaining ?? 0,
                                        limit: cloudInfo.quota.monthly_limit ?? 5,
                                    })}
                                </Badge>
                            )}
                        </div>
                    )}
                    {workspace?.id && <BrandKitDotPicker workspace={workspace} side={menuSide} open={kitOpen} onOpenChange={setKitOpen} />}
                    {showExecutionTarget && <ExecutionTargetPicker value={executionTarget} onChange={setExecutionTarget} side={menuSide} />}
                    {videoFormat && <FilmFormatPicker ratio={aspectRatio} onRatio={setAspectRatio} duration={targetDurationS} onDuration={setTargetDurationS} quality={filmQuality} onQuality={setFilmQuality} side={menuSide} />}
                    {folder}
                </>
            )}
            rightActions={(
                <>
                    {planLink
                        ? <Link to={PLANS} className={badgeLink} data-testid="composer-choose-plan">{__('Choose a plan')}</Link>
                        : <ModelPicker models={models} value={model} effort={effort} onChange={setModel} side={menuSide} />}
                    <ChatDictation
                        size="sm"
                        endpoint={`/api/workspaces/${workspace.id}/conversations/transcriptions`}
                        liveSessionEndpoint={`/api/workspaces/${workspace.id}/dictation/session`}
                        value={text}
                        onChange={setText}
                    />
                </>
            )}
            panel={open ? <ChatComposerPanel items={items} active={active} onChoose={choose} onHover={setActive} /> : null}
        />
        {workspace?.id && (
            <KnowledgeBasePickerDialog
                open={kbOpen}
                onOpenChange={setKbOpen}
                workspace={workspace}
                onAttachFiles={(list) => onFiles?.(list)}
            />
        )}
        {workspace?.id && conversationId && (
            <VideoUrlImportDialog
                open={videoUrlOpen}
                onOpenChange={setVideoUrlOpen}
                workspace={workspace}
                conversationId={conversationId}
                onImported={(data) => onVideoUrlImported?.(data)}
            />
        )}
        <ChromeTabCaptureDialog
            open={chromeCaptureOpen}
            onOpenChange={setChromeCaptureOpen}
            onRecorded={(file, autoPrompt) => {
                onFiles?.([file]);
                if (autoPrompt && !text.trim()) {
                    setText(autoPrompt);
                }
            }}
        />
        </>
    );
}

/** The last work of the agent did not go to its end: how it stands, and the way on. What is done is not done again. */
function WorkEnd({ work, onResume, models, creditsBack, agentStopped }) {
    const spent = work.status === 'budget' && !creditsBack;
    if (work.status === 'failed' || spent) {
        return (
            <ChatErrorBanner
                className="mt-3"
                message={spent ? 'Les crédits se sont épuisés pendant ce travail. Ce qui est fait est gardé.' : work.problem || 'Une erreur a arrêté le travail. Ce qui est fait est gardé.'}
                onRetry={() => onResume()}
                retryModels={models}
                onRetryWithModel={onResume}
                disabled={Boolean(agentStopped)}
                creditsBack={creditsBack}
            />
        );
    }
    const budget = work.status === 'budget';
    const said = budget ? `Limite de ce travail atteinte${work.credits ? ` : ${creditsText(work.credits)}` : ''}`
        : work.status === 'paused' ? 'En pause' : STOPPED_BY[work.by] || 'Arrêtée par vous';
    return (
        <DuetSystemNotice testId="work-end" className="mt-3">
            <span role="status">{said}</span>
            {/* Under the emergency stop nothing goes on: the banner of the composer says it. */}
            {!agentStopped && (
                <Button type="button" variant="secondary" size="xs" onClick={() => onResume()} data-testid="work-resume">
                    <Play stroke={1.5} aria-hidden="true" />{budget ? 'Continuer' : 'Reprendre'}
                </Button>
            )}
        </DuetSystemNotice>
    );
}

const STOPPED_BY = { company: 'Arrêtée par votre entreprise', platform: 'Arrêtée par la plateforme' };

/** One thread: what it showed, then its events, live while Claude answers. */
const STARTER_INTENTS = [
    {
        icon: Film,
        title: 'Créer une vidéo animée ou IA',
        hint: 'Motion design, schémas 3D ou plans réalistes avec voix off',
        prompt: 'Je veux créer une vidéo de formation professionnelle et engageante sur : ',
    },
    {
        icon: FileVideo,
        title: 'Filmer un logiciel pas à pas',
        hint: 'L\'agent explore, propose le scénario puis filme votre outil',
        prompt: 'Fais-moi un tutoriel vidéo sur notre logiciel pour montrer comment ',
    },
    {
        icon: GraduationCap,
        title: 'Bâtir une formation complète',
        hint: 'Programme structuré, quiz, fiches et leçons à produire',
        prompt: 'Construis le programme complet d\'une formation destinée à nos équipes sur : ',
    },
    {
        icon: Building2,
        title: 'Piloter mon entreprise',
        hint: 'Équipes, suivi des retards, apparence, certificats, annonces…',
        prompt: 'Fais-moi un point sur nos équipes, nos formations en cours et les apprenants en retard.',
    },
];

function readTargetLesson(id) {
    try {
        const raw = sessionStorage.getItem(`chat-target-lesson:${id}`);
        return raw ? JSON.parse(raw) : null;
    } catch {
        return null;
    }
}

function saveTargetLesson(id, target) {
    try {
        if (target) {
            sessionStorage.setItem(`chat-target-lesson:${id}`, JSON.stringify(target));
        } else {
            sessionStorage.removeItem(`chat-target-lesson:${id}`);
        }
    } catch { /* ignore */ }
}

function Thread({ workspace, user, id, thread, title, canvas, canvasVideoOpen, onCanvas, onRequest, tick, request, onLive, onOpen: openCanvas, onAddToCourse, agentRef = null }) {
    const { reload, openMemory, heardOf, lastEvent, agentStopped, reloadWork } = useConversations();
    const location = useLocation();
    const navigate = useNavigate();
    const path = `/api/workspaces/${workspace.id}/conversations/${id}`;
    const [messages, setMessages] = useState(null);
    const [running, setRunning] = useState(false);
    // How the latest work of the agent stands ({ status, problem }): stopped, paused or failed, it can go on from there.
    const [work, setWork] = useState(null);
    const [reconnecting, setReconnecting] = useState(false);
    const [error, setError] = useState(null);
    const [editingId, setEditingId] = useState(null);
    const [zoomFile, setZoomFile] = useState(null);
    // A template or a former request arrives written in the composer; otherwise restore persisted draft.
    const [text, setText] = useState(() => readDraft(id) || location.state?.draft || '');
    const [quote, setQuote] = useState('');
    const [sending, setSending] = useState(false);
    // The message on its way: shown at once, and kept with the draft until the server has it.
    const [outgoing, setOutgoing] = useState(null);
    const [stopping, setStopping] = useState(false);
    const [pausing, setPausing] = useState(false);
    const [escArmed, setEscArmed] = useState(false);
    const credit = user?.credits_status;
    const noPlan = credit?.state === 'no_subscription';
    const { role } = useSession();
    const owner = role === 'owner';
    const models = useModels(workspace, !noPlan);
    // Asked without a plan: the request stays in the thread and leaves by itself once the plan is there.
    const [awaiting, setAwaiting] = useState(() => readPlanRequest(id));
    const planTried = useRef(false);
    const [model, setModel] = useState(DEFAULT_MODEL);
    const [effort, setEffort] = useState(null);
    const [creationMode, setCreationMode] = useState(() => location.state?.creationMode || null);
    const [executionTarget, setExecutionTarget] = useState(() => location.state?.executionTarget || 'workstation');
    const [aspectRatio, setAspectRatio] = useState(() => location.state?.aspectRatio || null);
    const [targetDurationS, setTargetDurationS] = useState(() => location.state?.durationS || null);
    const [filmQuality, setFilmQuality] = useState('standard');
    const [selectedTemplate, setSelectedTemplate] = useState(() => location.state?.template || null);
    const [targetLesson, setTargetLesson] = useState(() => location.state?.targetLesson || readTargetLesson(id));
    const [placingTarget, setPlacingTarget] = useState(false);
    const [files, setFiles] = useState(() => (Array.isArray(location.state?.initialFiles)
        ? location.state.initialFiles
            .filter((f) => f && f.id)
            .map((f, idx) => ({ ...f, key: `init-${f.id}-${idx}`, uploading: false }))
        : []));
    const [videoJobs, setVideoJobs] = useState([]);
    // A tool that ran (a click on a card included) changed the request: the bar reads it at once.
    const [ran, setRan] = useState(0);
    // Persistent app-wide live voice session (survives navigating across pages).
    const voiceSession = useVoice();
    const inCall = Boolean(voiceSession?.active && voiceSession?.owner?.id === id);
    const voiceHere = inCall || Boolean(voiceSession?.needsNotice && voiceSession?.pendingConversationId === id);
    const cursor = useRef(0);
    const source = useRef(null);
    // The last event there was when this page last gave the agent something to read.
    const askedAfter = useRef(-1);
    const viewportRef = useRef(null);
    const composerTextareaRef = useRef(null);
    // The thread was left: an answer of the server that comes after opens no stream, nor the canvas of the next thread.
    const left = useRef(false);
    const onOpen = useCallback((...what) => {
        if (!left.current) {
            openCanvas?.(...what);
        }
    }, [openCanvas]);

    const handleReplyToMessage = useCallback((rawText) => {
        const clean = String(rawText || '').replace(/\s+/g, ' ').trim();
        if (!clean) return;
        setQuote(clean.length > 180 ? `${clean.slice(0, 180).trimEnd()}…` : clean);
        window.requestAnimationFrame(() => composerTextareaRef.current?.focus());
    }, []);

    const textRef = useRef(text);
    textRef.current = text;
    useEffect(() => {
        saveDraft(id, [outgoing?.text, text].filter(Boolean).join('\n\n'));
    }, [id, text, outgoing]);
    const shown = useMemo(() => {
        // The events may bring the message before the answer to its sending does.
        const sent = outgoing && messages?.some((m) => m.key === outgoing.id);
        const last = (!sent && outgoing) || (awaiting && { id: 'awaiting-plan', role: 'user', status: 'complete', tool_calls: [], ...awaiting, awaiting: true });
        return last && messages ? [...messages, last] : messages;
    }, [messages, outgoing, awaiting]);

    // First message: the composer glides from the middle to the bottom, the bubble leaves from what was typed.
    const flight = useRef(null);
    const started = shown?.length > 0;
    useLayoutEffect(() => {
        const from = flight.current;
        const field = composerTextareaRef.current;
        flight.current = null;
        if (!started || !from || !field) {
            return;
        }
        const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const move = { duration: calm ? 140 : 420, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' };
        const fly = (el, dx, dy) => el?.animate(calm ? { opacity: [0, 1] } : { transform: [`translate(${dx}px, ${dy}px)`, 'none'] }, move);
        const to = field.getBoundingClientRect();
        fly(field.closest('form'), from.left - to.left, from.top - to.top);
        const bubble = [...document.querySelectorAll('[data-testid="user-bubble"]')].at(-1);
        const at = bubble?.getBoundingClientRect();
        // The bubble rises with its message, whose own entrance would add to this one.
        bubble?.closest('.motion-message')?.classList.remove('motion-message');
        fly(bubble, at ? from.left - at.left : 0, at ? from.top - at.top : 0);
    }, [started]);

    useEffect(() => {
        saveTargetLesson(id, targetLesson);
    }, [id, targetLesson]);

    const placeVideoInTargetLesson = useCallback(async (reqId) => {
        if (!targetLesson || !reqId || placingTarget) return;
        setPlacingTarget(true);
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/courses/${targetLesson.courseId}/lessons/${targetLesson.lessonId}`, {
                type: 'tutorial',
                request_id: reqId,
            });
            const cid = targetLesson.courseId;
            const lTitle = targetLesson.lessonTitle;
            setTargetLesson(null);
            toast.success(__('Lesson ":lesson" filled with your video!', { lesson: lTitle }));
            navigate(`/app/courses/${cid}`);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setPlacingTarget(false);
        }
    }, [navigate, placingTarget, targetLesson, workspace.id]);

    const close = () => {
        source.current?.close();
        source.current = null;
        setReconnecting(false);
    };

    const openAnswer = async (message) => {
        try {
            const { data } = await api('POST', `${path}/documents`, { message_id: message.id });
            onOpen?.({ kind: 'document', id: data.id });
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    /** The thread as the server has it now, its events read on from there. The agent found at work is followed. */
    const show = useRef(null);
    show.current = (thread) => {
        close();
        setMessages((now) => fromServer(thread, now || []));
        setWork(thread.work);
        setRunning(thread.running);
        cursor.current = thread.last_event;
        if (thread.running) {
            listen();
        }
    };

    /** The agent has something new to read, and its events come after `after`. A stream already open goes on. */
    const follow = (after) => {
        askedAfter.current = after;
        setRunning(true);
        setWork({ status: 'running' });
        setStopping(false);
        setPausing(false);
        if (!source.current) {
            cursor.current = Math.max(cursor.current, after);
            listen();
        }
    };

    // The request moved: what the platform wrote about it is read again, unless Claude is writing.
    const refresh = useCallback(() => {
        if (source.current) {
            return;
        }
        api('GET', path).then((thread) => {
            // The agent may have begun meanwhile, and its events be ahead.
            if (!source.current && thread.last_event >= cursor.current) {
                show.current(thread);
            }
        }).catch(() => {});
    }, [path]);

    /** What was asked of the agent was refused: under the emergency stop, the page says so as long as it lasts. */
    const refused = (e) => {
        if (e.code === 'agent_stopped') {
            reloadWork();
        }
        return humanError(e);
    };

    /** Reads the events from the last one seen; the browser reconnects by itself with Last-Event-ID. */
    const listen = useCallback(() => {
        close();
        if (left.current) {
            return;
        }
        const events = new EventSource(`${path}/events?after=${cursor.current}`);
        source.current = events;
        let droppedTimer = null;
        // The server ends the stream every few seconds, and the browser comes back by itself. Not back within 4.5 s (the
        // work ended meanwhile, or the server answered with an error, and the browser gives up then): the page says so,
        // and the thread is read again, as many times as it takes.
        const resync = () => {
            if (source.current !== events) {
                return;
            }
            setReconnecting(true);
            api('GET', path).then((fresh) => {
                if (source.current !== events || fresh.last_event < cursor.current) {
                    return;
                }
                show.current(fresh);
                setRan((n) => n + 1);
                if (!fresh.running) {
                    reload();
                }
            }).catch(() => { droppedTimer = setTimeout(resync, 4500); });
        };

        events.onopen = () => {
            setReconnecting(false);
            clearTimeout(droppedTimer);
        };
        events.onerror = () => {
            clearTimeout(droppedTimer);
            droppedTimer = setTimeout(resync, 4500);
        };
        // The agent has nothing left to do in the thread.
        events.addEventListener('idle', (event) => {
            // Something was given to it since the server looked: the browser connects again by itself, and reads on.
            if (JSON.parse(event.data).after <= askedAfter.current) {
                return;
            }
            clearTimeout(droppedTimer);
            setRunning(false);
            close();
            reload();
            // What it cost is known once it is over.
            refresh();
        });

        for (const type of EVENT_TYPES) {
            events.addEventListener(type, (event) => {
                // Native EventSource emits a DOM `error` event with `event.data === undefined` on reconnect: ignore here (handled by onerror).
                if (typeof event.data !== 'string' || event.data === '') {
                    return;
                }
                setReconnecting(false);
                clearTimeout(droppedTimer);
                cursor.current = Math.max(cursor.current, Number(event.lastEventId) || 0);
                let data;
                try {
                    data = JSON.parse(event.data);
                } catch {
                    return;
                }
                // What Claude writes in a tool goes to the canvas, not to the thread.
                if (type === 'tool-input-delta') {
                    onLive?.({ id: data.tool_use_id, name: data.name, input: parsePartial(data.partial) });
                }
                if (type === 'message') {
                    setWork({ status: 'running' });
                } else if (type === 'error') {
                    setWork({ status: 'failed', problem: data.message });
                    if (isCreditsExhaustedCode(data.code)) {
                        announceCreditsExhausted(data.code);
                    }
                } else if (type === 'finish') {
                    setWork((now) => ({ ...now, status: data.status, by: data.by, unseen: true }));
                }
                // The draft stays until the tool has run: the canvas then reads the version it made.
                if (type === 'tool-result' || type === 'finish' || type === 'error') {
                    onLive?.(null);
                }
                // Open the Studio Video Canvas automatically as soon as video generation begins.
                if (type === 'tool-call' && VIDEO_TOOLS.includes(data.name)) {
                    onOpen?.({ kind: 'video', drafting: data.name }, true);
                }
                // What Claude wrote opens in the canvas once its tool ran.
                if (type === 'tool-result') {
                    setRan((n) => n + 1);
                }
                if (type === 'tool-result' && data.status === 'done' && DOCUMENT_TOOLS.includes(data.name) && data.result?.id) {
                    onOpen?.({ kind: 'document', id: data.result.id }, true);
                }
                if (type === 'tool-result' && VIDEO_TOOLS.includes(data.name)) {
                    onOpen?.({ kind: 'video', mediaId: data.result?.video_id || undefined, drafting: null }, true);
                }
                if (type === 'video-job') {
                    setVideoJobs((prev) => {
                        const rest = prev.filter((j) => j.id !== data.id);
                        return [data, ...rest];
                    });
                    if (data.status === 'completed' || data.status === 'failed') {
                        setRan((n) => n + 1);
                    }
                    return;
                }
                if (type === 'note' && typeof data.text === 'string' && data.text.startsWith(VIDEO_READY)) {
                    setRan((n) => n + 1);
                    onOpen?.({ kind: 'video', drafting: null }, true);
                }
                setMessages((current) => applyEvent(current || [], type, data));
                if (type === 'title' || (type === 'tool-result' && data.name === 'open_conversation' && data.status === 'done')) {
                    reload();
                }
            });
        }
    }, [path, reload, refresh, onLive, onOpen, navigate]);

    useEffect(() => {
        let alive = true;
        left.current = false;
        setMessages(null);
        setError(null);
        viewportRef.current?.reset();
        api('GET', path).then((thread) => {
            if (!alive) {
                return;
            }
            show.current(thread);
            setModel(thread.model || DEFAULT_MODEL);
            setEffort(thread.effort || null);
            if (thread.creation_mode) setCreationMode(thread.creation_mode);
            if (thread.execution_target) setExecutionTarget(thread.execution_target);
            if (thread.aspect_ratio) setAspectRatio(thread.aspect_ratio);
            if (thread.target_duration_s) setTargetDurationS(thread.target_duration_s);
            setFilmQuality(thread.film_quality || 'standard');
        }).catch((e) => alive && setError(e));

        api('GET', `${path}/video-jobs`).then((res) => {
            if (alive && Array.isArray(res?.data)) {
                setVideoJobs(res.data);
            }
        }).catch(() => {});

        return () => {
            alive = false;
            left.current = true;
            close();
        };
    }, [path, listen]);

    // What came to the thread without this page (a task at its hour, a reminder, another tab): the shell hears of it.
    useEffect(() => {
        if (heardOf === id && lastEvent > cursor.current) {
            refresh();
        }
    }, [heardOf, lastEvent, id, refresh]);

    // What the agent came to is on screen: neither the bell nor an e-mail has to tell it (AgentAlerts).
    const unseen = !running && Boolean(work?.unseen);
    useEffect(() => {
        if (!unseen) {
            return undefined;
        }
        const seen = () => {
            if (document.visibilityState === 'visible') {
                setWork((now) => now && { ...now, unseen: false });
                api('POST', `${path}/seen`).catch(() => {});
            }
        };
        seen();
        document.addEventListener('visibilitychange', seen);
        return () => document.removeEventListener('visibilitychange', seen);
    }, [unseen, path]);

    // A click made elsewhere, or before the page was read again: what it does ends without the agent being at work.
    const clicked = !running && Boolean(messages?.some((m) => m.tool_calls?.some((c) => c.confirm && c.status === 'running')));
    useEffect(() => {
        if (!clicked) {
            return undefined;
        }
        const timer = setInterval(refresh, 4000);
        return () => clearInterval(timer);
    }, [clicked, refresh]);

    // The balance moved (a recharge): the cards that wait for credit are read again.
    const available = credit?.available;
    const readWith = useRef(available);
    useEffect(() => {
        if (readWith.current !== available) {
            readWith.current = available;
            if (messages?.some((m) => m.tool_calls?.some((c) => c.status === 'pending' && c.credit_estimate))) {
                refresh();
            }
        }
    }, [available, messages, refresh]);

    // Poll active asynchronous video vision jobs every 12s and refresh thread notes + bridged video card when one finishes.
    // A paid dossier may complete before its asset is linked. Keep reading during that hand-off.
    const pendingJob = j => ['queued', 'uploading', 'running'].includes(j.status)
        || (j.status === 'completed' && j.media_status === 'waiting' && Date.now() - Date.parse(j.updated_at) < 300000);
    const hasActiveVideoJob = videoJobs.some(pendingJob);
    useEffect(() => {
        if (!hasActiveVideoJob) return undefined;
        const timer = window.setInterval(async () => {
            try {
                const res = await api('GET', `${path}/video-jobs`);
                const next = Array.isArray(res?.data) ? res.data : [];
                setVideoJobs(next);
                const stillActive = next.some(pendingJob);
                if (!stillActive) {
                    setRan((n) => n + 1);
                    refresh();
                }
            } catch {
                // Retry next tick.
            }
        }, 12000);
        return () => window.clearInterval(timer);
    }, [hasActiveVideoJob, path, refresh]);

    useEffect(() => {
        let active = true;
        const restore = async () => {
            try {
                const [thread, jobs] = await Promise.all([api('GET', path), api('GET', `${path}/video-jobs`)]);
                if (!active || thread.last_event < cursor.current) return;
                setError(null);
                show.current(thread);
                setVideoJobs(jobs.data ?? []);
                setRan((n) => n + 1);
            } catch { /* SSE retries independently. Never replay a paid POST. */ }
        };
        window.addEventListener('online', restore);
        return () => { active = false; window.removeEventListener('online', restore); };
    }, [path]);

    // The message the server may have taken without this page knowing it: sent again, it is the same one.
    const unsure = useRef(null);
    /** Sends one message, whether the agent works or not; answers whether the server took it. */
    /** The model sent is one the plan offers: the picker shows no other. */
    const chosen = () => {
        const offered = models?.find((m) => m.key === model) || models?.find((m) => m.key === DEFAULT_MODEL) || models?.[0];
        return { model: offered?.key, effort: (offered?.efforts.includes(effort) ? effort : offered?.default_effort) || undefined };
    };

    const post = async (value, attached, { videoJobId, settings } = {}) => {
        const asked = settings || { creationMode, executionTarget, aspectRatio, targetDurationS, filmQuality };
        const what = JSON.stringify([value, attached.map((f) => f.id)]);
        const bubble = videoJobId ? null : {
            id: unsure.current?.what === what ? unsure.current.id : `sending-${Date.now()}`, role: 'user', text: value, files: attached, status: 'complete', tool_calls: [], created_at: new Date().toISOString(), sending: true,
        };
        flight.current = messages?.length === 0 ? composerTextareaRef.current?.getBoundingClientRect() : null;
        setSending(true);
        setOutgoing(bubble);
        viewportRef.current?.pin();
        try {
            const sent = await api('POST', `${path}/messages`, videoJobId ? { course_from_video: videoJobId } : {
                text: value,
                ...chosen(),
                creation_mode: asked.creationMode || undefined,
                execution_target: asked.creationMode === 'tutorial' ? asked.executionTarget : undefined,
                aspect_ratio: usesVideoFormat(asked.creationMode) ? asked.aspectRatio ?? null : null,
                target_duration_s: usesVideoFormat(asked.creationMode) ? asked.targetDurationS ?? null : null,
                film_quality: usesVideoFormat(asked.creationMode) ? asked.filmQuality : undefined,
                files: attached.map((f) => f.id),
                timezone: timezone(),
                client_message_id: bubble.id,
            });
            unsure.current = null;
            if (bubble) {
                // The same bubble goes on under its real id: the event of the server finds it there.
                setMessages((now) => (now?.some((m) => m.id === sent.message_id)
                    ? now
                    : [...(now || []), { ...bubble, id: sent.message_id, key: bubble.id, sending: false }]));
                // The page may be closed by now: the draft must not bring back a message already sent.
                saveDraft(id, textRef.current);
            }
            follow(sent.after);
            if (!title) {
                // Its first message names the thread: it enters the list.
                reload();
            }
            return true;
        } catch (e) {
            unsure.current = bubble && { what, id: bubble.id };
            if (e.code === 'subscription_required' && bubble) {
                const kept = { workspace: workspace.id, text: value, files: attached.map(({ preview, ...file }) => file), created_at: bubble.created_at, settings: asked };
                savePlanRequest(id, kept);
                planTried.current = true;
                setAwaiting(kept);
                window.dispatchEvent(new CustomEvent(CREDITS_UPDATED));
                return 'awaiting';
            }
            toast.error(refused(e));
            return false;
        } finally {
            setOutgoing(null);
            setSending(false);
        }
    };

    const send = async (event) => {
        event?.preventDefault();
        const rawValue = text.trim();
        if ((!rawValue && files.length === 0) || sending || files.some((f) => f.uploading)) {
            return;
        }
        const value = quote ? `> ${quote}\n\n${rawValue}`.trim() : rawValue;
        focusComposer(); // The button that was clicked is about to go.
        setQuote('');
        setText('');
        setFiles([]);
        if (awaiting) {
            // Still no plan: what is added joins the request that waits.
            const kept = { ...awaiting, text: [awaiting.text, value].filter(Boolean).join('\n\n'), files: [...awaiting.files, ...files.map(({ preview, ...file }) => file)] };
            savePlanRequest(id, kept);
            setAwaiting(kept);
            return;
        }
        if (await post(value, files)) {
            setSelectedTemplate(null);
            return;
        }
        // Refused: everything comes back, before what was typed meanwhile. At once: a key pressed
        // before the next render would write the old value of the field over it.
        flushSync(() => {
            setText((now) => (now.trim() ? `${rawValue}\n\n${now}` : rawValue));
            setQuote((now) => now || quote);
            setFiles((now) => [...files, ...now]);
        });
    };

    const creditsBack = ['ok', 'low'].includes(credit?.state);
    const videoNow = useVideoProgress(request?.video?.id);
    // What failed and is still failed: its note in the thread, and the canvas, offer to try again. The agent is asked:
    // what costs credits goes through its card, as the first time.
    const failed = videoNow?.state === 'failed' || request?.status === 'failed';
    const failureNote = failed ? messages?.findLast((m) => m.note && noteTone(m.text) === 'error') : null;
    const tryAgain = failed && !videoNow?.asked && !sending ? async () => {
        if (await post(videoNow?.retry || 'La demande a échoué. Relance-la.', []) && request?.video?.id) {
            askedAgain(request.video.id);
        }
    } : null;
    useEffect(() => {
        if (agentRef) {
            agentRef.current = {
                tryAgain,
                quote: (said, file) => {
                    handleReplyToMessage(said);
                    if (file) {
                        addFiles([file]);
                    }
                },
            };
        }
    });

    const takeBack = () => {
        setText((now) => [awaiting.text, now].filter((t) => t?.trim()).join('\n\n'));
        setFiles((now) => [...awaiting.files, ...now]);
        savePlanRequest(id, null);
        setAwaiting(null);
        window.requestAnimationFrame(() => composerTextareaRef.current?.focus());
    };

    // The plan is there: the request that waited for it goes, once. Refused for another reason, it comes back to the composer.
    useEffect(() => {
        if (noPlan) {
            planTried.current = false;
        }
        if (!awaiting || noPlan || planTried.current || !credit || messages === null || models === null || running || sending) {
            return;
        }
        const kept = awaiting;
        planTried.current = true;
        setAwaiting(null);
        post(kept.text, kept.files, { settings: kept.settings }).then((sent) => {
            if (sent !== 'awaiting') {
                savePlanRequest(id, null);
            }
            if (!sent) {
                setText((now) => [kept.text, now].filter((t) => t?.trim()).join('\n\n'));
                setFiles((now) => [...kept.files, ...now]);
            }
        });
    }, [awaiting, noPlan, credit, messages === null, models === null, running, sending]); // eslint-disable-line react-hooks/exhaustive-deps

    const stopSoon = useRef(false);
    useEffect(() => {
        if (running && stopSoon.current) {
            stop();
        }
        stopSoon.current = stopSoon.current && sending;
    }, [running, sending]); // eslint-disable-line react-hooks/exhaustive-deps

    const stop = async () => {
        if (stopping) {
            return;
        }
        focusComposer();
        if (!running) {
            // The message is still leaving: stopped as soon as the server has it.
            stopSoon.current = true;
            return;
        }
        setStopping(true);
        try {
            await api('POST', `${path}/stop`);
        } catch (e) {
            setStopping(false);
            toast.error(humanError(e));
        }
    };

    const pause = async () => {
        setPausing(true);
        try {
            await api('POST', `${path}/pause`);
        } catch (e) {
            setPausing(false);
            toast.error(humanError(e));
        }
    };

    // Esc closes what is open above first; the answer stops at a second press.
    useEffect(() => {
        if (!running) {
            setStopping(false);
            setPausing(false);
            setEscArmed(false);
            return undefined;
        }
        const onKey = (event) => {
            if (event.key !== 'Escape' || event.defaultPrevented || event.repeat || document.querySelector('[role="dialog"], [role="menu"]')
                // From the canvas, Esc closes the canvas.
                || event.target.closest?.('[data-testid="canvas"]')) {
                return;
            }
            if (escArmed) {
                setEscArmed(false);
                stop();
            } else {
                setEscArmed(true);
            }
        };
        const timer = escArmed ? setTimeout(() => setEscArmed(false), 3000) : null;
        window.addEventListener('keydown', onKey);
        return () => {
            clearTimeout(timer);
            window.removeEventListener('keydown', onKey);
        };
    }, [running, escArmed, stopping]); // eslint-disable-line react-hooks/exhaustive-deps

    /** `regenerate` answers the last words again; `resume` goes on from where the work was. Another model may take over. */
    const goAgain = async (how, otherModel = null, otherEffort = null) => {
        try {
            const again = await api('POST', `${path}/${how}`, otherModel ? { model: otherModel, ...(otherEffort ? { effort: otherEffort } : {}) } : {});
            if (otherModel) {
                setModel(otherModel);
                setEffort(otherEffort || null);
            }
            viewportRef.current?.pin();
            follow(again.after);
        } catch (e) {
            toast.error(refused(e));
            refresh();
        }
    };
    const regenerate = (otherModel, otherEffort) => goAgain('regenerate', otherModel, otherEffort);
    const resume = (otherModel, otherEffort) => goAgain('resume', otherModel, otherEffort);

    const editMessage = async (messageId, newText) => {
        setSending(true);
        try {
            const res = await api('PATCH', `${path}/messages/${messageId}`, { text: newText });
            setEditingId(null);
            viewportRef.current?.pin();
            follow(res.after);
        } catch (e) {
            // The box stays open, with what was written in it.
            toast.error(refused(e));
        } finally {
            setSending(false);
        }
    };

    const exportMarkdown = () => {
        if (!messages || messages.length === 0) {
            return;
        }
        exportChatMarkdown(title, messages.map((m) => ({
            role: m.role,
            note: m.note,
            text: m.text,
            files: m.files,
            sources: (m.citations || []).map((c) => ({ label: c.title || c.domain, url: c.url })),
        })));
    };

    const rate = async (message, feedback) => {
        setMessages((now) => now.map((m) => (m.id === message.id ? { ...m, feedback } : m)));
        try {
            await api('PATCH', `${path}/messages/${message.id}`, { feedback });
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    /** Uploads a large file (> 20 MB video or > 95 MB) in 8 MB multipart chunks to S3/MinIO (up to 2 GB). */
    const uploadMultipartFile = async (file, onProgress) => {
        const init = await api('POST', `${path}/files/multipart`, {
            name: file.name,
            size: file.size,
            media_type: file.type || undefined,
        });
        const { token, part_bytes: partBytes, parts_count: partsCount } = init;
        try {
            for (let part = 1; part <= partsCount; part++) {
                const start = (part - 1) * partBytes;
                const chunk = file.slice(start, Math.min(file.size, start + partBytes));
                const res = await fetch(`${path}/files/multipart/${token}/parts/${part}`, {
                    method: 'PUT',
                    credentials: 'same-origin',
                    headers: requestHeaders({ 'Content-Type': 'application/octet-stream' }),
                    body: chunk,
                });
                if (!res.ok) {
                    let err = { code: 'unexpected_error', status: res.status };
                    try { err = { ...(await res.json()), status: res.status }; } catch {}
                    throw err;
                }
                onProgress?.(Math.min(99, Math.round((part / partsCount) * 100)));
            }
            const stored = await api('POST', `${path}/files/multipart/${token}/complete`);
            onProgress?.(100);
            return stored;
        } catch (err) {
            api('DELETE', `${path}/files/multipart/${token}`).catch(() => {});
            throw err;
        }
    };

    /** Each file goes up at once; videos & large files up to 2 GB automatically stream via 8 MB multipart chunks. */
    const addFiles = (list) => {
        for (const file of list.slice(0, 10)) {
            const key = `${file.name}-${file.size}-${Math.random()}`;
            const kind = inferFileKind(file);
            const isVideo = kind === 'video';
            const maxBytes = isVideo ? 2 * 1024 * 1024 * 1024 : 95 * 1024 * 1024;
            if (file.size > maxBytes) {
                toast.error(isVideo
                    ? `${file.name} dépasse la limite de 2 Go.`
                    : __(':name is too large: 95 MB at most.', { name: file.name }));
                continue;
            }
            const preview = kind === 'image' ? URL.createObjectURL(file) : null;
            const useMultipart = isVideo && file.size > 20 * 1024 * 1024;
            setFiles((now) => [...now, { key, name: file.name, kind, mime_type: file.type, size: file.size, preview, previewLines: [], uploading: true, progress: useMultipart ? 0 : null }]);
            readFilePreviewLines(file).then((lines) => {
                if (lines.length > 0) {
                    setFiles((now) => now.map((f) => (f.key === key ? { ...f, previewLines: lines } : f)));
                }
            });
            const task = useMultipart
                ? uploadMultipartFile(file, (pct) => setFiles((now) => now.map((f) => (f.key === key ? { ...f, progress: pct } : f))))
                : (() => {
                    const form = new FormData();
                    form.append('file', file, file.name);
                    return upload(`${path}/files`, form);
                })();
            task
                .then((stored) => setFiles((now) => now.map((f) => (f.key === key ? { ...stored, key, preview, previewLines: f.previewLines } : f))))
                .catch((e) => {
                    if (preview) URL.revokeObjectURL(preview);
                    setFiles((now) => now.filter((f) => f.key !== key));
                    toast.error(humanError(e));
                });
        }
    };

    const decide = async (call, decision, extra = {}) => {
        try {
            const answer = await api('POST', `${path}/tool-calls/${call.tool_call_id}`, { decision, ...extra });
            if (decision === 'confirm' && call.name === 'mount_video') {
                setRan((n) => n + 1);
                onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: null });
            }
            setMessages((now) => applyEvent(now, 'tool-result', answer.tool_call));
            setRan((n) => n + 1);
            if (answer.answering) {
                follow(answer.after);
                return null;
            }
            // No turn of Claude: a card of the voice, or one of several. The voice mode tells GPT.
            voiceSession?.notifyDecided(answer.tool_call);
            return null;
        } catch (e) {
            // Decided elsewhere (another tab): the thread is read again and shows what was decided.
            if (e.code === 'tool_call_decided') {
                toast(__('This action was already decided.'));
                refresh();
                return null;
            }
            return refused(e);
        }
    };

    // During a call the voice, which does not read the thread, is told what the agent is doing, then what it came to.
    const agentDoing = inCall && running && messages
        ? (isBusy(messages) ? doingNow(messages.findLast((m) => m.role === 'assistant' && !m.note), toolLabel) : 'Réflexion en cours…')
        : null;
    useEffect(() => {
        if (!agentDoing) {
            return undefined;
        }
        const settled = setTimeout(() => voiceSession.followAgent(agentDoing), 1500);
        return () => clearTimeout(settled);
    }, [agentDoing]); // eslint-disable-line react-hooks/exhaustive-deps
    useEffect(() => {
        if (inCall && messages && !running) {
            voiceSession.hearAgent(messages, work);
        }
    }, [messages, running, inCall]); // eslint-disable-line react-hooks/exhaustive-deps

    // Bridge persistent VoiceProvider events into this mounted thread + Studio Canvas.
    // Throttle sidebar reload to at most once every 15s during live voice calls to avoid request storms.
    const lastVoiceSidebarReload = useRef(0);
    const registerVoiceSink = voiceSession?.registerSink;
    useEffect(() => {
        if (!registerVoiceSink) return undefined;
        return registerVoiceSink(id, {
            onToolStart: (call) => {
                if (VIDEO_TOOLS.includes(call.name)) {
                    onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: call.name }, true);
                }
            },
            onEvent: (type, data) => {
                if (type === 'handed') {
                    follow(data.after);
                    return;
                }
                setMessages((now) => applyEvent(now || [], type, data));
                if (type === 'tool-result' || type === 'confirmation') {
                    setRan((n) => n + 1);
                }
                if (type === 'tool-result' && data.status === 'done' && DOCUMENT_TOOLS.includes(data.name) && data.result?.id) {
                    onOpen?.({ kind: 'document', id: data.result.id }, true);
                }
                if (type === 'tool-result' && data.status === 'done' && data.name === 'update_scenario') {
                    onOpen?.({ kind: 'scenario' }, true);
                }
                if (type === 'tool-result' && VIDEO_TOOLS.includes(data.name)) {
                    onOpen?.({ kind: 'video', mediaId: data.result?.video_id || request?.video?.id || undefined, drafting: null }, true);
                }
                if (type === 'user-message') {
                    const now = Date.now();
                    if (now - lastVoiceSidebarReload.current >= 15000) {
                        lastVoiceSidebarReload.current = now;
                        reload();
                    }
                }
            },
        });
    }, [registerVoiceSink, id, listen, onOpen, reload, request?.video?.id]); // eslint-disable-line react-hooks/exhaustive-deps

    if (error) {
        return <div className="p-6 max-lg:pt-16"><LoadError error={error} retry={() => window.location.reload()} /></div>;
    }
    if (!messages) {
        return <div className="p-6 max-lg:pt-16"><Loading /></div>;
    }

    const targetBanner = targetLesson ? (
        <div
            className="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-[var(--ds-radius-card)] border border-[color-mix(in_srgb,var(--ds-brand)_28%,transparent)] bg-[var(--ds-surface-2)] px-3 py-2 text-xs"
            data-testid="chat-target-lesson-banner"
        >
            <div className="flex min-w-0 items-center gap-2">
                <GraduationCap className="size-4 shrink-0 text-[var(--ds-brand)]" />
                <span className="truncate text-[var(--ds-text-primary)]">
                    <span className="font-semibold">{__('Target lesson:')}</span>{' '}
                    {targetLesson.courseTitle} › {targetLesson.lessonTitle}
                </span>
            </div>
            <div className="flex shrink-0 items-center gap-1.5">
                {request?.id && request?.video?.status === 'ready' && (
                    <Button
                        type="button"
                        size="xs"
                        busy={placingTarget}
                        onClick={() => placeVideoInTargetLesson(request.id)}
                        data-testid="chat-place-in-target-btn"
                    >
                        <Check className="size-3" />{__('Place in lesson')}
                    </Button>
                )}
                <Link
                    to={`/app/courses/${targetLesson.courseId}`}
                    className="inline-flex hit h-6 items-center gap-1 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2 text-[12px] font-medium text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                    data-testid="chat-target-course-link"
                >
                    {__('Open course')}<ArrowUpRight className="size-3" />
                </Link>
                <IconButton
                    size="sm"
                    label={__('Dismiss target lesson')}
                    onClick={() => setTargetLesson(null)}
                >
                    <X className="size-3" />
                </IconButton>
            </div>
        </div>
    ) : null;

    const unfinished = !running && !sending && shown.length > 0 && ['paused', 'stopped', 'failed', 'budget'].includes(work?.status);

    const activeVideoJobs = videoJobs.filter((j) => ['queued', 'uploading', 'running'].includes(j.status));
    const videoJobBanner = activeVideoJobs.length > 0 ? (
        <div className="mb-2 grid gap-2" data-testid="chat-video-vision-banner">
            {activeVideoJobs.map((job) => {
                const modeLabel = job.mode === 'training'
                    ? 'Module de formation'
                    : job.mode === 'reference'
                        ? 'Référence de style'
                        : job.mode === 'qa'
                            ? 'Contrôle qualité'
                            : 'Analyse vidéo';
                const jobSteps = [
                    { icon: Upload, label: 'Envoi' },
                    { icon: Sparkles, label: 'Analyse de la vidéo' },
                    { icon: ListOrdered, label: job.mode === 'qa' ? 'Points relevés' : 'Chapitres & quiz' },
                    { icon: CircleCheck, label: 'Prêt' },
                ];
                const stepIdx = job.status === 'queued' || job.status === 'uploading'
                    ? 0
                    : /chapitre|quiz|guide|synth/i.test(job.progress_label || '')
                        ? 2
                        : 1;
                const progressDetail = job.status === 'uploading' && job.attempts > 1
                    ? `Reprise de l’envoi · essai ${job.attempts}`
                    : (job.progress_label || 'Analyse en cours… Un message apparaîtra dès que le dossier sera prêt.');
                return (
                    <DuetProgressCard
                        key={job.id}
                        compact
                        eyebrow={job.persistent ? `${modeLabel} · Mode persistant` : modeLabel}
                        title={job.attachment_name || 'Analyse vidéo en cours'}
                        steps={jobSteps}
                        activeIndex={stepIdx}
                        description={progressDetail}
                        testId="video-vision-progress-card"
                    />
                );
            })}
        </div>
    ) : null;

    const cardWaits = messages.flatMap((m) => m.tool_calls || []).find((c) => c.confirm && c.status === 'pending')?.name;
    const composer = voiceHere ? (
        <VoiceConsole
            onOpenVideo={() => onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: voiceSession?.activeTool?.name || null })}
            agent={agentDoing && { doing: agentDoing, stopping, stop }}
            cardWaits={cardWaits}
        />
    ) : (
        <div>
            {agentStopped && <AgentStopped by={agentStopped} manager={canManage(role)} className="mb-2" />}
            {targetBanner}
            {videoJobBanner}
            <Composer
                textareaRef={composerTextareaRef}
                menuSide={shown.length > 0 ? 'top' : 'bottom'}
                onVoice={() => voiceSession?.start({ id, path, title: title || __('New conversation'), sessionBody: chosen() })}
                folder={thread?.folder_id ? <FolderPicker workspace={workspace} thread={thread} /> : null}
                text={text}
                setText={setText}
                onSend={send}
                onStop={stop}
                onPause={pausing || stopping ? null : pause}
                stopping={stopping}
                runHint={escArmed ? 'Échap encore pour arrêter' : pausing ? 'Pause à la fin de l’action en cours…' : null}
                running={running}
                sending={sending}
                models={models}
                planLink={noPlan && owner}
                model={model}
                effort={effort}
                setModel={(key, e) => { setModel(key); setEffort(e || null); }}
                creationMode={creationMode}
                setCreationMode={(next) => {
                    const seed = location.state?.draft;
                    if (!next && creationMode === 'capsule' && seed && text.startsWith(seed)) {
                        setText(text.slice(seed.length).trimStart());
                    }
                    setCreationMode(next);
                }}
                executionTarget={executionTarget}
                setExecutionTarget={setExecutionTarget}
                aspectRatio={aspectRatio}
                setAspectRatio={setAspectRatio}
                targetDurationS={targetDurationS}
                setTargetDurationS={setTargetDurationS}
                filmQuality={filmQuality}
                setFilmQuality={setFilmQuality}
                selectedTemplate={selectedTemplate}
                onSelectTemplate={setSelectedTemplate}
                workspace={workspace}
                conversationId={id}
                files={files}
                onFiles={addFiles}
                onVideoUrlImported={(data) => {
                    const imported = data?.file;
                    if (!imported?.id) return;
                    const key = `url-${imported.id}-${Date.now()}`;
                    setFiles((now) => [...now, {
                        key,
                        id: imported.id,
                        name: imported.name,
                        kind: imported.kind,
                        media_type: imported.media_type,
                        size: imported.size,
                        url: imported.url,
                        source: imported.source || data.source,
                        thumbnail_url: imported.thumbnail_url || data.thumbnail_url || null,
                        chapters_count: imported.chapters_count ?? (data.chapters?.length || 0),
                        has_transcript: Boolean(imported.has_transcript ?? data.has_transcript),
                        uploading: false,
                    }]);
                }}
                onRemoveFile={(key) => setFiles((now) => {
                    const target = now.find((f) => f.key === key);
                    if (target?.preview) URL.revokeObjectURL(target.preview);
                    return now.filter((f) => f.key !== key);
                })}
                onZoomFile={setZoomFile}
                quote={quote}
                onClearQuote={() => setQuote('')}
                onEditLast={() => {
                    const lastUser = messages?.findLast((m) => m.role === 'user' && m.text);
                    if (lastUser) setEditingId(lastUser.id);
                }}
            />
        </div>
    );

    const latestDocument = messages.flatMap((message) => message.tool_calls || [])
        .findLast((call) => DOCUMENT_TOOLS.includes(call.name) && call.status === 'done' && call.result?.id);
    const toggleCanvas = () => onCanvas(latestDocument?.result.id);
    // Each document counts once, however many times it was corrected.
    const docCount = new Set(messages.flatMap((m) => (m.tool_calls || [])
        .filter((c) => c.status === 'done' && CANVAS_TOOLS.includes(c.name))
        .map((c) => c.result?.id ?? c.name))).size + (request?.video?.id ? 1 : 0);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {shown.length === 0 ? (
                <ChatHeader
                    compact
                    page
                    left={<><UnfoldSidebar /><span className="flex min-w-0 items-center lg:hidden"><Brand workspace={workspace} /></span></>}
                    right={(
                        <div className="flex items-center gap-0.5">
                            <IconButton size="sm" label="Mémoire de l'entreprise" onClick={openMemory} data-testid="open-memory">
                                <Brain />
                            </IconButton>
                            <div className="relative">
                                <IconButton size="sm" label={canvas ? __('Close the canvas') : __('Open the canvas')} onClick={toggleCanvas} aria-pressed={canvas}>
                                    <PanelRight />
                                </IconButton>
                                {docCount > 0 && !canvas && (
                                    <span className="pointer-events-none absolute top-0.5 right-0.5 grid min-w-4 place-items-center rounded-full bg-[var(--ds-brand)] px-1 text-[12px] font-semibold leading-4 text-[var(--ds-on-brand)] tabular-nums">
                                        {docCount}
                                    </span>
                                )}
                            </div>
                        </div>
                    )}
                />
            ) : (
                <ChatHeader
                    compact
                    page
                    left={(
                        <>
                            <UnfoldSidebar />
                            {thread ? (
                                <ThreadMenu
                                    thread={thread}
                                    trigger={(
                                        <DropdownMenuTrigger className="flex min-w-0 items-center gap-1 rounded-md px-2 py-1 text-base text-[var(--ds-text-primary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]">
                                            <span className="truncate">{title || __('New conversation')}</span>
                                            <ChevronDown className="size-4 shrink-0 text-[var(--ds-text-muted)]" />
                                        </DropdownMenuTrigger>
                                    )}
                                />
                            ) : <p className="min-w-0 truncate px-2 text-base text-[var(--ds-text-primary)]">{title || __('New conversation')}</p>}
                        </>
                    )}
                    right={(
                        <>
                            <IconButton label="Mémoire de l'entreprise" onClick={openMemory} data-testid="open-memory">
                                <Brain />
                            </IconButton>
                            <IconButton label="Exporter la conversation (.md)" onClick={exportMarkdown} data-testid="export-thread">
                                <Download />
                            </IconButton>
                            <div className="relative">
                                <IconButton label={canvas ? __('Close the canvas') : __('Open the canvas')} onClick={toggleCanvas} aria-pressed={canvas}>
                                    <PanelRight />
                                </IconButton>
                                {docCount > 0 && !canvas && (
                                    <span className="pointer-events-none absolute top-1 right-1 grid min-w-4 place-items-center rounded-full bg-[var(--ds-brand)] px-1 text-[12px] font-semibold leading-4 text-[var(--ds-on-brand)] tabular-nums">
                                        {docCount}
                                    </span>
                                )}
                            </div>
                        </>
                    )}
                />
            )}

            {shown.length === 0 ? (
                <ArcadeChatHome
                    user={user}
                    workspace={workspace}
                    currentThreadId={id}
                    composer={composer}
                    onPickPill={(pill) => {
                        setText(pill.prompt);
                        setSelectedTemplate({
                            id: pill.templateId || pill.id,
                            title: pill.label,
                            thumbnail: pill.thumbnail,
                        });
                        if (pill.creationMode) setCreationMode(pill.creationMode);
                    }}
                />
            ) : (
                <ChatThreadViewport
                    viewportRef={viewportRef}
                    scrollKey={shown}
                    composer={composer}
                    onQuote={(quoted) => setQuote(quoted)}
                    statusBanner={(
                        <>
                            {reconnecting && (
                                <div className="mb-1.5 flex items-center justify-center gap-1.5 text-xs text-[var(--ds-yellow)]" role="status" data-testid="sse-reconnecting">
                                    <WifiOff className="size-3.5" />
                                    Reconnexion en cours…
                                </div>
                            )}
                        </>
                    )}
                >
                    {(() => {
                        // How the last turn ended is said once, under the thread, and not again in its messages.
                        const lastTurn = unfinished ? turnStart(shown, shown.length - 1) : shown.length;
                        const busy = running && isBusy(shown);
                        const lastAnswer = shown.findLastIndex((m) => m.role === 'assistant' && !m.note);
                        const visibleMessages = foldSteps(shown
                            .map((m, i) => (i > lastTurn && (m.stopped || m.status === 'failed') ? { ...m, status: 'complete', stopped: false }
                                : busy && i > lastAnswer && m.role === 'user' && !m.sending ? { ...m, unread: true } : m))
                            .filter(hasMessageContent), isCompactActivityMessage);
                        const lastTurnShown = unfinished ? turnStart(visibleMessages, visibleMessages.length - 1) : visibleMessages.length;
                        // Asked, not answered yet: the one sign that it works, where the answer will come.
                        if (running && !busy && (visibleMessages.at(-1)?.role === 'user' || visibleMessages.at(-1)?.note)) {
                            visibleMessages.push(WAITING);
                        }
                        const lastAssistant = messages.findLast((m) => m.role === 'assistant')?.id;
                        const lastFailure = tryAgain && failureNote;
                        const lastVideoReady = messages.findLast((m) => m.note && m.text.startsWith(VIDEO_READY));
                        return visibleMessages.map((message, idx) => {
                            const prev = visibleMessages[idx - 1];
                            const next = visibleMessages[idx + 1];
                            const curMs = message.created_at ? new Date(message.created_at).getTime() : NaN;
                            const prevMs = prev?.created_at ? new Date(prev.created_at).getTime() : NaN;
                            const nextMs = next?.created_at ? new Date(next.created_at).getTime() : NaN;
                            const needsDivider = (aMs, bMs) => !Number.isNaN(bMs) && (
                                Number.isNaN(aMs)
                                || (bMs - aMs) >= 45 * 60 * 1000
                                || new Date(bMs).toDateString() !== new Date(aMs).toDateString()
                            );
                            const showDivider = !Number.isNaN(curMs) && (idx === 0 || needsDivider(prevMs, curMs));
                            const nextHasDivider = Boolean(next && !Number.isNaN(nextMs) && needsDivider(curMs, nextMs));

                            let clusterPos = 'single';
                            if (isAgentBubbleMessage(message)) {
                                const joinsPrev = !showDivider && isAgentBubbleMessage(prev);
                                const joinsNext = !nextHasDivider && isAgentBubbleMessage(next);
                                if (joinsPrev && joinsNext) clusterPos = 'middle';
                                else if (joinsPrev) clusterPos = 'last';
                                else if (joinsNext) clusterPos = 'first';
                            }

                            return (
                                // The answer takes the place of the sign that announced it.
                                <div key={prev?.role === 'user' ? `after-${prev.key || prev.id}` : message.key || message.id} className="min-w-0">
                                    {showDivider && <ChatDateDivider label={formatThreadDateLabel(message.created_at)} />}
                                    <Message
                                        className={showDivider ? '' : messageSpacing(prev, message)}
                                        clusterPos={clusterPos}
                                        message={message}
                                        live={idx === visibleMessages.length - 1 && isCompactActivityMessage(message)}
                                        cost={message.role === 'assistant' && !message.note ? costOf(visibleMessages, idx) : null}
                                        onDecide={decide}
                                        onTryAgain={message === lastFailure ? tryAgain : null}
                                        turnStopped={stoppedTurn(visibleMessages, idx) || (idx > lastTurnShown && work.status !== 'paused')}
                                        onAsk={async (said) => { await post(said, []); return null; }}
                                        creditsBack={creditsBack}
                                        onReply={handleReplyToMessage}
                                        onOpenMemory={openMemory}
                                        running={running}
                                        sending={sending}
                                        models={models}
                                        suspended={Boolean(cardWaits) || (idx > lastTurnShown && work.status === 'paused')}
                                        last={!running && message.id === lastAssistant}
                                        onRegenerate={regenerate}
                                        onRate={rate}
                                        editing={editingId === message.id}
                                        onStartEdit={(m) => setEditingId(m.id)}
                                        onCancelEdit={() => setEditingId(null)}
                                        onSubmitEdit={editMessage}
                                        onZoomFile={setZoomFile}
                                        onOpen={onOpen}
                                        onOpenAnswer={openAnswer}
                                        workspace={workspace}
                                        // One player, under the latest « La vidéo est prête »: the voice-over replaces the filmed video.
                                        video={message === lastVideoReady ? request?.video : null}
                                        // The video of the thread, whatever the message: the card of a montage shows its preview.
                                        threadVideo={request?.video}
                                        canvasVideoOpen={canvasVideoOpen}
                                    />
                                </div>
                            );
                        });
                    })()}
                    {unfinished && <WorkEnd work={work} onResume={resume} models={models} creditsBack={creditsBack} agentStopped={agentStopped} />}
                    {/* Where the film is: one card at the end of the thread, which becomes the player once the film is made. */}
                    <div className="mt-3 flex min-w-0 empty:hidden">
                        <RequestProgress
                            path={path}
                            workspace={workspace}
                            onChange={refresh}
                            onRequest={onRequest}
                            onOpenVideo={(mediaId) => onOpen?.({ kind: 'video', mediaId })}
                            canvasVideoOpen={canvasVideoOpen}
                            tick={tick + ran}
                            noted={Boolean(failureNote)}
                            onRetry={running ? null : tryAgain}
                            creditsBack={creditsBack}
                        />
                    </div>
                    {awaiting && <PlanNeededCard owner={owner} workspace={workspace} onEdit={takeBack} />}
                    {/* No suggestion while a card waits for its click, nor while the video is prepared: the card is the answer. */}
                    {!running && !sending && !unfinished && !['working', 'waiting', 'review', 'failed'].includes(videoNow?.state) && messages.at(-1)?.role === 'assistant' && !messages.some((m) => m.tool_calls?.some((c) => c.confirm && c.status === 'pending')) && (
                        <Suggestions
                            request={request}
                            videoJobs={videoJobs}
                            messages={messages}
                            onPick={(said, jobId) => post(said, [], { videoJobId: jobId })}
                            disabled={sending}
                            targetLesson={targetLesson}
                            onPlaceInTarget={placeVideoInTargetLesson}
                            placingTarget={placingTarget}
                            onAddToCourse={onAddToCourse}
                        />
                    )}
                </ChatThreadViewport>
            )}
            {zoomFile && <ImageView src={zoomFile.url} alt={zoomFile.name} onClose={() => setZoomFile(null)} />}
        </div>
    );
}

/** The canvas while Claude writes a document: the one it corrects once its id is written whole, else a new page. */
function documentWritten(target, id) {
    const whole = typeof id === 'string' && /^[0-9a-f-]{36}$/i.test(id) ? id : null;
    if (target?.kind === 'document' && (whole === null || target.id === whole)) {
        return target;
    }
    return { kind: 'document', id: whole, stamp: Date.now() };
}

const OBJECT_KINDS = ['course', 'webinar'];

export function Chat() {
    const { role, workspace, user } = useSession();
    const { threads, loaded, create, creating } = useConversations();
    const { id } = useParams();
    const location = useLocation();
    const navigate = useNavigate();
    const [target, setTarget] = useState(null);
    const [request, setRequest] = useState(null);
    const [courseDialogTarget, setCourseDialogTarget] = useState(null);
    // A save in the canvas: the progress bar reads the request again at once.
    const [tick, setTick] = useState(0);
    // The scenario Claude is writing, shown in the canvas until its tool runs.
    const [live, setLive] = useState(null);
    const opened = useRef(null);
    const allowed = canSeeTeams(role);

    useEffect(() => {
        setRequest(null);
        setLive(null);
        setTarget(null);
    }, [id]);

    // From the search: the thread opens on the document chosen there.
    const askedDocument = location.state?.open;
    useEffect(() => {
        if (id && askedDocument) {
            setTarget({ kind: 'document', id: askedDocument, stamp: Date.now() });
        }
    }, [id, location.key]); // eslint-disable-line react-hooks/exhaustive-deps

    // From « En cours » and the home: the thread opens on its film.
    const askedCanvas = location.state?.canvas;
    useEffect(() => {
        if (id && askedCanvas) {
            opened.current = id;
            setTarget({ ...askedCanvas, stamp: Date.now() });
        }
    }, [id, location.key]); // eslint-disable-line react-hooks/exhaustive-deps

    // A new version of the same document reads again: `stamp` changes.
    // While the canvas holds an unsaved text: what a person opens asks first, what Claude opens waits in the thread.
    const canvasGuard = useRef(null);
    const agentRef = useRef(null);
    const open = useCallback((next, byAssistant = false) => {
        // On a phone the canvas covers the thread: only a person opens it, from the card.
        const go = () => setTarget((t) => (byAssistant === true && !t && onPhone() ? t : { ...next, stamp: Date.now() }));
        if (!canvasGuard.current) {
            go();
        } else if (byAssistant !== true) {
            canvasGuard.current(go);
        }
    }, []);

    const writing = useRef(null);
    const onLive = useCallback((draft) => {
        if (canvasGuard.current) {
            // The unsaved text stays on screen.
        } else if (draft) {
            setTarget((t) => (!t && onPhone() ? t : draft.name === 'update_scenario'
                ? (t?.kind === 'scenario' ? t : { kind: 'scenario', stamp: Date.now() })
                : documentWritten(t, draft.input?.document_id)));
        } else if (writing.current) {
            // Its tool ran: the new version is read at once.
            setTick((t) => t + 1);
        } else {
            setTarget((t) => (t?.kind === 'video' && t.drafting ? { ...t, drafting: null, stamp: Date.now() } : t));
        }
        writing.current = draft;
        setLive(draft);
    }, []);

    // The canvas opens automatically when the thread has a video (draft, rendering or ready) or a scenario.
    const onRequest = useCallback((data) => {
        setRequest(data);
        if (opened.current !== id && !onPhone()) {
            if (data?.video?.id && !onlyGathered(data.video)) {
                opened.current = id;
                setTarget((t) => t || { kind: 'video', mediaId: data.video.id, stamp: Date.now() });
            } else if (data?.version) {
                opened.current = id;
                setTarget((t) => t || { kind: 'scenario', stamp: Date.now() });
            }
        }
    }, [id]);

    // Without a thread in the address: if arriving with a creation intent (draft / creationMode / targetLesson),
    // always start a fresh conversation with that context; otherwise open the latest thread.
    useEffect(() => {
        if (!allowed || id || !loaded) {
            return;
        }
        const incoming = location.state;
        const hasIntent = Boolean(incoming?.draft || incoming?.creationMode || incoming?.targetLesson);
        if (hasIntent && !creating) {
            create(incoming?.draft || '', {
                creationMode: incoming?.creationMode || null,
                targetLesson: incoming?.targetLesson || null,
            });
        } else if (threads.length > 0) {
            navigate(`/app/chat/${threads[0].id}`, { replace: true });
        } else if (!creating) {
            create();
        }
    }, [allowed, id, loaded]); // eslint-disable-line react-hooks/exhaustive-deps

    if (!allowed) {
        return <div className="p-6 max-lg:pt-16"><Forbidden /></div>;
    }
    if (!id) {
        return <div className="p-6 max-lg:pt-16"><Loading /></div>;
    }

    return (
        <div className="flex h-full min-h-0">
            <section className="flex min-w-0 flex-1 flex-col">
                <Thread
                    key={id}
                    workspace={workspace}
                    user={user}
                    id={id}
                    thread={threads.find((t) => t.id === id)}
                    title={threads.find((t) => t.id === id)?.title}
                    canvas={target !== null}
                    canvasVideoOpen={target?.kind === 'video'}
                    onCanvas={(documentId) => {
                        const go = () => setTarget((t) => (t
                            ? null
                            : request?.video?.id
                                ? { kind: 'video', mediaId: request.video.id, stamp: Date.now() }
                                : { kind: request?.version ? 'scenario' : 'document', id: request?.version ? null : documentId || null, stamp: Date.now() }));
                        (canvasGuard.current || ((next) => next()))(go);
                    }}
                    onOpen={open}
                    onRequest={onRequest}
                    tick={tick}
                    request={request}
                    onLive={onLive}
                    onAddToCourse={setCourseDialogTarget}
                    agentRef={agentRef}
                />
            </section>
            {target && OBJECT_KINDS.includes(target.kind) && (
                <ObjectCanvas workspace={workspace} target={target} onClose={() => { setTarget(null); focusComposer(); }} />
            )}
            {target && !OBJECT_KINDS.includes(target.kind) && (
                <Suspense fallback={<aside className="w-full border-l border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] md:w-[min(48vw,660px)]" />}>
                    <Canvas
                        workspace={workspace}
                        thread={id}
                        target={target}
                        request={request}
                        live={live}
                        onSaved={(data) => {
                            setRequest(data);
                            setTick((t) => t + 1);
                        }}
                        onSwitchTarget={open}
                        onVideoReady={() => setTick((t) => t + 1)}
                        onAddToCourse={setCourseDialogTarget}
                        onQuoteToChat={(quoted, file = null) => {
                            if (onPhone()) {
                                setTarget(null);
                            }
                            agentRef.current?.quote(quoted, file);
                        }}
                        onRetryVideo={() => agentRef.current?.tryAgain?.()}
                        creditsBack={['ok', 'low'].includes(user?.credits_status?.state)}
                        onClose={() => {
                            setTarget(null);
                            focusComposer();
                        }}
                        guardRef={canvasGuard}
                    />
                </Suspense>
            )}
            <AddToCourseDialog
                open={Boolean(courseDialogTarget)}
                onOpenChange={(open) => !open && setCourseDialogTarget(null)}
                workspaceId={workspace.id}
                requestId={courseDialogTarget?.requestId}
                title={courseDialogTarget?.title || ''}
            />
        </div>
    );
}
