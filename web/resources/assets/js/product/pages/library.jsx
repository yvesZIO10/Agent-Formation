import { useState } from 'react';
import { Clock, FileVideo, FolderCog, Pencil, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, cn, humanError, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent, SheetContent } from '../ui/dialog';
import { Label, Textarea } from '../ui/input';
import { Badge } from '../ui/misc';
import { Select } from '../ui/select';

/** No software, no category: Radix refuses an empty value. */
const NONE = 'none';

const statusLabels = () => ({ draft: __('Draft'), published: __('Published'), archived: __('Archived tutorial') });
const statusVariant = { draft: 'default', published: 'success', archived: 'outline' };

const kindLabels = () => ({
    word: 'Word', excel: 'Excel', powerpoint: 'PowerPoint', access: 'Access', web: __('A website'), application: __('Other software'),
});

/** 9000 → « 0:09 », 754000 → « 12:34 ». */
export function duration(ms) {
    const seconds = Math.round((ms || 0) / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

function Poster({ item, className }) {
    return (
        <div className={cn('relative aspect-video overflow-hidden rounded-md bg-fill-2', className)}>
            {item.poster_url
                ? <img src={item.poster_url} alt="" loading="lazy" className="size-full object-cover" />
                : <FileVideo className="absolute inset-0 m-auto size-8 text-label-3" aria-hidden />}
            <span className="absolute bottom-1.5 right-1.5 flex items-center gap-1 rounded-sm bg-black/70 px-1.5 py-0.5 text-xs text-white">
                <Clock className="size-3" aria-hidden />{duration(item.duration_ms)}
            </span>
        </div>
    );
}

/** The categories of the company: added, renamed, removed. Its lessons stay when one goes. */
function Categories({ base, categories, reload }) {
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const add = useSubmit(async ({ name }) => {
        await api('POST', `${base}/categories`, { name });
        await reload();
    });
    const rename = useSubmit(async ({ name }) => {
        await api('PATCH', `${base}/categories/${editing}`, { name });
        setEditing(null);
        await reload();
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="outline" onClick={() => setOpen(true)}><FolderCog />{__('Categories')}</Button>
            <DialogContent title={__('Categories')} description={__('The headings of your catalogue, for example Accounting or Onboarding.')}>
                <div className="grid gap-4">
                    {categories.length > 0 && (
                        <ul className="divide-y divide-border rounded-md border border-border" data-testid="categories">
                            {categories.map((category) => (
                                <li key={category.id} className="flex items-center gap-2 px-3 py-1.5 text-sm">
                                    {editing === category.id
                                        ? (
                                            <form className="flex flex-1 gap-2" onSubmit={rename.submit}>
                                                <input name="name" defaultValue={category.name} required maxLength={80} autoFocus aria-label={__('Category name')} className="h-8 min-w-0 flex-1 rounded-md border border-separator bg-surface px-2 text-sm" />
                                                <Button type="submit" size="sm" variant="outline" busy={rename.busy}>{__('Rename')}</Button>
                                            </form>
                                        )
                                        : (
                                            <>
                                                <span className="min-w-0 flex-1 truncate">{category.name}</span>
                                                <Button variant="ghost" size="icon" className="size-8" aria-label={__('Rename :name', { name: category.name })} onClick={() => setEditing(category.id)}><Pencil /></Button>
                                                <ConfirmDialog
                                                    trigger={<Button variant="ghost" size="icon" className="size-8" aria-label={__('Delete :name', { name: category.name })}><Trash2 /></Button>}
                                                    title={__('Delete :name?', { name: category.name })}
                                                    description={__('Its tutorials stay in the library, without a category.')}
                                                    confirm={__('Delete')}
                                                    onConfirm={async () => {
                                                        await api('DELETE', `${base}/categories/${category.id}`);
                                                        await reload();
                                                    }}
                                                />
                                            </>
                                        )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <FormError submission={rename} />
                    <form className="grid gap-3" onSubmit={async (event) => { const form = event.currentTarget; await add.submit(event); form.reset(); }}>
                        <FormError submission={add} fields={['name']} />
                        <Field label={__('New category')} name="name" required maxLength={80} error={add.error} />
                        <Button type="submit" busy={add.busy} className="justify-self-end">{__('Add')}</Button>
                    </form>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** The sheet of one tutorial: its words, where it is filed, published or not. */
function LessonPanel({ item, base, software, categories, reload }) {
    const [chosen, setChosen] = useState({ software: item.software?.id ?? NONE, category: item.category?.id ?? NONE });
    const path = `${base}/library/${item.request_id}`;
    const save = useSubmit(async ({ title, description }) => {
        await api('PATCH', path, {
            title,
            description,
            // A tutorial not yet filed takes its software at the first save: none is sent only once it has a lesson.
            ...(item.lesson_id || chosen.software !== NONE ? { software_id: chosen.software === NONE ? null : chosen.software } : {}),
            category_id: chosen.category === NONE ? null : chosen.category,
        });
        await reload();
        toast.success(__('Tutorial saved.'));
    });
    const move = async (status, said) => {
        try {
            await api('PATCH', path, { status });
            await reload();
            toast.success(said);
        } catch (error) {
            toast.error(humanError(error));
        }
    };
    const labels = kindLabels();

    return (
        <div className="grid gap-6 p-6 pt-10" data-testid="lesson-panel">
            <Poster item={item} />
            <div className="flex flex-wrap items-center gap-2">
                <Badge variant={statusVariant[item.status]}>{statusLabels()[item.status]}</Badge>
                {item.newer_video && <Badge variant="warning">{__('Filmed again since it was published')}</Badge>}
            </div>

            <form className="grid gap-4" onSubmit={save.submit} key={item.request_id}>
                <FormError submission={save} fields={['title']} />
                <Field label={__('Title')} name="title" defaultValue={item.title} required maxLength={120} error={save.error} />
                <div className="grid gap-1.5">
                    <Label htmlFor="description">{__('Description')}</Label>
                    <Textarea id="description" name="description" rows={4} maxLength={4000} defaultValue={item.description ?? ''} placeholder={__('What the person will learn, in a sentence or two.')} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="lesson-software">{__('Software')}</Label>
                    <Select
                        id="lesson-software"
                        value={chosen.software}
                        onValueChange={(value) => setChosen((now) => ({ ...now, software: value }))}
                        options={[
                            { value: NONE, label: item.lesson_id ? __('No software') : __(':name (by default)', { name: labels[item.software_kind] }) },
                            ...software.map((one) => ({ value: one.id, label: one.name })),
                        ]}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="lesson-category">{__('Category')}</Label>
                    <Select
                        id="lesson-category"
                        value={chosen.category}
                        onValueChange={(value) => setChosen((now) => ({ ...now, category: value }))}
                        options={[{ value: NONE, label: __('No category') }, ...categories.map((one) => ({ value: one.id, label: one.name }))]}
                    />
                </div>
                <Button type="submit" variant="outline" busy={save.busy} className="justify-self-start">{__('Save')}</Button>
            </form>

            <section className="grid gap-2 border-t border-border pt-4">
                {item.status === 'published'
                    ? (
                        <>
                            <p className="text-sm text-muted-foreground">{__('Published: everyone in your company can watch it.')}</p>
                            <div className="flex flex-wrap gap-2">
                                {item.newer_video && <Button onClick={() => move('published', __('The new version is published.'))}>{__('Publish the new version')}</Button>}
                                <Button variant="outline" onClick={() => move('draft', __('Back to a draft.'))}>{__('Unpublish')}</Button>
                                <Button variant="outline" onClick={() => move('archived', __('Tutorial archived.'))}>{__('Archive')}</Button>
                            </div>
                        </>
                    )
                    : (
                        <>
                            <p className="text-sm text-muted-foreground">
                                {item.status === 'archived' ? __('Archived: nobody sees it but who makes the tutorials.') : __('A draft: only who makes the tutorials sees it.')}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <ConfirmDialog
                                    trigger={<Button>{__('Publish')}</Button>}
                                    title={__('Publish :name?', { name: item.title })}
                                    description={__('Everyone in your company will be able to watch it.')}
                                    confirm={__('Publish')}
                                    destructive={false}
                                    onConfirm={() => move('published', __('Tutorial published.'))}
                                />
                                {item.status === 'draft' && <Button variant="outline" onClick={() => move('archived', __('Tutorial archived.'))}>{__('Archive')}</Button>}
                            </div>
                        </>
                    )}
            </section>
        </div>
    );
}

export function Library() {
    const { role, workspace } = useSession();
    const [selected, setSelected] = useState(null);
    const [shown, setShown] = useState('all');
    const allowed = canSeeTeams(role);
    const base = `/api/workspaces/${workspace.id}`;
    const { data, error, loading, reload } = useResource(async () => {
        if (!allowed) {
            return null;
        }
        const [items, software, categories] = await Promise.all([
            api('GET', `${base}/library`),
            api('GET', `${base}/software`),
            api('GET', `${base}/categories`),
        ]);
        return { items: items.data, software: software.data, categories: categories.data };
    }, workspace.id);

    if (!allowed) {
        return <><PageHeader title={__('Library')} /><Forbidden /></>;
    }

    const item = data?.items.find((one) => one.request_id === selected);
    const tabs = [['all', __('All')], ['draft', __('Drafts')], ['published', __('Published tutorials')], ['archived', __('Archived tutorials')]];
    const items = (data?.items ?? []).filter((one) => shown === 'all' || one.status === shown);
    const labels = kindLabels();

    return (
        <>
            <PageHeader title={__('Library')} description={__('Your tutorials. Publish the ones your company should see.')}>
                {data && <Categories base={base} categories={data.categories} reload={reload} />}
            </PageHeader>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.items.length === 0 && (
                <EmptyState icon={FileVideo} title={__('No tutorial yet')}>
                    {__('A tutorial appears here once its video is ready. Ask for one in a conversation.')}
                </EmptyState>
            )}
            {data && data.items.length > 0 && (
                <>
                    <div className="mb-4 flex flex-wrap gap-1.5" role="tablist" aria-label={__('State')}>
                        {tabs.map(([value, label]) => (
                            <button
                                key={value}
                                type="button"
                                role="tab"
                                aria-selected={shown === value}
                                onClick={() => setShown(value)}
                                className={cn(
                                    'h-8 rounded-full px-3 text-sm transition-colors duration-150',
                                    shown === value ? 'bg-fill-3 text-label-1' : 'text-label-2 hover:bg-fill-1',
                                )}
                            >
                                {label}
                                <span className="ml-1.5 text-label-3">{value === 'all' ? data.items.length : data.items.filter((one) => one.status === value).length}</span>
                            </button>
                        ))}
                    </div>
                    {items.length === 0
                        ? <p className="text-sm text-muted-foreground">{__('No tutorial in this state.')}</p>
                        : (
                            <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" data-testid="library">
                                {items.map((one) => (
                                    <li key={one.request_id}>
                                        <button
                                            type="button"
                                            onClick={() => setSelected(one.request_id)}
                                            className="group grid w-full gap-2 rounded-lg p-2 text-left transition-colors duration-150 hover:bg-fill-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                        >
                                            <Poster item={one} />
                                            <span className="line-clamp-2 text-sm font-medium text-label-1">{one.title}</span>
                                            <span className="flex flex-wrap items-center gap-1.5 text-xs text-label-2">
                                                <Badge variant={statusVariant[one.status]}>{statusLabels()[one.status]}</Badge>
                                                <span>{one.software?.name ?? labels[one.software_kind]}</span>
                                                {one.category && <span>· {one.category.name}</span>}
                                                {one.newer_video && <Badge variant="warning">{__('New version to publish')}</Badge>}
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                </>
            )}
            <Dialog open={Boolean(item)} onOpenChange={(open) => !open && setSelected(null)}>
                {item && (
                    <SheetContent side="right" title={item.title}>
                        <LessonPanel key={`${item.request_id}:${item.lesson_id}`} item={item} base={base} software={data.software} categories={data.categories} reload={reload} />
                    </SheetContent>
                )}
            </Dialog>
        </>
    );
}
