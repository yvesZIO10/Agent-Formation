import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import {
    ArrowLeft, Check, CheckCircle2, ChevronLeft, ChevronRight, Clock, ExternalLink, Globe, Link2, Loader2, MessageSquareText, Mic, MicOff, Pause, PhoneOff, Play, Radio, Send, Users, X,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, boot, cn, humanError } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';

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

function formatMmSs(totalSec) {
    const s = Math.max(0, Math.floor(totalSec));
    const m = Math.floor(s / 60);
    const r = s % 60;
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`;
}

function hostFromUrl(url, fallback) {
    if (!url) return fallback;
    try {
        return new URL(url).host;
    } catch {
        return fallback;
    }
}

/**
 * Animated 4-step Preparing Checklist screen shown while resources, content and live AI voice connect.
 */
function PreparingDemoScreen({ agentName, step, errorText, onRetryMic, onContinueText, isEmbed, onCloseEmbed }) {
    const steps = [
        { key: 'resources', label: __('Loading resources') },
        { key: 'content', label: __('Preparing content') },
        { key: 'agent', label: __('Connecting to agent') },
        { key: 'ready', label: __('Ready') },
    ];

    return (
        <div
            className={cn(
                'relative flex min-h-screen flex-col items-center justify-center bg-surface px-6 py-12 text-label-1',
                !isEmbed && 'bg-bg',
            )}
            data-testid="demo-preparing-screen"
        >
            {isEmbed && (
                <button
                    type="button"
                    onClick={onCloseEmbed}
                    aria-label={__('Close')}
                    className="absolute top-4 right-4 grid size-9 place-items-center rounded-full bg-fill-2 text-label-1 hover:bg-fill-3"
                >
                    <X className="size-4" />
                </button>
            )}

            <div className="grid w-full max-w-sm justify-items-center gap-6 text-center">
                <span className="demo-agent-orb size-28 rounded-full" aria-hidden />
                <div className="grid gap-1">
                    <h1 className="text-xl font-semibold tracking-tight text-label-1">{__('Preparing your demo')}</h1>
                    <p className="text-sm text-label-2">{agentName}</p>
                </div>

                <div className="grid w-full gap-3 text-left">
                    {steps.map((s, idx) => {
                        const done = step > idx;
                        const active = step === idx && !errorText;
                        return (
                            <div key={s.key} className="flex items-center justify-between gap-3 text-sm">
                                <div className="flex items-center gap-2.5">
                                    {done ? (
                                        <span className="grid size-5 place-items-center rounded-full border border-success text-success">
                                            <Check className="size-3" />
                                        </span>
                                    ) : active ? (
                                        <Loader2 className="size-5 animate-spin text-primary" />
                                    ) : (
                                        <span className="size-5 rounded-full border border-stroke" />
                                    )}
                                    <span className={cn(active ? 'font-medium text-label-1' : done ? 'text-label-2' : 'text-label-3')}>
                                        {s.label}
                                    </span>
                                </div>
                                {done && <span className="text-[11px] font-semibold tracking-wider text-label-3 uppercase">{__('Step done')}</span>}
                                {active && <span className="text-[11px] font-semibold tracking-wider text-primary uppercase">{__('In progress')}</span>}
                            </div>
                        );
                    })}
                </div>

                {errorText ? (
                    <div className="grid w-full gap-3 rounded-xl border border-hairline bg-fill-1/70 p-4 text-left">
                        <p className="text-xs leading-relaxed text-label-2">{errorText}</p>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button size="sm" onClick={onContinueText} className="flex-1" data-testid="continue-text-demo-btn">
                                {__('Join in text mode')}
                            </Button>
                            <Button size="sm" variant="outline" onClick={onRetryMic}>
                                {__('Retry mic')}
                            </Button>
                        </div>
                    </div>
                ) : (
                    <button
                        type="button"
                        onClick={onContinueText}
                        className="text-xs text-label-3 underline-offset-4 hover:text-label-1 hover:underline"
                    >
                        {__('Join without microphone (text chat)')}
                    </button>
                )}
            </div>
        </div>
    );
}

/**
 * Dark Cinematic Live AI Demo Visio Room (`/w/:slug/live?token=...` and `/app/webinars/:id/rehearsal`).
 *
 * - Animated 4-step preparing screen with auto WebRTC voice initiation (graceful text-mode fallback).
 * - Dark studio chrome (`LIVE` · `• REC` · live countdown timer), centered macOS browser window stage,
 *   switchable right panel (`People (2)`, `Transcript`, `Links`), and bottom control dock.
 */
export function WebinarLiveRoom({ dryRun = false }) {
    const { slug, id } = useParams();
    const [search] = useSearchParams();
    const token = search.get('token') || '';
    const isEmbed = search.get('embed') === '1';
    const session = useSession();
    const workspaceId = session?.workspace?.id;

    const apiPrefix = dryRun
        ? `/api/workspaces/${workspaceId}/webinars/${id}/rehearsal`
        : `/api/public/webinars/${encodeURIComponent(slug || '')}/live`;

    const [room, setRoom] = useState(null);
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(true);

    // Preparing flow: 0=loading resources, 1=preparing content, 2=connecting agent, 3=ready
    const [phase, setPhase] = useState('preparing'); // preparing | room
    const [prepStep, setPrepStep] = useState(0);
    const [prepError, setPrepError] = useState(null);

    // Visio room UI state
    const [sideTab, setSideTab] = useState('people'); // people | transcript | links
    const [slideIndex, setSlideIndex] = useState(0);
    const [polls, setPolls] = useState({});
    const [turns, setTurns] = useState([]);
    const [sharedLinks, setSharedLinks] = useState([]);
    const [unreadLinks, setUnreadLinks] = useState(false);
    const [ctaOverlay, setCtaOverlay] = useState(false);
    const [concluded, setConcluded] = useState(null);
    const [concluding, setConcluding] = useState(false);
    const [chatText, setChatText] = useState('');
    const [sendingChat, setSendingChat] = useState(false);
    const [paused, setPaused] = useState(false);
    const [remainingSec, setRemainingSec] = useState(900);

    // Live WebRTC GPT-Live runtime state
    const [liveState, setLiveState] = useState('idle'); // idle | connecting | listening | speaking | working | error
    const [muted, setMuted] = useState(false);
    const [subtitle, setSubtitle] = useState(null);
    const [liveError, setLiveError] = useState(null);

    const videoRef = useRef(null);
    const transcriptEndRef = useRef(null);
    const transportRef = useRef(null);
    const autoStartedRef = useRef(false);
    const mutedRef = useRef(false);
    mutedRef.current = muted || paused;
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
                setSharedLinks(d.participant?.shared_links || []);
                setRemainingSec((Number(d.webinar?.duration_min) || 15) * 60);
                setPrepStep(1);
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
        const agent = room?.webinar?.agent_name || 'Aria';
        document.title = `${__('Live demo with :agent', { agent })} — ${title}`;
        return () => { document.title = previous; };
    }, [room?.webinar?.title, room?.webinar?.agent_name]);

    useEffect(() => {
        transportRef.current?.mic?.getAudioTracks().forEach((t) => {
            t.enabled = !(muted || paused);
        });
    }, [muted, paused, liveState]);

    // Live countdown timer while in room & not concluded/paused.
    useEffect(() => {
        if (phase !== 'room' || concluded || paused) return undefined;
        const t = setInterval(() => {
            setRemainingSec((s) => (s > 0 ? s - 1 : 0));
        }, 1000);
        return () => clearInterval(t);
    }, [phase, concluded, paused]);

    // Auto-scroll transcript panel.
    useEffect(() => {
        if (sideTab === 'transcript') {
            transcriptEndRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
        }
    }, [turns.length, subtitle?.text, sideTab]);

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
        } else if (cmd.action === 'share_link' && cmd.link) {
            setSharedLinks((cur) => (cur.some((l) => l.url === cmd.link.url) ? cur : [...cur, cmd.link]));
            setUnreadLinks(true);
            toast.success(__('New link shared: :label', { label: cmd.link.label }));
        } else if (cmd.action === 'show_cta') {
            setCtaOverlay(true);
        } else if (cmd.action === 'conclude') {
            setConcluded({
                summary: cmd.summary || __('Thank you for joining this live demo!'),
                score: cmd.qualification_score ?? null,
                tier: cmd.qualification_tier ?? null,
            });
            if (Array.isArray(cmd.shared_links) && cmd.shared_links.length > 0) {
                setSharedLinks(cmd.shared_links);
            }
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
        } catch { /* best effort */ }
    }, [apiPrefix, dryRun, token]);

    const startLive = useCallback(async (attempt = 0) => {
        if (!room?.voice_available) {
            const msg = __('Live AI voice is not configured on this environment (OpenAI key missing). You can continue in text mode.');
            setLiveError(msg);
            setPrepError(msg);
            return;
        }
        stopLive();
        setLiveError(null);
        setPrepError(null);
        setLiveState('connecting');
        setPrepStep(2);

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
                setLiveError(reason || __('Live audio connection interrupted. Click the mic to reconnect.'));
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
                const msg = __('Microphone access is unavailable in this browser. Join in text mode to chat with the demo agent.');
                setLiveError(msg);
                setPrepError(msg);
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
                    ? __('Microphone access was denied. Allow your microphone to speak with the agent, or join in text mode.')
                    : name === 'NotFoundError' || name === 'DevicesNotFoundError'
                        ? __('No microphone detected on this device. You can join in text mode right away.')
                        : __('Could not access the microphone. Check permissions or join in text mode.');
                setLiveError(msg);
                setPrepError(msg);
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
                        setPrepError(null);
                        setPrepStep(4);
                        setPhase('room');
                        setLiveState('listening');
                        sendDc({
                            type: 'session.thinking.append',
                            content: attempt > 0
                                ? `[Reconnexion] La connexion audio vient d'être rétablie sur la scène #${slideIndexRef.current + 1}. Reprends naturellement la démo.`
                                : `[Début] Le prospect vient de rejoindre l'appel. Salue-le par son prénom, présente-toi brièvement et vérifie son contexte avant de dérouler la démo.`,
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
                const msg = __('Could not initialize live audio in this browser. Join in text mode instead.');
                setLiveError(msg);
                setPrepError(msg);
                setLiveState('error');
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
                const msg = err?.code === 'voice_unavailable' && err?.message ? err.message : humanError(err);
                setLiveError(msg);
                setPrepError(msg);
                setLiveState('error');
            }
        }
    }, [apiPrefix, applyStageCommand, dryRun, persistTurn, room?.voice_available, sendDc, stopLive, token]);

    // Automatically run preparing sequence once room state is loaded.
    useEffect(() => {
        if (!room || autoStartedRef.current) return undefined;
        autoStartedRef.current = true;
        const timer = setTimeout(() => {
            startLive(0);
        }, 450);
        return () => clearTimeout(timer);
    }, [room, startLive]);

    const sendWrittenQuestion = async (e) => {
        e.preventDefault();
        const q = chatText.trim();
        if (!q || sendingChat) return;
        setSendingChat(true);
        try {
            await persistTurn('participant_q', q);
            setChatText('');
            setSideTab('transcript');
            if (liveState !== 'idle' && liveState !== 'error') {
                sendDc({
                    type: 'session.thinking.append',
                    content: `[Question écrite du prospect] ${q} — Réponds clairement en t'appuyant sur la base de connaissances (via search_knowledge si nécessaire) puis continue la démo.`,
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
            toast.success(__('Poll vote simulated in test mode.'));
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

    const openSmartLink = (link) => {
        if (!link?.url) return;
        if (!dryRun && token) {
            api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/event`, {
                event: 'link_opened',
                token,
                meta: { link_id: link.id || '', label: link.label || '', url: link.url },
            }).catch(() => {});
            api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/cta-click`, { token }).catch(() => {});
        }
        window.open(link.url, '_blank', 'noopener,noreferrer');
    };

    const hangUp = async () => {
        if (concluding || concluded) return;
        setConcluding(true);
        stopLive();
        try {
            const res = await api('POST', `${apiPrefix}/tools`, {
                ...(dryRun ? {} : { token }),
                name: 'conclude_webinar',
                arguments: { summary: __('Call concluded by prospect.') },
            });
            if (res?.data?.stage_command) {
                applyStageCommand(res.data.stage_command);
            } else {
                setConcluded({ summary: __('Thank you for joining this live demo!'), score: null, tier: null });
            }
        } catch {
            setConcluded({ summary: __('Thank you for joining this live demo!'), score: null, tier: null });
        } finally {
            setConcluding(false);
        }
    };

    const closeEmbed = () => {
        stopLive();
        try {
            window.parent?.postMessage({ type: 'af-demo:close' }, '*');
        } catch { /* ignore */ }
    };

    if (loading && !room) {
        return <div className="grid min-h-screen place-items-center bg-[#0d0f12] p-8"><Loading /></div>;
    }

    if (error || !room) {
        return (
            <div className="grid min-h-screen place-items-center bg-bg p-8">
                <div className="w-full max-w-lg">
                    <EmptyState icon={Radio} title={__('Access unavailable')}>
                        {__('This live demo link is invalid or expired. Start again from the demo page.')}
                    </EmptyState>
                </div>
            </div>
        );
    }

    const agentName = room.webinar?.agent_name || 'Aria';
    if (phase === 'preparing') {
        return (
            <PreparingDemoScreen
                agentName={agentName}
                step={prepStep}
                errorText={prepError}
                isEmbed={isEmbed}
                onCloseEmbed={closeEmbed}
                onRetryMic={() => startLive(0)}
                onContinueText={() => {
                    stopLive();
                    setPrepStep(4);
                    setPhase('room');
                }}
            />
        );
    }

    const slides = room.slides || [];
    const currentSlide = slides[slideIndex] || null;
    const pollTally = currentSlide ? polls[currentSlide.id] : null;
    const cta = room.webinar.cta;
    const productHost = hostFromUrl(room.webinar.product_url, room.company?.name || room.webinar.slug);
    const participantName = room.participant?.name || __('Guest');
    const participantInitial = participantName.trim().charAt(0).toUpperCase() || 'P';
    const visibleTurns = turns.filter((t) => t.kind === 'participant_q' || t.kind === 'presenter_a');

    // Merge agent-shared links + configured smart links + CTA (deduped by URL)
    const allLinks = [];
    const seenUrls = new Set();
    [...sharedLinks, ...(room.webinar.smart_links || []), ...(cta?.url ? [{ id: 'cta', label: cta.label || __('Continue'), url: cta.url, description: cta.description || '' }] : [])].forEach((lk) => {
        if (!lk?.url || seenUrls.has(lk.url)) return;
        seenUrls.add(lk.url);
        allLinks.push({ ...lk, isShared: sharedLinks.some((s) => s.url === lk.url) });
    });

    const planLines = (room.webinar.demo_plan || '')
        .split('\n')
        .map((l) => l.trim())
        .filter(Boolean);

    const isVoiceConnected = liveState === 'listening' || liveState === 'speaking' || liveState === 'working';

    return (
        <div
            className={cn(
                'flex flex-col bg-[#0d0f12] text-white selection:bg-sky-500/30',
                dryRun ? 'min-h-[calc(100vh-4rem)] rounded-2xl overflow-hidden' : 'min-h-screen',
            )}
            data-testid="webinar-live-room"
        >
            {/* Top Dark Visio Bar */}
            <header className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <div className="flex min-w-0 items-center gap-3">
                    {dryRun && (
                        <Link
                            to={`/app/webinars/${id}`}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-white/10 bg-white/5 px-2.5 py-1.5 text-xs font-medium text-white/80 transition-colors hover:bg-white/10 hover:text-white"
                        >
                            <ArrowLeft className="size-3.5" />{__('Studio')}
                        </Link>
                    )}
                    <span className={cn('demo-agent-orb size-9 shrink-0 rounded-full', liveState === 'speaking' && 'demo-agent-orb-speaking')} aria-hidden />
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="truncate text-sm font-semibold text-white sm:text-base">
                                {__('Live demo with :agent', { agent: agentName })}
                            </h1>
                            <span className="rounded bg-[#ef4444] px-1.5 py-0.5 text-[10px] font-bold tracking-wider text-white uppercase">
                                LIVE
                            </span>
                            <span className="inline-flex items-center gap-1.5 text-[11px] font-semibold tracking-wider text-[#f87171]">
                                <span className="size-2 rounded-full bg-[#ef4444] animate-pulse" />
                                REC
                            </span>
                            {dryRun && (
                                <span className="rounded bg-amber-500/20 px-2 py-0.5 text-[10px] font-medium text-amber-300">
                                    {__('Test mode')}
                                </span>
                            )}
                        </div>
                        <div className="mt-0.5 flex items-center gap-3 text-xs text-white/55 tabular-nums">
                            <span className="inline-flex items-center gap-1">
                                <Clock className="size-3" />
                                {__(':time left', { time: formatMmSs(remainingSec) })}
                            </span>
                            <span className="hidden truncate sm:inline">{room.company?.name} · {room.webinar.title}</span>
                        </div>
                    </div>
                </div>

                <button
                    type="button"
                    onClick={isEmbed ? closeEmbed : hangUp}
                    aria-label={__('Close')}
                    className="grid size-9 place-items-center rounded-full bg-white/8 text-white/75 transition-colors hover:bg-white/15 hover:text-white"
                >
                    <X className="size-4" />
                </button>
            </header>

            {/* Main Visio Grid: Studio Stage + Right Panel */}
            <div className="grid min-h-0 flex-1 gap-4 px-4 pb-3 sm:px-6 lg:grid-cols-[minmax(0,1fr)_340px]">
                {/* Center Stage inside Studio Gradient & macOS Browser Frame */}
                <section
                    className="demo-stage-gradient relative flex min-h-[380px] flex-col items-center justify-center overflow-hidden rounded-2xl p-4 sm:p-7"
                    data-testid="webinar-stage"
                >
                    <div className="flex h-full w-full max-w-4xl flex-col overflow-hidden rounded-xl border border-black/25 bg-white text-slate-900 shadow-[0_24px_70px_rgba(0,0,0,0.45)]">
                        {/* macOS Browser Bar */}
                        <div className="flex shrink-0 items-center justify-between border-b border-black/10 bg-[#24262b] px-3.5 py-2">
                            <div className="flex items-center gap-1.5">
                                <span className="size-2.5 rounded-full bg-[#ff5f57]" />
                                <span className="size-2.5 rounded-full bg-[#febc2e]" />
                                <span className="size-2.5 rounded-full bg-[#28c840]" />
                            </div>
                            <div className="flex items-center gap-1.5 rounded-md bg-white/10 px-3 py-0.5 font-mono text-[11px] text-white/80">
                                <Globe className="size-3 text-white/55" />
                                <span className="max-w-[220px] truncate">{productHost}</span>
                            </div>
                            <span className="text-[11px] text-white/45 tabular-nums">
                                {slides.length > 0 ? `${slideIndex + 1}/${slides.length}` : ''}
                            </span>
                        </div>

                        {/* Browser Stage Interior */}
                        <div className="subtle-scroll relative flex flex-1 flex-col justify-center overflow-y-auto overscroll-contain bg-white p-6 sm:p-10">
                            {concluded ? (
                                <div className="mx-auto grid max-w-md justify-items-center gap-4 text-center" data-testid="demo-concluded-card">
                                    <span className="grid size-14 place-items-center rounded-full bg-emerald-50 text-emerald-600">
                                        <CheckCircle2 className="size-8" />
                                    </span>
                                    <h2 className="text-2xl font-semibold tracking-tight text-slate-900">{__('Thank you for joining!')}</h2>
                                    <p className="text-sm leading-relaxed text-slate-600">{concluded.summary}</p>
                                    {allLinks.length > 0 && (
                                        <div className="mt-1 flex flex-wrap justify-center gap-2">
                                            {allLinks.slice(0, 3).map((lk) => (
                                                <button
                                                    key={lk.url}
                                                    type="button"
                                                    onClick={() => openSmartLink(lk)}
                                                    className="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-medium text-white transition-colors hover:bg-slate-800"
                                                >
                                                    <ExternalLink className="size-3.5" />{lk.label}
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ) : currentSlide ? (
                                <div className="mx-auto grid w-full max-w-2xl gap-5">
                                    <div className="flex items-center gap-2">
                                        <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">
                                            {__('Scene :n', { n: slideIndex + 1 })}
                                        </span>
                                        <span className="text-xs text-slate-400">{currentSlide.title}</span>
                                    </div>

                                    {currentSlide.kind === 'slide' && (
                                        <div className="grid gap-4">
                                            <h2 className="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">
                                                {currentSlide.content?.heading || currentSlide.title}
                                            </h2>
                                            {currentSlide.content?.bullets?.length > 0 && (
                                                <ul className="grid gap-3 text-base text-slate-700">
                                                    {currentSlide.content.bullets.filter(Boolean).map((b, i) => (
                                                        <li key={i} className="flex items-start gap-3">
                                                            <span className="mt-2 size-2 shrink-0 rounded-full bg-emerald-500" />
                                                            <span>{b}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                            {currentSlide.content?.highlight && (
                                                <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-4 text-sm font-medium text-emerald-900">
                                                    {currentSlide.content.highlight}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {currentSlide.kind === 'tutorial_video' && (
                                        <div className="grid gap-3">
                                            <h2 className="text-xl font-semibold text-slate-900">{currentSlide.title}</h2>
                                            {currentSlide.video_url ? (
                                                <video
                                                    ref={videoRef}
                                                    src={currentSlide.video_url}
                                                    controls
                                                    playsInline
                                                    className="aspect-video w-full rounded-lg bg-black shadow-md"
                                                />
                                            ) : (
                                                <div className="grid aspect-video place-items-center rounded-lg border border-dashed border-slate-300 text-sm text-slate-500">
                                                    {__('No video attached to this demo scene yet.')}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {currentSlide.kind === 'poll' && (
                                        <div className="grid gap-4">
                                            <h2 className="text-2xl font-semibold text-slate-900">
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
                                                                'relative overflow-hidden rounded-xl border p-3.5 text-left text-sm transition-colors',
                                                                mine ? 'border-emerald-500 bg-emerald-50 font-medium text-emerald-950' : 'border-slate-200 hover:bg-slate-50',
                                                            )}
                                                        >
                                                            {total > 0 && (
                                                                <span
                                                                    aria-hidden
                                                                    className="pointer-events-none absolute inset-y-0 left-0 bg-emerald-500/15 transition-[width] duration-300"
                                                                    style={{ width: `${pct}%` }}
                                                                />
                                                            )}
                                                            <div className="relative z-10 flex items-center justify-between gap-2">
                                                                <span>{opt}</span>
                                                                {total > 0 && <span className="tabular-nums text-xs text-slate-500">{pct}% ({count})</span>}
                                                            </div>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    )}

                                    {currentSlide.kind === 'cta' && (
                                        <div className="grid justify-items-start gap-4">
                                            <h2 className="text-2xl font-semibold text-slate-900 sm:text-3xl">
                                                {currentSlide.content?.heading || currentSlide.title}
                                            </h2>
                                            {currentSlide.content?.body && (
                                                <p className="max-w-xl text-sm text-slate-600">{currentSlide.content.body}</p>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() => openSmartLink({
                                                    id: 'cta',
                                                    label: currentSlide.content?.button_label || cta?.label || __('Continue'),
                                                    url: currentSlide.content?.button_url || cta?.url,
                                                })}
                                                className="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-medium text-white hover:bg-slate-800"
                                            >
                                                <ExternalLink className="size-4" />
                                                {currentSlide.content?.button_label || cta?.label || __('Continue')}
                                            </button>
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <div className="mx-auto grid max-w-xl gap-5">
                                    <div className="flex items-center gap-3">
                                        {room.company?.logo_url && (
                                            <img src={room.company.logo_url} alt={room.company.name} className="h-8 w-auto max-w-32 object-contain" />
                                        )}
                                        <h2 className="text-2xl font-semibold text-slate-900">{room.webinar.title}</h2>
                                    </div>
                                    {planLines.length > 0 && (
                                        <div className="grid gap-2.5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                                            <p className="text-xs font-semibold tracking-wider text-slate-400 uppercase">{__('Demo walkthrough')}</p>
                                            <ul className="grid gap-2 text-sm text-slate-700">
                                                {planLines.map((line, i) => <li key={i}>{line}</li>)}
                                            </ul>
                                        </div>
                                    )}
                                </div>
                            )}

                            {ctaOverlay && !concluded && cta?.label && cta?.url && (
                                <div className="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                                    <div>
                                        <p className="text-sm font-semibold text-slate-900">{cta.label}</p>
                                        {cta.description && <p className="text-xs text-slate-600">{cta.description}</p>}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => openSmartLink({ id: 'cta', label: cta.label, url: cta.url })}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800"
                                    >
                                        <ExternalLink className="size-3.5" />{cta.label}
                                    </button>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Subtle Floating Scene Controls */}
                    {slides.length > 1 && !concluded && (
                        <div className="absolute bottom-3 left-1/2 flex -translate-x-1/2 items-center gap-1.5 rounded-full border border-white/15 bg-black/60 px-2.5 py-1 text-xs text-white/85 backdrop-blur-md">
                            <button
                                type="button"
                                disabled={slideIndex === 0}
                                onClick={() => setSlideIndex((i) => Math.max(0, i - 1))}
                                className="grid size-6 place-items-center rounded-full hover:bg-white/15 disabled:opacity-35"
                                aria-label={__('Previous')}
                            >
                                <ChevronLeft className="size-4" />
                            </button>
                            <span className="px-1.5 tabular-nums">{slideIndex + 1} / {slides.length}</span>
                            <button
                                type="button"
                                disabled={slideIndex >= slides.length - 1}
                                onClick={() => setSlideIndex((i) => Math.min(slides.length - 1, i + 1))}
                                className="grid size-6 place-items-center rounded-full hover:bg-white/15 disabled:opacity-35"
                                aria-label={__('Next')}
                            >
                                <ChevronRight className="size-4" />
                            </button>
                        </div>
                    )}
                </section>

                {/* Right Switchable Visio Side Panel: People (2) | Transcript | Links */}
                <aside className="flex min-h-[340px] flex-col overflow-hidden rounded-2xl border border-white/10 bg-[#15171c]" data-testid="demo-side-panel">
                    <div className="flex items-center justify-between border-b border-white/8 px-4 py-3.5">
                        <h2 className="text-sm font-semibold text-white">
                            {sideTab === 'people' && `${__('Call participants')} (2)`}
                            {sideTab === 'transcript' && __('Transcript')}
                            {sideTab === 'links' && __('Links')}
                        </h2>
                        {!isVoiceConnected && !concluded && (
                            <button
                                type="button"
                                onClick={() => startLive(0)}
                                className="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-2.5 py-1 text-[11px] font-medium text-white hover:bg-white/20"
                            >
                                <Mic className="size-3" />{__('Connect voice')}
                            </button>
                        )}
                    </div>

                    {/* PEOPLE VIEW */}
                    {sideTab === 'people' && (
                        <div className="flex flex-1 flex-col gap-3 p-3.5" data-testid="demo-panel-people">
                            {/* AI Agent Video Tile */}
                            <div
                                className={cn(
                                    'relative flex min-h-[175px] flex-1 flex-col items-center justify-center rounded-xl border bg-[#0e1014] p-4 transition-all',
                                    liveState === 'speaking' ? 'border-emerald-400/70 shadow-[0_0_0_1px_rgba(52,211,153,0.35)]' : 'border-white/10',
                                )}
                            >
                                <span className="absolute top-3 left-3 inline-flex items-center gap-1.5 rounded-full bg-white/8 px-2.5 py-0.5 text-[10px] font-semibold tracking-wider text-white/90 uppercase">
                                    <span className={cn('size-1.5 rounded-full', liveState === 'speaking' ? 'bg-emerald-400 animate-pulse' : isVoiceConnected ? 'bg-sky-400' : 'bg-white/40')} />
                                    {liveState === 'speaking'
                                        ? __('Speaking')
                                        : liveState === 'working'
                                            ? __('Thinking')
                                            : isVoiceConnected
                                                ? __('Listening')
                                                : __('Text mode')}
                                </span>
                                <span className="absolute top-3 right-3 grid size-7 place-items-center rounded-full bg-white/8 text-white/75">
                                    <Mic className="size-3.5" />
                                </span>
                                <span
                                    className={cn(
                                        'demo-agent-orb size-24 rounded-full',
                                        liveState === 'speaking' && 'demo-agent-orb-speaking',
                                    )}
                                    aria-hidden
                                />
                                <div className="absolute bottom-3 left-3 flex items-center gap-1.5 text-xs font-semibold text-white">
                                    <span>{agentName}</span>
                                    <span className="rounded bg-white/12 px-1.5 py-0.5 text-[10px] font-medium text-white/75">AI</span>
                                </div>
                            </div>

                            {/* Prospect Video Tile */}
                            <div className="relative flex min-h-[155px] flex-1 flex-col items-center justify-center rounded-xl border border-white/10 bg-[#0e1014] p-4">
                                <span className="absolute top-3 right-3 grid size-7 place-items-center rounded-full bg-white/8 text-white/75">
                                    {muted || paused || !isVoiceConnected ? <MicOff className="size-3.5 text-white/45" /> : <Mic className="size-3.5" />}
                                </span>
                                <span className="grid size-16 place-items-center rounded-full bg-white/15 text-xl font-semibold text-white">
                                    {participantInitial}
                                </span>
                                <div className="absolute bottom-3 left-3 flex items-center gap-1.5 text-xs text-white">
                                    <span className="font-semibold">{participantName}</span>
                                    <span className="text-white/50">({__('you')})</span>
                                </div>
                            </div>

                            {subtitle?.text && (
                                <div className="rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-xs leading-relaxed text-white/85">
                                    <span className="font-semibold text-white">{subtitle.role === 'user' ? participantName : agentName}: </span>
                                    {subtitle.text}
                                </div>
                            )}

                            {liveError && !isVoiceConnected && (
                                <p className="rounded-xl border border-amber-400/20 bg-amber-500/10 px-3 py-2 text-[11px] leading-relaxed text-amber-200">
                                    {liveError}
                                </p>
                            )}
                        </div>
                    )}

                    {/* TRANSCRIPT VIEW */}
                    {sideTab === 'transcript' && (
                        <div className="chat-scroll flex flex-1 flex-col gap-3 overflow-y-auto overscroll-contain p-3.5" data-testid="demo-panel-transcript">
                            {visibleTurns.length === 0 ? (
                                <p className="my-auto text-center text-xs leading-relaxed text-white/50">
                                    {__('Speak naturally or type a question below. Every exchange appears here in real time.')}
                                </p>
                            ) : (
                                visibleTurns.map((t) => {
                                    const isUser = t.kind === 'participant_q';
                                    return (
                                        <div key={t.id} className={cn('flex', isUser ? 'justify-end' : 'justify-start')}>
                                            <div
                                                className={cn(
                                                    'max-w-[88%] rounded-2xl px-3.5 py-2.5 text-xs leading-relaxed',
                                                    isUser
                                                        ? 'rounded-br-sm bg-white text-slate-900'
                                                        : 'rounded-bl-sm bg-[#272a32] text-white/95',
                                                )}
                                            >
                                                <p className="whitespace-pre-line">{t.content}</p>
                                            </div>
                                        </div>
                                    );
                                })
                            )}
                            {subtitle?.text && (
                                <div className={cn('flex', subtitle.role === 'user' ? 'justify-end' : 'justify-start')}>
                                    <div
                                        className={cn(
                                            'max-w-[88%] rounded-2xl px-3.5 py-2.5 text-xs leading-relaxed opacity-80',
                                            subtitle.role === 'user' ? 'bg-white text-slate-900' : 'bg-[#272a32] text-white/90',
                                        )}
                                    >
                                        {subtitle.text}
                                    </div>
                                </div>
                            )}
                            <div ref={transcriptEndRef} />
                        </div>
                    )}

                    {/* SMART LINKS VIEW */}
                    {sideTab === 'links' && (
                        <div className="chat-scroll flex flex-1 flex-col gap-2.5 overflow-y-auto overscroll-contain p-3.5" data-testid="demo-panel-links">
                            {allLinks.length === 0 ? (
                                <p className="my-auto text-center text-xs leading-relaxed text-white/50">
                                    {__('Resources and next-step links shared by :agent during the demo will appear here.', { agent: agentName })}
                                </p>
                            ) : (
                                allLinks.map((lk) => (
                                    <button
                                        key={lk.url}
                                        type="button"
                                        onClick={() => openSmartLink(lk)}
                                        className="group flex items-start justify-between gap-3 rounded-xl border border-white/10 bg-white/5 p-3.5 text-left transition-colors hover:border-white/25 hover:bg-white/10"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex items-center gap-2">
                                                <p className="truncate text-sm font-medium text-white">{lk.label}</p>
                                                {lk.isShared && (
                                                    <span className="rounded-full bg-emerald-500/20 px-1.5 py-0.5 text-[10px] font-medium text-emerald-300">
                                                        {__('Link shared')}
                                                    </span>
                                                )}
                                            </div>
                                            {lk.description && <p className="mt-0.5 line-clamp-2 text-xs text-white/60">{lk.description}</p>}
                                            <p className="mt-1 truncate font-mono text-[11px] text-white/40">{lk.url}</p>
                                        </div>
                                        <ExternalLink className="mt-0.5 size-4 shrink-0 text-white/50 transition-colors group-hover:text-white" />
                                    </button>
                                ))
                            )}
                        </div>
                    )}
                </aside>
            </div>

            {/* Bottom Control Dock */}
            <footer className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <p className="hidden text-xs text-white/45 md:block">
                    {__('Powered by :name', { name: boot.site_name })}
                </p>

                {/* Center Floating Pill: Mic + Type to ask + Pause + Red Hang-up */}
                <form
                    onSubmit={sendWrittenQuestion}
                    className="mx-auto flex w-full max-w-xl items-center gap-2 rounded-full border border-white/12 bg-[#1a1d24] p-1.5 shadow-xl md:mx-0"
                >
                    <button
                        type="button"
                        onClick={() => (isVoiceConnected ? setMuted((m) => !m) : startLive(0))}
                        aria-label={muted ? __('Unmute') : __('Mute')}
                        className={cn(
                            'grid size-10 shrink-0 place-items-center rounded-full transition-colors',
                            !isVoiceConnected
                                ? 'bg-white/10 text-white/80 hover:bg-white/20'
                                : muted
                                    ? 'bg-amber-500/20 text-amber-300 hover:bg-amber-500/30'
                                    : 'bg-white/12 text-white hover:bg-white/20',
                        )}
                    >
                        {muted || !isVoiceConnected ? <MicOff className="size-4" /> : <Mic className="size-4" />}
                    </button>

                    <input
                        type="text"
                        value={chatText}
                        onChange={(e) => setChatText(e.target.value)}
                        placeholder={__('Type to ask…')}
                        disabled={Boolean(concluded)}
                        className="min-w-0 flex-1 bg-transparent px-2 text-sm text-white placeholder:text-white/40 focus:outline-none"
                    />

                    {chatText.trim() !== '' && (
                        <button
                            type="submit"
                            disabled={sendingChat}
                            aria-label={__('Send')}
                            className="grid size-9 shrink-0 place-items-center rounded-full bg-white text-slate-900 transition-colors hover:bg-white/90"
                        >
                            <Send className="size-4" />
                        </button>
                    )}

                    <button
                        type="button"
                        onClick={() => {
                            setPaused((p) => {
                                const next = !p;
                                if (next) videoRef.current?.pause();
                                return next;
                            });
                        }}
                        aria-label={paused ? __('Resume') : __('Pause')}
                        className={cn(
                            'grid size-10 shrink-0 place-items-center rounded-full transition-colors',
                            paused ? 'bg-white text-slate-900' : 'bg-white/10 text-white/80 hover:bg-white/20',
                        )}
                    >
                        {paused ? <Play className="size-4" /> : <Pause className="size-4" />}
                    </button>

                    <button
                        type="button"
                        onClick={hangUp}
                        disabled={concluding || Boolean(concluded)}
                        aria-label={__('End call')}
                        data-testid="demo-hangup-btn"
                        className="grid size-10 shrink-0 place-items-center rounded-full bg-[#ef4444] text-white transition-colors hover:bg-[#dc2626] disabled:opacity-45"
                    >
                        <PhoneOff className="size-4" />
                    </button>
                </form>

                {/* Right Dock Switchers: People (2) | Transcript | Links */}
                <div className="mx-auto flex items-center gap-1.5 md:mx-0">
                    {[
                        ['people', __('Call participants'), Users, '2'],
                        ['transcript', __('Transcript'), MessageSquareText, null],
                        ['links', __('Links'), Link2, unreadLinks ? '•' : (allLinks.length > 0 ? String(allLinks.length) : null)],
                    ].map(([key, label, Icon, badge]) => {
                        const active = sideTab === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                onClick={() => {
                                    setSideTab(key);
                                    if (key === 'links') setUnreadLinks(false);
                                }}
                                data-testid={`dock-tab-${key}`}
                                className={cn(
                                    'relative flex flex-col items-center justify-center gap-0.5 rounded-xl px-3.5 py-2 text-[11px] font-medium transition-colors',
                                    active ? 'bg-white text-slate-900 shadow-sm' : 'text-white/70 hover:bg-white/10 hover:text-white',
                                )}
                            >
                                <Icon className="size-4" />
                                <span>{label}</span>
                                {badge && (
                                    <span
                                        className={cn(
                                            'absolute top-1 right-1.5 grid min-w-4 place-items-center rounded-full px-1 text-[9px] font-bold',
                                            badge === '•'
                                                ? 'bg-emerald-400 text-slate-900'
                                                : active
                                                    ? 'bg-slate-900 text-white'
                                                    : 'bg-white/20 text-white',
                                        )}
                                    >
                                        {badge}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            </footer>
        </div>
    );
}
