import { Suspense, lazy, useCallback, useEffect, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconWaveSine as AudioLines, IconBook as BookOpen, IconBox as Box, IconBrain as Brain, IconBuilding as Building2, IconBadgeCc as Captions, IconCheck as Check, IconMovie as Clapperboard, IconClock as Clock, IconCloud as Cloud, IconDownload as Download, IconMovie as Film, IconSchool as GraduationCap, IconStack2 as Layers, IconLink as Link2, IconListNumbers as ListOrdered, IconMessage as MessageSquare, IconDeviceDesktop as Monitor, IconPalette as Palette, IconPlayerPause as PauseCircle, IconPlayerPlay as Play, IconRectangle as RectangleHorizontal, IconRectangleVertical as RectangleVertical, IconSquare as Square, IconUpload as Upload, IconChevronDown as ChevronDown, IconAlertCircle as CircleAlert, IconCircleCheck as CircleCheck, IconFile as File, IconFileMusic as FileAudio, IconPhoto as FileImage, IconFileText as FileText, IconVideo as FileVideo, IconFolder as Folder, IconBulb as Lightbulb, IconLoader2 as Loader2, IconDevices as MonitorSmartphone, IconLayoutSidebarRight as PanelRight, IconPaperclip as Paperclip, IconPlus as Plus, IconRadio as Radio, IconRotate as RotateCcw, IconSparkles as Sparkles, IconWifiOff as WifiOff, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { ActivityProgress, CitationsBar, CompactionDivider, GeneratedMediaGallery, GeneratedSandboxFiles } from './ChatActivity';
import { AddToCourseDialog } from './AddToCourseDialog';
import { ChromeTabCaptureDialog } from './ChromeTabCaptureDialog';
import { VideoUrlImportDialog } from './VideoUrlImportDialog';
import { QuestionCard } from './QuestionCard';
import { EmptyState, Forbidden, LoadError, Loading } from '../common';
import { announceCreditsExhausted, api, canSeeTeams, cn, humanError, isCreditsExhaustedCode, requestHeaders, upload, useResource } from '../lib';
import { ThreadMenu, UnfoldSidebar, useConversations, useSession } from '../shell';
import { ArtifactCard } from '../ui/artifact-card';
import { BoxLoader } from '../ui/brand';
import { Button, buttonVariants } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input } from '../ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '../ui/popover';
import {
    CHAT_COLUMN, ChatAssistantTurn, ChatComposer, ChatComposerPanel, ChatDictation, ChatFollowUps, ChatHeader, ChatMessageActions, ChatNoteCard, ChatQueuedPills, ChatThreadViewport, ChatUserActions, ChatUserBubble, ChatUserEditBox, exportChatMarkdown, formatChatModel,
} from '../ui/chat-primitives';
import { IconButton } from '../ui/icon-button';
import { Alert, Badge, badgeLink } from '../ui/misc';
import { PausedRequestCard } from '../ui/paused-request-card';
import { ARCADE_USE_CASE_PILLS } from '../templates';
import { parsePartial } from '../canvas/scenario-doc.js';
import { VoiceConsole, useVoice } from './VoiceMode.jsx';
// The editor of the canvas is loaded when the canvas opens, not with the thread.
const Canvas = lazy(() => import('../canvas/Canvas.jsx').then((m) => ({ default: m.Canvas })));
const VIDEO_READY = 'La vidéo est prête';
/** Video production tools whose draft, preview, and final playback live in the Canvas panel. */
const VIDEO_TOOLS = ['prepare_voiceover', 'generate_music', 'fetch_stock_media', 'capture_product_visual', 'import_media_to_project', 'generate_scene_images', 'generate_scene_videos', 'draft_2d_scene', 'draft_2d_video', 'render_2d_video', 'make_film', 'inspect_recorded_video', 'edit_video', 'mount_video'];
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { Tooltip } from '../ui/tooltip';
import { HomeFilmStyles } from './StyleGallery';

/**
 * The thread of the creator. Design and interactions: docs/DESIGN.md. The page
 * only reads the events of the thread: Claude answers on the server, a closed
 * tab stops nothing, and coming back reads on from the last event.
 */


const toolLabels = () => ({
    ask_questions: 'Questions de cadrage',
    search_style_references: 'Directions artistiques',
    create_training_request: __('Tutorial request'),
    get_job_status: __('State of the request'),
    update_scenario: __('Scenario corrected'),
    write_document: __('Document written'),
    read_document: __('Document read'),
    start_rehearsal: __('Rehearsal'),
    validate_scenario: __('Validate the scenario'),
    start_recording: __('Start the recording'),
    generate_simulation: __('Interactive simulation generated'),
    find_tutorials: __('Library searched'),
    build_course: __('Build the course'),
    manage_course_lessons: __('Programme mis à jour'),
    publish_course: __('Publish the course'),
    read_course: __('Course read'),
    write_quiz: __('Write the quiz'),
    set_course_rules: __('Change the rules of the course'),
    build_path: __('Build the path'),
    who_is_late: __('Who is late'),
    get_value_report: __('Value & compliance report'),
    list_learner_questions: __('Questions left unanswered'),
    assign_course: __('Assign the course'),
    send_to_learners: __('Send to the employees'),
    post_announcement: __('Publish the announcement'),
    open_questions: __('Questions waiting'),
    inspect_recorded_video: 'Vidéo enregistrée inspectée',
    watch_video: 'Visionnage vidéo IA',
    import_video_url: 'Import de vidéo par lien',
    edit_video: __('Video retouched'),
    mount_video: __('Mount the video'),
    retouch_in_openscreen: __('Retouch in OpenScreen'),
    draft_2d_scene: 'Scène animée réalisée',
    draft_2d_video: 'Vidéo animée préparée',
    draft_roleplay_from_sop: 'Mise en situation orale préparée',
    draft_webinar: 'Webinaire live préparé',
    fetch_stock_media: 'Banque photo préparée',
    capture_product_visual: 'Visuel produit capturé',
    import_media_to_project: 'Médias importés dans le projet',
    prepare_voiceover: 'Voix off et minutage prêts',
    generate_music: 'Bande-son composée',
    generate_scene_videos: 'Plans vidéo générés',
    generate_scene_images: 'Visuels studio générés',
    render_2d_video: 'Rendre la vidéo finale',
    make_film: "Film d'atelier",
    memory: 'Mémoire de l\'entreprise',
    web_search: 'Recherche web',
    web_fetch: 'Lecture de page web',
    code_execution: 'Analyse et calcul',
    bash_code_execution: 'Analyse et calcul',
    text_editor_code_execution: 'Édition de fichier',
    list_app_endpoints: 'Capacités de l\'application',
    call_app_api: 'Action dans l\'application',
    find_connected_tools: 'Applications de l\'entreprise',
    use_connected_tool: 'Action dans une application',
    navigate_app: 'Ouverture d\'un écran',
    update_progress: 'Suivi des étapes',
});

const toolLabel = (name) => toolLabels()[name] || name;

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
export function useModels(workspace) {
    const [models, setModels] = useState(null);
    useEffect(() => {
        api('GET', `/api/workspaces/${workspace.id}/conversation-models`)
            .then((r) => setModels(r.data))
            .catch(() => setModels([]));
    }, [workspace.id]);
    return models;
}

function ModelItem({ model, current, onSelect }) {
    const [mode, hint] = claudeModes()[model.key] || [null, model.description];
    return (
        <DropdownMenuItem onSelect={onSelect} className="h-auto items-start py-2">
            <span className="grid min-w-0 flex-1 gap-0.5">
                <span><span className="text-label-1">{model.name}</span> {mode && <span className="text-label-3">{mode}</span>}</span>
                {hint && <span className="line-clamp-2 text-xs text-label-3">{hint}</span>}
            </span>
            {model.key === current && <Check className="mt-0.5 text-primary" />}
        </DropdownMenuItem>
    );
}

/**
 * Claude first, the other models of the plan under "More models", and the
 * effort of the current model under its own submenu, as at Kimi.
 */
function ModelPicker({ models, value, effort, onChange }) {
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
                className="flex h-8 min-w-0 max-w-[120px] items-center gap-1 rounded-md px-1.5 text-[13px] transition-colors duration-150 hover:bg-fill-1 @[460px]:max-w-[168px] @[520px]:h-9 @[520px]:px-2 @[520px]:text-sm @[580px]:max-w-none"
                aria-label={`${__('Choose the model')} (${current.name}${chosenEffort ? ` · ${effortLabels()[chosenEffort] || chosenEffort}` : ''})`}
            >
                <span className="min-w-0 truncate text-label-1">{current.name}</span>
                {chosenEffort && <span className="hidden shrink-0 text-label-3 @[580px]:inline">{effortLabels()[chosenEffort] || chosenEffort}</span>}
                <ChevronDown className="size-4 shrink-0 text-label-3" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" side="top" className="w-72">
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
                                        {e === chosenEffort && <Check className="text-primary" />}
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
                    className="flex h-8 min-w-0 max-w-32 shrink-0 items-center gap-1.5 rounded-lg px-1.5 text-xs text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 [&_svg]:size-4 [&_svg]:shrink-0 @[520px]:h-9 @[520px]:px-2 @[520px]:text-sm @[560px]:max-w-44"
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
                        {f.id === current?.id && <Check className="text-primary" />}
                    </DropdownMenuItem>
                ))}
                {folders.length === 0 && <p className="px-2 py-2 text-sm text-label-3">{__('Create a folder in the sidebar.')}</p>}
                <DropdownMenuItem onSelect={() => move(null)}>
                    <X />
                    <span className="flex-1">{__('No folder')}</span>
                    {!current && <Check className="text-primary" />}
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
                    <span className="pointer-events-none absolute bottom-1.5 left-1.5 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-glass)] px-1.5 py-[1px] text-[9px] font-semibold tracking-wide text-[var(--ds-text-primary)] uppercase shadow-[var(--ds-shadow-card-flat)] backdrop-blur-xs">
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
                            className="mb-1 truncate text-[9.5px] font-semibold leading-tight text-label-1"
                        >
                            {stem}
                        </p>
                        {lines.length > 0 ? (
                            <div className="grid gap-[2px] overflow-hidden">
                                {lines.slice(0, 3).map((ln, idx) => (
                                    <p key={idx} className="truncate text-[7.5px] leading-[1.35] text-label-2/90">
                                        {ln}
                                    </p>
                                ))}
                            </div>
                        ) : (
                            <div className="mt-0.5 grid gap-1">
                                <span className="flex items-center gap-1 text-[8px] text-label-3">
                                    <Icon className="size-2.5 shrink-0" aria-hidden />
                                    <span className="h-[3px] w-3/4 rounded-full bg-fill-2" />
                                </span>
                                <span className="h-[3px] w-4/5 rounded-full bg-fill-2/85" />
                                <span className="h-[3px] w-3/5 rounded-full bg-fill-2/65" />
                            </div>
                        )}
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 bottom-0 h-4 bg-gradient-to-t from-[var(--ds-surface-2)] via-[var(--ds-surface-2)]/85 to-transparent"
                        />
                    </div>
                    <span className={cn('pointer-events-none absolute bottom-1.5 left-1.5 rounded-[var(--ds-radius-xs)] px-1.5 py-[1px] text-[9px] font-semibold tracking-wide uppercase backdrop-blur-xs', tone.badge)}>
                        {ext}
                    </span>
                </div>
            )}

            {/* Uploading overlay */}
            {file.uploading && (
                <span className="pointer-events-none absolute inset-x-0 top-0 flex h-[66px] flex-col items-center justify-center gap-0.5 bg-surface/75 backdrop-blur-[1px]">
                    <BoxLoader className="size-4" />
                    {typeof file.progress === 'number' && (
                        <span className="text-[10px] font-medium tabular-nums text-label-1">{file.progress} %</span>
                    )}
                </span>
            )}

            {/* Top-right remove or download action */}
            {onRemove && (
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={__('Remove the file')}
                    className="absolute top-1.5 right-1.5 grid size-5 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-secondary)] shadow-[var(--ds-shadow-tile-more)] transition-colors hover:bg-[var(--ds-fill-primary)] hover:text-[var(--ds-text-on-primary)]"
                >
                    <X className="size-3" />
                </button>
            )}
            {!onRemove && file.url && (
                <a
                    href={`${file.url}?download=1`}
                    download={file.name}
                    aria-label={`Télécharger ${file.name}`}
                    className="absolute top-1.5 right-1.5 grid size-5 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-secondary)] opacity-0 shadow-[var(--ds-shadow-tile-more)] transition-all group-hover/file:opacity-100 focus-visible:opacity-100 hover:bg-[var(--ds-fill-primary)] hover:text-[var(--ds-text-on-primary)] [@media(hover:none)]:opacity-100"
                >
                    <Download className="size-3" />
                </a>
            )}

            {/* Crisp bottom metadata footer */}
            <Tooltip label={file.name} side="top">
                <div className="flex flex-col justify-center gap-0.5 border-t border-hairline bg-surface px-2.5 py-2">
                    <span className="block truncate text-[12px] font-medium leading-tight text-label-1">
                        {stem}
                    </span>
                    <span className="block truncate text-[10.5px] leading-tight text-label-3">
                        {meta}
                    </span>
                </div>
            </Tooltip>
        </div>
    );
}

/** Shared width alias from ui/chat-primitives. */
const COLUMN = CHAT_COLUMN;

/**
 * What a card about a course will do, read from the platform, not from what
 * Claude wrote: the titles of the tutorials, the course as it is now.
 */
/** The path build_path makes: its title, its courses by their names, in their order, and whether it is imposed. */
function PathOfCard({ input, workspace }) {
    const [names, setNames] = useState(null);
    useEffect(() => {
        api('GET', `/api/workspaces/${workspace.id}/courses`)
            .then((r) => setNames(Object.fromEntries(r.data.map((c) => [c.id, c.title]))))
            .catch(() => setNames({}));
    }, [workspace.id]);
    return (
        <div className="grid gap-2 text-sm" data-testid="path-plan">
            <p className="font-medium text-label-1">{input?.title}</p>
            <p className="text-label-2">{input?.ordered ? __('In order: a course opens once the one before is finished.') : __('The order is a suggestion.')}</p>
            {input?.publish && <p className="text-label-2">{__('Published once you confirm: every member sees it in the catalogue.')}</p>}
            <ol className="ml-5 list-decimal text-label-3">
                {(input?.courses || []).map((id, i) => (
                    <li key={i} className={cn(names && !names[id] && 'text-destructive')}>{names ? names[id] || __('This course does not exist.') : id}</li>
                ))}
            </ol>
        </div>
    );
}

