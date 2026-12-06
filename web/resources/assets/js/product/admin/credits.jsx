import { useState } from 'react';
import { Lock, Pencil } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading, PageHeader } from '../common';
import { humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogClose, DialogContent } from '../ui/dialog';
import { Label, NumberInput } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Switch } from '../ui/switch';
import { adminApi, billingCycleLabels, price } from './lib';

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

function Settings({ settings, reload }) {
    const [form, setForm] = useState({ per_usd: settings.per_usd ?? '', default_margin: settings.default_margin, fcfa_per_usd: settings.fcfa_per_usd ?? '' });
    const [busy, setBusy] = useState(false);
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
                <div className="grid gap-1.5">
                    <Label htmlFor="per-usd">{__('Credits per dollar')}</Label>
                    <NumberInput id="per-usd" min={0} step="any" value={form.per_usd} onChange={(e) => setForm({ ...form, per_usd: e.target.value })} required />
                    <p className="text-xs text-label-3">{__('A dollar of price gives this many credits.')}</p>
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="margin">{__('Default margin (%)')}</Label>
                    <NumberInput id="margin" min={0} step="any" value={form.default_margin} onChange={(e) => setForm({ ...form, default_margin: e.target.value })} required />
                    <p className="text-xs text-label-3">{__('For every line without its own margin.')}</p>
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="fcfa">{__('Francs per dollar')}</Label>
                    <NumberInput id="fcfa" min={0} step="any" value={form.fcfa_per_usd} onChange={(e) => setForm({ ...form, fcfa_per_usd: e.target.value })} required />
                    <p className="text-xs text-label-3">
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
    const [margin, setMargin] = useState(String(settings.default_margin));
    const value = empty(cost) || empty(margin) ? null : priced(Number(cost), Number(margin));

    return (
        <Card className="p-5">
            <h2 className="mb-1 font-medium">{__('Calculator')}</h2>
            <p className="mb-4 text-sm text-label-3">{__('Price = cost × (1 + m / (1 − m)) under 100 % of margin, cost × (1 + m) from 100 %. Credits = price × credits per dollar.')}</p>
            <div className="grid gap-4 sm:grid-cols-4">
                <div className="grid gap-1.5">
                    <Label htmlFor="calc-cost">{__('Cost ($)')}</Label>
                    <NumberInput id="calc-cost" min={0} step="any" value={cost} onChange={(e) => setCost(e.target.value)} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="calc-margin">{__('Margin (%)')}</Label>
                    <NumberInput id="calc-margin" min={0} step="any" value={margin} onChange={(e) => setMargin(e.target.value)} />
                </div>
                <div className="grid content-end gap-1"><span className="text-xs text-label-3">{__('Price')}</span><span className="text-lg tabular-nums">{dollars(value)}</span></div>
                <div className="grid content-end gap-1">
                    <span className="text-xs text-label-3">{__('Credits')}</span>
                    <span className="text-lg tabular-nums">{value === null || settings.per_usd === null ? '—' : number(value * settings.per_usd)}</span>
                </div>
            </div>
        </Card>
    );
}

