import { Fragment, Suspense, lazy, useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { IconArchive as Archive, IconClock as Clock, IconCornerDownRight as CornerDownRight, IconVideo as FileVideo, IconPlayerPlay as Play, IconFolderCog as FolderCog, IconGitCompare as GitCompare, IconSchool as GraduationCap, IconDots as MoreHorizontal, IconLayoutSidebarRight as PanelRight, IconPencil as Pencil, IconPlus as Plus, IconRefresh as RefreshCw, IconRotate as RotateCcw, IconStack2 as Layers, IconSparkles as Sparkles, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader, useListTools, NextStep } from '../common';
import { MenuPanel, MenuRowItem } from '../components/ui/Overlays';
import { api, canSeeTeams, cn, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { Input, Label, Textarea } from '../ui/input';
import { Badge } from '../ui/misc';
import { Select } from '../ui/select';
import { AddToCourseDialog } from './AddToCourseDialog';
import { ReplayCompareDialog } from './ReplayCompareDialog';

const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));

/** No software: Radix refuses an empty value. */
const NONE = 'none';

const kindLabels = () => ({
    word: 'Word', excel: 'Excel', powerpoint: 'PowerPoint', access: 'Access', web: __('A website'), application: __('Other software'),
});

const freshnessBadge = (freshness) => {
    switch (freshness) {
        case 'outdated':
            return { label: __('Software updated'), className: 'bg-[var(--ds-yellow-bg)] text-[var(--ds-yellow)]' };
        case 'diff_ready':
            return { label: __('Changes detected'), className: 'bg-[var(--ds-orange-bg)] text-[var(--ds-orange)]' };
        case 'updating':
            return { label: __('Updating'), className: 'bg-[var(--ds-tint-blue-bg)] text-[var(--ds-tint-blue-fg)]' };
        case 'pending_validation':
            return { label: __('Ready to validate'), className: 'bg-[var(--ds-green-bg)] text-[var(--ds-green)]' };
        default:
            return null;
    }
};

