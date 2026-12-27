import { forwardRef, useState } from 'react';
import * as LabelPrimitive from '@radix-ui/react-label';
import { IconLoader2, IconMinus, IconPlus, IconSearch } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib/ui.js';

const field = 'w-full rounded-[var(--ds-radius-base)] border border-[var(--ds-border)] bg-[var(--ds-surface-2)] text-sm text-[var(--ds-text-primary)] transition-colors duration-[var(--ds-dur-hover)] placeholder:text-[var(--ds-text-muted)] hover:border-[var(--ds-border-strong)] focus-visible:border-[var(--ds-border-strong)] focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-[var(--ds-danger)]';

// A number always goes through our own field: the arrows of the browser never show, whoever asks for it.
export const Input = forwardRef(({ className, type, ...props }, ref) => (type === 'number'
    ? <NumberInput className={className} {...props} />
    : <input ref={ref} type={type} className={cn(field, 'h-9 px-3', className)} {...props} />
));
Input.displayName = 'Input';

export const SearchField = forwardRef(({ className, inputClassName, size = 'default', busy = false, children, ...props }, ref) => {
    const Icon = busy ? IconLoader2 : IconSearch;
    return (
        <div className={cn('relative w-full', className)}>
            <Icon
                size={15}
                stroke={1.5}
                className={cn(
                    'pointer-events-none absolute top-1/2 -translate-y-1/2 text-[var(--ds-text-muted)]',
                    size === 'sm' ? 'left-2.5' : 'left-3',
                    busy && 'animate-spin',
                )}
                aria-hidden="true"
            />
            <Input
                ref={ref}
                type="search"
                className={cn(
                    'rounded-[var(--ds-radius-tile)]',
                    size === 'sm' ? 'h-8 pl-8' : 'h-9 pl-9',
                    inputClassName,
                )}
                {...props}
            />
            {children}
        </div>
    );
});
SearchField.displayName = 'SearchField';

const area = 'w-full min-h-32 rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-2)] px-3 py-1 text-sm text-[var(--ds-text-primary)] ring-1 ring-[var(--ds-border)] transition-shadow duration-[var(--ds-dur-hover)] placeholder:text-[var(--ds-text-muted)] hover:ring-[var(--ds-border-strong)] focus-visible:ring-[var(--ds-border-strong)] focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:ring-[var(--ds-danger)] subtle-scroll scroll-rounded [--scroll-corner:0.375rem]';

export const Textarea = forwardRef(({ className, ...props }, ref) => (
    <textarea ref={ref} className={cn(area, className)} {...props} />
));
Textarea.displayName = 'Textarea';

export const Label = ({ className, ...props }) => (
    <LabelPrimitive.Root className={cn('text-sm font-medium leading-snug text-[var(--ds-text-primary)]', className)} {...props} />
);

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
    const stepper = 'hit grid size-7 shrink-0 place-items-center rounded-[var(--ds-radius-xs)] text-[var(--ds-text-secondary)] transition-colors duration-[var(--ds-dur-hover)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:pointer-events-none disabled:opacity-40';

    return (
        <div
            className={cn(
                'flex h-9 w-full min-w-0 items-center rounded-[var(--ds-radius-base)] border border-[var(--ds-border)] bg-[var(--ds-surface-2)] pr-1 transition-colors duration-[var(--ds-dur-hover)] hover:border-[var(--ds-border-strong)] focus-within:border-[var(--ds-border-strong)]',
                invalid && 'border-[var(--ds-danger)]',
                disabled && 'cursor-not-allowed opacity-50',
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
                className="h-full w-0 min-w-0 flex-1 bg-transparent px-3 text-sm tabular-nums text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none disabled:cursor-not-allowed"
                {...props}
            />
            <button type="button" tabIndex={-1} className={stepper} aria-label={__('Decrease')} disabled={disabled || (low !== null && n !== null && n <= low)} onClick={() => bump(-1)}>
                <IconMinus size={14} stroke={1.5} aria-hidden="true" />
            </button>
            <button type="button" tabIndex={-1} className={stepper} aria-label={__('Increase')} disabled={disabled || (high !== null && n !== null && n >= high)} onClick={() => bump(1)}>
                <IconPlus size={14} stroke={1.5} aria-hidden="true" />
            </button>
        </div>
    );
}

/** A position on a line. The range field of the browser, wearing our colours (`.ds-slider`). */
export const Slider = ({ className, value, min = 0, max = 100, ...props }) => (
    <input
        type="range"
        min={min}
        max={max}
        value={value}
        className={cn('ds-slider', className)}
        style={{ '--ds-slider-at': `${((Number(value) - min) / (max - min || 1)) * 100}%` }}
        {...props}
    />
);
