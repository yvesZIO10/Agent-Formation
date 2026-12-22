import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Switch } from '../ui/switch';

const BEFORE = [7, 3, 2, 1, 0];
const AFTER = [1, 3, 7, 14];
const FIELDS = ['{prénom}', '{formation}', '{échéance}'];

function dayLabel(moment, days) {
    if (moment === 'before') {
        return days === 0 ? __('On the due date') : days === 1 ? __('1 day before') : __(':n days before', { n: days });
    }
    return days === 1 ? __('1 day late') : __(':n days late', { n: days });
}

/** Days to choose, several at once: each one pressed or not. */
function Days({ moment, options, value, onChange }) {
    const all = [...new Set([...options, ...value])].sort((a, b) => (moment === 'before' ? b - a : a - b));
    return (
        <div className="flex flex-wrap gap-2" role="group" aria-label={moment === 'before' ? __('Before the due date') : __('When late')}>
            {all.map((day) => {
                const on = value.includes(day);
                return (
                    <button
                        key={day}
                        type="button"
                        aria-pressed={on}
                        disabled={!on && value.length >= 5}
                        onClick={() => onChange(on ? value.filter((d) => d !== day) : [...value, day])}
                        className={cn(
                            'hit h-8 rounded-full border px-3 text-sm transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-50',
                            on ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 font-medium text-[var(--ds-text-primary)]' : 'border-[var(--ds-border)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                        )}
                    >
                        {dayLabel(moment, day)}
                    </button>
                );
            })}
        </div>
    );
}

/** The e-mail as the learner reads it, the fields filled with an example. */
function Preview({ moment, subject, body }) {
    const due = new Date(Date.now() + (moment === 'before' ? 3 : -2) * 86400000).toLocaleDateString('fr-FR');
    const fill = (text) => FIELDS.reduce((t, f, i) => t.replaceAll(f, ['Awa', __('Getting started with Word'), due][i]), String(text ?? ''));
    return (
        <div className="grid content-start gap-3 self-start rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] p-4 lg:sticky lg:top-4" data-testid="reminder-preview">
            <p className="text-xs text-[var(--ds-text-muted)]">{__('Preview, with an example')}</p>
            <div className="grid gap-3 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-4">
                <p className="text-sm"><span className="text-[var(--ds-text-muted)]">{__('Subject:')}</span> <span className="font-medium">{fill(subject)}</span></p>
                <p className="whitespace-pre-line break-words text-sm text-[var(--ds-text-secondary)]">{fill(body)}</p>
                <span className="justify-self-start rounded-[var(--ds-radius-base)] bg-[var(--ds-brand)] px-3 py-1.5 text-sm font-medium text-[var(--ds-on-brand)]">{__('Open the course')}</span>
            </div>
        </div>
    );
}

/** The history: each reminder sent, the latest first. */
function History({ rows }) {
    if (rows.length === 0) {
        return <p className="text-sm text-[var(--ds-text-muted)]">{__('No reminder sent yet.')}</p>;
    }
    return (
        <ul className="grid divide-y divide-[var(--ds-border-divider)] rounded-lg border border-[var(--ds-border)]" data-testid="reminder-history">
            {rows.map((row) => (
                <li key={row.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2.5 text-sm">
                    <span className="w-full text-xs text-[var(--ds-text-muted)] sm:w-36">{new Date(row.sent_at * 1000).toLocaleString(document.documentElement.lang, { dateStyle: 'medium', timeStyle: 'short' })}</span>
                    <span className="min-w-0 basis-full truncate sm:basis-auto sm:flex-1">
                        <span className="font-medium">{row.name}</span>
                        <span className="text-[var(--ds-text-muted)]"> · {row.title}</span>
                    </span>
                    <Badge variant="outline">{dayLabel(row.moment, row.days)}</Badge>
                    {row.failed ? <Badge variant="destructive">{__('Not sent')}</Badge> : <Badge variant="success">{__('Sent')}</Badge>}
                </li>
            ))}
        </ul>
    );
}

/**
 * The reminders of the company (lot 6, palier 4, PR 4): for mandatory assignments not finished, the days
 * before the due date and after it while late, the two e-mails with their fields, and what was sent.
 */
export function Reminders({ company }) {
    const path = `/api/workspaces/${company.id}/reminders`;
    const [data, setData] = useState(null);
    const [rule, setRule] = useState(null);
    const [moment, setMoment] = useState('before');
    const [busy, setBusy] = useState(false);
    const focused = useRef(null);
    useEffect(() => {
        api('GET', path).then((r) => {
            setData(r?.data ?? null);
            setRule(r?.data?.rule ?? null);
        }).catch(() => {});
    }, [path]);
    if (!rule) {
        return null;
    }
    const set = (patch) => setRule((r) => ({ ...r, ...patch }));
    const subjectKey = `subject_${moment}`;
    const bodyKey = `body_${moment}`;
    const insert = (field) => {
        const el = focused.current;
        const key = el?.name === subjectKey ? subjectKey : bodyKey;
        const text = String(rule[key] ?? '');
        const at = el?.name === key ? el.selectionStart ?? text.length : text.length;
        const end = el?.name === key ? el.selectionEnd ?? at : at;
        set({ [key]: text.slice(0, at) + field + text.slice(end) });
        requestAnimationFrame(() => {
            const target = document.querySelector(`[data-testid="reminders"] [name="${key}"]`);
            target?.focus();
            target?.setSelectionRange(at + field.length, at + field.length);
        });
    };
    const save = async () => {
        setBusy(true);
        try {
            const r = await api('PUT', path, rule);
            setData(r.data);
            setRule(r.data.rule);
            toast.success(__('Reminders saved.'));
        } catch (e) {
            toast.error(e?.data?.message || __('The reminders could not be saved.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Card className="p-5 sm:p-6" data-testid="reminders">
            <div className="flex items-start justify-between gap-4">
                <div>
                    <h2 className="text-lg font-semibold">{__('Reminders')}</h2>
                    <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{__('An e-mail to whoever has not finished a mandatory course or path, on the days you choose, in the morning.')}</p>
                </div>
                <Switch checked={rule.enabled} onCheckedChange={(enabled) => set({ enabled })} aria-label={__('Send the reminders')} className="mt-1" />
            </div>
            <div className={cn('mt-5 grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]', !rule.enabled && 'opacity-60')}>
                <div className="grid content-start gap-5">
                    <div className="grid gap-2">
                        <Label>{__('Before the due date')}</Label>
                        <Days moment="before" options={BEFORE} value={Array.isArray(rule.days_before) ? rule.days_before : []} onChange={(days_before) => set({ days_before })} />
                    </div>
                    <div className="grid gap-2">
                        <Label>{__('When late')}</Label>
                        <Days moment="after" options={AFTER} value={Array.isArray(rule.days_after) ? rule.days_after : []} onChange={(days_after) => set({ days_after })} />
                    </div>
                    <div className="grid gap-3">
                        <div className="inline-flex h-9 items-center justify-self-start rounded-full bg-[var(--ds-fill-ghost-hover)] p-0.5 text-sm" role="group" aria-label={__('E-mail')}>
                            {[['before', __('E-mail before')], ['after', __('E-mail when late')]].map(([key, text]) => (
                                <button
                                    key={key}
                                    type="button"
                                    aria-pressed={moment === key}
                                    onClick={() => setMoment(key)}
                                    className={moment === key ? 'hit h-8 rounded-full bg-[var(--ds-surface-1)] px-3.5 font-medium text-[var(--ds-text-primary)]' : 'h-8 rounded-full px-3.5 text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]'}
                                >
                                    {text}
                                </button>
                            ))}
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor={subjectKey}>{__('Subject')}</Label>
                            <Input id={subjectKey} name={subjectKey} value={rule[subjectKey] ?? ''} maxLength={200} onFocus={(e) => { focused.current = e.target; }} onChange={(e) => set({ [subjectKey]: e.target.value })} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor={bodyKey}>{__('Text')}</Label>
                            <Textarea id={bodyKey} name={bodyKey} value={rule[bodyKey] ?? ''} rows={7} maxLength={5000} onFocus={(e) => { focused.current = e.target; }} onChange={(e) => set({ [bodyKey]: e.target.value })} />
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs text-[var(--ds-text-muted)]">{__('Insert:')}</span>
                            {FIELDS.map((field) => (
                                <button key={field} type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => insert(field)} className="hit h-7 rounded-full border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 font-mono text-xs text-[var(--ds-text-primary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)]">
                                    {field}
                                </button>
                            ))}
                            <Button variant="ghost" size="sm" className="ml-auto" onClick={() => set({ [subjectKey]: data?.defaults?.[subjectKey] ?? '', [bodyKey]: data?.defaults?.[bodyKey] ?? '' })}>
                                {__('Provided text')}
                            </Button>
                        </div>
                    </div>
                    <Button busy={busy} onClick={save} className="justify-self-start">{__('Save the reminders')}</Button>
                </div>
                <Preview moment={moment} subject={rule[subjectKey]} body={rule[bodyKey]} />
            </div>
            <div className="mt-8 grid gap-3">
                <h3 className="text-base font-semibold">{__('History of the sends')}</h3>
                <History rows={Array.isArray(data?.history) ? data.history : []} />
            </div>
        </Card>
    );
}
