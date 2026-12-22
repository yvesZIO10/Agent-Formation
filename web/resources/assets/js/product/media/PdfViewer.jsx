import { useCallback, useEffect, useRef, useState } from 'react';
import { IconChevronLeft as ChevronLeft, IconChevronRight as ChevronRight, IconDownload as Download, IconExternalLink as ExternalLink, IconFileAlert as FileWarning, IconArrowsMaximize as Maximize2, IconArrowsMinimize as Minimize2, IconMinus as Minus, IconPlus as Plus } from '@tabler/icons-react';
import { PDFWorker, TextLayer, getDocument, setLayerDimensions } from 'pdfjs-dist/legacy/build/pdf.mjs';
import PdfWorker from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker';
import { __ } from '../../base/translate';
import { Loading } from '../common';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Tooltip } from '../ui/tooltip';

const ZOOM_MIN = 0.6;
const ZOOM_MAX = 2.25;
const ZOOM_STEP = 0.2;

/**
 * One page of a PDF rendered at Retina DPI onto a crisp full-width canvas,
 * overlaid with PDF.js's real selectable TextLayer so learners can highlight
 * and copy text as if the document were native HTML.
 */
function PdfPage({ doc, pageNumber, baseWidth, zoom, defaultAspect, onVisible }) {
    const holderRef = useRef(null);
    const canvasRef = useRef(null);
    const textRef = useRef(null);
    const [inView, setInView] = useState(pageNumber <= 2);
    const [aspect, setAspect] = useState(defaultAspect);
    const [rendered, setRendered] = useState(false);

    // Lazy-render pages near the viewport while tracking which page is currently read.
    useEffect(() => {
        const el = holderRef.current;
        if (!el) {
            return undefined;
        }
        const renderObserver = new IntersectionObserver(
            (entries) => {
                if (entries.some((e) => e.isIntersecting)) {
                    setInView(true);
                }
            },
            { rootMargin: '600px 0px' },
        );
        renderObserver.observe(el);

        const activeObserver = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.isIntersecting && entry.intersectionRatio >= 0.35) {
                        onVisible?.(pageNumber);
                    }
                }
            },
            { threshold: [0.35, 0.6] },
        );
        activeObserver.observe(el);

        return () => {
            renderObserver.disconnect();
            activeObserver.disconnect();
        };
    }, [pageNumber, onVisible]);

    useEffect(() => {
        if (!inView || !doc || !baseWidth) {
            return undefined;
        }
        let cancelled = false;
        let renderTask = null;
        let textLayer = null;

        (async () => {
            const page = await doc.getPage(pageNumber);
            if (cancelled) {
                return;
            }
            const natural = page.getViewport({ scale: 1 });
            const nextAspect = natural.width / natural.height;
            if (Number.isFinite(nextAspect) && nextAspect > 0) {
                setAspect(nextAspect);
            }
            const targetWidth = Math.max(240, baseWidth * zoom);
            const scale = targetWidth / natural.width;
            const viewport = page.getViewport({ scale });

            const canvas = canvasRef.current;
            const textEl = textRef.current;
            if (!canvas || !textEl) {
                return;
            }

            const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
            const cssW = Math.floor(viewport.width);
            const cssH = Math.floor(viewport.height);
            canvas.width = Math.floor(viewport.width * dpr);
            canvas.height = Math.floor(viewport.height * dpr);
            canvas.style.width = `${cssW}px`;
            canvas.style.height = `${cssH}px`;

            renderTask = page.render({
                canvas,
                viewport,
                transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : undefined,
            });
            await renderTask.promise;
            if (cancelled) {
                return;
            }
            setRendered(true);

            // Overlay PDF.js TextLayer so text is genuinely selectable & copyable.
            textEl.replaceChildren();
            textEl.style.setProperty('--total-scale-factor', String(viewport.scale));
            setLayerDimensions(textEl, viewport);
            const textContent = await page.getTextContent();
            if (cancelled) {
                return;
            }
            textLayer = new TextLayer({
                textContentSource: textContent,
                container: textEl,
                viewport,
            });
            await textLayer.render();
        })().catch((err) => {
            if (!cancelled && err?.name !== 'RenderingCancelledException') {
                // Keep page frame clean if a rapid resize interrupted painting.
            }
        });

        return () => {
            cancelled = true;
            try {
                renderTask?.cancel();
            } catch {
                // Ignore already-completed render tasks.
            }
            try {
                textLayer?.cancel();
            } catch {
                // Ignore already-completed text layers.
            }
        };
    }, [inView, doc, pageNumber, baseWidth, zoom]);

    const widthPx = baseWidth ? Math.floor(Math.max(240, baseWidth * zoom)) : undefined;
    const heightPx = widthPx ? Math.floor(widthPx / aspect) : undefined;

    return (
        <div
            ref={holderRef}
            data-pdf-page={pageNumber}
            style={widthPx ? { width: `${widthPx}px`, minHeight: `${heightPx}px` } : { aspectRatio: String(aspect) }}
            className="relative mx-auto shrink-0 overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-white"
        >
            <canvas ref={canvasRef} className={cn('block', !rendered && 'opacity-0')} />
            <div ref={textRef} className="pdf-text-layer textLayer" />
            {!rendered && (
                <div className="pointer-events-none absolute inset-0 animate-pulse bg-[var(--ds-fill-ghost-hover)]/40" aria-hidden />
            )}
        </div>
    );
}