/** The announcement to publish: the course read from the server, the text as everyone enrolled will read it. */
function AnnouncementOfCard({ input, workspace }) {
    const [course, setCourse] = useState(null);
    useEffect(() => {
        api('GET', `/api/workspaces/${workspace.id}/courses/${input?.course}`).then((r) => setCourse(r.data)).catch(() => setCourse(false));
    }, [workspace.id, input?.course]);
    return (
        <div className="grid gap-2 text-sm" data-testid="announcement-plan">
            {course === null
                ? <Loader2 className="size-4 animate-spin text-label-3" aria-label={__('Loading')} />
                : course
                    ? <p className="text-label-2">{__('In « :course », to everyone enrolled, by the bell and by e-mail.', { course: course.title })}</p>
                    : <p className="text-destructive">{__('This course does not exist.')}</p>}
            <div className="grid gap-1 rounded-lg border border-stroke p-3">
                <p className="font-medium text-label-1">{input?.title}</p>
                <div
                    className="prose-thread min-w-0 break-words text-label-2"
                    // The Markdown is sanitised by markdownToHtml, as everywhere in the thread.
                    // eslint-disable-next-line react/no-danger
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(input?.body ?? '', false, '', { localImages: true }) }}
                />
            </div>
        </div>
    );
}

/** What assign_course gives, to whom, and by when: read from the server, never from what Claude says of it. */
function AssignOfCard({ input, workspace }) {
    const [item, setItem] = useState(null);
    const base = `/api/workspaces/${workspace.id}`;
    useEffect(() => {
        const read = input?.course ? api('GET', `${base}/courses/${input.course}`) : api('GET', `${base}/paths/${input?.path}`);
        read.then((r) => setItem(r.data)).catch(() => setItem(false));
    }, [base, input?.course, input?.path]);
    const to = input?.target === 'company'
        ? __('The whole company')
        : input?.target === 'team' ? __('Team :name', { name: input?.team ?? '' }) : input?.user;
    return (
        <div className="grid gap-1 text-sm" data-testid="assign-plan">
            {item === null
                ? <Loader2 className="size-4 animate-spin text-label-3" aria-label={__('Loading')} />
                : item
                    ? <p><span className="font-medium text-label-1">{item.title}</span> <span className="text-label-3">· {input?.path ? __('Path') : __('Course')}</span></p>
                    : <p className="text-destructive">{__('This course or path does not exist.')}</p>}
            <p className="text-label-2">{__('To: :who', { who: to })}</p>
            <p className="text-label-2">
                {input?.mandatory
                    ? __('Mandatory, to finish by :date', { date: input?.due_on ? new Date(`${input.due_on}T12:00:00`).toLocaleDateString(document.documentElement.lang, { dateStyle: 'long' }) : '—' })
                    : __('Advised')}
            </p>
            {input?.due_on && input.due_on < new Date().toLocaleDateString('sv-SE') && (
                <p className="text-destructive">{__('This due date is already past: the click will be refused. Ask for another one.')}</p>
            )}
        </div>
    );
}

