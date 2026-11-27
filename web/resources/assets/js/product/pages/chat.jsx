import { Suspense, lazy, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import { ArrowDown, ArrowUp, ArrowUpRight, AudioLines, Brain, Building2, Captions, Check, Clapperboard, Download, Film, GraduationCap, ListOrdered, Upload, ChevronDown, CircleAlert, CircleCheck, Info, Clock, Copy, CornerDownRight, File, FileAudio, FileImage, FilePen, FileText, FileVideo, Folder, Lightbulb, Loader2, Mic, MonitorSmartphone, PanelRight, Paperclip, Pencil, Plus, Radio, RotateCcw, Sparkles, Square, ThumbsDown, ThumbsUp, WifiOff, X } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { markdownToHtml, markdownToProductHtml } from '../../base/markdown';
import { ActivityProgress, CitationsBar, CompactionDivider, GeneratedMediaGallery, GeneratedSandboxFiles } from './ChatActivity';
import { QuestionCard } from './QuestionCard';
import { Forbidden, LoadError, Loading } from '../common';
import { api, cn, humanError, upload } from '../lib';
import { ThreadMenu, UnfoldSidebar, useConversations, useSession } from '../shell';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Badge, badgeLink } from '../ui/misc';
import { InspirationButton } from './inspiration';
import { InspirationMasonry } from './StyleGallery';
import { templates } from '../templates';
import { parsePartial } from '../canvas/scenario-doc.js';
import { VoiceConsole, useVoice } from './VoiceMode.jsx';
// The editor of the canvas is loaded when the canvas opens, not with the thread.
const Canvas = lazy(() => import('../canvas/Canvas.jsx').then((m) => ({ default: m.Canvas })));
const VIDEO_READY = 'La vidéo est prête';
/** Video production tools whose draft, preview, and final playback live in the Canvas panel. */
const VIDEO_TOOLS = ['prepare_voiceover', 'generate_music', 'fetch_stock_media', 'generate_scene_images', 'generate_scene_videos', 'draft_2d_scene', 'draft_2d_video', 'render_2d_video', 'mount_video'];
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger } from '../ui/dropdown-menu';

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
    find_tutorials: __('Library searched'),
    build_course: __('Build the course'),
    manage_course_lessons: __('Programme mis à jour'),
    publish_course: __('Publish the course'),
    read_course: __('Course read'),
    write_quiz: __('Write the quiz'),
    set_course_rules: __('Change the rules of the course'),
    build_path: __('Build the path'),
    who_is_late: __('Who is late'),
    list_learner_questions: __('Questions left unanswered'),
    assign_course: __('Assign the course'),
    send_to_learners: __('Send to the employees'),
    post_announcement: __('Publish the announcement'),
    open_questions: __('Questions waiting'),
    edit_video: __('Video retouched'),
    mount_video: __('Mount the video'),
    retouch_in_openscreen: __('Retouch in OpenScreen'),
    draft_2d_scene: 'Scène animée réalisée',
    draft_2d_video: 'Vidéo animée préparée',
    draft_webinar: 'Webinaire live préparé',
    fetch_stock_media: 'Banque photo préparée',
    prepare_voiceover: 'Voix off & timings Whisper prêts',
    generate_music: 'Bande-son composée',
    generate_scene_videos: 'Plans vidéo générés',
    generate_scene_images: 'Visuels studio générés',
    render_2d_video: 'Rendre la vidéo finale',
    memory: 'Mémoire de l\'entreprise',
    web_search: 'Recherche web',
    web_fetch: 'Lecture de page web',
    code_execution: 'Analyse et calcul',
    bash_code_execution: 'Analyse et calcul',
    text_editor_code_execution: 'Édition de fichier',
    list_app_endpoints: 'Capacités de l\'application',
    call_app_api: 'Action dans l\'application',
    navigate_app: 'Ouverture d\'un écran',
    update_progress: 'Suivi des étapes',
});

const toolLabel = (name) => toolLabels()[name] || name;

