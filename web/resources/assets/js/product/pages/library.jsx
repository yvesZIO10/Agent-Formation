import { Fragment, useState } from 'react';
import { Clock, CornerDownRight, FileVideo, FolderCog, Pencil, Plus, Trash2 } from 'lucide-react';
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

/** No software: Radix refuses an empty value. */
const NONE = 'none';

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
            {child && <CornerDownRight className="size-3.5 shrink-0 text-label-3" aria-hidden />}
            {editing
                ? (
                    <form className="flex flex-1 gap-2" onSubmit={rename.submit}>
                        <input name="name" defaultValue={category.name} required maxLength={80} autoFocus aria-label={__('Category name')} className="h-8 min-w-0 flex-1 rounded-md border border-separator bg-surface px-2 text-sm" />
                        <Button type="submit" size="sm" variant="outline" busy={rename.busy}>{__('Rename')}</Button>
                    </form>
                )
                : (
                    <>
                        <span className="min-w-0 flex-1 truncate">{category.name}</span>
                        {onAddChild && <Button variant="ghost" size="icon" className="size-8" aria-label={__('Add a sub-category to :name', { name: category.name })} onClick={onAddChild}><Plus /></Button>}
                        <Button variant="ghost" size="icon" className="size-8" aria-label={__('Rename :name', { name: category.name })} onClick={() => setEditing(true)}><Pencil /></Button>
                        <ConfirmDialog
                            trigger={<Button variant="ghost" size="icon" className="size-8" aria-label={__('Delete :name', { name: category.name })}><Trash2 /></Button>}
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
            {rename.message && <span className="text-xs text-destructive">{rename.message}</span>}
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
                        <ul className="divide-y divide-border rounded-md border border-border" data-testid="categories">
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

/** The sheet of one tutorial: its words, its software, archived or not. */
function TutorialPanel({ item, base, software, reload }) {
    const [chosen, setChosen] = useState(item.software?.id ?? NONE);
    const path = `${base}/library/${item.request_id}`;
    const save = useSubmit(async ({ title, description }) => {
        await api('PATCH', path, {
            title,
            description,
            // A tutorial not yet filed takes its software at the first save: none is sent only once it is filed.
            ...(item.tutorial_id || chosen !== NONE ? { software_id: chosen === NONE ? null : chosen } : {}),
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

    return (
        <div className="grid gap-6 p-6 pt-10" data-testid="tutorial-panel">
            <Poster item={item} />
            {item.archived && <Badge variant="outline" className="justify-self-start">{__('Archived tutorial')}</Badge>}

            <form className="grid gap-4" onSubmit={save.submit}>
                <FormError submission={save} fields={['title']} />
                <Field label={__('Title')} name="title" defaultValue={item.title} required maxLength={120} error={save.error} />
                <div className="grid gap-1.5">
                    <Label htmlFor="description">{__('Description')}</Label>
                    <Textarea id="description" name="description" rows={4} maxLength={4000} defaultValue={item.description ?? ''} placeholder={__('What the person will learn, in a sentence or two.')} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="tutorial-software">{__('Software')}</Label>
                    <Select
                        id="tutorial-software"
                        value={chosen}
                        onValueChange={setChosen}
                        options={[
                            { value: NONE, label: item.tutorial_id ? __('No software') : __(':name (by default)', { name: kindLabels()[item.software_kind] }) },
                            ...software.map((one) => ({ value: one.id, label: one.name })),
                        ]}
                    />
                </div>
                <Button type="submit" variant="outline" busy={save.busy} className="justify-self-start">{__('Save')}</Button>
            </form>

            <section className="grid gap-2 border-t border-border pt-4">
                <p className="text-sm text-muted-foreground">
                    {item.archived
                        ? __('Archived: it is no longer offered when you build a course.')
                        : __('A tutorial enters a course as a lesson. The course is what you publish.')}
                </p>
                <Button variant="outline" className="justify-self-start" onClick={() => archive(!item.archived)}>
                    {item.archived ? __('Restore') : __('Archive')}
                </Button>
            </section>
        </div>
    );
}

export function Library() {
    const { role, workspace } = useSession();
    const [selected, setSelected] = useState(null);
    const [shown, setShown] = useState('active');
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
    const tabs = [['active', __('Tutorials')], ['archived', __('Archived tutorials')]];
    const count = (value) => (data?.items ?? []).filter((one) => one.archived === (value === 'archived')).length;
    const items = (data?.items ?? []).filter((one) => one.archived === (shown === 'archived'));
    const labels = kindLabels();

    return (
        <>
            <PageHeader title={__('Library')} description={__('The tutorials made by the agent, ready to enter your courses.')}>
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
                                <span className="ml-1.5 text-label-3">{count(value)}</span>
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
                                            <span className="text-xs text-label-2">{one.software?.name ?? labels[one.software_kind]}</span>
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
                        <TutorialPanel key={`${item.request_id}:${item.tutorial_id}`} item={item} base={base} software={data.software} reload={reload} />
                    </SheetContent>
                )}
            </Dialog>
        </>
    );
}
