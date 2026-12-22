import { useCallback, useEffect, useRef, useState } from 'react';
import { IconMicrophone as Mic, IconMicrophoneOff as MicOff, IconDeviceDesktop as Monitor, IconPlayerPause as Pause, IconPlayerPlay as Play, IconRotate as RotateCcw, IconSparkles as Sparkles, IconSquare as Square, IconVolume as Volume2, IconVolumeOff as VolumeX } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { VideoFile } from '../media/VideoFile.jsx';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Alert, Badge } from '../ui/misc';
import { Switch } from '../ui/switch';

function pickRecorderMime() {
    if (typeof MediaRecorder === 'undefined') return '';
    const candidates = [
        'video/webm;codecs=vp9,opus',
        'video/webm;codecs=vp8,opus',
        'video/webm;codecs=vp9',
        'video/webm',
    ];
    return candidates.find((m) => MediaRecorder.isTypeSupported(m)) || '';
}

function formatClock(sec) {
    const s = Math.max(0, Math.floor(sec));
    const m = Math.floor(s / 60);
    const r = s % 60;
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`;
}

function formatSize(bytes) {
    if (!bytes) return '0 o';
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1).replace('.', ',')} Mo`;
    return `${Math.round(bytes / 1024)} Ko`;
}

/**
 * Native 60 fps Chrome tab / window capture right inside DemoBox (zero extension required,
 * zero Cloudflare / datacenter blocks). Produces a real WebM video file fed straight into
 * DemoBox's Video Vision Engine (Astra 6.3) & Studio montage.
 */
