import { IconCheck as Check, IconArrowsMaximize as Maximize2, IconZoomIn as ZoomIn, IconZoomOut as ZoomOut } from '@tabler/icons-react';
import { __ } from '../base/translate';
import { cn, keysOf } from '../product/lib/ui.js';
import { Keys } from '../product/ui/keys';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../product/ui/dropdown-menu';
import { Tooltip } from '../product/ui/tooltip';

const DEFAULT_PRESETS = [0.5, 0.75, 1, 1.25, 1.5, 2];

/**
 * Quiet, Claude/Figma-minimal floating zoom pill tucked in the bottom-right corner of
 * Presentation (`Slides.jsx`) and Atelier Visuel (`VisualStudioView.jsx`).
 * Works seamlessly alongside `Ctrl + Mouse Wheel` and `Ctrl + +/-/0`.
 */
export function CanvasZoomControl({
    zoom = 1,
    min = 0.4,
    max = 3,
    isFit = false,
    onZoomIn,
    onZoomOut,
    onSetZoom,
    onFit = null,
    presets = DEFAULT_PRESETS,
    testIdPrefix = 'canvas-zoom',
    className = '',
}) {
    const pct = Math.round((zoom || 1) * 100);
    const canZoomOut = (zoom || 1) > min + 0.001;
    const canZoomIn = (zoom || 1) < max - 0.001;

    return (
        <div
            className={cn(
                'pointer-events-auto inline-flex h-8 items-center gap-0.5 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-0.5 shadow-[var(--ds-shadow-popover)]',
                className,
            )}
            role="group"
            aria-label={__('Zoom')}
            data-testid={testIdPrefix}
        >
            <Tooltip label={__('Zoom out')} shortcut={keysOf('Ctrl', '-')} side="top">
                <button
                    type="button"
                    aria-label={__('Zoom out')}
                    disabled={!canZoomOut}
                    onClick={onZoomOut}
                    data-testid={`${testIdPrefix}-out`}
                    className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-35"
                >
                    <ZoomOut className="size-3.5" />
                </button>
            </Tooltip>

            <DropdownMenu modal={false}>
                <Tooltip label={`${__('Zoom')} (Ctrl + ${__('Mouse wheel')})`} side="top">
                    <DropdownMenuTrigger
                        data-testid={`${testIdPrefix}-value`}
                        className="inline-flex h-7 min-w-[50px] items-center justify-center rounded-lg px-1.5 text-xs font-medium tabular-nums text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <span>{pct}%</span>
                    </DropdownMenuTrigger>
                </Tooltip>
                <DropdownMenuContent side="top" align="end" sideOffset={10} className="w-auto min-w-[215px]">
                    {onFit && (
                        <>
                            <DropdownMenuItem onSelect={onFit} data-testid={`${testIdPrefix}-fit`} className="whitespace-nowrap">
                                <Maximize2 className="size-3.5 shrink-0" />
                                <span className="whitespace-nowrap">{__('Fit to screen')}</span>
                                <Keys keys={keysOf('Ctrl', '0')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
                                {isFit && <Check className="ml-1.5 size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                        </>
                    )}
                    {presets.map((val) => {
                        const labelPct = Math.round(val * 100);
                        const active = !isFit && Math.abs((zoom || 1) - val) < 0.015;
                        return (
                            <DropdownMenuItem
                                key={val}
                                onSelect={() => onSetZoom?.(val)}
                                className="whitespace-nowrap tabular-nums"
                            >
                                <span className="whitespace-nowrap">{labelPct}%</span>
                                {active && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                            </DropdownMenuItem>
                        );
                    })}
                    <DropdownMenuSeparator />
                    <div className="flex items-center justify-between gap-3 whitespace-nowrap px-2 py-1 text-[12px] text-[var(--ds-text-muted)]">
                        <span>{__('Mouse shortcut')}</span>
                        <span className="font-medium text-[var(--ds-text-secondary)]">Ctrl + {__('Mouse wheel')}</span>
                    </div>
                </DropdownMenuContent>
            </DropdownMenu>

            <Tooltip label={__('Zoom in')} shortcut={keysOf('Ctrl', '+')} side="top">
                <button
                    type="button"
                    aria-label={__('Zoom in')}
                    disabled={!canZoomIn}
                    onClick={onZoomIn}
                    data-testid={`${testIdPrefix}-in`}
                    className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-35"
                >
                    <ZoomIn className="size-3.5" />
                </button>
            </Tooltip>
        </div>
    );
}
