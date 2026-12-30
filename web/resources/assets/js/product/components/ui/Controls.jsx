import { forwardRef } from 'react';
import { Slot } from '@radix-ui/react-slot';
import { IconLoader2, IconSearch, IconX } from '@tabler/icons-react';
import { cva } from 'class-variance-authority';
import { cn } from '../../lib/ui.js';
import { Tooltip } from '../../ui/tooltip';
import { Icon, TaskLinkBubbleIcon } from './Icon';

export const buttonVariants = cva(
    'hit inline-flex shrink-0 items-center justify-center gap-1.5 whitespace-nowrap font-medium transition-[background-color,color,border-color,opacity] duration-[var(--ds-dur-hover)] disabled:pointer-events-none disabled:opacity-45 [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                primary: 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] hover:bg-[var(--ds-fill-primary-hover)]',
                default: 'bg-[var(--ds-fill-primary)] text-[var(--ds-text-on-primary)] hover:bg-[var(--ds-fill-primary-hover)]',
                brand: 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)] hover:bg-[var(--ds-brand-emphasized)]',
                secondary: 'bg-[var(--ds-fill-secondary)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-secondary-hover)]',
                outline: 'border border-[var(--ds-border)] bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                ghost: 'bg-transparent text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                danger: 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)] hover:bg-[var(--ds-danger)] hover:text-[var(--ds-on-brand)]',
                destructive: 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)] hover:bg-[var(--ds-danger)] hover:text-[var(--ds-on-brand)]',
                link: 'bg-transparent text-[var(--ds-accent)] underline underline-offset-4 decoration-[color-mix(in_srgb,var(--ds-accent)_65%,transparent)] hover:decoration-[var(--ds-accent)]',
            },
            size: {
                xs: 'h-6 px-2.5 text-[12.5px] rounded-md [&_svg]:size-3.5',
                sm: 'h-7 px-3 text-[13px] rounded-md [&_svg]:size-3.5',
                md: 'h-7 px-3 text-[13.5px] rounded-md [&_svg]:size-[15px]',
                default: 'h-[34px] px-3.5 text-[13.5px] rounded-md [&_svg]:size-4',
                lg: 'h-[34px] px-4 text-[13.5px] rounded-md [&_svg]:size-4',
                icon: 'size-8 rounded-md [&_svg]:size-4',
                'icon-sm': 'size-7 rounded-md [&_svg]:size-4',
                'icon-xs': 'size-6 rounded-md [&_svg]:size-3.5',
            },
            pill: {
                true: '!rounded-full',
                false: '',
            },
        },
        defaultVariants: {
            variant: 'primary',
            size: 'default',
            pill: false,
        },
    },
);

export const Button = forwardRef(function Button({
    className,
    variant,
    size,
    pill = false,
    asChild = false,
    busy = false,
    disabled = false,
    icon,
    label,
    onPress,
    onClick,
    children,
    ...props
}, ref) {
    const Component = asChild ? Slot : 'button';
    const isIconSize = size === 'icon' || size === 'icon-sm' || size === 'icon-xs';
    const tooltip = isIconSize && !asChild ? props['aria-label'] : null;
    const handleClick = onClick || onPress;

    return (
        <Tooltip label={tooltip}>
            <Component
                ref={ref}
                type={!asChild && !props.type ? 'button' : props.type}
                className={cn(buttonVariants({ variant, size, pill }), className)}
                disabled={busy || disabled}
                onClick={handleClick}
                {...props}
            >
                {asChild ? children : (
                    <>
                        {busy && <IconLoader2 size={15} stroke={1.5} className="animate-spin" aria-hidden="true" />}
                        {!busy && icon && <Icon name={icon} size={size === 'xs' ? 13 : 15} />}
                        {label ?? children}
                    </>
                )}
            </Component>
        </Tooltip>
    );
});

/**
 * Bouton carré d'icône (28×28 par défaut, rayon 8 px, pastille badge optionnelle, infobulle portail).
 */
