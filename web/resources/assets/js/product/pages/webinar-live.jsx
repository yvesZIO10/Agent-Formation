import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import {
    ArrowLeft, CheckCircle2, ChevronLeft, ChevronRight, ExternalLink, Hand, Mic, MicOff, PhoneOff, Play, Radio, Send, Sparkles,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, cn, humanError } from '../lib';
import { accentStyle, useSession } from '../shell';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { Badge, Card } from '../ui/misc';

/** Wait until ICE candidates are gathered into localDescription (GPT-Live does not use trickle ICE). */
const gathered = (pc) => new Promise((resolve) => {
    if (pc.iceGatheringState === 'complete') {
        resolve();
        return;
    }
    const onChange = () => {
        if (pc.iceGatheringState === 'complete') {
            pc.removeEventListener('icegatheringstatechange', onChange);
            resolve();
        }
    };
    pc.addEventListener('icegatheringstatechange', onChange);
    setTimeout(() => {
        pc.removeEventListener('icegatheringstatechange', onChange);
        resolve();
    }, 3000);
});

/**
 * Interactive AI-hosted Live Webinar Room (`/w/:slug/live?token=...` and `/app/webinars/:id/rehearsal`) (Lot 10, PR 3).
 *
 * - Main 16:9 stage driven in real time by GPT-Live stage tools (`go_to_slide`, `play_demo_video`,
 *   `pause_demo_video`, `launch_poll`, `show_cta`, `conclude_webinar`).
 * - Real WebRTC GPT-Live (`gpt-live-1.1`) audio presenter with natural barge-in / voice interruption,
 *   live subtitles, "Ask a question" interrupt button, written Q&A panel, live poll voting and CTA tracking.
 */