/**
 * Single fit-to-stage PDF slide canvas for live Webinar presentation mode.
 * Automatically scales to fit BOTH width and height of its container at Retina DPI,
 * with zero scrollbars and selectable TextLayer.
 */
function PdfPresentationSlide({ doc, pageNumber, containerW, containerH, src }) {
    const [fallback, setFallback] = useState(false);
    const canvasRef = useRef(null);
    const textRef = useRef(null);
    const [rendered, setRendered] = useState(false);

    useEffect(() => {
        if (!doc || !pageNumber || containerW < 120 || containerH < 120) {
            return undefined;
        }
        let cancelled = false;
        let renderTask = null;
        let textLayer = null;
        // Rendering can be cancelled by a resize. Never let two PDF.js tasks own the same canvas.
        let painted = false;
        const deadline = window.setTimeout(() => {
            if (!cancelled && !painted) setFallback(true);
        }, 8000);

        (async () => {
            const safePage = Math.max(1, Math.min(doc.numPages, pageNumber));
            const page = await doc.getPage(safePage);
            if (cancelled) return;
            const natural = page.getViewport({ scale: 1 });
            const scaleW = Math.max(120, containerW - 16) / natural.width;
            const scaleH = Math.max(120, containerH - 16) / natural.height;
            const scale = Math.max(0.2, Math.min(scaleW, scaleH));
            const viewport = page.getViewport({ scale });

            const canvas = canvasRef.current;
            const textEl = textRef.current;
            if (!canvas || !textEl) return;

            const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
            const cssW = Math.floor(viewport.width);
            const cssH = Math.floor(viewport.height);
            canvas.width = Math.floor(viewport.width * dpr);
            canvas.height = Math.floor(viewport.height * dpr);
            canvas.style.width = `${cssW}px`;
            canvas.style.height = `${cssH}px`;

            const buffer = document.createElement('canvas');
            buffer.width = canvas.width;
            buffer.height = canvas.height;
            renderTask = page.render({
                canvas: buffer,
                canvasContext: buffer.getContext('2d', { alpha: false }),
                viewport,
                transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : undefined,
            });
            await renderTask.promise;
            if (cancelled) return;
            canvas.getContext('2d').drawImage(buffer, 0, 0);
            painted = true;
            setRendered(true);
            setFallback(false);

            textEl.replaceChildren();
            textEl.style.setProperty('--total-scale-factor', String(viewport.scale));
            setLayerDimensions(textEl, viewport);
            const textContent = await page.getTextContent();
            if (cancelled) return;
            textLayer = new TextLayer({
                textContentSource: textContent,
                container: textEl,
                viewport,
            });
            await textLayer.render();
        })().catch((error) => {
            if (cancelled || painted) return;
            console.warn('PDF slide render failed', pageNumber, error?.name);
            setFallback(true);
        });

        return () => {
            window.clearTimeout(deadline);
            cancelled = true;
            try { renderTask?.cancel(); } catch { /* ignore */ }
            try { textLayer?.cancel(); } catch { /* ignore */ }
        };
    }, [doc, pageNumber, containerW, containerH]);

    if (fallback) {
        return <iframe className="size-full border-0" title={__('Presentation deck')}
            src={src.split('#')[0] + '#page=' + pageNumber + '&view=Fit&toolbar=0'} />;
    }

    return (
        <div className="relative overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-white">
            <canvas ref={canvasRef} className={cn('block transition-opacity duration-200', !rendered && 'opacity-0')} />
            <div ref={textRef} className="pdf-text-layer textLayer" />
            {!rendered && (
                <div className="pointer-events-none absolute inset-0 min-h-[240px] min-w-[320px] animate-pulse bg-[var(--ds-fill-ghost-hover)]/40" aria-hidden />
            )}
        </div>
    );
}

