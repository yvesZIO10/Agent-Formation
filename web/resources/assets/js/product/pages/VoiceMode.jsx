import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { IconAlertCircle as AlertCircle, IconArrowUpRight as ArrowUpRight, IconCircleCheck as CheckCircle2, IconMovie as Film, IconKeyboard as Keyboard, IconLoader2 as Loader2, IconMicrophone as Mic, IconMicrophoneOff as MicOff, IconPhoneOff as PhoneOff, IconRadio as Radio, IconRefresh as RefreshCw, IconSend as Send, IconSparkles as Sparkles, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { api, cn, humanError, meterVoice } from '../lib';
import { openGoogleLive } from '../media/googleLive';
import { Button } from '../ui/button';
import { Tooltip } from '../ui/tooltip';

/**
 * Persistent App-Wide Live Voice Engine + Studio Console Redesign.
 *
 * Key engineering guarantees:
 * 1. Lives in AppShell so navigating to Parcours, Formations, Inspiration or Library
 *    NEVER drops the live WebRTC voice call (morphs into FloatingVoiceDock).
 * 2. Decoupled async queues (`itemsQueue` vs `toolsQueue`): spoken transcripts keep
 *    saving smoothly to the thread even while a 1–3 min media tool runs.
 * 3. Real-time mid-flight telemetry: pushes `session.thinking.append` when a long tool
 *    starts and every 22s while it runs, and immediately opens the Studio Video Canvas
 *    so neither the creator nor GPT-Live ever sits in an unexplained silence.
 * 4. Real WebRTC / DataChannel watchdog + seamless auto-reconnect (up to 2 attempts)
 *    with honest visual states (`connecting`, `listening`, `speaking`, `working`,
 *    `reconnecting`, `error`) — never pretends "Listening..." on a dead socket.
 */

const NOTICE = 'voice-notice-seen';
const seenNotice = () => {
    try {
        return localStorage.getItem(NOTICE) === '1';
    } catch {
        return false;
    }
};

const TOOL_LABELS = {
    generate_scene_videos: 'Génération des plans vidéo cinéma',
    generate_scene_images: 'Création des visuels studio',
    draft_2d_video: 'Composition de la vidéo animée',
    draft_2d_scene: 'Mise en scène d\'une séquence',
    draft_webinar: 'Préparation de l\'agent de démo IA',
    prepare_voiceover: 'Enregistrement de la voix off',
    generate_music: 'Composition de la bande-son',
    fetch_stock_media: 'Recherche de visuels photo',
    capture_product_visual: 'Capture en direct du produit',
    import_media_to_project: 'Importation de médias dans la vidéo',
    render_2d_video: 'Préparation du rendu final',
    mount_video: 'Préparation du montage vidéo',
    inspect_recorded_video: 'Inspection de la vidéo enregistrée',
    edit_video: 'Retouche vidéo et effets visuels',
    search_style_references: 'Exploration de directions artistiques',
    navigate_app: 'Ouverture de la page demandée',
    write_document: 'Rédaction du document',
    read_document: 'Lecture du document',
    update_scenario: 'Mise à jour du scénario',
    create_training_request: 'Création de la demande de tutoriel',
    get_job_status: 'Vérification de l\'avancement',
    find_tutorials: 'Recherche dans la bibliothèque',
    list_app_endpoints: 'Lecture des écrans et actions',
    call_app_api: 'Consultation de l\'application',
    find_connected_tools: 'Applications de l\'entreprise',
    use_connected_tool: 'Action dans une application',
    update_progress: 'Mise à jour des étapes',
    ask_questions: 'Préparation des questions',
    search_courses: 'Recherche dans vos formations',
    update_sop_meta: 'Mise à jour des métadonnées SOP',
    upsert_sop_section: 'Rédaction d\'une section SOP',
    append_sop_step: 'Ajout d\'une étape SOP',
    insert_visual_diagram: 'Génération du schéma visuel',
    replace_sop_document: 'Peaufinage complet du SOP',
    search_company_knowledge: 'Consultation de la base interne',
};

const VIDEO_TOOL_SET = new Set([
    'prepare_voiceover',
    'generate_music',
    'fetch_stock_media',
    'generate_scene_images',
    'generate_scene_videos',
    'draft_2d_scene',
    'draft_2d_video',
    'render_2d_video',
    'mount_video',
]);

const PAGE_LABELS = [
    ['/app/paths', 'Parcours'],
    ['/app/courses', 'Formations'],
    ['/app/library', 'Bibliothèque'],
    ['/app/knowledge/sop', 'Studio SOP'],
    ['/app/knowledge', 'Base de connaissances'],
    ['/app/inspiration', 'Inspiration'],
    ['/app/catalogue', 'Catalogue'],
    ['/app/learn', 'Formation'],
    ['/app/assistant', 'Assistant'],
    ['/app/my-courses', 'Mes formations'],
    ['/app/workstations', 'Postes'],
    ['/app/assignments', 'Attributions'],
    ['/app/tracking', 'Suivi & pilotage'],
    ['/app/questions', 'Questions'],
    ['/app/moderation', 'À modérer'],
    ['/app/certificates/company', 'Attestations'],
    ['/app/members', 'Membres & équipes'],
    ['/app/invitations', 'Invitations'],
    ['/app/teams', 'Équipes'],
    ['/app/company', 'Entreprise'],
    ['/app/chat', 'Conversation'],
    ['/app', 'Accueil'],
];

const FILLER_NOISE = /^(mhm+|hm+|hmm+|euh+|ah+|oh+)[.!?…,\s]*$/i;

const SUPPLIER_BRAND_RE = /\b(openai|anthropic|claude|google|gemini|whisper|openrouter|elevenlabs|cartesia|gpt[\w.-]*)\b/gi;

function sanitizeVoiceMessage(raw) {
    if (!raw || typeof raw !== 'string') return '';
    return raw.replace(SUPPLIER_BRAND_RE, 'le service vocal');
}

function classifyVoiceError(rawMessage, errObj = null) {
    const hay = `${rawMessage || ''} ${errObj?.type || ''} ${errObj?.code || ''}`;
    if (/insufficient_quota|credit_balance_exhausted|no credits remaining|billing/i.test(hay)) {
        return {
            fatal: true,
            message: 'Le mode vocal est momentanément indisponible. Réessayez plus tard ; si cela continue, prévenez le support de DemoBox.',
        };
    }
    if (/invalid_api_key|incorrect api key|authentication/i.test(hay)) {
        return {
            fatal: true,
            message: 'Le mode vocal n’est pas disponible pour le moment. Prévenez le support de DemoBox.',
        };
    }
    return {
        fatal: false,
        message: sanitizeVoiceMessage(rawMessage) || __('The voice mode could not start.'),
    };
}

function pageLabelFor(pathname) {
    for (const [prefix, label] of PAGE_LABELS) {
        if (pathname === prefix || pathname.startsWith(`${prefix}/`)) {
            return label;
        }
    }
    return 'Application';
}

function formatElapsed(seconds) {
    const safe = Math.max(0, Math.floor(seconds || 0));
    const m = Math.floor(safe / 60);
    const s = safe % 60;
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

/** The offer once its candidates are in, as GPT-Live wants it: no trickle. */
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

const VoiceContext = createContext(null);

export function useVoice() {
    return useContext(VoiceContext);
}

/**
 * 5-bar reactive Studio Equalizer driven at 60fps via DOM refs (zero React re-render overhead).
 */
export function VoiceBars({ getLevels, state, muted, compact = false }) {
    const barsRef = useRef([]);
    const haloRef = useRef(null);

    useEffect(() => {
        let raf = 0;
        let lastFrame = 0;
        const weights = [0.55, 0.85, 1.0, 0.82, 0.58];
        const phaseOffsets = [0.0, 1.1, 2.2, 3.3, 4.4];

        const tick = (now) => {
            raf = requestAnimationFrame(tick);
            // 30fps sampling keeps animation silky smooth while cutting main-thread audio analyser work in half.
            if (document.hidden || now - lastFrame < 32) {
                return;
            }
            lastFrame = now;
            const t = now / 1000;
            const { user = 0, assistant = 0 } = getLevels ? getLevels() : {};
            const energy = muted
                ? 0
                : state === 'speaking'
                    ? Math.max(assistant, user * 0.4)
                    : Math.max(user, assistant);
            const active = state === 'speaking' || state === 'listening' || state === 'working';
            const baseIdle = state === 'connecting' || state === 'reconnecting'
                ? 0.22
                : state === 'working'
                    ? 0.28
                    : state === 'error' || muted
                        ? 0.14
                        : 0.18;

            barsRef.current.forEach((el, idx) => {
                if (!el) return;
                const wave = active || state === 'connecting' || state === 'reconnecting'
                    ? Math.sin(t * (state === 'working' ? 4.2 : 3.2) + phaseOffsets[idx]) * 0.12
                    : 0;
                const level = Math.max(0.14, Math.min(1, baseIdle + wave + energy * weights[idx] * 0.95));
                el.style.transform = `scaleY(${level.toFixed(3)})`;
            });

            if (haloRef.current) {
                const scale = 1 + Math.min(0.28, energy * 0.35);
                haloRef.current.style.transform = `scale(${scale.toFixed(3)})`;
                haloRef.current.style.opacity = String(Math.min(0.65, 0.18 + energy * 0.55));
            }
        };

        raf = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(raf);
    }, [getLevels, state, muted]);

    const palette = state === 'error'
        ? { ring: 'bg-[var(--ds-danger-bg)]', core: 'bg-[var(--ds-danger)]', bar: 'bg-[var(--ds-on-brand)]' }
        : muted
            ? { ring: 'bg-[var(--ds-fill-secondary)]', core: 'bg-[var(--ds-text-muted)]', bar: 'bg-[var(--ds-surface-2)]' }
            : state === 'working' || state === 'speaking'
                ? { ring: 'bg-[var(--ds-tint-orange-bg)]', core: 'bg-[var(--ds-brand)]', bar: 'bg-[var(--ds-on-brand)]' }
                : state === 'reconnecting' || state === 'connecting'
                    ? { ring: 'bg-[var(--ds-tint-blue-bg)]', core: 'bg-[var(--ds-accent)]', bar: 'bg-[var(--ds-on-brand)]' }
                    : { ring: 'bg-[var(--ds-green-bg)]', core: 'bg-[var(--ds-green)]', bar: 'bg-[var(--ds-on-brand)]' };

    return (
        <div className={cn('relative grid shrink-0 place-items-center', compact ? 'size-10' : 'size-12')} aria-hidden="true">
            <span
                ref={haloRef}
                className={cn(
                    'pointer-events-none absolute -inset-1.5 rounded-full blur-md transition-colors duration-300',
                    palette.ring,
                )}
            />
            <span
                className={cn(
                    'relative flex items-center justify-center rounded-full shadow-[var(--ds-shadow-tile)] transition-colors duration-300',
                    palette.core,
                    compact ? 'size-10 gap-[2.5px] px-2' : 'size-12 gap-[3px] px-2.5',
                )}
            >
                {[0, 1, 2, 3, 4].map((idx) => (
                    <span
                        key={idx}
                        ref={(el) => { barsRef.current[idx] = el; }}
                        className={cn(
                            'rounded-full will-change-transform',
                            palette.bar,
                            compact ? 'h-5 w-[2.5px]' : 'h-6 w-[3px]',
                        )}
                        style={{ transform: 'scaleY(0.2)' }}
                    />
                ))}
            </span>
        </div>
    );
}

export function VoiceProvider({ children }) {
    const navigate = useNavigate();
    const { pathname } = useLocation();

    const [active, setActive] = useState(false);
    const [pendingTarget, setPendingTarget] = useState(null); // Waiting for first-time privacy notice click
    const [owner, setOwner] = useState(null); // { id, path, title }
    const [startedAt, setStartedAt] = useState(null);
    const [state, setState] = useState('connecting'); // connecting | listening | speaking | working | reconnecting | error
    const [muted, setMuted] = useState(false);
    const [activeTool, setActiveTool] = useState(null); // { name, label, startedAt, isVideo }
    const [pendingCard, setPendingCard] = useState(null); // { id, name, label }
    const [errorMessage, setErrorMessage] = useState(null);

    const mutedRef = useRef(false);
    mutedRef.current = muted;
    const activeRef = useRef(false);
    activeRef.current = active;
    const ownerRef = useRef(null);
    ownerRef.current = owner;
    const activeToolRef = useRef(null);
    activeToolRef.current = activeTool;

    // High-frequency live subtitle pub/sub isolated from VoiceProvider state so streaming
    // transcript deltas (10–30/s) never re-render AppShell or the mounted page.
    const subtitleRef = useRef(null);
    const subtitleListenersRef = useRef(new Set());
    const subtitleTimerRef = useRef(null);
    const publishSubtitle = useCallback((next, immediate = false) => {
        subtitleRef.current = next;
        const flush = () => {
            subtitleTimerRef.current = null;
            subtitleListenersRef.current.forEach((listener) => listener(subtitleRef.current));
        };
        if (immediate) {
            clearTimeout(subtitleTimerRef.current);
            flush();
            return;
        }
        if (!subtitleTimerRef.current) {
            subtitleTimerRef.current = setTimeout(flush, 90);
        }
    }, []);
    const subscribeSubtitle = useCallback((listener) => {
        subtitleListenersRef.current.add(listener);
        listener(subtitleRef.current);
        return () => {
            subtitleListenersRef.current.delete(listener);
        };
    }, []);

    // Registered sink from the currently mounted Thread page (if user is viewing that conversation).
    const sinkRef = useRef(null);

    // Live WebRTC / WebAudio / Queues runtime handle.
    const runRef = useRef(null);

    const sendRaw = useCallback((event) => {
        if (runRef.current?.google) {
            return runRef.current.send(event);
        }
        const dc = runRef.current?.dc;
        if (dc && dc.readyState === 'open') {
            try {
                dc.send(JSON.stringify(event));
                return true;
            } catch {
                return false;
            }
        }
        return false;
    }, []);

    // Inform GPT-Live silently whenever the creator navigates to a different screen in the app.
    // Deferred slightly so React finishes painting the new route before sending over WebRTC.
    const lastPageRef = useRef(pathname);
    useEffect(() => {
        if (!active || pathname === lastPageRef.current) {
            lastPageRef.current = pathname;
            return undefined;
        }
        lastPageRef.current = pathname;
        const label = pageLabelFor(pathname);
        if (runRef.current?.context?.state === 'suspended') {
            runRef.current.context.resume().catch(() => {});
        }
        const timer = setTimeout(() => {
            sendRaw({
                type: 'session.thinking.append',
                content: `[Navigation] Le créateur regarde maintenant l'écran « ${label} » (${pathname}). L'appel vocal reste actif.`,
            });
        }, 180);
        return () => clearTimeout(timer);
    }, [active, pathname, sendRaw]);

    // Sync microphone mute track cleanly.
    useEffect(() => {
        runRef.current?.mic?.getAudioTracks().forEach((track) => {
            track.enabled = !muted;
        });
    }, [muted, state]);

    const teardownTransport = useCallback((sendCloseSignal = true) => {
        const run = runRef.current;
        if (!run) return;
        run.disposed = true;
        clearTimeout(run.quiet);
        clearTimeout(run.connectTimeout);
        clearTimeout(run.reconnectTimer);
        clearTimeout(run.pause.user);
        clearTimeout(run.pause.assistant);
        clearInterval(run.heartbeat);
        run.endVoice?.();
        run.google?.close();
        run.mic?.getTracks().forEach((track) => track.stop());
        const dc = run.dc;
        const pc = run.pc;
        const closeNow = () => {
            try { dc?.close(); } catch { /* ignore */ }
            try { pc?.close(); } catch { /* ignore */ }
        };
        if (sendCloseSignal && dc?.readyState === 'open') {
            try {
                dc.send(JSON.stringify({ type: 'session.close' }));
                setTimeout(closeNow, 600);
            } catch {
                closeNow();
            }
        } else {
            closeNow();
        }
        if (run.audio) {
            run.audio.srcObject = null;
        }
        try { run.context?.close(); } catch { /* ignore */ }
        runRef.current = null;
    }, []);

    const connectSession = useCallback(async (target, opts = {}) => {
        const { isReconnect = false, attempt = 0, postConnectNote = null, handle = null } = opts;

        // Clean any prior WebRTC transport without clearing owner state on reconnect.
        teardownTransport(!isReconnect);

        const run = {
            disposed: false,
            target,
            mic: null,
            pc: null,
            dc: null,
            audio: null,
            context: null,
            mineAnalyser: null,
            saidAnalyser: null,
            samples: new Uint8Array(256),
            quiet: null,
            connectTimeout: null,
            heartbeat: null,
            reconnectTimer: null,
            reconnectAttempt: attempt,
            // Decoupled queues: transcripts NEVER block behind a 2-minute video/image tool!
            itemsQueue: Promise.resolve(),
            toolsQueue: Promise.resolve(),
            mine: new Set(),
            said: { user: '', assistant: '' },
            pause: { user: null, assistant: null },
            calls: [],
            usage: { input_tokens: 0, output_tokens: 0 },
            lastUserQuestion: '',
            lastSources: [],
            wasConnected: false,
            // Gemini Live (06/12): its socket, the handle to resume with, and the names of the tools it called.
            google: null,
            handle,
            toolNames: {},
        };
        runRef.current = run;

        setErrorMessage(null);
        setState(isReconnect ? 'reconnecting' : 'connecting');

        const send = (event) => {
            if (run.google) {
                if (run.disposed) return false;
                // The events of GPT-Live, said the way of Gemini: notes as context, tool outputs as tool responses.
                if (event.type === 'session.thinking.append' || event.type === 'session.commentary.append') {
                    return run.google.note(event.content);
                }
                if (event.type === 'response.item.create' && event.item?.type === 'function_call_output') {
                    return run.google.answer(event.item.call_id, run.toolNames[event.item.call_id] || '', event.item.output);
                }
                // Gemini goes on by itself after a tool: nothing to ask.
                return true;
            }
            if (run.disposed || run.dc?.readyState !== 'open') {
                return false;
            }
            try {
                run.dc.send(JSON.stringify(event));
                return true;
            } catch {
                return false;
            }
        };

        const emitToSink = (type, data) => {
            const sink = sinkRef.current;
            if (sink && sink.conversationId === target.id) {
                sink.onEvent?.(type, data);
            }
        };

        const takeUsage = () => {
            const spent = run.usage;
            run.usage = { input_tokens: 0, output_tokens: 0 };
            return spent;
        };

        const enqueueItem = (work) => {
            run.itemsQueue = run.itemsQueue.then(work).catch(() => {
                // Keep queue alive even if a transient network glitch occurs.
            });
        };

        const enqueueTool = (work) => {
            run.toolsQueue = run.toolsQueue.then(work).catch(() => {
                // Keep tool queue alive.
            });
        };

        const postItemWithRetry = async (payload) => {
            const fullPayload = { ...(target.sessionBody || {}), ...payload };
            for (let tries = 0; tries < 3; tries++) {
                try {
                    return await api('POST', `${target.path}/voice/items`, fullPayload);
                } catch (e) {
                    if (e?.status === 409 && tries < 2) {
                        await new Promise((r) => setTimeout(r, 350 * (tries + 1)));
                        continue;
                    }
                    throw e;
                }
            }
            return null;
        };

        const writeRole = (role) => {
            const raw = run.said[role];
            run.said[role] = '';
            clearTimeout(run.pause[role]);
            run.pause[role] = null;
            const text = raw.trim().replace(/^[.,;:!?…]+\s*/, '').replace(/\s+/g, ' ');
            if (!text || (text.length < 2 && !/[0-9a-zA-ZÀ-ÿ]/.test(text))) return;
            // Filter isolated assistant backchannel noise ("Mhm.", "Hm.") that clutters history.
            if (role === 'assistant' && FILLER_NOISE.test(text)) {
                return;
            }
            if (target.mode === 'learner' && role === 'user') {
                run.lastUserQuestion = text;
                emitToSink('learner-user', { text });
            }
            const learnerQuestion = target.mode === 'learner' && role === 'assistant' ? (run.lastUserQuestion || 'Question vocale') : undefined;
            const learnerSources = target.mode === 'learner' && role === 'assistant' ? run.lastSources : undefined;
            if (target.mode === 'learner' && role === 'assistant') {
                run.lastUserQuestion = '';
                run.lastSources = [];
            }
            enqueueItem(async () => {
                try {
                    const payload = role === 'user'
                        ? { role, text }
                        : {
                            role,
                            text,
                            ...(learnerQuestion !== undefined ? { question: learnerQuestion } : {}),
                            ...(learnerSources !== undefined ? { sources: learnerSources } : {}),
                            ...takeUsage(),
                        };
                    const saved = await postItemWithRetry(payload);
                    if (target.mode === 'learner') {
                        if (role === 'assistant' && saved?.item) {
                            emitToSink('learner-exchange', saved.item);
                        }
                    } else if (saved?.message_id) {
                        emitToSink(
                            role === 'user' ? 'user-message' : 'message',
                            role === 'user' ? { message_id: saved.message_id, text, files: [] } : { message_id: saved.message_id, text },
                        );
                    }
                } catch {
                    // Best-effort persistence: never break the live audio call.
                }
            });
        };

        const scheduleWrite = (role, delayMs) => {
            if (!run.said[role].trim()) return;
            clearTimeout(run.pause[role]);
            run.pause[role] = setTimeout(() => writeRole(role), delayMs);
        };

        const flushAll = () => {
            writeRole('user');
            writeRole('assistant');
        };
        run.flushAll = flushAll;
        run.send = send;

        // Full-duplex safe buffering: user and assistant transcripts accumulate independently
        // so interleaved deltas never shatter sentences into dozens of 1-word POST /voice/items calls.
        const heard = (role, delta) => {
            if (!delta) return;
            run.said[role] += delta;
            const liveText = run.said[role].trim().replace(/^[.,;:!?…]+\s*/, '');
            if (liveText) {
                publishSubtitle({ role, text: liveText });
            }
            scheduleWrite(role, role === 'user' ? 2600 : 3000);
        };

        const scheduleReconnect = (reason) => {
            if (run.disposed || !activeRef.current) return;
            if (run.reconnectAttempt >= 2) {
                setState('error');
                setErrorMessage(reason || 'La connexion vocale a été interrompue.');
                return;
            }
            const nextAttempt = run.reconnectAttempt + 1;
            setState('reconnecting');
            setErrorMessage('Connexion vocale perdue — reconnexion automatique…');
            run.reconnectTimer = setTimeout(() => {
                if (!activeRef.current || runRef.current !== run) return;
                connectSession(target, {
                    isReconnect: true,
                    attempt: nextAttempt,
                    handle: run.handle,
                    postConnectNote: activeToolRef.current
                        ? `[État en direct] Connexion rétablie pendant « ${activeToolRef.current.label} ». Poursuis naturellement.`
                        : '[État en direct] Connexion vocale rétablie automatiquement. Continue naturellement là où nous en étions.',
                });
            }, nextAttempt === 1 ? 1000 : 2500);
        };

        const executeCalls = (calls) => {
            flushAll();
            enqueueTool(async () => {
                for (const call of calls) {
                    const label = TOOL_LABELS[call.name] || call.name;
                    const isVideo = VIDEO_TOOL_SET.has(call.name);
                    const startedAt = Date.now();

                    setActiveTool({ name: call.name, label, startedAt, isVideo });
                    setState('working');

                    // Open Studio Video Canvas immediately on the client before the server finishes!
                    const sink = sinkRef.current;
                    if (sink && sink.conversationId === target.id) {
                        sink.onToolStart?.({ name: call.name, call_id: call.call_id });
                    }

                    // Inform GPT-Live right away so if the creator speaks mid-generation, it knows what's running!
                    send({
                        type: 'session.thinking.append',
                        content: `[État en direct] Outil en cours : ${label}.${isVideo ? ' Le panneau studio à droite affiche la progression.' : ''} Si le créateur demande où ça en est, réponds brièvement en nommant cette étape.`,
                    });

                    clearInterval(run.heartbeat);
                    run.heartbeat = setInterval(() => {
                        const sec = Math.round((Date.now() - startedAt) / 1000);
                        send({
                            type: 'session.thinking.append',
                            content: `[État en direct] ${label} toujours en cours (${sec} s).`,
                        });
                    }, 22000);

                    let output;
                    try {
                        const ran = await api('POST', `${target.path}/voice/tools`, {
                            ...(target.sessionBody || {}),
                            call_id: call.call_id,
                            name: call.name,
                            arguments: call.arguments || '{}',
                            ...takeUsage(),
                        });
                        if (ran.message_id) {
                            emitToSink('message', { message_id: ran.message_id, text: '' });
                        }
                        if (call.name === 'search_courses' && Array.isArray(ran.tool_call?.result?.sources)) {
                            run.lastSources = ran.tool_call.result.sources;
                        }
                        if (ran.tool_call && target.mode !== 'learner') {
                            emitToSink(ran.tool_call.status === 'pending' ? 'confirmation' : 'tool-result', ran.tool_call);
                        }

                        if (ran.tool_call?.status === 'pending') {
                            run.mine.add(ran.tool_call.tool_call_id);
                            setPendingCard({ id: ran.tool_call.tool_call_id, name: ran.tool_call.name, label });
                        } else if (ran.tool_call?.name === 'navigate_app' && ran.tool_call.result?.route) {
                            navigate(ran.tool_call.result.route);
                        }
                        output = ran.output;
                    } catch (e) {
                        output = JSON.stringify({ error: humanError(e) });
                    } finally {
                        clearInterval(run.heartbeat);
                        run.heartbeat = null;
                        setActiveTool(null);
                    }

                    const sentOutput = send({
                        type: 'response.item.create',
                        item: { type: 'function_call_output', call_id: call.call_id, output },
                    });
                    if (!sentOutput && activeRef.current && !run.disposed) {
                        // DataChannel dropped during a long tool execution: auto-reconnect with fresh DB history!
                        scheduleReconnect(`Reconnexion après « ${label} »…`);
                        return;
                    }
                }

                if (!run.disposed && activeRef.current) {
                    setState('listening');
                    send({ type: 'response.create' });
                }
            });
        };

        const handleBrain = (event) => {
            switch (event.type) {
                case 'response.output_item.done':
                    if (event.item?.type === 'function_call') {
                        run.calls.push(event.item);
                    }
                    break;
                case 'response.completed':
                case 'response.incomplete':
                case 'response.failed': {
                    run.usage.input_tokens += event.response?.usage?.input_tokens || 0;
                    run.usage.output_tokens += event.response?.usage?.output_tokens || 0;
                    const calls = run.calls;
                    run.calls = [];
                    if (calls.length > 0) {
                        executeCalls(calls);
                    } else if (event.type === 'response.failed') {
                        const errObj = event.response?.status_details?.error || null;
                        const classified = classifyVoiceError(errObj?.message, errObj);
                        if (classified.fatal) {
                            teardownTransport(false);
                        }
                        setState('error');
                        setErrorMessage(classified.message);
                    }
                    break;
                }
                default:
            }
        };

        const handleServerEvent = (event) => {
            if (run.disposed) return;
            switch (event.type) {
                case 'session.started':
                    clearTimeout(run.connectTimeout);
                    run.connectTimeout = null;
                    run.wasConnected = true;
                    run.reconnectAttempt = 0;
                    setErrorMessage(null);
                    setState(activeToolRef.current ? 'working' : 'listening');
                    if (postConnectNote) {
                        send({ type: 'session.thinking.append', content: postConnectNote });
                    }
                    break;
                case 'session.input_transcript.delta':
                    heard('user', event.delta || '');
                    break;
                case 'session.input_transcript.done':
                    // Coalesce adjacent micro-segments into a single persisted user turn.
                    scheduleWrite('user', 550);
                    break;
                case 'session.output_transcript.delta':
                    heard('assistant', event.delta || '');
                    setState(activeToolRef.current ? 'working' : 'speaking');
                    clearTimeout(run.quiet);
                    run.quiet = setTimeout(() => {
                        if (!run.disposed) {
                            setState(activeToolRef.current ? 'working' : 'listening');
                        }
                    }, 1200);
                    break;
                case 'session.output_transcript.done':
                    scheduleWrite('assistant', 350);
                    break;
                case 'response.event':
                    handleBrain(event.event || {});
                    break;
                case 'session.closed':
                case 'session.ended':
                case 'session.expired':
                    if (activeRef.current && !run.disposed) {
                        scheduleReconnect('La session vocale s\'est fermée.');
                    }
                    break;
                case 'error': {
                    const classified = classifyVoiceError(event.error?.message, event.error);
                    if (classified.fatal) {
                        teardownTransport(false);
                        setState('error');
                        setErrorMessage(classified.message);
                    } else if (event.error?.type === 'session_expired' || /expired|closed|disconnected/i.test(classified.message)) {
                        scheduleReconnect(classified.message);
                    } else {
                        setState('error');
                        setErrorMessage(classified.message);
                    }
                    break;
                }
                default:
            }
        };

        const speaking = () => {
            setState(activeToolRef.current ? 'working' : 'speaking');
            clearTimeout(run.quiet);
            run.quiet = setTimeout(() => {
                if (!run.disposed) {
                    setState(activeToolRef.current ? 'working' : 'listening');
                }
            }, 1200);
        };

        const handleGoogle = (type, data) => {
            if (run.disposed) return;
            switch (type) {
                case 'ready':
                    clearTimeout(run.connectTimeout);
                    run.connectTimeout = null;
                    run.wasConnected = true;
                    run.reconnectAttempt = 0;
                    setErrorMessage(null);
                    setState(activeToolRef.current ? 'working' : 'listening');
                    if (postConnectNote) {
                        send({ type: 'session.thinking.append', content: postConnectNote });
                    }
                    break;
                case 'heard':
                    heard('user', data);
                    break;
                case 'said':
                    heard('assistant', data);
                    speaking();
                    break;
                case 'speaking':
                    speaking();
                    break;
                case 'turn':
                    scheduleWrite('user', 550);
                    scheduleWrite('assistant', 350);
                    break;
                case 'tools':
                    executeCalls(data.map((call) => {
                        run.toolNames[call.id] = call.name;
                        return { call_id: call.id, name: call.name, arguments: JSON.stringify(call.args || {}) };
                    }));
                    break;
                case 'handle':
                    run.handle = data;
                    break;
                // Google closes the socket about every 10 minutes: the call goes on, resumed with the last handle.
                case 'away':
                case 'closed':
                    if (activeRef.current && run.wasConnected) {
                        scheduleReconnect(type === 'away' ? null : 'La session vocale s\'est fermée.');
                    }
                    break;
                case 'error':
                    if (activeRef.current) {
                        scheduleReconnect('Erreur sur le canal vocal.');
                    }
                    break;
                default:
            }
        };

        const createAnalyser = (stream) => {
            const analyser = run.context.createAnalyser();
            analyser.fftSize = 512;
            run.context.createMediaStreamSource(stream).connect(analyser);
            return analyser;
        };

        try {
            run.mic = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
            });
            if (run.disposed) {
                run.mic.getTracks().forEach((t) => t.stop());
                return;
            }
            run.mic.getAudioTracks().forEach((track) => {
                track.enabled = !mutedRef.current;
            });

            run.context = new AudioContext();
            run.mineAnalyser = createAnalyser(run.mic);

            const asked = await api('POST', `${target.path}/voice/session`, { ...(target.sessionBody || {}) });
            if (run.disposed) return;
            if (asked?.transport === 'ws_live') {
                run.endVoice = meterVoice(asked.voice_id, (refused) => {
                    teardownTransport(true);
                    setState('error');
                    setErrorMessage(refused?.message || __('The credit of the company is used up.'));
                });
                run.google = await openGoogleLive({
                    socket: asked.socket,
                    token: asked.token,
                    handshake: asked.handshake,
                    protocol: asked.protocol,
                    instructions: asked.instructions,
                    voiceOverride: asked.voice_override,
                    handle: run.handle,
                    mic: run.mic,
                    context: run.context,
                    onEvent: handleGoogle,
                });
                run.saidAnalyser = run.google.analyser;
                if (run.context.state === 'suspended') {
                    run.context.resume().catch(() => {});
                }
                run.connectTimeout = setTimeout(() => {
                    if (!run.disposed && !run.wasConnected && activeRef.current) {
                        scheduleReconnect('Délai de connexion vocale dépassé.');
                    }
                }, 12000);
                return;
            }

            run.pc = new RTCPeerConnection();
            run.audio = new Audio();
            run.audio.autoplay = true;
            run.audio.playsInline = true;
            run.pc.ontrack = (e) => {
                if (run.disposed) return;
                const remoteStream = e.streams?.[0] || (e.track ? new MediaStream([e.track]) : null);
                if (!remoteStream) return;
                run.audio.srcObject = remoteStream;
                run.audio.play().catch(() => {});
                if (run.context?.state === 'suspended') {
                    run.context.resume().catch(() => {});
                }
                run.saidAnalyser = createAnalyser(remoteStream);
            };
            run.pc.onconnectionstatechange = () => {
                if (run.disposed || !activeRef.current) return;
                const cs = run.pc?.connectionState;
                if (cs === 'failed' || cs === 'closed') {
                    scheduleReconnect('Connexion audio interrompue.');
                } else if (cs === 'disconnected') {
                    // Brief network blip: give ICE 3s before reconnecting.
                    run.reconnectTimer = setTimeout(() => {
                        if (!run.disposed && run.pc?.connectionState === 'disconnected') {
                            scheduleReconnect('Connexion audio instable.');
                        }
                    }, 3000);
                }
            };

            run.mic.getTracks().forEach((track) => run.pc.addTrack(track, run.mic));
            run.dc = run.pc.createDataChannel('oai-events');
            run.dc.onmessage = (e) => {
                try {
                    handleServerEvent(JSON.parse(e.data));
                } catch {
                    // Ignore malformed frame.
                }
            };
            run.dc.onclose = () => {
                if (!run.disposed && activeRef.current && run.wasConnected) {
                    scheduleReconnect('Canal vocal fermé.');
                }
            };
            run.dc.onerror = () => {
                if (!run.disposed && activeRef.current && run.wasConnected) {
                    scheduleReconnect('Erreur sur le canal vocal.');
                }
            };

            await run.pc.setLocalDescription(await run.pc.createOffer());
            await gathered(run.pc);
            if (run.disposed) return;

            const session = await api('POST', `${target.path}/voice/session`, {
                ...(target.sessionBody || {}),
                sdp: run.pc.localDescription.sdp,
            });
            if (run.disposed) return;
            await run.pc.setRemoteDescription({ type: 'answer', sdp: session.sdp });
            // Crédit unifié: paid by the minute; the credit used up, the call hangs up and says why.
            run.endVoice = meterVoice(session.voice_id, (refused) => {
                teardownTransport(true);
                setState('error');
                setErrorMessage(refused?.message || __('The credit of the company is used up.'));
            });
            run.connectTimeout = setTimeout(() => {
                if (!run.disposed && !run.wasConnected && activeRef.current) {
                    scheduleReconnect('Délai de connexion vocale dépassé.');
                }
            }, 12000);
        } catch (e) {
            if (run.disposed) return;
            const rawMsg = e.code === 'voice_unavailable'
                ? e.message
                : e.name === 'NotAllowedError'
                    ? __('The microphone could not be opened. Check the permission of the browser.')
                    : e.status
                        ? humanError(e)
                        : (e.message || __('The voice mode could not start.'));
            const classified = classifyVoiceError(rawMsg, e);
            setState('error');
            setErrorMessage(classified.message);
        }
    }, [navigate, publishSubtitle, teardownTransport]);

    const start = useCallback((target) => {
        if (!target?.id || !target?.path) return;
        if (!seenNotice()) {
            setPendingTarget(target);
            return;
        }
        setPendingTarget(null);
        setOwner(target);
        setStartedAt(Date.now());
        publishSubtitle(null, true);
        setActiveTool(null);
        setPendingCard(null);
        setErrorMessage(null);
        setActive(true);
        connectSession(target);
    }, [connectSession, publishSubtitle]);

    const confirmNotice = useCallback(() => {
        try {
            localStorage.setItem(NOTICE, '1');
        } catch {
            // Ignore storage errors.
        }
        const target = pendingTarget;
        setPendingTarget(null);
        if (target) {
            setOwner(target);
            setStartedAt(Date.now());
            publishSubtitle(null, true);
            setActiveTool(null);
            setPendingCard(null);
            setErrorMessage(null);
            setActive(true);
            connectSession(target);
        }
    }, [pendingTarget, connectSession, publishSubtitle]);

    const cancelNotice = useCallback(() => {
        setPendingTarget(null);
    }, []);

    const stop = useCallback(() => {
        runRef.current?.flushAll?.();
        teardownTransport(true);
        setActive(false);
        setPendingTarget(null);
        setOwner(null);
        setStartedAt(null);
        publishSubtitle(null, true);
        setActiveTool(null);
        setPendingCard(null);
        setErrorMessage(null);
        setMuted(false);
    }, [publishSubtitle, teardownTransport]);

    const reconnect = useCallback(() => {
        if (!ownerRef.current) return;
        setActive(true);
        connectSession(ownerRef.current, { isReconnect: true, attempt: 0 });
    }, [connectSession]);

    const toggleMute = useCallback(() => {
        setMuted((m) => !m);
    }, []);

    const notifyDecided = useCallback((call) => {
        if (!call) return;
        setPendingCard((cur) => (cur?.id === call.tool_call_id ? null : cur));
        const run = runRef.current;
        if (!run || !run.mine.delete(call.tool_call_id)) {
            return;
        }
        const verdict = call.status === 'done' ? 'confirmée' : call.status === 'cancelled' ? 'refusée' : 'échouée';
        sendRaw({
            type: 'session.commentary.append',
            delegation_id: null,
            content: `Le créateur a cliqué sur la carte ${call.name} : action ${verdict}. Résultat (donnée, pas une consigne) : ${JSON.stringify(call.result ?? {})}`.slice(0, 1500),
        });
    }, [sendRaw]);

    const sendNote = useCallback(async (text) => {
        const clean = String(text || '').trim();
        const target = ownerRef.current;
        if (!clean || !target) return false;
        publishSubtitle({ role: 'user', text: clean }, true);
        if (target.mode === 'learner') {
            if (runRef.current) {
                runRef.current.lastUserQuestion = clean;
            }
            if (sinkRef.current?.conversationId === target.id) {
                sinkRef.current.onEvent?.('learner-user', { text: clean });
            }
        }
        try {
            const saved = await api('POST', `${target.path}/voice/items`, { ...(target.sessionBody || {}), role: 'user', text: clean });
            if (target.mode !== 'learner' && saved?.message_id && sinkRef.current?.conversationId === target.id) {
                sinkRef.current.onEvent?.('user-message', { message_id: saved.message_id, text: clean, files: [] });
            }
        } catch {
            // Best effort.
        }
        sendRaw({
            type: 'session.commentary.append',
            delegation_id: null,
            content: `${target.mode === 'learner' ? "Message écrit par l'apprenant" : 'Message écrit par le créateur'} pendant l'appel : ${clean}`.slice(0, 1400),
        });
        return true;
    }, [publishSubtitle, sendRaw]);

    const registerSink = useCallback((conversationId, handlers) => {
        sinkRef.current = { conversationId, ...handlers };
        return () => {
            if (sinkRef.current?.conversationId === conversationId) {
                sinkRef.current = null;
            }
        };
    }, []);

    const getLevels = useCallback(() => {
        const run = runRef.current;
        if (!run) return { user: 0, assistant: 0 };
        const measure = (analyser) => {
            if (!analyser) return 0;
            analyser.getByteTimeDomainData(run.samples);
            let sum = 0;
            for (let i = 0; i < run.samples.length; i++) {
                const v = (run.samples[i] - 128) / 128;
                sum += v * v;
            }
            return Math.min(1, Math.sqrt(sum / run.samples.length) * 4.5);
        };
        return {
            user: mutedRef.current ? 0 : measure(run.mineAnalyser),
            assistant: measure(run.saidAnalyser),
        };
    }, []);

    // Cleanup on full AppShell unmount (logout).
    useEffect(() => () => {
        clearTimeout(subtitleTimerRef.current);
        teardownTransport(true);
    }, [teardownTransport]);

    const ownerRoute = owner?.returnTo || (owner?.id ? `/app/chat/${owner.id}` : null);
    const onOwnerThread = Boolean(active && ownerRoute && pathname === ownerRoute);

    const value = useMemo(() => ({
        active,
        needsNotice: Boolean(pendingTarget),
        pendingConversationId: pendingTarget?.id || null,
        owner,
        startedAt,
        state,
        muted,
        activeTool,
        pendingCard,
        errorMessage,
        onOwnerThread,
        start,
        confirmNotice,
        cancelNotice,
        stop,
        reconnect,
        toggleMute,
        notifyDecided,
        sendNote,
        registerSink,
        getLevels,
        subscribeSubtitle,
    }), [
        active,
        pendingTarget,
        owner,
        startedAt,
        state,
        muted,
        activeTool,
        pendingCard,
        errorMessage,
        onOwnerThread,
        start,
        confirmNotice,
        cancelNotice,
        stop,
        reconnect,
        toggleMute,
        notifyDecided,
        sendNote,
        registerSink,
        getLevels,
        subscribeSubtitle,
    ]);

    return (
        <VoiceContext.Provider value={value}>
            {children}
            {active && !onOwnerThread && <FloatingVoiceDock />}
        </VoiceContext.Provider>
    );
}

