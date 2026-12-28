import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { IconArrowDown as ArrowDown, IconArrowLeft as ArrowLeft, IconArrowUp as ArrowUp, IconCash as Banknote, IconAlertCircle as CircleAlert, IconCircleCheck as CircleCheck, IconMovie as Clapperboard, IconClock as Clock, IconCopy as Copy, IconDownload as Download, IconEye as Eye, IconFile as File, IconSearch as Search, IconFileText as FileText, IconVideo as FileVideo, IconWorld as Globe, IconGripVertical as GripVertical, IconHeadphones as Headphones, IconPhotoPlus as ImagePlus, IconLink as Link2, IconChecklist as ListChecks, IconSpeakerphone as Megaphone, IconMicrophone as Mic, IconClick as MousePointerClick, IconPaperclip as Paperclip, IconPencil as Pencil, IconPlus as Plus, IconRadio as Radio, IconRefresh as RefreshCw, IconShieldCheck as ShieldCheck, IconSparkles as Sparkles, IconStar as Star, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, Field, Forbidden, FormError, LoadError, Loading, SideSubMenuLayout } from '../common';
import { CourseAnnouncementsEditor } from './announcements';
import { CourseReviewsEditor } from './reviews';
import { CourseSale } from './sale';
import { api, canSeeTeams, cn, humanError, requestHeaders, upload, useResource, useSubmit } from '../lib';
import { FileSender, fileSize } from '../course-files';
import { useSession } from '../shell';
import { Button, buttonVariants } from '../ui/button';
import { Button as SuiteButton, Card } from '../components/ui';
import { Dialog, DialogContent } from '../ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { Label, NumberInput, SearchField, Textarea } from '../ui/input';
import { Badge, badgeLink } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { contents, courseStatusLabels, courseStatusVariant } from './courses';
import { FreshnessBadge, PublishVersionDialog } from './course-versions';
import { CourseGovernancePanel } from './course-governance';
import { duration } from './library';
import { QuizEditor, quizInput, quizValue } from './quiz-editor';
import { RoleplayEditor, roleplayInput, roleplayValue } from './roleplay-editor';

/** The block editor of the documents, for a text lesson: heavy, loaded when one is written. */
const DocumentEditor = lazy(() => import('../document-editor.js').then((m) => ({ default: m.DocumentEditor })));
/** The player of a video sent by the creator, with hls.js: loaded when one is shown. */
const VideoFile = lazy(() => import('../media/VideoFile.jsx').then((m) => ({ default: m.VideoFile })));

/** No software, no category: Radix refuses an empty value. */
const NONE = 'none';

const lessonTypes = () => ({
    tutorial: { label: __('Tutorial of the agent'), icon: FileVideo },
    simulation: { label: __('Interactive simulation'), icon: MousePointerClick },
    text: { label: __('Written text'), icon: FileText },
    link: { label: __('Link or embed'), icon: Link2 },
    video: { label: __('Uploaded video'), icon: Clapperboard },
    audio: { label: __('Audio'), icon: Headphones },
    document: { label: __('PDF document'), icon: File },
    quiz: { label: __('Quiz'), icon: ListChecks },
    roleplay: { label: __('AI oral roleplay'), icon: Mic },
    webinar: { label: __('Live webinar'), icon: Radio },
    planned: { label: __('À produire'), icon: Clock },
});

/** The kinds of lesson whose content is a file. */
const WITH_FILE = ['video', 'audio', 'document'];

/** Where a video sent by the creator stands, in a word. */
function VideoState({ file }) {
    if (!file || file.status === 'ready') {
        return null;
    }
    return file.status === 'failed'
        ? <Badge variant="destructive">{__('Video not prepared')}</Badge>
        : <Badge variant="warning">{__('Video being prepared')}</Badge>;
}

const lines = (text) => String(text ?? '').split('\n').map((line) => line.trim()).filter(Boolean);

/** The image of the course: chosen, drawn again by the platform, or taken away. */
function CourseImage({ course, base, onSaved }) {
    const input = useRef(null);
    const [busy, setBusy] = useState(false);
    const send = async (event) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) {
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            toast.error(__('The image is 5 MB at most.'));
            return;
        }
        setBusy(true);
        try {
            const form = new FormData();
            form.append('image', file);
            onSaved((await upload(`${base}/courses/${course.id}/image`, form)).data);
        } catch (error) {
            toast.error(error.status === 422 ? __('The image is a PNG or a JPEG.') : humanError(error));
        } finally {
            setBusy(false);
        }
    };
    const remove = async () => {
        try {
            onSaved((await api('DELETE', `${base}/courses/${course.id}/image`)).data);
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-4" data-testid="course-image">
            <div className="relative aspect-video w-48 overflow-hidden rounded-md bg-[var(--ds-fill-nav-active)]">
                {course.poster_url
                    ? <img src={course.poster_url} alt="" className="size-full object-cover" />
                    : <ImagePlus className="absolute inset-0 m-auto size-7 text-[var(--ds-text-muted)]" aria-hidden />}
            </div>
            <div className="grid gap-1.5">
                <input ref={input} type="file" accept="image/png,image/jpeg" className="sr-only" tabIndex={-1} onChange={send} data-testid="file-image" />
                <div className="flex gap-2">
                    <Button type="button" variant="outline" size="sm" busy={busy} onClick={() => input.current?.click()}>
                        {course.has_image ? __('Change the image') : __('Choose an image')}
                    </Button>
                    {course.has_image && <Button type="button" variant="ghost" size="sm" onClick={remove}>{__('Remove')}</Button>}
                </div>
                <p className="text-xs text-[var(--ds-text-secondary)]">
                    {course.has_image ? __('PNG or JPEG, 5 MB at most.') : __('PNG or JPEG, 5 MB at most. Without one, the image of the first tutorial is shown.')}
                </p>
            </div>
        </div>
    );
}