/** What Claude, direct, is for: the three are always on top of the picker. */
const claudeModes = () => ({
    'claude-haiku-5-5': [__('Fast'), __('Short answers, at the lowest cost')],
    'claude-sonnet-5-5': [__('Standard'), __('The balance, by default')],
    'claude-opus-5-5': [__('Deep'), __('For complex software and long scenarios')],
});
const DEFAULT_MODEL = 'claude-sonnet-5-5';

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
function useModels(workspace) {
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
                className="flex h-9 min-w-0 items-center gap-1 rounded-md px-2 text-sm transition-colors duration-150 hover:bg-fill-1"
                aria-label={__('Choose the model')}
            >
                <span className="truncate text-label-1">{current.name}</span>
                {chosenEffort && <span className="text-label-3">{effortLabels()[chosenEffort] || chosenEffort}</span>}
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
            <DropdownMenuTrigger
                className="flex h-9 min-w-0 max-w-44 items-center gap-1.5 rounded-lg px-2 text-sm text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 [&_svg]:size-4 [&_svg]:shrink-0"
                aria-label={__('Choose a folder')}
            >
                <Folder /><span className="truncate">{current ? current.name : __('Folder')}</span>
            </DropdownMenuTrigger>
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

const fileIcons = { image: FileImage, pdf: FileText, text: FileText, office: FileText, audio: FileAudio, video: FileVideo, other: File };

function formatBytes(bytes) {
    if (!bytes) return '';
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} Mo`;
    if (bytes >= 1024) return `${Math.round(bytes / 1024)} ko`;
    return `${bytes} o`;
}

/** A file shown in a message or waiting in the composer (with image thumbnails, size, zoom & download). */
function FileChip({ file, onRemove, onZoom }) {
    const Icon = fileIcons[file.kind] || File;
    const thumb = file.kind === 'image' ? (file.preview || file.url) : null;
    if (thumb) {
        return (
            <span className="group/img relative inline-flex overflow-hidden rounded-xl border border-stroke bg-surface shadow-xs" data-testid="file-thumb">
                <button
                    type="button"
                    onClick={() => onZoom?.({ url: thumb, name: file.name })}
                    className="block focus:outline-none"
                    title={file.name}
                >
                    <img src={thumb} alt={file.name} className={cn('h-16 w-24 object-cover transition', file.uploading && 'opacity-60')} />
                </button>
                {file.uploading && (
                    <span className="pointer-events-none absolute inset-0 grid place-items-center bg-black/25">
                        <Loader2 className="size-4 animate-spin text-white" />
                    </span>
                )}
                {onRemove && (
                    <button
                        type="button"
                        onClick={onRemove}
                        aria-label={__('Remove the file')}
                        className="absolute top-1 right-1 grid size-5 place-items-center rounded-full bg-black/60 text-white hover:bg-black/80"
                    >
                        <X className="size-3" />
                    </button>
                )}
            </span>
        );
    }
    return (
        <span className="inline-flex h-8 max-w-64 items-center gap-1.5 rounded-md border border-stroke bg-surface px-2 text-xs text-label-2">
            {file.uploading ? <Loader2 className="size-4 shrink-0 animate-spin" /> : <Icon className="size-4 shrink-0" />}
            <span className="truncate text-label-1">{file.name}</span>
            {file.size > 0 && <span className="shrink-0 text-[11px] text-label-4">{formatBytes(file.size)}</span>}
            {!onRemove && file.url && (
                <a
                    href={`${file.url}?download=1`}
                    download={file.name}
                    aria-label={`Télécharger ${file.name}`}
                    className="grid size-5 shrink-0 place-items-center rounded-sm text-label-3 hover:bg-fill-1 hover:text-label-1"
                >
                    <Download className="size-3.5" />
                </a>
            )}
            {onRemove && (
                <button type="button" onClick={onRemove} aria-label={__('Remove the file')} className="grid size-5 shrink-0 place-items-center rounded-sm hover:bg-fill-1">
                    <X className="size-3.5" />
                </button>
            )}
        </span>
    );
}

/** The dictation: the browser records, Whisper on our server writes. */
function Dictation({ workspace, onText }) {
    const [state, setState] = useState('idle');
    const recorder = useRef(null);

    const start = async () => {
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const chunks = [];
            const media = new MediaRecorder(stream);
            media.ondataavailable = (e) => chunks.push(e.data);
            media.onstop = async () => {
                stream.getTracks().forEach((t) => t.stop());
                setState('writing');
                try {
                    const form = new FormData();
                    form.append('audio', new Blob(chunks, { type: media.mimeType || 'audio/webm' }), 'dictee.webm');
                    const { text } = await upload(`/api/workspaces/${workspace.id}/conversations/transcriptions`, form);
                    if (text) {
                        onText(text);
                    }
                } catch (e) {
                    toast.error(e.code === 'transcription_unavailable' ? __('Dictation is not available on this server.') : humanError(e));
                } finally {
                    setState('idle');
                }
            };
            recorder.current = media;
            media.start();
            setState('recording');
        } catch {
            toast.error(__('The microphone could not be opened. Check the permission of the browser.'));
        }
    };

    if (state === 'writing') {
        return <IconButton label={__('Writing what you said…')} disabled><Loader2 className="animate-spin" /></IconButton>;
    }
    return state === 'recording'
        ? <IconButton label={__('Stop and write')} onClick={() => recorder.current?.stop()} className="text-destructive"><Square className="fill-current" /></IconButton>
        : <IconButton label={__('Dictate')} onClick={start}><Mic /></IconButton>;
}

/** The width of the thread and of its composer. */
const COLUMN = 'mx-auto w-full max-w-[768px] px-4';

let mermaidLoader = null;
function loadMermaid() {
    if (!mermaidLoader) {
        mermaidLoader = import('mermaid').then((m) => m.default || m);
    }
    return mermaidLoader;
}

function Markdown({ text, scope = '' }) {
    const ref = useRef(null);
    const html = useMemo(() => markdownToProductHtml(text || '', scope), [text, scope]);

    // Lazily render any ```mermaid``` blocks into crisp inline SVG diagrams without adding to initial bundle.
    useEffect(() => {
        const root = ref.current;
        if (!root) {
            return undefined;
        }
        const blocks = [...root.querySelectorAll('.mermaid-block[data-mermaid]')];
        if (blocks.length === 0) {
            return undefined;
        }
        let cancelled = false;
        loadMermaid().then(async (mermaid) => {
            if (cancelled) return;
            const dark = document.documentElement.dataset.mode === 'dark';
            mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', theme: dark ? 'dark' : 'neutral' });
            for (let i = 0; i < blocks.length; i++) {
                if (cancelled) return;
                const el = blocks[i];
                const source = decodeURIComponent(el.getAttribute('data-mermaid') || '');
                const canvas = el.querySelector('.mermaid-canvas');
                if (!source.trim() || !canvas) continue;
                try {
                    const id = `mmd-${String(scope || 'm').replace(/[^a-z0-9]/gi, '')}-${i}-${Math.random().toString(36).slice(2, 7)}`;
                    const { svg } = await mermaid.render(id, source);
                    if (!cancelled && canvas) {
                        canvas.innerHTML = svg;
                    }
                } catch {
                    // Partial diagram while streaming or invalid syntax: keep clean fallback source.
                }
            }
        }).catch(() => {});
        return () => { cancelled = true; };
    }, [html, scope]);

    const onClick = useCallback(async (event) => {
        const btn = event.target?.closest?.('.code-copy');
        if (!btn) {
            return;
        }
        const raw = btn.getAttribute('data-code') || '';
        try {
            await navigator.clipboard.writeText(decodeURIComponent(raw));
            const prev = btn.textContent;
            btn.textContent = '✓ Copié';
            setTimeout(() => { btn.textContent = prev; }, 1600);
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    }, []);
    // markdownToProductHtml renders without raw HTML and sanitizes what it renders.
    return <div ref={ref} className="prose-thread break-words" onClick={onClick} dangerouslySetInnerHTML={{ __html: html }} />;
}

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
                    dangerouslySetInnerHTML={{ __html: markdownToHtml(input?.body ?? '') }}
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
            ? api('GET', `${base}/library`).then((r) => Object.fromEntries(r.data.map((t) => [t.request_id, t.title])))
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
    const lessonBadge = { planned: __('À produire'), text: __('Texte'), quiz: __('Quiz'), link: __('Lien'), tutorial: __('Vidéo') };
    return (
        <div className="grid gap-2 text-sm" data-testid="course-plan">
            <p className="font-medium text-label-1">{call.input?.title}</p>
            {(call.input?.sections || []).map((section, i) => (
                <div key={i}>
                    <p className="text-label-2">{section.title}</p>
                    <ol className="ml-5 list-decimal text-label-3">
                        {Array.isArray(section.lessons)
                            ? section.lessons.map((l, j) => {
                                const missing = l.type === 'tutorial' && known && !known[l.request_id];
                                const label = l.title || (l.type === 'tutorial' && known ? known[l.request_id] || __('Tutorial not found in the library') : l.type);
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
                                <li key={j} className={cn(known && !known[id] && 'text-destructive')}>
                                    {known ? known[id] || __('Tutorial not found in the library') : id}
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
        : [retouch?.title_url && [retouch.title_url, __('Title screen')], retouch?.caption_url && [retouch.caption_url, __('Subtitles')]].filter(Boolean);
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
                                    <button
                                        key={label}
                                        type="button"
                                        onClick={openCanvas}
                                        title={`Ouvrir ${label} dans le canvas`}
                                        className="overflow-hidden rounded-lg border border-hairline bg-fill-1 transition hover:border-primary/40"
                                    >
                                        <img src={url} alt={label} className="h-24 w-full object-contain" />
                                    </button>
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
            // One line that shrinks with the column: the title gives way, never the width of the thread.
            <div className="mt-2 flex min-h-10 min-w-0 items-center gap-2 rounded-xl bg-fill-1/60 px-3 py-1.5 text-sm first:mt-0" data-testid="confirmation">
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
        <div className="mt-3 grid gap-3 rounded-xl border border-primary/25 bg-surface p-4 shadow-[0_1px_2px_rgba(0,0,0,0.04)] first:mt-0" data-testid="confirmation">
            <div className="flex items-center gap-2 text-sm">
                <CircleAlert className="size-[18px] text-primary" />
                <p className="font-semibold">{toolLabel(call.name)}</p>
                {call.input?.version && <Badge variant="outline">{__('Version :n', { n: call.input.version })}</Badge>}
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
                    {call.name === 'call_app_api' && <AppApiOfCard call={call} />}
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
const PAGE_TOOLS = { open_questions: () => __('See the questions'), who_is_late: () => __('See the tracking'), list_learner_questions: () => __('Make them tutorials') };

/** The cards that show the course they make or publish. */
const COURSE_CARDS = ['build_course', 'publish_course', 'write_quiz', 'set_course_rules'];

/** The tools whose work opens in the canvas: a card in the thread, as « File created » in Avatawork. */
const CANVAS_TOOLS = ['write_document', 'update_scenario'];

function DocumentCard({ call, onOpen }) {
    const scenario = call.name === 'update_scenario';
    const done = call.status === 'done';
    const title = scenario ? __('Scenario of the tutorial') : (call.result?.title || call.input?.title || __('Document'));
    const size = call.result?.size;
    const open = () => {
        if (scenario) {
            onOpen?.({ kind: 'scenario' });
        } else if (call.result?.id) {
            onOpen?.({ kind: 'document', id: call.result.id });
        }
    };
    return (
        <button
            type="button"
            onClick={open}
            disabled={!done}
            className="mt-2 flex w-full max-w-[380px] items-center gap-3 rounded-xl border border-stroke bg-surface px-3 py-2.5 text-left transition-colors duration-150 hover:bg-fill-1 disabled:cursor-default first:mt-0"
            data-testid="document-card"
        >
            {call.status === 'running' ? <Loader2 className="size-5 shrink-0 animate-spin text-label-3" /> : <FileText className="size-5 shrink-0 text-label-2" />}
            <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium text-label-1">{title}</span>
                <span className="block text-xs text-label-3">
                    {call.status === 'failed'
                        ? <span className="text-destructive">{call.result?.shown || call.result?.error || __('failed')}</span>
                        : call.status === 'running'
                            ? __('Being written…')
                            : <>MARKDOWN{call.result?.version ? ` · ${__('Version :n', { n: call.result.version })}` : ''}{size ? ` · ${(size / 1000).toLocaleString(undefined, { maximumFractionDigits: 2 })} ko` : ''}</>}
                </span>
            </span>
            {done && <PanelRight className="size-4 shrink-0 text-label-3" />}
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

/** Clickable artifact card in the thread that opens or focuses the video in the Canvas panel. */
function VideoCard({ video, onOpen }) {
    if (!video?.id) {
        return null;
    }
    const thumb = video.poster_url || video.preview_url || null;
    const ready = video.status === 'ready' && video.montage !== 'pending';
    const rendering = video.status === 'processing' || video.montage === 'pending';
    const meta = [
        video.width && video.height ? `${video.width}×${video.height}` : null,
        formatDurationShort(video.duration_ms),
        ready ? 'Prête' : rendering ? 'Rendu en cours…' : (video.preview_count > 0 ? `${video.preview_count} aperçus` : 'En préparation'),
    ].filter(Boolean).join(' · ');

    return (
        <button
            type="button"
            onClick={() => onOpen?.({ kind: 'video', mediaId: video.id })}
            className="mt-2.5 flex w-full max-w-[400px] items-center gap-3 rounded-xl border border-stroke bg-surface p-2.5 text-left transition-colors duration-150 hover:border-separator hover:bg-fill-1"
            data-testid="video-card"
        >
            <span className="relative grid size-12 shrink-0 place-items-center overflow-hidden rounded-lg bg-fill-2 text-label-2">
                {thumb ? (
                    <img src={thumb} alt="" className="size-full object-cover" />
                ) : rendering ? (
                    <Loader2 className="size-5 animate-spin text-primary" />
                ) : (
                    <Film className="size-5" />
                )}
            </span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium text-label-1">{video.title || 'Vidéo studio'}</span>
                <span className="block truncate text-xs text-label-3">{meta}</span>
            </span>
            <PanelRight className="mr-1 size-4 shrink-0 text-label-3" />
        </button>
    );
}

/** Under a finished answer: copy, regenerate (or switch model), open in canvas, feedback, plus model & time metadata. */
function Actions({ message, last, models, onRegenerate, onRate, onOpenAnswer }) {
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(message.text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    const modelName = models?.find((m) => m.key === message.model)?.name || message.model;
    const time = message.created_at
        ? new Date(message.created_at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })
        : null;

    return (
        <div className={cn('-ml-1.5 mt-1 flex min-h-7 flex-wrap items-center gap-0.5 transition-opacity duration-200 [@media(hover:none)]:opacity-100', !last && 'opacity-0 group-hover/answer:opacity-100 focus-within:opacity-100')}>
            <IconButton size="sm" tooltip="top" label={__('Copy')} onClick={copy}><Copy /></IconButton>
            {last && (
                models && models.length > 1 ? (
                    <DropdownMenu>
                        <DropdownMenuTrigger
                            aria-label={__('Regenerate')}
                            className="inline-flex h-7 items-center gap-0.5 rounded-md px-1.5 text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
                            data-testid="retry-menu"
                        >
                            <RotateCcw className="size-3.5" />
                            <ChevronDown className="size-3 text-label-3" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start" className="w-60">
                            <DropdownMenuItem onSelect={() => onRegenerate()}>
                                <RotateCcw />Réessayer avec le même modèle
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            {models.slice(0, 6).map((m) => (
                                <DropdownMenuItem key={m.key} onSelect={() => onRegenerate(m.key, m.default_effort)}>
                                    <Sparkles className="text-label-3" />
                                    <span className="truncate">Réessayer avec {m.name}</span>
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                ) : (
                    <IconButton size="sm" tooltip="top" label={__('Regenerate')} onClick={() => onRegenerate()}><RotateCcw /></IconButton>
                )
            )}
            {onOpenAnswer && <IconButton size="sm" tooltip="top" label={__('Open in the canvas')} onClick={() => onOpenAnswer(message)}><FilePen /></IconButton>}
            <IconButton size="sm" tooltip="top" label={__('Good answer')} aria-pressed={message.feedback === 'up'} onClick={() => onRate(message, message.feedback === 'up' ? null : 'up')}>
                <ThumbsUp className={cn(message.feedback === 'up' && 'fill-current text-primary')} />
            </IconButton>
            <IconButton size="sm" tooltip="top" label={__('Bad answer')} aria-pressed={message.feedback === 'down'} onClick={() => onRate(message, message.feedback === 'down' ? null : 'down')}>
                <ThumbsDown className={cn(message.feedback === 'down' && 'fill-current text-destructive')} />
            </IconButton>
            {(modelName || time) && (
                <span className="ml-2 text-xs text-label-4">
                    {[modelName, time].filter(Boolean).join(' · ')}
                </span>
            )}
        </div>
    );
}

/** Under a message of the creator, on hover (and always on touch): edit in-place, or copy. */
function UserActions({ message, onStartEdit, disabled }) {
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(message.text);
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    const link = 'inline-flex h-6 items-center gap-1 rounded-sm px-1.5 text-xs text-label-3 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 disabled:opacity-40 [&_svg]:size-3.5';
    return (
        <div className="absolute top-full right-0 z-10 mt-1 flex gap-1 opacity-0 transition-opacity duration-200 group-hover/user:opacity-100 focus-within:opacity-100 [@media(hover:none)]:opacity-100">
            <button type="button" className={link} disabled={disabled} onClick={() => onStartEdit(message)} data-testid="edit-user-message"><Pencil />{__('Edit')}</button>
            <button type="button" className={link} onClick={copy}><Copy />{__('Copy')}</button>
        </div>
    );
}

/** How a note of the platform looks: done, failed or on its way, by its first words. */
function noteTone(text) {
    if (/échou|n'a pas pu|arrêté|refus/i.test(text)) {
        return { icon: CircleAlert, icon_class: 'text-destructive', box: 'border-destructive/20 bg-destructive/5' };
    }
    if (/^(La vidéo est prête|Répétition réussie|Enregistrement terminé|Le scénario est prêt)/.test(text)) {
        return { icon: CircleCheck, icon_class: 'text-success', box: 'border-hairline bg-fill-1/60' };
    }
    return { icon: Info, icon_class: 'text-label-3', box: 'border-hairline bg-fill-1/60' };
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
        return 'mt-4';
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

function Message({ message, className, onDecide, last, running, models, hasPendingCard, onRegenerate, onRate, editing, onStartEdit, onCancelEdit, onSubmitEdit, onZoomFile, onOpen, onOpenAnswer, workspace, video, threadVideo }) {
    const [editText, setEditText] = useState(message.text || '');
    useEffect(() => {
        if (editing) {
            setEditText(message.text || '');
        }
    }, [editing, message.text]);

    if (message.role === 'user') {
        if (editing) {
            return (
                <div className={cn('motion-message grid gap-2 rounded-2xl border border-separator bg-surface p-3 shadow-float', className)} data-testid="edit-message-box">
                    <textarea
                        autoFocus
                        rows={3}
                        value={editText}
                        onChange={(e) => setEditText(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Escape') {
                                e.preventDefault();
                                onCancelEdit();
                            } else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && editText.trim()) {
                                e.preventDefault();
                                onSubmitEdit(message.id, editText.trim());
                            }
                        }}
                        className="w-full resize-none bg-transparent text-message text-label-1 focus:outline-none"
                    />
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-xs text-label-3">Les réponses suivantes seront régénérées à partir de cette modification.</span>
                        <div className="flex gap-1.5">
                            <Button type="button" variant="outline" size="sm" onClick={onCancelEdit}>Annuler</Button>
                            <Button
                                type="button"
                                size="sm"
                                disabled={!editText.trim() || running}
                                onClick={() => onSubmitEdit(message.id, editText.trim())}
                                data-testid="save-edit-message"
                            >
                                Enregistrer et renvoyer
                            </Button>
                        </div>
                    </div>
                </div>
            );
        }
        return (
            <div className={cn('motion-message group/user relative grid justify-items-end gap-1.5', className)}>
                {message.files?.length > 0 && (
                    <div className="flex max-w-[85%] flex-wrap justify-end gap-1.5">
                        {message.files.map((f) => <FileChip key={f.id} file={f} onZoom={onZoomFile} />)}
                    </div>
                )}
                {message.text && (
                    <div className="max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-bubble px-4 py-2.5 text-message text-label-1">{message.text}</div>
                )}
                {message.text && <UserActions message={message} onStartEdit={onStartEdit} disabled={running} />}
            </div>
        );
    }
    const questionCards = message.tool_calls.filter((call) => call.name === 'ask_questions');
    const cards = message.tool_calls.filter((call) => call.confirm && call.name !== 'ask_questions');
    const documents = message.tool_calls.filter((call) => !call.confirm && CANVAS_TOOLS.includes(call.name));
    const finished = message.status === 'complete' || message.status === 'waiting';
    const hasActivity = Boolean(message.thinking?.trim()) || Boolean(message.progress?.steps?.length) || message.tool_calls.some((c) => !c.confirm && c.name !== 'update_progress');

    // What the platform writes when the agent works: a card of its own, not a voice of Claude.
    if (message.note) {
        const tone = noteTone(message.text);
        return (
            <div className={cn('motion-message', className)} data-testid="assistant-message">
                <div className={cn('flex items-start gap-3 rounded-xl border px-3.5 py-3 text-sm leading-6', tone.box)} data-testid="platform-note">
                    <tone.icon className={cn('mt-0.5 size-[18px] shrink-0', tone.icon_class)} />
                    <p className="min-w-0 text-label-1">{message.text}</p>
                </div>
                {message.text.startsWith(VIDEO_READY) && video?.id && (
                    <VideoCard video={video} onOpen={onOpen} />
                )}
            </div>
        );
    }

    return (
        <div className={cn('motion-message group/answer min-w-0', className)} data-testid="assistant-message">
            {message.compacted && <CompactionDivider />}
            <ActivityProgress message={message} toolLabel={toolLabel} pageTools={PAGE_TOOLS} isRunning={running} hasPendingCard={hasPendingCard} />
            {message.text && <Markdown text={message.text} scope={message.id} />}
            {message.status === 'streaming' && !message.text && !hasActivity && (
                <span className="inline-flex gap-1 py-2" aria-label={__('Claude is answering')}>
                    {[0, 1, 2].map((i) => (
                        <span key={i} className="size-1.5 animate-pulse rounded-full bg-label-3" style={{ animationDelay: `${i * 150}ms` }} />
                    ))}
                </span>
            )}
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
            {message.status === 'failed' && (
                <div className="mt-2 flex flex-wrap items-center gap-3 rounded-xl border border-destructive/20 bg-destructive/5 px-3.5 py-2.5 text-sm text-destructive first:mt-0">
                    <CircleAlert className="size-4 shrink-0" />
                    <span className="min-w-0 flex-1">{message.error || __('The answer could not be finished.')}</span>
                    {!running && (
                        <Button variant="outline" size="sm" onClick={() => onRegenerate()}>
                            <RotateCcw className="size-3.5" />Réessayer
                        </Button>
                    )}
                </div>
            )}
            {finished && message.text && <Actions message={message} last={last} models={models} onRegenerate={onRegenerate} onRate={onRate} onOpenAnswer={onOpenAnswer} />}
        </div>
    );
}

/** Folds an event of the thread into the messages shown, as the server ordered them. */
function applyEvent(messages, type, data) {
    const update = (id, change) => messages.map((m) => (m.id === id ? { ...m, ...change(m) } : m));
    const withCall = (call, confirm) => messages.map((m) => {
        const known = m.tool_calls.some((c) => c.tool_use_id === call.tool_use_id);
        if (!known && !(m.role === 'assistant' && m === messages.findLast((x) => x.role === 'assistant'))) {
            return m;
        }
        const calls = known
            ? m.tool_calls.map((c) => (c.tool_use_id === call.tool_use_id ? { ...c, ...call } : c))
            : [...m.tool_calls, { ...call, confirm }];
        return { ...m, tool_calls: calls };
    });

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
                            ...(data.focus ? { focus: data.focus } : {}),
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

const TYPES = ['user-message', 'message', 'text-delta', 'thinking-delta', 'progress', 'message-meta', 'tool-call', 'confirmation', 'tool-result', 'error', 'finish', 'regenerate', 'title', 'note', 'tool-input-delta'];

/** While the agent works, the bar asks often; otherwise it only follows what the turns change. */
const ACTIVE = ['submitted', 'exploring', 'rehearsal_queued', 'rehearsing', 'recording_queued', 'recording', 'retouch_queued', 'retouching'];

function requestLine(request) {
    if (request.software === 'animation_2d') {
        const vStatus = request.video?.status;
        if (vStatus === 'ready') return 'La vidéo studio est prête.';
        if (vStatus === 'processing') return 'Rendu de la vidéo studio en cours…';
        if (vStatus === 'failed') return 'La génération vidéo a échoué.';
        return 'Vidéo studio en préparation…';
    }
    const run = request.run && request.run.status === 'running' ? request.run : null;
    const step = run?.step && run.total ? __(': step :step of :total', { step: run.step, total: run.total }) : '';
    const n = request.version ?? 1;
    return {
        submitted: __('Waiting for a workstation: the agent will explore the task.'),
        exploring: __('The agent explores the task') + (run?.step ? __(', step :step', { step: run.step }) : '') + '.',
        proposed: request.rehearsed
            ? __('Version :n of the scenario is ready to validate.', { n })
            : __('Version :n of the scenario is to correct.', { n }),
        rehearsal_queued: __('Waiting for a workstation to rehearse version :n.', { n }),
        rehearsing: __('Rehearsal of version :n', { n }) + step + '.',
        validated: __('Version :n is validated. The recording starts on your click.', { n }),
        recording_queued: __('Waiting for a workstation to record.'),
        retouch_queued: __('Waiting for the workstation that filmed it to retouch it.'),
        retouching: __('The workstation is retouching the video in OpenScreen.'),
        recording: __('Recording') + step + '.',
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
function RequestProgress({ path, onChange, onRequest, tick }) {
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
                const key = data ? `${data.status}:${data.version}:${data.run?.status}:${data.video?.status}:${data.video?.montage}` : null;
                if (last.current !== null && key !== last.current) {
                    onChange();
                }
                last.current = key;
                const preparing = data?.video && (data.video.status === 'processing' || data.video.montage === 'pending');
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

    if (!request) {
        return null;
    }
    const run = request.run && request.run.status === 'running' ? request.run : null;
    const share = run?.step && run.total ? Math.round((100 * run.step) / run.total) : null;
    const phase = videoPhase(request.video, request);
    const line = phase ? phaseLine(phase) : requestLine(request);
    return (
        <div className="flex h-7 min-w-0 flex-[1_1_14rem] items-center gap-2 rounded-full bg-fill-1 px-2.5 text-xs text-label-2" data-testid="request-progress" role="status">
            {ACTIVE.includes(request.status) || phase || (request.software === 'animation_2d' && request.video?.status === 'uploading')
                ? <Loader2 className="size-3.5 shrink-0 animate-spin" />
                : <FileVideo className="size-3.5 shrink-0" />}
            <span className="min-w-0 flex-1 truncate" title={[line, workstationLine(request)].filter(Boolean).join(' ')}>
                {line}
                {workstationLine(request) && <span className="text-label-3"> {workstationLine(request)}</span>}
            </span>
            {share !== null && (
                <span className="h-1 w-16 shrink-0 overflow-hidden rounded-full bg-fill-3" aria-hidden>
                    <span className="block h-full rounded-full bg-primary transition-[width] duration-300" style={{ width: `${share}%` }} />
                </span>
            )}
        </div>
    );
}

/**
 * Two or three things to say next, from where the request is: no call to
 * Claude. A click only sends the words; validating still needs its card.
 */
function suggestionsFor(request) {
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
            return [__('Make another tutorial')];
        case 'failed':
        case 'rejected':
            return [__('Start the request again')];
        default:
            return [];
    }
}

/** What to say next, under the latest answer, as Perplexity lists its follow-ups: one line each, a ↳, a hairline between. */
function Suggestions({ request, onPick, disabled }) {
    const items = suggestionsFor(request);
    if (!items.length) {
        return null;
    }
    return (
        <ul className="motion-message mt-4 divide-y divide-hairline border-t border-hairline" data-testid="suggestions">
            {items.map((said) => (
                <li key={said}>
                    <button
                        type="button"
                        disabled={disabled}
                        onClick={() => onPick(said)}
                        className="group flex w-full items-center gap-3 py-3 text-left text-[15px] text-label-2 transition-colors duration-150 hover:text-label-1 disabled:opacity-50"
                    >
                        <CornerDownRight className="size-4 shrink-0 text-label-3 transition-colors duration-150 group-hover:text-primary" />
                        <span className="min-w-0 flex-1">{said}</span>
                        <Plus className="size-4 shrink-0 text-label-3 opacity-0 transition-opacity duration-150 group-hover:opacity-100" />
                    </button>
                </li>
            ))}
        </ul>
    );
}

/** The composer: 24 px corners, a soft shadow, the send button that turns green once there is text. */
/**
 * The panel under the composer: what the "+" offers, or the templates that
 * match what follows a "/" (docs/DESIGN.md, Interactions).
 */
/** The most the panel takes, and the room it always leaves at the edge of the window. */
const PANEL_MAX = 320;
const PANEL_MARGIN = 16;

function ComposerPanel({ items, active, onChoose, onHover }) {
    // Below the box when there is room, above it otherwise, never past the window.
    const panel = useRef(null);
    const [place, setPlace] = useState({ above: false, height: PANEL_MAX });
    useLayoutEffect(() => {
        const measure = () => {
            const box = panel.current?.parentElement?.getBoundingClientRect();
            if (!box) {
                return;
            }
            const below = window.innerHeight - box.bottom - PANEL_MARGIN;
            const above = box.top - PANEL_MARGIN;
            const up = below < 200 && above > below;
            setPlace({ above: up, height: Math.max(120, Math.min(PANEL_MAX, up ? above : below)) });
        };
        measure();
        window.addEventListener('resize', measure);
        return () => window.removeEventListener('resize', measure);
    }, []);
    return (
        <div
            ref={panel}
            className={cn('motion-menu scroll-rounded absolute inset-x-0 z-20 overflow-y-auto rounded-2xl bg-surface px-1.5 shadow-float ring-1 ring-stroke [--scroll-corner:1rem]', place.above ? 'bottom-full mb-2' : 'top-full mt-2')}
            style={{ maxHeight: place.height }}
            data-state="open"
            role="listbox"
        >
            {items.map((item, index) => (item.section ? (
                <p key={`s-${item.section}`} className="px-2.5 pt-2 pb-1 text-xs text-label-3">{item.section}</p>
            ) : (
                <button
                    key={item.key}
                    type="button"
                    role="option"
                    aria-selected={index === active}
                    onMouseEnter={() => onHover(index)}
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => onChoose(item)}
                    className={cn('flex h-10 w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-sm transition-colors duration-150 [&_svg]:size-[18px] [&_svg]:shrink-0', index === active && 'bg-fill-1')}
                >
                    {item.icon && <item.icon className="text-label-2" />}
                    <span className="shrink-0 text-label-1">{item.label}</span>
                    <span className="truncate text-label-3">{item.hint}</span>
                </button>
            )))}
        </div>
    );
}

const CREATION_MODES = () => [
    { key: 'tutorial', label: __('Software tutorial'), icon: MonitorSmartphone, placeholder: __('Ask for a software tutorial, or type / for a template…') },
    { key: 'capsule', label: __('Video capsule'), icon: Film, placeholder: __('Describe your animated capsule or documentary training…') },
    { key: 'webinar', label: __('Live webinar'), icon: Radio, placeholder: __('Describe your live webinar: topic, duration, audience and offer…') },
];

function Composer({ text, setText, onSend, onStop, running, sending, models, model, effort, setModel, creationMode, setCreationMode, workspace, files, onFiles, onRemoveFile, onZoomFile, onEditLast, queued, onRemoveQueued, folder, onVoice }) {
    const area = useRef(null);
    const picker = useRef(null);
    const navigate = useNavigate();
    const [over, setOver] = useState(false);
    const [plus, setPlus] = useState(false);
    const [active, setActive] = useState(-1);

    // The field grows with what is typed, up to a third of the screen.
    useEffect(() => {
        const el = area.current;
        if (el) {
            el.style.height = 'auto';
            el.style.height = `${Math.min(el.scrollHeight, window.innerHeight / 3)}px`;
        }
    }, [text]);

    // A "/" at the start lists the templates that match what follows it, without blocking paths like /memories.
    const slash = text.startsWith('/') && !text.includes('\n') ? text.slice(1).toLowerCase() : null;
    const templateItems = (list) => list.map((t) => ({ key: t.title, label: t.title, hint: t.software, icon: FileText, prompt: t.prompt }));
    const slashMatches = slash !== null
        ? templateItems(templates().filter((t) => `${t.software} ${t.title} ${t.prompt}`.toLowerCase().includes(slash)))
        : [];
    const items = slashMatches.length > 0
        ? [{ section: __('Request templates') }, ...slashMatches]
        : plus
            ? [
                { key: 'files', label: __('Add files and images'), hint: __('PDF, Office, images, audio, video…'), icon: Paperclip, action: 'files' },
                { key: 'inspiration', label: __('Explore inspiration'), hint: __('Templates, your tutorials, examples'), icon: Lightbulb, action: 'inspiration' },
                { section: __('Request templates') },
                ...templateItems(templates().slice(0, 5)),
            ]
            : [];
    const choosable = items.map((item, index) => (item.section ? -1 : index)).filter((i) => i >= 0);
    const open = items.length > 1;

    useEffect(() => {
        setActive(open ? choosable[0] ?? -1 : -1);
    }, [open, slash, plus]); // eslint-disable-line react-hooks/exhaustive-deps

    const choose = (item) => {
        setPlus(false);
        if (item.action === 'files') {
            picker.current?.click();
        } else if (item.action === 'inspiration') {
            navigate('/app/inspiration');
        } else if (item.prompt) {
            setText(item.prompt);
            area.current?.focus();
        }
    };

    const uploading = files.some((f) => f.uploading);
    const hasContent = text.trim() !== '' || files.length > 0;
    const ready = hasContent && !sending && !uploading;

    return (
        <div className="relative">
            <form
                onSubmit={onSend}
                onDragOver={(e) => { e.preventDefault(); setOver(true); }}
                onDragLeave={() => setOver(false)}
                onDrop={(e) => { e.preventDefault(); setOver(false); onFiles([...e.dataTransfer.files]); }}
                className={cn(
                    'rounded-2xl border bg-surface shadow-float transition-[border-color,box-shadow] duration-300 focus-within:border-separator',
                    over ? 'border-primary' : 'border-stroke',
                )}
            >
                {(files.length > 0 || queued.length > 0) && (
                    <div className="flex flex-wrap items-center gap-1.5 px-3 pt-3">
                        {files.map((f) => <FileChip key={f.key} file={f} onRemove={() => onRemoveFile(f.key)} onZoom={onZoomFile} />)}
                        {queued.map((q, i) => (
                            <span key={i} className="inline-flex h-8 max-w-72 items-center gap-1.5 rounded-md bg-fill-1 px-2 text-xs text-label-2">
                                <Clock className="size-3.5 shrink-0" />
                                <span className="truncate">{q.text || `${q.files?.length || 1} fichier(s)`}</span>
                                {onRemoveQueued && (
                                    <button
                                        type="button"
                                        onClick={() => onRemoveQueued(i)}
                                        aria-label="Retirer de la file"
                                        className="grid size-5 shrink-0 place-items-center rounded-sm hover:bg-fill-2"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                )}
                            </span>
                        ))}
                    </div>
                )}
                <div className="flex flex-wrap items-center gap-1 border-b border-hairline px-3 py-2" role="group" aria-label={__('Creation mode')} data-testid="creation-mode-switcher">
                    {CREATION_MODES().map((m) => {
                        const Icon = m.icon;
                        const selected = creationMode === m.key;
                        return (
                            <button
                                key={m.key}
                                type="button"
                                aria-pressed={selected}
                                onClick={() => setCreationMode(selected ? null : m.key)}
                                className={cn(
                                    'inline-flex h-7 items-center gap-1.5 rounded-full px-2.5 text-xs font-medium transition-colors',
                                    selected ? 'bg-primary text-primary-foreground' : 'bg-fill-1 text-label-2 hover:bg-fill-2 hover:text-label-1',
                                )}
                            >
                                <Icon className="size-3.5" />
                                {m.label}
                            </button>
                        );
                    })}
                </div>
                <textarea
                    ref={area}
                    aria-label={__('Your message')}
                    autoFocus
                    rows={2}
                    value={text}
                    placeholder={running
                        ? __('Keep going: your messages are sent one after the other…')
                        : (CREATION_MODES().find((m) => m.key === creationMode)?.placeholder || __('Ask for a tutorial, or type / for a template…'))}
                    className="block w-full resize-none bg-transparent px-4 pt-3.5 text-base leading-6 text-label-1 placeholder:text-label-4 focus:outline-none focus-visible:outline-none"
                    onChange={(e) => { setText(e.target.value); setPlus(false); }}
                    onBlur={() => setTimeout(() => setPlus(false), 150)}
                    onPaste={(e) => {
                        if (e.clipboardData.files.length > 0) {
                            e.preventDefault();
                            onFiles([...e.clipboardData.files]);
                        }
                    }}
                    onKeyDown={(e) => {
                        if (!open && e.key === 'ArrowUp' && text === '' && !running && onEditLast) {
                            e.preventDefault();
                            onEditLast();
                            return;
                        }
                        if (open && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                            e.preventDefault();
                            const at = choosable.indexOf(active);
                            const next = e.key === 'ArrowDown' ? (at + 1) % choosable.length : (at - 1 + choosable.length) % choosable.length;
                            setActive(choosable[next]);
                            return;
                        }
                        if (open && e.key === 'Escape') {
                            e.preventDefault();
                            setPlus(false);
                            if (slash !== null) {
                                setText('');
                            }
                            return;
                        }
                        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                            e.preventDefault();
                            if (open && items[active]) {
                                choose(items[active]);
                            } else {
                                onSend(e);
                            }
                        }
                    }}
                />
                <div className="flex items-center justify-end gap-1 px-3 pb-3">
                    <input ref={picker} type="file" multiple hidden onChange={(e) => { onFiles([...e.target.files]); e.target.value = ''; }} />
                    <IconButton
                        label={plus ? __('Close') : __('Add')}
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => { setPlus((now) => !now); area.current?.focus(); }}
                        aria-expanded={plus}
                    >
                        <Plus className={cn('transition-transform duration-150', plus && 'rotate-45')} />
                    </IconButton>
                    <div className="mr-auto flex min-w-0 items-center">{folder}</div>
                    <ModelPicker models={models} value={model} effort={effort} onChange={setModel} />
                    <Dictation workspace={workspace} onText={(said) => setText((now) => (now.trim() ? `${now.trimEnd()} ${said}` : said))} />
                    <IconButton label={__('Talk')} onClick={onVoice} disabled={running}><AudioLines /></IconButton>
                    {running ? (
                        <IconButton label={__('Stop the answer')} tooltip="top" onClick={onStop} className="rounded-full bg-label-1 text-surface hover:bg-label-1 hover:text-surface">
                            <Square className="!size-3.5 fill-current" />
                        </IconButton>
                    ) : (
                        <button
                            type="submit"
                            aria-label={__('Send')}
                            disabled={!ready}
                            className={cn(
                                'grid size-9 place-items-center rounded-full transition-colors duration-150 [&_svg]:size-[18px]',
                                ready ? 'bg-primary text-primary-foreground hover:bg-primary/90' : 'bg-fill-3 text-white',
                            )}
                        >
                            {sending ? <Loader2 className="animate-spin" /> : <ArrowUp />}
                        </button>
                    )}
                </div>
            </form>
            {open && <ComposerPanel items={items} active={active} onChoose={choose} onHover={setActive} />}
        </div>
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

function Thread({ workspace, user, id, thread, title, canvas, canvasVideoOpen, onCanvas, onRequest, tick, request, onLive, onOpen }) {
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
    const [text, setText] = useState(() => location.state?.draft || readDraft(id));
    const [sending, setSending] = useState(false);
    const models = useModels(workspace);
    const [model, setModel] = useState(DEFAULT_MODEL);
    const [effort, setEffort] = useState(null);
    const [creationMode, setCreationMode] = useState(() => location.state?.creationMode || user?.preferences?.default_creation_mode || null);
    const [files, setFiles] = useState([]);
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
    const scrollBox = useRef(null);
    const bottom = useRef(null);
    const pinnedToBottom = useRef(true);
    const [showScrollDown, setShowScrollDown] = useState(false);

    useEffect(() => {
        saveDraft(id, text);
    }, [id, text]);

    const scrollToBottom = useCallback((smooth = false) => {
        pinnedToBottom.current = true;
        setShowScrollDown(false);
        bottom.current?.scrollIntoView({ block: 'end', behavior: smooth ? 'smooth' : 'auto' });
    }, []);

    const onThreadScroll = useCallback(() => {
        const el = scrollBox.current;
        if (!el) {
            return;
        }
        const distance = el.scrollHeight - el.scrollTop - el.clientHeight;
        const near = distance < 140;
        pinnedToBottom.current = near;
        setShowScrollDown(!near);
    }, []);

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
                    setMessages(fromServer(fresh));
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
        pinnedToBottom.current = true;
        setShowScrollDown(false);
        api('GET', path).then((thread) => {
            if (!alive) {
                return;
            }
            setMessages(fromServer(thread));
            cursor.current = thread.last_event;
            setModel(thread.model || DEFAULT_MODEL);
            setEffort(thread.effort || null);
            setRunning(thread.running);
            if (thread.running) {
                listen();
            }
        }).catch((e) => alive && setError(e));

        return () => {
            alive = false;
            close();
        };
    }, [path, listen]);

    // Smart auto-scroll: only follow new streamed chunks if the user hasn't scrolled up to read earlier text.
    useEffect(() => {
        if (pinnedToBottom.current) {
            bottom.current?.scrollIntoView({ block: 'end' });
        }
    }, [messages]);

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

    const post = async (value, attached) => {
        setSending(true);
        try {
            // The model sent is one the plan offers: the picker shows no other.
            const offered = models?.find((m) => m.key === model) || models?.find((m) => m.key === DEFAULT_MODEL) || models?.[0];
            const chosen = offered && (offered.efforts.includes(effort) ? effort : offered.default_effort);
            const sent = await api('POST', `${path}/messages`, {
                text: value,
                model: offered?.key,
                effort: chosen || undefined,
                creation_mode: creationMode || undefined,
                files: attached.map((f) => f.id),
            });
            cursor.current = Math.max(cursor.current, sent.after);
            if (attached === files) {
                setText('');
                saveDraft(id, '');
                setFiles([]);
            }
            pinnedToBottom.current = true;
            setShowScrollDown(false);
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('Claude is still answering. Wait for the end of the answer.') : humanError(e));
        } finally {
            setSending(false);
        }
    };

    const send = (event) => {
        event?.preventDefault();
        const value = text.trim();
        if ((!value && files.length === 0) || sending || files.some((f) => f.uploading)) {
            return;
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
            pinnedToBottom.current = true;
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('Claude is still answering. Wait for the end of the answer.') : humanError(e));
        }
    };

    const editMessage = async (messageId, newText) => {
        setEditingId(null);
        try {
            const res = await api('PATCH', `${path}/messages/${messageId}`, { text: newText });
            cursor.current = Math.max(cursor.current, res.after);
            pinnedToBottom.current = true;
            setRunning(true);
            listen();
        } catch (e) {
            toast.error(e.code === 'turn_running' ? __('Claude is still answering. Wait for the end of the answer.') : humanError(e));
        }
    };

    const exportMarkdown = () => {
        if (!messages || messages.length === 0) {
            return;
        }
        const header = `# ${title || 'Conversation'}\n\n`;
        const body = messages.map((m) => {
            const who = m.role === 'user' ? '## Vous' : (m.note ? '### Plateforme' : '## Assistant');
            const filesLine = m.files?.length ? `\n*Fichiers joints : ${m.files.map((f) => f.name).join(', ')}*\n` : '';
            const sources = m.citations?.length
                ? `\n**Sources :**\n${m.citations.map((c, i) => `${i + 1}. [${c.title || c.domain}](${c.url})`).join('\n')}\n`
                : '';
            return `${who}${filesLine}\n${m.text || ''}${sources}`;
        }).join('\n---\n\n');
        const blob = new Blob([header + body], { type: 'text/markdown;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${(title || 'conversation').toLowerCase().replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'conversation'}.md`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        toast.success('Conversation exportée en Markdown.');
    };

    const rate = async (message, feedback) => {
        setMessages((now) => now.map((m) => (m.id === message.id ? { ...m, feedback } : m)));
        try {
            await api('PATCH', `${path}/messages/${message.id}`, { feedback });
        } catch (e) {
            toast.error(humanError(e));
        }
    };

    /** Each file goes up at once with an instant local thumbnail for images. 95 MB at most each. */
    const addFiles = (list) => {
        for (const file of list.slice(0, 10)) {
            const key = `${file.name}-${file.size}-${Math.random()}`;
            if (file.size > 95 * 1024 * 1024) {
                toast.error(__(':name is too large: 95 MB at most.', { name: file.name }));
                continue;
            }
            const isImg = file.type?.startsWith('image/');
            const preview = isImg ? URL.createObjectURL(file) : null;
            setFiles((now) => [...now, { key, name: file.name, kind: isImg ? 'image' : 'other', size: file.size, preview, uploading: true }]);
            const form = new FormData();
            form.append('file', file, file.name);
            upload(`${path}/files`, form)
                .then((stored) => setFiles((now) => now.map((f) => (f.key === key ? { ...stored, key, preview } : f))))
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

    const composer = voiceHere ? (
        <VoiceConsole
            onOpenVideo={() => onOpen?.({ kind: 'video', mediaId: request?.video?.id || undefined, drafting: voiceSession?.activeTool?.name || null })}
        />
    ) : (
                <Composer
                    onVoice={() => voiceSession?.start({ id, path, title: title || __('New conversation') })}
                    folder={thread ? <FolderPicker workspace={workspace} thread={thread} /> : null}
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
                    setCreationMode={setCreationMode}
                    workspace={workspace}
                    files={files}
                    onFiles={addFiles}
                    onRemoveFile={(key) => setFiles((now) => {
                        const target = now.find((f) => f.key === key);
                        if (target?.preview) URL.revokeObjectURL(target.preview);
                        return now.filter((f) => f.key !== key);
                    })}
                    onZoomFile={setZoomFile}
                    onEditLast={() => {
                        const lastUser = messages?.findLast((m) => m.role === 'user' && m.text);
                        if (lastUser) setEditingId(lastUser.id);
                    }}
                />
    );

    const docCount = messages.reduce(
        (acc, m) => acc + (m.tool_calls || []).filter((c) => c.status === 'done' && CANVAS_TOOLS.includes(c.name)).length,
        0,
    ) + (request?.video?.id ? 1 : 0);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <header className="flex h-[52px] shrink-0 items-center gap-1 px-3">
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
                <div className="ml-auto flex items-center gap-0.5">
                    <IconButton label="Mémoire de l'entreprise" onClick={openMemory} data-testid="open-memory">
                        <Brain />
                    </IconButton>
                    {messages.length > 0 && (
                        <IconButton label="Exporter la conversation (.md)" onClick={exportMarkdown} data-testid="export-thread">
                            <Download />
                        </IconButton>
                    )}
                    <div className="relative">
                        <IconButton label={canvas ? __('Close the canvas') : __('Open the canvas')} onClick={onCanvas} aria-pressed={canvas}>
                            <PanelRight />
                        </IconButton>
                        {docCount > 0 && !canvas && (
                            <span className="pointer-events-none absolute top-1 right-1 grid min-w-4 place-items-center rounded-full bg-primary px-1 text-[10px] font-semibold leading-4 text-primary-foreground tabular-nums">
                                {docCount}
                            </span>
                        )}
                    </div>
                </div>
            </header>

            {messages.length === 0 ? (
                // Empty thread: Kimi / Pinterest-style Inspiration masonry gallery by category with floating bottom composer.
                <div className="relative flex min-h-0 flex-1 flex-col overflow-hidden" data-testid="chat-home-inspiration">
                    <div className="min-h-0 flex-1 overflow-x-hidden overflow-y-auto px-5 pt-3 sm:px-8">
                        <div className="mx-auto w-full min-w-0 max-w-[1360px]">
                            <InspirationMasonry
                                workspace={workspace}
                                showHeader
                                includeTemplates
                                allowDirectSend
                                actionLabel="Injecter dans le chat"
                                bottomPaddingClass="pb-52"
                                onApplyPrompt={(prompt, opts) => {
                                    if (opts?.sendImmediately) {
                                        post(prompt, []);
                                    } else {
                                        setText(prompt);
                                    }
                                }}
                            />
                        </div>
                    </div>
                    <div className="pointer-events-none absolute inset-x-0 bottom-0 z-20 bg-gradient-to-t from-surface via-surface/92 to-transparent pt-12 pb-4">
                        <div className={cn(COLUMN, 'pointer-events-auto')}>
                            <div className="rounded-2xl shadow-[0_12px_36px_rgba(0,0,0,0.12)]">
                                {composer}
                            </div>
                        </div>
                    </div>
                </div>
            ) : (
                <>
                    <div ref={scrollBox} onScroll={onThreadScroll} className="min-h-0 flex-1 overflow-y-auto">
                        {/* minmax(0, 1fr): a wide answer (a card, a table, a long link) never makes the thread wider than its column. */}
                        <div className={cn(COLUMN, 'grid grid-cols-[minmax(0,1fr)] pt-5 pb-14')} data-testid="thread">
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
                                <Suggestions request={request} onPick={(said) => post(said, [])} disabled={sending} />
                            )}
                            <div ref={bottom} />
                        </div>
                    </div>
                    <div className={cn(COLUMN, 'relative pb-3 before:pointer-events-none before:absolute before:inset-x-0 before:-top-8 before:h-8 before:bg-gradient-to-t before:from-surface before:to-transparent')}>
                        {showScrollDown && (
                            <div className="pointer-events-none absolute inset-x-0 -top-11 z-10 flex justify-center">
                                <button
                                    type="button"
                                    onClick={() => scrollToBottom(true)}
                                    className="pointer-events-auto inline-flex h-8 items-center gap-1.5 rounded-full border border-stroke bg-surface px-3 text-xs font-medium text-label-1 shadow-float transition hover:bg-fill-1"
                                    data-testid="scroll-to-bottom"
                                >
                                    <ArrowDown className="size-3.5" />
                                    Aller en bas
                                </button>
                            </div>
                        )}
                        {reconnecting && (
                            <div className="mb-1.5 flex items-center justify-center gap-1.5 text-xs text-warning" role="status" data-testid="sse-reconnecting">
                                <WifiOff className="size-3.5" />
                                Reconnexion au flux en cours…
                            </div>
                        )}
                        {/* What the request stands at and what to say next, on one line: the thread keeps its height. */}
                        <div className="mb-1.5 flex flex-wrap items-center gap-1.5 empty:hidden">
                            <RequestProgress path={path} onChange={refresh} onRequest={onRequest} tick={tick + ran} />
                        </div>
                        {composer}
                        {!voiceHere && (
                            <p className="mt-2 text-center text-xs text-label-3">
                                {running ? __('Claude is answering. You can close this page: the answer goes on.') : __('Enter sends, Shift+Enter goes to a new line, / opens the templates.')}
                            </p>
                        )}
                    </div>
                </>
            )}
            {zoomFile && (
                <div
                    role="dialog"
                    aria-modal="true"
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4 backdrop-blur-xs"
                    onClick={() => setZoomFile(null)}
                >
                    <div className="relative max-h-[90vh] max-w-5xl" onClick={(e) => e.stopPropagation()}>
                        <button
                            type="button"
                            onClick={() => setZoomFile(null)}
                            aria-label="Fermer"
                            className="absolute -top-10 right-0 grid size-8 place-items-center rounded-full bg-white/15 text-white hover:bg-white/25"
                        >
                            <X className="size-4" />
                        </button>
                        <img src={zoomFile.url} alt={zoomFile.name} className="max-h-[85vh] max-w-full rounded-xl object-contain shadow-2xl" />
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
    const navigate = useNavigate();
    const [target, setTarget] = useState(null);
    const [request, setRequest] = useState(null);
    // A save in the canvas: the progress bar reads the request again at once.
    const [tick, setTick] = useState(0);
    // The scenario Claude is writing, shown in the canvas until its tool runs.
    const [live, setLive] = useState(null);
    const opened = useRef(null);
    const allowed = role !== 'learner';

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

    // Without a thread in the address: the latest one, or a new one.
    useEffect(() => {
        if (!allowed || id || !loaded) {
            return;
        }
        if (threads.length > 0) {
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
                    onCanvas={() => setTarget((t) => (t
                        ? null
                        : request?.video?.id
                            ? { kind: 'video', mediaId: request.video.id, stamp: Date.now() }
                            : { kind: request?.version ? 'scenario' : 'document', id: null, stamp: Date.now() }))}
                    onOpen={open}
                    onRequest={onRequest}
                    tick={tick}
                    request={request}
                    onLive={onLive}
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
                        onClose={() => setTarget(null)}
                    />
                </Suspense>
            )}
        </div>
    );
}
