import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconClock as Clock, IconSchool as GraduationCap, IconLoader2 as Loader2, IconPlus as Plus, IconSparkles as Sparkles } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label } from '../ui/input';
import { Badge } from '../ui/misc';
import { SearchWithSuggestions } from '../ui/search-input';
import { Select } from '../ui/select';

const NEW_SECTION = '__new__';

/**
 * Reusable 1-click bridge from any ready tutorial / 2D video (Library, Chat, Video Canvas)
 * into either:
 * - An existing course (filling a « À produire » planned slot OR appending to a section),
 * - A brand-new course created on the fly with this video as lesson 1,
 * - Or a pre-seeded AI Chat conversation in `course` mode to build a full programme around it.
 */
export function AddToCourseDialog({ open, onOpenChange, workspaceId, requestId, title = '', onAdded }) {
    const navigate = useNavigate();
    const base = `/api/workspaces/${workspaceId}`;

    const [mode, setMode] = useState('existing'); // 'existing' | 'new'
    const [loadingCourses, setLoadingCourses] = useState(false);
    // The courses are never all loaded: a few recent ones at first, then those found by what is typed. A company may have thousands.
    const [courses, setCourses] = useState([]);
    const [total, setTotal] = useState(0);
    const [courseQuery, setCourseQuery] = useState('');
    const [chosen, setChosen] = useState(null);
    const [courseId, setCourseId] = useState('');
    const [courseDetail, setCourseDetail] = useState(null);
    const [loadingDetail, setLoadingDetail] = useState(false);

    // Existing course destination: either `planned:<lessonId>` or `section:<sectionId>` or `section:__new__`
    const [destination, setDestination] = useState('');
    const [lessonTitle, setLessonTitle] = useState(title || '');
    const [newCourseTitle, setNewCourseTitle] = useState(title || '');
    const [newSectionTitle, setNewSectionTitle] = useState(__('Module 1'));
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!open || !workspaceId) return undefined;
        let alive = true;
        setLessonTitle(title || '');
        setNewCourseTitle(title || '');
        setNewSectionTitle(__('Module 1'));
        setLoadingCourses(true);

        api('GET', `${base}/courses?limit=8`)
            .then(({ data, total: count }) => {
                if (!alive) return;
                const recent = data || [];
                setCourses(recent);
                setTotal(count || 0);
                if (recent.length === 0) {
                    setMode('new');
                    setCourseId('');
                    setChosen(null);
                    setCourseQuery('');
                } else {
                    setMode('existing');
                    setCourseId('');
                    setChosen(null);
                    setCourseQuery('');
                }
            })
            .catch((err) => {
                if (alive) toast.error(humanError(err));
            })
            .finally(() => {
                if (alive) setLoadingCourses(false);
            });

        return () => { alive = false; };
    }, [open, workspaceId, base, title]);

    // What is typed is looked up on the server, a moment after the last key: the list under the field is always short.
    useEffect(() => {
        if (!open || !workspaceId) return undefined;
        const typed = courseQuery.trim();
        if (chosen && typed === chosen.title) return undefined;
        let alive = true;
        const timer = setTimeout(() => {
            api('GET', `${base}/courses?limit=${typed ? 20 : 8}&q=${encodeURIComponent(typed)}`)
                .then(({ data }) => { if (alive) setCourses(data || []); })
                .catch(() => {});
        }, 200);
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [open, workspaceId, base, courseQuery, chosen]);

    useEffect(() => {
        if (!open || mode !== 'existing' || !courseId) {
            setCourseDetail(null);
            return undefined;
        }
        let alive = true;
        setLoadingDetail(true);
        api('GET', `${base}/courses/${courseId}`)
            .then(({ data }) => {
                if (!alive) return;
                setCourseDetail(data);
                const planned = [];
                for (const sec of data?.sections || []) {
                    for (const les of sec.lessons || []) {
                        if (les.type === 'planned') {
                            planned.push({ ...les, sectionTitle: sec.title });
                        }
                    }
                }
                if (planned.length > 0) {
                    setDestination(`planned:${planned[0].id}`);
                } else if ((data?.sections || []).length > 0) {
                    setDestination(`section:${data.sections[0].id}`);
                } else {
                    setDestination(`section:${NEW_SECTION}`);
                }
            })
            .catch((err) => {
                if (alive) toast.error(humanError(err));
            })
            .finally(() => {
                if (alive) setLoadingDetail(false);
            });
        return () => { alive = false; };
    }, [open, mode, courseId, base]);

    const plannedLessons = [];
    for (const sec of courseDetail?.sections || []) {
        for (const les of sec.lessons || []) {
            if (les.type === 'planned') {
                plannedLessons.push({ ...les, sectionTitle: sec.title });
            }
        }
    }

    const duplicate = mode === 'existing' && courseDetail?.sections?.some(section =>
        section.lessons?.some(lesson => lesson.type === 'tutorial' && lesson.request_id === requestId),
    );

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!requestId || busy || duplicate || (mode === 'existing' && (!destination || !courseDetail))) return;
        setBusy(true);
        try {
            if (mode === 'new') {
                const cleanCourseTitle = newCourseTitle.trim() || title || __('Untitled course');
                const cleanSecTitle = newSectionTitle.trim() || __('Module 1');
                const { data: created } = await api('POST', `${base}/courses`, { title: cleanCourseTitle });
                const sectionId = created.sections?.[0]?.id;
                if (!sectionId) throw new Error(__('Something went wrong on our side. Try again in a moment.'));
                await api('PATCH', `${base}/courses/${created.id}/sections/${sectionId}`, { title: cleanSecTitle });
                await api('POST', `${base}/courses/${created.id}/sections/${sectionId}/lessons`, {
                    type: 'tutorial',
                    request_id: requestId,
                    ...(lessonTitle.trim() ? { title: lessonTitle.trim() } : {}),
                });
                toast.success(__('Course created with this video!'));
                onOpenChange(false);
                onAdded?.(created.id);
                navigate(`/app/courses/${created.id}`);
                return;
            }

            if (!courseId) return;
            if (destination.startsWith('planned:')) {
                const lessonId = destination.slice('planned:'.length);
                await api('PATCH', `${base}/courses/${courseId}/lessons/${lessonId}`, {
                    type: 'tutorial',
                    request_id: requestId,
                });
                toast.success(__('Planned lesson filled with this video!'));
            } else {
                let targetSectionId = destination.startsWith('section:') ? destination.slice('section:'.length) : NEW_SECTION;
                if (targetSectionId === NEW_SECTION || !targetSectionId) {
                    const { data: withSec } = await api('POST', `${base}/courses/${courseId}/sections`, {
                        title: newSectionTitle.trim() || __('Module 1'),
                    });
                    const sections = withSec?.sections || [];
                    targetSectionId = sections[sections.length - 1]?.id;
                }
                if (targetSectionId) {
                    await api('POST', `${base}/courses/${courseId}/sections/${targetSectionId}/lessons`, {
                        type: 'tutorial',
                        request_id: requestId,
                        ...(lessonTitle.trim() ? { title: lessonTitle.trim() } : {}),
                    });
                    toast.success(__('Video added to the course!'));
                }
            }
            onOpenChange(false);
            onAdded?.(courseId);
            navigate(`/app/courses/${courseId}`);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const openAiCourseBuilder = () => {
        onOpenChange(false);
        navigate('/app/chat', {
            state: {
                creationMode: 'course',
                draft: __('Build a complete course around my ready video ":title" (id: :id): place this video in the right section, add an introduction, written recaps, a quiz, and propose any missing lessons to produce.', {
                    title: title || __('Tutorial'),
                    id: requestId,
                }),
            },
        });
    };

    const destOptions = [
        ...plannedLessons.map((l) => ({
            value: `planned:${l.id}`,
            label: `${__('Fill planned:')} ${l.title} (${l.sectionTitle})`,
        })),
        ...(courseDetail?.sections || []).map((s) => ({
            value: `section:${s.id}`,
            label: `${__('Add to section:')} ${s.title}`,
        })),
        { value: `section:${NEW_SECTION}`, label: `+ ${__('Create a new section')}` },
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Add to a course')}
                description={__('Insert this video into an existing course, fill a planned lesson, or start a new course.')}
                className="max-w-lg"
            >
                <form className="grid gap-4" onSubmit={handleSubmit} data-testid="add-to-course-dialog">
                    <div className="flex items-center gap-1.5 rounded-xl bg-[var(--ds-fill-ghost-hover)] p-1" role="tablist">
                        <button
                            type="button"
                            role="tab"
                            aria-selected={mode === 'existing'}
                            disabled={total === 0}
                            onClick={() => setMode('existing')}
                            data-testid="add-course-tab-existing"
                            className={cn(
                                'flex-1 rounded-lg px-3 py-1.5 text-xs font-medium transition-colors disabled:opacity-45',
                                mode === 'existing' ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {__('Existing course')} {total > 0 ? `(${total.toLocaleString('fr-FR')})` : ''}
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={mode === 'new'}
                            onClick={() => setMode('new')}
                            data-testid="add-course-tab-new"
                            className={cn(
                                'flex-1 rounded-lg px-3 py-1.5 text-xs font-medium transition-colors',
                                mode === 'new' ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {__('New course')}
                        </button>
                    </div>

                    {loadingCourses ? (
                        <div className="flex items-center justify-center gap-2 py-6 text-xs text-[var(--ds-text-muted)]">
                            <Loader2 className="size-4 animate-spin" />{__('Loading courses…')}
                        </div>
                    ) : mode === 'existing' ? (
                        <div className="grid gap-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="atc-course">{__('Course')}</Label>
                                <SearchWithSuggestions
                                    value={courseQuery}
                                    onChange={(query) => {
                                        setCourseQuery(query);
                                        if (query !== chosen?.title) {
                                            setChosen(null);
                                            setCourseId('');
                                        }
                                    }}
                                    onSelect={(item) => {
                                        setChosen(item.course);
                                        setCourseId(item.course.id);
                                        setCourseQuery(item.course.title);
                                    }}
                                    suggestions={courses.map((c) => ({
                                        id: c.id,
                                        group: courseQuery.trim() && courseQuery.trim() !== chosen?.title ? 'Formations trouvées' : 'Modifiées récemment',
                                        label: c.title,
                                        sublabel: c.planned_count > 0 ? __(':n to produce', { n: c.planned_count }) : undefined,
                                        badge: c.status === 'published' ? 'Publiée' : 'Brouillon',
                                        value: c.title,
                                        course: c,
                                    }))}
                                    placeholder="Rechercher une formation par son titre…"
                                    ariaLabel={__('Course')}
                                    emptyText="Aucune formation ne porte ce titre."
                                    testId="atc-course-search"
                                />
                                <p className="text-xs text-[var(--ds-text-muted)]" data-testid="atc-course-chosen">
                                    {chosen
                                        ? <>Formation choisie : <span className="font-medium text-[var(--ds-text-primary)]">{chosen.title}</span></>
                                        : 'Choisissez une formation dans la liste.'}
                                    {total > 8 && ` · ${total.toLocaleString('fr-FR')} formations, tapez pour chercher.`}
                                </p>
                            </div>

                            {loadingDetail ? (
                                <div className="flex items-center gap-2 py-2 text-xs text-[var(--ds-text-muted)]">
                                    <Loader2 className="size-3.5 animate-spin" />{__('Loading programme…')}
                                </div>
                            ) : (
                                <>
                                    <div className="grid gap-1.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <Label htmlFor="atc-dest">{__('Placement in programme')}</Label>
                                            {plannedLessons.length > 0 && (
                                                <Badge variant="warning" className="gap-1 text-[12px]">
                                                    <Clock className="size-3" />
                                                    {__(':n planned slot(s)', { n: plannedLessons.length })}
                                                </Badge>
                                            )}
                                        </div>
                                        {duplicate && <p role="status" className="text-sm text-[var(--ds-text-secondary)]">{__('This video is already in this course.')}</p>}
                                        <Select
                                            id="atc-dest"
                                            value={destination}
                                            onValueChange={setDestination}
                                            options={destOptions}
                                        />
                                    </div>

                                    {destination === `section:${NEW_SECTION}` && (
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="atc-new-sec">{__('New section title')}</Label>
                                            <Input
                                                id="atc-new-sec"
                                                value={newSectionTitle}
                                                onChange={(e) => setNewSectionTitle(e.target.value)}
                                                maxLength={120}
                                                required
                                            />
                                        </div>
                                    )}

                                    {!destination.startsWith('planned:') && (
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="atc-lesson-title">{__('Lesson title')}</Label>
                                            <Input
                                                id="atc-lesson-title"
                                                value={lessonTitle}
                                                onChange={(e) => setLessonTitle(e.target.value)}
                                                maxLength={120}
                                                placeholder={title}
                                            />
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    ) : (
                        <div className="grid gap-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="atc-new-course-title">{__('Course title')}</Label>
                                <Input
                                    id="atc-new-course-title"
                                    value={newCourseTitle}
                                    onChange={(e) => setNewCourseTitle(e.target.value)}
                                    maxLength={120}
                                    required
                                    autoFocus
                                    placeholder={__('e.g. Getting started with our ERP')}
                                    data-testid="add-course-new-title"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="atc-first-sec">{__('First section')}</Label>
                                <Input
                                    id="atc-first-sec"
                                    value={newSectionTitle}
                                    onChange={(e) => setNewSectionTitle(e.target.value)}
                                    maxLength={120}
                                    required
                                />
                            </div>
                        </div>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-3">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={openAiCourseBuilder}
                            data-testid="add-course-build-ai-btn"
                            className="text-[var(--ds-brand)]"
                        >
                            <Sparkles className="size-3.5" />
                            {__('Build full course with AI')}
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            busy={busy}
                            disabled={loadingCourses || (mode === 'existing' && (!courseId || loadingDetail || !courseDetail || !destination || duplicate))}
                            data-testid="add-course-submit-btn"
                        >
                            {mode === 'new' ? <Plus className="size-3.5" /> : <GraduationCap className="size-3.5" />}
                            {mode === 'new'
                                ? __('Create & open course')
                                : destination.startsWith('planned:')
                                    ? __('Fill planned lesson')
                                    : __('Add to course')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
