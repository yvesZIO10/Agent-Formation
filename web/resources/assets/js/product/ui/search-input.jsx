import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconCornerDownLeft, IconSearch, IconX } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Badge } from './misc';
import { computePopdownPlacement } from './popdown';
import { groupSuggestions, highlightSegments } from './search-helpers';
import { Tooltip } from './tooltip';

function HighlightedText({ text, query, className }) {
    const segments = useMemo(() => highlightSegments(text, query), [text, query]);
    return (
        <span className={className}>
            {segments.map((seg, i) => (seg.match
                ? <mark key={i} className="rounded-[3px] bg-[var(--ds-brand)]/15 px-0.5 font-semibold text-[var(--ds-brand)]">{seg.text}</mark>
                : <span key={i}>{seg.text}</span>))}
        </span>
    );
}

/**
 * Reusable search input with grouped, viewport-adaptive autocomplete suggestions.
 * Uses `computePopdownPlacement` so its suggestions list automatically flips
 * bottom <-> top when space is insufficient and never overflows the screen.
 */
export function SearchWithSuggestions({
    value,
    onChange,
    onSelect,
    suggestions = [],
    placeholder,
    ariaLabel,
    emptyText,
    className,
    inputClassName,
    testId,
}) {
    const listboxId = useId();
    const containerRef = useRef(null);
    const inputRef = useRef(null);
    const panelRef = useRef(null);

    const [open, setOpen] = useState(false);
    const [activeIndex, setActiveIndex] = useState(-1);
    const [placement, setPlacement] = useState(null);

    const { groups, flatCount } = useMemo(() => groupSuggestions(suggestions), [suggestions]);
    const flatItems = useMemo(() => groups.flatMap((g) => g.items), [groups]);

    const showEmpty = Boolean(value.trim()) && flatCount === 0 && Boolean(emptyText);
    const showPanel = open && (flatCount > 0 || showEmpty);

    // Keep active index valid when suggestion list changes.
    useEffect(() => {
        setActiveIndex((idx) => (idx >= flatCount ? -1 : idx));
    }, [flatCount]);

    const updatePlacement = useCallback(() => {
        const anchor = containerRef.current;
        if (!anchor) {
            return;
        }
        const rect = anchor.getBoundingClientRect();
        const width = Math.max(rect.width, 280);
        const estimatedHeight = showEmpty
            ? 64
            : Math.min(340, flatCount * 42 + groups.length * 28 + 44);
        const measuredHeight = panelRef.current ? Math.min(340, panelRef.current.scrollHeight + 2) : estimatedHeight;

        setPlacement({
            width: Math.round(width),
            ...computePopdownPlacement(rect, {
                width,
                height: measuredHeight,
                maxHeight: 340,
                preferredSide: 'bottom',
                gap: 6,
                margin: 12,
            }),
        });
    }, [flatCount, groups.length, showEmpty]);

    useLayoutEffect(() => {
        if (!showPanel) {
            return undefined;
        }
        updatePlacement();
        const raf = requestAnimationFrame(updatePlacement);
        window.addEventListener('resize', updatePlacement);
        window.addEventListener('scroll', updatePlacement, true);
        return () => {
            cancelAnimationFrame(raf);
            window.removeEventListener('resize', updatePlacement);
            window.removeEventListener('scroll', updatePlacement, true);
        };
    }, [showPanel, updatePlacement, value]);

    // Close when clicking outside both the search input and the portal popdown.
    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onPointerDown = (e) => {
            const target = e.target;
            if (containerRef.current?.contains(target) || panelRef.current?.contains(target)) {
                return;
            }
            setOpen(false);
            setActiveIndex(-1);
        };
        document.addEventListener('pointerdown', onPointerDown, true);
        return () => document.removeEventListener('pointerdown', onPointerDown, true);
    }, [open]);

    // Keep keyboard-selected suggestion visible inside the scrollable popdown.
    useEffect(() => {
        if (!showPanel || activeIndex < 0) {
            return;
        }
        const el = panelRef.current?.querySelector(`[data-suggestion-idx="${activeIndex}"]`);
        el?.scrollIntoView({ block: 'nearest' });
    }, [activeIndex, showPanel]);

    const pick = useCallback((item) => {
        if (onSelect) {
            onSelect(item);
        } else {
            onChange(item.value ?? item.label);
        }
        setOpen(false);
        setActiveIndex(-1);
        inputRef.current?.focus();
    }, [onChange, onSelect]);

    const handleKeyDown = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (!open) {
                setOpen(true);
                setActiveIndex(flatCount > 0 ? 0 : -1);
                return;
            }
            if (flatCount > 0) {
                setActiveIndex((idx) => (idx + 1) % flatCount);
            }
            return;
        }
        if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (!open) {
                setOpen(true);
                setActiveIndex(flatCount > 0 ? flatCount - 1 : -1);
                return;
            }
            if (flatCount > 0) {
                setActiveIndex((idx) => (idx <= 0 ? flatCount - 1 : idx - 1));
            }
            return;
        }
        if (e.key === 'Enter') {
            if (showPanel && activeIndex >= 0 && flatItems[activeIndex]) {
                e.preventDefault();
                pick(flatItems[activeIndex]);
            } else if (open) {
                setOpen(false);
                setActiveIndex(-1);
            }
            return;
        }
        if (e.key === 'Escape') {
            if (open) {
                e.preventDefault();
                setOpen(false);
                setActiveIndex(-1);
            } else if (value) {
                e.preventDefault();
                onChange('');
            }
        }
    };

    const clear = () => {
        onChange('');
        setActiveIndex(-1);
        setOpen(true);
        inputRef.current?.focus();
    };

    return (
        <div ref={containerRef} className={cn('relative min-w-0', className)}>
            <div
                className={cn(
                    'flex h-9 w-full items-center gap-2 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-surface-1)] px-3 text-sm text-[var(--ds-text-primary)] transition-colors duration-150 hover:border-[var(--ds-text-primary)]/26 focus-within:border-[var(--ds-text-muted)]',
                    inputClassName,
                )}
            >
                <IconSearch size={15} stroke={1.5} className="shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />
                <input
                    ref={inputRef}
                    type="text"
                    role="combobox"
                    autoComplete="off"
                    spellCheck={false}
                    aria-label={ariaLabel || placeholder}
                    aria-autocomplete="list"
                    aria-expanded={showPanel}
                    aria-haspopup="listbox"
                    aria-controls={showPanel ? listboxId : undefined}
                    aria-activedescendant={showPanel && activeIndex >= 0 ? `${listboxId}-${activeIndex}` : undefined}
                    data-testid={testId}
                    value={value}
                    placeholder={placeholder}
                    onFocus={() => setOpen(true)}
                    onClick={() => setOpen(true)}
                    onChange={(e) => {
                        onChange(e.target.value);
                        setOpen(true);
                        setActiveIndex(-1);
                    }}
                    onKeyDown={handleKeyDown}
                    className="h-full w-0 min-w-0 flex-1 bg-transparent text-sm text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-muted)]/72 focus:outline-none"
                />
                {value && (
                    <Tooltip label={__('Clear')} side="top">
                        <button
                            type="button"
                            onClick={clear}
                            aria-label={__('Clear')}
                            className="grid hit size-6 shrink-0 place-items-center rounded-sm text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-text-primary)]"
                        >
                            <IconX size={13} stroke={1.5} aria-hidden="true" />
                        </button>
                    </Tooltip>
                )}
            </div>

            {showPanel && placement && createPortal(
                <div
                    ref={panelRef}
                    id={listboxId}
                    role="listbox"
                    aria-label={__('Suggestions')}
                    data-testid={testId ? `${testId}-suggestions` : undefined}
                    data-side={placement.side}
                    className="motion-menu fixed z-50 flex flex-col overflow-hidden rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)]"
                    style={{
                        top: placement.top,
                        left: placement.left,
                        width: placement.width,
                        maxHeight: placement.maxHeight,
                        transformOrigin: placement.origin,
                    }}
                >
                    <div className="chat-scroll min-h-0 flex-1 overflow-y-auto overscroll-contain p-1.5 [--scroll-inset:8px]">
                        {showEmpty ? (
                            <p className="px-2.5 py-4 text-center text-xs text-[var(--ds-text-muted)]">{emptyText}</p>
                        ) : (
                            groups.map((group, groupIdx) => (
                                <div key={group.group || groupIdx} className={cn(groupIdx > 0 && 'mt-1.5 border-t border-[var(--ds-border-divider)] pt-1.5')}>
                                    {group.group && (
                                        <p className="px-2.5 py-1 text-[12px] font-medium uppercase tracking-wide text-[var(--ds-text-muted)]">
                                            {group.group}
                                        </p>
                                    )}
                                    {group.items.map((item) => {
                                        const Icon = item.icon;
                                        const active = item.flatIndex === activeIndex;
                                        return (
                                            <button
                                                key={item.id}
                                                id={`${listboxId}-${item.flatIndex}`}
                                                type="button"
                                                role="option"
                                                aria-selected={active}
                                                data-suggestion-idx={item.flatIndex}
                                                onMouseEnter={() => setActiveIndex(item.flatIndex)}
                                                onMouseDown={(e) => e.preventDefault()}
                                                onClick={() => pick(item)}
                                                className={cn(
                                                    'flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left text-sm transition-colors duration-100',
                                                    active ? 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]/70',
                                                )}
                                            >
                                                {Icon && (
                                                    <span className={cn(
                                                        'grid size-7 shrink-0 place-items-center rounded-md',
                                                        active ? 'bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]' : 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-muted)]',
                                                    )}
                                                    >
                                                        <Icon className="size-3.5" aria-hidden />
                                                    </span>
                                                )}
                                                <span className="min-w-0 flex-1">
                                                    <span className={cn('block truncate font-medium leading-5', item.mono && 'font-mono text-[13px] tracking-wide')}>
                                                        <HighlightedText text={item.label} query={value} />
                                                    </span>
                                                    {item.sublabel && (
                                                        <span className="block truncate text-xs text-[var(--ds-text-muted)]">
                                                            <HighlightedText text={item.sublabel} query={value} />
                                                        </span>
                                                    )}
                                                </span>
                                                {item.badge && (
                                                    <Badge variant={item.badgeVariant || 'default'} className="shrink-0">
                                                        {item.badge}
                                                    </Badge>
                                                )}
                                                {item.meta && (
                                                    <span className="shrink-0 text-xs tabular-nums text-[var(--ds-text-muted)]">
                                                        {item.meta}
                                                    </span>
                                                )}
                                                {active && (
                                                    <IconCornerDownLeft size={14} stroke={1.5} className="hidden shrink-0 text-[var(--ds-text-muted)] sm:block" aria-hidden="true" />
                                                )}
                                            </button>
                                        );
                                    })}
                                </div>
                            ))
                        )}
                    </div>

                    {!showEmpty && (
                        <div className="hidden items-center justify-between border-t border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-1.5 text-[12px] text-[var(--ds-text-muted)] sm:flex">
                            <span>{__('↑↓ to navigate · Enter to pick')}</span>
                            <span>{__('Esc to close')}</span>
                        </div>
                    )}
                </div>,
                document.body,
            )}
        </div>
    );
}
