import { useEffect, useRef, useState } from 'react';
import { IconCalendarEvent as CalendarDays, IconChevronLeft as ChevronLeft, IconChevronRight as ChevronRight, IconClock as Clock } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from './button';
import { IconButton } from './icon-button';
import { badgeLink } from './misc';
import { Popover, PopoverContent, PopoverTrigger } from './popover';
import { Select } from './select';

/** « 2026-11-20 » and back, in the local day: never a time zone in between. */
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const parse = (day) => {
    const [y, m, d] = (day || '').split('-').map(Number);
    return y && m && d ? new Date(y, m - 1, d) : null;
};
const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
const lang = () => document.documentElement.lang || 'fr';
const capital = (text) => text.charAt(0).toUpperCase() + text.slice(1);
const pad2 = (n) => String(n).padStart(2, '0');

const HOURS = Array.from({ length: 24 }, (_, h) => ({ value: pad2(h), label: `${pad2(h)} h` }));
const MINUTE_STEPS = ['00', '15', '30', '45'];

function splitDateTime(raw, fallbackTime = '10:00') {
    const [defH = '10', defM = '00'] = String(fallbackTime || '10:00').split(':');
    const clean = String(raw || '').trim();
    if (!clean) {
        return { day: '', hour: pad2(Number(defH) || 0), minute: pad2(Number(defM) || 0) };
    }
    const [datePart = '', timePart = ''] = clean.split(/[T ]/);
    const [h, m] = timePart.split(':');
    const validH = h !== undefined && h !== '' && !Number.isNaN(Number(h)) ? pad2(Math.min(23, Math.max(0, Number(h)))) : pad2(Number(defH) || 0);
    const validM = m !== undefined && m !== '' && !Number.isNaN(Number(m)) ? pad2(Math.min(59, Math.max(0, Number(m)))) : pad2(Number(defM) || 0);
    return { day: parse(datePart) ? datePart : '', hour: validH, minute: validM };
}

/** The day as it is read: « 20 novembre 2026 ». */
export const longDay = (day) => {
    const d = parse(day);
    return d ? d.toLocaleDateString(lang(), { dateStyle: 'long' }) : '';
};

/** Date & local time as it is read: « 20 nov. 2026 · 14:00 ». */
export const longDateTime = (value) => {
    const { day, hour, minute } = splitDateTime(value);
    const d = parse(day);
    if (!d) {
        return '';
    }
    const label = d.toLocaleDateString(lang(), { dateStyle: 'medium' });
    return `${label} · ${hour}:${minute}`;
};

/**
 * A day to choose, on our own calendar: no date field of the browser (the founder, 15/11).
 * In a form, the day leaves under `name` as « YYYY-MM-DD », or empty. Controlled by
 * `value`/`onChange`, or left to itself from `defaultValue`. `min`/`max` close the days
 * outside; the arrows of the keyboard move a day or a week, Page Up/Down a month.
 */
export function DatePicker({ id, name, value, defaultValue = '', onChange, min, max, placeholder, clearable = true, className, 'aria-invalid': invalid, 'aria-label': label }) {
    const [own, setOwn] = useState(defaultValue);
    const day = value ?? own;
    const [open, setOpen] = useState(false);
    const choose = (next) => {
        if (value === undefined) {
            setOwn(next);
        }
        onChange?.(next);
    };

    return (
        <div className={cn('w-full min-w-0', className)}>
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger
                    id={id}
                    type="button"
                    aria-label={label}
                    aria-invalid={invalid || undefined}
                    className="hit flex h-9 w-full min-w-0 max-w-full items-center justify-between gap-2 overflow-hidden rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-left text-sm transition-colors hover:border-[var(--ds-text-primary)]/26 focus:outline-none focus-visible:border-[var(--ds-text-muted)] aria-invalid:border-[var(--ds-danger)] data-[state=open]:border-[var(--ds-text-muted)]"
                >
                    <span className={cn('min-w-0 flex-1 truncate', !day && 'text-[var(--ds-text-muted)]/72')}>{day ? longDay(day) : (placeholder ?? __('Choose a date'))}</span>
                    <CalendarDays className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                </PopoverTrigger>
                {name && <input type="hidden" name={name} value={day} />}
                <PopoverContent
                    className="w-[19rem]"
                    // Opened, the focus lands on the chosen day (or today): the arrows move from there.
                    onOpenAutoFocus={(e) => { e.preventDefault(); e.currentTarget.querySelector('[data-day][tabindex="0"]')?.focus(); }}
                >
                    <Calendar
                        day={day}
                        min={min}
                        max={max}
                        onPick={(next) => { choose(next); setOpen(false); }}
                        onClear={clearable && day ? () => { choose(''); setOpen(false); } : null}
                    />
                </PopoverContent>
            </Popover>
        </div>
    );
}

