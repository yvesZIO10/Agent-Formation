import { useEffect, useRef, useState } from 'react';
import { IconArrowUpRight as ArrowUpRight, IconChevronDown as ChevronDown, IconAlertCircle as CircleAlert, IconShieldOff as ShieldOff } from '@tabler/icons-react';
import { __ } from '../base/translate';
import { humanError, cn, useSubmit } from './lib';
import { Button } from './ui/button';
import { DatePicker, DateTimePicker } from './ui/date-picker';
import { Dialog, DialogClose, DialogContent } from './ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from './ui/dropdown-menu';
import { Input, Label, NumberInput } from './ui/input';
import { SearchBar } from './components/ui/Controls';
import { Select } from './ui/select';
import { Alert, Card, Skeleton } from './ui/misc';
import { Tooltip } from './ui/tooltip';

const folded = (text) => (text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/**
 * The search and the sort of a list that may grow long (courses, tutorials, people…): one grammar for all of them.
 * `apply(items)` keeps those that say every word typed, in the order chosen; `tools(count)` is the bar, shown only
 * once the list is long enough to need it. `text` is what an item says, `title` what it is sorted by.
 * ponytail: filters what the page already loaded; a list that outgrows one answer needs `?q=` on its API, as the course picker has.
 */
export function useListTools({ text, title = (item) => item.title ?? item.name ?? '', placeholder = 'Rechercher…', testId = 'list-tools' } = {}) {
    const [query, setQuery] = useState('');
    const [sort, setSort] = useState('usual');
    const words = folded(query).split(/\s+/).filter(Boolean);
    const apply = (items) => {
        const found = words.length === 0 ? items : items.filter((item) => {
            const said = folded((text ?? title)(item));
            return words.every((word) => said.includes(word));
        });
        if (sort === 'usual') return found;
        const way = sort === 'za' ? -1 : 1;
        return [...found].sort((a, b) => way * String(title(a) ?? '').localeCompare(String(title(b) ?? ''), 'fr', { sensitivity: 'base', numeric: true }));
    };
    const tools = (count) => (count > 6 || words.length > 0) && (
        <div className="flex flex-wrap items-center gap-2" data-testid={testId}>
            <SearchBar
                className="min-w-0 flex-1 sm:max-w-sm"
                value={query}
                onChangeText={setQuery}
                placeholder={placeholder}
                ariaLabel={placeholder}
                data-testid={`${testId}-search`}
            />
            <Select
                className="w-full sm:w-44"
                aria-label="Trier"
                value={sort}
                onValueChange={setSort}
                options={[{ value: 'usual', label: 'Tri habituel' }, { value: 'az', label: 'De A à Z' }, { value: 'za', label: 'De Z à A' }]}
            />
        </div>
    );
    return { apply, tools, query, sort, searching: words.length > 0 };
}

export function PageHeader({ title, description, actions, children }) {
    const slot = children ?? actions;
    return (
        <header className="mb-6 flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
            <div className="min-w-[min(100%,14rem)] flex-1">
                <h1 className="font-editorial text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]">{title}</h1>
                {description && <p className="mt-1 max-w-2xl text-[13.5px] leading-5 text-[var(--ds-text-secondary)]">{description}</p>}
            </div>
            {slot && <div className="flex flex-wrap items-center gap-2">{slot}</div>}
        </header>
    );
}

/**
 * Claude-style single creation/action dropdown button ("Ajouter ▾", "Nouveau ▾").
 * Replaces multiple competing creation buttons or heavy action-tile grids with one
 * serene trigger opening a crisp grouped menu.
 */
export function ActionMenuButton({
    label,
    items = [],
    variant = 'default',
    size = 'default',
    align = 'end',
    testId,
    className,
    menuClassName,
}) {
    const visible = items.filter(Boolean);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button type="button" variant={variant} size={size} data-testid={testId} className={cn('gap-1.5', className)}>
                    <span>{label}</span>
                    <ChevronDown className="size-3.5 opacity-70" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align={align} className={cn('min-w-56', menuClassName)}>
                {visible.map((item, idx) => {
                    if (item.type === 'separator') {
                        return <DropdownMenuSeparator key={`sep-${idx}`} />;
                    }
                    if (item.type === 'label') {
                        return <DropdownMenuLabel key={`lbl-${idx}`}>{item.label}</DropdownMenuLabel>;
                    }
                    const Icon = item.icon;
                    const rich = Boolean(item.description);
                    const content = (
                        <>
                            {Icon && <Icon className={cn('shrink-0', rich && 'mt-0.5')} aria-hidden />}
                            {rich ? (
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate font-medium text-label-1">{item.label}</span>
                                    <span className="block text-xs font-normal leading-snug text-label-3">{item.description}</span>
                                </span>
                            ) : (
                                <span className="min-w-0 flex-1 truncate">{item.label}</span>
                            )}
                            {item.external && <ArrowUpRight className="ml-auto size-3.5 shrink-0 text-label-3" aria-hidden />}
                        </>
                    );
                    if (item.href) {
                        return (
                            <DropdownMenuItem
                                key={item.key || item.label || idx}
                                asChild
                                disabled={item.disabled}
                                destructive={item.destructive}
                                data-testid={item.testId}
                                className={cn(rich && 'h-auto items-start py-2')}
                            >
                                <a
                                    href={item.href}
                                    {...(item.external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
                                >
                                    {content}
                                </a>
                            </DropdownMenuItem>
                        );
                    }
                    return (
                        <DropdownMenuItem
                            key={item.key || item.label || idx}
                            disabled={item.disabled}
                            destructive={item.destructive}
                            data-testid={item.testId}
                            onSelect={item.onSelect}
                            className={cn(rich && 'h-auto items-start py-2')}
                        >
                            {content}
                        </DropdownMenuItem>
                    );
                })}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Atlas-style vertical left sub-navigation menu paired with main page content.
 * Replaces scattered horizontal pill/tab bars across the app with one calm,
 * scannable two-column layout (`w-52..56` sticky left sub-menu + fluid content).
 */
export function SideSubMenuLayout({
    items = null,
    sections = null,
    value,
    onChange,
    ariaLabel,
    testId,
    className,
    contentClassName,
    children,
}) {
    const normalizedSections = sections
        ? sections.filter((s) => s && Array.isArray(s.items) && s.items.length > 0)
        : [{ label: null, items: (items || []).filter(Boolean) }];

    const flat = normalizedSections.flatMap((s) => s.items);

    const handleKeyDown = (e, key) => {
        const idx = flat.findIndex((it) => it.key === key);
        if (idx === -1) return;
        let nextIdx = -1;
        if (e.key === 'ArrowDown' || e.key === 'ArrowRight') nextIdx = (idx + 1) % flat.length;
        else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') nextIdx = (idx - 1 + flat.length) % flat.length;
        else if (e.key === 'Home') nextIdx = 0;
        else if (e.key === 'End') nextIdx = flat.length - 1;
        if (nextIdx !== -1) {
            e.preventDefault();
            onChange(flat[nextIdx].key);
        }
    };

    return (
        <div className={cn('flex min-w-0 flex-col gap-6 md:flex-row md:items-start md:gap-8 lg:gap-10', className)}>
            <div className="relative w-full min-w-0 shrink-0 md:sticky md:top-6 md:w-52 lg:w-56">
                <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-0 z-10 w-8 bg-gradient-to-l from-[var(--ds-surface-1)] to-transparent md:hidden" />
                <nav
                    role="tablist"
                    aria-label={ariaLabel}
                    data-testid={testId}
                    className="no-scrollbar flex w-full snap-x gap-1 overflow-x-auto pb-2 pr-6 md:grid md:gap-5 md:overflow-visible md:pb-0 md:pr-0"
                >
                {normalizedSections.map((section, sIdx) => (
                    <div key={section.label || sIdx} className="flex shrink-0 items-center gap-1 md:grid md:gap-0.5">
                        {section.label && (
                            <span className="mb-1 hidden px-2.5 text-xs font-medium text-label-3 md:block">
                                {section.label}
                            </span>
                        )}
                        {section.items.map((item) => {
                            const Icon = item.icon;
                            const active = value === item.key;
                            const hasCount = item.count !== undefined && item.count !== null;
                            const countNode = hasCount ? (
                                <span
                                    className={cn(
                                        'ml-auto inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-md px-1.5 text-[11px] font-medium tabular-nums',
                                        item.tone === 'destructive'
                                            ? 'bg-destructive/12 text-destructive'
                                            : item.tone === 'accent'
                                                ? 'bg-primary/12 text-primary'
                                                : active
                                                    ? 'text-label-2'
                                                    : 'text-label-3',
                                    )}
                                >
                                    {item.count}
                                </span>
                            ) : null;

                            return (
                                <button
                                    key={item.key}
                                    id={item.id}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    aria-controls={item.controls}
                                    tabIndex={active ? 0 : -1}
                                    data-testid={item.testId}
                                    onClick={() => onChange(item.key)}
                                    onKeyDown={(e) => handleKeyDown(e, item.key)}
                                    className={cn(
                                        'flex h-8 shrink-0 items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 text-left text-[13.5px] transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring md:w-full',
                                        active
                                            ? 'bg-fill-2 font-medium text-label-1'
                                            : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                                    )}
                                >
                                    {Icon && (
                                        <Icon
                                            className={cn('size-4 shrink-0', active ? 'text-label-1' : 'text-label-3')}
                                            aria-hidden
                                        />
                                    )}
                                    <span className="min-w-0 truncate md:flex-1">{item.label}</span>
                                    {countNode && item.badgeTooltip
                                        ? <Tooltip label={item.badgeTooltip} side="right">{countNode}</Tooltip>
                                        : countNode}
                                </button>
                            );
                        })}
                    </div>
                ))}
                </nav>
            </div>

            <div className={cn('min-w-0 flex-1', contentClassName)}>
                {children}
            </div>
        </div>
    );
}

/** What a field checked by the browser says, in our words and under the field, never in the browser's bubble. */
function checkedMessage(input) {
    const v = input.validity;
    if (v.valueMissing) return __('This field is required.');
    if (v.typeMismatch && input.type === 'email') return __('Enter a valid e-mail address.');
    if (v.tooShort) return __('At least :n characters.', { n: input.minLength });
    return input.validationMessage;
}

export function Field({ label, name, hint, error, onInvalid, onInput, children, ...props }) {
    const [checked, setChecked] = useState(null);
    const invalid = (error && error.param === name) || Boolean(checked);
    const native = {
        onInvalid: (e) => {
            e.preventDefault();
            setChecked(checkedMessage(e.target));
            // The first field to fix takes the focus, as the browser would.
            if (!document.activeElement?.matches(':invalid')) e.target.focus();
            onInvalid?.(e);
        },
        onInput: (e) => {
            setChecked(null);
            onInput?.(e);
        },
    };
    // From the top: beside a taller neighbour in a grid, the label and its field stay together.
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={name}>{label}</Label>
            {props.type === 'number'
                // Our − and +, never the arrows of the browser.
                ? <NumberInput id={name} name={name} aria-invalid={invalid || undefined} {...{ ...props, type: undefined }} />
                : <Input id={name} name={name} aria-invalid={invalid || undefined} {...native} {...props} />}
            {children}
            {invalid
                ? <p className="text-xs text-destructive">{checked ?? humanError(error)}</p>
                : hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** A day, as Field: its label, our calendar (never the browser's), its hint or its error. */
export function DateField({ label, name, hint, error, ...props }) {
    const invalid = error && error.param === name;
    return (
        <div className="grid min-w-0 content-start gap-2">
            <Label htmlFor={name}>{label}</Label>
            <DatePicker id={name} name={name} aria-invalid={invalid || undefined} {...props} />
            {invalid
                ? <p className="text-xs text-destructive">{humanError(error)}</p>
                : hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** A date and local time, as Field: its label, our calendar & time selectors, its hint or error. */
export function DateTimeField({ label, name, hint, error, ...props }) {
    const invalid = error && error.param === name;
    return (
        <div className="grid min-w-0 content-start gap-2">
            <Label htmlFor={name}>{label}</Label>
            <DateTimePicker id={name} name={name} aria-invalid={invalid || undefined} {...props} />
            {invalid
                ? <p className="text-xs text-destructive">{humanError(error)}</p>
                : hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** A form-wide error, unless the field already shows it. */
export function FormError({ submission, fields = [] }) {
    // Brought into view each time: in a long form (a quiz) the button that failed is far below it.
    const shown = useRef(null);
    useEffect(() => shown.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), [submission.error]);
    if (!submission.error || fields.includes(submission.error.param)) {
        return null;
    }
    return <div ref={shown}><ErrorAlert>{submission.message}</ErrorAlert></div>;
}

export const ErrorAlert = ({ children }) => (
    <Alert variant="destructive"><CircleAlert /><span>{children}</span></Alert>
);

export const Loading = ({ rows = 4 }) => (
    <div className="grid gap-3" role="status" aria-label={__('Loading')}>
        {Array.from({ length: rows }, (_, index) => <Skeleton key={index} className="h-12" />)}
    </div>
);

export const LoadError = ({ error, retry }) => (
    <Card className="flex flex-col items-start gap-3 p-6">
        <ErrorAlert>{humanError(error)}</ErrorAlert>
        <Button variant="outline" onClick={retry}>{__('Try again')}</Button>
    </Card>
);

export const EmptyState = ({ icon: Icon, title, children, action }) => (
    <Card className="flex flex-col items-center gap-2 px-6 py-12 text-center">
        {Icon && <Icon className="mb-1 size-7 text-muted-foreground" aria-hidden />}
        <h2 className="text-lg font-semibold">{title}</h2>
        {children && <p className="max-w-md text-sm text-muted-foreground">{children}</p>}
        {action && <div className="mt-3">{action}</div>}
    </Card>
);

export const Forbidden = () => (
    <EmptyState icon={ShieldOff} title={__('This screen is not available with your role')}>
        {__('Ask an administrator of your company if you need access.')}
    </EmptyState>
);

/** A confirmation before an action that cannot be taken back. */
export function ConfirmDialog({ trigger, title, description, confirm, onConfirm, requireText, destructive = true }) {
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const submission = useSubmit(async () => {
        await onConfirm();
        setOpen(false);
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <span onClick={() => setOpen(true)} className="contents">{trigger}</span>
            <DialogContent title={title} description={description}>
                {requireText && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="confirm-text">{__('Type “:text” to confirm', { text: requireText })}</Label>
                        <Input id="confirm-text" value={text} onChange={(event) => setText(event.target.value)} autoComplete="off" />
                    </div>
                )}
                <FormError submission={submission} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <DialogClose asChild><Button variant="outline">{__('Cancel')}</Button></DialogClose>
                    <Button
                        variant={destructive ? 'destructive' : 'default'}
                        busy={submission.busy}
                        disabled={requireText && text !== requireText}
                        onClick={() => submission.submit()}
                    >
                        {confirm}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