/** 9000 → « 0:09 », 754000 → « 12:34 ». */
export function duration(ms) {
    const seconds = Math.round((ms || 0) / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/**
 * The video of a tutorial, in its sheet: its poster with a play button, then the player itself on a click, so that
 * opening a sheet loads no video nobody asked to watch.
 */
function Watch({ item }) {
    const { workspace } = useSession();
    const [playing, setPlaying] = useState(false);
    if (!item.video_id) {
        return <Poster item={item} />;
    }
    if (playing) {
        return (
            <Suspense fallback={<Poster item={item} />}>
                <Player workspace={workspace} mediaId={item.video_id} layout="studio" />
            </Suspense>
        );
    }
    return (
        <button type="button" onClick={() => setPlaying(true)} aria-label="Lire la vidéo" data-testid="library-play" className="group relative block w-full text-left">
            <Poster item={item} />
            <span className="absolute inset-0 grid place-items-center">
                <span className="grid size-12 place-items-center rounded-full bg-[var(--ds-surface-glass)] text-[var(--ds-text-primary)] backdrop-blur-md transition-opacity duration-[var(--ds-dur-hover)] group-hover:opacity-95">
                    <Play className="size-5 translate-x-px fill-current" stroke={1.5} aria-hidden />
                </span>
            </span>
        </button>
    );
}

function Poster({ item, className }) {
    const badge = freshnessBadge(item.freshness);
    return (
        <div className={cn('relative aspect-video overflow-hidden rounded-[var(--ds-radius-tile)] bg-[var(--ds-surface-0)] shadow-[var(--ds-shadow-card-flat)]', className)}>
            {item.poster_url
                ? <img src={item.poster_url} alt="" loading="lazy" className="size-full object-cover" />
                : <FileVideo className="absolute inset-0 m-auto size-8 text-[var(--ds-text-muted)]" stroke={1.5} aria-hidden />}
            {badge && (
                <span className={cn('absolute left-1.5 top-1.5 rounded-[var(--ds-radius-xs)] px-2 py-0.5 text-[12px] font-medium backdrop-blur-sm', badge.className)}>
                    {badge.label}
                </span>
            )}
            <span className="absolute bottom-1.5 right-1.5 flex items-center gap-1 rounded-[var(--ds-radius-xs)] bg-[var(--ds-surface-glass)] px-2 py-0.5 text-[12px] font-medium tabular-nums text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)] backdrop-blur-md">
                <Clock className="size-3" stroke={1.5} aria-hidden />{duration(item.duration_ms)}
            </span>
        </div>
    );
}

/** One software row with version declaration and bulk chapter-check trigger (Lot 8). */
function SoftwareVersionRow({ software, base, reload }) {
    const [version, setVersion] = useState(software.version ?? '');
    const [saving, setSaving] = useState(false);
    const [checking, setChecking] = useState(false);

    const saveVersion = async (event) => {
        event.preventDefault();
        setSaving(true);
        try {
            await api('PATCH', `${base}/software/${software.id}`, { version: version.trim() || null });
            await reload();
            toast.success(__('Software version updated.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setSaving(false);
        }
    };

    const checkAll = async () => {
        setChecking(true);
        try {
            const res = await api('POST', `${base}/replays`, { software_id: software.id });
            const n = res.data?.length ?? 0;
            await reload();
            toast.success(n > 0 ? __(':count tutorial check(s) queued on workstation.', { count: n }) : __('All tutorials are already up to date or being checked.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setChecking(false);
        }
    };

    return (
        <li className="grid gap-2.5 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <span className="text-sm font-medium text-[var(--ds-text-primary)]">{software.name}</span>
                    {software.outdated_count > 0 && (
                        <Badge variant="warning">
                            {__(':count to update', { count: software.outdated_count })}
                        </Badge>
                    )}
                </div>
                <div className="flex items-center gap-1.5">
                    <Button size="sm" variant="outline" busy={checking} onClick={checkAll}>
                        <RefreshCw className="size-3.5" aria-hidden />
                        {__('Check tutorials')}
                    </Button>
                    <ConfirmDialog
                        trigger={<Button type="button" variant="ghost" size="icon-sm" aria-label={__('Delete :name', { name: software.name })} data-testid={`software-delete-${software.id}`}><Trash2 /></Button>}
                        title={__('Delete :name?', { name: software.name })}
                        description={__('Tutorials and courses linked to this software stay, without a software.')}
                        confirm={__('Delete')}
                        onConfirm={async () => {
                            await api('DELETE', `${base}/software/${software.id}`);
                            await reload();
                            toast.success(__('Software deleted.'));
                        }}
                    />
                </div>
            </div>
            <form className="flex flex-wrap items-center gap-2" onSubmit={saveVersion}>
                <Input
                    value={version}
                    onChange={(e) => setVersion(e.target.value)}
                    placeholder={__('Current version (e.g. 2026.2)')}
                    maxLength={64}
                    aria-label={__('Version of :name', { name: software.name })}
                    className="h-8 min-w-0 flex-1 text-sm"
                />
                <Button type="submit" size="sm" variant="outline" busy={saving}>
                    {__('Save')}
                </Button>
            </form>
        </li>
    );
}

/** Software versions manager modal (Lot 8). */
function SoftwareVersionsDialog({ base, software, reload }) {
    const [open, setOpen] = useState(false);
    const totalOutdated = software.reduce((sum, s) => sum + (s.outdated_count || 0), 0);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <Layers className="size-4" aria-hidden />
                {__('Software versions')}
                {totalOutdated > 0 && <Badge className="ml-1">{totalOutdated}</Badge>}
            </Button>
            <DialogContent
                title={__('Software versions')}
                description={__('Declare when a software changes version to detect and re-record only the impacted chapters.')}
            >
                {software.length === 0 ? (
                    <p className="text-sm text-[var(--ds-text-secondary)]">{__('No software tracked yet. File a tutorial first.')}</p>
                ) : (
                    <ul className="divide-y divide-[var(--ds-border)] rounded-md border border-[var(--ds-border)]">
                        {software.map((s) => (
                            <SoftwareVersionRow key={s.id} software={s} base={base} reload={reload} />
                        ))}
                    </ul>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** One heading of the list: its name, renamed in place, removed with a confirmation. */
function CategoryRow({ category, base, reload, child, onAddChild }) {
    const [editing, setEditing] = useState(false);
    const rename = useSubmit(async ({ name }) => {
        await api('PATCH', `${base}/categories/${category.id}`, { name });
        setEditing(false);
        await reload();
    });

    return (
        <li className={cn('flex items-center gap-2 px-3 py-1.5 text-sm', child && 'pl-8')}>
            {child && <CornerDownRight className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />}
            {editing
                ? (
                    <form className="flex flex-1 gap-2" onSubmit={rename.submit}>
                        <input name="name" defaultValue={category.name} required maxLength={80} autoFocus aria-label={__('Category name')} className="h-8 min-w-0 flex-1 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-2 text-sm" />
                        <Button type="submit" size="sm" variant="outline" busy={rename.busy}>{__('Rename')}</Button>
                    </form>
                )
                : (
                    <>
                        <span className="min-w-0 flex-1 truncate">{category.name}</span>
                        {onAddChild && <Button variant="ghost" size="icon-sm" aria-label={__('Add a sub-category to :name', { name: category.name })} onClick={onAddChild}><Plus /></Button>}
                        <Button variant="ghost" size="icon-sm" aria-label={__('Rename :name', { name: category.name })} onClick={() => setEditing(true)}><Pencil /></Button>
                        <ConfirmDialog
                            trigger={<Button variant="ghost" size="icon-sm" aria-label={__('Delete :name', { name: category.name })}><Trash2 /></Button>}
                            title={__('Delete :name?', { name: category.name })}
                            description={child ? __('What is filed under it stays, without a category.') : __('Its sub-categories go with it. What is filed under them stays, without a category.')}
                            confirm={__('Delete')}
                            onConfirm={async () => {
                                await api('DELETE', `${base}/categories/${category.id}`);
                                await reload();
                            }}
                        />
                    </>
                )}
            {rename.message && <span className="text-xs text-[var(--ds-danger)]">{rename.message}</span>}
        </li>
    );
}

/** The categories of the company, on two levels: added, renamed, removed. */
function Categories({ base, categories, reload }) {
    const [open, setOpen] = useState(false);
    const [under, setUnder] = useState(null);
    const add = useSubmit(async ({ name }) => {
        await api('POST', `${base}/categories`, { name, parent_id: under });
        setUnder(null);
        await reload();
    });
    const parents = categories.filter((one) => !one.parent_id);
    const parent = parents.find((one) => one.id === under);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="outline" onClick={() => setOpen(true)}><FolderCog />{__('Categories')}</Button>
            <DialogContent title={__('Categories')} description={__('The headings of your catalogue, on two levels: Accounting, then Invoices.')}>
                <div className="grid gap-4">
                    {parents.length > 0 && (
                        <ul className="divide-y divide-[var(--ds-border)] rounded-md border border-[var(--ds-border)]" data-testid="categories">
                            {parents.map((one) => (
                                <Fragment key={one.id}>
                                    <CategoryRow category={one} base={base} reload={reload} onAddChild={() => setUnder(one.id)} />
                                    {categories.filter((sub) => sub.parent_id === one.id).map((sub) => (
                                        <CategoryRow key={sub.id} category={sub} base={base} reload={reload} child />
                                    ))}
                                </Fragment>
                            ))}
                        </ul>
                    )}
                    <form className="grid gap-3" onSubmit={async (event) => { const form = event.currentTarget; await add.submit(event); form.reset(); }}>
                        <FormError submission={add} fields={['name']} />
                        <Field
                            key={under ?? 'top'}
                            label={parent ? __('New sub-category of :name', { name: parent.name }) : __('New category')}
                            name="name"
                            required
                            maxLength={80}
                            autoFocus={Boolean(parent)}
                            error={add.error}
                        />
                        <div className="flex justify-end gap-2">
                            {parent && <Button type="button" variant="ghost" onClick={() => setUnder(null)}>{__('Cancel')}</Button>}
                            <Button type="submit" busy={add.busy}>{__('Add')}</Button>
                        </div>
                    </form>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** The sheet of one tutorial: its words, its software, chapter-level maintenance, archived or not. */
function TutorialPanel({ item, base, software, reload, onCompare, onAddToCourse, onBuildAiCourse, onDeleted }) {
    const [chosen, setChosen] = useState(item.software?.id ?? NONE);
    // A film films no software: it has no chapters to refilm when one changes, and no software to be filed under.
    const filmed = item.software_kind !== 'animation_2d';
    const [replayBusy, setReplayBusy] = useState(false);
    const path = `${base}/library/${item.request_id}`;
    const save = useSubmit(async ({ title, description }) => {
        await api('PATCH', path, {
            title,
            description,
            // A tutorial not yet filed takes its software at the first save: none is sent only once it is filed.
            ...(filmed && (item.tutorial_id || chosen !== NONE) ? { software_id: chosen === NONE ? null : chosen } : {}),
        });
        await reload();
        toast.success(__('Tutorial saved.'));
    });
    const archive = async (archived) => {
        try {
            await api('PATCH', path, { archived });
            await reload();
            toast.success(archived ? __('Tutorial archived.') : __('Tutorial restored.'));
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    const launchCheck = async () => {
        setReplayBusy(true);
        try {
            await api('POST', `${base}/replays`, { request_id: item.request_id, mode: 'check' });
            await reload();
            toast.success(__('Chapter check queued on workstation.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setReplayBusy(false);
        }
    };

    const launchSelectiveRecord = async () => {
        if (!item.active_replay) return;
        setReplayBusy(true);
        try {
            await api('POST', `${base}/replays/${item.active_replay.id}/record`, {});
            await reload();
            toast.success(__('Selective recording of modified chapters queued.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setReplayBusy(false);
        }
    };

    const active = item.active_replay;

    return (
        <div className="grid gap-6 p-6 pt-10" data-testid="tutorial-panel">
            <Watch item={item} />
            {item.archived && <Badge variant="outline" className="justify-self-start">{__('Archived tutorial')}</Badge>}

            {filmed && (
                <section className="grid gap-2.5 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-secondary)]">{__('Automatic update')}</span>
                        {item.software_version && <Badge variant="outline">v{item.software_version}</Badge>}
                    </div>
                    {!active && (
                        <>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {item.freshness === 'outdated'
                                    ? __('The software moved to a newer version. Check which chapters changed before re-recording.')
                                    : __('Verify whether the software interface changed since this tutorial was filmed.')}
                            </p>
                            <Button size="sm" variant="outline" busy={replayBusy} className="justify-self-start" onClick={launchCheck}>
                                <RefreshCw className="size-3.5" aria-hidden />
                                {__('Check chapters')}
                            </Button>
                        </>
                    )}
                    {active && active.status === 'diff_ready' && (
                        <>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Modified chapters detected: :steps', { steps: active.changed_steps.join(', ') })}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button size="sm" busy={replayBusy} onClick={launchSelectiveRecord}>
                                    <RefreshCw className="size-3.5" aria-hidden />
                                    {__('Re-record modified chapters')}
                                </Button>
                                <Button size="sm" variant="outline" onClick={() => onCompare(active.id)}>
                                    <GitCompare className="size-3.5" aria-hidden />
                                    {__('View diff')}
                                </Button>
                            </div>
                        </>
                    )}
                    {active && active.status === 'ready_for_validation' && (
                        <>
                            <p className="text-xs text-[var(--ds-green)]">
                                {__('The updated version is assembled and ready for your validation. Published courses keep the previous video until you validate.')}
                            </p>
                            <Button size="sm" className="justify-self-start" onClick={() => onCompare(active.id)}>
                                <GitCompare className="size-3.5" aria-hidden />
                                {__('Compare and validate')}
                            </Button>
                        </>
                    )}
                    {active && !['diff_ready', 'ready_for_validation'].includes(active.status) && (
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {__('Update in progress on workstation or media worker.')}
                        </p>
                    )}
                </section>
            )}

            <form className="grid gap-4" onSubmit={save.submit}>
                <FormError submission={save} fields={['title']} />
                <Field label={__('Title')} name="title" defaultValue={item.title} required maxLength={120} error={save.error} />
                <div className="grid gap-1.5">
                    <Label htmlFor="description">{__('Description')}</Label>
                    <Textarea id="description" name="description" rows={4} maxLength={4000} defaultValue={item.description ?? ''} placeholder={__('What the person will learn, in a sentence or two.')} />
                </div>
                {filmed && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="tutorial-software">{__('Software')}</Label>
                        <Select
                            id="tutorial-software"
                            value={chosen}
                            onValueChange={setChosen}
                            options={[
                                { value: NONE, label: item.tutorial_id ? __('No software') : __(':name (by default)', { name: kindLabels()[item.software_kind] }) },
                                ...software.map((one) => ({ value: one.id, label: one.version ? `${one.name} (v${one.version})` : one.name })),
                            ]}
                        />
                    </div>
                )}
                <Button type="submit" variant="outline" busy={save.busy} className="justify-self-start">{__('Save')}</Button>
            </form>

            <section className="grid gap-3 border-t border-[var(--ds-border)] pt-4">
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {item.archived
                        ? __('Archived: it is no longer offered when you build a course.')
                        : __('A tutorial enters a course as a lesson. The course is what you publish.')}
                </p>
                {/* One action in view, the one a tutorial is for; the rest behind a quiet menu, the irreversible one last. */}
                <div className="flex items-center gap-2">
                    {item.archived ? (
                        <Button type="button" size="sm" variant="outline" onClick={() => archive(false)}>
                            <RotateCcw className="size-3.5" aria-hidden />
                            {__('Restore')}
                        </Button>
                    ) : (
                        <Button type="button" size="sm" onClick={() => onAddToCourse?.(item)} data-testid="library-add-to-course-btn">
                            <GraduationCap className="size-3.5" aria-hidden />
                            {__('Add to a course')}
                        </Button>
                    )}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button type="button" size="sm" variant="ghost" aria-label="Autres actions" data-testid="library-more-actions" className="px-2">
                                <MoreHorizontal className="size-4" aria-hidden />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start" className="min-w-56">
                            {!item.archived && (
                                <>
                                    <DropdownMenuItem onSelect={() => onBuildAiCourse?.(item)} data-testid="library-build-ai-course-btn">
                                        <Sparkles className="size-4" aria-hidden />
                                        {__('Build full course with AI')}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => archive(true)}>
                                        <Archive className="size-4" aria-hidden />
                                        {__('Archive')}
                                    </DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                </>
                            )}
                            <ConfirmDialog
                                trigger={(
                                    // The menu stays open under the question: closing it would take the question away with it.
                                    <DropdownMenuItem destructive onSelect={(e) => e.preventDefault()} data-testid="library-delete-tutorial-btn">
                                        <Trash2 className="size-4" aria-hidden />
                                        {__('Delete permanently')}
                                    </DropdownMenuItem>
                                )}
                                title={__('Delete « :name »?', { name: item.title })}
                                description={__('This permanently deletes this tutorial and its video files. Tutorials used in a course must be removed from the course first.')}
                                confirm={__('Delete')}
                                onConfirm={async () => {
                                    await api('DELETE', path);
                                    toast.success(__('Tutorial deleted.'));
                                    onDeleted?.();
                                    await reload();
                                }}
                            />
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </section>
        </div>
    );
}

export function Library() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [selected, setSelected] = useState(null);
    // A click on a card plays its video; its sheet (title, software, course, archive) opens apart, from the card or the player.
    const [watching, setWatching] = useState(null);
    const [courseTarget, setCourseTarget] = useState(null);
    const [compareId, setCompareId] = useState(null);
    const [shown, setShown] = useState('active');
    const [page, setPage] = useState(null);
    const [query, setQuery] = useState('');
    const list = useListTools({ text: (one) => `${one.title} ${one.software?.name ?? ''} ${one.category?.name ?? ''}`, placeholder: 'Rechercher un tuto ou un film', testId: 'library-tools' });
    // From the search of the application: the page opens on the video chosen there.
    const { state: asked, key: visit } = useLocation();
    useEffect(() => {
        if (asked?.open) {
            list.setQuery(asked.open.title);
            setShown('active');
            (asked.open.video ? setWatching : setSelected)(asked.open.id);
        }
    }, [visit]); // eslint-disable-line react-hooks/exhaustive-deps
    useEffect(() => {
        const timer = setTimeout(() => setQuery(list.query.trim()), 250);
        return () => clearTimeout(timer);
    }, [list.query]);
    const filter = JSON.stringify([workspace.id, shown, query, list.sort]);
    const offset = page?.filter === filter ? page.offset : 0;
    const limit = 18;
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const gallery = useResource(() => allowed ? api('GET', `${base}/library?${new URLSearchParams({ state: shown, limit, offset, q: query, sort: list.sort })}`) : null, JSON.stringify([filter, offset]));
    const meta = useResource(async () => {
        if (!allowed) {
            return null;
        }
        const [software, categories, replays] = await Promise.all([
            api('GET', `${base}/software`),
            api('GET', `${base}/categories`),
            api('GET', `${base}/replays`),
        ]);
        return {
            software: software.data,
            categories: categories.data,
            replays: replays.data,
        };
    }, workspace.id);
    const data = gallery.data && meta.data ? { ...meta.data, ...gallery.data, items: gallery.data.data } : null;
    const error = meta.error || gallery.error;
    const loading = meta.loading || gallery.loading;
    const reload = () => Promise.all([gallery.reload(), meta.reload()]);

    if (!allowed) {
        return <><PageHeader title={__('Library')} /><Forbidden /></>;
    }

    const item = data?.items.find((one) => one.request_id === selected);
    const watched = data?.items.find((one) => one.request_id === watching);
    const counts = data?.counts ?? { active: 0, archived: 0, updates: 0 };
    const validatedReplays = (data?.replays ?? []).filter((r) => r.status === 'validated').slice(0, 10);

    const tabs = [
        { key: 'active', label: __('Tutorials'), count: counts.active },
        { key: 'updates', label: __('Updates'), count: counts.updates, tone: counts.updates > 0 ? 'accent' : 'neutral' },
        { key: 'archived', label: __('Archived tutorials'), count: counts.archived },
    ];
    const items = data?.items ?? [];
    const labels = kindLabels();

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10">
            <div className="grid min-w-0 grid-cols-1 gap-3">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h1
                        style={{ fontFamily: 'var(--font-editorial)' }}
                        className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                    >
                        {__('Library')}
                    </h1>
                    {data && (
                        <div className="flex flex-wrap items-center gap-2">
                            <SoftwareVersionsDialog base={base} software={data.software} reload={reload} />
                            <Categories base={base} categories={data.categories} reload={reload} />
                        </div>
                    )}
                </div>
                {data && data.catalogue > 0 && (
                    <ArtifactSubToolbar
                        tabs={tabs}
                        value={shown}
                        onChange={setShown}
                        ariaLabel={__('State')}
                    />
                )}
                {list.tools(data?.catalogue ?? 0)}
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.catalogue === 0 && (
                <EmptyState icon={FileVideo} title={__('No tutorial yet')} action={<NextStep mode="tutorial" draft="Fais un tuto vidéo pour montrer comment ">Demander un tuto à l’agent</NextStep>}>
                    {__('A tutorial appears here once its video is ready. Ask for one in a conversation.')}
                </EmptyState>
            )}
            {data && data.catalogue > 0 && (
                <>
                    {items.length === 0 ? (
                        <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">
                            {list.searching ? 'Aucun résultat pour cette recherche.' : shown === 'updates' ? __('All tutorials are up to date.') : __('No tutorial in this state.')}
                        </div>
                    ) : (
                        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="library">
                            {items.map((one) => {
                                const badge = freshnessBadge(one.freshness);
                                const statusDot = one.freshness === 'outdated' || one.freshness === 'diff_ready'
                                    ? 'warning'
                                    : one.freshness === 'updating'
                                        ? 'primary'
                                        : one.freshness === 'pending_validation'
                                            ? 'success'
                                            : null;

                                return (
                                    <li key={one.request_id} className="min-w-0">
                                        <ArtifactCard
                                            variant="media"
                                            title={one.title}
                                            posterUrl={one.poster_url}
                                            fallbackIcon={FileVideo}
                                            onClick={() => (one.video_id ? setWatching(one.request_id) : setSelected(one.request_id))}
                                            showPlayOnHover
                                            menuContent={(close) => (
                                                <MenuPanel minWidth={208}>
                                                    <MenuRowItem
                                                        icon={PanelRight}
                                                        label="Détails"
                                                        data-testid={`library-details-${one.request_id}`}
                                                        onPress={() => {
                                                            close();
                                                            setSelected(one.request_id);
                                                        }}
                                                    />
                                                    {!one.archived && (
                                                        <MenuRowItem
                                                            icon={GraduationCap}
                                                            label={__('Add to a course')}
                                                            data-testid={`library-add-course-${one.request_id}`}
                                                            onPress={() => {
                                                                close();
                                                                setCourseTarget(one);
                                                            }}
                                                        />
                                                    )}
                                                </MenuPanel>
                                            )}
                                            bottomRightPill={duration(one.duration_ms)}
                                            topLeftBadge={badge ? (
                                                <span className={cn('rounded-[var(--ds-radius-xs)] px-2 py-0.5 text-[12px] font-medium backdrop-blur-sm', badge.className)}>
                                                    {badge.label}
                                                </span>
                                            ) : null}
                                            statusDot={statusDot}
                                            metaParts={[
                                                one.software?.name ?? labels[one.software_kind],
                                                one.software_version ? `v${one.software_version}` : null,
                                                badge?.label,
                                            ]}
                                            notice={one.active_replay?.status === 'ready_for_validation' ? (
                                                <Button
                                                    size="sm"
                                                    onClick={() => setCompareId(one.active_replay.id)}
                                                >
                                                    <GitCompare className="size-3.5" aria-hidden />
                                                    {__('Compare and validate')}
                                                </Button>
                                            ) : null}
                                            titleClamp={1}
                                        />
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {data.total > limit && (
                        <nav aria-label="Pages de la bibliothèque" className="flex items-center justify-center gap-3">
                            <Button size="sm" variant="ghost" disabled={loading || !data.offset} onClick={() => setPage({ filter, offset: data.offset - limit })}>Précédent</Button>
                            <span aria-live="polite">{data.offset + 1}–{data.offset + items.length} sur {data.total}</span>
                            <Button size="sm" variant="ghost" disabled={loading || data.next_offset == null} onClick={() => setPage({ filter, offset: data.next_offset })}>Suivant</Button>
                        </nav>
                    )}
                    {shown === 'updates' && validatedReplays.length > 0 && (
                        <section className="mt-4 grid gap-3 border-t border-[var(--ds-border-divider)] pt-6">
                            <h2 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Recently validated updates')}</h2>
                            <ul className="divide-y divide-[var(--ds-border-divider)] rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                                {validatedReplays.map((r) => (
                                    <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 text-sm">
                                        <div className="min-w-0">
                                            <span className="font-medium text-[var(--ds-text-primary)]">{r.title}</span>
                                            <span className="ml-2 text-xs text-[var(--ds-text-secondary)]">
                                                {r.target_version ? `v${r.target_version} · ` : ''}
                                                {__(':count chapter(s) updated', { count: r.changed_steps.length })}
                                            </span>
                                        </div>
                                        <Button size="sm" variant="outline" onClick={() => setCompareId(r.id)}>
                                            <RotateCcw className="size-3.5" aria-hidden />
                                            {__('Inspect / Rollback')}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </>
            )}
            <Dialog open={Boolean(watched)} onOpenChange={(open) => !open && setWatching(null)}>
                {watched && (
                    <DialogContent flush title={watched.title} className="max-w-4xl" data-testid="library-viewer">
                        <div className="px-5 pt-2">
                            <Suspense fallback={<Poster item={watched} />}>
                                <Player workspace={workspace} mediaId={watched.video_id} layout="studio" />
                            </Suspense>
                        </div>
                        <div className="flex items-center justify-end gap-2 px-5 py-3">
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                data-testid="library-viewer-details"
                                onClick={() => {
                                    setWatching(null);
                                    setSelected(watched.request_id);
                                }}
                            >
                                <PanelRight className="size-3.5" aria-hidden />
                                Détails
                            </Button>
                            {!watched.archived && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => {
                                        setWatching(null);
                                        setCourseTarget(watched);
                                    }}
                                >
                                    <GraduationCap className="size-3.5" aria-hidden />
                                    {__('Add to a course')}
                                </Button>
                            )}
                        </div>
                    </DialogContent>
                )}
            </Dialog>
            <Dialog open={Boolean(item)} onOpenChange={(open) => !open && setSelected(null)}>
                {item && (
                    <SheetContent side="right" title={item.title}>
                        <TutorialPanel
                            key={`${item.request_id}:${item.tutorial_id}:${item.active_replay?.id ?? ''}`}
                            item={item}
                            base={base}
                            software={data.software}
                            reload={reload}
                            onCompare={(rid) => {
                                setSelected(null);
                                setCompareId(rid);
                            }}
                            onAddToCourse={(tut) => {
                                setSelected(null);
                                setCourseTarget(tut);
                            }}
                            onBuildAiCourse={(tut) => {
                                setSelected(null);
                                navigate('/app/chat', {
                                    state: {
                                        creationMode: 'course',
                                        draft: __('Build a complete course around my ready video ":title" (id: :id): place this video in the right section, add an introduction, written recaps, a quiz, and propose any missing lessons to produce.', {
                                            title: tut.title,
                                            id: tut.request_id,
                                        }),
                                    },
                                });
                            }}
                            onDeleted={() => setSelected(null)}
                        />
                    </SheetContent>
                )}
            </Dialog>
            <AddToCourseDialog
                open={Boolean(courseTarget)}
                onOpenChange={(open) => !open && setCourseTarget(null)}
                workspaceId={workspace.id}
                requestId={courseTarget?.request_id}
                title={courseTarget?.title || ''}
            />
            <ReplayCompareDialog
                open={Boolean(compareId)}
                onOpenChange={(open) => !open && setCompareId(null)}
                replayId={compareId}
                workspace={workspace}
                base={base}
                onDone={reload}
            />
        </div>
    );
}