/**
 * Native in-page PDF reader for course lessons & live Webinar presentation decks:
 * - `mode="scroll"` (default): continuous reading sheets for course lessons.
 * - `mode="presentation"`: single fit-to-stage slide view controlled by AI or user arrows.
 */
export function PdfViewer({
    src,
    title,
    downloadUrl = null,
    mode = 'scroll',
    page = null,
    onPageChange = null,
    highlightNote = '',
    allowUserNavigation = true,
    onLoadedMeta = null,
}) {
    const isPresentation = mode === 'presentation';
    const stageRef = useRef(null);
    const pagesRef = useRef(null);
    const [doc, setDoc] = useState(null);
    const [numPages, setNumPages] = useState(0);
    const [defaultAspect, setDefaultAspect] = useState(16 / 9);
    const [internalPage, setInternalPage] = useState(1);
    const [zoom, setZoom] = useState(1);
    const [fullscreen, setFullscreen] = useState(false);
    const [containerWidth, setContainerWidth] = useState(0);
    const [containerHeight, setContainerHeight] = useState(0);
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(true);

    const currentPage = isPresentation && typeof page === 'number' && page >= 1
        ? (numPages > 0 ? Math.min(numPages, page) : page)
        : internalPage;
    const setCurrentPage = useCallback((next) => {
        setInternalPage(next);
        onPageChange?.(next);
    }, [onPageChange]);

    // Load PDF document via dedicated Web Worker bundled by Vite.
    useEffect(() => {
        if (!src) {
            return undefined;
        }
        let cancelled = false;
        let loadedDoc = null;
        setLoading(true);
        setError(null);
        setDoc(null);
        setNumPages(0);
        setCurrentPage(1);

        const worker = new PDFWorker({ port: new PdfWorker() });
        const loadingTask = getDocument({
            url: src,
            withCredentials: true,
            worker,
        });

        loadingTask.promise
            .then(async (pdf) => {
                if (cancelled) {
                    try {
                        pdf.cleanup?.();
                    } catch {
                        // Ignore cleanup errors on aborted loads.
                    }
                    return;
                }
                loadedDoc = pdf;
                const firstPage = await pdf.getPage(1);
                if (cancelled) {
                    return;
                }
                const vp = firstPage.getViewport({ scale: 1 });
                if (vp.width > 0 && vp.height > 0) {
                    setDefaultAspect(vp.width / vp.height);
                }
                setDoc(pdf);
                setNumPages(pdf.numPages);
                onLoadedMeta?.({ numPages: pdf.numPages });
                setLoading(false);
            })
            .catch((err) => {
                if (!cancelled) {
                    setError(err?.message || __('This PDF could not be displayed.'));
                    setLoading(false);
                }
            });

        return () => {
            cancelled = true;
            try {
                loadedDoc?.cleanup?.();
            } catch {
                // Ignore cleanup errors during unmount.
            }
            try {
                loadingTask.destroy?.()?.catch?.(() => {});
            } catch {
                // Ignore already-destroyed loading tasks.
            }
            try {
                worker.destroy?.();
            } catch {
                // Ignore already-terminated workers.
            }
        };
    }, [src]);

    // Track available reading width so zoom=1 always fills 100% of the column edge-to-edge.
    useEffect(() => {
        const el = stageRef.current;
        if (!el) {
            return undefined;
        }
        const measure = () => {
            // Subtract 2px for the subtle 1px border on each side of the sheet.
            const w = Math.floor(el.clientWidth) - 2;
            const h = Math.floor(el.clientHeight) - 2;
            if (w > 120) {
                setContainerWidth((prev) => (Math.abs(prev - w) >= 2 ? w : prev));
            }
            if (h > 120) {
                setContainerHeight((prev) => (Math.abs(prev - h) >= 2 ? h : prev));
            }
        };
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, [fullscreen, isPresentation, loading]);

    // Close fullscreen overlay on Escape.
    useEffect(() => {
        if (!fullscreen) {
            return undefined;
        }
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault(); // The canvas around stays open.
                setFullscreen(false);
            }
        };
        window.addEventListener('keydown', onKeyDown, true);
        return () => window.removeEventListener('keydown', onKeyDown, true);
    }, [fullscreen]);

    const jumpToPage = useCallback((nextPage) => {
        const clamped = Math.max(1, Math.min(Math.max(1, numPages), nextPage));
        setCurrentPage(clamped);
        if (!isPresentation) {
            const node = pagesRef.current?.querySelector(`[data-pdf-page="${clamped}"]`);
            node?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }, [isPresentation, numPages, setCurrentPage]);

    const zoomOut = () => setZoom((z) => Math.max(ZOOM_MIN, Math.round((z - ZOOM_STEP) * 100) / 100));
    const zoomIn = () => setZoom((z) => Math.min(ZOOM_MAX, Math.round((z + ZOOM_STEP) * 100) / 100));
    const resetZoom = () => setZoom(1);

    if (error) {
        return (
            <div className="grid justify-items-start gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-6 text-sm" data-testid="pdf-viewer-error">
                <p className="flex items-center gap-2 font-medium text-[var(--ds-text-primary)]">
                    <FileWarning className="size-4 text-[var(--ds-yellow)]" aria-hidden />
                    {__('This PDF could not be displayed.')}
                </p>
                {downloadUrl && (
                    <Button asChild variant="outline" size="sm">
                        <a href={downloadUrl} download>
                            <Download className="size-4" aria-hidden />{__('Download')}
                        </a>
                    </Button>
                )}
                {!downloadUrl && src && (
                    <Button asChild variant="outline" size="sm">
                        <a href={src} target="_blank" rel="noopener noreferrer">
                            <ExternalLink className="size-4" aria-hidden />{__('Open in a new tab')}
                        </a>
                    </Button>
                )}
            </div>
        );
    }

    if (isPresentation) {
        const presBody = (
            <div
                className={cn(
                    'flex h-full min-h-0 w-full flex-col justify-between gap-2 overflow-hidden',
                    fullscreen && 'mx-auto max-w-6xl',
                )}
                data-testid="pdf-presentation-viewer"
                aria-label={title || __('Presentation deck')}
            >
                <div
                    ref={stageRef}
                    className="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden p-2"
                >
                    {loading ? (
                        <div className="grid size-full place-items-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                            <Loading rows={4} />
                        </div>
                    ) : (
                        <PdfPresentationSlide
                            key={currentPage}
                            src={src}
                            doc={doc}
                            pageNumber={currentPage}
                            containerW={containerWidth}
                            containerH={containerHeight}
                        />
                    )}
                    {highlightNote && (
                        <div
                            className="pointer-events-none absolute bottom-4 left-1/2 max-w-[85%] -translate-x-1/2 rounded-full border border-[var(--ds-brand)]/25 bg-[var(--ds-surface-1)]/95 px-4 py-1.5 text-center text-xs font-medium text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-popover)] backdrop-blur-md"
                            data-testid="pdf-highlight-note"
                        >
                            {highlightNote}
                        </div>
                    )}
                </div>

                <div className="flex shrink-0 items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/90 px-3 py-1.5">
                    <div className="flex items-center gap-1 text-xs text-[var(--ds-text-secondary)]">
                        {allowUserNavigation && numPages > 1 && (
                            <IconButton
                                size="sm"
                                label={__('Previous slide')}
                                disabled={currentPage <= 1}
                                onClick={() => jumpToPage(currentPage - 1)}
                                data-testid="pdf-prev-slide"
                            >
                                <ChevronLeft />
                            </IconButton>
                        )}
                        <span className="px-1.5 font-medium tabular-nums text-[var(--ds-text-primary)]" data-testid="pdf-page-indicator">
                            {numPages > 0
                                ? __('Slide :current / :total', { current: currentPage, total: numPages })
                                : __('Loading…')}
                        </span>
                        {allowUserNavigation && numPages > 1 && (
                            <IconButton
                                size="sm"
                                label={__('Next slide')}
                                disabled={currentPage >= numPages}
                                onClick={() => jumpToPage(currentPage + 1)}
                                data-testid="pdf-next-slide"
                            >
                                <ChevronRight />
                            </IconButton>
                        )}
                    </div>
                    <IconButton
                        size="sm"
                        label={fullscreen ? __('Exit fullscreen') : __('Fullscreen')}
                        onClick={() => setFullscreen((f) => !f)}
                        data-testid="pdf-fullscreen-toggle"
                    >
                        {fullscreen ? <Minimize2 /> : <Maximize2 />}
                    </IconButton>
                </div>
            </div>
        );

        if (fullscreen) {
            return (
                <div
                    className="fixed inset-0 z-50 flex flex-col bg-[var(--ds-surface-0)] p-4 sm:p-6"
                    role="dialog"
                    aria-modal="true"
                    aria-label={title || __('Presentation deck')}
                >
                    {presBody}
                </div>
            );
        }

        return presBody;
    }

    const body = (
        <div
            className={cn(
                'grid min-w-0 gap-3',
                fullscreen && 'mx-auto w-full max-w-5xl',
            )}
            data-testid="pdf-viewer"
            aria-label={title || __('PDF document')}
        >
            {/* Discreet floating utility bar matching Agent-Formation's surface language */}
            <div
                className={cn(
                    'sticky z-10 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]/95 px-2.5 py-1.5 shadow-[var(--ds-shadow-tile-more)] backdrop-blur-md',
                    fullscreen ? 'top-3' : 'top-2',
                )}
                data-testid="pdf-toolbar"
            >
                <div className="flex items-center gap-1 text-xs text-[var(--ds-text-secondary)]">
                    {numPages > 1 && (
                        <IconButton
                            size="sm"
                            label={__('Previous page')}
                            disabled={currentPage <= 1}
                            onClick={() => jumpToPage(currentPage - 1)}
                        >
                            <ChevronLeft />
                        </IconButton>
                    )}
                    <span className="px-1.5 font-medium tabular-nums text-[var(--ds-text-primary)]" data-testid="pdf-page-indicator">
                        {numPages > 0
                            ? __('Page :current of :total', { current: currentPage, total: numPages })
                            : __('Loading…')}
                    </span>
                    {numPages > 1 && (
                        <IconButton
                            size="sm"
                            label={__('Next page')}
                            disabled={currentPage >= numPages}
                            onClick={() => jumpToPage(currentPage + 1)}
                        >
                            <ChevronRight />
                        </IconButton>
                    )}
                </div>

                <div className="flex items-center gap-1">
                    <IconButton size="sm" label={__('Zoom out')} disabled={zoom <= ZOOM_MIN} onClick={zoomOut}>
                        <Minus />
                    </IconButton>
                    <Tooltip label={__('Fit to width')} side="bottom">
                        <button
                            type="button"
                            onClick={resetZoom}
                            className="hit h-7 min-w-[3.25rem] rounded-md px-1.5 text-center text-xs font-medium tabular-nums text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            data-testid="pdf-zoom-reset"
                        >
                            {Math.round(zoom * 100)} %
                        </button>
                    </Tooltip>
                    <IconButton size="sm" label={__('Zoom in')} disabled={zoom >= ZOOM_MAX} onClick={zoomIn}>
                        <Plus />
                    </IconButton>
                    <span className="mx-1 h-4 w-px bg-[var(--ds-border-divider)]" aria-hidden />
                    <IconButton
                        size="sm"
                        label={fullscreen ? __('Exit fullscreen') : __('Fullscreen')}
                        onClick={() => setFullscreen((f) => !f)}
                        data-testid="pdf-fullscreen-toggle"
                    >
                        {fullscreen ? <Minimize2 /> : <Maximize2 />}
                    </IconButton>
                    {downloadUrl && (
                        <Tooltip label={__('Download')} side="bottom">
                            <a
                                href={downloadUrl}
                                download
                                aria-label={__('Download')}
                                className="grid hit size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] [&_svg]:size-4"
                                data-testid="pdf-download"
                            >
                                <Download />
                            </a>
                        </Tooltip>
                    )}
                </div>
            </div>

            {/* Document sheets flow naturally inside the page, edge-to-edge */}
            <div
                ref={stageRef}
                className={cn(
                    'min-w-0',
                    zoom > 1 ? 'subtle-scroll overflow-x-auto pb-2' : 'overflow-x-visible',
                )}
            >
                {loading ? (
                    <div
                        style={{ aspectRatio: String(defaultAspect) }}
                        className="grid w-full place-items-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]"
                    >
                        <Loading rows={4} />
                    </div>
                ) : (
                    <div ref={pagesRef} className="flex flex-col gap-4" data-testid="pdf-pages">
                        {Array.from({ length: numPages }, (_, i) => i + 1).map((n) => (
                            <PdfPage
                                key={`${src}-${n}`}
                                doc={doc}
                                pageNumber={n}
                                baseWidth={containerWidth}
                                zoom={zoom}
                                defaultAspect={defaultAspect}
                                onVisible={setCurrentPage}
                            />
                        ))}
                    </div>
                )}
            </div>
        </div>
    );

    if (fullscreen) {
        return (
            <div
                className="subtle-scroll fixed inset-0 z-50 overflow-y-auto bg-[var(--ds-surface-0)] px-4 py-4 sm:px-8 sm:py-6"
                role="dialog"
                aria-modal="true"
                aria-label={title || __('PDF document')}
            >
                {body}
            </div>
        );
    }

    return body;
}
