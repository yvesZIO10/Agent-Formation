import { useRef, useState } from 'react';
import { IconPaperclip as Paperclip, IconUpload as Upload, IconX as X } from '@tabler/icons-react';
import { __ } from '../base/translate';
import { getCsrfToken } from '../helpers';
import { ApiError, api, humanError, requestHeaders } from './lib';
import { Button } from './ui/button';

/** What each kind of file may be, as the server checks it again from the bytes. */
export const FILE_KINDS = {
    video: { accept: '.mp4,.mov,.webm,.mkv,.m4v,video/*', max: 2048 },
    audio: { accept: '.mp3,.m4a,.wav,.ogg,.aac,audio/*', max: 200 },
    document: { accept: '.pdf,application/pdf', max: 100 },
    attachment: { accept: undefined, max: 100 },
};

/** 1536 → « 1,5 Ko », 5242880 → « 5 Mo ». */
export function fileSize(bytes) {
    const units = [__('B'), __('KB'), __('MB'), __('GB')];
    let value = bytes || 0;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }
    return `${new Intl.NumberFormat(undefined, { maximumFractionDigits: value < 10 && unit > 0 ? 1 : 0 }).format(value)} ${units[unit]}`;
}

/** How long an audio lasts, as the browser reads it; null when it cannot. */
function audioDuration(file) {
    return new Promise((resolve) => {
        const audio = document.createElement('audio');
        const url = URL.createObjectURL(file);
        const done = (ms) => {
            URL.revokeObjectURL(url);
            resolve(ms);
        };
        audio.preload = 'metadata';
        audio.onloadedmetadata = () => done(Number.isFinite(audio.duration) ? Math.round(audio.duration * 1000) : null);
        audio.onerror = () => done(null);
        audio.src = url;
    });
}

/**
 * Sends a file piece by piece through the platform, and says how far it is
 * (0 to 1). Stopped by `signal`, the file half sent is removed. Returns the
 * ready file.
 */
export async function sendFile(base, kind, file, onProgress, signal) {
    const duration = kind === 'audio' ? await audioDuration(file) : null;
    const { data: announced } = await api('POST', `${base}/course-files`, {
        kind, name: file.name, size: file.size, ...(duration ? { duration_ms: duration } : {}),
    });
    const path = `${base}/course-files/${announced.id}`;
    try {
        for (let part = 1; part <= announced.parts; part += 1) {
            const piece = file.slice((part - 1) * announced.part_size, part * announced.part_size);
            const headers = requestHeaders({ 'Content-Type': 'application/octet-stream', Accept: 'application/json' });
            let response;
            try {
                // eslint-disable-next-line no-await-in-loop -- one piece after the other: the order is the file
                response = await fetch(`${path}/parts/${part}`, { method: 'PUT', headers, credentials: 'same-origin', body: piece, signal });
            } catch (failure) {
                throw signal?.aborted ? failure : new ApiError(0, { code: 'network' });
            }
            if (!response.ok) {
                // eslint-disable-next-line no-await-in-loop
                throw new ApiError(response.status, await response.json().catch(() => ({})));
            }
            onProgress?.(part / announced.parts);
        }
        return (await api('POST', `${path}/complete`)).data;
    } catch (failure) {
        // A refused file is already thrown away by the server; a stopped one is ours to remove.
        api('DELETE', path).catch(() => {});
        throw failure;
    }
}

/**
 * A file to choose and send: the button, then the bar while it goes, then
 * its name. `onSent` gets the ready file.
 */
export function FileSender({ base, kind, label, onSent, disabled }) {
    const input = useRef(null);
    const stop = useRef(null);
    const [state, setState] = useState(null);
    const limits = FILE_KINDS[kind];

    const choose = async (event) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) {
            return;
        }
        if (file.size > limits.max * 1024 * 1024) {
            setState({ error: __('This file is too large: :max MB at most.', { max: limits.max }) });
            return;
        }
        stop.current = new AbortController();
        setState({ name: file.name, progress: 0 });
        try {
            const sent = await sendFile(base, kind, file, (progress) => setState({ name: file.name, progress }), stop.current.signal);
            setState(null);
            onSent(sent);
        } catch (failure) {
            // What the bytes are did not match what was asked for: said in plain words, by kind.
            const refused = {
                video: __('This file is not a video (MP4, MOV, WEBM or MKV).'),
                audio: __('This file is not an audio (MP3, M4A, WAV, OGG or AAC).'),
                document: __('This file is not a PDF.'),
                attachment: __('This kind of file is not accepted.'),
            }[kind];
            const error = failure.status === 409 ? __('The storage of your company is full.') : failure.status === 422 ? refused : humanError(failure);
            setState(stop.current.signal.aborted ? null : { error });
        }
    };

    return (
        <div className="grid gap-1.5">
            <input ref={input} type="file" accept={limits.accept} className="sr-only" tabIndex={-1} onChange={choose} data-testid={`file-${kind}`} />
            {state?.name
                ? (
                    <div className="grid gap-1.5 rounded-md border border-[var(--ds-border-strong)] px-3 py-2" role="status">
                        <div className="flex items-center gap-2 text-sm">
                            <Upload className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                            <span className="min-w-0 flex-1 truncate">{state.name}</span>
                            <span className="text-xs text-[var(--ds-text-secondary)]">{Math.round(state.progress * 100)} %</span>
                            <Button type="button" variant="ghost" size="icon-xs" aria-label={__('Stop the sending')} onClick={() => stop.current?.abort()}><X /></Button>
                        </div>
                        <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]" aria-hidden>
                            <div className="h-full rounded-full bg-[var(--ds-brand)] transition-[width] duration-300" style={{ width: `${Math.round(state.progress * 100)}%` }} />
                        </div>
                    </div>
                )
                : (
                    <Button type="button" variant="outline" className="justify-self-start" disabled={disabled} onClick={() => input.current?.click()}>
                        <Paperclip />{label}
                    </Button>
                )}
            {state?.error && <p className="text-xs text-[var(--ds-danger)]" role="alert">{state.error}</p>}
        </div>
    );
}