export const IconButton = forwardRef(function IconButton({
    label,
    tooltip = 'bottom',
    shortcut,
    icon,
    size = 'md',
    iconSize,
    active = false,
    danger = false,
    badge,
    disabled = false,
    onPress,
    onClick,
    className,
    children,
    ...props
}, ref) {
    const isNumericSize = typeof size === 'number';
    const sizeClasses = isNumericSize
        ? undefined
        : size === 'xs'
            ? 'size-6 pointer-coarse:size-8 [&_svg]:size-3.5'
            : size === 'sm'
                ? 'size-7 pointer-coarse:size-9 [&_svg]:size-4'
                : 'size-8 pointer-coarse:size-9 [&_svg]:size-[17px]';

    const tipSide = typeof tooltip === 'string' && ['top', 'bottom', 'left', 'right'].includes(tooltip) ? tooltip : 'bottom';
    const tipLabel = label || (typeof tooltip === 'string' && !['top', 'bottom', 'left', 'right'].includes(tooltip) ? tooltip : undefined);

    return (
        <Tooltip label={tipLabel} side={tipSide} shortcut={shortcut}>
            <button
                ref={ref}
                type="button"
                aria-label={tipLabel || props['aria-label']}
                disabled={disabled}
                onClick={onClick || onPress}
                className={cn(
                    'hit relative inline-flex shrink-0 items-center justify-center rounded-md transition-[background-color,color] duration-[var(--ds-dur-hover)] disabled:pointer-events-none disabled:opacity-40 [&_svg]:shrink-0',
                    danger
                        ? 'text-[var(--ds-danger)] hover:bg-[var(--ds-danger-bg)]'
                        : active
                            ? 'bg-[var(--ds-fill-ghost-selected)] text-[var(--ds-text-primary)]'
                            : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                    sizeClasses,
                    className,
                )}
                style={isNumericSize ? { width: size, height: size } : undefined}
                {...props}
            >
                {icon ? <Icon name={icon} size={iconSize ?? 16} /> : children}
                {typeof badge === 'number' && badge > 0 && (
                    <span
                        className="absolute right-0.5 top-0.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[12px] font-semibold leading-none tabular-nums"
                        style={{
                            backgroundColor: 'var(--ds-blue-dot)',
                            color: 'var(--ds-on-brand)',
                        }}
                    >
                        {badge > 9 ? '9+' : badge}
                    </span>
                )}
            </button>
        </Tooltip>
    );
});

/**
 * Champ de recherche unifié (36 px, rayon 10 px, icône loupe Tabler + bouton d'effacement ×).
 */
export const SearchBar = forwardRef(function SearchBar({
    value = '',
    onChangeText,
    onChange,
    placeholder = 'Rechercher…',
    autoFocus = false,
    ariaLabel,
    className,
    inputClassName,
    ...rest
}, ref) {
    const handleInput = (e) => {
        onChange?.(e);
        onChangeText?.(e.target.value);
    };
    const clear = () => {
        onChangeText?.('');
        onChange?.({ target: { value: '' }, currentTarget: { value: '' } });
    };

    return (
        <div
            className={cn(
                'flex h-9 w-full min-w-0 items-center gap-2 border border-[var(--ds-border)] bg-[var(--ds-surface-2)] px-2.5 transition-colors duration-[var(--ds-dur-hover)] focus-within:border-[var(--ds-border-strong)]',
                className,
            )}
            style={{ borderRadius: 'var(--ds-radius-tile)' }}
        >
            <IconSearch size={15} stroke={1.5} className="shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />
            <input
                ref={ref}
                type="search"
                value={value}
                onChange={handleInput}
                placeholder={placeholder}
                aria-label={ariaLabel || placeholder}
                autoFocus={autoFocus}
                className={cn(
                    'h-full w-0 min-w-0 flex-1 bg-transparent text-[13.5px] text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)] focus:outline-none',
                    inputClassName,
                )}
                {...rest}
            />
            {String(value).length > 0 && (
                <IconButton
                    size="xs"
                    label="Effacer"
                    tooltip="top"
                    onClick={clear}
                >
                    <IconX size={13} stroke={1.5} aria-hidden="true" />
                </IconButton>
            )}
        </div>
    );
});

/**
 * Onglets pilules horizontaux (28 px, fond actif fillGhostSelected, compteur discret).
 */