/**
 * Date + local time picker built on the exact same Calendar & Select primitives (no native
 * browser datetime-local input). Controlled or uncontrolled; emits « YYYY-MM-DDTHH:MM » or « ».
 */
export function DateTimePicker({
    id,
    name,
    value,
    defaultValue = '',
    onChange,
    min,
    max,
    placeholder,
    clearable = true,
    defaultTime = '10:00',
    className,
    'aria-invalid': invalid,
    'aria-label': label,
}) {
    const [own, setOwn] = useState(defaultValue);
    const current = value ?? own;
    const [open, setOpen] = useState(false);
    const { day, hour, minute } = splitDateTime(current, defaultTime);
    const today = iso(new Date());

    const choose = (next) => {
        if (value === undefined) {
            setOwn(next);
        }
        onChange?.(next);
    };

    const minutes = MINUTE_STEPS.includes(minute)
        ? MINUTE_STEPS
        : [...MINUTE_STEPS, minute].sort();
    const minuteOptions = minutes.map((m) => ({ value: m, label: m }));

    return (
        <div className={cn('w-full min-w-0', className)}>
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger
                    id={id}
                    type="button"
                    aria-label={label}
                    aria-invalid={invalid || undefined}
                    className="hit flex h-9 w-full min-w-0 max-w-full items-center justify-between gap-2 overflow-hidden rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-left text-sm transition-colors hover:border-[var(--ds-text-primary)]/26 focus:outline-none focus-visible:border-[var(--ds-text-muted)] aria-invalid:border-[var(--ds-danger)] data-[state=open]:border-[var(--ds-text-muted)]"
                >
                    <span className={cn('min-w-0 flex-1 truncate tabular-nums', !day && 'text-[var(--ds-text-muted)]/72')}>
                        {day ? longDateTime(`${day}T${hour}:${minute}`) : (placeholder ?? __('Choose a date and time'))}
                    </span>
                    <CalendarDays className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                </PopoverTrigger>
                {name && <input type="hidden" name={name} value={current} />}
                <PopoverContent
                    className="w-[19.5rem]"
                    onOpenAutoFocus={(e) => { e.preventDefault(); e.currentTarget.querySelector('[data-day][tabindex="0"]')?.focus(); }}
                >
                    <Calendar
                        day={day}
                        min={min}
                        max={max}
                        onPick={(nextDay) => choose(`${nextDay}T${hour}:${minute}`)}
                        onClear={null}
                        hideFooter
                    />
                    <div className="mt-3 flex items-center gap-2 border-t border-[var(--ds-border-divider)] pt-3">
                        <Clock className="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                        <span className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Time')}</span>
                        <div className="ml-auto flex items-center gap-1.5">
                            <Select
                                aria-label={__('Hour')}
                                className="w-[5.25rem]"
                                value={hour}
                                onValueChange={(nextH) => choose(`${day || today}T${nextH}:${minute}`)}
                                options={HOURS}
                            />
                            <span className="text-sm text-[var(--ds-text-muted)]" aria-hidden>:</span>
                            <Select
                                aria-label={__('Minutes')}
                                className="w-[4.5rem]"
                                value={minute}
                                onValueChange={(nextM) => choose(`${day || today}T${hour}:${nextM}`)}
                                options={minuteOptions}
                            />
                        </div>
                    </div>
                    <div className="mt-3 flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-3">
                        <div className="flex items-center gap-3">
                            {clearable && day && (
                                <button type="button" className={badgeLink} onClick={() => { choose(''); setOpen(false); }}>
                                    {__('Clear')}
                                </button>
                            )}
                            <button
                                type="button"
                                className={badgeLink}
                                disabled={(min && today < min) || (max && today > max)}
                                onClick={() => choose(`${today}T${hour}:${minute}`)}
                            >
                                {__('Today')}
                            </button>
                        </div>
                        <Button type="button" size="sm" variant="outline" onClick={() => setOpen(false)}>
                            {__('Done')}
                        </Button>
                    </div>
                </PopoverContent>
            </Popover>
        </div>
    );
}

/** A time of the day, « HH:MM », with the same two lists as the date and time picker. */
export function TimeInput({ id, value, onChange, 'aria-label': label }) {
    const { hour, minute } = splitDateTime(`2000-01-01T${value || '10:00'}`);
    const minutes = MINUTE_STEPS.includes(minute) ? MINUTE_STEPS : [...MINUTE_STEPS, minute].sort();
    return (
        <div role="group" aria-label={label} className="flex items-center gap-1.5">
            <Select id={id} aria-label={__('Hour')} className="min-w-0 flex-1" value={hour} onValueChange={(h) => onChange(`${h}:${minute}`)} options={HOURS} />
            <span className="text-sm text-[var(--ds-text-muted)]" aria-hidden>:</span>
            <Select aria-label={__('Minutes')} className="min-w-0 flex-1" value={minute} onValueChange={(m) => onChange(`${hour}:${m}`)} options={minutes.map((m) => ({ value: m, label: m }))} />
        </div>
    );
}

