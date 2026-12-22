import { useEffect, useRef, useState } from 'react';
import { __ } from '../../base/translate';
import { Button, Card } from '../components/ui';
import { api } from '../lib';
import { receiveFilm } from './receive-film.mjs';

export function FilmColorExport({ info, workspaceId, mediaId, onChange }) {
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(false);
    const [received, setReceived] = useState(null);
    const [failed, setFailed] = useState(false);
    const transfer = useRef(null);
    useEffect(() => () => transfer.current?.abort(), []);
    const ready = info.status === 'ready';
    const busy = sending || ['queued', 'encoding'].includes(info.status);
    const colors = [...new Set(Object.values(info.palette))];
    const found = colors.filter(color => info.pixels?.[color] > 0).length;

    async function prepare() {
        setSending(true);
        setError(false);
        try {
            const { data } = await api('POST', `/api/workspaces/${workspaceId}/media/${mediaId}/film/rgb`, {});
            onChange(data.rgb_export);
        } catch {
            setError(true);
        } finally {
            setSending(false);
        }
    }

    async function download(event) {
        // Allow a normal resumable attachment on browsers without a file writer for a large film.
        const large = info.size_bytes > 96 * 1024 * 1024;
        if (event.metaKey || event.ctrlKey || event.shiftKey || (large && !window.showSaveFilePicker)) return;
        event.preventDefault();
        if (transfer.current) return;
        const controller = new AbortController();
        transfer.current = controller;
        setReceived(0);
        setFailed(false);
        let writer;
        try {
            if (large) {
                const handle = await window.showSaveFilePicker({ suggestedName: 'film-rvb.webm' });
                writer = await handle.createWritable();
            }
            const blob = await receiveFilm(info.url, info.size_bytes, {
                signal: controller.signal,
                onProgress: setReceived,
                write: writer ? chunk => writer.write(chunk) : null,
            });
            if (writer) await writer.close();
            else {
                const link = document.createElement('a');
                link.download = 'film-rvb.webm';
                link.href = URL.createObjectURL(blob);
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            }
        } catch (failure) {
            await writer?.abort().catch(() => {});
            setReceived(null);
            setFailed(failure.name !== 'AbortError');
        } finally {
            transfer.current = null;
        }
    }

    return (
        <Card variant="flat" className="flex flex-wrap items-center justify-between gap-3 p-3" data-testid="film-rgb">
            <div className="min-w-0 flex-auto basis-60 space-y-1">
                <h3 className="text-sm font-medium">{__('Brand Kit colors')}</h3>
                <p className="text-xs leading-relaxed text-[var(--ds-text-secondary)]" aria-live="polite">
                    {ready
                        ? __('Exact colors in the WebM film: :found/:total. The MP4 is unchanged.', { found, total: colors.length })
                        : busy
                            ? __('Preparing the RGB copy. You can leave this page and return later.')
                            : __('The WebM copy restores colors close to the palette (±6 per RGB channel). It can be large. Your MP4 stays available.')}
                    {ready && info.frames > 0 && (' ' + __('All colors appear together in :count of :frames frames.', { count: info.together, frames: info.frames }))}
                </p>
                <ul className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-[var(--ds-text-secondary)]">
                    {colors.map(color => (
                        <li key={color} className="inline-flex items-center gap-1">
                            <span className="size-3 rounded-full ring-1 ring-[var(--ds-border-divider)]" style={{ backgroundColor: color }} />
                            <span className="font-mono">{color.toUpperCase()}</span>
                            {ready && !info.pixels?.[color] && <span>{__('Absent')}</span>}
                        </li>
                    ))}
                </ul>
                {(error || info.status === 'failed') && !busy && (
                    <p role="alert" className="text-xs text-[var(--ds-danger)]">{__('Could not prepare the copy. Try again.')}</p>
                )}
                {failed && <p role="alert" className="text-xs text-[var(--ds-danger)]">{__('Transfer interrupted. Try downloading again.')}</p>}
                {received !== null && (
                    <p role="status" className="text-xs text-[var(--ds-text-secondary)]">
                        {received === info.size_bytes
                            ? __('The browser received the complete file.')
                            : __('Receiving file · :percent%', { percent: Math.floor(100 * received / info.size_bytes) })}
                    </p>
                )}
            </div>
            {ready ? (
                <Button asChild size="sm" variant="secondary">
                    <a href={info.url} download="film-rvb.webm" onClick={download} aria-busy={received !== null && received < info.size_bytes}>
                        {__('Download WebM · :size MB', { size: Math.ceil(info.size_bytes / 1000000) })}
                    </a>
                </Button>
            ) : (
                <Button size="sm" variant="secondary" disabled={busy} onClick={prepare}>
                    {busy ? __('Preparing…') : __('Prepare RGB copy')}
                </Button>
            )}
        </Card>
    );
}