/** The sheet of the course: what it teaches, for whom, where it is filed. */
function Sheet({ course, base, software, categories, onSaved }) {
    const [chosen, setChosen] = useState({
        software: course.software?.id ?? NONE, category: course.category?.id ?? NONE, level: course.level, language: course.language, progressive: course.progressive,
    });
    const save = useSubmit(async ({ title, subtitle, description, objectives, requirements }) => {
        const { data } = await api('PATCH', `${base}/courses/${course.id}`, {
            title,
            subtitle,
            description,
            objectives: lines(objectives),
            requirements: lines(requirements),
            level: chosen.level,
            language: chosen.language,
            software_id: chosen.software === NONE ? null : chosen.software,
            category_id: chosen.category === NONE ? null : chosen.category,
            progressive: chosen.progressive,
        });
        onSaved(data);
        toast.success(__('Course saved.'));
    });
    const parents = categories.filter((one) => !one.parent_id);
    const categoryOptions = parents.flatMap((parent) => [
        { value: parent.id, label: parent.name },
        ...categories.filter((sub) => sub.parent_id === parent.id).map((sub) => ({ value: sub.id, label: `${parent.name} › ${sub.name}` })),
    ]);
    const choose = (key) => (value) => setChosen((now) => ({ ...now, [key]: value }));

    return (
        <form className="grid max-w-2xl gap-4" onSubmit={save.submit} data-testid="course-sheet">
            <CourseImage course={course} base={base} onSaved={onSaved} />
            <FormError submission={save} fields={['title']} />
            <Field label={__('Title')} name="title" defaultValue={course.title} required maxLength={120} error={save.error} />
            <Field label={__('Subtitle')} name="subtitle" defaultValue={course.subtitle ?? ''} maxLength={200} hint={__('One line under the title.')} />
            <div className="grid gap-1.5">
                <Label htmlFor="description">{__('Description')}</Label>
                <Textarea id="description" name="description" rows={5} maxLength={8000} defaultValue={course.description ?? ''} placeholder={__('What this course is about, and who it is for.')} />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-1.5">
                    <Label htmlFor="objectives">{__('What the person will learn')}</Label>
                    <Textarea id="objectives" name="objectives" rows={4} defaultValue={course.objectives.join('\n')} placeholder={__('One line per objective.')} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="requirements">{__('Prerequisites')}</Label>
                    <Textarea id="requirements" name="requirements" rows={4} defaultValue={course.requirements.join('\n')} placeholder={__('One line per prerequisite.')} />
                </div>
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-1.5">
                    <Label htmlFor="course-level">{__('Level')}</Label>
                    <Select
                        id="course-level"
                        value={chosen.level}
                        onValueChange={choose('level')}
                        options={[
                            { value: 'all', label: __('All levels') }, { value: 'beginner', label: __('Beginner') },
                            { value: 'intermediate', label: __('Intermediate') }, { value: 'advanced', label: __('Advanced') },
                        ]}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="course-language">{__('Language')}</Label>
                    <Select
                        id="course-language"
                        value={chosen.language}
                        onValueChange={choose('language')}
                        options={[...new Set(['fr', 'en', chosen.language])].map((code) => ({ value: code, label: { fr: 'Français', en: 'English' }[code] ?? code }))}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="course-software">{__('Software')}</Label>
                    <Select
                        id="course-software"
                        value={chosen.software}
                        onValueChange={choose('software')}
                        options={[{ value: NONE, label: __('No software') }, ...software.map((one) => ({ value: one.id, label: one.name }))]}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="course-category">{__('Category')}</Label>
                    <Select
                        id="course-category"
                        value={chosen.category}
                        onValueChange={choose('category')}
                        options={[{ value: NONE, label: __('No category') }, ...categoryOptions]}
                    />
                </div>
            </div>
            <label className="flex items-start gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-3.5 text-sm shadow-[var(--ds-shadow-card-flat)]">
                <Switch checked={chosen.progressive} onCheckedChange={choose('progressive')} className="mt-0.5" />
                <span>
                    <span className="font-medium text-[var(--ds-text-primary)]">{__('Progressive unlocking')}</span>
                    <span className="block text-xs text-[var(--ds-text-secondary)]">{__('A lesson opens once the one before is finished, and a quiz once it is passed. Off, every lesson is open.')}</span>
                </span>
            </label>
            <Button type="submit" busy={save.busy} className="justify-self-start">{__('Save')}</Button>
        </form>
    );
}

