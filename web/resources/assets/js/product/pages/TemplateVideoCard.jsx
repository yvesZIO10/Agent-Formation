import { useEffect, useRef, useState } from 'react';
import { ArrowRight, Play } from 'lucide-react';
import { cn } from '../lib';
import { ArtifactCard } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Badge } from '../ui/misc';

function formatDur(durationS) {
    if (!durationS) return '';
    return durationS >= 60 ? `${Math.round(durationS / 60)}m` : `${durationS}s`;
}

/**
 * Live hover-playing video preview card built directly on DemoBox's ArtifactCard primitive.
 * - Rest: crisp WebP poster keyframe extracted straight from the real video (zero video bandwidth on page load).
 * - Hover / Focus: seamlessly mounts and loops the real MP4 video preview right inside the card.
 * - Click: opens the full Claude Dialog preview player; quick hover pill also lets users apply in 1 click.
 */
export function TemplateVideoCard({ template, onPreview, onUse, showMeta = false }) {
    const [active, setActive] = useState(false);
    const [videoReady, setVideoReady] = useState(false);
    const videoRef = useRef(null);

    useEffect(() => {
        if (!active) {
            setVideoReady(false);
            return;
        }
        const v = videoRef.current;
        if (v) {
            v.currentTime = 0;
            v.play().catch(() => {});
        }
    }, [active]);

    const durLabel = formatDur(template.durationS);
    const pill = `${template.aspectRatio} · ${durLabel}`;
    const isVertical = template.aspectRatio === '9:16';

    return (
        <div
            onMouseEnter={() => setActive(true)}
            onMouseLeave={() => setActive(false)}
            onFocus={() => setActive(true)}
            onBlur={(e) => {
                if (!e.currentTarget.contains(e.relatedTarget)) {
                    setActive(false);
                }
            }}
        >
            <ArtifactCard
                variant="media"
                title={template.title}
                testId={`video-template-${template.id}`}
                onClick={() => (onPreview ? onPreview(template) : onUse?.(template))}
                bottomRightPill={pill}
                metaParts={showMeta ? [template.software, template.tagline] : []}
                artwork={(
                    <div className={cn('relative size-full overflow-hidden bg-fill-1', isVertical && 'grid place-items-center bg-fill-2/75 py-2')}>
                        <div className={cn('relative overflow-hidden', isVertical ? 'aspect-[9/16] h-full rounded-lg shadow-sm ring-1 ring-black/10' : 'size-full')}>
                            <img
                                src={template.thumbnail}
                                alt=""
                                loading="lazy"
                                decoding="async"
                                className="size-full object-cover"
                            />
                            {active && template.videoUrl && (
                                <video
                                    ref={videoRef}
                                    src={template.videoUrl}
                                    poster={template.thumbnail}
                                    muted
                                    loop
                                    playsInline
                                    autoPlay
                                    onCanPlay={() => setVideoReady(true)}
                                    data-testid={`video-template-hover-player-${template.id}`}
                                    className={cn(
                                        'pointer-events-none absolute inset-0 size-full object-cover transition-opacity duration-200',
                                        videoReady ? 'opacity-100' : 'opacity-0',
                                    )}
                                />
                            )}
                        </div>
                        {!active && (
                            <div
                                aria-hidden="true"
                                className="pointer-events-none absolute inset-0 grid place-items-center bg-black/0 transition-colors duration-200 group-hover:bg-black/10"
                            >
                                <span className="grid size-9 scale-90 place-items-center rounded-full bg-surface/90 text-label-1 opacity-0 shadow-sm backdrop-blur-xs transition-all duration-200 group-hover:scale-100 group-hover:opacity-100">
                                    <Play className="ml-0.5 size-4 fill-current" />
                                </span>
                            </div>
                        )}
                    </div>
                )}
                actions={onUse ? (
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            onUse(template);
                        }}
                        data-testid={`video-template-quick-use-${template.id}`}
                        className="inline-flex h-7 items-center gap-1 rounded-full bg-surface/95 px-2.5 text-[11.5px] font-medium text-label-1 shadow-sm ring-1 ring-black/10 backdrop-blur-xs transition-colors hover:bg-surface"
                    >
                        <span>Utiliser</span>
                        <ArrowRight className="size-3" aria-hidden />
                    </button>
                ) : null}
            />
        </div>
    );
}

/**
 * Serene DemoBox Claude Dialog for watching a template's full MP4 preview with native controls
 * before injecting it into the composer.
 */
export function TemplatePreviewDialog({ template, open, onOpenChange, onUse }) {
    if (!template) return null;
    const durLabel = formatDur(template.durationS);
    const isVertical = template.aspectRatio === '9:16';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={template.title}
                description={template.tagline}
                className={isVertical ? 'max-w-lg' : 'max-w-2xl'}
                data-testid="template-preview-dialog"
            >
                <div className="grid gap-4">
                    <div
                        className={cn(
                            'w-full overflow-hidden rounded-xl border border-hairline bg-[#0B0D14]',
                            isVertical ? 'mx-auto aspect-[9/16] max-h-[66vh] w-auto' : 'aspect-video',
                        )}
                    >
                        <video
                            key={template.id}
                            src={template.videoUrl}
                            poster={template.thumbnail}
                            controls
                            autoPlay
                            loop
                            playsInline
                            data-testid="template-preview-video"
                            className={cn('size-full', isVertical ? 'object-contain' : 'object-cover')}
                        />
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {template.software && <Badge variant="default">{template.software}</Badge>}
                            {template.aspectRatio && <Badge variant="outline">{template.aspectRatio}</Badge>}
                            {durLabel && <Badge variant="outline">{durLabel}</Badge>}
                        </div>
                        <div className="flex items-center gap-2">
                            <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)}>
                                Fermer
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                data-testid="template-preview-use-btn"
                                onClick={() => {
                                    onUse?.(template);
                                    onOpenChange(false);
                                }}
                            >
                                Utiliser ce modèle
                                <ArrowRight />
                            </Button>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
