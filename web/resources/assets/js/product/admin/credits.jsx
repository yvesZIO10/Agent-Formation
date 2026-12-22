import { useState } from 'react';
import { IconAlertTriangle as AlertTriangle, IconLock as Lock, IconPencil as Pencil } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { cn, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogClose, DialogContent } from '../ui/dialog';
import { Label, NumberInput } from '../ui/input';
import { Alert, Badge, Card, Progress } from '../ui/misc';
import { Switch } from '../ui/switch';
import { adminApi, billingCycleLabels, planTierLabels, planTierVariant, price } from './lib';

/** Aikeedo's rule, as the server's CreditRates::priced(): the margin in percent. */
const priced = (cost, margin) => {
    const m = margin / 100;
    return m < 1 ? cost * (1 + m / (1 - m)) : cost * (1 + m);
};

const lang = () => document.documentElement.lang;
const number = (n, digits = 2) => (n === null || n === undefined || Number.isNaN(n) ? '—' : Number(n).toLocaleString(lang(), { maximumFractionDigits: digits }));
const dollars = (n) => (n === null || n === undefined ? '—' : `${Number(n).toLocaleString(lang(), { maximumFractionDigits: n < 0.01 ? 6 : 4 })} $`);
const dayOf = (at) => (at ? new Date(at.length > 10 ? `${at.replace(' ', 'T')}Z` : `${at}T00:00:00Z`).toLocaleDateString(lang(), { dateStyle: 'medium' }) : null);
const empty = (v) => v === '' || v === null || v === undefined;

/**
 * A margin of Aikeedo's rule in plain words (audit du 06/12): under 100 % it is the share of the price kept, from
 * 100 % a markup; so 99 % asks 100 × the cost and 100 % only 2 ×. Said as the client pays and the founder keeps.
 */
function MarginMeaning({ margin }) {
    if (empty(margin) || !Number.isFinite(Number(margin))) return null;
    const times = priced(1, Number(margin));
    return (
        <p className="text-xs text-[var(--ds-text-secondary)]">
            {__('The client pays :n × the cost; you keep :k % of the price.', { n: number(times, 2), k: number((1 - 1 / times) * 100, 1) })}
        </p>
    );
}

const groupLabels = () => ({
    text: __('Text and agents'),
    voice: __('Voice'),
    files: __('Files and search'),
    media: __('Images, videos and films'),
    platform: __('Platform'),
});

const sourceBadge = (line) => ({
    openrouter: [__('OpenRouter catalog'), 'success'],
    grid: [__('Price grid'), 'default'],
    setting: [__('Setting'), 'default'],
    manual: [__('Typed by you'), 'warning'],
    missing: [__('To fill in'), 'destructive'],
})[line.source] || [line.source, 'default'];

const unitOf = (line) => `${__('per')} ${number(line.unit_size, 0)} ${line.unit}`;

function Settings({ settings, reload, onDraft }) {
    const [form, setForm] = useState({ per_usd: settings.per_usd ?? '', default_margin: settings.default_margin, fcfa_per_usd: settings.fcfa_per_usd ?? '' });
    const [busy, setBusy] = useState(false);
    // The calculator follows what is typed here, before it is saved.
    const edit = (field, value) => {
        const next = { ...form, [field]: value };
        setForm(next);
        onDraft(next);
    };
    const save = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            await adminApi('PATCH', '/credit-rates', { settings: form });
            await reload();
            toast.success(__('Settings saved.'));
        } catch (error) {
            toast.error(humanError(error));
        } finally {
            setBusy(false);
        }
    };
    const perFranc = Number(form.per_usd) / Number(form.fcfa_per_usd);

    return (
        <Card className="p-5">
            <h2 className="mb-4 font-medium">{__('Settings')}</h2>
            <form className="grid gap-4 sm:grid-cols-3" onSubmit={save}>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="per-usd">{__('Credits per dollar')}</Label>
                    <NumberInput id="per-usd" min={0} step="any" value={form.per_usd} onChange={(e) => edit('per_usd', e.target.value)} required />
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('A dollar of price gives this many credits.')}</p>
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="margin">{__('Default margin (%)')}</Label>
                    <NumberInput id="margin" min={0} step="any" value={form.default_margin} onChange={(e) => edit('default_margin', e.target.value)} required />
                    <MarginMeaning margin={form.default_margin} />
                    <p className="text-xs text-[var(--ds-text-muted)]">{__('For every line without its own margin.')}</p>
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="fcfa">{__('Francs per dollar')}</Label>
                    <NumberInput id="fcfa" min={0} step="any" value={form.fcfa_per_usd} onChange={(e) => edit('fcfa_per_usd', e.target.value)} required />
                    <p className="text-xs text-[var(--ds-text-muted)]">
                        {Number.isFinite(perFranc) && perFranc > 0 ? __('That is :n credits per franc of price.', { n: number(perFranc, 4) }) : __('To read the plans in credits.')}
                    </p>
                </div>
                <div className="sm:col-span-3"><Button type="submit" busy={busy}>{__('Save')}</Button></div>
            </form>
        </Card>
    );
}