function LineDialog({ line, settings, onClose, reload }) {
    const [cost, setCost] = useState(line.source === 'manual' ? String(line.cost_usd) : '');
    const [margin, setMargin] = useState(line.margin === null ? '' : String(line.margin));
    const [frozen, setFrozen] = useState(line.frozen);
    const [busy, setBusy] = useState(false);
    const effectiveCost = empty(cost) ? line.auto_cost_usd : Number(cost);
    const preview = effectiveCost === null || settings.per_usd === null ? null : priced(effectiveCost, empty(margin) ? settings.default_margin : Number(margin)) * settings.per_usd;

    const save = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            // The freeze last: it keeps the credits of the cost and margin just saved.
            await adminApi('PATCH', '/credit-rates', { key: line.key, cost_usd: empty(cost) ? null : Number(cost), margin: empty(margin) ? null : Number(margin), frozen: false });
            if (frozen) {
                await adminApi('PATCH', '/credit-rates', { key: line.key, frozen: true });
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
            <DialogContent title={line.label} description={`${line.key} · ${unitOf(line)}`}>
                <form className="grid gap-4" onSubmit={save}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="line-cost">{__('Cost ($) :unit', { unit: unitOf(line) })}</Label>
                        <NumberInput id="line-cost" min={0} step="any" value={cost} placeholder={line.auto_cost_usd === null ? __('Unknown') : String(line.auto_cost_usd)} onChange={(e) => setCost(e.target.value)} />
                        <p className="text-xs text-label-3">{line.auto_cost_usd === null ? __('No cost is known for this line: type the one of the provider.') : __('Empty, the line follows its automatic cost (:cost).', { cost: dollars(line.auto_cost_usd) })}</p>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="line-margin">{__('Margin (%)')}</Label>
                        <NumberInput id="line-margin" min={0} step="any" value={margin} placeholder={String(settings.default_margin)} onChange={(e) => setMargin(e.target.value)} />
                        <p className="text-xs text-label-3">{__('Empty, the default margin.')}</p>
                    </div>
                    <label className="flex cursor-pointer items-center gap-3 text-sm">
                        <Switch checked={frozen} onCheckedChange={setFrozen} disabled={preview === null && !line.frozen} />
                        <span>
                            {__('Frozen')}
                            <span className="block text-xs text-label-3">{__('The price in credits stays as it is, whatever the cost becomes.')}</span>
                        </span>
                    </label>
                    <p className="text-sm">{__('Credits :unit', { unit: unitOf(line) })} : <span className="font-medium tabular-nums">{number(frozen && line.frozen && empty(cost) && empty(margin) ? line.credits : preview, 4)}</span></p>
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

    return (
        <Card className="p-5">
            <h2 className="mb-1 font-medium">{__('Costs')}</h2>
            <p className="mb-4 text-sm text-label-3">{__('Every paid service, its real cost and its price in credits. The catalog of OpenRouter is read again every day.')}</p>
            {Object.entries(groups).map(([group, title]) => {
                const rows = lines.filter((line) => line.group === group);
                return rows.length === 0 ? null : (
                    <section key={group} className="mb-5 last:mb-0">
                        <h3 className="mb-2 text-xs font-medium uppercase tracking-wide text-label-3">{title}</h3>
                        <ul className="divide-y divide-stroke rounded-lg border border-stroke">
                            {rows.map((line) => {
                                const [source, variant] = sourceBadge(line);
                                return (
                                    <li key={line.key} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2.5 text-sm">
                                        <div className="min-w-[14rem] flex-1">
                                            <div className="font-medium">{line.label}</div>
                                            <div className="text-xs text-label-3">
                                                {unitOf(line)}
                                                {dayOf(line.checked_at) && ` · ${__('read on :date', { date: dayOf(line.checked_at) })}`}
                                            </div>
                                        </div>
                                        <Badge variant={variant}>{source}</Badge>
                                        <span className="w-28 text-right tabular-nums">{dollars(line.cost_usd)}</span>
                                        <span className="w-20 text-right tabular-nums text-label-2">{line.margin === null ? `${number(settings.default_margin)} %` : <strong>{number(line.margin)} %</strong>}</span>
                                        <span className="flex w-32 items-center justify-end gap-1 font-medium tabular-nums">
                                            {line.frozen && <Lock className="size-3.5 text-label-3" aria-label={__('Frozen')} />}
                                            {number(line.credits, 4)}
                                        </span>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => setOpen(line)} aria-label={__('Edit :name', { name: line.label })}><Pencil /></Button>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                );
            })}
            {open && <LineDialog line={open} settings={settings} onClose={() => setOpen(null)} reload={reload} />}
        </Card>
    );
}

function Plans({ plans }) {
    const cycles = billingCycleLabels();
    return (
        <Card className="p-5">
            <h2 className="mb-1 font-medium">{__('Plans in credits')}</h2>
            <p className="mb-4 text-sm text-label-3">{__('Max credits: what a month of the price buys at your rates (price ÷ francs per dollar × credits per dollar). Give less, the rest is your margin.')}</p>
            <ul className="divide-y divide-stroke rounded-lg border border-stroke">
                {plans.map((plan) => (
                    <li key={plan.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2.5 text-sm">
                        <div className="min-w-[12rem] flex-1">
                            <div className="font-medium">{plan.title}</div>
                            <div className="text-xs text-label-3">{cycles[plan.cycle] || plan.cycle} · {price(plan.price)}</div>
                        </div>
                        <span className="tabular-nums">{plan.cycle === 'one-time' ? __(':n credits in the pack', { n: number(plan.creator_credits, 0) }) : __(':n credits per Creator seat', { n: number(plan.creator_credits, 0) })}</span>
                        <span className="w-40 text-right font-medium tabular-nums">{__('max :n', { n: number(plan.max_credits, 0) })}</span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function Journal({ entries, lines }) {
    const label = (key) => (key === '*' ? __('Settings') : lines.find((line) => line.key === key)?.label || key);
    const fields = { cost_usd: __('Cost ($)'), margin: __('Margin (%)'), frozen_credits: __('Frozen credits'), per_usd: __('Credits per dollar'), default_margin: __('Default margin (%)'), fcfa_per_usd: __('Francs per dollar') };
    return (
        <Card className="p-5">
            <h2 className="mb-4 font-medium">{__('Journal of changes')}</h2>
            {entries.length === 0 ? <p className="text-sm text-label-3">{__('No change yet.')}</p> : (
                <ul className="grid gap-2 text-sm">
                    {entries.map((entry, i) => (
                        <li key={i} className="flex flex-wrap gap-x-3">
                            <span className="w-40 text-label-3 tabular-nums">{new Date(`${entry.created_at.replace(' ', 'T')}Z`).toLocaleString(lang(), { dateStyle: 'short', timeStyle: 'short' })}</span>
                            <span className="flex-1">{label(entry.line_key)} · {fields[entry.field] || entry.field} : {entry.before_value ?? '—'} → {entry.after_value ?? '—'}</span>
                            <span className="text-label-3">{entry.user || '—'}</span>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

export function Credits() {
    const { data, error, loading, reload } = useResource(() => adminApi('GET', '/credit-rates'));

    return (
        <>
            <PageHeader title={__('Costs and credits')} description={__('What each service costs the platform, the margin you take, and its price in credits for the companies.')} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <div className="grid gap-4">
                    <Settings key={JSON.stringify(data.settings)} settings={data.settings} reload={reload} />
                    <Calculator settings={data.settings} />
                    <Lines lines={data.lines} settings={data.settings} reload={reload} />
                    <Plans plans={data.plans} />
                    <Journal entries={data.journal} lines={data.lines} />
                </div>
            )}
        </>
    );
}