export function ChromeTabCaptureDialog({ open, onOpenChange, onRecorded }) {
    const [phase, setPhase] = useState('idle'); // idle | recording | paused | review
    const [includeMic, setIncludeMic] = useState(true);
    const [includeTabAudio, setIncludeTabAudio] = useState(true);
    const [autoTrainingPrompt, setAutoTrainingPrompt] = useState(true);
    const [elapsed, setElapsed] = useState(0);
    const [error, setError] = useState('');
    const [recordedFile, setRecordedFile] = useState(null);
    const [previewUrl, setPreviewUrl] = useState(null);

    const liveVideoRef = useRef(null);
    const recorderRef = useRef(null);
    const streamsRef = useRef([]);
    const audioCtxRef = useRef(null);
    const chunksRef = useRef([]);
    const timerRef = useRef(null);

    const cleanupMedia = useCallback(() => {
        if (timerRef.current) {
            clearInterval(timerRef.current);
            timerRef.current = null;
        }
        if (recorderRef.current && recorderRef.current.state !== 'inactive') {
            try { recorderRef.current.stop(); } catch { /* noop */ }
        }
        recorderRef.current = null;
        streamsRef.current.forEach((s) => s.getTracks().forEach((t) => t.stop()));
        streamsRef.current = [];
        if (audioCtxRef.current) {
            audioCtxRef.current.close().catch(() => {});
            audioCtxRef.current = null;
        }
        if (liveVideoRef.current) {
            liveVideoRef.current.srcObject = null;
        }
    }, []);

    const resetAll = useCallback(() => {
        cleanupMedia();
        setPhase('idle');
        setElapsed(0);
        setError('');
        setRecordedFile(null);
        setPreviewUrl((prev) => {
            if (prev) URL.revokeObjectURL(prev);
            return null;
        });
    }, [cleanupMedia]);

    useEffect(() => {
        if (!open) {
            resetAll();
        }
    }, [open, resetAll]);

    useEffect(() => () => {
        cleanupMedia();
        if (previewUrl) URL.revokeObjectURL(previewUrl);
    }, [cleanupMedia]); // eslint-disable-line react-hooks/exhaustive-deps

    const stopRecording = useCallback(() => {
        if (timerRef.current) {
            clearInterval(timerRef.current);
            timerRef.current = null;
        }
        const rec = recorderRef.current;
        if (rec && rec.state !== 'inactive') {
            try { rec.stop(); } catch { /* noop */ }
        }
    }, []);

    const startRecording = async () => {
        setError('');
        if (!navigator?.mediaDevices?.getDisplayMedia) {
            setError(__('Your browser does not support screen/tab capture. Use Chrome or Edge on desktop.'));
            return;
        }

        try {
            const displayStream = await navigator.mediaDevices.getDisplayMedia({
                video: {
                    frameRate: { ideal: 30, max: 60 },
                    width: { ideal: 1920 },
                    height: { ideal: 1080 },
                    displaySurface: 'browser',
                },
                audio: includeTabAudio,
                preferCurrentTab: false,
            });
            streamsRef.current.push(displayStream);

            let micStream = null;
            if (includeMic && navigator?.mediaDevices?.getUserMedia) {
                try {
                    micStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                    streamsRef.current.push(micStream);
                } catch {
                    // Proceed cleanly without mic if user denied microphone permission.
                }
            }

            const videoTracks = displayStream.getVideoTracks();
            const audioTracks = [];
            const tabAudio = displayStream.getAudioTracks();
            const micAudio = micStream ? micStream.getAudioTracks() : [];

            if (tabAudio.length > 0 && micAudio.length > 0 && typeof AudioContext !== 'undefined') {
                const ctx = new AudioContext();
                audioCtxRef.current = ctx;
                const dest = ctx.createMediaStreamDestination();
                ctx.createMediaStreamSource(new MediaStream(tabAudio)).connect(dest);
                ctx.createMediaStreamSource(new MediaStream(micAudio)).connect(dest);
                audioTracks.push(...dest.stream.getAudioTracks());
            } else if (micAudio.length > 0) {
                audioTracks.push(...micAudio);
            } else if (tabAudio.length > 0) {
                audioTracks.push(...tabAudio);
            }

            const combined = new MediaStream([...videoTracks, ...audioTracks]);
            chunksRef.current = [];
            const mime = pickRecorderMime();
            const recorder = mime
                ? new MediaRecorder(combined, { mimeType: mime, videoBitsPerSecond: 4_000_000 })
                : new MediaRecorder(combined);
            recorderRef.current = recorder;

            recorder.ondataavailable = (evt) => {
                if (evt.data && evt.data.size > 0) {
                    chunksRef.current.push(evt.data);
                }
            };

            recorder.onstop = () => {
                const blob = new Blob(chunksRef.current, { type: mime || 'video/webm' });
                const stamp = new Date().toISOString().replace(/[:.]/g, '-').slice(0, 16);
                const file = new File([blob], `capture-chrome-${stamp}.webm`, { type: 'video/webm' });
                const url = URL.createObjectURL(blob);
                streamsRef.current.forEach((s) => s.getTracks().forEach((t) => t.stop()));
                streamsRef.current = [];
                if (audioCtxRef.current) {
                    audioCtxRef.current.close().catch(() => {});
                    audioCtxRef.current = null;
                }
                if (liveVideoRef.current) {
                    liveVideoRef.current.srcObject = null;
                }
                setRecordedFile(file);
                setPreviewUrl((prev) => {
                    if (prev) URL.revokeObjectURL(prev);
                    return url;
                });
                setPhase('review');
            };

            videoTracks[0].addEventListener('ended', () => {
                stopRecording();
            });

            recorder.start(500);
            setElapsed(0);
            setPhase('recording');

            requestAnimationFrame(() => {
                if (liveVideoRef.current) {
                    liveVideoRef.current.srcObject = displayStream;
                }
            });

            timerRef.current = setInterval(() => {
                setElapsed((t) => t + 1);
            }, 1000);
        } catch (err) {
            cleanupMedia();
            if (err?.name !== 'NotAllowedError') {
                setError(err?.message || __('Unable to start browser capture.'));
            }
        }
    };

    const togglePause = () => {
        const rec = recorderRef.current;
        if (!rec) return;
        if (rec.state === 'recording') {
            rec.pause();
            if (timerRef.current) {
                clearInterval(timerRef.current);
                timerRef.current = null;
            }
            setPhase('paused');
        } else if (rec.state === 'paused') {
            rec.resume();
            timerRef.current = setInterval(() => setElapsed((t) => t + 1), 1000);
            setPhase('recording');
        }
    };

    const sendToChat = () => {
        if (!recordedFile) return;
        const prompt = autoTrainingPrompt
            ? 'Analyse cette capture Chrome avec le moteur de visionnage en mode formation (étapes, gestes précis, points de vigilance, script voix off et quiz), puis prépare le module vidéo.'
            : '';
        onRecorded?.(recordedFile, prompt);
        onOpenChange(false);
    };

    const activeRecording = phase === 'recording' || phase === 'paused';

    return (
        <Dialog open={open} onOpenChange={(next) => !activeRecording && onOpenChange(next)}>
            <DialogContent
                title={__('Record a Chrome tab')}
                description={__('Capture any tab where you are already signed in — native 60 fps, zero Cloudflare blocks, ready for AI watching and studio editing.')}
                className={phase === 'idle' ? 'max-w-lg' : 'max-w-2xl'}
            >
                <div className="grid gap-4" data-testid="chrome-tab-capture-dialog">
                    {error && <Alert variant="destructive">{error}</Alert>}

                    {phase === 'idle' && (
                        <>
                            <div className="grid gap-2.5 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                                <label className="flex items-center justify-between gap-3 text-sm">
                                    <span className="flex items-center gap-2.5">
                                        {includeMic ? <Mic className="size-4 text-[var(--ds-brand)]" aria-hidden /> : <MicOff className="size-4 text-[var(--ds-text-muted)]" aria-hidden />}
                                        <span>
                                            <span className="block font-medium text-[var(--ds-text-primary)]">{__('Record my microphone')}</span>
                                            <span className="block text-xs text-[var(--ds-text-secondary)]">{__('Comment your actions live so the AI captures your explanations.')}</span>
                                        </span>
                                    </span>
                                    <Switch checked={includeMic} onCheckedChange={setIncludeMic} />
                                </label>
                                <label className="flex items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] pt-2.5 text-sm">
                                    <span className="flex items-center gap-2.5">
                                        {includeTabAudio ? <Volume2 className="size-4 text-[var(--ds-text-secondary)]" aria-hidden /> : <VolumeX className="size-4 text-[var(--ds-text-muted)]" aria-hidden />}
                                        <span>
                                            <span className="block font-medium text-[var(--ds-text-primary)]">{__('Include tab audio')}</span>
                                            <span className="block text-xs text-[var(--ds-text-secondary)]">{__('Useful for product sounds, notifications, or voice demos.')}</span>
                                        </span>
                                    </span>
                                    <Switch checked={includeTabAudio} onCheckedChange={setIncludeTabAudio} />
                                </label>
                                <label className="flex items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] pt-2.5 text-sm">
                                    <span className="flex items-center gap-2.5">
                                        <Sparkles className="size-4 text-[var(--ds-brand)]" aria-hidden />
                                        <span>
                                            <span className="block font-medium text-[var(--ds-text-primary)]">{__('Prepare training prompt automatically')}</span>
                                            <span className="block text-xs text-[var(--ds-text-secondary)]">{__('Pre-fills the chat to launch AI video watching, chapters, and quiz right away.')}</span>
                                        </span>
                                    </span>
                                    <Switch checked={autoTrainingPrompt} onCheckedChange={setAutoTrainingPrompt} />
                                </label>
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-1">
                                <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                                    {__('Cancel')}
                                </Button>
                                <Button type="button" onClick={startRecording} data-testid="chrome-capture-start">
                                    <Monitor className="size-4" aria-hidden />
                                    {__('Pick a tab and record')}
                                </Button>
                            </div>
                        </>
                    )}

                    {activeRecording && (
                        <>
                            <div className="relative overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-0)]">
                                <video
                                    ref={liveVideoRef}
                                    autoPlay
                                    muted
                                    playsInline
                                    className="aspect-video w-full object-contain"
                                />
                                <div
                                    className="absolute left-3 top-3 inline-flex items-center gap-2 rounded-full bg-[var(--ds-surface-glass)] px-3 py-1 text-xs font-medium text-[var(--ds-text-primary)] backdrop-blur-xs"
                                    style={{ boxShadow: 'var(--ds-shadow-panel-sm)' }}
                                >
                                    <span className={cn('size-2 rounded-full', phase === 'recording' ? 'animate-pulse bg-[var(--ds-danger)]' : 'bg-[var(--ds-yellow)]')} />
                                    <span>{phase === 'recording' ? __('Recording') : __('Paused')}</span>
                                    <span className="font-mono tabular-nums">{formatClock(elapsed)}</span>
                                </div>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <Button type="button" variant="outline" onClick={togglePause}>
                                    {phase === 'recording' ? <Pause className="size-4" aria-hidden /> : <Play className="size-4" aria-hidden />}
                                    {phase === 'recording' ? __('Pause') : __('Resume')}
                                </Button>
                                <Button type="button" variant="destructive" onClick={stopRecording} data-testid="chrome-capture-stop">
                                    <Square className="size-3.5 fill-current" aria-hidden />
                                    {__('Stop recording')}
                                </Button>
                            </div>
                        </>
                    )}

                    {phase === 'review' && recordedFile && (
                        <>
                            <div className="overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-0)]">
                                <VideoFile src={previewUrl || undefined} ratio={16 / 9} className="rounded-none border-0" />
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                    <Badge variant="outline">WEBM</Badge>
                                    <span>{formatClock(elapsed)}</span>
                                    <span>·</span>
                                    <span>{formatSize(recordedFile.size)}</span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Button type="button" variant="outline" onClick={resetAll}>
                                        <RotateCcw className="size-3.5" aria-hidden />
                                        {__('Record again')}
                                    </Button>
                                    <Button type="button" onClick={sendToChat} data-testid="chrome-capture-send">
                                        <Sparkles className="size-4" aria-hidden />
                                        {__('Use in chat')}
                                    </Button>
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