function Calculator({ settings }) {
    const [cost, setCost] = useState('1');
    // Untouched, the margin is the default one, and follows it.
    const [own, setMargin] = useState(null);
    const margin = own ?? String(settings.default_margin ?? '');
    const value = empty(cost) || empty(margin) ? null : priced(Number(cost), Number(margin));

    return (
        <Card className="p-5">
            <h2 className="mb-1 font-medium">{__('Calculator')}</h2>
            <p className="mb-4 text-sm text-[var(--ds-text-muted)]">{__('Price = cost × (1 + m / (1 − m)) under 100 % of margin, cost × (1 + m) from 100 %. Credits = price × credits per dollar.')}</p>
            <div className="grid gap-4 sm:grid-cols-4">
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="calc-cost">{__('Cost ($)')}</Label>
                    <NumberInput id="calc-cost" min={0} step="any" value={cost} onChange={(e) => setCost(e.target.value)} />
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="calc-margin">{__('Margin (%)')}</Label>
                    <NumberInput id="calc-margin" min={0} step="any" value={margin} onChange={(e) => setMargin(e.target.value)} />
                    <MarginMeaning margin={margin} />
                </div>
                <div className="grid content-start gap-1.5"><span className="text-sm font-medium leading-snug">{__('Price')}</span><span className="flex h-9 items-center text-lg tabular-nums">{dollars(value)}</span></div>
                <div className="grid content-start gap-1.5">
                    <span className="text-sm font-medium leading-snug">{__('Credits')}</span>
                    <span className="flex h-9 items-center text-lg tabular-nums">{value === null || settings.per_usd === null ? '—' : number(value * settings.per_usd)}</span>
                </div>
            </div>
        </Card>
    );
}

/** The lines of one model or service, as one row: `vendor/model:input` and `vendor/model:output` share `vendor/model`. */
const modelsOf = (lines) => {
    const models = new Map();
    lines.forEach((line) => {
        const id = line.key.includes(':') ? line.key.slice(0, line.key.lastIndexOf(':')) : line.key;
        const [name, variant] = line.label.split(' — ');
        if (!models.has(id)) models.set(id, { id, name, group: line.group, variants: [] });
        models.get(id).variants.push({ ...line, variant: variant || null });
    });
    return [...models.values()];
};