export function WebinarLiveRoom({ dryRun = false }) {
    const { slug, id } = useParams();
    const [search] = useSearchParams();
    const token = search.get('token') || '';
    const session = useSession();
    const workspaceId = session?.workspace?.id;

    const apiPrefix = dryRun
        ? `/api/workspaces/${workspaceId}/webinars/${id}/rehearsal`
        : `/api/public/webinars/${encodeURIComponent(slug || '')}/live`;

    const [room, setRoom] = useState(null);
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(true);

    const [slideIndex, setSlideIndex] = useState(0);
    const [polls, setPolls] = useState({});
    const [turns, setTurns] = useState([]);
    const [ctaOverlay, setCtaOverlay] = useState(false);
    const [concluded, setConcluded] = useState(null);
    const [chatText, setChatText] = useState('');
    const [sendingChat, setSendingChat] = useState(false);

    // Live GPT-Live WebRTC runtime state.
    const [liveState, setLiveState] = useState('idle'); // idle | connecting | listening | speaking | working | error
    const [muted, setMuted] = useState(false);
    const [subtitle, setSubtitle] = useState(null);
    const [liveError, setLiveError] = useState(null);

    const videoRef = useRef(null);
    const transportRef = useRef(null);
    const mutedRef = useRef(false);
    mutedRef.current = muted;
    const slideIndexRef = useRef(0);
    slideIndexRef.current = slideIndex;

    // Load room state.
    useEffect(() => {
        if (dryRun && !workspaceId) {
            return;
        }
        let alive = true;
        setLoading(true);
        const stateUrl = dryRun
            ? `${apiPrefix}/state`
            : `${apiPrefix}/state?token=${encodeURIComponent(token)}`;
        api('GET', stateUrl)
            .then((res) => {
                if (!alive) return;
                const d = res.data;
                setRoom(d);
                setPolls(d.polls || {});
                setTurns(d.turns || []);
                setError(null);
            })
            .catch((e) => alive && setError(e))
            .finally(() => alive && setLoading(false));
        return () => { alive = false; };
    }, [apiPrefix, dryRun, token, workspaceId]);

    const sendDc = useCallback((evt) => {
        const dc = transportRef.current?.dc;
        if (dc && dc.readyState === 'open') {
            try {
                dc.send(JSON.stringify(evt));
                return true;
            } catch {
                return false;
            }
        }
        return false;
    }, []);

    const stopLive = useCallback(() => {
        const rt = transportRef.current;
        if (!rt) {
            setLiveState('idle');
            return;
        }
        rt.disposed = true;
        clearTimeout(rt.quiet);
        clearTimeout(rt.reconnectTimer);
        try {
            if (rt.dc?.readyState === 'open') {
                rt.dc.send(JSON.stringify({ type: 'session.close' }));
            }
        } catch { /* ignore */ }
        rt.mic?.getTracks().forEach((t) => t.stop());
        try { rt.dc?.close(); } catch { /* ignore */ }
        try { rt.pc?.close(); } catch { /* ignore */ }
        if (rt.audio) {
            rt.audio.srcObject = null;
        }
        transportRef.current = null;
        setLiveState('idle');
    }, []);

    useEffect(() => () => stopLive(), [stopLive]);

    useEffect(() => {
        const title = room?.webinar?.title;
        if (!title) return undefined;
        const previous = document.title;
        document.title = room?.company?.name ? `${title} — ${room.company.name}` : title;
        return () => { document.title = previous; };
    }, [room?.webinar?.title, room?.company?.name]);

    useEffect(() => {
        transportRef.current?.mic?.getAudioTracks().forEach((t) => {
            t.enabled = !muted;
        });
    }, [muted, liveState]);

    const applyStageCommand = useCallback((cmd) => {
        if (!cmd || !cmd.action) return;
        if (cmd.action === 'go_to_slide' && typeof cmd.position === 'number') {
            setSlideIndex(Math.max(0, cmd.position - 1));
            setCtaOverlay(false);
        } else if (cmd.action === 'play_video') {
            if (typeof cmd.position === 'number') {
                setSlideIndex(Math.max(0, cmd.position - 1));
            }
            setTimeout(() => {
                const v = videoRef.current;
                if (v) {
                    if (typeof cmd.start_sec === 'number' && cmd.start_sec >= 0) {
                        v.currentTime = cmd.start_sec;
                    }
                    v.play().catch(() => {});
                }
            }, 150);
        } else if (cmd.action === 'pause_video') {
            videoRef.current?.pause();
        } else if (cmd.action === 'launch_poll' && typeof cmd.position === 'number') {
            setSlideIndex(Math.max(0, cmd.position - 1));
        } else if (cmd.action === 'show_cta') {
            setCtaOverlay(true);
        } else if (cmd.action === 'conclude') {
            setConcluded(cmd.summary || __('Thank you for attending!'));
            setCtaOverlay(true);
        }
    }, []);

    const persistTurn = useCallback(async (kind, content) => {
        const text = String(content || '').trim();
        if (!text) return;
        try {
            const res = await api('POST', `${apiPrefix}/turns`, {
                ...(dryRun ? {} : { token }),
                kind,
                content: text,
                slide_position: slideIndexRef.current + 1,
            });
            if (res?.data) {
                setTurns((cur) => [...cur, res.data]);
            }
        } catch {
            // Best-effort transcript save.
        }
    }, [apiPrefix, dryRun, token]);

    const startLive = useCallback(async (attempt = 0) => {
        if (!room?.voice_available) {
            toast.error(__('AI voice presenter is not configured (OpenAI key missing). You can still navigate slides and use Q&A chat.'));
            return;
        }
        stopLive();
        setLiveError(null);
        setLiveState('connecting');

        const rt = {
            disposed: false,
            pc: null,
            dc: null,
            mic: null,
            audio: null,
            calls: [],
            said: { user: '', assistant: '' },
            quiet: null,
            reconnectTimer: null,
            wasConnected: false,
            attempt,
        };
        transportRef.current = rt;

        const scheduleReconnect = (reason) => {
            if (rt.disposed || transportRef.current !== rt) return;
            if (rt.attempt >= 2) {
                setLiveError(reason || __('Live audio connection interrupted. Click to reconnect.'));
                setLiveState('error');
                return;
            }
            setLiveError(__('Connection interrupted — reconnecting automatically…'));
            setLiveState('connecting');
            rt.reconnectTimer = setTimeout(() => {
                if (rt.disposed || transportRef.current !== rt) return;
                startLive(rt.attempt + 1);
            }, 1500);
        };

        try {
            if (!navigator.mediaDevices?.getUserMedia) {
                setLiveError(__('Microphone access is unavailable in this browser. You can still follow the slides and ask questions in the chat.'));
                setLiveState('error');
                return;
            }
            let mic;
            try {
                mic = await navigator.mediaDevices.getUserMedia({ audio: true });
            } catch (micErr) {
                if (rt.disposed) return;
                const name = micErr?.name || '';
                const msg = name === 'NotAllowedError' || name === 'PermissionDeniedError'
                    ? __('Microphone access was denied. Allow the microphone in your browser to speak with the presenter, or use written Q&A.')
                    : name === 'NotFoundError' || name === 'DevicesNotFoundError'
                        ? __('No microphone detected on this device. You can still follow the slides and ask questions in the chat.')
                        : name === 'NotReadableError' || name === 'TrackStartError'
                            ? __('Your microphone is currently busy in another app. Close it and try again.')
                            : __('Could not access the microphone. Check your browser permissions or use written Q&A.');
                setLiveError(msg);
                setLiveState('error');
                return;
            }
            if (rt.disposed) {
                mic.getTracks().forEach((t) => t.stop());
                return;
            }
            rt.mic = mic;
            mic.getAudioTracks().forEach((t) => { t.enabled = !mutedRef.current; });

            const pc = new RTCPeerConnection();
            rt.pc = pc;
            mic.getTracks().forEach((t) => pc.addTrack(t, mic));

            const audio = document.createElement('audio');
            audio.autoplay = true;
            rt.audio = audio;
            pc.ontrack = (ev) => {
                audio.srcObject = ev.streams[0];
            };
            pc.onconnectionstatechange = () => {
                if (rt.disposed) return;
                if (pc.connectionState === 'failed' || pc.connectionState === 'disconnected') {
                    scheduleReconnect(__('Audio connection lost.'));
                }
            };

            const dc = pc.createDataChannel('oai-events');
            rt.dc = dc;
            dc.onclose = () => {
                if (!rt.disposed && rt.wasConnected) {
                    scheduleReconnect(__('Live channel closed unexpectedly.'));
                }
            };
            dc.onerror = () => {
                if (!rt.disposed) {
                    scheduleReconnect(__('Live voice channel error.'));
                }
            };

            const runCalls = async (calls) => {
                setLiveState('working');
                for (const call of calls) {
                    let output;
                    try {
                        const res = await api('POST', `${apiPrefix}/tools`, {
                            ...(dryRun ? {} : { token }),
                            name: call.name,
                            arguments: call.arguments || '{}',
                        });
                        if (res?.data?.stage_command) {
                            applyStageCommand(res.data.stage_command);
                        }
                        output = typeof res?.output === 'string'
                            ? res.output
                            : JSON.stringify(res?.data?.output ?? { ok: true });
                    } catch (err) {
                        output = JSON.stringify({ error: humanError(err) });
                    }
                    sendDc({
                        type: 'response.item.create',
                        item: { type: 'function_call_output', call_id: call.call_id, output },
                    });
                }
                if (!rt.disposed) {
                    setLiveState('listening');
                    sendDc({ type: 'response.create' });
                }
            };

            dc.onmessage = (ev) => {
                if (rt.disposed) return;
                let evt;
                try {
                    evt = JSON.parse(ev.data);
                } catch {
                    return;
                }
                switch (evt.type) {
                    case 'session.started':
                        rt.wasConnected = true;
                        rt.attempt = 0;
                        setLiveError(null);
                        setLiveState('listening');
                        // Prompt the AI presenter to greet the attendee or seamlessly resume after reconnect.
                        sendDc({
                            type: 'session.thinking.append',
                            content: attempt > 0
                                ? `[Reconnexion] La connexion audio vient d'être rétablie sur la scène #${slideIndexRef.current + 1}. Reprends naturellement la présentation là où tu t'étais arrêté.`
                                : `[Début] Le participant vient d’entrer dans la salle. Accueille-le chaleureusement et commence la présentation sur la scène #${slideIndexRef.current + 1}.`,
                        });
                        sendDc({ type: 'response.create' });
                        break;
                    case 'session.input_transcript.delta':
                        rt.said.user += evt.delta || '';
                        if (rt.said.user.trim()) {
                            setSubtitle({ role: 'user', text: rt.said.user.trim() });
                        }
                        break;
                    case 'session.input_transcript.done':
                        if (rt.said.user.trim()) {
                            persistTurn('participant_q', rt.said.user);
                        }
                        rt.said.user = '';
                        break;
                    case 'session.output_transcript.delta':
                        rt.said.assistant += evt.delta || '';
                        if (rt.said.assistant.trim()) {
                            setSubtitle({ role: 'assistant', text: rt.said.assistant.trim() });
                        }
                        setLiveState('speaking');
                        clearTimeout(rt.quiet);
                        rt.quiet = setTimeout(() => {
                            if (!rt.disposed) setLiveState('listening');
                        }, 1200);
                        break;
                    case 'session.output_transcript.done':
                        if (rt.said.assistant.trim()) {
                            persistTurn('presenter_a', rt.said.assistant);
                        }
                        rt.said.assistant = '';
                        break;
                    case 'response.event': {
                        const inner = evt.event || {};
                        if (inner.type === 'response.output_item.done' && inner.item?.type === 'function_call') {
                            rt.calls.push(inner.item);
                        } else if (inner.type === 'response.completed' || inner.type === 'response.incomplete' || inner.type === 'response.failed') {
                            const pending = rt.calls;
                            rt.calls = [];
                            if (pending.length > 0) {
                                runCalls(pending);
                            } else if (inner.type === 'response.failed' && inner.response?.status_details?.error?.message) {
                                setLiveError(inner.response.status_details.error.message);
                            }
                        }
                        break;
                    }
                    case 'session.closed':
                    case 'session.ended':
                    case 'session.expired':
                        if (!rt.disposed && rt.wasConnected) {
                            scheduleReconnect(__('Live session expired.'));
                        }
                        break;
                    case 'error':
                        setLiveError(evt.error?.message || __('Live voice error.'));
                        setLiveState('error');
                        break;
                    default:
                }
            };

            const offer = await pc.createOffer();
            await pc.setLocalDescription(offer);
            await gathered(pc);
            if (rt.disposed) return;

            const rawSdp = pc.localDescription?.sdp || offer.sdp || '';
            if (!rawSdp.trim()) {
                if (!rt.disposed) {
                    setLiveError(__('Could not initialize live audio in this browser. You can still navigate slides and use written Q&A.'));
                    setLiveState('error');
                }
                return;
            }

            const answer = await api('POST', `${apiPrefix}/session`, {
                ...(dryRun ? {} : { token }),
                sdp: rawSdp,
            });
            if (rt.disposed) return;
            await pc.setRemoteDescription({ type: 'answer', sdp: answer.sdp });
        } catch (err) {
            if (!rt.disposed) {
                setLiveError(err?.code === 'voice_unavailable' && err?.message ? err.message : humanError(err));
                setLiveState('error');
            }
        }
    }, [apiPrefix, applyStageCommand, dryRun, persistTurn, room?.voice_available, sendDc, stopLive, token]);

    const sendWrittenQuestion = async (e) => {
        e.preventDefault();
        const q = chatText.trim();
        if (!q || sendingChat) return;
        setSendingChat(true);
        try {
            await persistTurn('participant_q', q);
            setChatText('');
            if (liveState !== 'idle' && liveState !== 'error') {
                sendDc({
                    type: 'session.thinking.append',
                    content: `[Question écrite du participant] ${q} — Interromps brièvement la présentation, réponds clairement à cette question puis propose de reprendre la scène #${slideIndexRef.current + 1}.`,
                });
                sendDc({ type: 'response.create' });
            }
        } finally {
            setSendingChat(false);
        }
    };

    const votePoll = async (slideId, optionIndex) => {
        if (dryRun) {
            setPolls((cur) => {
                const prev = cur[slideId] || { counts: {}, total: 0, my_vote: null };
                const counts = { ...(prev.counts || {}) };
                if (prev.my_vote !== null && prev.my_vote !== undefined && (counts[prev.my_vote] || 0) > 0) {
                    counts[prev.my_vote] -= 1;
                }
                counts[optionIndex] = (counts[optionIndex] || 0) + 1;
                const total = Object.values(counts).reduce((a, b) => a + b, 0);
                return { ...cur, [slideId]: { counts, total, my_vote: optionIndex } };
            });
            toast.success(__('Poll vote simulated in rehearsal mode.'));
            return;
        }
        try {
            const res = await api('POST', `${apiPrefix}/polls/${slideId}/vote`, { token, option_index: optionIndex });
            setPolls((cur) => ({ ...cur, [slideId]: res.data }));
            toast.success(__('Vote recorded.'));
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const triggerCta = async (url) => {
        if (!dryRun && token) {
            api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/cta-click`, { token }).catch(() => {});
        }
        if (url) {
            window.open(url, '_blank', 'noopener,noreferrer');
        }
    };

    const requestConclusion = async () => {
        if (liveState !== 'idle' && liveState !== 'error') {
            sendDc({
                type: 'session.thinking.append',
                content: '[Fin demandée] Le participant souhaite terminer le webinaire maintenant. Fais une brève conclusion chaleureuse et appelle `conclude_webinar`.',
            });
            sendDc({ type: 'response.create' });
        } else {
            try {
                const res = await api('POST', `${apiPrefix}/tools`, {
                    ...(dryRun ? {} : { token }),
                    name: 'conclude_webinar',
                    arguments: { summary: __('Session ended by participant.') },
                });
                if (res?.data?.stage_command) {
                    applyStageCommand(res.data.stage_command);
                }
            } catch { /* ignore */ }
            stopLive();
        }
    };

    if (loading) {
        return <div className="mx-auto max-w-5xl p-8"><Loading /></div>;
    }

    if (error || !room) {
        return (
            <div className="mx-auto max-w-lg p-8">
                <EmptyState icon={Radio} title={__('Access unavailable')}>
                    {__('This live room link is invalid or expired. Register on the webinar page to receive a fresh access link.')}
                </EmptyState>
            </div>
        );
    }

    const slides = room.slides || [];
    const currentSlide = slides[slideIndex] || null;
    const pollTally = currentSlide ? polls[currentSlide.id] : null;
    const cta = room.webinar.cta;

    return (
        <div className={cn('flex flex-col bg-bg text-label-1', dryRun ? 'min-h-0' : 'min-h-screen')} data-testid="webinar-live-room">
            {room.company?.accent && <style>{accentStyle(room.company.accent)}</style>}

            <header className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline bg-surface px-5 py-3">
                <div className="flex min-w-0 items-center gap-3">
                    {dryRun && (
                        <Button variant="ghost" size="sm" asChild>
                            <Link to={`/app/webinars/${id}`}><ArrowLeft className="size-4" />{__('Studio')}</Link>
                        </Button>
                    )}
                    {room.company?.logo_url && (
                        <img src={room.company.logo_url} alt={room.company.name} className="h-8 w-auto max-w-36 rounded bg-white object-contain p-1" />
                    )}
                    <div className="min-w-0">
                        <h1 className="truncate font-serif text-base font-semibold">{room.webinar.title}</h1>
                        <p className="text-xs text-label-2">{room.company?.name} · {room.participant?.name}</p>
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    <Badge variant={dryRun ? 'warning' : 'success'}>
                        <Radio className="size-3" />
                        {dryRun ? __('Creator rehearsal') : __('AI Live Room')}
                    </Badge>
                    {slides.length > 0 && (
                        <Badge variant="outline" className="tabular-nums">
                            {slideIndex + 1} / {slides.length}
                        </Badge>
                    )}
                    <Button variant="outline" size="sm" onClick={requestConclusion}>
                        <PhoneOff className="size-3.5" />{__('End session')}
                    </Button>
                </div>
            </header>

            <div className={cn('mx-auto grid w-full max-w-7xl flex-1 gap-4 p-4 pb-8 lg:grid-cols-[minmax(0,1fr)_360px]', dryRun && 'px-0')}>
                {/* Main Interactive Stage */}
                <section className="flex flex-col gap-3">
                    <Card className="relative flex min-h-[340px] flex-1 flex-col justify-between overflow-hidden p-6 sm:p-8 lg:min-h-[380px]" data-testid="webinar-stage">
                        {concluded ? (
                            <div className="my-auto grid justify-items-center gap-4 text-center">
                                <CheckCircle2 className="size-12 text-success" />
                                <h2 className="font-serif text-2xl font-semibold">{__('Thank you for participating!')}</h2>
                                <p className="max-w-lg text-sm text-muted-foreground">{concluded}</p>
                                {cta?.label && (
                                    <Button onClick={() => triggerCta(cta.url)}>
                                        <ExternalLink className="size-4" />{cta.label}
                                    </Button>
                                )}
                            </div>
                        ) : currentSlide ? (
                            <div className="my-auto grid gap-6">
                                <div className="flex items-center gap-2">
                                    <Badge variant="outline">{__('Scene :n', { n: slideIndex + 1 })}</Badge>
                                    <span className="text-xs text-label-3">{currentSlide.title}</span>
                                </div>

                                {currentSlide.kind === 'slide' && (
                                    <div className="grid gap-4">
                                        <h2 className="font-serif text-2xl font-semibold sm:text-3xl">
                                            {currentSlide.content?.heading || currentSlide.title}
                                        </h2>
                                        {currentSlide.content?.bullets?.length > 0 && (
                                            <ul className="grid gap-2.5 text-base text-label-2">
                                                {currentSlide.content.bullets.map((b, i) => (
                                                    <li key={i} className="flex items-start gap-2.5">
                                                        <span className="mt-2 size-2 shrink-0 rounded-full bg-primary" />
                                                        <span>{b}</span>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                        {currentSlide.content?.highlight && (
                                            <div className="rounded-lg border border-primary/20 bg-primary/5 p-4 text-sm font-medium text-label-1">
                                                {currentSlide.content.highlight}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {currentSlide.kind === 'tutorial_video' && (
                                    <div className="grid gap-3">
                                        <h2 className="font-serif text-xl font-semibold">{currentSlide.title}</h2>
                                        {currentSlide.video_url ? (
                                            <video
                                                ref={videoRef}
                                                src={currentSlide.video_url}
                                                controls
                                                playsInline
                                                className="aspect-video w-full rounded-lg bg-black"
                                            />
                                        ) : (
                                            <div className="grid aspect-video place-items-center rounded-lg border border-dashed border-stroke text-sm text-muted-foreground">
                                                {__('No video attached to this demo scene yet.')}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {currentSlide.kind === 'poll' && (
                                    <div className="grid gap-4">
                                        <h2 className="font-serif text-2xl font-semibold">
                                            {currentSlide.content?.question || currentSlide.title}
                                        </h2>
                                        <div className="grid gap-2.5">
                                            {(currentSlide.content?.options || []).map((opt, idx) => {
                                                const count = pollTally?.counts?.[idx] ?? 0;
                                                const total = pollTally?.total ?? 0;
                                                const pct = total > 0 ? Math.round((count / total) * 100) : 0;
                                                const mine = pollTally?.my_vote === idx;
                                                return (
                                                    <button
                                                        key={idx}
                                                        type="button"
                                                        onClick={() => votePoll(currentSlide.id, idx)}
                                                        className={cn(
                                                            'relative overflow-hidden rounded-lg border p-3.5 text-left text-sm transition-colors',
                                                            mine ? 'border-primary bg-primary/10 font-medium' : 'border-hairline hover:bg-fill-1',
                                                        )}
                                                    >
                                                        {total > 0 && (
                                                            <span
                                                                aria-hidden
                                                                className="pointer-events-none absolute inset-y-0 left-0 bg-primary/10 transition-[width] duration-300"
                                                                style={{ width: `${pct}%` }}
                                                            />
                                                        )}
                                                        <div className="relative z-10 flex items-center justify-between gap-2">
                                                            <span>{opt}</span>
                                                            {total > 0 && <span className="tabular-nums text-xs text-label-2">{pct}% ({count})</span>}
                                                        </div>
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}

                                {currentSlide.kind === 'cta' && (
                                    <div className="grid justify-items-start gap-4">
                                        <h2 className="font-serif text-2xl font-semibold sm:text-3xl">
                                            {currentSlide.content?.heading || currentSlide.title}
                                        </h2>
                                        {currentSlide.content?.body && (
                                            <p className="max-w-xl text-sm text-muted-foreground">{currentSlide.content.body}</p>
                                        )}
                                        <Button onClick={() => triggerCta(currentSlide.content?.button_url || cta?.url)}>
                                            <ExternalLink className="size-4" />
                                            {currentSlide.content?.button_label || cta?.label || __('Continue')}
                                        </Button>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <p className="my-auto text-center text-sm text-muted-foreground">{__('No slide configured.')}</p>
                        )}

                        {ctaOverlay && !concluded && cta?.label && (
                            <div className="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-primary/25 bg-primary/5 p-4">
                                <div>
                                    <p className="text-sm font-semibold text-label-1">{cta.label}</p>
                                    {cta.description && <p className="text-xs text-muted-foreground">{cta.description}</p>}
                                </div>
                                <Button size="sm" onClick={() => triggerCta(cta.url)}>
                                    <ExternalLink className="size-3.5" />{cta.label}
                                </Button>
                            </div>
                        )}
                    </Card>

                    {/* Manual stage controls */}
                    {slides.length > 1 && (
                        <div className="flex items-center justify-between gap-2">
                            <Button variant="outline" size="sm" disabled={slideIndex === 0} onClick={() => setSlideIndex((i) => Math.max(0, i - 1))}>
                                <ChevronLeft className="size-4" />{__('Previous')}
                            </Button>
                            <div className="flex flex-wrap justify-center gap-1">
                                {slides.map((s, idx) => (
                                    <button
                                        key={s.id}
                                        type="button"
                                        onClick={() => setSlideIndex(idx)}
                                        className={cn('h-2 rounded-full transition-all', idx === slideIndex ? 'w-6 bg-primary' : 'w-2 bg-fill-3')}
                                        aria-label={s.title}
                                    />
                                ))}
                            </div>
                            <Button variant="outline" size="sm" disabled={slideIndex >= slides.length - 1} onClick={() => setSlideIndex((i) => Math.min(slides.length - 1, i + 1))}>
                                {__('Next')}<ChevronRight className="size-4" />
                            </Button>
                        </div>
                    )}
                </section>

                {/* Right Panel: AI Voice Presenter + Written Q&A */}
                <aside className="flex flex-col gap-3">
                    <Card className="grid gap-3 p-4" data-testid="webinar-ai-presenter">
                        <div className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2">
                                <span className={cn(
                                    'grid size-9 place-items-center rounded-full',
                                    liveState === 'speaking' ? 'bg-primary text-primary-foreground animate-pulse' : 'bg-fill-2 text-label-1',
                                )}>
                                    <Sparkles className="size-4" />
                                </span>
                                <div>
                                    <p className="text-sm font-semibold">{__('Live AI Presenter')}</p>
                                    <p className="text-xs text-label-2">
                                        {liveState === 'idle' && __('Ready to start')}
                                        {liveState === 'connecting' && __('Connecting audio…')}
                                        {liveState === 'listening' && __('Listening — speak anytime to interrupt')}
                                        {liveState === 'speaking' && __('Presenting — interrupt anytime')}
                                        {liveState === 'working' && __('Updating stage…')}
                                        {liveState === 'error' && (liveError || __('Connection interrupted'))}
                                    </p>
                                </div>
                            </div>
                        </div>

                        {subtitle?.text && (
                            <div className="rounded-lg bg-fill-1 p-2.5 text-xs leading-relaxed text-label-1">
                                <span className="font-semibold">{subtitle.role === 'user' ? room.participant?.name : __('AI Presenter')}: </span>
                                {subtitle.text}
                            </div>
                        )}

                        <div className="flex flex-wrap items-center gap-2">
                            {liveState === 'idle' || liveState === 'error' ? (
                                <Button className="flex-1" onClick={() => startLive(0)}>
                                    <Play className="size-4" />{__('Start AI presentation')}
                                </Button>
                            ) : (
                                <>
                                    <Button variant="outline" size="sm" onClick={() => setMuted((m) => !m)}>
                                        {muted ? <MicOff className="size-4" /> : <Mic className="size-4" />}
                                        {muted ? __('Unmute') : __('Mute')}
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            setMuted(false);
                                            sendDc({
                                                type: 'session.thinking.append',
                                                content: '[Main levée] Le participant vient de lever la main pour t’interrompre : arrête-toi poliment et invite-le à poser sa question.',
                                            });
                                            sendDc({ type: 'response.create' });
                                        }}
                                    >
                                        <Hand className="size-4" />{__('Interrupt')}
                                    </Button>
                                    <Button variant="ghost" size="sm" onClick={stopLive}>
                                        <PhoneOff className="size-4" />
                                    </Button>
                                </>
                            )}
                        </div>
                    </Card>

                    {/* Q&A Chat */}
                    <Card className="flex min-h-[260px] flex-1 flex-col p-4">
                        <h2 className="text-sm font-semibold">{__('Live Q&A')}</h2>
                        <div className="chat-scroll mt-3 flex-1 space-y-2.5 overflow-y-auto overscroll-contain pr-1 text-xs">
                            {turns.filter((t) => t.kind === 'participant_q' || t.kind === 'presenter_a').length === 0 ? (
                                <p className="text-muted-foreground">{__('Ask a question aloud or write it below at any time.')}</p>
                            ) : (
                                turns
                                    .filter((t) => t.kind === 'participant_q' || t.kind === 'presenter_a')
                                    .map((t) => (
                                        <div
                                            key={t.id}
                                            className={cn(
                                                'rounded-lg p-2.5',
                                                t.kind === 'participant_q' ? 'bg-fill-1 text-label-1' : 'bg-primary/10 text-label-1',
                                            )}
                                        >
                                            <p className="font-semibold text-[11px] text-label-2">{t.author_name}</p>
                                            <p className="mt-0.5 whitespace-pre-wrap">{t.content}</p>
                                        </div>
                                    ))
                            )}
                        </div>
                        <form className="mt-3 flex gap-1.5" onSubmit={sendWrittenQuestion}>
                            <Input
                                value={chatText}
                                onChange={(e) => setChatText(e.target.value)}
                                placeholder={__('Write a question…')}
                                maxLength={2000}
                            />
                            <Button type="submit" size="sm" busy={sendingChat} aria-label={__('Send')}>
                                <Send className="size-4" />
                            </Button>
                        </form>
                    </Card>
                </aside>
            </div>
        </div>
    );
}