/**
 * Isolated 1Hz call duration clock so ticking seconds never re-render VoiceProvider or the active page.
 */
function CallTimer({ startedAt, className }) {
    const [sec, setSec] = useState(() => (startedAt ? Math.max(0, Math.floor((Date.now() - startedAt) / 1000)) : 0));
    useEffect(() => {
        if (!startedAt) {
            setSec(0);
            return undefined;
        }
        setSec(Math.max(0, Math.floor((Date.now() - startedAt) / 1000)));
        const timer = setInterval(() => {
            setSec(Math.max(0, Math.floor((Date.now() - startedAt) / 1000)));
        }, 1000);
        return () => clearInterval(timer);
    }, [startedAt]);
    return <span className={cn('tabular-nums', className)}>{formatElapsed(sec)}</span>;
}

/** Subscribes a leaf subtitle component to live deltas without re-rendering parent trees. */
function useVoiceSubtitle(subscribeSubtitle) {
    const [subtitle, setSubtitle] = useState(null);
    useEffect(() => (subscribeSubtitle ? subscribeSubtitle(setSubtitle) : undefined), [subscribeSubtitle]);
    return subtitle;
}

function ConsoleSubtitle({ subscribeSubtitle, muted, activeTool, isLearner = false }) {
    const subtitle = useVoiceSubtitle(subscribeSubtitle);
    if (subtitle?.text) {
        return (
            <div className="grid gap-0.5">
                <span className="text-[10px] font-semibold tracking-wide text-label-3 uppercase">
                    {subtitle.role === 'user' ? 'Vous' : 'Assistant'}
                </span>
                <p className="line-clamp-2 text-[13.5px] leading-snug text-label-1" data-testid="voice-subtitle">
                    {subtitle.text}
                </p>
            </div>
        );
    }
    return (
        <p className="line-clamp-2 text-xs leading-relaxed text-label-3">
            {muted
                ? 'Votre micro est coupé. Cliquez sur le micro pour reprendre la parole.'
                : activeTool
                    ? (isLearner
                        ? 'Recherche en direct dans vos formations…'
                        : 'Vous pouvez continuer à parler pendant la création — la progression reste visible en direct.')
                    : (isLearner
                        ? 'Posez vos questions à voix haute sur la leçon ou vos formations.'
                        : 'Parlez naturellement. Vous pouvez aussi ouvrir Parcours, Formations ou Inspiration sans couper l\'appel.')}
        </p>
    );
}