function Calendar({ day, min, max, onPick, onClear, hideFooter = false }) {
    const today = iso(new Date());
    const start = parse(day) ?? parse(min && min > today ? min : today);
    const [month, setMonth] = useState(new Date(start.getFullYear(), start.getMonth(), 1));
    const [focused, setFocused] = useState(iso(start));
    const grid = useRef(null);
    const moved = useRef(false);

    // The focus follows the day the keyboard moves to; at the opening, the bubble puts it on the chosen one.
    useEffect(() => {
        if (moved.current) {
            grid.current?.querySelector(`[data-day="${focused}"]`)?.focus();
        }
    }, [focused, month]);

    const closed = (d) => (min && d < min) || (max && d > max);
    const move = (to) => {
        moved.current = true;
        const next = iso(to);
        setFocused(next);
        if (to.getMonth() !== month.getMonth() || to.getFullYear() !== month.getFullYear()) {
            setMonth(new Date(to.getFullYear(), to.getMonth(), 1));
        }
    };
    const shiftMonth = (n) => {
        moved.current = true;
        const target = new Date(month.getFullYear(), month.getMonth() + n, 1);
        setMonth(target);
        const f = parse(focused);
        const last = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();
        setFocused(iso(new Date(target.getFullYear(), target.getMonth(), Math.min(f.getDate(), last))));
    };
    const keys = (e) => {
        const f = parse(focused);
        const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
        if (step) {
            e.preventDefault();
            move(addDays(f, step));
        } else if (e.key === 'PageUp' || e.key === 'PageDown') {
            e.preventDefault();
            shiftMonth(e.key === 'PageUp' ? -1 : 1);
        }
    };

    // Six weeks from the Monday before the 1st: the grid never jumps in height.
    const first = addDays(month, -((month.getDay() + 6) % 7));
    const days = Array.from({ length: 42 }, (_, i) => addDays(first, i));
    const weekdays = Array.from({ length: 7 }, (_, i) => new Date(2024, 0, 1 + i).toLocaleDateString(lang(), { weekday: 'short' }).replace('.', ''));
    const title = capital(month.toLocaleDateString(lang(), { month: 'long', year: 'numeric' }));

    return (
        <div className="grid gap-3" data-testid="calendar">
            <div className="flex items-center justify-between">
                <IconButton size="sm" label={__('Previous month')} tooltip="top" onClick={() => shiftMonth(-1)}><ChevronLeft /></IconButton>
                <p className="text-sm font-semibold" aria-live="polite">{title}</p>
                <IconButton size="sm" label={__('Next month')} tooltip="top" onClick={() => shiftMonth(1)}><ChevronRight /></IconButton>
            </div>
            <div role="grid" aria-label={title} ref={grid} onKeyDown={keys} className="grid grid-cols-7 gap-0.5 text-center">
                {weekdays.map((w) => <span key={w} role="columnheader" className="pb-1 text-xs font-medium text-[var(--ds-text-muted)]">{w}</span>)}
                {days.map((d) => {
                    const value = iso(d);
                    const out = d.getMonth() !== month.getMonth();
                    const shut = closed(value);
                    const chosen = value === day;
                    return (
                        <button
                            key={value}
                            type="button"
                            role="gridcell"
                            data-day={value}
                            tabIndex={value === focused ? 0 : -1}
                            disabled={shut}
                            aria-selected={chosen}
                            aria-label={longDay(value)}
                            onClick={() => onPick(value)}
                            onFocus={() => setFocused(value)}
                            className={cn(
                                'mx-auto grid hit size-9 place-items-center rounded-md text-sm tabular-nums transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]',
                                chosen ? 'bg-[var(--ds-brand)] font-semibold text-[var(--ds-on-brand)]' : 'hover:bg-[var(--ds-fill-ghost-hover)]',
                                !chosen && value === today && 'font-semibold ring-1 ring-[var(--ds-border)]',
                                !chosen && out && 'text-[var(--ds-text-muted)]/72',
                                shut && 'cursor-not-allowed opacity-35 hover:bg-transparent',
                            )}
                        >
                            {d.getDate()}
                        </button>
                    );
                })}
            </div>
            {!hideFooter && (
                <div className="flex items-center justify-between gap-2">
                    {onClear ? <button type="button" className={badgeLink} onClick={onClear}>{__('Clear')}</button> : <span />}
                    <button type="button" className={badgeLink} disabled={closed(today)} onClick={() => onPick(today)}>{__('Today')}</button>
                </div>
            )}
        </div>
    );
}
