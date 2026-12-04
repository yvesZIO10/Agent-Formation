import { forwardRef, useState } from 'react';
import * as LabelPrimitive from '@radix-ui/react-label';
import { Loader2, Minus, Plus, Search } from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';

const field = 'w-full rounded-md border border-separator bg-surface text-sm text-label-1 transition-colors duration-150 placeholder:text-label-4 hover:border-fill-4 focus-visible:border-label-3 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:border-destructive';

export const Input = forwardRef(({ className, ...props }, ref) => (
    <input ref={ref} className={cn(field, 'h-9 px-3', className)} {...props} />
));
Input.displayName = 'Input';

/**
 * The search field of the product, one grammar everywhere: the magnifier inside a field of the same height, corners
 * and border as any other (`Input`), and as the search with suggestions (ui/search-input.jsx). `size="sm"` in a dense
 * toolbar; `busy` turns the magnifier into a spinner; children sit inside the field, on the right (a clear button).
 */
export const SearchField = forwardRef(({ className, inputClassName, size = 'default', busy = false, children, ...props }, ref) => {
    const Icon = busy ? Loader2 : Search;
    return (
        <div className={cn('relative w-full', className)}>
            <Icon
                className={cn('pointer-events-none absolute top-1/2 size-4 -translate-y-1/2 text-label-3', size === 'sm' ? 'left-2.5' : 'left-3', busy && 'animate-spin')}
                aria-hidden
            />
            <Input ref={ref} type="search" className={cn(size === 'sm' ? 'h-8 pl-8' : 'pl-9', inputClassName)} {...props} />
            {children}
        </div>
    );
});
SearchField.displayName = 'SearchField';

/** A text area scrolls inside rounded corners: its line is a ring, and its scrollbar keeps clear of the corners (scroll-rounded). */
const area = 'w-full min-h-32 rounded-md bg-surface px-3 py-0.5 text-sm text-label-1 ring-1 ring-separator transition-shadow duration-150 placeholder:text-label-4 hover:ring-fill-4 focus-visible:ring-label-3 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:ring-destructive subtle-scroll scroll-rounded [--scroll-corner:0.375rem]';

export const Textarea = forwardRef(({ className, ...props }, ref) => (
    <textarea ref={ref} className={cn(area, className)} {...props} />
));
Textarea.displayName = 'Textarea';

export const Label = ({ className, ...props }) => (
    <LabelPrimitive.Root className={cn('text-sm font-medium leading-snug', className)} {...props} />
);

/**
 * A number, without the arrows of the browser (the founder, 15/11): our − and +, the arrows
 * of the keyboard, and only what a number is typed. The interface of Input: `onChange`
 * receives `{ target: { value, name } }`, the value a string, empty when nothing is typed.
 * Decimals only when `step` says so (« any » or 0.5…); − and + stay within `min` and `max`.
 */
export function NumberInput({ className, value, defaultValue, onChange, min, max, step, disabled, name, 'aria-invalid': invalid, ...props }) {
    const [own, setOwn] = useState(defaultValue ?? '');
    const current = String(value ?? own ?? '');
    const decimal = step === 'any' || (step != null && !Number.isInteger(Number(step)));
    const unit = step === 'any' || !Number(step) ? 1 : Number(step);
    const low = min === undefined || min === null || min === '' ? null : Number(min);
    const high = max === undefined || max === null || max === '' ? null : Number(max);
    const emit = (next) => {
        if (value === undefined) {
            setOwn(next);
        }
        onChange?.({ target: { value: next, name }, currentTarget: { value: next, name } });
    };
    const typed = (e) => {
        const raw = e.target.value.replace(',', '.');
        if (raw === '' || (decimal ? /^-?\d*\.?\d*$/ : /^-?\d*$/).test(raw)) {
            emit(raw);
        }
    };
    const n = current === '' || current === '-' ? null : Number(current);
    const bump = (direction) => {
        let next = n === null || Number.isNaN(n) ? (low ?? 0) : n + direction * unit;
        if (low !== null) next = Math.max(low, next);
        if (high !== null) next = Math.min(high, next);
        emit(String(Number(next.toFixed(6))));
    };
    const keys = (e) => {
        if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
            e.preventDefault();
            bump(e.key === 'ArrowUp' ? 1 : -1);
        }
    };
    const stepper = 'grid size-7 shrink-0 place-items-center rounded-sm text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 disabled:pointer-events-none disabled:opacity-40 [&_svg]:size-3.5';

    return (
        <div
            className={cn(
                'flex h-9 w-full min-w-0 items-center rounded-md border border-separator bg-surface pr-1 transition-colors duration-150 hover:border-fill-4 focus-within:border-label-3',
                invalid && 'border-destructive',
                disabled && 'cursor-not-allowed opacity-60',
                className,
            )}
        >
            <input
                type="text"
                inputMode={decimal ? 'decimal' : 'numeric'}
                autoComplete="off"
                name={name}
                value={current}
                onChange={typed}
                onKeyDown={keys}
                disabled={disabled}
                aria-invalid={invalid || undefined}
                // w-0: the box of the browser (20 characters) no longer widens the field beyond its column.
                className="h-full w-0 min-w-0 flex-1 bg-transparent px-3 text-sm tabular-nums text-label-1 placeholder:text-label-4 focus:outline-none disabled:cursor-not-allowed"
                {...props}
            />
            <button type="button" tabIndex={-1} className={stepper} aria-label={__('Decrease')} disabled={disabled || (low !== null && n !== null && n <= low)} onClick={() => bump(-1)}><Minus /></button>
            <button type="button" tabIndex={-1} className={stepper} aria-label={__('Increase')} disabled={disabled || (high !== null && n !== null && n >= high)} onClick={() => bump(1)}><Plus /></button>
        </div>
    );
}