function ModelDialog({ model, settings, onClose, reload }) {
    const first = model.variants[0];
    const [initial] = useState(() => ({
        costs: Object.fromEntries(model.variants.map((line) => [line.key, line.source === 'manual' ? String(line.cost_usd) : ''])),
        margin: first.margin === null ? '' : String(first.margin),
    }));
    const [costs, setCosts] = useState(initial.costs);
    const [margin, setMargin] = useState(initial.margin);
    const [frozen, setFrozen] = useState(model.variants.every((line) => line.frozen));
    const [busy, setBusy] = useState(false);
    const marginOf = empty(margin) ? settings.default_margin : Number(margin);
    const previewOf = (line) => {
        const cost = empty(costs[line.key]) ? line.auto_cost_usd : Number(costs[line.key]);
        return cost === null || settings.per_usd === null ? null : priced(cost, marginOf) * settings.per_usd;
    };
    const freezable = model.variants.some((line) => previewOf(line) !== null);

    const save = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            for (const line of model.variants) {
                const cost = empty(costs[line.key]) ? null : Number(costs[line.key]);
                const own = empty(margin) ? null : Number(margin);
                const freeze = frozen && previewOf(line) !== null;
                if (cost === (line.source === 'manual' ? line.cost_usd : null) && own === line.margin && freeze === line.frozen) {
                    continue;
                }
                // The freeze last: it keeps the credits of the cost and margin just saved.
                await adminApi('PATCH', '/credit-rates', { key: line.key, cost_usd: cost, margin: own, frozen: false });
                if (freeze) {
                    await adminApi('PATCH', '/credit-rates', { key: line.key, frozen: true });
                }
            }
            await reload();
            toast.success(__('Line saved.'));
            onClose();
        } catch (error) {
            toast.error(humanError(error));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent title={model.name} description={`${model.id} · ${unitOf(first)}`}>
                <form className="grid gap-4" onSubmit={save}>
                    <div className="grid gap-2">
                        <div className="grid grid-cols-[1fr_8rem_6rem] gap-3 text-xs text-[var(--ds-text-muted)]">
                            <span />
                            <span>{__('Cost ($)')}</span>
                            <span className="text-right">{__('Credits')}</span>
                        </div>
                        {model.variants.map((line) => {
                            const preview = previewOf(line);
                            // Frozen and untouched: the credits of when it was frozen, not the calculator's.
                            const kept = frozen && line.frozen && costs[line.key] === initial.costs[line.key] && margin === initial.margin;
                            return (
                                <div key={line.key} className="grid grid-cols-[1fr_8rem_6rem] items-center gap-3 text-sm">
                                    <Label htmlFor={`cost-${line.key}`}>{line.variant || model.name}</Label>
                                    <NumberInput id={`cost-${line.key}`} min={0} step="any" value={costs[line.key]} placeholder={line.auto_cost_usd === null ? __('Unknown') : String(line.auto_cost_usd)} onChange={(e) => setCosts({ ...costs, [line.key]: e.target.value })} />
                                    <span className="text-right font-medium tabular-nums">{number(kept ? line.credits : preview, 4)}</span>
                                </div>
                            );
                        })}
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            {__('Costs :unit.', { unit: unitOf(first) })} {__('Empty, a line follows its automatic cost, shown in grey.')}
                        </p>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="model-margin">{__('Margin (%)')}</Label>
                        <NumberInput id="model-margin" min={0} step="any" value={margin} placeholder={String(settings.default_margin)} onChange={(e) => setMargin(e.target.value)} />
                        <MarginMeaning margin={empty(margin) ? settings.default_margin : margin} />
                        <p className="text-xs text-[var(--ds-text-muted)]">{__('For every line of this model. Empty, the default margin.')}</p>
                    </div>
                    <label className="flex cursor-pointer items-center gap-3 text-sm">
                        <Switch checked={frozen} onCheckedChange={setFrozen} disabled={!freezable && !frozen} />
                        <span>
                            {__('Frozen')}
                            <span className="block text-xs text-[var(--ds-text-muted)]">{__('The price in credits stays as it is, whatever the cost becomes.')}</span>
                        </span>
                    </label>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <DialogClose asChild><Button type="button" variant="outline">{__('Cancel')}</Button></DialogClose>
                        <Button type="submit" busy={busy}>{__('Save changes')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Lines({ lines, settings, reload }) {
    const [open, setOpen] = useState(null);
    const groups = groupLabels();
    const models = modelsOf(lines);

    return (
        <Card className="p-5">
            <h2 className="mb-1 font-medium">{__('Costs')}</h2>
            <p className="mb-4 text-sm text-[var(--ds-text-muted)]">{__('Every paid service, its real cost and its price in credits. The catalog of OpenRouter is read again every day.')}</p>
            {Object.entries(groups).map(([group, title]) => {
                const rows = models.filter((model) => model.group === group);
                return rows.length === 0 ? null : (
                    <section key={group} className="mb-5 last:mb-0">
                        <h3 className="mb-2 text-xs font-medium uppercase tracking-wide text-[var(--ds-text-muted)]">{title}</h3>
                        <ul className="divide-y divide-[var(--ds-border)] rounded-lg border border-[var(--ds-border)]">
                            {rows.map((model) => {
                                const first = model.variants[0];
                                const badges = [...new Map(model.variants.map((line) => [line.source, sourceBadge(line)])).values()];
                                const margins = [...new Set(model.variants.map((line) => line.margin))];
                                const read = dayOf(model.variants.find((line) => line.checked_at)?.checked_at);
                                return (
                                    <li key={model.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-3 py-2.5 text-sm">
                                        <div className="min-w-[min(100%,14rem)] flex-1">
                                            <div className="font-medium">{model.name}</div>
                                            <div className="text-xs text-[var(--ds-text-muted)]">
                                                {unitOf(first)}
                                                {read && ` · ${__('read on :date', { date: read })}`}
                                            </div>
                                        </div>
                                        <span className="flex flex-wrap gap-1">{badges.map(([source, variant]) => <Badge key={source} variant={variant}>{source}</Badge>)}</span>
                                        <span className="w-16 text-right tabular-nums text-[var(--ds-text-secondary)]">
                                            {margins.length > 1 ? __('mixed') : margins[0] === null ? `${number(settings.default_margin)} %` : <strong>{number(margins[0])} %</strong>}
                                        </span>
                                        <dl className="grid w-72 grid-cols-[1fr_auto_auto] gap-x-3 gap-y-0.5 tabular-nums">
                                            {model.variants.map((line) => (
                                                <div key={line.key} className="contents">
                                                    <dt className="truncate text-[var(--ds-text-muted)]">{line.variant || __('Cost')}</dt>
                                                    <dd className="text-right text-[var(--ds-text-secondary)]">{dollars(line.cost_usd)}</dd>
                                                    <dd className="flex items-center justify-end gap-1 font-medium">
                                                        {line.frozen && <Lock className="size-3.5 text-[var(--ds-text-muted)]" aria-label={__('Frozen')} />}
                                                        {number(line.credits, 4)}
                                                    </dd>
                                                </div>
                                            ))}
                                        </dl>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => setOpen(model)} aria-label={__('Edit :name', { name: model.name })}><Pencil /></Button>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                );
            })}
            {open && <ModelDialog model={open} settings={settings} onClose={() => setOpen(null)} reload={reload} />}
        </Card>
    );
}

/** The most credits a seat's price buys at the founder's rates, as the server's CreditRates::plans(): a year is 365 / 30 windows of 30 days. */
export const seatMax = (seatPrice, cycle, settings) => (!settings?.per_usd || !settings?.fcfa_per_usd
    ? null
    : seatPrice / (cycle === 'yearly' ? (365 / 30) : 1) / settings.fcfa_per_usd * settings.per_usd);

/**
 * The margins of a seat, `used` being its credits in percent of its max. Extra: what the subscription adds, its
 * credits sold above the founder's rate. Real: what stays of the price once every credit is spent at the default
 * margin, the services' margin and the extra together (a floor: credits left unspent only raise it).
 */
const marginsOf = (used, defaultMargin) => {
    const extra = 100 - used;
    const real = defaultMargin === null || defaultMargin === undefined ? null : 100 - used / priced(1, defaultMargin);
    const tone = (n) => (n === null ? 'text-[var(--ds-text-muted)]' : n < 0 ? 'text-[var(--ds-danger)]' : n < 20 ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-green)]');
    return { extra, real, extraTone: tone(extra), realTone: tone(real) };
};

const realHint = () => __('What stays of the price once every credit is spent, at the default margin of « Costs and credits ».');

/** Under a field of credits: a thin gauge of the credits against the max, and the margins it leaves. */
export function SeatGauge({ credits, max, defaultMargin }) {
    if (!max) return null;
    const used = (credits / max) * 100;
    const { extra, real, extraTone, realTone } = marginsOf(used, defaultMargin);
    return (
        <div className="grid gap-1">
            <Progress value={used} className="bg-[var(--ds-border)]" aria-label={__('Credits given out of the max')} />
            <div className="flex flex-wrap justify-between gap-x-3 gap-y-0.5 text-xs tabular-nums">
                <span className="flex gap-3">
                    <span className={cn('font-medium', extraTone)}>{__('Extra margin :n %', { n: number(extra, 0) })}</span>
                    {real !== null && <span className={cn('font-medium', realTone)} aria-label={realHint()}>{__('Real margin :n %', { n: number(real, 0) })}</span>}
                </span>
                <span className="text-[var(--ds-text-muted)]">{number(credits, 0)} {__('/ :max credits at most', { max: number(max, 0) })}</span>
            </div>
        </div>
    );
}

/** One seat of a plan: what it gives against what its price could give, as a gauge. */
export function Seat({ label, seatPrice, per, credits, max, defaultMargin }) {
    const free = !seatPrice || !max;
    const used = free ? 0 : (credits / max) * 100;
    const { extra, real, extraTone, realTone } = marginsOf(used, defaultMargin);
    const tone = used > 100 ? 'destructive' : used >= 80 ? 'warning' : 'success';

    return (
        <div className="grid gap-2 rounded-md bg-[var(--ds-fill-ghost-hover)] p-3">
            <div className="flex items-center justify-between gap-2">
                <span className="whitespace-nowrap text-sm font-medium">{label}</span>
                {!free && real !== null && <span className={cn('shrink-0 text-sm font-semibold tabular-nums', realTone)} aria-label={realHint()}>{__('Real margin :n %', { n: number(real, 0) })}</span>}
            </div>
            <div className="text-xs text-[var(--ds-text-muted)]">{free ? __('Not charged') : `${price(seatPrice)} ${per}`}</div>
            <div className="flex flex-wrap items-baseline gap-x-1.5 tabular-nums">
                <span className={cn('text-xl font-semibold', tone === 'destructive' && !free && 'text-[var(--ds-danger)]')}>{number(credits, 0)}</span>
                <span className="whitespace-nowrap text-sm text-[var(--ds-text-secondary)]">{free ? __('credits') : __('/ :max credits at most', { max: number(max, 0) })}</span>
            </div>
            {!free && <Progress value={used} className="bg-[var(--ds-border)]" aria-label={__('Credits given out of the max')} />}
            {!free && <span className={cn('text-xs font-medium tabular-nums', extraTone)}>{__('Extra margin :n %', { n: number(extra, 0) })}</span>}
        </div>
    );
}

function Plans({ plans, settings }) {
    const cycles = billingCycleLabels();
    const tiers = planTierLabels();
    return (
        <Card className="p-5">
            <h2 className="mb-1 font-medium">{__('Plans in credits')}</h2>
            <p className="mb-4 max-w-3xl text-sm text-[var(--ds-text-muted)]">{__('For each seat, the credits it gives against the most its price could give at your rates. The bar fills as you give more: what stays empty is your margin on the subscription.')}</p>
            <div className="grid gap-3">
                {plans.map((plan) => {
                    const per = plan.cycle === 'yearly' ? __('per year') : plan.cycle === 'one-time' ? __('once') : __('per month');
                    return (
                        <div key={plan.id} className={cn('grid content-start gap-3 rounded-lg border border-[var(--ds-border)] p-4', plan.status === 0 && 'opacity-60')}>
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">{plan.title}</span>
                                {plan.cycle !== 'one-time' && plan.tier && (
                                    <Badge variant={planTierVariant(plan.tier)}>{tiers[plan.tier] || plan.tier}</Badge>
                                )}
                                <Badge variant="outline">{cycles[plan.cycle] || plan.cycle}</Badge>
                                {plan.status === 0 && <Badge>{__('Inactive')}</Badge>}
                            </div>
                            <div className={cn('grid gap-2', plan.cycle !== 'one-time' && plan.learner_credits > 0 && 'sm:grid-cols-2')}>
                                {plan.cycle === 'one-time'
                                    ? <Seat label={__('Pack')} seatPrice={plan.price} per={per} credits={plan.creator_credits} max={plan.max_credits} defaultMargin={settings.default_margin} />
                                    : (
                                        <>
                                            <Seat label={__('Creator seat')} seatPrice={plan.price} per={per} credits={plan.creator_credits} max={plan.max_credits} defaultMargin={settings.default_margin} />
                                            {plan.learner_credits > 0 && (
                                                <Seat label={__('Learner seat')} seatPrice={plan.learner_price} per={per} credits={plan.learner_credits} max={plan.learner_max_credits} defaultMargin={settings.default_margin} />
                                            )}
                                        </>
                                    )}
                            </div>
                        </div>
                    );
                })}
            </div>
        </Card>
    );
}

function Journal({ entries, lines }) {
    const fields = { cost_usd: __('Cost ($)'), margin: __('Margin (%)'), frozen_credits: __('Frozen credits'), per_usd: __('Credits per dollar'), default_margin: __('Default margin (%)'), fcfa_per_usd: __('Francs per dollar') };
    const value = (field, v) => {
        if (v === null || v === undefined) return '—';
        return number(Number(v), 6);
    };
    // One row for the same change made at once on the variants of a model.
    const rows = [];
    entries.forEach((entry) => {
        const line = lines.find((l) => l.key === entry.line_key);
        const [name, variant] = entry.line_key === '*' ? [__('Settings'), null] : (line?.label || entry.line_key).split(' — ');
        const last = rows[rows.length - 1];
        const same = last && last.name === name && last.created_at === entry.created_at && last.user === entry.user
            && last.field === entry.field && last.before_value === entry.before_value && last.after_value === entry.after_value;
        if (same) {
            variant && last.variants.unshift(variant);
        } else {
            rows.push({ ...entry, name, variants: variant ? [variant] : [] });
        }
    });

    return (
        <Card className="p-5">
            <h2 className="mb-4 font-medium">{__('Journal of changes')}</h2>
            {rows.length === 0 ? <p className="text-sm text-[var(--ds-text-muted)]">{__('No change yet.')}</p> : (
                <div className="max-h-96 overflow-auto subtle-scroll scroll-rounded rounded-lg border border-[var(--ds-border)]">
                    <table className="w-full text-left text-sm">
                        <thead className="sticky top-0 bg-[var(--ds-surface-1)] text-xs text-[var(--ds-text-muted)]">
                            <tr className="border-b border-[var(--ds-border)]">
                                <th className="px-3 py-2 font-medium">{__('Date')}</th>
                                <th className="px-3 py-2 font-medium">{__('Line')}</th>
                                <th className="px-3 py-2 font-medium">{__('What changed')}</th>
                                <th className="px-3 py-2 font-medium">{__('By')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[var(--ds-border)]">
                            {rows.map((row, i) => (
                                <tr key={i} className="align-top">
                                    <td className="whitespace-nowrap px-3 py-2 tabular-nums text-[var(--ds-text-muted)]">{new Date(`${row.created_at.replace(' ', 'T')}Z`).toLocaleString(lang(), { dateStyle: 'short', timeStyle: 'short' })}</td>
                                    <td className="px-3 py-2">
                                        <div className="font-medium">{row.name}</div>
                                        {row.variants.length > 0 && <div className="text-xs text-[var(--ds-text-muted)]">{row.variants.join(', ')}</div>}
                                    </td>
                                    <td className="px-3 py-2">
                                        <span className="text-[var(--ds-text-muted)]">{fields[row.field] || row.field}</span>{' '}
                                        <span className="tabular-nums">{value(row.field, row.before_value)} → <strong>{value(row.field, row.after_value)}</strong></span>
                                    </td>
                                    <td className="whitespace-nowrap px-3 py-2 text-[var(--ds-text-muted)]">{row.user || '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Card>
    );
}

function RateAlerts({ alerts }) {
    if (!alerts?.length) return null;
    return (
        <div className="grid min-w-0 gap-2">
            {alerts.map((a) => (
                <Alert key={a.line_key + a.effective_date} variant="warning" className="min-w-0">
                    <AlertTriangle className="size-4 shrink-0" />
                    <div className="min-w-0 break-words text-sm">
                        <span className="font-medium">
                            {a.days_until > 0
                                ? __('Provider rate increase in :days days (:date):', { days: a.days_until, date: dayOf(a.effective_date) })
                                : __('Provider rate increase active since :date:', { date: dayOf(a.effective_date) })}
                        </span>{' '}
                        <span>{a.summary}</span>
                    </div>
                </Alert>
            ))}
        </div>
    );
}

function Profitability({ rows }) {
    const [filter, setFilter] = useState('all');
    const tiers = planTierLabels();
    const healthBadge = (h) => ({
        healthy: [__('Healthy'), 'success'],
        thin: [__('Thin margin'), 'warning'],
        loss: [__('At a loss'), 'destructive'],
        idle: [__('No activity'), 'default'],
    })[h] || [h, 'default'];

    const list = rows || [];
    const totalRevenue = list.reduce((acc, r) => acc + (r.net_revenue_fcfa || 0), 0);
    const hasCosts = list.some((r) => r.cost_fcfa !== null && r.cost_fcfa !== undefined);
    const totalCost = list.reduce((acc, r) => acc + (r.cost_fcfa || 0), 0);
    const totalMargin = hasCosts ? totalRevenue - totalCost : null;
    const globalMarginPct = totalMargin !== null && totalRevenue > 0 ? (totalMargin / totalRevenue) * 100 : null;
    const lossCount = list.filter((r) => r.health === 'loss').length;
    const thinCount = list.filter((r) => r.health === 'thin').length;
    const watchCount = lossCount + thinCount;

    const counts = {
        all: list.length,
        healthy: list.filter((r) => r.health === 'healthy').length,
        thin: thinCount,
        loss: lossCount,
        idle: list.filter((r) => r.health === 'idle').length,
    };
    const visible = filter === 'all' ? list : list.filter((r) => r.health === filter);

    return (
        <div className="grid min-w-0 gap-4">
            <div className="grid min-w-0 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card className="min-w-0 p-4">
                    <div className="text-xs text-[var(--ds-text-muted)]">{__('Net revenue (30d)')}</div>
                    <div className="mt-1 text-xl font-semibold tabular-nums">{price(Math.round(totalRevenue))}</div>
                    <div className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('After coupons & Paystack fees')}</div>
                </Card>
                <Card className="min-w-0 p-4">
                    <div className="text-xs text-[var(--ds-text-muted)]">{__('Estimated platform cost')}</div>
                    <div className="mt-1 text-xl font-semibold tabular-nums">{hasCosts ? price(Math.round(totalCost)) : '—'}</div>
                    <div className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('From credits spent over 30 days')}</div>
                </Card>
                <Card className="min-w-0 p-4">
                    <div className="text-xs text-[var(--ds-text-muted)]">{__('Global net margin')}</div>
                    <div className={cn('mt-1 text-xl font-semibold tabular-nums', totalMargin !== null && totalMargin < 0 && 'text-[var(--ds-danger)]')}>
                        {totalMargin === null ? '—' : price(Math.round(totalMargin))}
                    </div>
                    <div className="mt-0.5 text-xs text-[var(--ds-text-muted)] tabular-nums">
                        {globalMarginPct !== null ? `${number(globalMarginPct, 1)}\u00A0%` : __('Set credit rates to compute')}
                    </div>
                </Card>
                <Card className="min-w-0 p-4">
                    <div className="text-xs text-[var(--ds-text-muted)]">{__('Companies to watch')}</div>
                    <div className={cn('mt-1 text-xl font-semibold tabular-nums', lossCount > 0 ? 'text-[var(--ds-danger)]' : thinCount > 0 ? 'text-[var(--ds-yellow)]' : 'text-[var(--ds-green)]')}>
                        {watchCount}
                    </div>
                    <div className="mt-0.5 text-xs text-[var(--ds-text-muted)]">
                        {__(':loss at a loss · :thin thin margin', { loss: lossCount, thin: thinCount })}
                    </div>
                </Card>
            </div>

            <Card className="min-w-0 p-5">
                <div className="mb-4 flex min-w-0 flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 className="font-medium">{__('Profitability by company (last 30 days)')}</h2>
                        <p className="mt-1 max-w-3xl text-sm text-[var(--ds-text-muted)]">
                            {__('Estimated net revenue (coupons applied, Paystack fees deducted, yearly plans prorated over 12.17 thirty-day periods) compared against the platform cost of credits spent.')}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-1" role="group" aria-label={__('Filter by health status')}>
                        {[
                            ['all', __('All')],
                            ['loss', __('At a loss')],
                            ['thin', __('Thin margin')],
                            ['healthy', __('Healthy')],
                            ['idle', __('No activity')],
                        ].map(([key, label]) => (
                            <Button
                                key={key}
                                type="button"
                                size="sm"
                                variant={filter === key ? 'secondary' : 'ghost'}
                                onClick={() => setFilter(key)}
                            >
                                {label} ({counts[key]})
                            </Button>
                        ))}
                    </div>
                </div>
                {visible.length === 0 ? (
                    <p className="text-sm text-[var(--ds-text-muted)]">{list.length === 0 ? __('No active company.') : __('No company matches this filter.')}</p>
                ) : (
                    <div className="max-h-[32rem] overflow-x-auto overflow-y-auto scroll-rounded rounded-lg border border-[var(--ds-border)]">
                        <table className="w-full text-left text-sm">
                            <thead className="sticky top-0 bg-[var(--ds-surface-1)] text-xs text-[var(--ds-text-muted)]">
                                <tr className="border-b border-[var(--ds-border)]">
                                    <th className="px-3 py-2 font-medium">{__('Company')}</th>
                                    <th className="px-3 py-2 font-medium">{__('Plan tier')}</th>
                                    <th className="px-3 py-2 text-right font-medium">{__('Net revenue')}</th>
                                    <th className="px-3 py-2 text-right font-medium">{__('Credits')}</th>
                                    <th className="px-3 py-2 text-right font-medium">{__('Estimated cost')}</th>
                                    <th className="px-3 py-2 text-right font-medium">{__('Net margin')}</th>
                                    <th className="px-3 py-2 font-medium">{__('Health')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[var(--ds-border)]">
                                {visible.map((row) => {
                                    const [label, variant] = healthBadge(row.health);
                                    return (
                                        <tr key={row.workspace_id}>
                                            <td className="px-3 py-2 font-medium">
                                                <div>{row.name}</div>
                                                {row.plan_title && <div className="text-xs text-[var(--ds-text-muted)]">{row.plan_title}</div>}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2">
                                                <Badge variant={planTierVariant(row.tier)}>{tiers[row.tier] || row.tier}</Badge>
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                                {price(Math.round(row.net_revenue_fcfa || 0))}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                                {number(row.credits_spent, 2)}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums text-[var(--ds-text-secondary)]">
                                                {row.cost_fcfa === null ? '—' : price(Math.round(row.cost_fcfa))}
                                            </td>
                                            <td className={cn('whitespace-nowrap px-3 py-2 text-right tabular-nums font-medium', row.health === 'loss' && 'text-[var(--ds-danger)]')}>
                                                {row.net_margin_fcfa === null ? '—' : (
                                                    <>
                                                        {price(Math.round(row.net_margin_fcfa))}
                                                        {row.margin_pct !== null && (
                                                            <span className="ml-1 text-xs text-[var(--ds-text-muted)]">({number(row.margin_pct, 1)}{'\u00A0'}%)</span>
                                                        )}
                                                    </>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2">
                                                <Badge variant={variant}>{label}</Badge>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
        </div>
    );
}

/** The tab « Costs and credits » of the page Models. */
export function CreditsScreen() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/credit-rates'));
    const [draft, setDraft] = useState(null);

    return (
        <>
            <p className="mb-4 text-sm text-[var(--ds-text-muted)]">{__('What each service costs the platform, the margin you take, and its price in credits for the companies.')}</p>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid min-w-0 gap-4">
                    <RateAlerts alerts={data.rate_alerts} />
                    <Settings key={JSON.stringify(data.settings)} settings={data.settings} reload={reload} onDraft={setDraft} />
                    <Calculator settings={draft ? { per_usd: empty(draft.per_usd) ? null : Number(draft.per_usd), default_margin: empty(draft.default_margin) ? null : Number(draft.default_margin) } : data.settings} />
                    <Lines lines={data.lines} settings={data.settings} reload={reload} />
                    <Plans plans={data.plans} settings={data.settings} />
                    <Journal entries={data.journal} lines={data.lines} />
                </div>
            )}
        </>
    );
}

/** The tab « Profitability » of the page Models. */
export function ProfitabilityScreen() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/credit-rates'));

    return (
        <div className="min-w-0">
            <p className="mb-4 text-sm text-[var(--ds-text-muted)]">{__('Real 30-day profitability per company, net of coupons, Paystack fees and platform credit costs.')}</p>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid min-w-0 gap-4">
                    <RateAlerts alerts={data.rate_alerts} />
                    <Profitability rows={data.profitability} />
                </div>
            )}
        </div>
    );
}