export function PillTabs({ items = [], value, onChange, ariaLabel, className }) {
    return (
        <div
            role="tablist"
            aria-label={ariaLabel}
            className={cn('no-scrollbar flex flex-wrap items-center gap-0.5', className)}
        >
            {items.map((it) => {
                const id = it.id ?? it.key;
                const active = id === value;
                return (
                    <button
                        key={id}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        data-testid={it.testId}
                        onClick={() => onChange?.(id)}
                        className={cn(
                            'inline-flex hit h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-[13.5px] transition-colors duration-[var(--ds-dur-hover)]',
                            active
                                ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-[var(--ds-text-primary)]'
                                : 'font-normal text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                        )}
                    >
                        <span>{it.label}</span>
                        {it.count !== undefined && it.count !== null && (
                            <span
                                className={cn(
                                    'text-xs tabular-nums',
                                    it.tone === 'accent' && it.count > 0 ? 'font-medium text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]',
                                )}
                            >
                                {it.count}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * Sélecteur segmenté texte ou iconOnly (54×28, pouce blanc/surface-2 élevé).
 */
export function SegmentedControl({ items = [], value, onChange, iconOnly = false, ariaLabel, className }) {
    return (
        <div
            role="tablist"
            aria-label={ariaLabel}
            className={cn('inline-flex items-center gap-0.5 p-0.5', className)}
            style={{
                borderRadius: 'var(--ds-radius-base)',
                backgroundColor: 'var(--ds-fill-secondary)',
            }}
        >
            {items.map((it) => {
                const id = it.id ?? it.key;
                const active = id === value;
                const IconComp = it.Icon;
                const btn = (
                    <button
                        key={id}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        aria-label={it.label}
                        disabled={it.disabled}
                        data-testid={it.testId}
                        onClick={() => onChange?.(id)}
                        className={cn(
                            'inline-flex items-center justify-center gap-1.5 disabled:cursor-not-allowed disabled:opacity-40 transition-colors duration-[var(--ds-dur-hover)]',
                            iconOnly ? 'hit h-6 w-[26px] px-0' : 'h-[26px] px-2.5 text-[12.5px]',
                            active ? 'font-medium text-[var(--ds-text-primary)]' : 'font-normal text-[var(--ds-text-secondary)] enabled:hover:text-[var(--ds-text-primary)]',
                        )}
                        style={{
                            borderRadius: 'var(--ds-radius-xs)',
                            backgroundColor: active ? 'var(--ds-surface-2)' : 'transparent',
                            boxShadow: active ? 'var(--ds-shadow-tile)' : undefined,
                        }}
                    >
                        {it.icon && <Icon name={it.icon} size={iconOnly ? 14 : 13} />}
                        {!it.icon && IconComp && <IconComp size={iconOnly ? 14 : 13} stroke={1.5} aria-hidden="true" />}
                        {!iconOnly && <span>{it.label}</span>}
                    </button>
                );
                return iconOnly ? (
                    <Tooltip key={id} label={it.label} side="bottom">
                        {btn}
                    </Tooltip>
                ) : btn;
            })}
        </div>
    );
}

const TINT_STYLES = {
    blue: { bg: 'var(--ds-tint-blue-bg)', fg: 'var(--ds-tint-blue-fg)' },
    orange: { bg: 'var(--ds-tint-orange-bg)', fg: 'var(--ds-tint-orange-fg)' },
    aqua: { bg: 'var(--ds-tint-aqua-bg)', fg: 'var(--ds-tint-aqua-fg)' },
    yellow: { bg: 'var(--ds-tint-yellow-bg)', fg: 'var(--ds-tint-yellow-fg)' },
    violet: { bg: 'var(--ds-tint-violet-bg)', fg: 'var(--ds-tint-violet-fg)' },
    green: { bg: 'var(--ds-green-bg)', fg: 'var(--ds-green)' },
    danger: { bg: 'var(--ds-danger-bg)', fg: 'var(--ds-danger)' },
    neutral: { bg: 'var(--ds-fill-secondary)', fg: 'var(--ds-text-secondary)' },
};

/**
 * Badge pastel (hauteur 26 px, rayon 6 px) avec icône et bouton d'effacement × optionnels.
 */
export function TintBadge({ tone = 'blue', label, icon, iconComp: IconComp, onPress, onClear, className, children }) {
    const swatch = TINT_STYLES[tone] || TINT_STYLES.blue;
    return (
        <span
            className={cn('inline-flex h-[26px] max-w-full items-center gap-1 whitespace-nowrap text-[12.5px] font-medium leading-4', className)}
            style={{
                borderRadius: 'var(--ds-radius-xs)',
                paddingLeft: 8,
                paddingRight: onClear ? 5 : 8,
                backgroundColor: swatch.bg,
                color: swatch.fg,
            }}
        >
            {onPress ? (
                <button type="button" onClick={onPress} className="inline-flex min-w-0 items-center gap-1.5">
                    {icon && <Icon name={icon} size={13} color={swatch.fg} />}
                    {!icon && IconComp && <IconComp size={13} stroke={1.5} aria-hidden="true" />}
                    <span className="truncate">{label ?? children}</span>
                </button>
            ) : (
                <span className="inline-flex min-w-0 items-center gap-1.5">
                    {icon && <Icon name={icon} size={13} color={swatch.fg} />}
                    {!icon && IconComp && <IconComp size={13} stroke={1.5} aria-hidden="true" />}
                    <span className="truncate">{label ?? children}</span>
                </span>
            )}
            {onClear && (
                <button
                    type="button"
                    onClick={onClear}
                    aria-label={`Retirer ${label || ''}`}
                    className="grid hit size-4 shrink-0 place-items-center rounded-[4px] transition-opacity hover:opacity-80"
                >
                    <IconX size={11} stroke={2} aria-hidden="true" />
                </button>
            )}
        </span>
    );
}

/**
 * Interrupteur canonique 36×20 px (--ds-fill-primary actif, --ds-border-strong inactif).
 */
export function Switch({ checked, value, onCheckedChange, onChange, disabled = false, className, ...props }) {
    const isOn = checked !== undefined ? Boolean(checked) : Boolean(value);
    const toggle = () => {
        if (disabled) return;
        const next = !isOn;
        onCheckedChange?.(next);
        onChange?.(next);
    };

    return (
        <button
            type="button"
            role="switch"
            aria-checked={isOn}
            disabled={disabled}
            onClick={toggle}
            className={cn(
                'relative inline-flex hit h-5 w-9 shrink-0 items-center rounded-full p-0.5 transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-40',
                className,
            )}
            style={{
                backgroundColor: isOn ? 'var(--ds-fill-primary)' : 'var(--ds-border-strong)',
            }}
            {...props}
        >
            <span
                className="block size-4 rounded-full transition-transform duration-150"
                style={{
                    backgroundColor: isOn ? 'var(--ds-text-on-primary)' : 'var(--ds-surface-2)',
                    transform: `translateX(${isOn ? 16 : 0}px)`,
                }}
            />
        </button>
    );
}

/** Lien inline bleu --ds-accent avec icône bulle et soulignement 4 px. */
export function TaskLink({ label, needsYou = false, onPress, onClick, className }) {
    return (
        <button
            type="button"
            onClick={onClick || onPress}
            className={cn('inline-flex items-center gap-1 align-baseline text-left', className)}
        >
            <span className="inline-flex translate-y-[1.5px]">
                <TaskLinkBubbleIcon color="var(--ds-accent)" size={14} />
            </span>
            <span className="ds-task-link text-[14.5px] font-normal leading-[21px]">{label}</span>
            {needsYou && (
                <span
                    className="ml-0.5 inline-block size-[5.5px] -translate-y-px rounded-full"
                    style={{ backgroundColor: 'var(--ds-brand)' }}
                />
            )}
        </button>
    );
}

export function AvatarDot({ initial, tone = 'orange', bg, fg, size = 18, className }) {
    const swatch = TINT_STYLES[tone] || TINT_STYLES.orange;
    return (
        <span
            className={cn('inline-flex shrink-0 items-center justify-center rounded-full font-semibold', className)}
            style={{
                width: size,
                height: size,
                backgroundColor: bg || swatch.bg,
                color: fg || swatch.fg,
                fontSize: Math.round(size * 0.54),
            }}
        >
            {initial}
        </span>
    );
}

export const AgentDot = AvatarDot;

export function RiskBadge({ risk = 'R0', className }) {
    const map = {
        R0: { label: 'R0 · Lecture', bg: 'var(--ds-fill-secondary)', fg: 'var(--ds-text-secondary)' },
        R1: { label: 'R1 · Interne', bg: 'var(--ds-green-bg)', fg: 'var(--ds-green)' },
        R2: { label: 'R2 · Externe', bg: 'var(--ds-yellow-bg)', fg: 'var(--ds-yellow)' },
        R3: { label: 'R3 · Validation requise', bg: 'var(--ds-orange-bg)', fg: 'var(--ds-orange)' },
        R4: { label: 'R4 · Validation forte', bg: 'var(--ds-danger-bg)', fg: 'var(--ds-danger)' },
    }[risk] || { label: risk, bg: 'var(--ds-fill-secondary)', fg: 'var(--ds-text-secondary)' };

    return (
        <span
            className={cn('inline-flex items-center px-[7px] py-0.5 text-[12px] font-medium leading-4', className)}
            style={{
                borderRadius: 'var(--ds-radius-xs)',
                backgroundColor: map.bg,
                color: map.fg,
            }}
        >
            {map.label}
        </span>
    );
}
