import { useEffect, useMemo, useState } from 'react';
import { IconCheck as Check, IconCloud as Cloud, IconMovie as Film, IconWorld as Globe, IconLink as Link2, IconPlaylist as ListVideo, IconSparkles as Sparkles } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { BoxLoader } from '../ui/brand';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label } from '../ui/input';
import { Alert, Badge } from '../ui/misc';

/**
 * Classifies a video URL locally so the dialog adapts its UI immediately as the creator pastes a link.
 */
export function detectVideoUrlSource(raw) {
    const trimmed = (raw || '').trim();
    if (!trimmed) return null;
    try {
        const parsed = new URL(trimmed);
        if (parsed.protocol !== 'https:') return { kind: 'invalid', label: __('HTTPS required') };
        const host = parsed.hostname.toLowerCase().replace(/^(www|m)\./, '');
        const path = parsed.pathname || '';
        if (host === 'youtu.be' || ['youtube.com', 'music.youtube.com', 'youtube-nocookie.com'].includes(host)) {
            return { kind: 'youtube', label: 'YouTube', supportsEmbed: true, icon: ListVideo };
        }
        if (host === 'vimeo.com' || host === 'player.vimeo.com') {
            return { kind: 'vimeo', label: 'Vimeo', supportsEmbed: true, icon: ListVideo };
        }
        if (host === 'loom.com' && /^\/(share|embed)\//.test(path)) {
            return { kind: 'loom', label: 'Loom', supportsEmbed: true, icon: Film };
        }
        if (host === 'drive.google.com' || host === 'drive.usercontent.google.com') {
            return { kind: 'gdrive', label: 'Google Drive', supportsEmbed: false, icon: Cloud };
        }
        if (
            host.endsWith('.sharepoint.com')
            || host === '1drv.ms'
            || host === 'onedrive.live.com'
            || host === 'dropbox.com'
            || host.endsWith('.dropbox.com')
            || host === 'dl.dropboxusercontent.com'
        ) {
            return { kind: 'cloud', label: __('Enterprise cloud'), supportsEmbed: false, icon: Cloud };
        }
        return { kind: 'direct', label: __('Direct video link'), supportsEmbed: false, icon: Globe };
    } catch {
        return { kind: 'invalid', label: __('Invalid URL') };
    }
}

/**
 * Tailored video-by-URL import dialog for Creator Chat supporting all 3 use cases:
 * 1. Direct video links & enterprise cloud links (MP4/MOV/WebM, Google Drive, SharePoint, OneDrive, Dropbox, Loom)
 * 2. YouTube / Vimeo best-effort full import (Vision + Studio montage, transparent auto-fallback)
 * 3. YouTube / Vimeo / Loom chaptered embed without download (embed player + clickable chapters + summary + quiz)
 */