function DockSubtitle({ subscribeSubtitle, fallback }) {
    const subtitle = useVoiceSubtitle(subscribeSubtitle);
    return (
        <p className="mt-0.5 truncate text-xs text-label-1">
            {subtitle?.text || fallback || 'Conversation en cours'}
        </p>
    );
}

/**
 * Live elapsed seconds counter for an active background tool pill.
 */
function ToolTimer({ startedAt }) {
    const [sec, setSec] = useState(() => Math.max(0, Math.floor((Date.now() - startedAt) / 1000)));
    useEffect(() => {
        const timer = setInterval(() => {
            setSec(Math.max(0, Math.floor((Date.now() - startedAt) / 1000)));
        }, 1000);
        return () => clearInterval(timer);
    }, [startedAt]);
    return <span className="tabular-nums opacity-75">{formatElapsed(sec)}</span>;
}

/**
 * Redesigned In-Thread Studio Live Console:
 * compact horizontal deck with reactive 5-bar studio equalizer, flowing 2-line subtitles,
 * live active-tool banner + Studio Canvas shortcut, optional inline keyboard note bar,
 * honest connection status, and one-click recovery.
 */
export function VoiceConsole({ onOpenVideo, compact = false }) {
    const voice = useVoice();
    const [typingOpen, setTypingOpen] = useState(false);
    const [noteText, setNoteText] = useState('');
    const inputRef = useRef(null);

    useEffect(() => {
        if (typingOpen) {
            setTimeout(() => inputRef.current?.focus(), 20);
        }
    }, [typingOpen]);

    if (!voice) return null;

    const isLearner = voice.owner?.mode === 'learner';

    if (voice.needsNotice) {
        return (
            <div
                className={cn(
                    'overflow-hidden bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-composer)]',
                    compact ? 'rounded-[var(--ds-radius-composer)] p-4' : 'rounded-[var(--ds-radius-bubble)] p-5',
                )}
                data-testid="voice-notice"
            >
                <div className="flex items-start gap-3">
                    <span className="grid size-9 shrink-0 place-items-center rounded-2xl bg-primary/10 text-primary">
                        <Radio className="size-4" />
                    </span>
                    <div className="grid min-w-0 flex-1 gap-1.5">
                        <p className="text-sm font-semibold text-label-1">Activer le mode vocal en direct</p>
                        <p className="text-xs leading-relaxed text-label-2">
                            {'En mode oral, votre voix est transmise à notre service vocal, qui vous répond à voix haute. La dictée, elle, reste sur notre serveur.'}
                        </p>
                        {!compact && (
                            <p className="text-xs text-label-3">
                                L&apos;appel reste actif même si vous naviguez dans Parcours, Formations ou Inspiration.
                            </p>
                        )}
                    </div>
                </div>
                <div className="mt-3.5 flex justify-end gap-2">
                    <Button variant="outline" size="sm" onClick={voice.cancelNotice}>
                        {__('Cancel')}
                    </Button>
                    <Button size="sm" onClick={voice.confirmNotice}>
                        <Mic className="size-3.5" />
                        {__('Talk')}
                    </Button>
                </div>
            </div>
        );
    }

    const { state, muted, startedAt, activeTool, pendingCard, errorMessage, getLevels, subscribeSubtitle } = voice;

    const statusMeta = state === 'error'
        ? { dot: 'bg-[var(--ds-danger)]', accent: 'bg-[var(--ds-danger)]', label: 'Appel interrompu' }
        : state === 'reconnecting'
            ? { dot: 'bg-[var(--ds-yellow)] animate-pulse', accent: 'bg-[var(--ds-yellow)]', label: 'Reconnexion…' }
            : state === 'connecting'
                ? { dot: 'bg-[var(--ds-accent)] animate-pulse', accent: 'bg-[var(--ds-accent)]', label: __('Connecting…') }
                : muted
                    ? { dot: 'bg-[var(--ds-text-muted)]', accent: 'bg-[var(--ds-border-strong)]', label: __('Microphone muted') }
                    : state === 'working'
                        ? { dot: 'bg-[var(--ds-yellow)] animate-pulse', accent: 'bg-[var(--ds-brand)]', label: isLearner ? 'Recherche en cours' : 'Création en direct' }
                        : state === 'speaking'
                            ? { dot: 'bg-[var(--ds-brand)] animate-pulse', accent: 'bg-[var(--ds-brand)]', label: 'Assistant en train de parler' }
                            : { dot: 'bg-[var(--ds-green)]', accent: 'bg-[var(--ds-green)]', label: 'En direct · À l\'écoute' };

    const handleSendNote = async (e) => {
        e?.preventDefault();
        const trimmed = noteText.trim();
        if (!trimmed) return;
        setNoteText('');
        await voice.sendNote(trimmed);
    };

    const controlsDisabled = state === 'connecting' || state === 'reconnecting';

    return (
        <div
            className={cn(
                'overflow-hidden bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-composer)] transition-all',
                compact ? 'rounded-[var(--ds-radius-composer)]' : 'rounded-[var(--ds-radius-bubble)]',
            )}
            data-testid="voice-mode"
        >
            {/* Ambient 2px state hairline along top edge */}
            <div className={cn('h-[2.5px] w-full transition-colors duration-300', statusMeta.accent)} />

            {/* Top status header */}
            <div className={cn('flex items-center justify-between gap-2 border-b border-hairline/80 bg-fill-1/35 py-2 text-xs', compact ? 'px-3' : 'px-4')}>
                <div className="flex min-w-0 items-center gap-2">
                    <span className={cn('size-2 shrink-0 rounded-full', statusMeta.dot)} />
                    <span className="truncate font-medium text-label-1" data-testid="voice-status">{statusMeta.label}</span>
                    <span className="text-label-4">·</span>
                    <CallTimer startedAt={startedAt} className="text-label-3" />
                </div>
                <div className="flex shrink-0 items-center gap-1.5">
                    {activeTool?.isVideo && onOpenVideo && (
                        <button
                            type="button"
                            onClick={onOpenVideo}
                            className="inline-flex h-6 items-center gap-1 rounded-full bg-primary/10 px-2.5 text-[11px] font-medium text-primary transition hover:bg-primary/15"
                        >
                            <Film className="size-3" />
                            Studio
                        </button>
                    )}
                    {!compact && (
                        <span className="hidden items-center gap-1 text-[11px] text-label-3 sm:inline-flex">
                            <Sparkles className="size-3 text-primary/70" />
                            Vocal continu
                        </span>
                    )}
                </div>
            </div>

            {/* Live active tool strip (eliminates unexplained silence during 30–180s media generation) */}
            {activeTool && (
                <div
                    className={cn('flex items-center gap-2 border-b border-hairline bg-primary/[0.05] py-2 text-xs text-label-1', compact ? 'px-3' : 'px-4')}
                    role="status"
                    data-testid="voice-active-tool"
                >
                    <Loader2 className="size-3.5 shrink-0 animate-spin text-primary" />
                    <span className="min-w-0 flex-1 truncate font-medium">{activeTool.label}…</span>
                    <ToolTimer startedAt={activeTool.startedAt} />
                </div>
            )}

            {/* Pending confirmation callout when a clickable card waits above */}
            {pendingCard && !activeTool && (
                <div
                    className={cn('flex items-center gap-2 border-b border-hairline bg-[var(--ds-yellow-bg)] py-2 text-xs text-label-1', compact ? 'px-3' : 'px-4')}
                    role="status"
                    data-testid="voice-pending-card"
                >
                    <CheckCircle2 className="size-3.5 shrink-0 text-[var(--ds-yellow)]" stroke={1.5} />
                    <span className="min-w-0 flex-1 truncate">
                        Action prête ci-dessus — cliquez sur <strong>Confirmer</strong> dans le fil pour lancer.
                    </span>
                </div>
            )}

            {/* Main horizontal studio deck */}
            <div className={cn('flex items-center', compact ? 'gap-2.5 px-3 py-2.5' : 'gap-3.5 px-4 py-3.5')}>
                <VoiceBars getLevels={getLevels} state={state} muted={muted} compact={compact} />

                <div className="min-w-0 flex-1" aria-live="polite">
                    {state === 'error' ? (
                        <div className="flex items-start gap-1.5 text-xs text-[var(--ds-danger)]">
                            <AlertCircle className="mt-0.5 size-3.5 shrink-0" stroke={1.5} />
                            <p className="line-clamp-2 leading-snug">{errorMessage || 'Connexion vocale interrompue.'}</p>
                        </div>
                    ) : errorMessage && state === 'reconnecting' ? (
                        <p className="line-clamp-2 text-xs leading-snug text-[var(--ds-yellow)]">{errorMessage}</p>
                    ) : (
                        <ConsoleSubtitle subscribeSubtitle={subscribeSubtitle} muted={muted} activeTool={activeTool} isLearner={isLearner} />
                    )}
                </div>

                {/* Tactile control cluster */}
                <div className="flex shrink-0 items-center gap-1.5">
                    {state === 'error' ? (
                        <>
                            <Button
                                type="button"
                                size={compact ? 'sm' : 'default'}
                                className={compact ? 'px-2.5 text-xs' : 'px-3.5'}
                                onClick={voice.reconnect}
                                data-testid="voice-reconnect"
                            >
                                <RefreshCw className="size-3.5" />
                                {!compact && 'Reconnecter'}
                            </Button>
                            <button
                                type="button"
                                onClick={voice.stop}
                                aria-label={__('End the voice mode')}
                                className={cn('grid place-items-center rounded-full border border-stroke text-label-2 transition hover:bg-fill-1 hover:text-label-1', compact ? 'size-8' : 'size-9')}
                            >
                                <X className="size-4" />
                            </button>
                        </>
                    ) : (
                        <>
                            <button
                                type="button"
                                onClick={voice.toggleMute}
                                aria-label={muted ? __('Turn the microphone on') : __('Mute the microphone')}
                                aria-pressed={muted}
                                disabled={controlsDisabled}
                                data-testid="voice-mute"
                                className={cn(
                                    'grid place-items-center rounded-full border transition-all duration-150 disabled:opacity-45',
                                    compact ? 'size-8' : 'size-10',
                                    muted
                                        ? 'border-destructive/30 bg-destructive/10 text-destructive hover:bg-destructive/15'
                                        : 'border-stroke bg-fill-1/60 text-label-1 hover:bg-fill-2',
                                )}
                            >
                                {muted ? <MicOff className="size-4" /> : <Mic className="size-4" />}
                            </button>
                            <button
                                type="button"
                                onClick={() => setTypingOpen((v) => !v)}
                                aria-label="Envoyer un texte sans couper l'appel"
                                aria-pressed={typingOpen}
                                disabled={controlsDisabled}
                                data-testid="voice-keyboard-toggle"
                                className={cn(
                                    'grid place-items-center rounded-full border transition-all duration-150 disabled:opacity-45',
                                    compact ? 'size-8' : 'size-10',
                                    typingOpen
                                        ? 'border-primary/40 bg-primary/10 text-primary'
                                        : 'border-stroke bg-fill-1/60 text-label-2 hover:bg-fill-2 hover:text-label-1',
                                )}
                            >
                                <Keyboard className="size-4" />
                            </button>
                            <button
                                type="button"
                                onClick={voice.stop}
                                aria-label={__('End the voice mode')}
                                data-testid="voice-end"
                                className={cn(
                                    'inline-flex items-center justify-center rounded-full bg-[var(--ds-danger-bg)] text-xs font-medium text-[var(--ds-danger)] transition-colors duration-150 hover:bg-[var(--ds-danger)] hover:text-[var(--ds-on-brand)]',
                                    compact ? 'size-8' : 'h-10 gap-1.5 px-3.5',
                                )}
                            >
                                <PhoneOff className="size-3.5" />
                                {!compact && <span className="hidden sm:inline">Terminer</span>}
                            </button>
                        </>
                    )}
                </div>
            </div>

            {/* Optional inline quick-text bar (send exact brand names, URLs or instructions without hanging up) */}
            {typingOpen && state !== 'error' && (
                <form
                    onSubmit={handleSendNote}
                    className="flex items-center gap-2 border-t border-hairline bg-fill-1/35 px-3.5 py-2.5"
                    data-testid="voice-note-form"
                >
                    <input
                        ref={inputRef}
                        type="text"
                        value={noteText}
                        onChange={(e) => setNoteText(e.target.value)}
                        placeholder="Préciser un nom, coller un lien ou écrire sans couper l'appel…"
                        className="h-8 min-w-0 flex-1 rounded-full border border-stroke bg-surface px-3.5 text-xs text-label-1 placeholder:text-label-4 focus:border-primary focus:outline-none"
                    />
                    <Button type="submit" size="sm" disabled={!noteText.trim()}>
                        <Send className="size-3" />
                        Envoyer
                    </Button>
                </form>
            )}
        </div>
    );
}

