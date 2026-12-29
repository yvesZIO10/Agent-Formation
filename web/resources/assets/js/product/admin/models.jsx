import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { IconPlus as Plus, IconRefresh as RefreshCw, IconSearch as Search, IconSparkles as Sparkles } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, LoadError, Loading, PageHeader } from '../common';
import { cn, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogClose, DialogContent } from '../ui/dialog';
import { Input, Label, NumberInput, SearchField, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Checkbox, Switch } from '../ui/switch';
import { CreditsScreen, ProfitabilityScreen } from './credits';
import { adminApi } from './lib';
import { usePlans } from './lists';

/** Every effort a model can take, from the lightest to the deepest. */
const EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
const ordered = (efforts) => EFFORTS.filter((e) => (efforts || []).includes(e));

const effortLabels = () => ({
    none: __('None'),
    minimal: __('Minimal'),
    low: __('Low'),
    medium: __('Medium'),
    high: __('High'),
    xhigh: __('Very high'),
    max: __('Maximum'),
});

const typeLabels = () => ({
    llm: __('Text'),
    image: __('Image'),
    embedding: 'Embedding',
    speech: __('Voice'),
    transcription: __('Transcription'),
    video: __('Video'),
    rerank: 'Rerank',
});
const typeLabel = (type) => typeLabels()[type] || __('Other');

/** A price of OpenRouter is per token: shown per million. */
const perMillion = (value) => {
    const n = Number(value) * 1_000_000;
    if (!n) {
        return '—';
    }
    return n < 0.01 ? '< 0,01 $' : `${n.toLocaleString(document.documentElement.lang, { maximumFractionDigits: 2 })} $`;
};

