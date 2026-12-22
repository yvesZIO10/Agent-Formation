import { useCallback, useEffect, useRef, useState } from 'react';
import { IconAlertCircle as AlertCircle, IconCircleCheck as CheckCircle2, IconClock as Clock, IconLoader2 as Loader2, IconLock as Lock, IconMessage as MessageSquare, IconMicrophone as Mic, IconMicrophoneOff as MicOff, IconShieldCheck as ShieldCheck, IconSquare as Square, IconVolume as Volume2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, dateTimeOf, humanError, useResource } from '../lib';
import { openGoogleLive } from '../media/googleLive';
import { Button } from '../ui/button';
import { Alert, Badge } from '../ui/misc';

function formatClock(seconds) {
    const safe = Math.max(0, Math.floor(Number(seconds) || 0));
    const m = Math.floor(safe / 60);
    const s = safe % 60;
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

function statusMeta(status, passed = null) {
    switch (status) {
        case 'evaluated':
            return { label: __('Evaluated'), variant: 'success' };
        case 'reviewed':
            return passed === false
                ? { label: __('Not validated by trainer'), variant: 'destructive' }
                : { label: __('Validated by trainer'), variant: 'success' };
        case 'completed':
            return { label: __('Recorded'), variant: 'default' };
        case 'cancelled':
            return { label: __('Interrupted'), variant: 'outline' };
        default:
            return { label: __('In progress'), variant: 'warning' };
    }
}

function criterionStatusMeta(status) {
    switch (status) {
        case 'met':
            return { label: __('Met'), variant: 'success' };
        case 'partial':
            return { label: __('Partially met'), variant: 'warning' };
        default:
            return { label: __('Missed'), variant: 'destructive' };
    }
}

/**
 * Lot 17, PR 17.3: Structured rubric evaluation breakdown with timestamped citations and trainer review note.
 */
function EvaluationBreakdown({ attempt }) {
    const evalData = attempt?.evaluation;
    if (!evalData && attempt?.status !== 'reviewed') {
        return null;
    }
    const criteria = Array.isArray(evalData?.criteria) ? evalData.criteria : [];

    return (
        <div className="grid min-w-0 gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5 text-xs" data-testid="roleplay-evaluation-card">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-1.5">
                    {attempt.score_percent !== null && attempt.score_percent !== undefined && (
                        <Badge variant={attempt.passed ? 'success' : 'warning'} data-testid="roleplay-score-badge">
                            {attempt.score_percent}%
                        </Badge>
                    )}
                    {attempt.passed === true && (
                        <Badge variant="success">{__('Passed')}</Badge>
                    )}
                    {attempt.passed === false && (
                        <Badge variant="destructive">{__('Needs practice')}</Badge>
                    )}
                    {attempt.awaiting_signoff && (
                        <Badge variant="warning">{__('Awaiting trainer validation')}</Badge>
                    )}
                </div>
                {evalData?.total_weight > 0 && (
                    <span className="tabular-nums text-[var(--ds-text-muted)]">
                        {evalData.earned_weight} / {evalData.total_weight} pts
                    </span>
                )}
            </div>

            {attempt.status === 'reviewed' ? (
                <p className="min-w-0 text-sm text-[var(--ds-text-primary)]">
                    {attempt.passed
                        ? __('Final trainer decision: :score% — attempt validated.', { score: attempt.score_percent ?? 0 })
                        : __('Final trainer decision: :score% — attempt not validated, further practice required.', { score: attempt.score_percent ?? 0 })}
                </p>
            ) : evalData?.summary ? (
                <p className="min-w-0 text-sm text-[var(--ds-text-primary)]">{evalData.summary}</p>
            ) : null}

            {criteria.length > 0 && (
                <ul className="grid min-w-0 gap-2">
                    {criteria.map((c) => {
                        const meta = criterionStatusMeta(c.status);
                        return (
                            <li key={c.id} className="grid min-w-0 gap-1.5 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-2.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex flex-wrap items-center gap-1.5 min-w-0">
                                        <span className="font-medium text-[var(--ds-text-primary)]">{c.label}</span>
                                        {c.mandatory && <Badge variant="outline">{__('Mandatory')}</Badge>}
                                    </div>
                                    <div className="flex items-center gap-1.5 shrink-0">
                                        <span className="tabular-nums text-[var(--ds-text-muted)]">{c.earned_weight} / {c.weight} pts</span>
                                        <Badge variant={meta.variant}>{meta.label}</Badge>
                                    </div>
                                </div>
                                {c.citation?.quote && (
                                    <p className="min-w-0 break-words rounded border-l-2 border-[var(--ds-brand)]/50 bg-[var(--ds-fill-ghost-hover)]/50 px-2.5 py-1 text-[var(--ds-text-secondary)]">
                                        <span className="font-medium tabular-nums text-[var(--ds-text-muted)]">{formatClock(c.citation.t_sec)}</span>
                                        {' — « '}
                                        {c.citation.quote}
                                        {' »'}
                                    </p>
                                )}
                                {c.feedback && (
                                    <p className="min-w-0 text-[var(--ds-text-secondary)]">{c.feedback}</p>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}

            {attempt.status === 'reviewed' && (
                <div className="grid min-w-0 gap-1 rounded-md border border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/5 p-3" data-testid="roleplay-trainer-note">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-semibold text-[var(--ds-text-primary)]">
                            {attempt.reviewer_name
                                ? __('Reviewed by :name', { name: attempt.reviewer_name })
                                : __('Reviewed by trainer')}
                        </span>
                        {attempt.reviewed_at ? (
                            <span className="text-[var(--ds-text-muted)]">{dateTimeOf(attempt.reviewed_at)}</span>
                        ) : null}
                    </div>
                    {attempt.reviewer_note && (
                        <p className="min-w-0 whitespace-pre-wrap text-[var(--ds-text-primary)]">{attempt.reviewer_note}</p>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * Lot 17, PR 17.2: Neutral live oral roleplay runner for learners.
 * Supports both WebRTC and real-time audio socket sessions transparently without exposing any supplier name.
 * Enforces countdown timer (<= 5 min), attempt ceiling (<= 3), credit heartbeats, and timestamped transcripts.
 */
export function RoleplayPlayer({ lesson, courseId, base, preview = false, onCourseUpdated }) {
    const endpoint = `${base}/catalogue/${courseId}/lessons/${lesson.id}/roleplay`;
    const { data, error, loading, reload } = useResource(
        () => api('GET', endpoint).then((res) => res?.data ?? null),
        `${endpoint}`,
    );

    const [phase, setPhase] = useState('idle'); // idle | connecting | live | saving | done
    const [muted, setMuted] = useState(false);
    const [speaking, setSpeaking] = useState(false);
    const [elapsedSec, setElapsedSec] = useState(0);
    const [maxSec, setMaxSec] = useState(300);
    const [transcript, setTranscript] = useState([]);
    const [sessionNotice, setSessionNotice] = useState(null);
    const [lastAttempt, setLastAttempt] = useState(null);
    const [expandedAttempt, setExpandedAttempt] = useState(null);

    const micRef = useRef(null);
    const pcRef = useRef(null);
    const socketSessionRef = useRef(null);
    const audioCtxRef = useRef(null);
    const audioElRef = useRef(null);
    const timerRef = useRef(null);
    const heartbeatRef = useRef(null);
    const startedAtRef = useRef(0);
    const activeAttemptRef = useRef(null);
    const voiceIdRef = useRef(null);
    const transcriptRef = useRef([]);
    const googleBufRef = useRef({ learner: '', persona: '' });
    const webrtcBufRef = useRef({ learner: '', persona: '' });
    const finishingRef = useRef(false);

    const pushTurn = useCallback((role, text) => {
        const clean = String(text || '').trim();
        if (!clean) return;
        const tSec = startedAtRef.current > 0
            ? Math.max(0, Math.floor((Date.now() - startedAtRef.current) / 1000))
            : 0;
        const next = [...transcriptRef.current, { role, text: clean, t_sec: tSec }];
        transcriptRef.current = next;
        setTranscript(next);
    }, []);

    const flushBuffers = useCallback(() => {
        for (const buf of [googleBufRef.current, webrtcBufRef.current]) {
            if (buf.learner.trim()) {
                pushTurn('learner', buf.learner);
                buf.learner = '';
            }
            if (buf.persona.trim()) {
                pushTurn('persona', buf.persona);
                buf.persona = '';
            }
        }
    }, [pushTurn]);

    const teardownMedia = useCallback(() => {
        if (timerRef.current) {
            clearInterval(timerRef.current);
            timerRef.current = null;
        }
        if (heartbeatRef.current) {
            clearInterval(heartbeatRef.current);
            heartbeatRef.current = null;
        }
        if (socketSessionRef.current) {
            try { socketSessionRef.current.close(); } catch { /* ignore */ }
            socketSessionRef.current = null;
        }
        if (pcRef.current) {
            try { pcRef.current.close(); } catch { /* ignore */ }
            pcRef.current = null;
        }
        if (micRef.current) {
            micRef.current.getTracks().forEach((t) => { try { t.stop(); } catch { /* ignore */ } });
            micRef.current = null;
        }
        if (audioCtxRef.current) {
            try { audioCtxRef.current.close(); } catch { /* ignore */ }
            audioCtxRef.current = null;
        }
        if (audioElRef.current) {
            audioElRef.current.srcObject = null;
        }
        setSpeaking(false);
        setMuted(false);
    }, []);

    const finishSession = useCallback(async ({ cancelled = false, notice = null } = {}) => {
        if (finishingRef.current) return;
        finishingRef.current = true;
        flushBuffers();

        const attemptId = activeAttemptRef.current;
        const voiceId = voiceIdRef.current;
        const durationSec = startedAtRef.current > 0
            ? Math.max(1, Math.floor((Date.now() - startedAtRef.current) / 1000))
            : 0;
        const turns = transcriptRef.current;

        teardownMedia();
        activeAttemptRef.current = null;
        voiceIdRef.current = null;
        startedAtRef.current = 0;

        if (!attemptId) {
            setPhase('idle');
            if (notice) setSessionNotice(notice);
            finishingRef.current = false;
            return;
        }

        setPhase('saving');
        try {
            const res = await api('POST', `${endpoint}/attempts/${attemptId}/finish`, {
                transcript: turns,
                duration_seconds: durationSec,
                voice_id: voiceId,
                cancelled,
            });
            setLastAttempt(res?.data?.attempt ?? null);
            setPhase('done');
            if (notice) {
                setSessionNotice(notice);
            } else {
                toast.success(__('Oral exchange saved.'));
            }
            reload();
            if (res?.course && onCourseUpdated) onCourseUpdated(res.course);
        } catch (err) {
            setPhase('idle');
            setSessionNotice({
                variant: 'destructive',
                text: err?.message || humanError(err),
            });
            if (voiceId) {
                api('POST', `/api/voice/${voiceId}`, { end: true }).catch(() => {});
            }
        } finally {
            finishingRef.current = false;
        }
    }, [endpoint, flushBuffers, onCourseUpdated, reload, teardownMedia]);

    // Cleanup on unmount if learner navigates away mid-session.
    useEffect(() => () => {
        const vid = voiceIdRef.current;
        teardownMedia();
        if (vid) {
            api('POST', `/api/voice/${vid}`, { end: true }).catch(() => {});
        }
    }, [teardownMedia]);

    const toggleMute = () => {
        if (!micRef.current) return;
        const nextMuted = !muted;
        micRef.current.getAudioTracks().forEach((track) => {
            track.enabled = !nextMuted;
        });
        setMuted(nextMuted);
    };

    const startSession = async () => {
        if (!data?.can_start || preview || phase === 'connecting' || phase === 'live') return;
        setSessionNotice(null);
        setLastAttempt(null);
        setTranscript([]);
        transcriptRef.current = [];
        googleBufRef.current = { learner: '', persona: '' };
        webrtcBufRef.current = { learner: '', persona: '' };
        finishingRef.current = false;
        setPhase('connecting');

        let mic;
        try {
            if (!navigator.mediaDevices?.getUserMedia) {
                throw Object.assign(new Error(__('Microphone access is not available in this browser.')), { name: 'NotSupportedError' });
            }
            mic = await navigator.mediaDevices.getUserMedia({ audio: true });
            micRef.current = mic;
        } catch (err) {
            setPhase('idle');
            const denied = err?.name === 'NotAllowedError' || err?.name === 'PermissionDeniedError';
            setSessionNotice({
                variant: 'warning',
                text: denied
                    ? __('Microphone access was denied. Allow microphone access in your browser settings to start the oral roleplay.')
                    : __('Unable to access your microphone. Check that a microphone is connected and try again.'),
            });
            return;
        }

        try {
            const usesSocket = data.live_transport === 'socket';
            let offerSdp = null;
            let pc = null;

            if (!usesSocket) {
                pc = new RTCPeerConnection();
                pcRef.current = pc;
                mic.getTracks().forEach((track) => pc.addTrack(track, mic));
                pc.ontrack = (event) => {
                    if (audioElRef.current && event.streams?.[0]) {
                        audioElRef.current.srcObject = event.streams[0];
                        audioElRef.current.play().catch(() => {});
                    }
                };
                pc.onconnectionstatechange = () => {
                    if ((pc.connectionState === 'failed' || pc.connectionState === 'disconnected') && activeAttemptRef.current && !finishingRef.current) {
                        finishSession({
                            cancelled: false,
                            notice: {
                                variant: 'warning',
                                text: __('The audio connection was interrupted. Your exchange has been saved.'),
                            },
                        });
                    }
                };
                const dc = pc.createDataChannel('oai-events');
                dc.onmessage = (event) => {
                    let msg;
                    try { msg = JSON.parse(event.data); } catch { return; }
                    if (msg.type === 'session.input_transcript.delta' && msg.delta) {
                        webrtcBufRef.current.learner += msg.delta;
                    } else if (msg.type === 'session.input_transcript.done') {
                        const text = msg.transcript || webrtcBufRef.current.learner;
                        webrtcBufRef.current.learner = '';
                        if (text) pushTurn('learner', text);
                    } else if (msg.type === 'session.output_transcript.delta' && msg.delta) {
                        setSpeaking(true);
                        webrtcBufRef.current.persona += msg.delta;
                    } else if (msg.type === 'session.output_transcript.done') {
                        setSpeaking(false);
                        const text = msg.transcript || webrtcBufRef.current.persona;
                        webrtcBufRef.current.persona = '';
                        if (text) pushTurn('persona', text);
                    } else if (msg.type === 'response.audio.delta' || msg.type === 'response.output_audio.delta') {
                        setSpeaking(true);
                    } else if (msg.type === 'response.done' || msg.type === 'response.audio.done' || msg.type === 'response.output_audio.done') {
                        setSpeaking(false);
                    } else if (msg.type === 'conversation.item.input_audio_transcription.completed' && msg.transcript) {
                        pushTurn('learner', msg.transcript);
                    } else if ((msg.type === 'response.audio_transcript.done' || msg.type === 'response.output_audio_transcript.done') && msg.transcript) {
                        pushTurn('persona', msg.transcript);
                    }
                };
                const offer = await pc.createOffer();
                await pc.setLocalDescription(offer);
                offerSdp = offer.sdp;
            }

            const res = await api('POST', `${endpoint}/start`, usesSocket ? {} : { sdp: offerSdp });
            const started = res?.data;
            if (!started?.attempt_id || !started?.connection) {
                throw new Error(__('Unable to start the oral roleplay session.'));
            }

            activeAttemptRef.current = started.attempt_id;
            voiceIdRef.current = started.voice_id || null;
            const limitSec = Math.max(60, Math.min(300, (started.max_minutes || 5) * 60));
            setMaxSec(limitSec);
            setElapsedSec(0);
            startedAtRef.current = Date.now();

            if (started.connection.transport === 'socket') {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                const ctx = new AudioCtx();
                audioCtxRef.current = ctx;
                if (ctx.state === 'suspended') {
                    await ctx.resume().catch(() => {});
                }
                const liveSock = await openGoogleLive({
                    socket: started.connection.socket,
                    token: started.connection.token,
                    handshake: started.connection.handshake,
                    protocol: started.connection.protocol,
                    instructions: started.connection.instructions,
                    voiceOverride: started.connection.voice_override,
                    mic,
                    context: ctx,
                    onEvent: (type, payload) => {
                        if (type === 'speaking') {
                            setSpeaking(true);
                        } else if (type === 'interrupted') {
                            setSpeaking(false);
                            flushBuffers();
                        } else if (type === 'heard' && payload) {
                            googleBufRef.current.learner += payload;
                        } else if (type === 'said' && payload) {
                            googleBufRef.current.persona += payload;
                        } else if (type === 'turn') {
                            setSpeaking(false);
                            flushBuffers();
                        } else if (type === 'error' || type === 'closed') {
                            setSpeaking(false);
                            if (activeAttemptRef.current && !finishingRef.current) {
                                finishSession({
                                    cancelled: false,
                                    notice: {
                                        variant: 'warning',
                                        text: __('The audio connection was interrupted. Your exchange has been saved.'),
                                    },
                                });
                            }
                        }
                    },
                });
                socketSessionRef.current = liveSock;
            } else if (pc && started.connection.sdp) {
                await pc.setRemoteDescription({ type: 'answer', sdp: started.connection.sdp });
            }

            setPhase('live');

            // Hard countdown timer with automatic cut-off at max_minutes (<= 5 min).
            timerRef.current = setInterval(() => {
                const sec = Math.floor((Date.now() - startedAtRef.current) / 1000);
                setElapsedSec(sec);
                if (sec >= limitSec) {
                    finishSession({
                        cancelled: false,
                        notice: {
                            variant: 'default',
                            text: __('Maximum session duration reached. Your oral exchange has been saved automatically.'),
                        },
                    });
                }
            }, 1000);

            // 60-second credit heartbeat to LiveVoices.
            if (started.voice_id) {
                heartbeatRef.current = setInterval(async () => {
                    try {
                        const hb = await api('POST', `/api/voice/${started.voice_id}`, { end: false });
                        if (hb?.ended) {
                            finishSession({
                                cancelled: false,
                                notice: {
                                    variant: 'default',
                                    text: __('Maximum session duration reached. Your oral exchange has been saved automatically.'),
                                },
                            });
                        }
                    } catch (hbErr) {
                        if (hbErr?.status === 402) {
                            finishSession({
                                cancelled: false,
                                notice: {
                                    variant: 'destructive',
                                    text: `${humanError(hbErr)} ${__('The exchange was saved automatically.')}`,
                                },
                            });
                        }
                    }
                }, 60000);
            }
        } catch (err) {
            let notice;
            if (err?.status === 402) {
                notice = {
                    variant: 'destructive',
                    text: humanError(err),
                };
            } else if (err?.status === 403 || err?.status === 422) {
                notice = {
                    variant: 'warning',
                    text: err?.message || humanError(err),
                };
            } else if (err?.code === 'roleplay_voice_unavailable' || err?.status === 503) {
                notice = {
                    variant: 'warning',
                    text: err?.message || humanError(err),
                };
            } else {
                notice = {
                    variant: 'destructive',
                    text: humanError(err),
                };
            }

            if (activeAttemptRef.current || voiceIdRef.current) {
                await finishSession({ cancelled: true, notice });
            } else {
                teardownMedia();
                setPhase('idle');
                setSessionNotice(notice);
            }
        }
    };

    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }

    const scenario = data?.scenario ?? null;
    const attempts = Array.isArray(data?.attempts) ? data.attempts : [];
    const toneLabels = {
        benevolent: __('Benevolent'),
        realistic: __('Realistic'),
        demanding: __('Demanding'),
    };
    const remainingSec = Math.max(0, maxSec - elapsedSec);
    const isLive = phase === 'live' || phase === 'connecting';

    return (
        <div className="grid min-w-0 gap-4" data-testid="roleplay-player">
            <audio ref={audioElRef} autoPlay className="hidden" />

            <div className="grid min-w-0 gap-4 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-5 sm:p-6 text-sm" data-testid="roleplay-preview-card">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                        <Mic className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        {__('Oral roleplay')}
                    </p>
                    <div className="flex flex-wrap items-center gap-1.5">
                        {scenario?.mode === 'certifying'
                            ? <Badge variant="warning">{__('Certifying')}</Badge>
                            : <Badge variant="outline">{__('Formative')}</Badge>}
                        {scenario?.custom_compliance && (
                            <Badge variant="success">
                                <ShieldCheck className="mr-1 size-3" aria-hidden />
                                {__('Custom compliance rubric')}
                            </Badge>
                        )}
                    </div>
                </div>

                {!scenario ? (
                    <p className="text-[var(--ds-text-secondary)]">{__('No scenario configured yet for this roleplay lesson.')}</p>
                ) : (
                    <>
                        {/* Persona & brief */}
                        <div className="grid min-w-0 gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-4">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="font-semibold text-[var(--ds-text-primary)]">{scenario.persona_name}</p>
                                    {scenario.persona_role && <p className="text-xs text-[var(--ds-text-secondary)]">{scenario.persona_role}</p>}
                                </div>
                                <Badge variant="outline">
                                    {__('Tone')}: {toneLabels[scenario.persona_tone] ?? scenario.persona_tone}
                                </Badge>
                            </div>
                            {scenario.scenario_context && (
                                <div className="grid gap-1">
                                    <p className="text-xs font-medium uppercase tracking-wide text-[var(--ds-text-muted)]">{__('Situation')}</p>
                                    <p className="min-w-0 whitespace-pre-wrap text-sm text-[var(--ds-text-primary)]">{scenario.scenario_context}</p>
                                </div>
                            )}
                            {scenario.learner_objective && (
                                <div className="grid gap-1">
                                    <p className="text-xs font-medium uppercase tracking-wide text-[var(--ds-text-muted)]">{__('Your objective')}</p>
                                    <p className="min-w-0 whitespace-pre-wrap text-sm text-[var(--ds-text-primary)]">{scenario.learner_objective}</p>
                                </div>
                            )}
                        </div>

                        {/* Session limits */}
                        <div className="flex flex-wrap gap-2 text-xs text-[var(--ds-text-secondary)]">
                            <Badge variant="outline">
                                <Clock className="mr-1 size-3" aria-hidden />
                                {__('Max duration')}: {scenario.max_minutes} min
                            </Badge>
                            <Badge variant="outline">
                                {__('Remaining attempts')}: {data.attempts_remaining} / {data.max_attempts}
                            </Badge>
                            <Badge variant="outline">
                                {__('Pass threshold')}: {scenario.pass_percent}%
                            </Badge>
                            <Badge variant="outline">
                                {__(':count criteria', { count: scenario.criteria_count ?? 0 })}
                            </Badge>
                        </div>

                        {/* Notices & guardrails */}
                        {sessionNotice && (
                            <Alert variant={sessionNotice.variant} className="min-w-0" data-testid="roleplay-session-notice">
                                <AlertCircle className="size-4 shrink-0" aria-hidden />
                                <p className="min-w-0 flex-1 text-sm">{sessionNotice.text}</p>
                            </Alert>
                        )}

                        {!isLive && preview && (
                            <Alert variant="default" className="min-w-0">
                                <Mic className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                <p className="min-w-0 flex-1 text-sm">
                                    {__('Creator preview: learners will launch the live oral roleplay session directly from this screen.')}
                                </p>
                            </Alert>
                        )}

                        {!isLive && !preview && data?.entitled_roleplay === false && (
                            <Alert variant="warning" className="min-w-0">
                                <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                                <p className="min-w-0 flex-1 text-sm">
                                    {__('AI Oral Roleplay is included in the Pro and Enterprise plans.')}
                                </p>
                            </Alert>
                        )}

                        {!isLive && !preview && data?.entitled_roleplay !== false && data?.attempts_remaining === 0 && (
                            <Alert variant="warning" className="min-w-0" data-testid="roleplay-attempts-exhausted">
                                <AlertCircle className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                                <p className="min-w-0 flex-1 text-sm">
                                    {__('You have used all allowed attempts for this oral roleplay.')}
                                </p>
                            </Alert>
                        )}

                        {/* Live console */}
                        {isLive ? (
                            <div className="grid min-w-0 gap-4 rounded-lg border border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/5 p-4" data-testid="roleplay-live-console">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex items-center gap-2">
                                        {phase === 'connecting' ? (
                                            <Loader2 className="size-4 animate-spin text-[var(--ds-brand)]" aria-hidden />
                                        ) : (
                                            <span className="inline-block size-2.5 rounded-full bg-[var(--ds-brand)] animate-pulse" aria-hidden />
                                        )}
                                        <span className="font-medium text-[var(--ds-text-primary)]">
                                            {phase === 'connecting'
                                                ? __('Connecting audio…')
                                                : speaking
                                                    ? __(':name is speaking…', { name: scenario.persona_name })
                                                    : muted
                                                        ? __('Microphone muted')
                                                        : __('Listening — speak naturally')}
                                        </span>
                                    </div>
                                    <div className={cn(
                                        'flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-semibold tabular-nums',
                                        remainingSec <= 30
                                            ? 'border-[var(--ds-yellow)]/40 bg-[var(--ds-yellow)]/10 text-[var(--ds-yellow)]'
                                            : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]',
                                    )} data-testid="roleplay-timer">
                                        <Clock className="size-3.5" aria-hidden />
                                        {formatClock(remainingSec)}
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        variant={muted ? 'secondary' : 'outline'}
                                        onClick={toggleMute}
                                        disabled={phase !== 'live'}
                                        data-testid="roleplay-mute-btn"
                                    >
                                        {muted ? <MicOff className="size-4" /> : <Mic className="size-4" />}
                                        {muted ? __('Unmute microphone') : __('Mute microphone')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="destructive"
                                        onClick={() => finishSession({ cancelled: false })}
                                        disabled={phase !== 'live'}
                                        data-testid="roleplay-stop-btn"
                                    >
                                        <Square className="size-3.5" />
                                        {__('End exchange')}
                                    </Button>
                                </div>

                                {/* Live transcript */}
                                <div className="grid min-w-0 gap-2 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 max-h-64 overflow-y-auto subtle-scroll" data-testid="roleplay-live-transcript">
                                    <p className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                                        <Volume2 className="size-3.5" aria-hidden />
                                        {__('Live transcript')}
                                    </p>
                                    {transcript.length === 0 ? (
                                        <p className="text-xs text-[var(--ds-text-muted)]">{__('The conversation transcript will appear here as you speak.')}</p>
                                    ) : (
                                        <ul className="grid min-w-0 gap-2">
                                            {transcript.map((turn, idx) => (
                                                <li key={idx} className="grid min-w-0 gap-0.5 text-xs">
                                                    <span className="font-medium text-[var(--ds-text-secondary)]">
                                                        {turn.role === 'persona' ? scenario.persona_name : __('You')}{' '}
                                                        <span className="font-normal tabular-nums text-[var(--ds-text-muted)]">· {formatClock(turn.t_sec)}</span>
                                                    </span>
                                                    <p className="min-w-0 break-words text-[var(--ds-text-primary)]">{turn.text}</p>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            </div>
                        ) : phase === 'saving' ? (
                            <div className="flex items-center gap-2 text-sm text-[var(--ds-text-secondary)]">
                                <Loader2 className="size-4 animate-spin text-[var(--ds-brand)]" aria-hidden />
                                {__('Saving your oral exchange…')}
                            </div>
                        ) : (
                            <div className="grid min-w-0 gap-3">
                                <div className="flex flex-wrap items-center gap-3">
                                    <Button
                                        type="button"
                                        onClick={startSession}
                                        disabled={preview || !data?.can_start}
                                        data-testid="roleplay-start-btn"
                                    >
                                        <Mic className="size-4" />
                                        {attempts.length > 0 ? __('Start a new attempt') : __('Start the oral roleplay')}
                                    </Button>
                                    {lastAttempt && (
                                        <span className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-brand)]" data-testid="roleplay-saved-badge">
                                            <CheckCircle2 className="size-4" aria-hidden />
                                            {__('Exchange saved (:duration)', { duration: formatClock(lastAttempt.duration_seconds) })}
                                        </span>
                                    )}
                                </div>
                                {lastAttempt && <EvaluationBreakdown attempt={lastAttempt} />}
                            </div>
                        )}
                    </>
                )}
            </div>

            {/* Previous attempts history */}
            {attempts.length > 0 && (
                <section className="grid min-w-0 gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-5 text-sm" data-testid="roleplay-attempts-list">
                    <h3 className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                        <MessageSquare className="size-4 text-[var(--ds-text-secondary)]" aria-hidden />
                        {__('Your attempts (:used / :max)', { used: data.attempts_used, max: data.max_attempts })}
                    </h3>
                    <ul className="grid min-w-0 divide-y divide-[var(--ds-border-divider)]">
                        {attempts.map((att, idx) => {
                            const meta = statusMeta(att.status, att.passed);
                            const open = expandedAttempt === att.id;
                            const turns = Array.isArray(att.transcript) ? att.transcript : [];
                            return (
                                <li key={att.id} className="grid min-w-0 gap-2 py-2.5 first:pt-0 last:pb-0">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex flex-wrap items-center gap-2 min-w-0">
                                            <span className="font-medium text-[var(--ds-text-primary)]">
                                                {__('Attempt :n', { n: attempts.length - idx })}
                                            </span>
                                            <Badge variant={meta.variant}>{meta.label}</Badge>
                                            {att.score_percent !== null && att.score_percent !== undefined && (
                                                <Badge variant={att.passed ? 'success' : 'warning'}>{att.score_percent}%</Badge>
                                            )}
                                            <span className="text-xs tabular-nums text-[var(--ds-text-muted)]">{formatClock(att.duration_seconds)}</span>
                                            {att.started_at ? (
                                                <span className="text-xs text-[var(--ds-text-muted)]">{dateTimeOf(att.started_at)}</span>
                                            ) : null}
                                        </div>
                                        {(turns.length > 0 || att.evaluation || att.status === 'reviewed') && (
                                            <Button
                                                type="button"
                                                size="xs"
                                                variant="ghost"
                                                onClick={() => setExpandedAttempt(open ? null : att.id)}
                                            >
                                                {open ? __('Hide details') : __('View details')}
                                            </Button>
                                        )}
                                    </div>
                                    {open && (
                                        <div className="grid min-w-0 gap-2.5">
                                            <EvaluationBreakdown attempt={att} />
                                            {turns.length > 0 && (
                                                <ul className="grid min-w-0 gap-1.5 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3 text-xs">
                                                    {turns.map((turn, tIdx) => (
                                                        <li key={tIdx} className="min-w-0">
                                                            <span className="font-medium text-[var(--ds-text-secondary)]">
                                                                {turn.role === 'persona' ? (scenario?.persona_name || __('Interlocutor')) : __('You')}
                                                            </span>{' '}
                                                            <span className="tabular-nums text-[var(--ds-text-muted)]">({formatClock(turn.t_sec)})</span>
                                                            <span className="text-[var(--ds-text-primary)]"> : {turn.text}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </section>
            )}
        </div>
    );
}