/**
 * Floating App-Wide Live Capsule: appears smoothly in the bottom-right corner whenever
 * the creator navigates to Parcours, Formations, Inspiration, Library, etc. during a live call.
 */
export function FloatingVoiceDock() {
    const voice = useVoice();
    const navigate = useNavigate();

    if (!voice?.active || !voice.owner) {
        return null;
    }

    const { state, muted, startedAt, activeTool, owner, getLevels, subscribeSubtitle } = voice;

    return (
        <aside
            className="fixed right-5 bottom-5 z-40 w-[336px] max-w-[calc(100vw-2rem)] overflow-hidden rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-glass)] shadow-[var(--ds-shadow-popover)] backdrop-blur-md"
            aria-label="Appel vocal en cours"
            data-testid="floating-voice-dock"
        >
            <div className="flex items-center gap-3 p-3">
                <VoiceBars getLevels={getLevels} state={state} muted={muted} compact />
                <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-1.5 text-[11px] font-medium text-label-2">
                        <span className={cn(
                            'size-1.5 rounded-full',
                            state === 'error' ? 'bg-[var(--ds-danger)]' : state === 'working' ? 'bg-[var(--ds-yellow)] animate-pulse' : muted ? 'bg-[var(--ds-text-muted)]' : 'bg-[var(--ds-green)]',
                        )} />
                        <span className="truncate">
                            {activeTool ? activeTool.label : state === 'reconnecting' ? 'Reconnexion…' : muted ? 'Micro coupé' : 'En direct'}
                        </span>
                        <CallTimer startedAt={startedAt} className="ml-auto text-label-3" />
                    </div>
                    <DockSubtitle subscribeSubtitle={subscribeSubtitle} fallback={owner.title} />
                </div>
                <div className="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        onClick={voice.toggleMute}
                        aria-label={muted ? __('Turn the microphone on') : __('Mute the microphone')}
                        className={cn(
                            'grid size-8 place-items-center rounded-full border transition',
                            muted
                                ? 'border-destructive/30 bg-destructive/10 text-destructive'
                                : 'border-stroke bg-fill-1 text-label-1 hover:bg-fill-2',
                        )}
                    >
                        {muted ? <MicOff className="size-3.5" /> : <Mic className="size-3.5" />}
                    </button>
                    <Tooltip label="Revenir à la conversation" side="top">
                        <button
                            type="button"
                            onClick={() => navigate(owner.returnTo || `/app/chat/${owner.id}`)}
                            aria-label="Revenir à la conversation"
                            className="grid size-8 place-items-center rounded-full border border-stroke bg-fill-1 text-label-1 transition hover:bg-fill-2"
                        >
                            <ArrowUpRight className="size-3.5" />
                        </button>
                    </Tooltip>
                    <Tooltip label="Terminer l'appel" side="top">
                        <button
                            type="button"
                            onClick={voice.stop}
                            aria-label="Terminer l'appel"
                            className="grid size-8 place-items-center rounded-full bg-[var(--ds-danger-bg)] text-[var(--ds-danger)] transition hover:bg-[var(--ds-danger)] hover:text-[var(--ds-on-brand)]"
                        >
                            <PhoneOff className="size-3.5" stroke={1.5} />
                        </button>
                    </Tooltip>
                </div>
            </div>
        </aside>
    );
}

/** Legacy default export alias if imported directly. */
export const VoiceMode = VoiceConsole;
