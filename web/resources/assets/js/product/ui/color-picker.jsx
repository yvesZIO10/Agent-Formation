import { useEffect, useRef, useState } from 'react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { badgeLink } from './misc';
import { Popover, PopoverContent, PopoverTrigger } from './popover';

const HEX = /^#[0-9a-f]{6}$/i;

/** The colours offered at once: the flame orange & ink of the brand, and calm tones that print well. */
const PRESETS = ['#fa5d19', '#111111', '#2563eb', '#7c3aed', '#db2777', '#dc2626', '#ca8a04', '#16a34a', '#0f766e', '#334155', '#57554f', '#ffffff'];

function hexToHsv(hex) {
    const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255);
    const max = Math.max(r, g, b);
    const d = max - Math.min(r, g, b);
    let h = 0;
    if (d) {
        h = max === r ? ((g - b) / d) % 6 : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
        h = (h * 60 + 360) % 360;
    }
    return { h, s: max ? d / max : 0, v: max };
}

function hsvToHex({ h, s, v }) {
    const f = (n) => {
        const k = (n + h / 60) % 6;
        return Math.round(255 * (v - v * s * Math.max(0, Math.min(k, 4 - k, 1))));
    };
    return `#${[f(5), f(3), f(1)].map((x) => x.toString(16).padStart(2, '0')).join('')}`;
}

const clamp = (x) => Math.min(1, Math.max(0, x));

/** A pointer dragged inside a box: its position as two fractions, while the button is down. */
function useDrag(onMove) {
    const box = useRef(null);
    const at = (e) => {
        const r = box.current.getBoundingClientRect();
        onMove(clamp((e.clientX - r.left) / r.width), clamp((e.clientY - r.top) / r.height));
    };
    return {
        ref: box,
        onPointerDown: (e) => { e.currentTarget.setPointerCapture(e.pointerId); at(e); },
        onPointerMove: (e) => { if (e.currentTarget.hasPointerCapture(e.pointerId)) at(e); },
    };
}

/**
 * A colour, on our own palette: no colour field of the browser (the founder, 15/11).
 * `value` is « #rrggbb » or empty; `onChange` receives the same. The square sets the
 * shade, the bar the hue; the arrows of the keyboard move both; the code can be typed.
 */
export function ColorPicker({ value, onChange, placeholder, clearable = false, className, id, 'aria-label': label }) {
    const valid = HEX.test(value || '');
    return (
        <Popover>
            <PopoverTrigger
                id={id}
                type="button"
                aria-label={label}
                className={cn(
                    'hit flex h-9 items-center gap-2 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] pl-1.5 pr-3 text-sm transition-colors hover:border-[var(--ds-text-primary)]/26 focus:outline-none focus-visible:border-[var(--ds-text-muted)] data-[state=open]:border-[var(--ds-text-muted)]',
                    className,
                )}
            >
                <span
                    className={cn('size-6 shrink-0 rounded-sm ring-1 ring-inset ring-black/10', !valid && 'bg-[repeating-conic-gradient(var(--ds-fill-nav-active)_0_25%,transparent_0_50%)] bg-[length:8px_8px]')}
                    style={valid ? { background: value } : undefined}
                    aria-hidden
                />
                <span className={cn('font-mono uppercase', !valid && 'normal-case font-sans text-[var(--ds-text-muted)]/72')}>{valid ? value : (placeholder ?? __('Choose a colour'))}</span>
            </PopoverTrigger>
            <PopoverContent className="w-64">
                <Palette value={valid ? value : (HEX.test(placeholder || '') ? placeholder : '#fa5d19')} onChange={onChange} onClear={clearable && valid ? () => onChange('') : null} />
            </PopoverContent>
        </Popover>
    );
}