/** « Éléphant » and « elephant » alike, for the search. */
const folded = (text) => String(text ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/** At most this many tutorials drawn at once: past it, the search narrows them. */
const SHOWN_MAX = 100;

/**
 * The tutorials of the library to put in lessons, found by a search on their
 * title and their software. With `multiple`, several are ticked in the order
 * they are chosen, and each becomes a lesson; otherwise one is chosen.
 */
function TutorialPicker({ tutorials, chosen, multiple, onChange }) {
    const [query, setQuery] = useState('');
    if (tutorials.length === 0) {
        return <p className="text-sm text-[var(--ds-text-secondary)]">{__('No tutorial in your library yet. Ask the agent for one in a conversation.')}</p>;
    }
    const words = folded(query).split(/\s+/).filter(Boolean);
    const found = tutorials.filter((one) => {
        const said = folded(`${one.title} ${one.software?.name ?? ''} ${one.description ?? ''}`);
        return words.every((word) => said.includes(word));
    });
    const shown = found.slice(0, SHOWN_MAX);
    const pick = (one) => {
        if (!multiple) {
            onChange([one]);
            return;
        }
        onChange(chosen.some((c) => c.request_id === one.request_id)
            ? chosen.filter((c) => c.request_id !== one.request_id)
            : [...chosen, one]);
    };

    return (
        <div className="grid gap-2" data-testid="tutorial-picker">
            <SearchField
                value={query}
                onChange={(event) => setQuery(event.target.value)}
                placeholder={__('Search a tutorial by its title or its software')}
                aria-label={__('Search a tutorial')}
                autoFocus
            />
            <p className="flex items-center justify-between text-xs text-[var(--ds-text-secondary)]" aria-live="polite">
                <span>
                    {found.length === tutorials.length
                        ? (tutorials.length === 1 ? __('1 tutorial') : __(':count tutorials', { count: tutorials.length }))
                        : __(':found of :count tutorials', { found: found.length, count: tutorials.length })}
                    {found.length > SHOWN_MAX && ` · ${__('the first :max are shown: narrow the search', { max: SHOWN_MAX })}`}
                </span>
                {multiple && chosen.length > 0 && (
                    <button type="button" className={badgeLink} onClick={() => onChange([])}>
                        {__(':count chosen · clear', { count: chosen.length })}
                    </button>
                )}
            </p>
            {shown.length === 0
                ? <p className="py-6 text-center text-sm text-[var(--ds-text-secondary)]">{__('No tutorial matches this search.')}</p>
                : (
                    <ul className="grid max-h-80 gap-1 overflow-y-auto" role="listbox" aria-label={__('Tutorials')} aria-multiselectable={multiple || undefined}>
                        {shown.map((one) => {
                            const rank = chosen.findIndex((c) => c.request_id === one.request_id);
                            return (
                                <li key={one.request_id}>
                                    <button
                                        type="button"
                                        role="option"
                                        aria-selected={rank >= 0}
                                        onClick={() => pick(one)}
                                        className={cn(
                                            'flex w-full items-center gap-3 rounded-md p-1.5 text-left text-sm transition-colors duration-150',
                                            rank >= 0 ? 'bg-[var(--ds-brand)]/15' : 'hover:bg-[var(--ds-fill-ghost-hover)]',
                                        )}
                                    >
                                        {multiple && (
                                            <span
                                                className={cn(
                                                    'grid size-5 shrink-0 place-items-center rounded border text-[12px] font-semibold',
                                                    rank >= 0 ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'border-[var(--ds-border-strong)]',
                                                )}
                                                aria-hidden
                                            >
                                                {rank >= 0 ? rank + 1 : ''}
                                            </span>
                                        )}
                                        <span className="relative aspect-video w-24 shrink-0 overflow-hidden rounded bg-[var(--ds-fill-nav-active)]">
                                            {one.poster_url && <img src={one.poster_url} alt="" loading="lazy" className="size-full object-cover" />}
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="line-clamp-2 font-medium">{one.title}</span>
                                            <span className="text-xs text-[var(--ds-text-secondary)]">{duration(one.duration_ms)}{one.software ? ` · ${one.software.name}` : ''}</span>
                                        </span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                )}
        </div>
    );
}

/** A lesson, new (`lesson` is `{ type }`, in `section`) or changed: what it shows depends on its kind. */
function buildPlannedLessonState(course, sectionTitle, lesson, briefOverride = null) {
    const cleanBrief = (briefOverride ?? lesson.brief ?? '').trim();
    return {
        creationMode: 'course',
        targetLesson: {
            courseId: course.id,
            courseTitle: course.title,
            sectionTitle: sectionTitle || '',
            lessonId: lesson.id,
            lessonTitle: lesson.title,
            brief: cleanBrief,
        },
        draft: __('Produce the planned lesson ":lesson" for the course ":course" (section: :section:brief), then place it directly into its slot (course_id: :cid, lesson_id: :lid) using manage_course_lessons.', {
            lesson: lesson.title,
            course: course.title,
            section: sectionTitle || __('Programme'),
            brief: cleanBrief ? ` — ${cleanBrief}` : '',
            cid: course.id,
            lid: lesson.id,
        }),
    };
}

function LessonDialog({ lesson, section, sectionTitle = '', course = null, base, coursePath, tutorials, webinars = [], onSaved, onClose }) {
    const navigate = useNavigate();
    const fresh = !lesson.id;
    const wasPlanned = !fresh && lesson.type === 'planned';
    const [activeType, setActiveType] = useState(lesson.type);
    const withFile = WITH_FILE.includes(activeType);
    // A new tutorial lesson may take several tutorials, one lesson each; a lesson changed shows one.
    const [picked, setPicked] = useState(lesson.request_id ? [{ request_id: lesson.request_id, title: lesson.title }] : []);
    const [passPercent, setPassPercent] = useState(lesson.pass_percent ?? 80);
    const [webinarId, setWebinarId] = useState(lesson.webinar_id ?? '');
    const many = fresh && activeType === 'tutorial' && picked.length > 1;
    const [title, setTitle] = useState(lesson.title ?? '');
    const [body, setBody] = useState(lesson.body ?? '');
    const [brief, setBrief] = useState(lesson.brief ?? '');
    const [file, setFile] = useState(lesson.file ?? null);
    const [downloadable, setDownloadable] = useState(lesson.downloadable ?? false);
    const [resources, setResources] = useState(lesson.resources ?? []);
    // The questions of a quiz are read by its editor only: the programme carries its rules alone.
    const isQuiz = activeType === 'quiz';
    const [quiz, setQuiz] = useState(isQuiz && (fresh || wasPlanned) ? quizValue(null) : null);
    useEffect(() => {
        if (isQuiz && !fresh && !wasPlanned) {
            api('GET', `${coursePath}/lessons/${lesson.id}/quiz`).then(({ data }) => setQuiz(quizValue(data)), (error) => toast.error(humanError(error)));
        } else if (isQuiz && (fresh || wasPlanned) && !quiz) {
            setQuiz(quizValue(null));
        }
    }, [isQuiz, fresh, wasPlanned, coursePath, lesson.id]); // eslint-disable-line react-hooks/exhaustive-deps

    // Lot 17, PR 17.1: AI Oral Roleplay scenario & weighted rubric loaded on demand in the editor.
    const isRoleplay = activeType === 'roleplay';
    const roleplayEntitlements = course?.roleplay_entitlements ?? null;
    const [roleplay, setRoleplay] = useState(isRoleplay && (fresh || wasPlanned) ? roleplayValue(null, roleplayEntitlements) : null);
    useEffect(() => {
        if (isRoleplay && !fresh && !wasPlanned) {
            api('GET', `${coursePath}/lessons/${lesson.id}/roleplay`).then(({ data }) => setRoleplay(roleplayValue(data, roleplayEntitlements)), (error) => toast.error(humanError(error)));
        } else if (isRoleplay && (fresh || wasPlanned) && !roleplay) {
            setRoleplay(roleplayValue(null, roleplayEntitlements));
        }
    }, [isRoleplay, fresh, wasPlanned, coursePath, lesson.id]); // eslint-disable-line react-hooks/exhaustive-deps
    // The files sent in this dialog and not yet kept by a save: removed if it closes without one.
    const unsaved = useRef([]);
    useEffect(() => () => {
        unsaved.current.forEach((id) => api('DELETE', `${base}/course-files/${id}`).catch(() => {}));
    }, [base]);
    const allTypes = lessonTypes();
    const type = allTypes[activeType];
    const save = useSubmit(async ({ url }) => {
        if (many) {
            // One lesson per tutorial, in the order they were ticked, each with the title of its tutorial.
            let last = null;
            for (const one of picked) {
                // eslint-disable-next-line no-await-in-loop -- one after the other: the order is the programme
                last = await api('POST', `${coursePath}/sections/${section}/lessons`, { type: 'tutorial', request_id: one.request_id });
                onSaved(last.data);
            }
            toast.success(__(':count lessons added.', { count: picked.length }));
            onClose();
            return;
        }
        const content = {
            tutorial: { request_id: picked[0]?.request_id },
            simulation: { request_id: picked[0]?.request_id, pass_percent: Number(passPercent) || 80 },
            text: { body },
            planned: { brief },
            link: { url, body },
            video: { file_id: file?.id },
            audio: { file_id: file?.id, downloadable },
            document: { file_id: file?.id, downloadable },
            quiz: { quiz: quiz && quizInput(quiz) },
            roleplay: { roleplay: roleplay && roleplayInput(roleplay) },
            webinar: { webinar_id: webinarId },
        }[activeType];
        const { data } = fresh
            ? await api('POST', `${coursePath}/sections/${section}/lessons`, { type: activeType, title, ...content })
            : await api('PATCH', `${coursePath}/lessons/${lesson.id}`, { ...(wasPlanned && activeType !== 'planned' ? { type: activeType } : {}), title, ...content });
        // The file of the lesson is kept; one it replaced in this dialog goes.
        unsaved.current = unsaved.current.filter((id) => id !== file?.id);
        onSaved(data);
        onClose();
    });
    const sent = (ready) => {
        unsaved.current.push(ready.id);
        setFile(ready);
        if (title === '') {
            setTitle(ready.name.replace(/\.[^.]+$/, '').slice(0, 120));
        }
    };
    /** An attachment is joined at once: the lesson exists, nothing waits for « Save ». */
    const join = async (ready) => {
        try {
            const { data } = await api('POST', `${coursePath}/lessons/${lesson.id}/resources`, { file_id: ready.id });
            onSaved(data);
            setResources(data.sections.flatMap((s) => s.lessons).find((l) => l.id === lesson.id)?.resources ?? []);
        } catch (error) {
            api('DELETE', `${base}/course-files/${ready.id}`).catch(() => {});
            toast.error(humanError(error));
        }
    };
    const unjoin = async (resource) => {
        try {
            const { data } = await api('DELETE', `${coursePath}/lessons/${lesson.id}/resources/${resource.id}`);
            onSaved(data);
            setResources((now) => now.filter((one) => one.id !== resource.id));
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                flush
                title={fresh ? type.label : (wasPlanned ? __('Remplir ou modifier la leçon à produire') : __('Edit the lesson'))}
                className={cn('flex flex-col', activeType === 'text' || isQuiz || isRoleplay ? 'max-w-3xl' : 'max-w-lg')}
                headerClassName="shrink-0 px-6 pb-2 pt-5 pr-12"
                closeClassName="right-4 top-4"
            >
                <form className="flex min-h-0 flex-1 flex-col" onSubmit={save.submit} data-testid="lesson-dialog">
                    <div className="grid min-h-0 flex-1 gap-4 overflow-y-auto subtle-scroll px-6 py-4">
                    <FormError submission={save} />
                    {wasPlanned && (
                        <div className="grid gap-1.5 rounded-[var(--ds-radius-base)] border border-[color-mix(in_srgb,var(--ds-yellow)_35%,transparent)] bg-[var(--ds-yellow-bg)] p-3">
                            <Label htmlFor="fulfill-type">{__('Contenu de cette leçon')}</Label>
                            <Select
                                id="fulfill-type"
                                value={activeType}
                                onValueChange={setActiveType}
                                options={Object.entries(allTypes).map(([k, v]) => ({ value: k, label: k === 'planned' ? __('Garder « À produire »') : v.label }))}
                            />
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Choose a concrete type (video tutorial, text, quiz…) to fill this slot and unlock publication.')}</p>
                        </div>
                    )}
                    {(activeType === 'tutorial' || activeType === 'simulation') && (
                        <>
                            <TutorialPicker
                                tutorials={tutorials}
                                chosen={picked}
                                multiple={fresh && activeType === 'tutorial'}
                                onChange={(list) => {
                                    setPicked(list);
                                    // The title follows the tutorial until the creator writes their own.
                                    if (list.length === 1 && (title === '' || tutorials.some((other) => other.title === title))) {
                                        setTitle(list[0].title);
                                    }
                                }}
                            />
                            {activeType === 'simulation' && (
                                <div className="grid gap-1.5">
                                    <Label htmlFor="simulation-pass-percent">{__('Minimum pass score (%)')}</Label>
                                    <NumberInput
                                        id="simulation-pass-percent"
                                        min={1}
                                        max={100}
                                        value={passPercent}
                                        onChange={(event) => setPassPercent(event.target.value)}
                                        data-testid="simulation-pass-percent"
                                    />
                                    <p className="text-xs text-[var(--ds-text-secondary)]">
                                        {__('Learners validate this lesson once they reach this score in Evaluation mode.')}
                                    </p>
                                </div>
                            )}
                            {lesson.newer_video && (
                                <p className="flex items-center gap-2 rounded-[var(--ds-radius-base)] bg-[var(--ds-yellow-bg)] px-3 py-2 text-xs text-[var(--ds-yellow)]">
                                    <RefreshCw className="size-3.5" stroke={1.5} aria-hidden />{__('This tutorial was filmed again. Save to take its new version.')}
                                </p>
                            )}
                        </>
                    )}
                    {many
                        ? <p className="text-sm text-[var(--ds-text-secondary)]">{__('Each tutorial becomes a lesson, with its own title, in the order you ticked them.')}</p>
                        : (
                    <div className="grid gap-1.5">
                        <Label htmlFor="lesson-title">{__('Lesson title')}</Label>
                        <input
                            id="lesson-title"
                            value={title}
                            onChange={(event) => setTitle(event.target.value)}
                            required
                            maxLength={120}
                            autoFocus={lesson.type !== 'tutorial'}
                            className="h-9 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-sm focus:outline-none focus-visible:border-[var(--ds-text-muted)]"
                        />
                    </div>
                        )}
                    {activeType === 'text' && (
                        <div className="flex h-[46dvh] min-h-[260px] flex-col overflow-hidden rounded-md border border-[var(--ds-border-strong)]">
                            <Suspense fallback={<Loading />}>
                                <DocumentEditor content={lesson.body ?? ''} onChange={setBody} autofocus={false} />
                            </Suspense>
                        </div>
                    )}
                    {activeType === 'planned' && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="lesson-brief">{__('Ce qu\'il faudra produire')}</Label>
                            <Textarea
                                id="lesson-brief"
                                rows={4}
                                maxLength={4000}
                                value={brief}
                                onChange={(event) => setBrief(event.target.value)}
                                placeholder={__('Ex. Vidéo animée 45 s sur les 3 réflexes sécurité, ou tuto filmé dans Excel…')}
                            />
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Cette leçon reste marquée « À produire » et bloque la publication tant qu\'elle n\'est pas remplie.')}{' '}
                                {!fresh && course ? (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onClose();
                                            navigate('/app/chat', { state: buildPlannedLessonState(course, sectionTitle, { ...lesson, title: title || lesson.title }, brief) });
                                        }}
                                        className="font-medium text-[var(--ds-brand)] hover:underline"
                                        data-testid="dialog-produce-planned-btn"
                                    >
                                        {__('Ask the assistant to produce it')}
                                    </button>
                                ) : (
                                    <Link to="/app/chat" className="font-medium text-[var(--ds-brand)] hover:underline">{__('Ask the assistant to produce it')}</Link>
                                )}
                            </p>
                        </div>
                    )}
                    {isQuiz && (quiz
                        ? (
                            <QuizEditor
                                value={quiz}
                                onChange={setQuiz}
                                // Written from the lessons before it in its section; a new quiz goes at its end.
                                onWrite={() => api('POST', `${coursePath}/sections/${section}/quiz-draft`, fresh ? {} : { lesson: lesson.id })}
                            />
                        )
                        : <Loading />)}
                    {isRoleplay && (roleplay
                        ? (
                            <RoleplayEditor
                                value={roleplay}
                                onChange={setRoleplay}
                                onDraftFromSop={(sopId) => api('POST', `${coursePath}/roleplay-draft`, { sop_id: sopId })}
                            />
                        )
                        : <Loading />)}
                    {withFile && (
                        <div className="grid gap-3">
                            {activeType === 'video' && file?.status === 'ready' && lesson.file?.id === file.id && (
                                <Suspense fallback={<Loading />}>
                                    <VideoFile master={`${base}/course-files/${file.id}/hls/master`} poster={lesson.poster_url} />
                                </Suspense>
                            )}
                            {file && (
                                <p className="flex items-center gap-2 rounded-md bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-sm" data-testid="lesson-file">
                                    <type.icon className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                                    <span className="min-w-0 flex-1 truncate">{file.name}</span>
                                    <VideoState file={file} />
                                    <span className="text-xs text-[var(--ds-text-secondary)]">{fileSize(file.size)}</span>
                                </p>
                            )}
                            {file?.status === 'processing' && (
                                <p className="text-xs text-[var(--ds-text-secondary)]">{__('The video is being prepared in several qualities. You can save the lesson now: it will be playable in a few minutes.')}</p>
                            )}
                            {file?.status === 'failed' && (
                                <p className="text-xs text-[var(--ds-danger)]">{__('This video could not be prepared: replace it.')} {file.failure_reason}</p>
                            )}
                            <FileSender
                                base={base}
                                kind={activeType}
                                label={file ? __('Replace the file') : { video: __('Choose a video'), audio: __('Choose an audio file'), document: __('Choose a PDF') }[activeType]}
                                onSent={sent}
                            />
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {{
                                    video: __('MP4, MOV, WEBM or MKV, 2 GB at most.'),
                                    audio: __('MP3, M4A, WAV, OGG or AAC, 200 MB at most.'),
                                    document: __('PDF, 100 MB at most.'),
                                }[activeType]}
                            </p>
                            {activeType !== 'video' && (
                            <label className="flex items-center gap-3 text-sm">
                                <Switch checked={downloadable} onCheckedChange={setDownloadable} />
                                <span>
                                    {__('Download allowed')}
                                    <span className="block text-xs text-[var(--ds-text-secondary)]">
                                        {downloadable
                                            ? __('On: the learner can download it from the lesson resources.')
                                            : __('Off: the learner reads it in the page only.')}
                                    </span>
                                </span>
                            </label>
                            )}
                        </div>
                    )}
                    {activeType === 'link' && (
                        <div className="grid gap-3">
                            <Field
                                label={__('Address')}
                                name="url"
                                type="url"
                                defaultValue={lesson.url ?? ''}
                                required
                                maxLength={2000}
                                placeholder="https://"
                                hint={__('A YouTube, Vimeo, or Loom video plays in the page. Another page opens in a frame, or in a new tab if its site refuses.')}
                            />
                            <div className="grid gap-1.5">
                                <Label htmlFor="lesson-link-chapters">{__('Chapters & notes (optional)')}</Label>
                                <Textarea
                                    id="lesson-link-chapters"
                                    rows={5}
                                    value={body}
                                    onChange={(e) => setBody(e.target.value)}
                                    maxLength={60000}
                                    placeholder={"[00:00] Introduction — Présentation rapide\n[02:15] Réglage — Points de vigilance"}
                                />
                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                    {__('Add one timestamped chapter per line (e.g. [02:15] Title) so learners can jump directly to each key moment.')}
                                </p>
                            </div>
                        </div>
                    )}
                    {activeType === 'webinar' && (
                        <div className="grid gap-2">
                            <Label htmlFor="lesson-webinar">{__('Webinar to embed')}</Label>
                            {webinars.length === 0
                                ? (
                                    <p className="rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] p-3 text-sm text-[var(--ds-text-secondary)]">
                                        {__('No webinar created yet.')}{' '}
                                        <Link to="/app/webinars" className="font-medium text-[var(--ds-brand)] hover:underline">{__('Create a webinar')}</Link>
                                    </p>
                                )
                                : (
                                    <Select
                                        id="lesson-webinar"
                                        value={webinarId || NONE}
                                        onValueChange={(value) => {
                                            const next = value === NONE ? '' : value;
                                            setWebinarId(next);
                                            const chosen = webinars.find((w) => w.id === next);
                                            if (chosen && title.trim() === '') {
                                                setTitle(chosen.title.slice(0, 120));
                                            }
                                        }}
                                        options={[
                                            { value: NONE, label: __('Select a webinar') },
                                            ...webinars.map((w) => ({ value: w.id, label: `${w.title}${w.has_replay ? ` (${__('Replay ready')})` : ''}` })),
                                        ]}
                                    />
                                )}
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Learners register in one click from this course to join the AI live room, then access the chaptered replay and Q&A summary once ended.')}
                            </p>
                        </div>
                    )}
                    {!fresh && (
                        <section className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-4" data-testid="lesson-resources">
                            <h3 className="font-sans text-sm font-semibold">{__('Attachments')}</h3>
                            {resources.length > 0 && (
                                <ul className="divide-y divide-[var(--ds-border-divider)] rounded-md border border-[var(--ds-border-strong)]">
                                    {resources.map((resource) => (
                                        <li key={resource.id} className="flex items-center gap-2 px-3 py-1.5 text-sm">
                                            <Paperclip className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                                            <span className="min-w-0 flex-1 truncate">{resource.file.name}</span>
                                            <span className="text-xs text-[var(--ds-text-secondary)]">{fileSize(resource.file.size)}</span>
                                            <Button type="button" variant="ghost" size="icon-sm" aria-label={__('Remove :name', { name: resource.file.name })} onClick={() => unjoin(resource)}><Trash2 /></Button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <FileSender base={base} kind="attachment" label={__('Add an attachment')} onSent={join} />
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Files the learner takes away: a template, an exercise. 100 MB at most each.')}</p>
                        </section>
                    )}
                    </div>
                    <div className="flex shrink-0 items-center justify-end gap-2 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-6 py-3">
                        <Button type="button" variant="ghost" onClick={onClose}>{__('Cancel')}</Button>
                        <Button type="submit" busy={save.busy} disabled={(activeType === 'tutorial' && picked.length === 0) || (withFile && !file) || (isQuiz && !quiz) || (isRoleplay && (!roleplay || roleplay.entitled_roleplay === false)) || (activeType === 'webinar' && !webinarId)}>
                            {many ? __('Add :count lessons', { count: picked.length }) : fresh ? __('Add the lesson') : (wasPlanned && activeType !== 'planned' ? __('Remplir la leçon') : __('Save'))}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** The programme: the sections and their lessons, moved by a drag or by the arrows. */
function Programme({ course, base, coursePath, tutorials, webinars = [], onSaved }) {
    const navigate = useNavigate();
    const [editing, setEditing] = useState(null);
    const [renaming, setRenaming] = useState(null);
    const [dragged, setDragged] = useState(null);
    const [over, setOver] = useState(null);
    const types = lessonTypes();

    const call = async (method, path, body) => {
        try {
            const { data } = await api(method, `${coursePath}${path}`, body);
            onSaved(data);
        } catch (error) {
            toast.error(humanError(error));
        }
    };
    /** The order the page shows, sent whole: the server refuses one that forgets a lesson. */
    const arrange = (sections) => {
        onSaved({ ...course, sections });
        return call('PUT', '/programme', { sections: sections.map((s) => ({ id: s.id, lessons: s.lessons.map((l) => l.id) })) });
    };
    /** `lesson` goes before `before` in `section`, or at its end. */
    const move = (lessonId, sectionId, before = null) => {
        if (lessonId === before) {
            return;
        }
        const lesson = course.sections.flatMap((s) => s.lessons).find((l) => l.id === lessonId);
        const sections = course.sections.map((s) => ({ ...s, lessons: s.lessons.filter((l) => l.id !== lessonId) }));
        const target = sections.find((s) => s.id === sectionId);
        const at = before ? target.lessons.findIndex((l) => l.id === before) : target.lessons.length;
        target.lessons.splice(at < 0 ? target.lessons.length : at, 0, lesson);
        arrange(sections);
    };
    const step = (section, index, by) => {
        const lessons = [...section.lessons];
        const to = index + by;
        if (to >= 0 && to < lessons.length) {
            [lessons[index], lessons[to]] = [lessons[to], lessons[index]];
            arrange(course.sections.map((s) => (s.id === section.id ? { ...s, lessons } : s)));
            return;
        }
        // Past the edge of its section: into the next one, or the previous.
        const next = course.sections[course.sections.findIndex((s) => s.id === section.id) + by];
        if (next) {
            move(section.lessons[index].id, next.id, by > 0 ? next.lessons[0]?.id ?? null : null);
        }
    };
    const stepSection = (index, by) => {
        const sections = [...course.sections];
        const to = index + by;
        if (to >= 0 && to < sections.length) {
            [sections[index], sections[to]] = [sections[to], sections[index]];
            arrange(sections);
        }
    };
    const drop = (sectionId, before) => (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (dragged) {
            move(dragged, sectionId, before);
        }
        setDragged(null);
        setOver(null);
    };
    const allow = (key) => (event) => {
        if (dragged) {
            event.preventDefault();
            event.stopPropagation();
            setOver(key);
        }
    };
    const last = course.sections.length - 1;

    return (
        <div className="grid w-full min-w-0 max-w-3xl grid-cols-1 gap-4" data-testid="programme">
            {course.sections.map((section, index) => (
                <Card variant="flat"
                    key={section.id}
                    className={cn(
                        'min-w-0',
                        over === section.id && 'ring-1 ring-[var(--ds-brand)]',
                    )}
                    onDragOver={allow(section.id)}
                    onDrop={drop(section.id, null)}
                >
                    <div className="flex min-w-0 items-center gap-1 px-3 py-2">
                        {renaming === section.id
                            ? (
                                <form
                                    className="flex min-w-0 flex-1 flex-wrap gap-2"
                                    onSubmit={async (event) => {
                                        event.preventDefault();
                                        await call('PATCH', `/sections/${section.id}`, { title: new FormData(event.currentTarget).get('title') });
                                        setRenaming(null);
                                    }}
                                >
                                    <input
                                        name="title"
                                        defaultValue={section.title}
                                        required
                                        maxLength={120}
                                        autoFocus
                                        aria-label={__('Section title')}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Escape') {
                                                event.preventDefault();
                                                setRenaming(null);
                                            }
                                        }}
                                        className="h-8 min-w-0 basis-full rounded-md border sm:flex-1 border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-2 text-sm"
                                    />
                                    <SuiteButton type="submit" size="sm" variant="outline">{__('Rename')}</SuiteButton>
                                    <SuiteButton type="button" size="sm" variant="ghost" onClick={() => setRenaming(null)}>{__('Cancel')}</SuiteButton>
                                </form>
                            )
                            : (
                                <>
                                    <h2 className="min-w-0 flex-1 truncate font-sans text-sm font-semibold">{section.title}</h2>
                                    <SuiteButton variant="ghost" size="icon-sm" aria-label={__('Move :name up', { name: section.title })} disabled={index === 0} onClick={() => stepSection(index, -1)}><ArrowUp size={16} stroke={1.5} aria-hidden /></SuiteButton>
                                    <SuiteButton variant="ghost" size="icon-sm" aria-label={__('Move :name down', { name: section.title })} disabled={index === last} onClick={() => stepSection(index, 1)}><ArrowDown size={16} stroke={1.5} aria-hidden /></SuiteButton>
                                    <SuiteButton variant="ghost" size="icon-sm" aria-label={__('Rename :name', { name: section.title })} onClick={() => setRenaming(section.id)}><Pencil size={16} stroke={1.5} aria-hidden /></SuiteButton>
                                    <ConfirmDialog
                                        trigger={<SuiteButton variant="ghost" size="icon-sm" aria-label={__('Delete :name', { name: section.title })}><Trash2 size={16} stroke={1.5} aria-hidden /></SuiteButton>}
                                        title={__('Delete :name?', { name: section.title })}
                                        description={section.lessons.length ? __('Its lessons are deleted with it.') : __('This section is empty.')}
                                        confirm={__('Delete')}
                                        onConfirm={() => call('DELETE', `/sections/${section.id}`)}
                                    />
                                </>
                            )}
                    </div>
                    <ul className="divide-y divide-[var(--ds-border-divider)]">
                        {section.lessons.map((lesson, place) => {
                            const Icon = types[lesson.type]?.icon ?? FileText;
                            return (
                                <li
                                    key={lesson.id}
                                    draggable
                                    onDragStart={(event) => { event.dataTransfer.effectAllowed = 'move'; setDragged(lesson.id); }}
                                    onDragEnd={() => { setDragged(null); setOver(null); }}
                                    onDragOver={allow(lesson.id)}
                                    onDrop={drop(section.id, lesson.id)}
                                    className={cn(
                                        'flex min-w-0 flex-wrap items-center gap-1 px-3 py-1.5 text-sm sm:gap-2',
                                        dragged === lesson.id && 'opacity-40',
                                        over === lesson.id && dragged !== lesson.id && 'shadow-[inset_0_2px_0_var(--ds-brand)]',
                                    )}
                                >
                                    <GripVertical stroke={1.5} className="hidden size-4 shrink-0 cursor-grab text-[var(--ds-text-muted)] sm:block" aria-hidden />
                                    <Icon stroke={1.5} className={cn('size-4 shrink-0', lesson.type === 'planned' ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-text-secondary)]')} aria-hidden />
                                    <span className="min-w-0 flex-[1_1_8rem]">
                                        <span className="line-clamp-2 break-words sm:line-clamp-1">{lesson.title}</span>
                                        {lesson.type === 'planned' && lesson.brief && <span className="block truncate text-xs text-[var(--ds-text-muted)]">{lesson.brief}</span>}
                                        {lesson.type === 'roleplay' && lesson.roleplay && (
                                            <span className="block truncate text-xs text-[var(--ds-text-muted)]">
                                                {lesson.roleplay.persona_name} · {__(':count criteria', { count: lesson.roleplay.criteria_count })} · {lesson.roleplay.max_minutes} min
                                            </span>
                                        )}
                                    </span>
                                    {lesson.type === 'roleplay' && lesson.roleplay?.mode === 'certifying' && (
                                        <Badge variant="outline">{__('Certifying')}</Badge>
                                    )}
                                    {lesson.type === 'planned' && (
                                        <>
                                            <Badge variant="warning">{__('À produire')}</Badge>
                                            <SuiteButton
                                                type="button"
                                                size="xs"
                                                variant="outline"
                                                className="shrink-0 gap-1 text-[var(--ds-brand)]"
                                                onClick={() => navigate('/app/chat', { state: buildPlannedLessonState(course, section.title, lesson) })}
                                                data-testid="produce-planned-lesson-btn"
                                            >
                                                <Sparkles className="size-3" />{__('Produce with AI')}
                                            </SuiteButton>
                                        </>
                                    )}
                                    {lesson.type === 'webinar' && lesson.webinar?.has_replay && <Badge variant="success">{__('Replay ready')}</Badge>}
                                    {lesson.newer_video && <Badge variant="warning">{__('New version')}</Badge>}
                                    <VideoState file={lesson.type === 'video' ? lesson.file : null} />
                                    {lesson.resources?.length > 0 && <span className="flex items-center gap-0.5 text-xs text-[var(--ds-text-muted)]"><Paperclip stroke={1.5} className="size-3" aria-hidden />{lesson.resources.length}</span>}
                                    {lesson.duration_ms ? <span className="text-xs text-[var(--ds-text-muted)]">{duration(lesson.duration_ms)}</span> : null}
                                    <SuiteButton variant="ghost" size="icon-sm" aria-label={__('Move :name up', { name: lesson.title })} disabled={index === 0 && place === 0} onClick={() => step(section, place, -1)}><ArrowUp size={16} stroke={1.5} aria-hidden /></SuiteButton>
                                    <SuiteButton variant="ghost" size="icon-sm" aria-label={__('Move :name down', { name: lesson.title })} disabled={index === last && place === section.lessons.length - 1} onClick={() => step(section, place, 1)}><ArrowDown size={16} stroke={1.5} aria-hidden /></SuiteButton>
                                    <SuiteButton variant="ghost" size="icon-sm" aria-label={__('Edit :name', { name: lesson.title })} onClick={() => setEditing({ lesson, section: section.id, sectionTitle: section.title })}><Pencil size={16} stroke={1.5} aria-hidden /></SuiteButton>
                                    <ConfirmDialog
                                        trigger={<SuiteButton variant="ghost" size="icon-sm" aria-label={__('Delete :name', { name: lesson.title })}><Trash2 size={16} stroke={1.5} aria-hidden /></SuiteButton>}
                                        title={__('Delete :name?', { name: lesson.title })}
                                        description={lesson.type === 'tutorial' || lesson.type === 'simulation' ? __('The tutorial stays in your library.') : __('What this lesson holds is lost, its files too.')}
                                        confirm={__('Delete')}
                                        onConfirm={() => call('DELETE', `/lessons/${lesson.id}`)}
                                    />
                                </li>
                            );
                        })}
                        {section.lessons.length === 0 && <li className="px-3 py-3 text-sm text-[var(--ds-text-secondary)]">{__('No lesson in this section yet.')}</li>}
                    </ul>
                    <footer className="border-t border-[var(--ds-border-divider)] p-2">
                        <DropdownMenu>
                            {/* The trigger itself, not a Button inside it: the menu is placed from the element Radix holds. */}
                            <DropdownMenuTrigger className={buttonVariants({ variant: 'ghost', size: 'sm' })}>
                                <Plus size={16} stroke={1.5} aria-hidden />{__('Add a lesson')}
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start" side="bottom" className="grid w-[min(32rem,calc(100vw-2rem))] grid-cols-1 gap-0.5 p-1.5 sm:grid-cols-2">
                                {Object.entries(types).map(([type, { label, icon: Icon }]) => (
                                    <DropdownMenuItem key={type} className="whitespace-nowrap" onSelect={() => setEditing({ lesson: { type }, section: section.id })}>
                                        <Icon stroke={1.5} className="size-4 shrink-0" />
                                        <span className="truncate">{label}</span>
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </footer>
                </Card>
            ))}
            <form
                className="grid min-w-0 grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_auto]"
                onSubmit={async (event) => {
                    event.preventDefault();
                    const form = event.currentTarget;
                    await call('POST', '/sections', { title: new FormData(form).get('title') });
                    form.reset();
                }}
            >
                <input name="title" required maxLength={120} placeholder={__('New section')} aria-label={__('New section')} className="h-9 w-full min-w-0 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-sm" />
                <SuiteButton type="submit" variant="outline"><Plus size={16} stroke={1.5} aria-hidden />{__('Add a section')}</SuiteButton>
            </form>
            {editing && (
                <LessonDialog
                    key={editing.lesson.id ?? `new-${editing.lesson.type}`}
                    lesson={editing.lesson}
                    section={editing.section}
                    sectionTitle={editing.sectionTitle || ''}
                    course={course}
                    base={base}
                    coursePath={coursePath}
                    tutorials={tutorials}
                    webinars={webinars}
                    onSaved={onSaved}
                    onClose={() => setEditing(null)}
                />
            )}
        </div>
    );
}

/** Where the course stands, and what moves it: published, back to a draft, archived, deleted. */
function Publication({ course, coursePath, onSaved }) {
    const navigate = useNavigate();
    const move = async (status, said) => {
        try {
            const { data } = await api('PATCH', coursePath, { status });
            onSaved(data);
            toast.success(said);
        } catch (error) {
            toast.error(humanError(error));
        }
    };
    const lessons = course.sections.flatMap((s) => s.lessons);
    const waiting = lessons.filter((l) => l.type === 'video' && l.file?.status !== 'ready');
    const planned = lessons.filter((l) => l.type === 'planned');
    // What holds the publication back, then what is only advised: as the server checks it, and more.
    const checks = [
        { ok: lessons.length > 0, required: true, label: __('One lesson at least') },
        {
            ok: planned.length === 0,
            required: true,
            label: planned.length
                ? __('Leçons à produire (:count) : :names', { count: planned.length, names: planned.slice(0, 3).map((l) => l.title).join(', ') })
                : __('Toutes les leçons sont produites'),
        },
        { ok: waiting.length === 0, required: true, label: waiting.length ? __('Videos not ready: :names', { names: waiting.map((l) => l.title).join(', ') }) : __('Every video is ready') },
        { ok: Boolean(course.description), label: __('A description') },
        { ok: course.objectives.length > 0, label: __('What the person will learn') },
        { ok: course.has_image || Boolean(course.poster_url), label: __('An image') },
        { ok: course.sections.every((s) => s.lessons.length > 0), label: __('No empty section') },
        { ok: !lessons.some((l) => l.newer_video), label: __('Tutorials on their latest version') },
    ];
    const ready = checks.every((c) => c.ok || !c.required);
    const duplicate = async () => {
        try {
            const { data } = await api('POST', `${coursePath}/duplicate`);
            toast.success(__('Copy made: it is a draft.'));
            navigate(`/app/courses/${data.id}`);
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <div className="grid max-w-2xl gap-4" data-testid="publication">
            <p className="flex items-center gap-2 text-sm">
                <Badge variant={courseStatusVariant[course.status]}>{courseStatusLabels()[course.status]}</Badge>
                <span className="text-[var(--ds-text-secondary)]">{contents(course)}</span>
            </p>
            <ul className="grid gap-1.5 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] p-4 shadow-[var(--ds-shadow-card-flat)]" data-testid="checks" aria-label={__('Before publishing')}>
                {checks.map((check) => (
                    <li key={check.label} className="flex items-center gap-2 text-sm">
                        {check.ok
                            ? <CircleCheck className="size-4 shrink-0 text-[var(--ds-green)]" aria-hidden />
                            : <CircleAlert className={cn('size-4 shrink-0', check.required ? 'text-[var(--ds-danger)]' : 'text-[var(--ds-yellow)]')} aria-hidden />}
                        <span className={cn(!check.ok && 'text-[var(--ds-text-primary)]', check.ok && 'text-[var(--ds-text-secondary)]')}>{check.label}</span>
                        {!check.ok && <span className="text-xs text-[var(--ds-text-muted)]">{check.required ? __('required') : __('advised')}</span>}
                    </li>
                ))}
            </ul>
            <div className="flex flex-wrap gap-2">
                <Button asChild variant="outline"><Link to={`/app/courses/${course.id}/preview`}><Eye />{__('Preview as a learner')}</Link></Button>
                <Button variant="outline" onClick={duplicate}><Copy />{__('Duplicate')}</Button>
            </div>
            {course.status === 'published'
                ? (
                    <>
                        <p className="text-sm text-[var(--ds-text-secondary)]">{__('This course is published: your employees find it in their catalogue.')}</p>
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" onClick={() => move('draft', __('The course is a draft again.'))}>{__('Unpublish')}</Button>
                            <Button variant="outline" onClick={() => move('archived', __('Course archived.'))}>{__('Archive')}</Button>
                        </div>
                    </>
                )
                : (
                    <>
                        <p className="text-sm text-[var(--ds-text-secondary)]">
                            {!ready
                                ? __('What is required above holds the publication back.')
                                : course.status === 'archived'
                                    ? __('Archived: it is out of the catalogue. Publish it again to bring it back.')
                                    : __('A draft: only who builds the courses sees it.')}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <ConfirmDialog
                                trigger={<Button disabled={!ready}>{__('Publish')}</Button>}
                                title={__('Publish :name?', { name: course.title })}
                                description={__('Everyone in your company will be able to follow it.')}
                                confirm={__('Publish')}
                                destructive={false}
                                onConfirm={() => move('published', __('Course published.'))}
                            />
                            {course.status === 'archived' && <Button variant="outline" onClick={() => move('draft', __('The course is a draft again.'))}>{__('Back to draft')}</Button>}
                            {(course.status === 'draft' || course.status === 'archived') && (
                                <ConfirmDialog
                                    trigger={<Button variant="outline" className="text-[var(--ds-danger)]">{__('Delete the course')}</Button>}
                                    title={__('Delete :name?', { name: course.title })}
                                    description={__('Its sections and its lessons are deleted. The tutorials stay in your library.')}
                                    confirm={__('Delete')}
                                    onConfirm={async () => {
                                        await api('DELETE', coursePath);
                                        navigate('/app/courses');
                                    }}
                                />
                            )}
                        </div>
                    </>
                )}
            {course.status !== 'draft' && <ScormExportCard coursePath={coursePath} courseTitle={course.title} />}
        </div>
    );
}

/** SCORM 1.2 package exporter for external LMS platforms (Lot 9, PR 2). */
function ScormExportCard({ coursePath, courseTitle }) {
    const [mediaMode, setMediaMode] = useState('embedded');
    const [busy, setBusy] = useState(false);

    const downloadScorm = async () => {
        setBusy(true);
        try {
            const response = await fetch(`${coursePath}/export/scorm?media=${encodeURIComponent(mediaMode)}`, {
                credentials: 'same-origin',
                headers: requestHeaders({}, false),
            });
            if (!response.ok) {
                let msg = __('SCORM export failed.');
                if (response.status < 500) {
                    try {
                        const err = await response.json();
                        if (err?.message && err?.code !== 'unexpected_error') {
                            msg = err.message;
                        }
                    } catch {}
                }
                throw new Error(msg);
            }
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            const slug = String(courseTitle || 'formation').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'formation';
            a.href = url;
            a.download = `${slug}-scorm12.zip`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
            toast.success(__('SCORM 1.2 package downloaded.'));
        } catch (e) {
            toast.error(e.message || __('SCORM export failed.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className="mt-4 grid gap-3 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-0)] p-4 shadow-[var(--ds-shadow-card-flat)]" data-testid="scorm-export">
            <div>
                <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Export to an external LMS (SCORM 1.2)')}</h3>
                <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                    {__('Download a standard SCORM 1.2 ZIP package compatible with Moodle, 360Learning, TalentLMS and corporate LMS platforms.')}
                </p>
            </div>
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid min-w-0 flex-1 gap-2 sm:max-w-sm">
                    <Label htmlFor="scorm-media-mode">{__('Video packaging')}</Label>
                    <Select
                        id="scorm-media-mode"
                        value={mediaMode}
                        onValueChange={setMediaMode}
                        options={[
                            { value: 'embedded', label: __('Embedded videos (100% offline ZIP)') },
                            { value: 'linked', label: __('Signed links (lightweight ZIP)') },
                        ]}
                    />
                </div>
                <Button variant="outline" busy={busy} onClick={downloadScorm}>
                    <Download className="size-4" aria-hidden />
                    {__('Download SCORM 1.2 (.zip)')}
                </Button>
            </div>
        </section>
    );
}

export function Course() {
    const { id } = useParams();
    const navigate = useNavigate();
    const { role, workspace } = useSession();
    const [search] = useSearchParams();
    const [tab, setTab] = useState(search.get('tab') ?? 'programme');
    const [saved, setSaved] = useState(null);
    // Another course, a copy just made for instance, opens on its programme.
    useEffect(() => setTab(search.get('tab') ?? 'programme'), [id]); // eslint-disable-line react-hooks/exhaustive-deps
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const coursePath = `${base}/courses/${id}`;
    const { data, error, loading, reload } = useResource(async () => {
        if (!allowed) {
            return null;
        }
        const [course, library, software, categories, webinars] = await Promise.all([
            api('GET', coursePath),
            api('GET', `${base}/library`),
            api('GET', `${base}/software`),
            api('GET', `${base}/categories`),
            api('GET', `${base}/webinars`).catch(() => ({ data: [] })),
        ]);
        setSaved(null);
        return { course: course.data, tutorials: library.data.filter((one) => !one.archived), software: software.data, categories: categories.data, webinars: webinars.data ?? [] };
    }, `${workspace.id}:${id}`);

    // While a video sent by the creator is prepared, the course is read again: its lesson turns playable by itself.
    const shown = saved ?? data?.course;
    const preparing = shown?.sections.some((s) => s.lessons.some((l) => l.file?.status === 'processing')) ?? false;
    useEffect(() => {
        if (!preparing) {
            return undefined;
        }
        const timer = setInterval(async () => {
            try {
                setSaved((await api('GET', coursePath)).data);
            } catch {
                // The next turn tries again.
            }
        }, 8000);
        return () => clearInterval(timer);
    }, [preparing, coursePath]);

    if (!allowed) {
        return <Forbidden />;
    }
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    if (!data) {
        return null;
    }

    // What the last change answered is the course: no second read.
    const course = saved ?? data.course;
    const sections = [
        {
            label: __('Content'),
            items: [
                { key: 'programme', icon: ListChecks, label: __('Programme') },
                { key: 'sheet', icon: FileText, label: __('Sheet') },
            ],
        },
        {
            label: __('Publication'),
            items: [
                { key: 'publication', icon: Globe, label: __('Publication') },
                { key: 'governance', icon: ShieldCheck, label: __('Governance') },
                { key: 'announcements', icon: Megaphone, label: __('Announcements') },
                { key: 'reviews', icon: Star, label: __('Reviews') },
                { key: 'sale', icon: Banknote, label: __('Sale') },
            ],
        },
    ];

    return (
        <>
            <header className="mb-6 grid gap-3">
                <Link to="/app/courses" className={cn(badgeLink, 'justify-self-start')}><ArrowLeft className="size-3" />{__('Courses')}</Link>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex min-w-0 flex-wrap items-center gap-3">
                        <h1 className="min-w-0 text-2xl font-semibold tracking-tight sm:text-3xl">{course.title}</h1>
                        <Badge variant={courseStatusVariant[course.status]}>{courseStatusLabels()[course.status]}</Badge>
                        {course.status === 'published' && <FreshnessBadge freshness={course.freshness} />}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                    {course.sections.some(section => section.lessons.length > 0) && (
                        <SuiteButton variant="secondary" asChild>
                            <Link to={'/app/courses/' + course.id + '/preview'} data-testid="course-learner-preview">
                                <Eye size={16} stroke={1.5} aria-hidden /> {__('Learner preview')}
                            </Link>
                        </SuiteButton>
                    )}
                    {course.status === 'published' && (
                        <PublishVersionDialog course={course} base={base} onPublished={reload} />
                    )}
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => navigate('/app/chat', {
                            state: {
                                creationMode: 'course',
                                draft: __('Read my existing course ":title" (id: :id) with read_course and help me complete or enrich its programme (fill planned lessons, add quizzes, recaps, or a live onboarding agent).', {
                                    title: course.title,
                                    id: course.id,
                                }),
                            },
                        })}
                        data-testid="complete-course-ai-btn"
                    >
                        <Sparkles className="size-3.5" />
                        {__('Complete with AI')}
                    </Button>
                    </div>
                </div>
            </header>
            <SideSubMenuLayout
                sections={sections}
                value={tab}
                onChange={setTab}
                ariaLabel={__('Course sections')}
            >
                {tab === 'programme' && <Programme course={course} base={base} coursePath={coursePath} tutorials={data.tutorials} webinars={data.webinars} onSaved={setSaved} />}
                {tab === 'sheet' && <Sheet key={course.updated_at} course={course} base={base} software={data.software} categories={data.categories} onSaved={setSaved} />}
                {tab === 'publication' && <Publication course={course} coursePath={coursePath} onSaved={setSaved} />}
                {tab === 'governance' && <CourseGovernancePanel course={course} base={base} onCourseChanged={reload} />}
                {tab === 'announcements' && <CourseAnnouncementsEditor coursePath={coursePath} published={course.status === 'published'} />}
                {tab === 'reviews' && <CourseReviewsEditor coursePath={coursePath} />}
                {tab === 'sale' && <CourseSale coursePath={coursePath} course={course} />}
            </SideSubMenuLayout>
        </>
    );
}