function ModelDialog({ model, plans, onClose, reload }) {
    const [form, setForm] = useState(() => ({
        label: model.label,
        description: model.description || '',
        enabled: model.enabled,
        efforts: ordered(model.efforts),
        default_effort: model.default_effort,
        position: model.position ?? 0,
        everyPlan: model.plans === null,
        plans: model.plans || [],
    }));
    const [busy, setBusy] = useState(false);
    const set = (change) => setForm((now) => ({ ...now, ...change }));
    const toggleIn = (list, value) => (list.includes(value) ? list.filter((v) => v !== value) : [...list, value]);

    const save = async (event) => {
        event.preventDefault();
        setBusy(true);
        try {
            await adminApi('PATCH', `/ai-models/${model.id}`, {
                label: form.label,
                description: form.description,
                enabled: form.enabled,
                efforts: ordered(form.efforts),
                default_effort: form.efforts.includes(form.default_effort) ? form.default_effort : ordered(form.efforts)[0] || null,
                position: Number(form.position) || 0,
                plans: form.everyPlan ? null : form.plans,
            });
            await reload();
            toast.success(__('Model saved.'));
            onClose();
        } catch (error) {
            toast.error(humanError(error));
        } finally {
            setBusy(false);
        }
    };

    const supported = ordered(model.supported_efforts);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent title={model.name} description={model.key}>
                <form className="grid gap-4" onSubmit={save}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="model-label">Nom affiché au back-office</Label>
                        <Input id="model-label" value={form.label} maxLength={200} onChange={(e) => set({ label: e.target.value })} required />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="model-description">{__('Description, one line')}</Label>
                        <Textarea id="model-description" className="min-h-16" value={form.description} maxLength={2000} onChange={(e) => set({ description: e.target.value })} />
                    </div>
                    {supported.length > 0 && (
                        <fieldset className="grid gap-2">
                            <legend className="mb-1 text-sm font-medium">Niveaux de réflexion permis</legend>
                            <div className="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                                {supported.map((effort) => (
                                    <label key={effort} className="flex cursor-pointer items-center gap-2">
                                        <Checkbox checked={form.efforts.includes(effort)} onChange={() => set({ efforts: toggleIn(form.efforts, effort) })} />
                                        {effortLabels()[effort]}
                                    </label>
                                ))}
                            </div>
                            {form.efforts.length > 0 && (
                                <div className="mt-2 grid gap-1.5">
                                    <Label htmlFor="model-effort">{__('Effort by default')}</Label>
                                    <Select
                                        id="model-effort"
                                        value={form.efforts.includes(form.default_effort) ? form.default_effort : undefined}
                                        placeholder={__('Choose')}
                                        onValueChange={(value) => set({ default_effort: value })}
                                        options={ordered(form.efforts).map((e) => ({ value: e, label: effortLabels()[e] }))}
                                    />
                                </div>
                            )}
                        </fieldset>
                    )}
                    <div className="grid gap-1.5 sm:w-40">
                        <Label htmlFor="model-position">{__('Order in the lists')}</Label>
                        <NumberInput id="model-position" value={form.position} onChange={(e) => set({ position: e.target.value })} />
                    </div>
                    <label className="flex cursor-pointer items-center gap-3 text-sm">
                        <Switch checked={form.enabled} onCheckedChange={(enabled) => set({ enabled })} />
                        {__('Offered')}
                    </label>
                    <fieldset className="grid gap-2">
                        <legend className="mb-1 text-sm font-medium">{__('Plans that offer it')}</legend>
                        <label className="flex cursor-pointer items-center gap-2 text-sm">
                            <Checkbox checked={form.everyPlan} onChange={() => set({ everyPlan: !form.everyPlan })} />
                            {__('Every plan')}
                        </label>
                        {!form.everyPlan && (
                            <div className="flex flex-wrap gap-x-4 gap-y-2 pl-6 text-sm">
                                {plans.map((plan) => (
                                    <label key={plan.id} className="flex cursor-pointer items-center gap-2">
                                        <Checkbox checked={form.plans.includes(plan.id)} onChange={() => set({ plans: toggleIn(form.plans, plan.id) })} />
                                        {plan.title}
                                    </label>
                                ))}
                            </div>
                        )}
                    </fieldset>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center">
                        {model.provider === 'openrouter' && (
                            <ConfirmDialog
                                trigger={<Button type="button" variant="ghost" className="text-[var(--ds-danger)]">{__('Remove')}</Button>}
                                title={__('Remove :name?', { name: model.label })}
                                description={__('Remove this model? The plans that offer it stop offering it.')}
                                confirm={__('Remove')}
                                onConfirm={async () => {
                                    await adminApi('DELETE', `/ai-models/${model.id}`);
                                    await reload();
                                    toast.success(__('Model removed.'));
                                    onClose();
                                }}
                            />
                        )}
                        <div className="flex flex-col-reverse gap-2 sm:ml-auto sm:flex-row">
                            <DialogClose asChild><Button type="button" variant="outline">{__('Cancel')}</Button></DialogClose>
                            <Button type="submit" busy={busy}>{__('Save changes')}</Button>
                        </div>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Added({ models, plans, reload, onOpenCatalog }) {
    const [editing, setEditing] = useState(null);

    if (models.length === 0) {
        return (
            <EmptyState
                icon={Sparkles}
                title="Aucun modèle IA ajouté"
                action={onOpenCatalog && (
                    <Button variant="outline" onClick={onOpenCatalog}>
                        {__('Catalog of OpenRouter')}
                    </Button>
                )}
            >
                Parcourez le catalogue OpenRouter pour ajouter des modèles disponibles dans vos plans.
            </EmptyState>
        );
    }

    const planNames = (model) => {
        if (model.plans === null) {
            return __('Every plan');
        }
        const titles = plans.filter((p) => model.plans.includes(p.id)).map((p) => p.title);
        return titles.length ? titles.join(', ') : __('None');
    };

    const toggle = async (model) => {
        try {
            await adminApi('PATCH', `/ai-models/${model.id}`, { enabled: !model.enabled });
            await reload();
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <>
            <Card>
                <ul className="divide-y divide-[var(--ds-border)]">
                    {models.map((model) => (
                        <li key={model.id} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                            <div className="min-w-0 flex-1">
                                <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                    {model.label}
                                    <Badge variant="outline">{{ anthropic: 'Anthropic', openai: 'OpenAI' }[model.provider] || 'OpenRouter'}</Badge>
                                    <Badge>{typeLabel(model.type)}</Badge>
                                    {model.facts?.zdr && <Badge variant="success">{__('Zero retention')}</Badge>}
                                    {model.type === 'llm' && !model.can_converse && <Badge variant="warning">{__('Not for the conversation')}</Badge>}
                                </p>
                                <p className="mt-0.5 break-words text-xs text-[var(--ds-text-secondary)]">
                                    {model.key}
                                    {model.efforts.length > 0 && <> · {__('Efforts')} : {ordered(model.efforts).map((e) => effortLabels()[e]).join(', ')}</>}
                                    {' · '}{__('Plans')} : {planNames(model)}
                                </p>
                            </div>
                            <div className="flex items-center gap-3">
                                <label className="flex cursor-pointer items-center gap-2 text-sm">
                                    <Switch checked={model.enabled} onCheckedChange={() => toggle(model)} />
                                    {__('Offered')}
                                </label>
                                <Button variant="outline" size="sm" onClick={() => setEditing(model)}>{__('Edit')}</Button>
                            </div>
                        </li>
                    ))}
                </ul>
            </Card>
            {editing && <ModelDialog model={editing} plans={plans} reload={reload} onClose={() => setEditing(null)} />}
        </>
    );
}

const PAGE = 50;

function Catalog({ reload }) {
    const [query, setQuery] = useState('');
    const [type, setType] = useState('all');
    const [offset, setOffset] = useState(0);
    const [search, setSearch] = useState({ q: '', type: '' });
    const [refreshing, setRefreshing] = useState(false);
    const [added, setAdded] = useState({});
    const params = new URLSearchParams({ q: search.q, type: search.type, offset, limit: PAGE }).toString();
    const catalog = useResource(() => adminApi('GET', `/ai-models/catalog?${params}`), params);
    const data = catalog.data;

    const submit = (event) => {
        event.preventDefault();
        setOffset(0);
        setSearch({ q: query.trim(), type: type === 'all' ? '' : type });
    };

    const refresh = async () => {
        setRefreshing(true);
        try {
            await adminApi('POST', `/ai-models/catalog?${new URLSearchParams({ q: search.q, type: search.type })}`);
            await Promise.all([catalog.reload(), reload()]);
            toast.success(__('Catalog read again from OpenRouter.'));
        } catch (error) {
            toast.error(error.message && error.status === 502 ? error.message : __('The catalog of OpenRouter cannot be reached.'));
        } finally {
            setRefreshing(false);
        }
    };

    const add = async (entry) => {
        try {
            const model = await adminApi('POST', '/ai-models', { id: entry.id });
            setAdded((now) => ({ ...now, [entry.id]: model.id }));
            await reload();
            toast.success(__('Model added.'));
        } catch (error) {
            toast.error(humanError(error));
        }
    };

    return (
        <div className="grid gap-4">
            <form className="flex flex-col gap-2 sm:flex-row" onSubmit={submit}>
                <div className="relative flex-1">
                    <SearchField value={query} onChange={(e) => setQuery(e.target.value)} placeholder={__('Search: gpt, gemini, mistral, image, embedding…')} aria-label={__('Search')} />
                </div>
                <Select
                    aria-label={__('Type')}
                    className="sm:w-44"
                    value={type}
                    onValueChange={(value) => {
                        setType(value);
                        setOffset(0);
                        setSearch({ q: query.trim(), type: value === 'all' ? '' : value });
                    }}
                    options={[{ value: 'all', label: __('Every type') }, ...Object.entries(typeLabels()).map(([value, label]) => ({ value, label }))]}
                />
                <Button type="submit">{__('Search')}</Button>
                <Button type="button" variant="outline" busy={refreshing} onClick={refresh}><RefreshCw />{__('Read again from OpenRouter')}</Button>
            </form>
            {data && (
                <p className="text-xs text-[var(--ds-text-secondary)]">
                    {__(':count models', { count: data.total })}
                    {data.fetched_at && <> · {__('catalog read on')} {dateTimeOf(data.fetched_at)}</>}
                </p>
            )}
            {catalog.error && <LoadError error={catalog.error} retry={catalog.reload} />}
            {!data && !catalog.error && <Loading />}
            {data && data.data.length === 0 && <EmptyState title={__('No model matches.')} />}
            {data && data.data.length > 0 && (
                <Card className={cn(catalog.loading && 'opacity-60')}>
                    <ul className="divide-y divide-[var(--ds-border)]">
                        {data.data.map((entry) => (
                            <li key={entry.id} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                                <div className="min-w-0 flex-1">
                                    <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                        {entry.name}
                                        <Badge>{typeLabel(entry.type)}</Badge>
                                        {entry.zdr && <Badge variant="success">{__('Zero retention')}</Badge>}
                                        {entry.type === 'llm' && entry.tools && entry.messages_api && <Badge variant="outline">{__('Conversation')}</Badge>}
                                    </p>
                                    <p className="mt-0.5 break-words text-xs text-[var(--ds-text-secondary)]">
                                        {entry.id} · {(entry.context || 0).toLocaleString(document.documentElement.lang)} {__('tokens')}
                                        {' · '}{__('in')} {perMillion(entry.prices?.prompt)} · {__('out')} {perMillion(entry.prices?.completion)} {__('per million tokens')}
                                        {entry.reasoning?.supported_efforts && <> · {__('Efforts')} : {ordered(entry.reasoning.supported_efforts).map((e) => effortLabels()[e]).join(', ')}</>}
                                    </p>
                                </div>
                                {entry.added || added[entry.id]
                                    ? <span className="text-sm text-[var(--ds-text-secondary)]">{__('Added')}</span>
                                    : <Button size="sm" onClick={() => add(entry)}><Plus />{__('Add')}</Button>}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            {data && data.total > PAGE && (
                <div className="flex justify-between">
                    <Button variant="outline" disabled={offset === 0} onClick={() => setOffset(Math.max(0, offset - PAGE))}>{__('Previous')}</Button>
                    <span className="self-center text-sm text-[var(--ds-text-secondary)]">{offset + 1}–{Math.min(offset + PAGE, data.total)}</span>
                    <Button variant="outline" disabled={offset + PAGE >= data.total} onClick={() => setOffset(offset + PAGE)}>{__('Next')}</Button>
                </div>
            )}
        </div>
    );
}

export function Models() {
    const [params, setParams] = useSearchParams();
    const tab = params.get('tab') || 'added';
    const setTab = (key) => setParams(key === 'added' ? {} : { tab: key }, { replace: true });
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/ai-models'));
    const plans = usePlans();
    const models = data?.data || [];

    return (
        <>
            <PageHeader title={__('AI models')} description="Claude et OpenAI, joints directement, et les modèles d’OpenRouter que vous ajoutez. Les formules disent ensuite lesquels leurs entreprises utilisent." />
            <div className="no-scrollbar mb-4 flex max-w-full gap-1 overflow-x-auto rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-secondary)] p-0.5 sm:w-fit" role="tablist">
                {[
                    ['added', `${__('Added models')} (${models.length})`],
                    ['catalog', __('Catalog of OpenRouter')],
                    ['credits', __('Costs and credits')],
                    ['profitability', __('Profitability')],
                ].map(([key, label]) => (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={tab === key}
                        onClick={() => setTab(key)}
                        className={cn(
                            'hit h-8 flex-1 shrink-0 whitespace-nowrap rounded-[var(--ds-radius-xs)] px-3 text-sm transition-colors duration-150',
                            tab === key
                                ? 'bg-[var(--ds-surface-2)] font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-card-flat)]'
                                : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                        )}
                    >
                        {label}
                    </button>
                ))}
            </div>
            {tab === 'added' && (
                <>
                    {loading && !data && <Loading />}
                    {error && <LoadError error={error} retry={reload} />}
                    {data && <Added models={models} plans={plans} reload={reload} onOpenCatalog={() => setTab('catalog')} />}
                </>
            )}
            {tab === 'catalog' && <Catalog reload={reload} />}
            {tab === 'credits' && <CreditsScreen />}
            {tab === 'profitability' && <ProfitabilityScreen />}
        </>
    );
}