function Palette({ value, onChange, onClear }) {
    const [hsv, setHsv] = useState(() => hexToHsv(value));
    const [typed, setTyped] = useState(value);
    // A colour from outside (a preset, the code typed): the square and the bar follow it, the hue kept when grey.
    useEffect(() => {
        if (value.toLowerCase() !== hsvToHex(hsv)) {
            const next = hexToHsv(value);
            setHsv((now) => ({ ...next, h: next.s === 0 ? now.h : next.h }));
        }
        setTyped(value);
    }, [value]); // eslint-disable-line react-hooks/exhaustive-deps

    const set = (next) => {
        setHsv(next);
        onChange(hsvToHex(next));
    };
    const square = useDrag((x, y) => set({ ...hsv, s: x, v: 1 - y }));
    const bar = useDrag((x) => set({ ...hsv, h: Math.min(359.9, x * 360) }));
    const squareKeys = (e) => {
        const d = e.shiftKey ? 0.1 : 0.02;
        const moves = { ArrowLeft: [-d, 0], ArrowRight: [d, 0], ArrowUp: [0, d], ArrowDown: [0, -d] }[e.key];
        if (moves) {
            e.preventDefault();
            set({ ...hsv, s: clamp(hsv.s + moves[0]), v: clamp(hsv.v + moves[1]) });
        }
    };
    const barKeys = (e) => {
        const d = (e.shiftKey ? 30 : 5) * ({ ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[e.key] ?? 0);
        if (d) {
            e.preventDefault();
            set({ ...hsv, h: (hsv.h + d + 360) % 360 });
        }
    };
    const thumb = 'pointer-events-none absolute size-4 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white ring-1 ring-black/30';

    return (
        <div className="grid gap-3" data-testid="palette">
            <div
                {...square}
                role="slider"
                tabIndex={0}
                aria-label={__('Shade')}
                aria-valuetext={value}
                onKeyDown={squareKeys}
                className="relative h-36 cursor-crosshair touch-none rounded-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                style={{ background: `linear-gradient(to top, #000, transparent), linear-gradient(to right, #fff, hsl(${hsv.h} 100% 50%))` }}
            >
                <span className={thumb} style={{ left: `${hsv.s * 100}%`, top: `${(1 - hsv.v) * 100}%`, background: value }} />
            </div>
            <div
                {...bar}
                role="slider"
                tabIndex={0}
                aria-label={__('Hue')}
                aria-valuemin={0}
                aria-valuemax={360}
                aria-valuenow={Math.round(hsv.h)}
                onKeyDown={barKeys}
                className="relative h-3 cursor-pointer touch-none rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                style={{ background: 'linear-gradient(to right, #f00, #ff0, #0f0, #0ff, #00f, #f0f, #f00)' }}
            >
                <span className={thumb} style={{ left: `${(hsv.h / 360) * 100}%`, top: '50%', background: `hsl(${hsv.h} 100% 50%)` }} />
            </div>
            <div className="grid grid-cols-6 gap-1.5">
                {PRESETS.map((hex) => (
                    <button
                        key={hex}
                        type="button"
                        aria-label={hex}
                        aria-pressed={hex === value.toLowerCase()}
                        onClick={() => onChange(hex)}
                        className={cn('hit h-7 rounded-sm ring-1 ring-inset ring-black/10 transition-transform duration-150 hover:scale-105 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]', hex === value.toLowerCase() && 'outline-2 outline-offset-2 outline-[var(--ds-brand)]')}
                        style={{ background: hex }}
                    />
                ))}
            </div>
            <div className="flex items-center gap-2">
                <input
                    aria-label={__('Colour code')}
                    value={typed}
                    maxLength={7}
                    spellCheck={false}
                    onChange={(e) => {
                        const next = e.target.value.startsWith('#') ? e.target.value : `#${e.target.value}`;
                        setTyped(next);
                        if (HEX.test(next)) {
                            onChange(next.toLowerCase());
                        }
                    }}
                    className={cn('h-8 min-w-0 flex-1 rounded-md border bg-[var(--ds-surface-1)] px-2 font-mono text-sm uppercase focus:outline-none', HEX.test(typed) ? 'border-[var(--ds-border-strong)] focus:border-[var(--ds-text-muted)]' : 'border-[var(--ds-danger)]')}
                />
                {onClear && <button type="button" className={badgeLink} onClick={onClear}>{__('Clear')}</button>}
            </div>
        </div>
    );
}