function CourseOfCard({ call, workspace }) {
    const [known, setKnown] = useState(null);
    const base = `/api/workspaces/${workspace.id}`;
    const built = call.name === 'build_course';
    useEffect(() => {
        const read = built
            ? Promise.all([
                api('GET', `${base}/library`).catch(() => ({ data: [] })),
                api('GET', `${base}/webinars`).catch(() => ({ data: [] })),
            ]).then(([lib, wbs]) => ({
                tutorials: Object.fromEntries((lib.data || []).map((t) => [t.request_id, t.title])),
                webinars: Object.fromEntries((wbs.data || []).map((w) => [w.id, w.title])),
            }))
            : api('GET', `${base}/courses/${call.input?.course}`).then((r) => r.data);
        read.then(setKnown).catch(() => setKnown(false));
    }, [base, built, call.input?.course]);

    if (known === null) {
        return <Loader2 className="size-4 animate-spin text-label-3" aria-label={__('Loading')} />;
    }
    if (!built) {
        return known
            ? <p className="text-sm"><span className="font-medium text-label-1">{known.title}</span> <span className="text-label-3">· {__(':n lessons', { n: known.lessons_count })}</span></p>
            : <p className="text-sm text-destructive">{__('This course does not exist.')}</p>;
    }
    const tutorialsMap = known?.tutorials || {};
    const webinarsMap = known?.webinars || {};
    const lessonBadge = { planned: __('À produire'), text: __('Texte'), quiz: __('Quiz'), link: __('Lien'), tutorial: __('Vidéo'), simulation: __('Simulation'), roleplay: __('Mise en situation orale'), webinar: __('Live agent') };
    return (
        <div className="grid gap-2 text-sm" data-testid="course-plan">
            <p className="font-medium text-label-1">{call.input?.title}</p>
            {(call.input?.sections || []).map((section, i) => (
                <div key={i}>
                    <p className="text-label-2">{section.title}</p>
                    <ol className="ml-5 list-decimal text-label-3">
                        {Array.isArray(section.lessons)
                            ? section.lessons.map((l, j) => {
                                const missing = (l.type === 'tutorial' && !tutorialsMap[l.request_id])
                                    || (l.type === 'webinar' && !webinarsMap[l.webinar_id]);
                                const label = l.title || (
                                    l.type === 'tutorial'
                                        ? (tutorialsMap[l.request_id] || __('Tutorial not found in the library'))
                                        : l.type === 'webinar'
                                            ? (webinarsMap[l.webinar_id] || __('Live agent not found'))
                                            : l.type
                                );
                                return (
                                    <li key={j} className={cn(missing && 'text-destructive')}>
                                        <span>{label}</span>
                                        {lessonBadge[l.type] && (
                                            <span className={cn('ml-1.5 text-[11px]', l.type === 'planned' ? 'font-medium text-warning' : 'text-label-3')}>
                                                · {lessonBadge[l.type]}
                                            </span>
                                        )}
                                    </li>
                                );
                            })
                            : (section.tutorials || []).map((id, j) => (
                                <li key={j} className={cn(!tutorialsMap[id] && 'text-destructive')}>
                                    {tutorialsMap[id] || __('Tutorial not found in the library')}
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
                    <ol className="ml-5 list-decimal text-label-2">
                        {questions.slice(0, 10).map((q, i) => <li key={i} className="truncate">{q.prompt}</li>)}
                        {questions.length > 10 && <li className="list-none text-label-3">{__('and :n more', { n: questions.length - 10 })}</li>}
                    </ol>
                )
                : input?.generate && <p className="text-label-2">{__('The AI writes the questions from the lessons before the quiz.')}</p>}
            <p className="text-xs text-label-3">{__('The course is published: its learners see the change at once.')}</p>
        </div>
    );
}

/**
 * What the montage will look like (23/11): the preview the worker makes in a few seconds, read again until it is
 * there, and what changes.
 */
/** What the click on « Confirmer » orders from the film studio: the whole brief can be read before, never cut for good. */
function FilmOrderOfCard({ input }) {
    const [whole, setWhole] = useState(false);
    const brief = String(input?.brief || '');
    const long = brief.length > 420 || brief.split('\n').length > 6;
    return (
        <div className="grid gap-1.5 text-sm" data-testid="film-order">
            <p className="font-medium text-label-1">{input?.title}</p>
            <p className={cn('whitespace-pre-line text-label-2', long && !whole && 'line-clamp-6')} data-testid="film-order-brief">{brief}</p>
            {long && (
                <button
                    type="button"
                    onClick={() => setWhole((now) => !now)}
                    aria-expanded={whole}
                    data-testid="film-order-toggle"
                    className={cn(badgeLink, 'w-fit')}
                >
                    {whole ? 'Réduire le brief' : 'Lire tout le brief'}
                </button>
            )}
            <p className="text-label-2">
                {input?.retouch ? 'Retouche du dernier film de ce fil.' : input?.style ? `Style : ${input.style}.` : "Style choisi par l'atelier."}
                {' '}Format : {input?.aspect_ratio || '16:9'}.
            </p>
            <p className="rounded-lg bg-fill-1 px-3 py-2 text-label-1" data-testid="film-order-warning">
                En confirmant, vous lancez la retouche : l&apos;atelier refait le film avec ce changement, ce qui dure de quelques dizaines de minutes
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
    const is2d = call.name === 'render_2d_video';
    const frames = Array.isArray(retouch?.frames) ? retouch.frames : [];
    const images = is2d && frames.length > 0
        ? frames.map((url, i) => [url, __('Frame :n', { n: i + 1 })])
        : [
            ...frames.map((url, i) => [url, __('Frame :n', { n: i + 1 })]),
            retouch?.title_url && [retouch.title_url, __('Title screen')],
            retouch?.caption_url && [retouch.caption_url, __('Subtitles')],
        ].filter(Boolean);
    const previewStrip = images.slice(0, 4);
    const note = call.input?.summary || call.input?.changes;
    const openCanvas = () => onOpen?.({ kind: 'video', mediaId: video?.id });
    return (
        <div className="grid gap-2 text-sm" data-testid="mount-plan">
            {note && <p className="text-label-1">{note}</p>}
            {(media === null && video?.id) || retouch?.status === 'pending'
                ? <p className="flex items-center gap-2 text-label-2"><Loader2 className="size-4 animate-spin" />{__('The preview is being made…')}</p>
                : images.length > 0 && retouch?.status === 'ready'
                    ? (
                        <div className="grid gap-2">
                            <div className={cn('grid gap-1.5', previewStrip.length >= 4 ? 'grid-cols-4' : previewStrip.length === 3 ? 'grid-cols-3' : 'grid-cols-2')}>
                                {previewStrip.map(([url, label]) => (
                                    <Tooltip key={label} label={`Ouvrir ${label} dans le canvas`} side="top">
                                        <button
                                            type="button"
                                            onClick={openCanvas}
                                            className="overflow-hidden rounded-lg border border-hairline bg-fill-1 transition hover:border-primary/40"
                                        >
                                            <img src={url} alt={label} className="h-24 w-full object-contain" />
                                        </button>
                                    </Tooltip>
                                ))}
                            </div>
                            {onOpen && (
                                <button
                                    type="button"
                                    onClick={openCanvas}
                                    className="inline-flex w-fit items-center gap-1.5 text-xs font-medium text-primary hover:underline"
                                >
                                    <PanelRight className="size-3.5" />
                                    {images.length > previewStrip.length
                                        ? `Voir les ${images.length} aperçus clés dans le canvas`
                                        : 'Voir les aperçus dans le canvas'}
                                </button>
                            )}
                        </div>
                    )
                    : retouch?.status === 'failed' && <p className="text-label-2">{__('The preview could not be made: the montage can still be made.')}</p>}
            {media?.captions && (
                <p className="text-xs text-label-3">
                    {media.captions.burned ? __('Subtitles burned into the image.') : __('Subtitles drawn by the player.')}
                </p>
            )}
            <p className="text-xs text-label-3">{is2d ? __('The 2D video will be rendered on the server with its voice-over.') : __('The montage replaces the video its learners see.')}</p>
        </div>
    );
}

/** Server-verified summary of a sensitive general API action waiting for a click (PR 5, criterion 14). */
function AppApiOfCard({ call }) {
    const action = call.api_action || {};
    const method = action.method || call.input?.method || '';
    const path = action.path || call.input?.path || '';
    const label = action.label || __('Sensitive action');
    const summary = action.summary || call.input?.summary || null;
    const destructive = ['suppression', 'paiement', 'remboursement'].includes(action.category);
    return (
        <div className="grid gap-1.5 text-sm" data-testid="app-api-plan">
            <div className="flex flex-wrap items-center gap-2">
                <Badge variant={destructive ? 'destructive' : 'outline'}>{label}</Badge>
                {method && path && (
                    <code className="truncate rounded bg-fill-1 px-1.5 py-0.5 font-mono text-xs text-label-2">
                        {method} {path}
                    </code>
                )}
            </div>
            {summary && <p className="text-label-1">{summary}</p>}
        </div>
    );
}

/** An action in an app of the company, waiting for the click (05/12): which app, which action, with what. */
function ConnectedToolOfCard({ input }) {
    const args = input?.arguments && typeof input.arguments === 'object' ? Object.entries(input.arguments) : [];
    return (
        <div className="grid gap-1.5 text-sm" data-testid="connected-tool-plan">
            <div className="flex flex-wrap items-center gap-2">
                <Badge variant="outline">{input?.toolkit}</Badge>
                <code className="truncate rounded bg-fill-1 px-1.5 py-0.5 font-mono text-xs text-label-2">{input?.tool}</code>
            </div>
            {input?.summary && <p className="text-label-1">{input.summary}</p>}
            {args.length > 0 && (
                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 rounded-lg bg-fill-1 px-3 py-2 text-xs">
                    {args.slice(0, 8).map(([key, value]) => (
                        <div key={key} className="contents">
                            <dt className="text-label-3">{key}</dt>
                            <dd className="break-words text-label-1">{typeof value === 'string' ? value : JSON.stringify(value)}</dd>
                        </div>
                    ))}
                </dl>
            )}
            <p className="text-xs text-label-3">Compte dans votre forfait. L’action se fait avec le compte qui a branché l’application.</p>
        </div>
    );
}

/** The click of the creator: the only way an action that waits runs. */
function ConfirmationCard({ call, onDecide, onOpen, workspace, video }) {
    const [busy, setBusy] = useState(null);
    const decide = async (decision) => {
        setBusy(decision);
        try {
            await onDecide(call, decision);
        } finally {
            setBusy(null);
        }
    };
    const pending = call.status === 'pending';

    if (!pending) {
        const done = call.status === 'done';
        const opened = done && call.result?.url;
        return (
            // Wraps gracefully in narrow split-pane view while staying one crisp line at normal width.
            <div className="mt-2 flex min-h-10 min-w-0 flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-fill-1/60 px-3 py-1.5 text-sm first:mt-0" data-testid="confirmation">
                {done ? <CircleCheck className="size-4 shrink-0 text-success" /> : <X className="size-4 shrink-0 text-label-3" />}
                <span className="shrink-0 whitespace-nowrap font-medium text-label-1">{toolLabel(call.name)}</span>
                {call.input?.version && <span className="shrink-0 whitespace-nowrap text-label-3">· {__('Version :n', { n: call.input.version })}</span>}
                {(call.result?.course?.title || call.result?.path?.title || call.result?.assignment?.item?.title || call.result?.announcement?.title || call.api_action?.summary || call.api_action?.label) && (
                    <span className="min-w-0 truncate text-label-3">· {call.result?.course?.title || call.result?.path?.title || call.result?.assignment?.item?.title || call.result?.announcement?.title || call.api_action?.summary || call.api_action?.label}</span>
                )}
                {opened && (
                    <Link to={call.result.url} className={cn(badgeLink, 'shrink-0 whitespace-nowrap')}>
                        {{ build_path: __('Open the path'), assign_course: __('See the assignments') }[call.name] ?? __('Open the course')}<ArrowUpRight className="size-3" aria-hidden />
                    </Link>
                )}
                <span className={cn('ml-auto shrink-0 whitespace-nowrap text-xs', done ? 'text-label-3' : 'text-destructive')}>
                    {done ? __('Confirmed') : call.status === 'cancelled' ? __('Cancelled') : __('Failed')}
                </span>
            </div>
        );
    }

    return (
        <div className="mt-3 grid gap-3 rounded-[var(--ds-radius-card)] border border-[color-mix(in_srgb,var(--ds-brand)_28%,transparent)] bg-[var(--ds-surface-2)] p-4 first:mt-0" data-testid="confirmation">
            <div className="flex flex-wrap items-center gap-2 text-sm">
                <CircleAlert className="size-[18px] text-primary" />
                <p className="font-semibold">{toolLabel(call.name)}</p>
                {call.input?.version && <Badge variant="outline">{__('Version :n', { n: call.input.version })}</Badge>}
                {call.name === 'start_recording' && call.input?.execution_target === 'cloud' && (
                    <Badge variant="outline" data-testid="confirmation-cloud-target">
                        <Cloud className="mr-1 size-3" aria-hidden />
                        {__('Cloud browser')}
                    </Badge>
                )}
                {!pending && (
                    <Badge variant={call.status === 'done' ? 'success' : 'outline'} className="ml-auto">
                        {call.status === 'done' ? __('Confirmed') : call.status === 'cancelled' ? __('Cancelled') : __('Failed')}
                    </Badge>
                )}
            </div>
            {pending && (
                <>
                    {COURSE_CARDS.includes(call.name) && <CourseOfCard call={call} workspace={workspace} />}
                    {call.name === 'write_quiz' && <QuizOfCard input={call.input} />}
                    {call.name === 'set_course_rules' && (
                        <p className="text-sm text-label-2">
                            {call.input?.progressive ? __('Progressive unlocking on: a lesson opens once the one before is finished.') : __('Progressive unlocking off: every lesson is open.')}
                        </p>
                    )}
                    {call.name === 'build_path' && <PathOfCard input={call.input} workspace={workspace} />}
                    {call.name === 'assign_course' && <AssignOfCard input={call.input} workspace={workspace} />}
                    {call.name === 'post_announcement' && <AnnouncementOfCard input={call.input} workspace={workspace} />}
                    {(call.name === 'mount_video' || call.name === 'render_2d_video') && <MountOfCard call={call} video={video} workspace={workspace} onOpen={onOpen} />}
                    {call.name === 'make_film' && <FilmOrderOfCard input={call.input} />}
                    {call.name === 'call_app_api' && <AppApiOfCard call={call} />}
                    {call.name === 'use_connected_tool' && <ConnectedToolOfCard input={call.input} />}
                    {call.credit_estimate && call.credit_estimate.estimated_credits > 0 && (() => {
                        const locale = document.documentElement.lang;
                        const fmt = (n, digits = 2) => Number(n).toLocaleString(locale, { maximumFractionDigits: digits });
                        const est = call.credit_estimate.estimated_credits;
                        const avail = call.credit_estimate.available_credits;
                        const share = call.credit_estimate.share_pct;
                        return (
                            <div className="grid gap-2" data-testid="credit-estimate">
                                <div className="flex flex-wrap items-center gap-2 rounded-lg bg-fill-1/60 px-3 py-2 text-xs text-label-2">
                                    <Badge variant={call.credit_estimate.sufficient ? 'outline' : 'warning'}>
                                        {est === 1
                                            ? __('~:n estimated credit', { n: fmt(est) })
                                            : __('~:n estimated credits', { n: fmt(est) })}
                                    </Badge>
                                    {share !== null && (
                                        <span className="tabular-nums text-label-3">
                                            {__(':pct% of available balance (:avail)', { pct: fmt(share, 1), avail: avail === 1 ? __(':n credit', { n: fmt(avail) }) : __(':n credits', { n: fmt(avail) }) })}
                                        </span>
                                    )}
                                </div>
                                {!call.credit_estimate.sufficient && (
                                    <Alert variant="warning">
                                        <CircleAlert className="size-4 shrink-0" />
                                        <div className="flex flex-1 flex-wrap items-center justify-between gap-2 text-xs">
                                            <span>{__('Not enough credits for this estimated action.')}</span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() => announceCreditsExhausted('credits_exhausted')}
                                            >
                                                {__('Recharge or request credits')}
                                            </Button>
                                        </div>
                                    </Alert>
                                )}
                            </div>
                        );
                    })()}
                    <p className="text-sm text-label-2">{__('Nothing happens until you confirm. Typing yes is not enough: use the buttons.')}</p>
                    <div className="flex justify-end gap-2">
                        <Button variant="outline" size="sm" busy={busy === 'cancel'} disabled={busy !== null} onClick={() => decide('cancel')}>
                            <X />{__('Cancel')}
                        </Button>
                        <Button size="sm" busy={busy === 'confirm'} disabled={busy !== null} onClick={() => decide('confirm')}>
                            <Check />{__('Confirm')}
                        </Button>
                    </div>
                </>
            )}
        </div>
    );
}

function ToolChip({ call }) {
    return (
        <span className="mr-3 inline-flex h-6 items-center gap-1.5 text-xs text-label-3">
            {call.status === 'running'
                ? <Loader2 className="size-3.5 animate-spin" />
                : call.status === 'failed' ? <CircleAlert className="size-3.5 text-destructive" /> : <CircleCheck className="size-3.5 text-success" />}
            {toolLabel(call.name)}
            {call.status === 'failed' && <span className="text-destructive">· {__('failed')}</span>}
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
const CANVAS_TOOLS = ['write_document', 'update_scenario'];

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
        ? (call.result?.shown || call.result?.error || __('failed'))
        : running
            ? __('Being written…')
            : [
                scenario ? 'Scénario' : 'Document',
                !scenario ? 'Markdown' : null,
                call.result?.version ? __('Version :n', { n: call.result.version }) : null,
                size ? `${(size / 1000).toLocaleString(undefined, { maximumFractionDigits: 2 })} ko` : null,
            ].filter(Boolean).join(' · ');

    return (
        <button
            type="button"
            onClick={open}
            disabled={!done}
            className="group/artifact mt-3 flex w-full min-w-0 max-w-[500px] items-center gap-3.5 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-2.5 pr-3.5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] disabled:cursor-default first:mt-0"
            data-testid="document-card"
        >
            <span className="relative grid size-12 shrink-0 place-items-center overflow-hidden rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-0)] text-label-2">
                {running ? (
                    <Loader2 className="size-4 animate-spin text-primary" />
                ) : (
                    <>
                        <span
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-2 top-2.5 bottom-[-4px] origin-bottom-left rotate-[-3deg] rounded-t-sm border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] opacity-75"
                        />
                        <span
                            aria-hidden="true"
                            className="relative mt-1.5 flex h-9 w-8 flex-col gap-1 rounded-t-sm border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-1.5 pt-1.5"
                            style={{ boxShadow: 'var(--ds-shadow-tile)' }}
                        >
                            <span className="h-[2.5px] w-4 rounded-full bg-label-1/75" />
                            <span className="h-[2px] w-full rounded-full bg-fill-3" />
                            <span className="h-[2px] w-4/5 rounded-full bg-fill-3/80" />
                            <span className="h-[2px] w-3/5 rounded-full bg-fill-3/60" />
                        </span>
                    </>
                )}
            </span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[14.5px] font-medium leading-snug text-label-1">{title}</span>
                <span className={cn('mt-0.5 block truncate text-[12.5px] leading-snug', failed ? 'text-destructive' : 'text-label-3')}>
                    {meta}
                </span>
            </span>
            {done && (
                <span className="inline-flex h-8 shrink-0 items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-2)] px-3 text-[13px] font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]">
                    Ouvrir
                </span>
            )}
        </button>
    );
}

function formatDurationShort(ms) {
    if (!ms || ms <= 0) {
        return null;
    }
    const s = Math.round(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** Clickable Claude-style artifact card in the thread that opens or focuses the video in the Canvas panel. */
function VideoCard({ video, requestId, targetLesson, onOpen, onAddToCourse, onPlaceInTarget, placingTarget }) {
    if (!video?.id) {
        return null;
    }
    const thumb = video.poster_url || video.preview_url || null;
    const ready = video.status === 'ready' && video.montage !== 'pending';
    const rendering = video.status === 'processing' || video.montage === 'pending';
    const dimsAndDuration = [
        video.width && video.height ? `${video.width}×${video.height}` : null,
        formatDurationShort(video.duration_ms),
    ].filter(Boolean).join(' · ');
    const statusLabel = ready
        ? 'Prête'
        : rendering
            ? 'Rendu en cours…'
            : (video.preview_count > 0 ? `${video.preview_count} aperçus` : 'En préparation');

    return (
        // One column that may shrink: a grid track is as wide as its content unless told otherwise, and the card then leaves the thread.
        <div className="mt-3 grid w-full min-w-0 max-w-[500px] grid-cols-[minmax(0,1fr)] gap-2">
            <button
                type="button"
                onClick={() => onOpen?.({ kind: 'video', mediaId: video.id })}
                className="group/artifact flex w-full min-w-0 items-center gap-3.5 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-2.5 pr-3.5 text-left shadow-[var(--ds-shadow-card-flat)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)]"
                data-testid="video-card"
            >
                <span className="relative grid h-12 w-16 shrink-0 place-items-center overflow-hidden rounded-[var(--ds-radius-tile)] border border-[var(--ds-border-tile)] bg-[var(--ds-surface-0)] text-label-2">
                    {thumb ? (
                        <>
                            <img src={thumb} alt="" className="size-full object-cover" />
                            {ready && (
                                <span className="pointer-events-none absolute inset-0 grid place-items-center">
                                    <span className="grid size-6 place-items-center rounded-full bg-[var(--ds-surface-glass)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-panel-sm)] backdrop-blur-xs">
                                        <Play className="ml-0.5 size-3 fill-current" />
                                    </span>
                                </span>
                            )}
                        </>
                    ) : rendering ? (
                        <Loader2 className="size-4 animate-spin text-primary" />
                    ) : (
                        <Film className="size-4 text-label-3" />
                    )}
                </span>
                <span className="min-w-0 flex-1">
                    <span className="block truncate text-[14.5px] font-medium leading-snug text-label-1">{video.title || 'Vidéo studio'}</span>
                    <span className="mt-0.5 flex min-w-0 items-center gap-1.5 overflow-hidden text-[12.5px] leading-snug text-label-3">
                        <span className="min-w-0 truncate">Vidéo{dimsAndDuration ? ` · ${dimsAndDuration}` : ''}</span>
                        <span className="shrink-0" aria-hidden>·</span>
                        <span className={cn('inline-flex shrink-0 items-center gap-1', ready && 'text-label-2')}>
                            {ready && <span className="size-1.5 rounded-full bg-success" aria-hidden />}
                            {statusLabel}
                        </span>
                    </span>
                </span>
                <span className="inline-flex h-8 shrink-0 items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-2)] px-3 text-[13px] font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]">
                    {ready ? 'Ouvrir' : 'Aperçu'}
                </span>
            </button>
            {ready && requestId && (onAddToCourse || (targetLesson && onPlaceInTarget)) && (
                <div className="flex flex-wrap items-center gap-1.5">
                    {targetLesson && onPlaceInTarget && (
                        <Button
                            type="button"
                            size="xs"
                            busy={placingTarget}
                            onClick={() => onPlaceInTarget(requestId)}
                            data-testid="video-place-in-target-btn"
                        >
                            <GraduationCap className="size-3.5" />
                            {__('Place in ":lesson"', { lesson: targetLesson.lessonTitle })}
                        </Button>
                    )}
                    {onAddToCourse && (
                        <Button
                            type="button"
                            size="xs"
                            variant="outline"
                            onClick={() => onAddToCourse({ requestId, title: video.title || __('Tutorial') })}
                            data-testid="video-add-to-course-btn"
                        >
                            <GraduationCap className="size-3.5" />
                            {__('Add to a course')}
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

/** Under a finished answer: shared ChatMessageActions + multi-model retry menu. */
function Actions({ message, last, models, onRegenerate, onRate, onOpenAnswer }) {
    const modelName = formatChatModel(message.model, models);
    const time = message.created_at
        ? new Date(message.created_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })
        : null;
    const meta = [modelName, time].filter(Boolean).join(' · ') || null;
    const retryMenu = models && models.length > 1 ? (
        <DropdownMenu>
            <DropdownMenuTrigger
                aria-label={__('Regenerate')}
                className="inline-flex h-7 items-center gap-0.5 rounded-md px-1.5 text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
                data-testid="retry-menu"
            >
                <RotateCcw className="size-3.5" />
                <ChevronDown className="size-3 text-label-3" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="w-max min-w-64 max-w-[min(24rem,calc(100vw-2rem))]">
                <DropdownMenuItem onSelect={() => onRegenerate()} className="whitespace-nowrap">
                    <RotateCcw />
                    <span>Réessayer avec le même modèle</span>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                {models.slice(0, 6).map((m) => (
                    <DropdownMenuItem key={m.key} onSelect={() => onRegenerate(m.key, m.default_effort)} className="whitespace-nowrap">
                        <Sparkles className="text-label-3" />
                        <span className="truncate">Réessayer avec {m.name}</span>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    ) : null;

    return (
        <ChatMessageActions
            text={message.text}
            last={last}
            meta={meta}
            regenerate={retryMenu}
            onRegenerate={() => onRegenerate()}
            onOpenCanvas={onOpenAnswer ? () => onOpenAnswer(message) : null}
            feedback={message.feedback}
            onRate={(next) => onRate(message, next)}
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
        ? 'bg-success/15 text-success'
        : note.score >= 60
            ? 'bg-warning/15 text-warning'
            : 'bg-destructive/15 text-destructive';
    const visibleIssues = expanded ? note.issues : note.issues.slice(0, 4);
    const hiddenCount = Math.max(0, note.issues.length - visibleIssues.length);

    return (
        <section
            className="overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] text-label-1 shadow-[var(--ds-shadow-card-flat)]"
            data-testid="video-qa-report-card"
        >
            <div className="flex flex-wrap items-start justify-between gap-3 border-b border-hairline bg-fill-1/50 px-4 py-3.5">
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-1.5 text-[11px] font-medium uppercase tracking-wide text-label-3">
                        <CircleCheck className={cn('size-3.5 shrink-0', scoreVariant === 'success' ? 'text-success' : scoreVariant === 'warning' ? 'text-warning' : 'text-destructive')} aria-hidden />
                        <span>Contrôle qualité vidéo</span>
                        {note.duration && <span>· {note.duration}</span>}
                    </div>
                    <h4 className="mt-1 text-sm font-semibold leading-snug text-label-1">{note.title}</h4>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    <Badge variant={scoreVariant}>{note.verdict}</Badge>
                    <span className={cn('inline-flex items-baseline gap-0.5 rounded-md px-2 py-0.5 text-sm font-semibold tabular-nums', scoreChipClass)}>
                        {note.score}
                        <span className="text-[11px] font-normal opacity-75">/100</span>
                    </span>
                </div>
            </div>

            <div className="space-y-3.5 px-4 py-3.5">
                {note.summary && (
                    <p className="text-sm leading-relaxed text-label-2">{note.summary}</p>
                )}

                {note.issues.length === 0 ? (
                    <div className="flex items-center gap-2 rounded-xl bg-success/10 px-3 py-2.5 text-xs font-medium text-success">
                        <CircleCheck className="size-4 shrink-0" aria-hidden />
                        <span>{note.cleanNote || 'Aucun défaut détecté sur l’image, la synchronisation voix off ou l’audio.'}</span>
                    </div>
                ) : (
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between gap-2 pt-0.5">
                            <span className="text-xs font-semibold uppercase tracking-wide text-label-3">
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
                                    <div key={`${issue.time}-${idx}`} className="rounded-xl border border-hairline bg-fill-1/35 px-3.5 py-2.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {issue.time && (
                                                <span className="inline-flex items-center gap-1 rounded bg-fill-2 px-1.5 py-0.5 font-mono text-[11px] font-medium text-label-1">
                                                    <Clock className="size-3 text-label-3" aria-hidden />
                                                    {issue.time}
                                                </span>
                                            )}
                                            <Badge variant={sevVariant}>{issue.severity}</Badge>
                                            <Badge variant="outline">{issue.category}</Badge>
                                        </div>
                                        <p className="mt-1.5 text-sm leading-relaxed text-label-1">{issue.description}</p>
                                        {issue.fix && (
                                            <div className="mt-2 flex items-start gap-2 rounded-lg border border-hairline/70 bg-surface px-2.5 py-2 text-xs leading-relaxed text-label-2">
                                                <Lightbulb className="mt-0.5 size-3.5 shrink-0 text-label-3" aria-hidden />
                                                <span>
                                                    <span className="font-semibold text-label-1">Correction : </span>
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
                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-hairline pt-2.5 text-xs text-label-3">
                        {note.footerLine && <span>{note.footerLine}</span>}
                        {note.extraLine && <span className="font-medium text-label-2">{note.extraLine}</span>}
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

function isCompactActivityMessage(message) {
    if (message.role !== 'assistant' || message.note) {
        return false;
    }
    if ((message.text || '').trim() || message.compacted || message.status === 'failed') {
        return false;
    }
    if (message.progress?.steps?.length || message.generated_files?.length || message.citations?.length) {
        return false;
    }
    const calls = message.tool_calls || [];
    if (calls.some((c) => c.confirm || CANVAS_TOOLS.includes(c.name) || (c.status === 'done' && Array.isArray(c.result?.generated) && c.result.generated.length > 0))) {
        return false;
    }
    return true;
}

function messageSpacing(prev, cur) {
    if (!prev) {
        return '';
    }
    if (cur.role === 'user') {
        return 'mt-6';
    }
    if (prev.role === 'user') {
        return 'mt-1.5';
    }
    const prevCompact = isCompactActivityMessage(prev);
    const curCompact = isCompactActivityMessage(cur);
    if (prevCompact && curCompact) {
        return 'mt-1';
    }
    if (prevCompact || curCompact) {
        return 'mt-2.5';
    }
    return 'mt-3.5';
}

function Message({ message, className, onDecide, last, running, models, hasPendingCard, onRegenerate, onRate, editing, onStartEdit, onCancelEdit, onSubmitEdit, onZoomFile, onOpen, onOpenAnswer, workspace, video, threadVideo, requestId, targetLesson, onAddToCourse, onPlaceInTarget, placingTarget }) {
    if (message.role === 'user') {
        if (editing) {
            return (
                <ChatUserEditBox
                    className={className}
                    initialText={message.text}
                    onCancel={onCancelEdit}
                    onSubmit={(nextText) => onSubmitEdit(message.id, nextText)}
                    running={running}
                    hint={__('Following answers will be regenerated from this edit.')}
                />
            );
        }
        return (
            <ChatUserBubble
                className={className}
                text={message.text}
                attachments={message.files?.length > 0 ? message.files.map((f) => <FileChip key={f.id} file={f} onZoom={onZoomFile} />) : null}
                actions={message.text ? <ChatUserActions text={message.text} onStartEdit={() => onStartEdit(message)} disabled={running} /> : null}
            />
        );
    }
    const questionCards = message.tool_calls.filter((call) => call.name === 'ask_questions');
    const cards = message.tool_calls.filter((call) => call.confirm && call.name !== 'ask_questions');
    const documents = message.tool_calls.filter((call) => !call.confirm && CANVAS_TOOLS.includes(call.name));
    const finished = message.status === 'complete' || message.status === 'waiting';
    const fromVideo = message.tool_calls.some((call) => call.name === 'build_course' && call.input?.video_job_id);
    const hasActivity = Boolean(message.thinking?.trim()) || Boolean(message.progress?.focus) || Boolean(message.progress?.steps?.length) || message.tool_calls.some((c) => !c.confirm && c.name !== 'update_progress');

    // What the platform writes when the agent works: a card of its own, not a voice of Claude.
    if (message.note) {
        const qaNote = parseQaNote(message.text);
        return (
            <div className={cn('motion-message', className)} data-testid="assistant-message">
                {qaNote
                    ? <VideoQaNoteCard note={qaNote} />
                    : <ChatNoteCard tone={noteTone(message.text)}>{message.text}</ChatNoteCard>}
                {message.text.startsWith(VIDEO_READY) && video?.id && (
                    <VideoCard
                        video={video}
                        requestId={requestId}
                        targetLesson={targetLesson}
                        onOpen={onOpen}
                        onAddToCourse={onAddToCourse}
                        onPlaceInTarget={onPlaceInTarget}
                        placingTarget={placingTarget}
                    />
                )}
            </div>
        );
    }

    return (
        <ChatAssistantTurn
            className={className}
            leading={(
                <>
                    {message.compacted && <CompactionDivider />}
                    <ActivityProgress message={message} toolLabel={toolLabel} pageTools={PAGE_TOOLS} isRunning={running} hasPendingCard={hasPendingCard} />
                </>
            )}
            text={message.text}
            scope={message.id}
            streaming={message.status === 'streaming'}
            streamingLabel={__('The assistant is answering')}
            hasActivity={hasActivity}
            afterText={(
                <>
                    <GeneratedMediaGallery calls={message.tool_calls} />
                    <GeneratedSandboxFiles files={message.generated_files} />
                    {documents.map((call) => <DocumentCard key={call.tool_use_id} call={call} onOpen={onOpen} />)}
                    {questionCards.map((call) => (
                        <QuestionCard
                            key={call.tool_use_id}
                            call={call}
                            onSubmit={(payload) => onDecide(call, 'confirm', payload)}
                            onSkip={() => onDecide(call, 'confirm', { skipped: true })}
                        />
                    ))}
                    {cards.map((call) => <ConfirmationCard key={call.tool_use_id} call={call} onDecide={onDecide} onOpen={onOpen} workspace={workspace} video={threadVideo} />)}
                    <CitationsBar citations={message.citations} />
                </>
            )}
            error={message.status === 'failed' ? (message.error || __('The answer could not be finished.')) : null}
            onRetry={() => onRegenerate()}
            retryDisabled={running}
            actions={finished && message.text && !fromVideo ? <Actions message={message} last={last} models={models} onRegenerate={onRegenerate} onRate={onRate} onOpenAnswer={onOpenAnswer} /> : null}
        />
    );
}

/** Folds an event of the thread into the messages shown, as the server ordered them. */
function applyEvent(messages, type, data) {
    const update = (id, change) => messages.map((m) => (m.id === id ? { ...m, ...change(m) } : m));
    const withCall = (call, confirm) => {
        // A background note may arrive between a proposal and its confirmation.
        // Older event logs have no message id. Reuse the known owner when possible.
        const owner = call.message_id
            ?? messages.find((m) => m.tool_calls.some((c) => c.tool_use_id === call.tool_use_id))?.id
            ?? messages.findLast((m) => m.role === 'assistant' && !m.note)?.id;
        return update(owner, (m) => {
            const sameCall = (c) => c.tool_use_id === call.tool_use_id;
            const calls = m.tool_calls.some(sameCall)
                ? m.tool_calls.map((c) => (sameCall(c) ? { ...c, ...call } : c))
                : [...m.tool_calls, { ...call, confirm }];
            return { note: false, tool_calls: calls };
        });
    };

    switch (type) {
        case 'user-message':
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [...messages, { id: data.message_id, role: 'user', text: data.text, files: data.files || [], status: 'complete', tool_calls: [] }];
        case 'message':
            // A new answer after a tool: the one before it is over, even if no event said so.
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [
                    ...messages.map((m) => (m.role === 'assistant' && m.status === 'streaming' ? { ...m, status: 'complete' } : m)),
                    // Said at the voice, the answer comes whole.
                    {
                        id: data.message_id,
                        role: 'assistant',
                        text: data.text ?? '',
                        thinking: '',
                        citations: [],
                        progress: null,
                        _startedAt: Date.now(),
                        created_at: new Date().toISOString(),
                        status: data.text === undefined ? 'streaming' : 'complete',
                        tool_calls: [],
                    },
                ];
        case 'text-delta':
            return update(data.message_id, (m) => ({ text: (m.text || '') + data.text }));
        case 'thinking-delta':
            return update(data.message_id, (m) => ({ thinking: (m.thinking || '') + (data.text || '') }));
        case 'progress': {
            const targetId = data.message_id || messages.findLast((m) => m.role === 'assistant')?.id;
            if (!targetId) {
                return messages;
            }
            // Keep one living checklist per user turn: if new steps arrive, supersede any earlier steps in the same turn.
            const lastUserIdx = messages.findLastIndex((m) => m.role === 'user');
            return messages.map((m, idx) => {
                if (m.id === targetId) {
                    const prev = m.progress || {};
                    return {
                        ...m,
                        progress: {
                            ...prev,
                            ...(typeof data.focus === 'string' ? { focus: data.focus } : {}),
                            ...(Array.isArray(data.steps) ? { steps: data.steps } : {}),
                        },
                    };
                }
                if (Array.isArray(data.steps) && idx > lastUserIdx && m.progress?.steps) {
                    return { ...m, progress: { ...m.progress, steps: [] } };
                }
                return m;
            });
        }
        case 'message-meta':
            return update(data.message_id, (m) => ({
                model: data.model || m.model,
                citations: Array.isArray(data.citations) ? data.citations : (m.citations || []),
                compacted: Boolean(data.compacted || m.compacted),
                generated_files: Array.isArray(data.generated_files) && data.generated_files.length > 0
                    ? data.generated_files
                    : (m.generated_files || []),
            }));
        case 'tool-call':
            return withCall({ ...data, status: 'running' }, false);
        case 'confirmation':
            return withCall(data, true);
        case 'tool-result':
            return withCall(data, data.status !== 'done' && data.status !== 'failed' ? true : undefined);
        case 'error': {
            if (isCreditsExhaustedCode(data.code)) announceCreditsExhausted(data.code);
            const last = messages.findLast((m) => m.role === 'assistant');
            return last ? update(last.id, () => ({ status: 'failed', error: data.message })) : messages;
        }
        case 'finish': {
            const last = messages.findLast((m) => m.role === 'assistant');
            return last && last.status === 'streaming' ? update(last.id, () => ({ status: data.status === 'failed' ? 'failed' : 'complete' })) : messages;
        }
        // What the platform writes when the agent finishes: no call to Claude.
        case 'note':
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [...messages, { id: data.message_id, role: 'assistant', text: data.text, status: 'complete', tool_calls: [], note: true }];
        case 'regenerate': {
            const at = messages.findIndex((m) => m.id === data.after_message_id);
            if (at < 0) {
                return messages;
            }
            const kept = messages.slice(0, at + 1);
            if (typeof data.edited_text === 'string') {
                kept[at] = { ...kept[at], text: data.edited_text };
            }
            return kept;
        }
        default:
            return messages;
    }
}

const TYPES = ['user-message', 'message', 'text-delta', 'thinking-delta', 'progress', 'message-meta', 'tool-call', 'confirmation', 'tool-result', 'error', 'finish', 'regenerate', 'title', 'note', 'tool-input-delta', 'video-job'];

/** While the agent works, the bar asks often; otherwise it only follows what the turns change. */
const ACTIVE = ['submitted', 'exploring', 'rehearsal_queued', 'rehearsing', 'recording_queued', 'recording', 'retouch_queued', 'retouching', 'needs_code', 'needs_decision'];

function requestLine(request) {
    if (request.software === 'animation_2d') {
        const vStatus = request.video?.status;
        if (vStatus === 'ready') return 'La vidéo studio est prête.';
        if (vStatus === 'processing') return 'Rendu de la vidéo studio en cours…';
        if (vStatus === 'failed') return 'La génération vidéo a échoué.';
        const film = { plan: "L'atelier écrit le scénario du film…", review: 'Le scénario du film attend votre validation.', make: "L'atelier fabrique le film…" }[request.video?.film_stage];
        if (film) return film;
        return 'Vidéo studio en préparation…';
    }
    if (request.software === 'ingested_video') {
        const vStatus = request.video?.status;
        if (vStatus === 'ready') {
            if (request.video?.montage === 'failed') return 'Le montage a échoué. La vidéo source reste disponible.';
            if (request.video?.montage === 'pending') return 'Vidéo disponible. Montage en cours…';
            if (request.video?.render === 'pending') return 'Vidéo disponible. Guide et présentation en préparation…';
            if (request.video?.render === 'failed') return 'Vidéo disponible. La génération des documents a échoué.';
            if (!request.video?.guide_ready) return 'Vidéo disponible. Guide illustré indisponible.';
            if (!request.video?.slides_ready) return 'Vidéo et guide disponibles. Présentation indisponible.';
            return 'Vidéo, guide et présentation disponibles.';
        }
        if (vStatus === 'processing') return 'Préparation de la vidéo (lecteur, chapitres et guide illustré)…';
        if (vStatus === 'failed') return 'La préparation de la vidéo a échoué.';
        return 'Module vidéo en préparation…';
    }
    const run = request.run && request.run.status === 'running' ? request.run : null;
    const step = run?.step && run.total ? __(': step :step of :total', { step: run.step, total: run.total }) : '';
    const n = request.version ?? 1;
    const isCloud = request.execution_target === 'cloud';
    return {
        submitted: isCloud
            ? __('Cloud browser: exploring the task…')
            : __('Waiting for a workstation: the agent will explore the task.'),
        exploring: __('The agent explores the task') + (run?.step ? __(', step :step', { step: run.step }) : '') + '.',
        proposed: request.rehearsed
            ? __('Version :n of the scenario is ready to validate.', { n })
            : __('Version :n of the scenario is to correct.', { n }),
        rehearsal_queued: isCloud
            ? __('Cloud browser: rehearsing version :n…', { n })
            : __('Waiting for a workstation to rehearse version :n.', { n }),
        rehearsing: __('Rehearsal of version :n', { n }) + step + '.',
        validated: __('Version :n is validated. The recording starts on your click.', { n }),
        recording_queued: isCloud
            ? __('Cloud browser: preparing recording…')
            : __('Waiting for a workstation to record.'),
        retouch_queued: __('Waiting for the workstation that filmed it to retouch it.'),
        retouching: __('The workstation is retouching the video in OpenScreen.'),
        recording: __('Recording') + step + '.',
        needs_code: __('Paused: verification code required to continue.'),
        needs_decision: __('Paused: your decision is required to continue.'),
        completed: __('The tutorial is recorded.'),
        rejected: __('The scenario was rejected.'),
        failed: __('The request failed.'),
    }[request.status] || request.status;
}

/** The video after the film: sent from the workstation, made ready to play, then mounted with its voice-over. */
function videoPhase(video, request = null) {
    if (!video) {
        return null;
    }
    const is2d = Boolean(video.is_2d || request?.software === 'animation_2d');
    if (video.status === 'uploading') {
        // A 2D server-rendered video stays in 'uploading' while drafting/awaiting creator confirmation — no workstation upload!
        return is2d ? null : 'sending';
    }
    if (video.status === 'processing') {
        return 'processing';
    }
    return video.montage === 'pending' ? 'montage' : null;
}

function phaseLine(phase) {
    return {
        sending: __('The workstation sends the video.'),
        processing: __('The video is being prepared for playback.'),
        montage: __('The video is being mounted with its voice-over.'),
    }[phase];
}

/** What a montage makes, lit one after the other while it runs: it says the work goes on, not how far it is. */
const MONTAGE_PARTS = [
    { icon: AudioLines, label: () => __('Voice-over') },
    { icon: Captions, label: () => __('Subtitles') },
    { icon: ListOrdered, label: () => __('Chapters') },
    { icon: Clapperboard, label: () => __('Assembly') },
];

/** In the thread, after the last answer, while the video is prepared: shown only when the Video Canvas is closed. */
function Preparing({ video, request, hidden = false, onOpenVideo }) {
    const phase = videoPhase(video, request);
    const [lit, setLit] = useState(0);
    useEffect(() => {
        if (!phase || hidden) {
            return undefined;
        }
        const timer = setInterval(() => setLit((n) => (n + 1) % MONTAGE_PARTS.length), 1800);
        return () => clearInterval(timer);
    }, [phase, hidden]);
    if (!phase || hidden) {
        return null;
    }
    const Icon = phase === 'sending' ? Upload : phase === 'processing' ? Film : MONTAGE_PARTS[lit].icon;
    return (
        <div className="motion-message mt-4 flex items-start gap-3 rounded-2xl bg-fill-1 p-4" role="status" aria-live="polite" data-testid="video-preparing">
            <span className="relative grid size-10 shrink-0 place-items-center rounded-full bg-surface text-primary">
                <span className="absolute inset-0 animate-ping rounded-full bg-primary/15 motion-reduce:hidden" aria-hidden />
                <Icon key={phase === 'montage' ? lit : phase} className="motion-fade relative size-5" />
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-[15px] text-label-1">{phaseLine(phase)}</p>
                    {onOpenVideo && (
                        <button
                            type="button"
                            onClick={onOpenVideo}
                            className="inline-flex items-center gap-1.5 rounded-full border border-stroke bg-surface px-2.5 py-1 text-xs font-medium text-label-1 hover:bg-fill-2"
                        >
                            <PanelRight className="size-3.5" />Ouvrir dans le canvas
                        </button>
                    )}
                </div>
                {phase === 'montage' && (
                    <ul className="mt-2 flex flex-wrap gap-1.5" aria-hidden>
                        {MONTAGE_PARTS.map((part, i) => (
                            <li
                                key={i}
                                className={cn(
                                    'flex items-center gap-1 rounded-full px-2 py-0.5 text-xs transition-colors duration-300',
                                    i === lit ? 'bg-primary/15 text-primary' : 'bg-fill-2 text-label-3',
                                )}
                            >
                                <part.icon className="size-3" />
                                {part.label()}
                            </li>
                        ))}
                    </ul>
                )}
                <p className="mt-2 text-xs text-label-3">{__('This takes a few minutes. A message will tell you here when the video is ready; you can close this page.')}</p>
            </div>
        </div>
    );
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

/** Under the thread: where its request is, and the step the agent is at, read every few seconds while it works. */
function RequestProgress({ path, workspace, onChange, onRequest, tick }) {
    const [request, setRequest] = useState(null);
    const last = useRef(null);

    useEffect(() => {
        let alive = true;
        let timer;
        const read = async () => {
            try {
                const { data } = await api('GET', `${path}/request`);
                if (!alive) {
                    return;
                }
                setRequest(data);
                onRequest?.(data);
                // A video prepared or a voice-over mounted writes in the thread too: it is read as soon as it lands.
                const key = data ? `${data.status}:${data.version}:${data.run?.status}:${data.video?.status}:${data.video?.montage}:${data.video?.render}` : null;
                if (last.current !== null && key !== last.current) {
                    onChange();
                }
                last.current = key;
                const preparing = data?.video && (data.video.status === 'processing' || data.video.montage === 'pending' || data.video.render === 'pending');
                timer = setTimeout(read, data && (ACTIVE.includes(data.status) || preparing) ? 4000 : 15000);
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
    const isPaused = request.status === 'needs_code' || request.status === 'needs_decision';
    const run = request.run && request.run.status === 'running' ? request.run : null;
    const share = run?.step && run.total ? Math.round((100 * run.step) / run.total) : null;
    const phase = videoPhase(request.video, request);
    const line = phase ? phaseLine(phase) : requestLine(request);
    return (
        <div className="grid min-w-0 flex-1 gap-2">
            {isPaused && workspace && (
                <PausedRequestCard item={request} workspace={workspace} onDone={onChange} />
            )}
            <div className="flex h-7 min-w-0 flex-[1_1_14rem] items-center gap-2 rounded-full bg-fill-1 px-2.5 text-xs text-label-2" data-testid="request-progress" role="status">
                {isPaused
                    ? <PauseCircle className="size-3.5 shrink-0 text-warning" />
                    : (ACTIVE.includes(request.status) || phase || (request.software === 'animation_2d' && request.video?.status === 'uploading')
                        ? <BoxLoader />
                        : <FileVideo className="size-3.5 shrink-0" />)}
            <Tooltip label={[line, workstationLine(request)].filter(Boolean).join(' ')} side="top">
                <span className="min-w-0 flex-1 truncate">
                    {line}
                    {workstationLine(request) && <span className="text-label-3"> {workstationLine(request)}</span>}
                </span>
            </Tooltip>
            {share !== null && (
                <span className="h-1 w-16 shrink-0 overflow-hidden rounded-full bg-fill-3" aria-hidden>
                    <span className="block h-full rounded-full bg-primary transition-[width] duration-300" style={{ width: `${share}%` }} />
                </span>
            )}
            </div>
        </div>
    );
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

/** What to say next, under the latest answer: shared Perplexity-style follow-up list. */
function Suggestions({ request, videoJobs, messages, onPick, disabled }) {
    const video = request?.video;
    const job = video?.status === 'ready' && !video.review_status && videoJobs.find(
        (entry) => entry.mode === 'training' && entry.status === 'completed' && entry.asset_id === video.id,
    );
    const assembled = job && messages.some((message) => message.tool_calls?.some(
        (call) => call.name === 'build_course' && call.status === 'done' && call.input?.video_job_id === job.id,
    ));
    const courseLabel = job && !assembled
        ? (job.quiz_count ? __('Assemble the course with the quiz') : __('Assemble the course'))
        : null;
    return (
        <ChatFollowUps
            items={suggestionsFor(request, courseLabel)}
            onPick={(said) => onPick(said, said === courseLabel ? job.id : undefined)}
            disabled={disabled}
        />
    );
}

const CREATION_MODES = () => [
    { key: 'tutorial', label: __('Software tutorial'), icon: MonitorSmartphone, placeholder: __('Ask for a software tutorial, or type / for a template…') },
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
        sop: 'Process SOP',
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
                    <div className="chat-scroll max-h-72 divide-y divide-hairline overflow-y-auto rounded-xl border border-hairline bg-surface">
                        {loading ? (
                            <div className="grid place-items-center py-8 text-label-3">
                                <Loader2 className="size-4 animate-spin" />
                            </div>
                        ) : filtered.length === 0 ? (
                            <p className="px-3 py-8 text-center text-xs text-label-3">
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
                                    className="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-fill-1"
                                >
                                    <span
                                        className={cn(
                                            'grid size-4 shrink-0 place-items-center rounded border transition-colors',
                                            checked ? 'border-primary bg-primary text-primary-foreground' : 'border-stroke bg-surface',
                                        )}
                                    >
                                        {checked && <Check className="size-3" />}
                                    </span>
                                    <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-hairline bg-surface-2/80 text-label-2">
                                        <Icon className="size-4" />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-label-1">{item.title || item.original_name}</span>
                                        <span className="block truncate text-xs text-label-3">
                                            {[kindLabel(item.kind), item.size > 0 ? formatBytes(item.size) : null].filter(Boolean).join(' · ')}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="flex items-center justify-between gap-2 pt-1">
                        <span className="text-xs text-label-3">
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

const COMPOSER_TRIGGER = 'inline-flex h-8 shrink-0 items-center gap-1 rounded-md px-1.5 text-xs font-medium text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring data-[state=open]:bg-fill-2 data-[state=open]:text-label-1 @[520px]:gap-1.5 @[520px]:px-2';

/** Arcade-style circular Brand Kit color dot in the composer bar, styled with DemoBox Popover & tokens. */
function BrandKitDotPicker({ workspace }) {
    const navigate = useNavigate();
    const { data } = useResource(
        () => (workspace?.id ? api('GET', `/api/workspaces/${workspace.id}/brand-kit`) : Promise.resolve({ data: null })),
        workspace?.id ? `brand-kit-${workspace.id}` : null,
    );
    const kit = data?.data || null;
    const colors = Array.isArray(kit?.colors) ? kit.colors : [];
    const fonts = Array.isArray(kit?.fonts) ? kit.fonts : [];
    const configured = colors.length > 0 || fonts.length > 0 || Boolean(kit?.messaging?.voice) || (kit?.sources?.links?.length || 0) > 0 || (kit?.sources?.files?.length || 0) > 0;
    const primaryHex = colors[0]?.hex || null;

    return (
        <Popover>
            <Tooltip label={configured ? 'Brand Kit actif' : 'Configurer le Brand Kit'} side="top">
                <PopoverTrigger
                    type="button"
                    aria-label="Brand Kit"
                    data-testid="composer-brand-kit"
                    className="grid size-8 shrink-0 place-items-center rounded-md transition-colors duration-150 hover:bg-fill-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring data-[state=open]:bg-fill-2"
                >
                    {primaryHex ? (
                        <span
                            className="size-4 rounded-full border border-[var(--ds-border-strong)] transition-transform duration-150"
                            style={{ backgroundColor: primaryHex }}
                            aria-hidden
                        />
                    ) : (
                        <Palette className="size-4 text-label-2" aria-hidden />
                    )}
                </PopoverTrigger>
            </Tooltip>
            <PopoverContent align="start" side="top" className="w-72 p-4" data-testid="composer-brand-kit-popover">
                <div className="grid gap-3">
                    <div className="flex items-center justify-between gap-2">
                        <span className="flex items-center gap-1.5 text-sm font-medium text-label-1">
                            <Palette className="size-4 text-label-2" aria-hidden />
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
                                <p className="truncate text-xs text-label-2">
                                    Polices : {fonts.slice(0, 2).map((f) => f.family).join(', ')}
                                </p>
                            )}
                            {kit?.messaging?.voice && (
                                <p className="line-clamp-2 text-xs leading-5 text-label-3">
                                    {kit.messaging.voice}
                                </p>
                            )}
                        </div>
                    ) : (
                        <p className="text-xs leading-5 text-label-2">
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
function ExecutionTargetPicker({ value = 'workstation', onChange }) {
    const isCloud = value === 'cloud';
    const Icon = isCloud ? Cloud : Monitor;
    return (
        <DropdownMenu>
            <Tooltip label={isCloud ? __('Execution target: Cloud browser') : __('Execution target: Windows PC')} side="top">
                <DropdownMenuTrigger
                    className={cn(COMPOSER_TRIGGER, isCloud && 'text-primary')}
                    aria-label={__('Execution target')}
                    data-testid="composer-execution-target"
                >
                    <Icon className="size-4 shrink-0" aria-hidden />
                    <span className="hidden @[440px]:inline">
                        {isCloud ? __('Cloud browser') : __('Windows PC')}
                    </span>
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" side="top" className="w-max min-w-64 max-w-[min(22rem,calc(100vw-2rem))]" data-testid="composer-execution-target-menu">
                <DropdownMenuItem
                    onSelect={() => onChange?.('workstation')}
                    className="h-auto items-start gap-2.5 py-2"
                    data-testid="execution-target-workstation"
                >
                    <Monitor className="mt-0.5 size-4 shrink-0 text-label-2" aria-hidden />
                    <span className="grid min-w-0 flex-1 gap-0.5">
                        <span className="font-medium text-label-1">{__('Windows PC')}</span>
                        <span className="text-xs text-label-3">{__('Paired workstation (Desktop & Web)')}</span>
                    </span>
                    <span className="ml-2 mt-0.5 grid size-4 shrink-0 place-items-center">
                        {!isCloud && <Check className="size-4 text-primary" />}
                    </span>
                </DropdownMenuItem>
                <DropdownMenuItem
                    onSelect={() => onChange?.('cloud')}
                    className="h-auto items-start gap-2.5 py-2"
                    data-testid="execution-target-cloud"
                >
                    <Cloud className="mt-0.5 size-4 shrink-0 text-label-2" aria-hidden />
                    <span className="grid min-w-0 flex-1 gap-0.5">
                        <span className="font-medium text-label-1">{__('Cloud browser')}</span>
                        <span className="text-xs text-label-3">{__('No install · Web apps')}</span>
                    </span>
                    <span className="ml-2 mt-0.5 grid size-4 shrink-0 place-items-center">
                        {isCloud && <Check className="size-4 text-primary" />}
                    </span>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Arcade-style Aspect Ratio inline ghost trigger (16:9, 1:1, 9:16, Auto). */
function AspectRatioPicker({ value, onChange }) {
    const current = ASPECT_RATIOS.find((r) => r.key === value) || null;
    const Icon = current?.icon || RectangleHorizontal;
    return (
        <DropdownMenu>
            <Tooltip label={current ? `Format vidéo (${current.label})` : 'Format vidéo (16:9)'} side="top">
                <DropdownMenuTrigger
                    className={cn(COMPOSER_TRIGGER, current && 'text-label-1')}
                    aria-label="Format vidéo"
                    data-testid="composer-aspect-ratio"
                >
                    <Icon className="size-4 text-label-2" aria-hidden />
                    <span className={cn('tabular-nums', !current && 'hidden @[440px]:inline')}>{current ? current.label : '16:9'}</span>
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" side="top" className="w-max min-w-64 max-w-[min(22rem,calc(100vw-2rem))]" data-testid="composer-aspect-ratio-menu">
                {ASPECT_RATIOS.map((r) => {
                    const RIcon = r.icon;
                    const active = value === r.key;
                    return (
                        <DropdownMenuItem key={r.key} onSelect={() => onChange?.(r.key)} className="gap-2.5 whitespace-nowrap" data-testid={`aspect-ratio-${r.key}`}>
                            <RIcon className="size-4 shrink-0 text-label-2" />
                            <span className="inline-flex flex-1 items-baseline gap-2 whitespace-nowrap">
                                <span className="inline-block w-8 font-medium tabular-nums text-label-1">{r.label}</span>
                                <span className="text-xs tabular-nums text-label-3">{r.hint}</span>
                            </span>
                            <span className="ml-2 grid size-4 shrink-0 place-items-center">
                                {active && <Check className="size-4 text-primary" />}
                            </span>
                        </DropdownMenuItem>
                    );
                })}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={() => onChange?.(null)} className="gap-2.5 whitespace-nowrap" data-testid="aspect-ratio-auto">
                    <span className="flex-1 text-label-2">Automatique</span>
                    <span className="ml-2 grid size-4 shrink-0 place-items-center">
                        {!value && <Check className="size-4 text-primary" />}
                    </span>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Arcade-style Duration inline ghost trigger (Auto, 15s, 30s, 1m, 2m, 3m, Personnalisé). */
function DurationPicker({ value, onChange }) {
    const [customOpen, setCustomOpen] = useState(false);
    const [customVal, setCustomVal] = useState('');
    const pillLabel = formatDurationPill(value);

    const applyCustom = (e) => {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        const num = parseInt(customVal, 10);
        if (Number.isFinite(num) && num >= 5 && num <= 600) {
            onChange?.(num);
            setCustomOpen(false);
            setCustomVal('');
        }
    };

    return (
        <DropdownMenu onOpenChange={(o) => !o && setCustomOpen(false)}>
            <Tooltip label={pillLabel ? `Durée cible (${pillLabel})` : 'Durée cible'} side="top">
                <DropdownMenuTrigger
                    className={cn(COMPOSER_TRIGGER, pillLabel && 'text-label-1')}
                    aria-label="Durée cible de la vidéo"
                    data-testid="composer-duration"
                >
                    <Clock className="size-4 text-label-2" aria-hidden />
                    <span className={cn('tabular-nums', !pillLabel && 'hidden @[540px]:inline')}>{pillLabel || 'Durée'}</span>
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" side="top" className="w-max min-w-48 max-w-[min(18rem,calc(100vw-2rem))]" data-testid="composer-duration-menu">
                <DropdownMenuItem onSelect={() => onChange?.(null)} className="whitespace-nowrap" data-testid="duration-auto">
                    <span className="flex-1">Automatique</span>
                    {!value && <Check className="ml-3 size-4 shrink-0 text-primary" />}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                {DURATION_PRESETS.map((p) => (
                    <DropdownMenuItem key={p.seconds} onSelect={() => onChange?.(p.seconds)} className="whitespace-nowrap" data-testid={`duration-${p.seconds}`}>
                        <span className="flex-1 tabular-nums">{p.label}</span>
                        {value === p.seconds && <Check className="ml-3 size-4 shrink-0 text-primary" />}
                    </DropdownMenuItem>
                ))}
                <DropdownMenuSeparator />
                {customOpen ? (
                    <div className="flex items-center gap-1.5 p-1.5" onClick={(e) => e.stopPropagation()}>
                        <Input
                            type="number"
                            min={5}
                            max={600}
                            autoFocus
                            value={customVal}
                            onChange={(e) => setCustomVal(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    applyCustom(e);
                                }
                            }}
                            placeholder="ex. 45s"
                            aria-label="Durée personnalisée en secondes"
                            className="h-7 px-2 text-xs tabular-nums"
                        />
                        <Button type="button" size="xs" onClick={applyCustom} data-testid="duration-custom-apply">OK</Button>
                    </div>
                ) : (
                    <DropdownMenuItem
                        onSelect={(e) => {
                            e.preventDefault();
                            setCustomVal(value ? String(value) : '45');
                            setCustomOpen(true);
                        }}
                        data-testid="duration-custom"
                    >
                        <span className="flex-1 text-label-2">Personnalisé…</span>
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function formatRecentDate(raw) {
    if (!raw) return null;
    const ms = typeof raw === 'number' && Number.isFinite(raw) ? raw * 1000 : Date.parse(String(raw));
    if (!Number.isFinite(ms)) return null;
    try {
        return new Intl.DateTimeFormat(document.documentElement.lang || 'fr-FR', { dateStyle: 'medium' }).format(ms);
    } catch {
        return null;
    }
}

/**
 * Serene Arcade-structured empty chat home built strictly with DemoBox Claude primitives:
 * centered editorial greeting -> clean composer -> 6 quick pills -> 2 calm tabs (Récents / Modèles) + 3-col ArtifactCard grid.
 */
function ArcadeChatHome({ user, workspace, currentThreadId, composer, onPickTemplate, onPickPill }) {
    const navigate = useNavigate();
    const { threads } = useConversations();
    const scrollRef = useRef(null);
    const [tab, setTab] = useState('templates');
    const { data: reqData } = useResource(
        () => (workspace?.id ? api('GET', `/api/workspaces/${workspace.id}/training-requests`) : Promise.resolve({ data: [] })),
        workspace?.id ? `home-recents-${workspace.id}` : null,
    );

    const firstName = user?.first_name || (user?.name ? String(user.name).split(' ')[0] : '');
    const quickPills = ARCADE_USE_CASE_PILLS();

    // Recent finished videos first, supplemented by recent named conversations so Récents is immediately useful.
    const recentVideos = (reqData?.data || [])
        .filter((r) => r.status === 'completed')
        .slice(0, 6)
        .map((r) => ({
            key: `req-${r.id}`,
            title: (r.title || r.scenario?.title || String(r.prompt || '').split(/\r?\n/)[0] || 'Création vidéo').trim(),
            posterUrl: r.poster_url || null,
            meta: formatRecentDate(r.created_at),
            onClick: () => (r.conversation_id ? navigate(`/app/chat/${r.conversation_id}`) : onPickPill({
                id: `recent-${r.id}`,
                label: (r.title || 'Création').trim(),
                prompt: r.prompt || '',
            })),
        }));
    const recentThreads = (threads || [])
        .filter((t) => t.id !== currentThreadId && t.title && t.title.trim() !== '')
        .slice(0, Math.max(0, 9 - recentVideos.length))
        .map((t) => ({
            key: `thread-${t.id}`,
            title: t.title,
            posterUrl: null,
            meta: formatRecentDate(t.updated_at || t.created_at),
            isThread: true,
            onClick: () => navigate(`/app/chat/${t.id}`),
        }));
    const recentItems = [...recentVideos, ...recentThreads];

    const pickTemplate = (t) => {
        onPickTemplate(t);
        scrollRef.current?.scrollTo({ top: 0, behavior: 'smooth' });
    };

    return (
        <div
            ref={scrollRef}
            className="@container chat-scroll min-h-0 flex-1 overflow-x-hidden overflow-y-auto bg-surface"
            data-testid="chat-home-arcade"
        >
            {/* Centered Hero: Claude editorial greeting + clean composer + 6 quick-start pills */}
            <section className="mx-auto w-full max-w-[720px] px-4 pt-7 pb-8 @[640px]:pt-10 @[640px]:pb-10">
                <div className="mb-6 text-center">
                    <h1
                        className="font-serif text-[26px] font-medium leading-tight tracking-[-0.02em] text-label-1 @[640px]:text-[32px]"
                        data-testid="chat-home-greeting"
                    >
                        {firstName ? `Bonjour ${firstName},` : 'Bonjour,'}
                    </h1>
                    <p className="mt-1 font-serif text-[20px] font-normal leading-snug tracking-[-0.015em] text-label-3 @[640px]:text-[24px]">
                        Que créons-nous aujourd&apos;hui ?
                    </p>
                </div>

                <div>{composer}</div>

                <div className="mt-3.5 flex flex-wrap items-center justify-center gap-1.5 @[780px]:-mx-10" data-testid="arcade-quick-pills">
                    {quickPills.map((pill) => (
                        <button
                            key={pill.id}
                            type="button"
                            data-testid={`arcade-pill-${pill.id}`}
                            onClick={() => onPickPill(pill)}
                            className="inline-flex h-7 items-center whitespace-nowrap rounded-full border border-hairline bg-surface px-3 text-xs font-medium text-label-2 transition-colors duration-150 hover:border-stroke hover:bg-fill-1 hover:text-label-1"
                        >
                            {pill.label}
                        </button>
                    ))}
                </div>
            </section>

            {/* Below-Hero Gallery: strictly 2 calm Claude tabs (Récents | Modèles) + responsive container grid */}
            <section className="mx-auto w-full max-w-[1040px] px-4 pb-16 @[640px]:px-8">
                <div className="mb-5 flex items-center gap-1" role="tablist" aria-label="Créations et modèles">
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'recents'}
                        onClick={() => setTab('recents')}
                        data-testid="chat-home-tab-recents"
                        className={cn(
                            'h-8 rounded-lg px-3 text-[13.5px] transition-colors duration-150',
                            tab === 'recents'
                                ? 'bg-fill-2 font-medium text-label-1'
                                : 'text-label-3 hover:bg-fill-1 hover:text-label-1',
                        )}
                    >
                        Récents
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'templates'}
                        onClick={() => setTab('templates')}
                        data-testid="chat-home-tab-templates"
                        className={cn(
                            'h-8 rounded-lg px-3 text-[13.5px] transition-colors duration-150',
                            tab === 'templates'
                                ? 'bg-fill-2 font-medium text-label-1'
                                : 'text-label-3 hover:bg-fill-1 hover:text-label-1',
                        )}
                    >
                        Styles de film
                    </button>
                </div>

                {tab === 'templates' ? (
                    <div className="grid gap-4" data-testid="chat-home-templates-grid">
                        <HomeFilmStyles
                            workspace={workspace}
                            onPick={(prompt, style) => pickTemplate({
                                id: style?.slug || 'new-style',
                                title: style?.name || 'Créer mon style',
                                thumbnail: style?.poster || null,
                                prompt,
                                creationMode: 'capsule',
                            })}
                        />
                    </div>
                ) : recentItems.length === 0 ? (
                    <EmptyState icon={Film} title="Aucune création récente">
                        Choisissez un style de film ou décrivez votre première vidéo ci-dessus pour démarrer.
                    </EmptyState>
                ) : (
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-6 @[520px]:grid-cols-2 @[820px]:grid-cols-3" data-testid="chat-home-recents-grid">
                        {recentItems.map((item) => (
                            <li key={item.key} className="min-w-0">
                                <ArtifactCard
                                    variant={item.isThread ? 'course' : 'media'}
                                    title={item.title}
                                    posterUrl={item.posterUrl}
                                    fallbackIcon={item.isThread ? MessageSquare : FileVideo}
                                    onClick={item.onClick}
                                    metaParts={item.meta ? [item.meta] : []}
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}

export function Composer({ text, setText, onSend, onStop, running = false, sending = false, models, model, effort, setModel, creationMode, setCreationMode, executionTarget = 'workstation', setExecutionTarget = null, aspectRatio = null, setAspectRatio = null, targetDurationS = null, setTargetDurationS = null, selectedTemplate = null, onSelectTemplate = null, workspace, conversationId = null, files = [], onFiles, onVideoUrlImported = null, onRemoveFile, onZoomFile, onEditLast, queued = [], onRemoveQueued, folder = null, onVoice, quote = '', onClearQuote = null, placeholderOverride = null, textareaRef = null }) {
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
    const videoFormat = usesVideoFormat(creationMode);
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

    // A "/" at the start lists the Arcade video templates that match what follows it, without blocking paths like /memories.
    const slash = text.startsWith('/') && !text.includes('\n') ? text.slice(1).toLowerCase() : null;
    const templateItems = (list) => list.map((t) => ({
        key: t.id || t.title,
        label: t.title,
        hint: `${t.software}${t.aspectRatio ? ` · ${t.aspectRatio}` : ''}`,
        icon: Film,
        prompt: t.prompt,
        aspectRatio: t.aspectRatio || null,
        durationS: t.durationS || null,
        creationMode: t.creationMode || null,
        template: t,
    }));
    // The slash menu listed the 14 templates of the old engine: a film now starts from a style, on the home.
    const slashMatches = [];
    const modeItems = setCreationMode ? CREATION_MODES().map((m) => ({
        key: `mode-${m.key}`,
        label: m.label,
        hint: creationMode === m.key ? 'Actif' : undefined,
        icon: m.icon,
        action: 'mode',
        modeKey: m.key,
    })) : [];
    const items = slashMatches.length > 0
        ? [{ section: __('Request templates') }, ...slashMatches]
        : plus
            ? [
                { key: 'files', label: __('Add files and images'), hint: __('PDF, Office, images, audio, video…'), icon: Paperclip, action: 'files' },
                { key: 'chrome-capture', label: __('Record a Chrome tab'), hint: __('Native 60 fps · zero Cloudflare · AI montage'), icon: Monitor, action: 'chrome-capture' },
                ...(workspace?.id && conversationId ? [{ key: 'video-url', label: __('Import a video from a link'), hint: __('YouTube, Loom, Vimeo, Drive, SharePoint, MP4…'), icon: Link2, action: 'video-url' }] : []),
                ...(workspace?.id ? [{ key: 'knowledge', label: __('Add from Knowledge Base'), hint: __('SOPs, internal documents, files…'), icon: BookOpen, action: 'knowledge' }] : []),
                ...(workspace?.id ? [{ key: 'brand-kit', label: 'Brand Kit', hint: 'Charte graphique, couleurs, polices, voix', icon: Palette, action: 'brand-kit' }] : []),
                { key: 'inspiration', label: __('Explore inspiration'), hint: __('Templates, your tutorials, examples'), icon: Lightbulb, action: 'inspiration' },
                ...(modeItems.length > 0 ? [{ section: __('Creation mode') }, ...modeItems] : []),
            ]
            : [];
    const choosable = items.map((item, index) => (item.section ? -1 : index)).filter((i) => i >= 0);
    const open = items.length > 1;

    useEffect(() => {
        setActive(open ? choosable[0] ?? -1 : -1);
    }, [open, slash, plus]); // eslint-disable-line react-hooks/exhaustive-deps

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
            navigate('/app/brand-kit');
        } else if (item.action === 'inspiration') {
            navigate('/app/inspiration');
        } else if (item.action === 'mode') {
            setCreationMode?.(creationMode === item.modeKey ? null : item.modeKey);
            area.current?.focus();
        } else if (item.prompt) {
            setText(item.prompt);
            if (item.template) setActiveTemplate(item.template);
            if (item.aspectRatio && setAspectRatio) setAspectRatio(item.aspectRatio);
            if (item.durationS && setTargetDurationS) setTargetDurationS(item.durationS);
            if (item.creationMode && setCreationMode) setCreationMode(item.creationMode);
            area.current?.focus();
        }
    };

    const uploading = files.some((f) => f.uploading);
    const hasContent = text.trim() !== '' || files.length > 0;
    const ready = hasContent && !sending && !uploading;
    const showModeChip = Boolean(activeModeObj) && !activeTemplate;
    const showCloudGuide = cloudTargetSelected && cloudInfo !== null && cloudInfo.activeCount === 0;
    const hasTopTray = Boolean(activeTemplate) || showCloudGuide || files.length > 0 || queued.length > 0;

    return (
        <>
        <ChatComposer
            textareaRef={area}
            text={text}
            setText={(value) => { setText(value); setPlus(false); }}
            onSend={onSend}
            onStop={onStop}
            running={running}
            sending={sending}
            canSend={ready}
            quote={quote}
            onClearQuote={onClearQuote}
            ariaLabel={__('Your message')}
            placeholder={running
                ? __('Keep going: your messages are sent one after the other…')
                : (activeModeObj?.placeholder || placeholderOverride || 'Décrivez ce que vous voulez créer…')}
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
                if (open && e.key === 'Escape') {
                    e.preventDefault();
                    setPlus(false);
                    if (slash !== null) {
                        setText('');
                    }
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
                                className="inline-flex h-10 max-w-[260px] items-center gap-2 rounded-lg border border-hairline bg-fill-1 pl-1.5 pr-1 text-xs font-medium text-label-1"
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
                                <span className="h-4 w-px shrink-0 bg-hairline" aria-hidden />
                                <Box className="size-3.5 shrink-0 text-label-3" aria-hidden />
                                <button
                                    type="button"
                                    aria-label="Retirer ce modèle"
                                    onClick={() => setActiveTemplate(null)}
                                    data-testid="composer-clear-template"
                                    className="grid size-6 shrink-0 place-items-center rounded-md text-label-3 transition-colors hover:bg-fill-2 hover:text-label-1"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                            <button
                                type="button"
                                onClick={() => picker.current?.click()}
                                data-testid="composer-add-recording"
                                className="inline-flex h-10 items-center gap-2 rounded-lg border border-dashed border-stroke bg-surface px-3 text-xs font-medium text-label-2 transition-colors hover:border-separator hover:bg-fill-1 hover:text-label-1"
                            >
                                <span>Ajouter un média</span>
                                <span className="h-4 w-px bg-hairline" aria-hidden />
                                <Plus className="size-3.5" aria-hidden />
                            </button>
                        </div>
                    )}
                    {showCloudGuide && (
                        <div
                            className="flex min-w-0 flex-col gap-2 rounded-lg border border-primary/25 bg-fill-1/70 px-3 py-2 text-xs text-label-2 sm:flex-row sm:items-center sm:justify-between"
                            data-testid="composer-cloud-guide"
                        >
                            <div className="flex min-w-0 flex-1 items-start gap-2">
                                <Cloud className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />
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
                    {queued.length > 0 && (
                        <div className="flex flex-wrap items-center gap-1.5">
                            <ChatQueuedPills queued={queued} onRemove={onRemoveQueued} />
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
                            <span className="inline-flex h-7 items-center gap-1.5 rounded-md border border-hairline bg-fill-1 pl-2.5 pr-1 text-xs font-medium text-label-1">
                                <activeModeObj.icon className="size-3.5 text-label-2" aria-hidden />
                                <span>{activeModeObj.label}</span>
                                <button
                                    type="button"
                                    aria-label="Retirer le mode"
                                    onClick={() => setCreationMode?.(null)}
                                    className="grid size-5 place-items-center rounded-sm text-label-3 hover:bg-fill-2 hover:text-label-1"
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
                    {workspace?.id && <BrandKitDotPicker workspace={workspace} />}
                    {showExecutionTarget && <ExecutionTargetPicker value={executionTarget} onChange={setExecutionTarget} />}
                    {videoFormat && setAspectRatio && <AspectRatioPicker value={aspectRatio} onChange={setAspectRatio} />}
                    {videoFormat && setTargetDurationS && <DurationPicker value={targetDurationS} onChange={setTargetDurationS} />}
                    {folder}
                </>
            )}
            rightActions={(
                <>
                    <ModelPicker models={models} value={model} effort={effort} onChange={setModel} />
                    <ChatDictation
                        size="sm"
                        endpoint={`/api/workspaces/${workspace.id}/conversations/transcriptions`}
                        liveSessionEndpoint={`/api/workspaces/${workspace.id}/dictation/session`}
                        value={text}
                        onChange={setText}
                    />
                    <IconButton
                        size="sm"
                        label={__('Talk')}
                        onClick={onVoice}
                        disabled={running}
                    >
                        <AudioLines />
                    </IconButton>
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

/** One thread: what it showed, then its events, live while Claude answers. */
/** The messages of a thread as the server gives them, keeping one consolidated checklist per turn. */
function fromServer(thread) {
    const list = thread.messages.map((m) => ({
        ...m,
        // The server says it: a tool may wait for a click on a published course only (write_quiz).
        tool_calls: m.tool_calls.map((call) => ({ ...call, confirm: call.confirm === true })),
    }));
    // Consolidate duplicate checklists across multi-round tool calls within the same user turn.
    let latestStepsIdx = -1;
    for (let i = 0; i < list.length; i++) {
        if (list[i].role === 'user') {
            latestStepsIdx = -1;
            continue;
        }
        if (list[i].progress?.steps?.length) {
            if (latestStepsIdx >= 0) {
                list[latestStepsIdx] = {
                    ...list[latestStepsIdx],
                    progress: { ...list[latestStepsIdx].progress, steps: [] },
                };
            }
            latestStepsIdx = i;
        }
    }
    return list;
}

const DRAFT_KEY = (id) => `chat-draft:${id}`;
const readDraft = (id) => {
    try {
        return localStorage.getItem(DRAFT_KEY(id)) || '';
    } catch {
        return '';
    }
};
const saveDraft = (id, value) => {
    try {
        if (value) {
            localStorage.setItem(DRAFT_KEY(id), value);
        } else {
            localStorage.removeItem(DRAFT_KEY(id));
        }
    } catch {
        // Storage unavailable.
    }
};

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

function Thread({ workspace, user, id, thread, title, canvas, canvasVideoOpen, onCanvas, onRequest, tick, request, onLive, onOpen, onAddToCourse }) {
    const { reload, openMemory } = useConversations();
    const location = useLocation();
    const navigate = useNavigate();
    const path = `/api/workspaces/${workspace.id}/conversations/${id}`;
    const [messages, setMessages] = useState(null);
    const [running, setRunning] = useState(false);
    const [reconnecting, setReconnecting] = useState(false);
    const [error, setError] = useState(null);
    const [editingId, setEditingId] = useState(null);
    const [zoomFile, setZoomFile] = useState(null);
    // A template or a former request arrives written in the composer; otherwise restore persisted draft.
    const [text, setText] = useState(() => readDraft(id) || location.state?.draft || '');
    const [quote, setQuote] = useState('');
    const [sending, setSending] = useState(false);
    const models = useModels(workspace);
    const [model, setModel] = useState(DEFAULT_MODEL);
    const [effort, setEffort] = useState(null);
    const [creationMode, setCreationMode] = useState(() => location.state?.creationMode || null);
    const [executionTarget, setExecutionTarget] = useState(() => location.state?.executionTarget || 'workstation');
    const [aspectRatio, setAspectRatio] = useState(() => location.state?.aspectRatio || null);
    const [targetDurationS, setTargetDurationS] = useState(() => location.state?.durationS || null);
    const [selectedTemplate, setSelectedTemplate] = useState(() => location.state?.template || null);
    const [targetLesson, setTargetLesson] = useState(() => location.state?.targetLesson || readTargetLesson(id));
    const [placingTarget, setPlacingTarget] = useState(false);
    const [files, setFiles] = useState(() => (Array.isArray(location.state?.initialFiles)
        ? location.state.initialFiles
            .filter((f) => f && f.id)
            .map((f, idx) => ({ ...f, key: `init-${f.id}-${idx}`, uploading: false }))
        : []));
    const [videoJobs, setVideoJobs] = useState([]);
    // What the creator writes while Claude answers: sent one after the other.
    const [queued, setQueued] = useState([]);
    // A tool that ran (a click on a card included) changed the request: the bar reads it at once.
    const [ran, setRan] = useState(0);
    // Persistent app-wide live voice session (survives navigating across pages).
    const voiceSession = useVoice();
    const voiceHere = Boolean(
        (voiceSession?.active && voiceSession?.owner?.id === id)
        || (voiceSession?.needsNotice && voiceSession?.pendingConversationId === id),
    );
    const cursor = useRef(0);
    const source = useRef(null);
    const viewportRef = useRef(null);

    useEffect(() => {
        saveDraft(id, text);
    }, [id, text]);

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

    /** Reads the events from the last one seen; the browser reconnects by itself with Last-Event-ID. */
    const listen = useCallback(() => {
        close();
        const events = new EventSource(`${path}/events?after=${cursor.current}`);
        source.current = events;
        let droppedTimer = null;

        events.onopen = () => {
            setReconnecting(false);
            clearTimeout(droppedTimer);
        };
        events.onerror = () => {
            setReconnecting(true);
            clearTimeout(droppedTimer);
            // If SSE fails to recover within 4.5s (e.g. turn ended during disconnect), resync cleanly from GET.
            droppedTimer = setTimeout(() => {
                if (source.current !== events) {
                    return;
                }
                api('GET', path).then((fresh) => {
                    if (source.current !== events || fresh.last_event < cursor.current) return;
                    setMessages(fromServer(fresh));
                    setRan((n) => n + 1);
                    cursor.current = Math.max(cursor.current, fresh.last_event);
                    if (!fresh.running) {
                        setRunning(false);
                        close();
                        reload();
                    }
                }).catch(() => {});
            }, 4500);
        };

        for (const type of TYPES) {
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
                    return;
                }
                // The draft stays until the tool has run: the canvas then reads the version it made.
                if (type === 'tool-result' || type === 'finish' || type === 'error') {
                    onLive?.(null);
                }
                // Open the Studio Video Canvas automatically as soon as video generation begins.
                if (type === 'tool-call' && VIDEO_TOOLS.includes(data.name)) {
                    onOpen?.({ kind: 'video', drafting: data.name });
                }
                // What Claude wrote opens in the canvas once its tool ran.
                if (type === 'tool-result') {
                    setRan((n) => n + 1);
                }
                if (type === 'tool-result' && data.status === 'done' && data.name === 'write_document' && data.result?.id) {
                    onOpen?.({ kind: 'document', id: data.result.id });
                }
                if (type === 'tool-result' && data.status === 'done' && data.name === 'navigate_app' && data.result?.route) {
                    navigate(data.result.route);
                }
                if (type === 'tool-result' && VIDEO_TOOLS.includes(data.name)) {
                    onOpen?.({ kind: 'video', mediaId: data.result?.video_id || undefined, drafting: null });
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
                    onOpen?.({ kind: 'video', drafting: null });
                }
                setMessages((current) => applyEvent(current || [], type, data));
                if (type === 'title') {
                    reload();
                }
                if (type === 'finish') {
                    setRunning(false);
                    close();
                    reload();
                }
            });
        }
    }, [path, reload, onLive, onOpen, navigate]);

    useEffect(() => {
        let alive = true;
        setMessages(null);
        setError(null);
        viewportRef.current?.reset();
        api('GET', path).then((thread) => {
            if (!alive) {
                return;
            }
            setMessages(fromServer(thread));
            cursor.current = thread.last_event;
            setModel(thread.model || DEFAULT_MODEL);
            setEffort(thread.effort || null);
            if (thread.creation_mode) setCreationMode(thread.creation_mode);
            if (thread.execution_target) setExecutionTarget(thread.execution_target);
            if (thread.aspect_ratio) setAspectRatio(thread.aspect_ratio);
            if (thread.target_duration_s) setTargetDurationS(thread.target_duration_s);
            setRunning(thread.running);
            if (thread.running) {
                listen();
            }
        }).catch((e) => alive && setError(e));

        api('GET', `${path}/video-jobs`).then((res) => {
            if (alive && Array.isArray(res?.data)) {
                setVideoJobs(res.data);
            }
        }).catch(() => {});

        return () => {
            alive = false;
            close();
        };
    }, [path, listen]);

    // The request moved: what the platform wrote about it is read again, unless Claude is writing.
    const refresh = useCallback(() => {
        if (source.current) {
            return;
        }
        api('GET', path).then((thread) => {
            setMessages(fromServer(thread));
            cursor.current = Math.max(cursor.current, thread.last_event);
        }).catch(() => {});
    }, [path]);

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
                setMessages(fromServer(thread));
                setVideoJobs(jobs.data ?? []);
                setRunning(thread.running);
                cursor.current = thread.last_event;
                if (thread.running && !source.current) listen();
                if (!thread.running) close();
                setRan((n) => n + 1);
            } catch { /* SSE retries independently. Never replay a paid POST. */ }
        };
        window.addEventListener('online', restore);
        return () => { active = false; window.removeEventListener('online', restore); };
    }, [path, listen]);

    const post = async (value, attached, videoJobId) => {
        setSending(true);
        try {
            // The model sent is one the plan offers: the picker shows no other.
            const offered = models?.find((m) => m.key === model) || models?.find((m) => m.key === DEFAULT_MODEL) || models?.[0];
            const chosen = offered && (offered.efforts.includes(effort) ? effort : offered.default_effort);
            const sent = await api('POST', `${path}/messages`, videoJobId ? { course_from_video: videoJobId } : {
                text: value,
                model: offered?.key,
                effort: chosen || undefined,
                creation_mode: creationMode || undefined,
                execution_target: creationMode === 'tutorial' ? executionTarget : undefined,
                aspect_ratio: usesVideoFormat(creationMode) ? aspectRatio ?? null : null,
                target_duration_s: usesVideoFormat(creationMode) ? targetDurationS ?? null : null,
                files: attached.map((f) => f.id),
            });
            cursor.current = Math.max(cursor.current, sent.after);
            if (attached === files) {
                setText('');
                saveDraft(id, '');
                setFiles([]);
                setSelectedTemplate(null);
            }
            viewportRef.current?.pin();
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('The assistant is still answering. Wait for the end of the answer.') : humanError(e));
        } finally {
            setSending(false);
        }
    };

    const send = (event) => {
        event?.preventDefault();
        const rawValue = text.trim();
        if ((!rawValue && files.length === 0) || sending || files.some((f) => f.uploading)) {
            return;
        }
        const value = quote ? `> ${quote}\n\n${rawValue}`.trim() : rawValue;
        if (quote) {
            setQuote('');
        }
        if (running) {
            setQueued((now) => [...now, { text: value, files }]);
            setText('');
            saveDraft(id, '');
            setFiles([]);
            return;
        }
        post(value, files);
    };

    // The answer is over: the next message of the queue goes.
    useEffect(() => {
        if (!running && !sending && queued.length > 0) {
            const [next, ...rest] = queued;
            setQueued(rest);
            post(next.text, next.files);
        }
    }, [running, sending, queued]); // eslint-disable-line react-hooks/exhaustive-deps

    const stop = async () => {
        try {
            await api('POST', `${path}/stop`);
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    // Esc stops an active answer cleanly (when no dialog/menu is open).
    useEffect(() => {
        if (!running) {
            return undefined;
        }
        const onKey = (event) => {
            if (event.key === 'Escape' && !document.querySelector('[role="dialog"], [role="menu"]')) {
                stop();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [running]); // eslint-disable-line react-hooks/exhaustive-deps

    const regenerate = async (overrideModel = null, overrideEffort = null) => {
        try {
            const payload = overrideModel ? { model: overrideModel, ...(overrideEffort ? { effort: overrideEffort } : {}) } : {};
            const again = await api('POST', `${path}/regenerate`, payload);
            if (overrideModel) {
                setModel(overrideModel);
                setEffort(overrideEffort || null);
            }
            cursor.current = Math.max(cursor.current, again.after);
            viewportRef.current?.pin();
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('The assistant is still answering. Wait for the end of the answer.') : humanError(e));
        }
    };

    const editMessage = async (messageId, newText) => {
        setEditingId(null);
        try {
            const res = await api('PATCH', `${path}/messages/${messageId}`, { text: newText });
            cursor.current = Math.max(cursor.current, res.after);
            viewportRef.current?.pin();
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('The assistant is still answering. Wait for the end of the answer.') : humanError(e));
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
            cursor.current = Math.max(cursor.current, answer.after);
            if (decision === 'confirm' && (call.name === 'render_2d_video' || call.name === 'mount_video')) {
                setRan((n) => n + 1);
                onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: null });
            }
            if (answer.answering) {
                setRunning(true);
                listen();
                return;
            }
            // No turn of Claude: a card of the voice, or one of several. The voice mode tells GPT.
            setMessages((now) => applyEvent(now, 'tool-result', answer.tool_call));
            setRan((n) => n + 1);
            voiceSession?.notifyDecided(answer.tool_call);
        } catch (e) {
            toast.error(e.code === 'tool_call_decided' ? __('This action was already decided.') : humanError(e));
        }
    };

    // Bridge persistent VoiceProvider events into this mounted thread + Studio Canvas.
    // Throttle sidebar reload to at most once every 15s during live voice calls to avoid request storms.
    const lastVoiceSidebarReload = useRef(0);
    const registerVoiceSink = voiceSession?.registerSink;
    useEffect(() => {
        if (!registerVoiceSink) return undefined;
        return registerVoiceSink(id, {
            onToolStart: (call) => {
                if (VIDEO_TOOLS.includes(call.name)) {
                    onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: call.name });
                }
            },
            onEvent: (type, data) => {
                setMessages((now) => applyEvent(now || [], type, data));
                if (type === 'tool-result' || type === 'confirmation') {
                    setRan((n) => n + 1);
                }
                if (type === 'tool-result' && data.status === 'done' && data.name === 'write_document' && data.result?.id) {
                    onOpen?.({ kind: 'document', id: data.result.id });
                }
                if (type === 'tool-result' && data.status === 'done' && data.name === 'update_scenario') {
                    onOpen?.({ kind: 'scenario' });
                }
                if (type === 'tool-result' && VIDEO_TOOLS.includes(data.name)) {
                    onOpen?.({ kind: 'video', mediaId: data.result?.video_id || request?.video?.id || undefined, drafting: null });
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
    }, [registerVoiceSink, id, onOpen, reload, request?.video?.id]);

    if (error) {
        return <div className="p-6"><LoadError error={error} retry={() => window.location.reload()} /></div>;
    }
    if (!messages) {
        return <div className="p-6"><Loading /></div>;
    }

    const targetBanner = targetLesson ? (
        <div
            className="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-[var(--ds-radius-card)] border border-[color-mix(in_srgb,var(--ds-brand)_28%,transparent)] bg-[var(--ds-surface-2)] px-3 py-2 text-xs"
            data-testid="chat-target-lesson-banner"
        >
            <div className="flex min-w-0 items-center gap-2">
                <GraduationCap className="size-4 shrink-0 text-primary" />
                <span className="truncate text-label-1">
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
                    className="inline-flex h-6 items-center gap-1 rounded-md border border-hairline bg-surface px-2 text-[11px] font-medium text-label-2 hover:text-label-1"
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

    const activeVideoJobs = videoJobs.filter((j) => ['queued', 'uploading', 'running'].includes(j.status));
    const videoJobBanner = activeVideoJobs.length > 0 ? (
        <div className="mb-2 grid gap-1.5" data-testid="chat-video-vision-banner">
            {activeVideoJobs.map((job) => {
                const modeLabel = job.mode === 'training'
                    ? 'Module de formation'
                    : job.mode === 'reference'
                        ? 'Référence de style'
                        : job.mode === 'qa'
                            ? 'Contrôle qualité'
                            : 'Analyse vidéo';
                return (
                    <div key={job.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-hairline bg-fill-1/70 px-3 py-2 text-xs">
                        <div className="flex min-w-0 flex-1 items-center gap-2">
                            <BoxLoader />
                            <Badge variant="outline" className="shrink-0 whitespace-nowrap text-[10px]">{modeLabel}</Badge>
                            {job.persistent && (
                                <Badge variant="outline" className="shrink-0 whitespace-nowrap text-[10px]">Mode persistant</Badge>
                            )}
                            <span className="min-w-0 truncate font-medium text-label-1">{job.attachment_name}</span>
                        </div>
                        <span className="truncate text-label-3">{job.status === 'uploading' && job.attempts > 1 ? `Reprise de l’envoi · essai ${job.attempts}` : job.progress_label || 'Visionnage en cours…'}</span>
                    </div>
                );
            })}
        </div>
    ) : null;

    const composer = voiceHere ? (
        <VoiceConsole
            onOpenVideo={() => onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: voiceSession?.activeTool?.name || null })}
        />
    ) : (
        <div>
            {targetBanner}
            {videoJobBanner}
            {!activeVideoJobs.length && videoJobs.some(j => j.status === 'completed') && (
                <details className="mb-2 text-xs text-label-2">
                    <summary className="cursor-pointer">Analyses vidéo et crédits</summary>
                    {videoJobs.filter(j => j.status === 'completed').map(j => (
                        <p key={j.id} className="break-words">{j.attachment_name} · {j.credits_charged == null ? 'Coût indisponible' : `${Number(j.credits_charged).toLocaleString('fr-FR', { maximumFractionDigits: 6 })} crédits`}
                            {j.media_status === 'unavailable' ? ' · Montage indisponible' : j.asset_id ? ' · Montage associé' : j.media_status === 'waiting' ? ' · Montage non confirmé' : ''}
                        </p>
                    ))}
                </details>
            )}
            <Composer
                onVoice={() => voiceSession?.start({ id, path, title: title || __('New conversation') })}
                folder={thread?.folder_id ? <FolderPicker workspace={workspace} thread={thread} /> : null}
                text={text}
                setText={setText}
                onSend={send}
                onStop={stop}
                queued={queued}
                onRemoveQueued={(idx) => setQueued((now) => now.filter((_, i) => i !== idx))}
                running={running}
                sending={sending}
                models={models}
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
        .findLast((call) => call.name === 'write_document' && call.status === 'done' && call.result?.id);
    const toggleCanvas = () => onCanvas(latestDocument?.result.id);
    const docCount = messages.reduce(
        (acc, m) => acc + (m.tool_calls || []).filter((c) => c.status === 'done' && CANVAS_TOOLS.includes(c.name)).length,
        0,
    ) + (request?.video?.id ? 1 : 0);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {messages.length === 0 ? (
                <ChatHeader
                    compact
                    left={<UnfoldSidebar />}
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
                                    <span className="pointer-events-none absolute top-0.5 right-0.5 grid min-w-4 place-items-center rounded-full bg-primary px-1 text-[10px] font-semibold leading-4 text-primary-foreground tabular-nums">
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
                    left={(
                        <>
                            <UnfoldSidebar />
                            {thread ? (
                                <ThreadMenu
                                    thread={thread}
                                    trigger={(
                                        <DropdownMenuTrigger className="flex min-w-0 items-center gap-1 rounded-md px-2 py-1 text-base text-label-1 transition-colors duration-150 hover:bg-fill-1 data-[state=open]:bg-fill-1">
                                            <span className="truncate">{title || __('New conversation')}</span>
                                            <ChevronDown className="size-4 shrink-0 text-label-3" />
                                        </DropdownMenuTrigger>
                                    )}
                                />
                            ) : <p className="min-w-0 truncate px-2 text-base text-label-1">{title || __('New conversation')}</p>}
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
                                    <span className="pointer-events-none absolute top-1 right-1 grid min-w-4 place-items-center rounded-full bg-primary px-1 text-[10px] font-semibold leading-4 text-primary-foreground tabular-nums">
                                        {docCount}
                                    </span>
                                )}
                            </div>
                        </>
                    )}
                />
            )}

            {messages.length === 0 ? (
                <ArcadeChatHome
                    user={user}
                    workspace={workspace}
                    currentThreadId={id}
                    composer={composer}
                    onPickTemplate={(t) => {
                        setSelectedTemplate(t);
                        setText(t.prompt);
                        if (t.aspectRatio) setAspectRatio(t.aspectRatio);
                        if (t.durationS) setTargetDurationS(t.durationS);
                        if (t.creationMode) setCreationMode(t.creationMode);
                    }}
                    onPickPill={(pill) => {
                        setText(pill.prompt);
                        setSelectedTemplate({
                            id: pill.templateId || pill.id,
                            title: pill.label,
                            thumbnail: pill.thumbnail,
                        });
                        if (pill.aspectRatio) setAspectRatio(pill.aspectRatio);
                        if (pill.durationS) setTargetDurationS(pill.durationS);
                        if (pill.creationMode) setCreationMode(pill.creationMode);
                    }}
                />
            ) : (
                <ChatThreadViewport
                    viewportRef={viewportRef}
                    scrollKey={messages}
                    composer={composer}
                    onQuote={(quoted) => setQuote(quoted)}
                    statusBanner={(
                        <>
                            {reconnecting && (
                                <div className="mb-1.5 flex items-center justify-center gap-1.5 text-xs text-warning" role="status" data-testid="sse-reconnecting">
                                    <WifiOff className="size-3.5" />
                                    Reconnexion au flux en cours…
                                </div>
                            )}
                            {/* What the request stands at and what to say next, on one line: the thread keeps its height. */}
                            <div className="mb-1.5 flex flex-wrap items-center gap-1.5 empty:hidden">
                                <RequestProgress path={path} workspace={workspace} onChange={refresh} onRequest={onRequest} tick={tick + ran} />
                            </div>
                        </>
                    )}
                    footerHint={!voiceHere && running
                        ? __('The assistant is answering. You can close this page: the answer goes on.')
                        : null}
                >
                    {(() => {
                        const visibleMessages = messages.filter(hasMessageContent);
                        const lastAssistant = messages.findLast((m) => m.role === 'assistant');
                        const lastVideoReady = messages.findLast((m) => m.note && m.text.startsWith(VIDEO_READY));
                        const pendingCard = messages.some((m) => m.tool_calls?.some((c) => c.confirm && c.status === 'pending'));
                        return visibleMessages.map((message, idx) => (
                            <Message
                                key={message.id}
                                className={messageSpacing(visibleMessages[idx - 1], message)}
                                message={message}
                                onDecide={decide}
                                running={running}
                                models={models}
                                hasPendingCard={pendingCard}
                                last={!running && message === lastAssistant}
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
                                requestId={request?.id}
                                targetLesson={targetLesson}
                                onAddToCourse={onAddToCourse}
                                onPlaceInTarget={placeVideoInTargetLesson}
                                placingTarget={placingTarget}
                            />
                        ));
                    })()}
                    {!running && (
                        <Preparing
                            video={request?.video}
                            request={request}
                            hidden={canvasVideoOpen}
                            onOpenVideo={request?.video?.id ? () => onOpen?.({ kind: 'video', mediaId: request.video.id }) : null}
                        />
                    )}
                    {/* No suggestion while a card waits for its click, nor while the video is prepared: the card is the answer. */}
                    {!running && !videoPhase(request?.video, request) && messages.at(-1)?.role === 'assistant' && !messages.some((m) => m.tool_calls?.some((c) => c.confirm && c.status === 'pending')) && (
                        <Suggestions
                            request={request}
                            videoJobs={videoJobs}
                            messages={messages}
                            onPick={(said, jobId) => post(said, [], jobId)}
                            disabled={sending}
                        />
                    )}
                </ChatThreadViewport>
            )}
            {zoomFile && (
                <div
                    role="dialog"
                    aria-modal="true"
                    className="fixed inset-0 z-50 flex items-center justify-center bg-[var(--ds-scrim)] p-4 backdrop-blur-xs"
                    onClick={() => setZoomFile(null)}
                >
                    <div className="relative max-h-[90vh] max-w-5xl" onClick={(e) => e.stopPropagation()}>
                        <button
                            type="button"
                            onClick={() => setZoomFile(null)}
                            aria-label="Fermer"
                            className="absolute -top-10 right-0 grid size-8 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)] hover:bg-[var(--ds-surface-3)]"
                        >
                            <X className="size-4" />
                        </button>
                        <img src={zoomFile.url} alt={zoomFile.name} className="max-h-[85vh] max-w-full rounded-[var(--ds-radius-menu)] object-contain shadow-[var(--ds-shadow-popover)]" />
                    </div>
                </div>
            )}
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

    // A new version of the same document reads again: `stamp` changes.
    const open = useCallback((next) => setTarget({ ...next, stamp: Date.now() }), []);

    const writing = useRef(null);
    const onLive = useCallback((draft) => {
        if (draft) {
            setTarget((t) => (draft.name === 'update_scenario'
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
        if (opened.current !== id) {
            if (data?.video?.id) {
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
        return <div className="p-6"><Forbidden /></div>;
    }
    if (!id) {
        return <div className="p-6"><Loading /></div>;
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
                    onCanvas={(documentId) => setTarget((t) => (t
                        ? null
                        : request?.video?.id
                            ? { kind: 'video', mediaId: request.video.id, stamp: Date.now() }
                            : { kind: request?.version ? 'scenario' : 'document', id: request?.version ? null : documentId || null, stamp: Date.now() }))}
                    onOpen={open}
                    onRequest={onRequest}
                    tick={tick}
                    request={request}
                    onLive={onLive}
                    onAddToCourse={setCourseDialogTarget}
                />
            </section>
            {target && (
                <Suspense fallback={<aside className="w-full border-l border-hairline bg-surface md:w-[min(48vw,660px)]" />}>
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
                        onClose={() => setTarget(null)}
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