export function VideoUrlImportDialog({ open, onOpenChange, workspace, conversationId, onImported }) {
    const [url, setUrl] = useState('');
    const [strategy, setStrategy] = useState('auto');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (open) {
            setUrl('');
            setStrategy('auto');
            setError('');
            setBusy(false);
        }
    }, [open]);

    const detected = useMemo(() => detectVideoUrlSource(url), [url]);
    const canChooseEmbed = Boolean(detected?.supportsEmbed);
    const valid = Boolean(detected && detected.kind !== 'invalid');

    const submit = async (e) => {
        e.preventDefault();
        if (!valid || !workspace?.id || !conversationId || busy) return;
        setBusy(true);
        setError('');
        try {
            const chosenStrategy = canChooseEmbed ? strategy : 'download';
            const data = await api(
                'POST',
                `/api/workspaces/${workspace.id}/conversations/${conversationId}/files/url`,
                { url: url.trim(), strategy: chosenStrategy },
            );
            onImported?.(data);
            if (data.fallback_used) {
                toast.info(data.message || __('Video imported in chaptered embed mode.'));
            } else {
                toast.success(data.message || __('Video imported.'));
            }
            onOpenChange(false);
        } catch (err) {
            const detail = err?.status === 422 && typeof err?.message === 'string' && !err.message.startsWith('HTTP ')
                ? err.message
                : humanError(err);
            setError(detail);
        } finally {
            setBusy(false);
        }
    };

    const SourceIcon = detected?.icon || Link2;

    return (
        <Dialog open={open} onOpenChange={(next) => !busy && onOpenChange(next)}>
            <DialogContent
                title={__('Import a video from a link')}
                description={__('Paste a YouTube, Vimeo, Loom, Google Drive, SharePoint, OneDrive, or direct video link.')}
                className="max-w-lg"
            >
                <form onSubmit={submit} className="grid gap-4" data-testid="video-url-import-form">
                    {error && <Alert variant="destructive">{error}</Alert>}

                    <div className="grid gap-1.5">
                        <div className="flex items-center justify-between gap-2">
                            <Label htmlFor="video-url-input">{__('Video URL')}</Label>
                            {detected && detected.kind !== 'invalid' && (
                                <Badge variant="secondary" className="gap-1">
                                    <SourceIcon className="size-3" aria-hidden />
                                    <span>{detected.label}</span>
                                </Badge>
                            )}
                        </div>
                        <Input
                            id="video-url-input"
                            type="url"
                            autoFocus
                            disabled={busy}
                            value={url}
                            onChange={(e) => { setUrl(e.target.value); setError(''); }}
                            placeholder="https://www.youtube.com/watch?v=… ou https://…/demo.mp4"
                            data-testid="video-url-input"
                        />
                    </div>

                    {canChooseEmbed && (
                        <div className="grid gap-2" role="radiogroup" aria-label={__('Import mode')}>
                            <Label>{__('Import mode')}</Label>
                            <button
                                type="button"
                                role="radio"
                                aria-checked={strategy !== 'embed_chapters'}
                                disabled={busy}
                                onClick={() => setStrategy('auto')}
                                data-testid="video-url-mode-auto"
                                className={cn(
                                    'flex items-start gap-3 rounded-xl border p-3 text-left transition-colors duration-150',
                                    strategy !== 'embed_chapters'
                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/[0.04]'
                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]/40',
                                )}
                            >
                                <span className={cn(
                                    'mt-0.5 grid size-5 shrink-0 place-items-center rounded-full border',
                                    strategy !== 'embed_chapters' ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'border-[var(--ds-border)]',
                                )}>
                                    {strategy !== 'embed_chapters' && <Check className="size-3" />}
                                </span>
                                <span className="min-w-0 flex-1 grid gap-0.5">
                                    <span className="flex flex-wrap items-center gap-1.5 text-sm font-medium text-[var(--ds-text-primary)]">
                                        <Sparkles className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                                        <span>{__('Full AI watching & studio editing')}</span>
                                        <Badge variant="outline" className="text-[12px]">{__('Recommended')}</Badge>
                                    </span>
                                    <span className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                                        {__('Imports the video file for deep audio+visual analysis, annotated HD screenshots, voice-over, and studio montage. Automatically falls back to chaptered embed if the platform restricts downloads.')}
                                    </span>
                                </span>
                            </button>

                            <button
                                type="button"
                                role="radio"
                                aria-checked={strategy === 'embed_chapters'}
                                disabled={busy}
                                onClick={() => setStrategy('embed_chapters')}
                                data-testid="video-url-mode-embed"
                                className={cn(
                                    'flex items-start gap-3 rounded-xl border p-3 text-left transition-colors duration-150',
                                    strategy === 'embed_chapters'
                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/[0.04]'
                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]/40',
                                )}
                            >
                                <span className={cn(
                                    'mt-0.5 grid size-5 shrink-0 place-items-center rounded-full border',
                                    strategy === 'embed_chapters' ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'border-[var(--ds-border)]',
                                )}>
                                    {strategy === 'embed_chapters' && <Check className="size-3" />}
                                </span>
                                <span className="min-w-0 flex-1 grid gap-0.5">
                                    <span className="flex items-center gap-1.5 text-sm font-medium text-[var(--ds-text-primary)]">
                                        <ListVideo className="size-3.5 text-[var(--ds-text-secondary)]" aria-hidden />
                                        <span>{__('Chaptered embedded player (no download)')}</span>
                                    </span>
                                    <span className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                                        {__('Keeps the video hosted on its platform, extracts public chapters and captions, and lets you build an embedded chaptered lesson, summary sheet, and quiz.')}
                                    </span>
                                </span>
                            </button>
                        </div>
                    )}

                    {detected && !detected.supportsEmbed && detected.kind !== 'invalid' && (
                        <p className="rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 px-3 py-2.5 text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                            {detected.kind === 'gdrive' || detected.kind === 'cloud'
                                ? __('Make sure the link is shared publicly (“Anyone with the link”). The video will be imported directly for AI watching and full studio editing.')
                                : __('The video file will be streamed directly into this thread for AI watching (audio + gestures), annotated captures, and full studio editing.')}
                        </p>
                    )}

                    <div className="flex items-center justify-end gap-2 pt-1">
                        <Button type="button" variant="ghost" disabled={busy} onClick={() => onOpenChange(false)}>
                            {__('Cancel')}
                        </Button>
                        <Button type="submit" disabled={!valid || busy} data-testid="video-url-import-submit">
                            {busy ? (
                                <>
                                    <BoxLoader className="size-3.5" />
                                    <span>{canChooseEmbed && strategy === 'embed_chapters' ? __('Reading chapters…') : __('Importing video…')}</span>
                                </>
                            ) : (
                                canChooseEmbed && strategy === 'embed_chapters' ? __('Link chaptered video') : __('Import video')
                            )}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
