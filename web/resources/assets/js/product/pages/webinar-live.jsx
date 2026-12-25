import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconBan as Ban, IconCalendar as Calendar, IconCheck as Check, IconCircleCheck as CheckCircle2, IconClock as Clock, IconDownload as Download, IconExternalLink as ExternalLink, IconFileText as FileText, IconWorld as Globe, IconSchool as GraduationCap, IconHandStop as Hand, IconHelpCircle as HelpCircle, IconLink as Link2, IconLoader2 as Loader2, IconLock as Lock, IconMessage as MessageSquare, IconMicrophone as Mic, IconMicrophoneOff as MicOff, IconScreenShare as MonitorPlay, IconPointer as MousePointer2, IconPlayerPause as Pause, IconPhoneOff as PhoneOff, IconPlayerPlay as Play, IconPresentation as Presentation, IconRadio as Radio, IconRefresh as RefreshCw, IconSend as Send, IconShieldCheck as ShieldCheck, IconSparkles as Sparkles, IconThumbUp as ThumbsUp, IconLockOpen as Unlock, IconUsers as Users, IconVolume as Volume2, IconVolumeOff as VolumeX, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, Loading, PageHeader } from '../common';
import { api, boot, canSeeTeams, cn, humanError, meterVoice } from '../lib';
import { WebinarRelayClient } from '../lib/webinar-relay-client';
import { UnfoldSidebar, accentStyle, useSession } from '../shell';
import { Button } from '../ui/button';
import {
    ChatAssistantTurn, ChatComposer, ChatHeader, ChatMessageActions, ChatStreamingDots, ChatThreadViewport, ChatUserBubble,
} from '../ui/chat-primitives';
import { IconButton } from '../ui/icon-button';
import { Input } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Tooltip } from '../ui/tooltip';
import { LivePollOverlay } from './demo-live-config';
import { VoiceBars } from './VoiceMode.jsx';
import { openGoogleLive } from '../media/googleLive';

const LazyPdfViewer = lazy(() => import('../media/PdfViewer').then((m) => ({ default: m.PdfViewer })));

/** Conservative detector for explicit spoken hang-up commands in 1-to-1 voice calls (fallback if the voice model forgets `conclude_webinar`). */
function isExplicitHangUpPhrase(text) {
    const clean = String(text || '').trim().toLowerCase();
    if (!clean || clean.length > 180) return false;
    if (/\b(ne\s+\w+\s+pas|coupe[rz]?\s+pas|raccroche[rz]?\s+pas|arr[êe]te[rz]?\s+pas|pas\s+encore|sans\s+couper|don't\s+hang\s+up|not\s+yet)\b/i.test(clean)) {
        return false;
    }
    if (/\b(micro|son|audio|vid[ée]o|musique|cam[ée]ra|partage)\b/i.test(clean)) {
        return false;
    }
    return /(?:^|[\s,;.!?])(?:raccroche[rz]?|tu\s+peux\s+(?:te\s+)?couper|tu\s+peux\s+raccrocher|on\s+(?:peut\s+)?(?:couper|raccrocher)|coupe(?:[- ]toi|\s+(?:l['’]appel|la\s+d[ée]mo|la\s+session|le\s+live|tout|maintenant))?|se\s+couper|(?:arr[êe]te[rz]?|termine[rz]?|cl[ôo]ture[rz]?|ferme[rz]?|quitte[rz]?)\s+(?:l['’]appel|la\s+d[ée]mo|la\s+session|le\s+live|l['’]onboarding)|fin\s+de\s+(?:l['’]appel|la\s+d[ée]mo|la\s+session)|hang\s+up|end\s+(?:the\s+)?(?:call|demo|session)|disconnect(?:\s+now)?)(?:$|[\s,;.!?])/i.test(clean);
}

function formatCountdown(totalSec) {
    const s = Math.max(0, Math.floor(totalSec));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    const sec = s % 60;
    const hms = `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
    return d > 0 ? `${d}j ${hms}` : hms;
}

/**
 * Branded Waiting Room shown when an attendee opens a scheduled Webinar room before its start time.
 * Automatically transitions into the live session when the server-anchored countdown reaches 0.
 */
function WebinarWaitingRoom({ room, agentName, waitingUntil, onReady, isEmbed, onCloseEmbed }) {
    const [leftSec, setLeftSec] = useState(() => Math.max(0, Math.floor(waitingUntil - Date.now() / 1000)));
    const readyTriggered = useRef(false);

    useEffect(() => {
        const tick = () => {
            const next = Math.max(0, Math.floor(waitingUntil - Date.now() / 1000));
            setLeftSec(next);
            if (next <= 0 && !readyTriggered.current) {
                readyTriggered.current = true;
                onReady?.();
            }
        };
        tick();
        const timer = setInterval(tick, 1000);
        return () => clearInterval(timer);
    }, [waitingUntil, onReady]);

    const startsFormatted = (() => {
        try {
            return new Date(waitingUntil * 1000).toLocaleString('fr-FR', {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                hour: '2-digit',
                minute: '2-digit',
                ...(room?.webinar?.timezone ? { timeZone: room.webinar.timezone } : {}),
            });
        } catch {
            return '';
        }
    })();

    const agenda = Array.isArray(room?.webinar?.deck_pages) && room.webinar.deck_pages.length > 0
        ? room.webinar.deck_pages.slice(0, 6).map((p) => p.title)
        : [];

    return (
        <div
            className="relative flex min-h-dvh flex-col items-center justify-center bg-[var(--ds-surface-0)] px-5 py-10 text-[var(--ds-text-primary)]"
            data-testid="webinar-waiting-room"
        >
            {isEmbed && (
                <IconButton label={__('Close')} onClick={onCloseEmbed} className="absolute top-4 right-4 rounded-full bg-[var(--ds-fill-ghost-hover)]">
                    <X />
                </IconButton>
            )}
            <Card className="grid w-full max-w-lg justify-items-center gap-6 p-7 text-center sm:p-9">
                <div className="flex items-center gap-2.5">
                    {room?.company?.logo_url ? (
                        <img src={room.company.logo_url} alt={room.company.name} className="h-7 w-auto max-w-36 rounded bg-[var(--ds-surface-2)] object-contain p-0.5" />
                    ) : (
                        <span className="grid size-9 place-items-center rounded-xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                            <Presentation className="size-4" />
                        </span>
                    )}
                    {room?.company?.name && <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{room.company.name}</span>}
                </div>

                <div className="grid gap-1.5">
                    <Badge variant="outline" className="mx-auto">
                        <Calendar className="mr-1.5 size-3 text-[var(--ds-brand)]" />
                        {__('Waiting room')}
                    </Badge>
                    <h1 className="text-2xl font-semibold tracking-tight text-[var(--ds-text-primary)]">{room?.webinar?.title}</h1>
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        {__('Hosted live by :agent · starts :date', { agent: agentName, date: startsFormatted })}
                    </p>
                </div>

                <div className="grid w-full gap-1.5 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 px-6 py-5">
                    <span className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Starts in')}</span>
                    <span className="font-mono text-4xl font-semibold tracking-tight tabular-nums text-[var(--ds-brand)]" data-testid="waiting-room-countdown">
                        {formatCountdown(leftSec)}
                    </span>
                    <span className="text-xs text-[var(--ds-text-secondary)]">{__('The live webinar room opens automatically at start time.')}</span>
                </div>

                {agenda.length > 0 && (
                    <div className="grid w-full gap-2 border-t border-[var(--ds-border-divider)] pt-4 text-left">
                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('On the agenda')}</p>
                        <ul className="grid gap-1.5">
                            {agenda.map((t, i) => (
                                <li key={i} className="flex items-start gap-2 text-xs text-[var(--ds-text-secondary)]">
                                    <span className="mt-0.5 grid size-4 shrink-0 place-items-center rounded-full bg-[var(--ds-brand)]/10 text-[12px] font-semibold text-[var(--ds-brand)]">
                                        {i + 1}
                                    </span>
                                    <span className="min-w-0 flex-1">{t}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {room?.webinar?.ics_path && (
                    <Button variant="outline" size="sm" asChild>
                        <a href={room.webinar.ics_path} download>
                            <Download className="size-3.5" />{__('Add to calendar (.ics)')}
                        </a>
                    </Button>
                )}
            </Card>
        </div>
    );
}

const FILLER_NOISE = /^(mhm+|hm+|hmm+|euh+|ah+|oh+)[.!?…,\s]*$/i;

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

function formatTime(ts) {
    if (!ts) return null;
    try {
        return new Date(ts * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    } catch {
        return null;
    }
}

/**
 * Native Agent-Formation preparing checklist shown while resources, content and live AI voice connect.
 */
function PreparingDemoScreen({ room, agentName, step, errorText, onRetryMic, onContinueText, isEmbed, onCloseEmbed, dryRun }) {
    const mode = room?.webinar?.agent_mode || 'sales';
    const isOnboarding = mode === 'onboarding';
    const isWebinar = mode === 'webinar';
    const steps = [
        { key: 'resources', label: __('Loading resources') },
        { key: 'content', label: isWebinar ? __('Loading presentation deck') : __('Preparing content') },
        { key: 'agent', label: isOnboarding ? __('Connecting to instructor') : isWebinar ? __('Connecting to host') : __('Connecting to agent') },
        { key: 'ready', label: __('Ready') },
    ];

    return (
        <div
            className={cn(
                'relative flex flex-col items-center justify-center bg-[var(--ds-surface-0)] px-6 py-12 text-[var(--ds-text-primary)]',
                dryRun ? 'h-full min-h-0 flex-1' : 'min-h-dvh',
            )}
            data-testid="demo-preparing-screen"
        >
            {isEmbed && (
                <IconButton
                    label={__('Close')}
                    onClick={onCloseEmbed}
                    className="absolute top-4 right-4 rounded-full bg-[var(--ds-fill-ghost-hover)]"
                >
                    <X />
                </IconButton>
            )}

            <Card className="grid w-full max-w-md justify-items-center gap-6 p-7 text-center sm:p-8">
                <VoiceBars state={errorText ? 'error' : 'connecting'} muted={false} />

                <div className="grid gap-1">
                    {room?.company?.name && (
                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{room.company.name}</p>
                    )}
                    <h1 className="text-xl font-semibold tracking-tight text-[var(--ds-text-primary)]">
                        {isOnboarding
                            ? __('Preparing your guided session')
                            : isWebinar
                                ? __('Preparing the webinar room')
                                : __('Preparing your demo')}
                    </h1>
                    <p className="text-sm text-[var(--ds-text-secondary)]">
                        {isOnboarding
                            ? __('Guided onboarding with :agent', { agent: agentName })
                            : isWebinar
                                ? __('Live webinar with :agent', { agent: agentName })
                                : __('Live demo with :agent', { agent: agentName })}
                    </p>
                </div>

                <div className="grid w-full gap-3 border-y border-[var(--ds-border-divider)] py-4 text-left">
                    {steps.map((s, idx) => {
                        const done = step > idx;
                        const active = step === idx && !errorText;
                        return (
                            <div key={s.key} className="flex items-center justify-between gap-3 text-sm">
                                <div className="flex items-center gap-2.5">
                                    {done ? (
                                        <span className="grid size-5 place-items-center rounded-full bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]">
                                            <Check className="size-3" />
                                        </span>
                                    ) : active ? (
                                        <Loader2 className="size-5 animate-spin text-[var(--ds-brand)]" />
                                    ) : (
                                        <span className="size-5 rounded-full border border-[var(--ds-border)]" />
                                    )}
                                    <span className={cn(active ? 'font-medium text-[var(--ds-text-primary)]' : done ? 'text-[var(--ds-text-secondary)]' : 'text-[var(--ds-text-muted)]')}>
                                        {s.label}
                                    </span>
                                </div>
                                {done && <span className="text-[12px] font-medium text-[var(--ds-text-muted)]">{__('Step done')}</span>}
                                {active && <span className="text-[12px] font-medium text-[var(--ds-brand)]">{__('In progress')}</span>}
                            </div>
                        );
                    })}
                </div>

                {errorText ? (
                    <div className="grid w-full gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-4 text-left">
                        <p className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">{errorText}</p>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button size="sm" onClick={onContinueText} className="flex-1" data-testid="continue-text-demo-btn">
                                {__('Join in text mode')}
                            </Button>
                            <Button size="sm" variant="outline" onClick={onRetryMic}>
                                <RefreshCw className="size-3.5" />{__('Retry mic')}
                            </Button>
                        </div>
                    </div>
                ) : (
                    <button
                        type="button"
                        onClick={onContinueText}
                        data-testid="continue-text-demo-btn"
                        className="text-xs text-[var(--ds-text-muted)] underline-offset-4 transition-colors hover:text-[var(--ds-text-primary)] hover:underline"
                    >
                        {__('Join without microphone (text chat)')}
                    </button>
                )}
            </Card>
        </div>
    );
}

/**
 * Native Agent-Formation Live Demo Room (`/w/:slug/live?token=...` & `/app/webinars/:id/rehearsal`).
 *
 * Built strictly with Agent-Formation's design tokens and visual bricks:
 * - Viewport-locked split-pane (`h-full` inside Frame `bare` for rehearsal, `h-dvh` in public/embed):
 *   zero outer page growth regardless of conversation length.
 * - Left pane: crisp product stage framed in company accent + scene navigation.
 * - Right pane: native conversational rail (`ChatHeader` + compact 60fps `VoiceBars` deck +
 *   `ChatThreadViewport` with `ChatUserBubble`/`ChatAssistantTurn` + floating `ChatComposer`).
 * - Full-duplex GPT-Live turn segmentation & WebAudio reactive audio levels (ported from `VoiceMode.jsx`).
 */
export function WebinarLiveRoom({ dryRun = false }) {
    const session = useSession();
    if (dryRun && (!session || !canSeeTeams(session.role))) {
        return (
            <div className="mx-auto w-full max-w-4xl px-4 py-6 sm:px-6 lg:py-8">
                <PageHeader title={__('Live agents')} />
                <Forbidden />
            </div>
        );
    }
    return <WebinarLiveRoomInner dryRun={dryRun} />;
}

function WebinarLiveRoomInner({ dryRun = false }) {
    const { slug, id } = useParams();
    const [search] = useSearchParams();
    const token = search.get('token') || '';
    const isEmbed = search.get('embed') === '1';
    const isHostLiveMode = dryRun && search.get('mode') === 'host';
    const session = useSession();
    const workspaceId = session?.workspace?.id;

    const apiPrefix = dryRun
        ? `/api/workspaces/${workspaceId}/webinars/${id}/rehearsal`
        : `/api/public/webinars/${encodeURIComponent(slug || '')}/live`;
    const rehearsalKey = `demobox:rehearsal:${workspaceId}:${id}`;
    const [previousRun] = useState(() => {
        try { return sessionStorage.getItem(rehearsalKey); } catch { return null; }
    });
    const [rehearsalId] = useState(() => {
        if (!dryRun || isHostLiveMode) return null;
        const resume = search.get('resume');
        return resume && resume === previousRun && /^[a-f0-9-]{36}$/.test(resume) ? resume : crypto.randomUUID();
    });
    useEffect(() => {
        if (!rehearsalId || !workspaceId || search.get('resume') === rehearsalId) return;
        try { sessionStorage.setItem(rehearsalKey, rehearsalId); } catch { /* Optional on private browsers. */ }
    }, [rehearsalKey, rehearsalId, workspaceId, search]);
    const hostModeQuery = isHostLiveMode ? '?mode=host' : rehearsalId ? '?rehearsal=' + rehearsalId : '';
    const sessionQuery = rehearsalId ? hostModeQuery : '';

    const [room, setRoom] = useState(null);
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(true);

    // Preparing flow: waiting (scheduled webinar before start) | preparing | room
    const [phase, setPhase] = useState('preparing');
    const [prepStep, setPrepStep] = useState(0);
    const [prepError, setPrepError] = useState(null);

    // Unified Stage state (PDF deck vs Live App / Hybrid)
    const [activeStage, setActiveStage] = useState('live_app'); // pdf_deck | live_app
    const [currentDeckPage, setCurrentDeckPage] = useState(1);
    const [deckHighlightNote, setDeckHighlightNote] = useState('');

    // Shared 1-to-N GPT-Live Relay, Priority Raise-Hand Floor Control & Live Q&A state
    const [onlineCount, setOnlineCount] = useState(1);
    const [broadcastPhase, setBroadcastPhase] = useState('presenting');
    const [syncAudioEnabled, setSyncAudioEnabled] = useState(true);
    const [audioBlocked, setAudioBlocked] = useState(false);
    const [relayConnState, setRelayConnState] = useState('idle'); // idle | connecting | connected | reconnecting | disconnected
    const [relayLiveStatus, setRelayLiveStatus] = useState('connecting'); // connecting | live | speaking | working | error
    const [relayError, setRelayError] = useState(null);
    const [relayRole, setRelayRole] = useState('attendee');
    const [floorState, setFloorState] = useState(null);
    const [speakerRemainingSec, setSpeakerRemainingSec] = useState(0);
    const [qaQuestions, setQaQuestions] = useState([]);
    const [qaDraft, setQaDraft] = useState('');
    const [submittingQa, setSubmittingQa] = useState(false);
    const [answeringQa, setAnsweringQa] = useState(false);
    const [qaRefreshTick, setQaRefreshTick] = useState(0);
    const relayRef = useRef(null);
    const speakerLevelRef = useRef(0);
    const currentDeckPageRef = useRef(1);
    currentDeckPageRef.current = currentDeckPage;
    const broadcastPhaseRef = useRef('presenting');
    broadcastPhaseRef.current = broadcastPhase;

    // Split-pane UI state — Conversation tab is active by default for a genuine chat-first experience
    const [railTab, setRailTab] = useState('chat'); // chat | resources
    const [polls, setPolls] = useState({});
    const [activeLivePoll, setActiveLivePoll] = useState(null);
    const [turns, setTurns] = useState([]);
    const [sharedLinks, setSharedLinks] = useState([]);
    const [completedSteps, setCompletedSteps] = useState([]);
    const [handoverStep, setHandoverStep] = useState(null);
    const [unreadLinks, setUnreadLinks] = useState(false);
    const [ctaOverlay, setCtaOverlay] = useState(false);
    const [concluded, setConcluded] = useState(null);
    const [concluding, setConcluding] = useState(false);
    const [chatText, setChatText] = useState('');
    const [sendingChat, setSendingChat] = useState(false);
    const [awaitingTextReply, setAwaitingTextReply] = useState(false);
    const [logoFailed, setLogoFailed] = useState(false);
    const [paused, setPaused] = useState(false);
    const [remainingSec, setRemainingSec] = useState(900);

    // Real-time cloud browser session state (live software piloting)
    const [browserSession, setBrowserSession] = useState(null);
    const [browserStarting, setBrowserStarting] = useState(false);
    const [browserError, setBrowserError] = useState(null);
    const [browserOverlay, setBrowserOverlay] = useState({
        url: '',
        title: '',
        cursor: { x: 640, y: 360, clicking: false, visible: false, label: '' },
        highlight: null,
        action_label: '',
        status: 'idle',
    });

    // Live WebRTC GPT-Live runtime state
    const [liveState, setLiveState] = useState('idle'); // idle | connecting | listening | speaking | working | error
    const [muted, setMuted] = useState(false);
    const [streamingTurn, setStreamingTurn] = useState(null); // { role: 'user'|'assistant', text: string } | null
    const [liveError, setLiveError] = useState(null);
    const [voiceCreditsExhausted, setVoiceCreditsExhausted] = useState(false);
    const [askingCredits, setAskingCredits] = useState(false);

    const viewportRef = useRef(null);
    const transportRef = useRef(null);
    // The last resumption handle of the other voice service: a reconnection picks the conversation up where it was.
    const googleHandleRef = useRef(null);
    const browserStartedRef = useRef(false);
    const browserSessionRef = useRef(null);
    browserSessionRef.current = browserSession;
    const autoStartedRef = useRef(false);
    const mutedRef = useRef(false);
    mutedRef.current = muted || paused;
    const agentNameRef = useRef('Clara');
    const participantNameRef = useRef('');
    const hangUpRef = useRef(null);

    // Load room state.
    useEffect(() => {
        if (dryRun && !workspaceId) {
            return;
        }
        let alive = true;
        setLoading(true);
        const stateUrl = dryRun
            ? `${apiPrefix}/state${hostModeQuery}`
            : `${apiPrefix}/state?token=${encodeURIComponent(token)}`;
        api('GET', stateUrl)
            .then((res) => {
                if (!alive) return;
                const d = res.data;
                setRoom(d);
                setPolls(d.polls || {});
                setTurns(d.turns || []);
                setSharedLinks(d.participant?.shared_links || []);
                setCompletedSteps(d.participant?.completed_steps || []);
                setRemainingSec((Number(d.webinar?.duration_min) || 15) * 60);
                setActiveStage(d.webinar?.active_stage || (d.webinar?.stage_type === 'pdf_deck' ? 'pdf_deck' : 'live_app'));
                setCurrentDeckPage(1);
                setDeckHighlightNote('');
                const mode = d.webinar?.agent_mode || 'sales';
                if (mode === 'webinar') {
                    setRailTab('qa');
                    if (d.shared_relay?.role) {
                        setRelayRole(d.shared_relay.role);
                    }
                }
                if (!dryRun && d.webinar?.waiting_until && d.webinar.waiting_until > Math.floor(Date.now() / 1000) + 15) {
                    setPhase('waiting');
                } else if (mode === 'webinar' && d.shared_relay?.ws_path) {
                    // 1-to-N shared GPT-Live webinars join in listen-only mode immediately (zero mic popup on entry!).
                    setPrepStep(4);
                    setPhase('room');
                }
                setPrepStep(1);
                setError(null);
            })
            .catch((e) => alive && setError(e))
            .finally(() => alive && setLoading(false));
        return () => { alive = false; };
    }, [apiPrefix, dryRun, hostModeQuery, token, workspaceId]);

    const agentName = room?.webinar?.agent_name || room?.agent_name || 'Clara';
    const participantName = room?.participant?.name || __('Guest');
    const roomAgentMode = room?.webinar?.agent_mode || 'sales';
    agentNameRef.current = agentName;
    participantNameRef.current = participantName;

    useEffect(() => {
        if (!room?.webinar?.title) return;
        if (roomAgentMode === 'onboarding') {
            document.title = __('Guided onboarding with :agent — :title', { agent: agentName, title: room.webinar.title });
        } else if (roomAgentMode === 'webinar') {
            document.title = __('Live webinar with :agent — :title', { agent: agentName, title: room.webinar.title });
        } else {
            document.title = __('Live demo with :agent — :title', { agent: agentName, title: room.webinar.title });
        }
    }, [agentName, room?.webinar?.title, roomAgentMode]);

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
        if (evt?.type === 'session.commentary.append' && evt?.content && transportRef.current?.google?.note) {
            try {
                transportRef.current.google.note(evt.content);
                return true;
            } catch {
                return false;
            }
        }
        return false;
    }, []);

    const isSharedWebinar = roomAgentMode === 'webinar' && Boolean(room?.shared_relay?.ws_path);

    const getLevels = useCallback(() => {
        if (relayRef.current) {
            return relayRef.current.getVoiceLevels(speakerLevelRef.current);
        }
        const rt = transportRef.current;
        if (!rt) return { user: 0, assistant: 0 };
        const measure = (analyser) => {
            if (!analyser || !rt.samples) return 0;
            analyser.getByteTimeDomainData(rt.samples);
            let sum = 0;
            for (let i = 0; i < rt.samples.length; i++) {
                const v = (rt.samples[i] - 128) / 128;
                sum += v * v;
            }
            return Math.min(1, Math.sqrt(sum / rt.samples.length) * 4.5);
        };
        return {
            user: mutedRef.current ? 0 : measure(rt.mineAnalyser),
            assistant: measure(rt.saidAnalyser),
        };
    }, []);

    const stopLive = useCallback(() => {
        const rt = transportRef.current;
        if (!rt) {
            setLiveState('idle');
            setStreamingTurn(null);
            return;
        }
        rt.flushAll?.();
        rt.disposed = true;
        clearTimeout(rt.quiet);
        clearTimeout(rt.reconnectTimer);
        clearTimeout(rt.hangupTimer);
        clearTimeout(rt.userHangupTimer);
        clearTimeout(rt.pause?.user);
        clearTimeout(rt.pause?.assistant);
        try {
            if (rt.dc?.readyState === 'open') {
                rt.dc.send(JSON.stringify({ type: 'session.close' }));
            }
        } catch { /* ignore */ }
        rt.mic?.getTracks().forEach((t) => t.stop());
        try { rt.dc?.close(); } catch { /* ignore */ }
        try { rt.pc?.close(); } catch { /* ignore */ }
        rt.google?.close();
        rt.endVoice?.();
        if (rt.audio) {
            rt.audio.srcObject = null;
        }
        try { rt.audioCtx?.close(); } catch { /* ignore */ }
        transportRef.current = null;
        setLiveState('idle');
        setStreamingTurn(null);
    }, []);

    const startBrowser = useCallback(async () => {
        if (browserStarting) return null;
        setBrowserStarting(true);
        setBrowserError(null);
        try {
            const res = await api('POST', `${apiPrefix}/browser/start`, dryRun ? {} : { token });
            const info = res?.data || null;
            if (info?.browser_session_id) {
                setBrowserSession(info);
                setBrowserOverlay((cur) => ({
                    ...cur,
                    url: info.observation?.url || cur.url,
                    title: info.observation?.title || cur.title,
                    status: 'ready',
                }));
            }
            return info;
        } catch (err) {
            const msg = humanError(err);
            setBrowserError(msg);
            return null;
        } finally {
            setBrowserStarting(false);
        }
    }, [apiPrefix, browserStarting, dryRun, token]);

    const closeBrowser = useCallback(() => {
        const sid = browserSessionRef.current?.browser_session_id;
        if (!sid) return;
        setBrowserSession(null);
        api('POST', `${apiPrefix}/browser/close`, {
            ...(dryRun ? {} : { token }),
            browser_session_id: sid,
        }).catch(() => {});
    }, [apiPrefix, dryRun, token]);

    // Auto-start isolated live browser once entering the room AND when stage is live_app.
    useEffect(() => {
        if (phase !== 'room' || !room || activeStage !== 'live_app' || browserStartedRef.current) return;
        const hasTarget = Boolean(room.webinar?.product_url || room.webinar?.live_demo_config?.target_url);
        if (hasTarget && room.live_browser_available) {
            browserStartedRef.current = true;
            startBrowser();
        }
    }, [phase, room, activeStage, startBrowser]);

    // Subscribe to real-time SSE cursor, highlight & URL updates from `demo-browser`.
    useEffect(() => {
        if (!browserSession?.events_url) return undefined;
        const es = new EventSource(browserSession.events_url);
        const onPayload = (ev) => {
            try {
                const d = JSON.parse(ev.data);
                setBrowserOverlay((cur) => ({
                    url: d.url ?? cur.url,
                    title: d.title ?? cur.title,
                    cursor: d.cursor ?? cur.cursor,
                    highlight: d.highlight !== undefined ? d.highlight : cur.highlight,
                    action_label: d.action_label !== undefined ? d.action_label : cur.action_label,
                    status: d.status ?? cur.status,
                }));
            } catch { /* ignore malformed event */ }
        };
        es.addEventListener('state', onPayload);
        es.addEventListener('cursor', onPayload);
        es.addEventListener('highlight', onPayload);
        es.addEventListener('closed', () => {
            setBrowserSession(null);
        });
        return () => es.close();
    }, [browserSession?.events_url]);

    // Expire spotlight highlight ring automatically when its timer ends.
    useEffect(() => {
        const exp = browserOverlay.highlight?.expires_at;
        if (!exp) return undefined;
        const delay = Math.max(250, exp - Date.now());
        const t = setTimeout(() => {
            setBrowserOverlay((cur) => ({ ...cur, highlight: null }));
        }, delay);
        return () => clearTimeout(t);
    }, [browserOverlay.highlight?.expires_at]);

    useEffect(() => () => {
        stopLive();
        closeBrowser();
    }, [stopLive, closeBrowser]);

    useEffect(() => {
        const title = room?.webinar?.title;
        if (!title) return undefined;
        const previous = document.title;
        document.title = `${__('Live demo with :agent', { agent: agentName })} — ${title}`;
        return () => { document.title = previous; };
    }, [room?.webinar?.title, agentName]);

    useEffect(() => {
        transportRef.current?.mic?.getAudioTracks().forEach((t) => {
            t.enabled = !(muted || paused);
        });
    }, [muted, paused, liveState]);

    // Shared 1-to-N GPT-Live Webinar WebSocket Relay + Priority Raise-Hand Floor Control
    useEffect(() => {
        if (!isSharedWebinar || phase !== 'room' || !room?.shared_relay?.ws_path || concluded) {
            return undefined;
        }

        const client = new WebinarRelayClient(room.shared_relay.ws_path, {
            onConnectionState: (st) => setRelayConnState(st),
            onAudioBlocked: (blocked) => setAudioBlocked(blocked),
            onSnapshot: (snap) => {
                if (typeof snap.online_count === 'number') setOnlineCount(snap.online_count);
                if (snap.role) setRelayRole(snap.role);
                if (snap.live_status) setRelayLiveStatus(snap.live_status);
                setRelayError(snap.live_error || null);
                if (snap.floor) setFloorState(snap.floor);
                if (snap.stage) {
                    if (typeof snap.stage.currentPage === 'number' && snap.stage.currentPage >= 1) {
                        setCurrentDeckPage(snap.stage.currentPage);
                    }
                    if (snap.stage.activeStage) setActiveStage(snap.stage.activeStage);
                    if (typeof snap.stage.highlightNote === 'string') setDeckHighlightNote(snap.stage.highlightNote);
                    if (snap.stage.browser?.stream_url) setBrowserSession(snap.stage.browser);
                    if (snap.stage.activePoll) setActiveLivePoll(snap.stage.activePoll);
                    if (Array.isArray(snap.stage.sharedLinks) && snap.stage.sharedLinks.length > 0) {
                        setSharedLinks(snap.stage.sharedLinks);
                    }
                    if (snap.stage.ctaVisible) setCtaOverlay(true);
                    if (snap.stage.concluded) setConcluded(snap.stage.concluded);
                }
                if (Array.isArray(snap.recent_turns) && snap.recent_turns.length > 0) {
                    setTurns(snap.recent_turns);
                }
            },
            onPresence: (n) => {
                if (typeof n === 'number') setOnlineCount(n);
            },
            onRoomStatus: (st) => {
                if (st.live_status) setRelayLiveStatus(st.live_status);
                setRelayError(st.live_error || null);
            },
            onStageCommand: (cmd) => {
                if (cmd) applyStageCommand(cmd);
            },
            onTranscriptDelta: (msg) => {
                if (msg?.text) {
                    setStreamingTurn({ role: msg.role === 'user' ? 'user' : 'assistant', text: msg.text, author_name: msg.author_name });
                }
            },
            onTranscriptTurn: (turn) => {
                if (!turn) return;
                setTurns((cur) => (cur.some((t) => t.id === turn.id) ? cur : [...cur, turn]));
            },
            onTranscriptClear: () => {
                setStreamingTurn(null);
            },
            onFloorState: (fl, online) => {
                if (fl) setFloorState(fl);
                if (typeof online === 'number') setOnlineCount(online);
            },
            onFloorGranted: async (msg) => {
                try {
                    await client.startMic();
                    toast.success(__('You have the floor (:sec s max). Speak now!', { sec: msg.max_turn_sec || 45 }));
                } catch (err) {
                    toast.error(humanError(err));
                    client.releaseFloor();
                }
            },
            onFloorEnded: (msg) => {
                speakerLevelRef.current = 0;
                if (msg?.message) toast.info(msg.message);
            },
            onFloorRevoked: (msg) => {
                speakerLevelRef.current = 0;
                toast.error(msg?.reason || __('Your microphone access was suspended for this session.'));
            },
            onGuardrailNotice: (msg) => {
                if (msg?.message) toast.warning(msg.message);
            },
            onModerationEvent: (msg) => {
                if (msg?.reason) {
                    toast.warning(__('Moderation guardrail: :reason', { reason: msg.reason }));
                }
            },
            onSpeakerLevel: (msg) => {
                speakerLevelRef.current = typeof msg?.level === 'number' ? msg.level : 0;
            },
            onQaAnsweringLive: (msg) => {
                setQaRefreshTick((t) => t + 1);
                if (msg?.author_name) {
                    if (msg.spoken === true) {
                        toast.success(__(':agent answered :name live!', { agent: agentNameRef.current, name: msg.author_name }));
                    } else if (msg.spoken === false) {
                        toast.info(__('Spoken reply not confirmed. The written answer is available in Q&A.'));
                    }
                }
            },
            onQaRefresh: () => {
                setQaRefreshTick((t) => t + 1);
            },
        });

        client.setAudioEnabled(syncAudioEnabled);
        relayRef.current = client;
        client.connect();

        // Auto-unlock Web Audio on the very first user click anywhere in the room.
        const onFirstGesture = () => {
            client.unlockAudio().catch(() => {});
        };
        window.addEventListener('pointerdown', onFirstGesture, { passive: true });
        window.addEventListener('keydown', onFirstGesture, { passive: true });

        return () => {
            window.removeEventListener('pointerdown', onFirstGesture);
            window.removeEventListener('keydown', onFirstGesture);
            client.disconnect();
            if (relayRef.current === client) {
                relayRef.current = null;
            }
        };
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [concluded, isSharedWebinar, phase, room?.shared_relay?.ws_path]);

    useEffect(() => {
        relayRef.current?.setAudioEnabled(syncAudioEnabled);
    }, [syncAudioEnabled]);

    // Live 1s countdown for active raised-hand speaker & personal cooldown display.
    useEffect(() => {
        if (!isSharedWebinar) return undefined;
        const tick = () => {
            const exp = floorState?.active_speaker?.expires_at;
            if (exp) {
                setSpeakerRemainingSec(Math.max(0, Math.ceil((exp - Date.now()) / 1000)));
            } else {
                setSpeakerRemainingSec(0);
            }
        };
        tick();
        const t = setInterval(tick, 500);
        return () => clearInterval(t);
    }, [floorState?.active_speaker?.expires_at, isSharedWebinar]);

    // Analytics retention & shared written Q&A sync heartbeat (no TTS audio!)
    useEffect(() => {
        if (phase !== 'room' || !room || roomAgentMode !== 'webinar' || concluded) {
            return undefined;
        }
        let alive = true;
        let firstTick = true;

        const runSync = async () => {
            try {
                const res = await api('POST', `${apiPrefix}/sync${hostModeQuery}`, {
                    ...(dryRun ? {} : { token }),
                    watched_delta_sec: firstTick || document.hidden ? 0 : 5,
                    current_slide: currentDeckPageRef.current,
                    phase: broadcastPhaseRef.current,
                });
                firstTick = false;
                if (!alive || !res?.data) return;
                const s = res.data;
                if (!isSharedWebinar && typeof s.online_attendees === 'number') {
                    setOnlineCount(s.online_attendees);
                }
                if (s.phase) {
                    setBroadcastPhase(s.phase);
                }
                if (Array.isArray(s.questions)) {
                    setQaQuestions(s.questions);
                }
                if (s.shared_browser?.stream_url && !browserSessionRef.current) {
                    setBrowserSession((cur) => cur || s.shared_browser);
                }
            } catch {
                // Silent heartbeat retry on next tick.
            }
        };

        runSync();
        const timer = setInterval(runSync, 5000);
        return () => {
            alive = false;
            clearInterval(timer);
        };
    }, [apiPrefix, concluded, dryRun, hostModeQuery, isSharedWebinar, phase, qaRefreshTick, room, roomAgentMode, token]);

    const submitQaQuestion = async (e) => {
        e?.preventDefault();
        const q = qaDraft.trim();
        if (q.length < 4 || submittingQa) return;
        setSubmittingQa(true);
        try {
            const res = await api('POST', `${apiPrefix}/questions${hostModeQuery}`, {
                ...(dryRun ? {} : { token }),
                question: q,
            });
            const d = res?.data;
            if (Array.isArray(d?.questions)) {
                setQaQuestions(d.questions);
            }
            if (d?.accepted === false) {
                toast.warning(__('Your message was filtered by anti-spam moderation.'));
            } else if (d?.merged) {
                setQaDraft('');
                relayRef.current?.notifyQaUpdated();
                toast.success(__('Similar question already asked — your upvote (+1) was added!'));
            } else {
                setQaDraft('');
                relayRef.current?.notifyQaUpdated();
                toast.success(__('Question added to live Q&A.'));
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmittingQa(false);
        }
    };

    const upvoteQaQuestion = async (qid) => {
        try {
            const res = await api('POST', `${apiPrefix}/questions/${encodeURIComponent(qid)}/upvote${hostModeQuery}`, {
                ...(dryRun ? {} : { token }),
            });
            if (Array.isArray(res?.data?.questions)) {
                setQaQuestions(res.data.questions);
            }
            relayRef.current?.notifyQaUpdated();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const answerTopQaQuestion = async (qid = null) => {
        if (answeringQa) return;
        setAnsweringQa(true);
        try {
            const res = await api('POST', `${apiPrefix}/questions/answer-next${hostModeQuery}`, {
                ...(dryRun ? {} : { token }),
                ...(qid ? { question_id: qid } : {}),
            });
            if (Array.isArray(res?.data?.questions)) {
                setQaQuestions(res.data.questions);
            }
            const answered = res?.data?.answered;
            if (answered) {
                relayRef.current?.notifyQaUpdated();
                toast.info(res.data.live_injected
                    ? __('Written reply available. Waiting for the host to read it aloud.')
                    : __('Written reply available in Q&A.'));
            } else {
                toast.info(__('No pending question left to answer.'));
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setAnsweringQa(false);
        }
    };

    // Live countdown timer while in room & not concluded/paused.
    useEffect(() => {
        if (phase !== 'room' || concluded || paused) return undefined;
        const t = setInterval(() => {
            setRemainingSec((s) => (s > 0 ? s - 1 : 0));
        }, 1000);
        return () => clearInterval(t);
    }, [phase, concluded, paused]);

    const applyStageCommand = useCallback((cmd) => {
        if (!cmd || !cmd.action) return;
        if (cmd.action === 'browser_ready' && cmd.browser?.browser_session_id) {
            setBrowserSession(cmd.browser);
            setBrowserError(null);
            setBrowserOverlay((cur) => ({
                ...cur,
                url: cmd.browser.observation?.url || cur.url,
                title: cmd.browser.observation?.title || cur.title,
                status: 'ready',
            }));
            setCtaOverlay(false);
        } else if (cmd.action === 'go_to_page') {
            if (typeof cmd.page === 'number' && cmd.page >= 1) {
                setCurrentDeckPage(cmd.page);
            }
            setDeckHighlightNote(cmd.highlight_note || '');
            setActiveStage('pdf_deck');
            setCtaOverlay(false);
        } else if (cmd.action === 'switch_stage_mode') {
            const nextMode = cmd.mode === 'live_app' ? 'live_app' : 'pdf_deck';
            setActiveStage(nextMode);
            setCtaOverlay(false);
        } else if (cmd.action === 'switch_stage') {
            if (cmd.url) {
                setBrowserOverlay((cur) => ({ ...cur, url: cmd.url }));
            }
            setCtaOverlay(false);
        } else if (cmd.action === 'launch_live_poll' && cmd.poll) {
            setActiveLivePoll(cmd.poll);
        } else if (cmd.action === 'share_link' && cmd.link) {
            setSharedLinks((cur) => (cur.some((l) => l.url === cmd.link.url) ? cur : [...cur, cmd.link]));
            setUnreadLinks(true);
            setTurns((cur) => [
                ...cur,
                {
                    id: `link-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
                    kind: 'link_shared',
                    author_name: agentNameRef.current,
                    content: cmd.link.label,
                    link: cmd.link,
                    created_at: Math.floor(Date.now() / 1000),
                },
            ]);
            toast.success(__('New link shared: :label', { label: cmd.link.label }));
        } else if (cmd.action === 'onboarding_step') {
            if (Array.isArray(cmd.completed_steps)) {
                setCompletedSteps(cmd.completed_steps);
            } else if (cmd.step?.step_id) {
                setCompletedSteps((cur) => {
                    const filtered = cur.filter((s) => s.step_id !== cmd.step.step_id);
                    return [...filtered, cmd.step];
                });
            }
            if (cmd.step?.status === 'waiting_user') {
                setHandoverStep(cmd.step);
            } else {
                setHandoverStep((cur) => (cur?.step_id === cmd.step?.step_id ? null : cur));
            }
        } else if (cmd.action === 'show_cta') {
            setCtaOverlay(true);
        } else if (cmd.action === 'conclude') {
            closeBrowser();
            setHandoverStep(null);
            setConcluded({
                summary: cmd.summary || __('Thank you for joining!'),
                score: cmd.qualification_score ?? null,
                tier: cmd.qualification_tier ?? null,
                lmsLessonCompleted: Boolean(cmd.lms_lesson_completed),
            });
            if (Array.isArray(cmd.shared_links) && cmd.shared_links.length > 0) {
                setSharedLinks(cmd.shared_links);
            }
            setCtaOverlay(true);
            if (isSharedWebinar) {
                relayRef.current?.disconnect();
            }
            const rt = transportRef.current;
            if (rt && !rt.disposed) {
                // Mute mic immediately, let the agent finish its brief goodbye sentence, then hang up automatically.
                rt.concluding = true;
                clearTimeout(rt.userHangupTimer);
                rt.mic?.getAudioTracks().forEach((t) => { t.enabled = false; });
                clearTimeout(rt.hangupTimer);
                rt.hangupTimer = setTimeout(() => {
                    stopLive();
                }, 5000);
            } else {
                stopLive();
            }
        }
    }, [closeBrowser, isSharedWebinar, stopLive]);

    const persistTurn = useCallback(async (kind, content, { requestReply = false } = {}) => {
        const text = String(content || '').trim();
        if (!text) return null;
        const tempId = `local-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;
        const optimistic = {
            id: tempId,
            kind,
            author_name: kind === 'presenter_a' ? agentNameRef.current : participantNameRef.current,
            content: text,
            created_at: Math.floor(Date.now() / 1000),
        };
        setTurns((cur) => [...cur, optimistic]);

        try {
            const res = await api('POST', `${apiPrefix}/turns${sessionQuery}`, {
                ...(dryRun ? {} : { token }),
                kind,
                content: text,
                ...(requestReply ? { reply: true } : {}),
            });
            if (res?.data?.id) {
                setTurns((cur) => cur.map((t) => (t.id === tempId ? res.data : t)));
            }
            if (Array.isArray(res?.stage_commands)) {
                res.stage_commands.forEach((cmd) => applyStageCommand(cmd));
            }
            if (res?.reply?.id) {
                setTurns((cur) => [...cur, res.reply]);
            }
            return res;
        } catch {
            setTurns(cur => cur.filter(t => t.id !== tempId));
            return null;
        }
    }, [apiPrefix, applyStageCommand, dryRun, sessionQuery, token]);

    const startLive = useCallback(async (attempt = 0, { force = false } = {}) => {
        if (!room?.voice_available) {
            const msg = 'La voix en direct n’est pas disponible pour le moment. Vous pouvez continuer à l’écrit.';
            setLiveError(msg);
            setPrepError(msg);
            setLiveState('error');
            return;
        }
        if (room?.voice_credits_exhausted && !force) {
            const msg = room?.viewer?.is_member
                ? `${__('The credit of the company is used up.')} ${__('The live voice is no longer available. Continue in text mode.')}`
                : __('The live voice is temporarily unavailable. Continue in text mode.');
            setVoiceCreditsExhausted(true);
            setLiveError(msg);
            setPrepError(msg);
            setLiveState('error');
            setPhase('room');
            return;
        }
        stopLive();
        setVoiceCreditsExhausted(false);
        setLiveError(null);
        setPrepError(null);
        setLiveState('connecting');
        setPrepStep(2);

        const rt = {
            disposed: false,
            concluding: false,
            userHangupRequested: false,
            pc: null,
            dc: null,
            mic: null,
            audio: null,
            audioCtx: null,
            mineAnalyser: null,
            saidAnalyser: null,
            samples: new Uint8Array(256),
            calls: [],
            said: { user: '', assistant: '' },
            pause: { user: null, assistant: null },
            quiet: null,
            reconnectTimer: null,
            hangupTimer: null,
            userHangupTimer: null,
            wasConnected: false,
            attempt,
        };
        transportRef.current = rt;

        // Clean full-duplex turn flushing (ported from VoiceMode.jsx):
        // commits completed spoken segments into distinct chat bubbles so speech never forms one giant wall of text.
        const commitRole = (role) => {
            const raw = rt.said[role];
            rt.said[role] = '';
            clearTimeout(rt.pause[role]);
            rt.pause[role] = null;
            const text = raw.trim().replace(/^[.,;:!?…]+\s*/, '').replace(/\s+/g, ' ');
            setStreamingTurn((cur) => (cur?.role === role ? null : cur));
            if (!text || (text.length < 2 && !/[0-9a-zA-ZÀ-ÿ]/.test(text))) return;
            if (role === 'assistant' && FILLER_NOISE.test(text)) return;
            if (role === 'assistant' && text === rt.writtenReply) {
                rt.writtenReply = null;
                return;
            }
            persistTurn(role === 'assistant' ? 'presenter_a' : 'participant_q', text);
            // Safety net for 1-to-1 voice calls: if user explicitly asks to cut/hang up and the voice model forgets `conclude_webinar`, hang up after its brief goodbye.
            if (role === 'user' && !isSharedWebinar && !rt.concluding && isExplicitHangUpPhrase(text)) {
                rt.userHangupRequested = true;
                clearTimeout(rt.userHangupTimer);
                rt.userHangupTimer = setTimeout(() => {
                    if (!rt.disposed && !rt.concluding && transportRef.current === rt) {
                        hangUpRef.current?.();
                    }
                }, 6000);
            }
        };

        const scheduleCommit = (role, delayMs) => {
            if (!rt.said[role].trim()) return;
            clearTimeout(rt.pause[role]);
            rt.pause[role] = setTimeout(() => commitRole(role), delayMs);
        };

        const flushAll = () => {
            commitRole('user');
            commitRole('assistant');
        };
        rt.flushAll = flushAll;

        const heard = (role, delta) => {
            if (!delta) return;
            // As soon as the other speaker begins talking, seal the previous speaker's bubble cleanly.
            const other = role === 'user' ? 'assistant' : 'user';
            if (rt.said[other].trim()) {
                commitRole(other);
            }
            rt.said[role] += delta;
            const liveText = rt.said[role].trim().replace(/^[.,;:!?…]+\s*/, '');
            if (liveText) {
                setStreamingTurn({ role, text: liveText });
            }
            // Safety idle flush guarantees natural turn boundaries even if GPT-Live batches segments without `.done`.
            scheduleCommit(role, role === 'user' ? 1800 : 2100);
        };

        const scheduleReconnect = (reason) => {
            if (rt.disposed || rt.concluding || transportRef.current !== rt) return;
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

        const createAnalyser = (stream) => {
            if (!rt.audioCtx) return null;
            try {
                const analyser = rt.audioCtx.createAnalyser();
                analyser.fftSize = 512;
                rt.audioCtx.createMediaStreamSource(stream).connect(analyser);
                return analyser;
            } catch {
                return null;
            }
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
                mic = await navigator.mediaDevices.getUserMedia({
                    audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
                });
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

            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (AudioCtx) {
                try {
                    rt.audioCtx = new AudioCtx();
                    rt.mineAnalyser = createAnalyser(mic);
                } catch { /* optional reactive meter */ }
            }

            const startNote = roomAgentMode === 'onboarding'
                                ? (attempt > 0
                                    ? `[Reconnexion] La connexion audio vient d'être rétablie. Reprends naturellement la session d'onboarding guidé.`
                                    : `[Début] L'apprenant vient de rejoindre la session d'onboarding guidé. Accueille-le chaleureusement par son prénom en tant qu'instructeur produit (2 phrases maximum, aucun pitch commercial) et lance la première étape du parcours.`)
                                : roomAgentMode === 'webinar'
                                    ? (attempt > 0
                                        ? `[Reconnexion] La connexion audio vient d'être rétablie. Reprends naturellement la présentation du webinaire.`
                                        : `[Début] Le webinaire démarre. Souhaite la bienvenue chaleureusement aux participants, annonce le thème de la présentation et lance la slide 1 avec go_to_page si un PDF est attaché.`)
                                    : (attempt > 0
                                        ? `[Reconnexion] La connexion audio vient d'être rétablie. Reprends naturellement la démo logiciel en direct.`
                                        : `[Début] Le prospect vient de rejoindre l'appel. Salue-le brièvement par son prénom (2 phrases maximum), présente-toi et pose-lui une question simple sur son contexte avant de piloter le logiciel en direct.`);

            // runCalls answers each tool through the voice service in use, then lets it speak again.
            const runCalls = async (calls, reply, resume) => {
                flushAll();
                setLiveState('working');
                for (const call of calls) {
                    let output;
                    try {
                        const res = await api('POST', `${apiPrefix}/tools${sessionQuery}`, {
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
                    reply(call, output);
                }
                if (!rt.disposed) {
                    if (!rt.concluding) {
                        setLiveState('listening');
                    }
                    resume();
                }
            };

            const asked = await api('POST', `${apiPrefix}/session${sessionQuery}`, { ...(dryRun ? {} : { token }) });
            rt.endVoice = meterVoice(asked?.voice_id, () => {
                stopLive();
                setLiveError(__('The live voice is no longer available. Continue in text mode.'));
            });
            if (rt.disposed) {
                rt.endVoice(); // Left while the line was opening.
                return;
            }
            if (asked?.transport === 'ws_live') {
                rt.google = await openGoogleLive({
                    socket: asked.socket,
                    token: asked.token,
                    handshake: asked.handshake,
                    protocol: asked.protocol,
                    instructions: asked.instructions,
                    voiceOverride: asked.voice_override,
                    handle: attempt > 0 ? googleHandleRef.current : null,
                    mic,
                    context: rt.audioCtx,
                    onEvent: (type, data) => {
                        if (rt.disposed) return;
                        switch (type) {
                            case 'ready':
                                rt.wasConnected = true;
                                rt.attempt = 0;
                                setLiveError(null);
                                setPrepError(null);
                                setPrepStep(4);
                                setPhase('room');
                                setLiveState('listening');
                                rt.google?.note(startNote);
                                break;
                            case 'heard':
                                heard('user', data);
                                break;
                            case 'said':
                                heard('assistant', data);
                                setLiveState('speaking');
                                clearTimeout(rt.quiet);
                                rt.quiet = setTimeout(() => {
                                    if (!rt.disposed) setLiveState('listening');
                                }, 1200);
                                break;
                            case 'turn':
                                scheduleCommit('user', 450);
                                scheduleCommit('assistant', 350);
                                if (rt.concluding) {
                                    clearTimeout(rt.hangupTimer);
                                    rt.hangupTimer = setTimeout(() => stopLive(), 900);
                                } else if (rt.userHangupRequested && rt.said.assistant.trim()) {
                                    clearTimeout(rt.userHangupTimer);
                                    rt.userHangupTimer = setTimeout(() => {
                                        if (!rt.disposed && !rt.concluding && transportRef.current === rt) {
                                            hangUpRef.current?.();
                                        }
                                    }, 1100);
                                }
                                break;
                            case 'tools':
                                runCalls(
                                    data.map((call) => ({ call_id: call.id, name: call.name, arguments: JSON.stringify(call.args || {}) })),
                                    (call, output) => rt.google?.answer(call.call_id, call.name, output),
                                    () => {},
                                );
                                break;
                            case 'handle':
                                googleHandleRef.current = data;
                                break;
                            // The service closes the socket about every 10 minutes: the call goes on, resumed with the last handle.
                            case 'away':
                            case 'closed':
                                if (rt.wasConnected) {
                                    scheduleReconnect(type === 'away' ? null : __('Live session expired.'));
                                }
                                break;
                            case 'error':
                                scheduleReconnect(__('Live voice channel error.'));
                                break;
                            default:
                        }
                    },
                });
                rt.saidAnalyser = rt.google.analyser;
                if (rt.audioCtx?.state === 'suspended') {
                    rt.audioCtx.resume().catch(() => {});
                }
                return;
            }

            const pc = new RTCPeerConnection();
            rt.pc = pc;
            mic.getTracks().forEach((t) => pc.addTrack(t, mic));

            const audio = document.createElement('audio');
            audio.autoplay = true;
            audio.playsInline = true;
            rt.audio = audio;
            pc.ontrack = (ev) => {
                if (rt.disposed) return;
                audio.srcObject = ev.streams[0];
                rt.saidAnalyser = createAnalyser(ev.streams[0]);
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
                            type: 'session.commentary.append',
                            delegation_id: null,
                            content: startNote,
                        });
                        break;
                    case 'session.input_transcript.delta':
                        heard('user', evt.delta || '');
                        break;
                    case 'session.input_transcript.done':
                        scheduleCommit('user', 450);
                        break;
                    case 'session.output_transcript.delta':
                        heard('assistant', evt.delta || '');
                        setLiveState('speaking');
                        clearTimeout(rt.quiet);
                        rt.quiet = setTimeout(() => {
                            if (!rt.disposed) setLiveState('listening');
                        }, 1200);
                        break;
                    case 'session.output_transcript.done':
                        scheduleCommit('assistant', 350);
                        if (rt.concluding) {
                            clearTimeout(rt.hangupTimer);
                            rt.hangupTimer = setTimeout(() => stopLive(), 900);
                        } else if (rt.userHangupRequested) {
                            clearTimeout(rt.userHangupTimer);
                            rt.userHangupTimer = setTimeout(() => {
                                if (!rt.disposed && !rt.concluding && transportRef.current === rt) {
                                    hangUpRef.current?.();
                                }
                            }, 1100);
                        }
                        break;
                    case 'response.event': {
                        const inner = evt.event || {};
                        if (inner.type === 'response.output_item.done' && inner.item?.type === 'function_call') {
                            rt.calls.push(inner.item);
                        } else if (inner.type === 'response.completed' || inner.type === 'response.incomplete' || inner.type === 'response.failed') {
                            const pending = rt.calls;
                            rt.calls = [];
                            if (pending.length > 0) {
                                runCalls(
                                    pending,
                                    (call, output) => sendDc({
                                        type: 'response.item.create',
                                        item: { type: 'function_call_output', call_id: call.call_id, output },
                                    }),
                                    () => sendDc({ type: 'response.create' }),
                                );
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

            const answer = await api('POST', `${apiPrefix}/session${sessionQuery}`, {
                ...(dryRun ? {} : { token }),
                sdp: rawSdp,
            });
            // Crédit unifié: the company pays the minutes; its credit used up, the voice stops and the text goes on.
            rt.endVoice = meterVoice(answer.voice_id, () => {
                stopLive();
                setVoiceCreditsExhausted(true);
                setLiveError(
                    room?.viewer?.is_member
                        ? `${__('The credit of the company is used up.')} ${__('The live voice is no longer available. Continue in text mode.')}`
                        : __('The live voice is temporarily unavailable. Continue in text mode.'),
                );
            });
            if (rt.disposed) {
                rt.endVoice(); // Left while the line was opening.
                return;
            }
            await pc.setRemoteDescription({ type: 'answer', sdp: answer.sdp });
        } catch (err) {
            if (!rt.disposed) {
                const isCredits = err?.status === 402
                    || err?.code === 'credits_exhausted'
                    || err?.code === 'member_credits_exhausted'
                    || err?.code === 'member_credit_cap';
                if (isCredits) {
                    setVoiceCreditsExhausted(true);
                }
                const msg = isCredits
                    ? (room?.viewer?.is_member
                        ? `${humanError(err)} ${__('The live voice is no longer available. Continue in text mode.')}`
                        : __('The live voice is temporarily unavailable. Continue in text mode.'))
                    : (err?.code === 'voice_unavailable' && err?.message ? err.message : humanError(err));
                setLiveError(msg);
                setPrepError(msg);
                setLiveState('error');
                if (isCredits) {
                    setPhase('room');
                }
            }
        }
    }, [apiPrefix, applyStageCommand, dryRun, isSharedWebinar, persistTurn, room?.viewer?.is_member, room?.voice_available, room?.voice_credits_exhausted, roomAgentMode, sendDc, stopLive, token]);

    // Automatically run preparing sequence once room state is loaded (only for 1-to-1 Sales/Onboarding;
    // 1-to-N Webinars connect directly to the single shared GPT-Live relay without opening per-attendee WebRTC).
    useEffect(() => {
        if (!room || phase === 'waiting' || isSharedWebinar || autoStartedRef.current) return undefined;
        autoStartedRef.current = true;
        const timer = setTimeout(() => {
            startLive(0);
        }, 450);
        return () => clearTimeout(timer);
    }, [isSharedWebinar, room, phase, startLive]);

    const sendWrittenQuestion = async (e) => {
        e?.preventDefault();
        const q = chatText.trim();
        if (!q || sendingChat) return;
        const voiceActive = liveState === 'listening' || liveState === 'speaking' || liveState === 'working';
        setSendingChat(true);
        const wantsHangUp = voiceActive && !isSharedWebinar && isExplicitHangUpPhrase(q);
        if (!wantsHangUp) setAwaitingTextReply(true);
        try {
            // A typed message must not split an ongoing spoken introduction in two.
            if (!voiceActive) transportRef.current?.flushAll?.();
            setChatText('');
            setRailTab('chat');
            const answer = await persistTurn('participant_q', q, { requestReply: !wantsHangUp });
            if (!answer) {
                setChatText(current => current || q);
                toast.error('Envoi non confirmé. Vérifiez les échanges avant de réessayer.');
                return;
            }
            viewportRef.current?.scrollToBottom?.(true);
            if (voiceActive) {
                const rt = transportRef.current;
                if (wantsHangUp && rt && !rt.disposed && !rt.concluding) {
                    rt.userHangupRequested = true;
                    clearTimeout(rt.userHangupTimer);
                    rt.userHangupTimer = setTimeout(() => {
                        if (!rt.disposed && !rt.concluding && transportRef.current === rt) {
                            hangUpRef.current?.();
                        }
                    }, 6000);
                }
                if (rt && answer.reply?.content) rt.writtenReply = answer.reply.content.trim().replace(/\s+/g, ' ');
                sendDc({
                    type: 'session.commentary.append',
                    delegation_id: null,
                    content: (wantsHangUp
                        ? `Le participant demande de couper/raccrocher la session (« ${q} ») : dis une courte phrase d'au revoir chaleureuse et appelle IMMÉDIATEMENT conclude_webinar.`
                        : `Réponse écrite déjà affichée dans le chat. À la fin de ta phrase, lis-la exactement une fois sans la reformuler ni exécuter de nouvelle action : ${answer.reply?.content || 'La réponse est indisponible.'}`).slice(0, 1400),
                });
            }
        } finally {
            setSendingChat(false);
            setAwaitingTextReply(false);
        }
    };

    const votePoll = async (pollKey, optionIndex) => {
        try {
            const res = await api('POST', `${apiPrefix}/component-polls/vote`, {
                ...(dryRun ? {} : { token }),
                poll_key: pollKey,
                option_index: optionIndex,
            });
            setPolls((cur) => ({ ...cur, [pollKey]: res.data }));
            toast.success(dryRun ? __('Poll vote simulated in test mode.') : __('Vote recorded.'));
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

    const confirmUserStepDone = async (stepObj) => {
        if (!stepObj) return;
        const stepId = stepObj.step_id || stepObj.id;
        const stepTitle = stepObj.title || __('current step');
        setHandoverStep(null);
        try {
            const res = await api('POST', `${apiPrefix}/tools${sessionQuery}`, {
                ...(dryRun ? {} : { token }),
                name: 'complete_onboarding_step',
                arguments: { step_id: stepId, title: stepTitle, status: 'completed' },
            });
            if (res?.data?.stage_command) {
                applyStageCommand(res.data.stage_command);
            }
        } catch { /* ignore */ }
        const msg = __('I finished step ":step", we can continue.', { step: stepTitle });
        const voiceActive = liveState === 'listening' || liveState === 'speaking' || liveState === 'working';
        await persistTurn('participant_q', msg, { requestReply: !voiceActive });
        if (voiceActive) {
            sendDc({
                type: 'session.commentary.append',
                delegation_id: null,
                content: `L'apprenant confirme avoir terminé l'étape « ${stepTitle} ». Félicite-le brièvement et passe à l'étape suivante.`,
            });
        }
    };

    const hangUp = async () => {
        if (concluding || concluded) return;
        setConcluding(true);
        if (isSharedWebinar) {
            relayRef.current?.disconnect();
            setConcluded({
                summary: __('Thank you for joining this live webinar!'),
                score: null,
                tier: null,
            });
            setConcluding(false);
            return;
        }
        stopLive();
        try {
            const res = await api('POST', `${apiPrefix}/tools${sessionQuery}`, {
                ...(dryRun ? {} : { token }),
                name: 'conclude_webinar',
                arguments: {
                    summary: roomAgentMode === 'onboarding'
                        ? __('Session concluded by learner.')
                        : __('Call concluded by prospect.'),
                },
            });
            if (res?.data?.stage_command) {
                applyStageCommand(res.data.stage_command);
            } else {
                setConcluded({
                    summary: roomAgentMode === 'onboarding'
                        ? __('Thank you for completing this guided onboarding!')
                        : __('Thank you for joining this live demo!'),
                    score: null,
                    tier: null,
                });
            }
        } catch {
            setConcluded({
                summary: roomAgentMode === 'onboarding'
                    ? __('Thank you for completing this guided onboarding!')
                    : __('Thank you for joining this live demo!'),
                score: null,
                tier: null,
            });
        } finally {
            setConcluding(false);
        }
    };
    hangUpRef.current = hangUp;

    const closeEmbed = () => {
        stopLive();
        try {
            window.parent?.postMessage({ type: 'af-demo:close' }, '*');
        } catch { /* ignore */ }
    };

    // Merge agent-shared links + configured smart links + CTA (deduped by URL)
    const allLinks = useMemo(() => {
        const out = [];
        const seen = new Set();
        const cta = room?.webinar?.cta;
        [
            ...sharedLinks,
            ...(room?.webinar?.smart_links || []),
            ...(cta?.url ? [{ id: 'cta', label: cta.label || __('Continue'), url: cta.url, description: cta.description || '' }] : []),
        ].forEach((lk) => {
            if (!lk?.url || seen.has(lk.url)) return;
            seen.add(lk.url);
            out.push({ ...lk, isShared: sharedLinks.some((s) => s.url === lk.url) });
        });
        return out;
    }, [sharedLinks, room?.webinar?.smart_links, room?.webinar?.cta]);

    if (loading && !room) {
        return <div className="grid h-dvh place-items-center bg-[var(--ds-surface-0)] p-8"><Loading /></div>;
    }

    if (error || !room) {
        return (
            <div className="grid min-h-dvh place-items-center bg-[var(--ds-surface-0)] p-8">
                <div className="w-full max-w-lg">
                    <EmptyState icon={Radio} title={__('Access unavailable')}>
                        {__('This live demo link is invalid or expired. Start again from the demo page.')}
                    </EmptyState>
                </div>
            </div>
        );
    }

    if (phase === 'waiting' && room.webinar?.waiting_until) {
        return (
            <>
                {!dryRun && room.company?.accent && <style>{accentStyle(room.company.accent)}</style>}
                <WebinarWaitingRoom
                    room={room}
                    agentName={agentName}
                    waitingUntil={room.webinar.waiting_until}
                    isEmbed={isEmbed}
                    onCloseEmbed={closeEmbed}
                    onReady={() => setPhase(isSharedWebinar ? 'room' : 'preparing')}
                />
            </>
        );
    }

    if (phase === 'preparing') {
        return (
            <>
                {!dryRun && room.company?.accent && <style>{accentStyle(room.company.accent)}</style>}
                <PreparingDemoScreen
                    room={room}
                    agentName={agentName}
                    step={prepStep}
                    errorText={prepError}
                    isEmbed={isEmbed}
                    dryRun={dryRun}
                    onCloseEmbed={closeEmbed}
                    onRetryMic={() => startLive(0, { force: true })}
                    onContinueText={() => {
                        stopLive();
                        setPrepStep(4);
                        setPhase('room');
                    }}
                />
            </>
        );
    }

    const isOnboarding = (room.webinar?.agent_mode || 'sales') === 'onboarding';
    const isWebinar = (room.webinar?.agent_mode || 'sales') === 'webinar';
    const stageType = room.webinar?.stage_type || 'live_app';
    const isHybridStage = stageType === 'hybrid';
    const deckPages = Array.isArray(room.webinar?.deck_pages) ? room.webinar.deck_pages : [];
    const currentSlideMeta = deckPages.find((p) => Number(p.page) === Number(currentDeckPage)) || null;
    const onboardingSteps = Array.isArray(room.webinar?.onboarding_steps) ? room.webinar.onboarding_steps : [];
    const stepStatusMap = new Map(completedSteps.map((s) => [s.step_id, s.status]));
    const doneStepsCount = onboardingSteps.filter((st) => stepStatusMap.get(st.id) === 'completed').length;
    const cta = room.webinar.cta;
    const productHost = hostFromUrl(room.webinar.product_url, room.company?.name || room.webinar.slug);
    const participantInitial = participantName.trim().charAt(0).toUpperCase() || 'P';
    const chatTurns = turns.filter((t) => ['participant_q', 'presenter_a', 'link_shared'].includes(t.kind));

    const isRelayHost = isSharedWebinar && relayRole === 'host';
    const activeSpeaker = floorState?.active_speaker || null;
    const handQueue = Array.isArray(floorState?.queue) ? floorState.queue : [];
    const myFloorStatus = floorState?.my_status || null;
    const effectiveFloorGuardrails = floorState?.guardrails || room.webinar?.floor_guardrails || {};
    const isVoiceConnected = isSharedWebinar
        ? (relayConnState === 'connected' && relayLiveStatus !== 'error')
        : (liveState === 'listening' || liveState === 'speaking' || liveState === 'working');
    const effectiveLiveState = isSharedWebinar
        ? (relayConnState === 'connecting' || relayConnState === 'reconnecting'
            ? 'connecting'
            : relayLiveStatus === 'live'
                ? 'listening'
                : relayLiveStatus)
        : liveState;
    const voiceStateForBars = paused
        ? 'idle'
        : effectiveLiveState === 'error'
            ? 'error'
            : effectiveLiveState === 'connecting'
                ? 'connecting'
                : effectiveLiveState === 'speaking'
                    ? 'speaking'
                    : effectiveLiveState === 'working'
                        ? 'working'
                        : isVoiceConnected
                            ? 'listening'
                            : 'idle';

    const voiceStatusLabel = isSharedWebinar
        ? (relayConnState === 'reconnecting'
            ? __('Reconnecting…')
            : relayLiveStatus === 'error'
                ? __('Audio unavailable')
                : activeSpeaker
                    ? (myFloorStatus?.is_speaking
                        ? __('You have the floor (:sec s)', { sec: speakerRemainingSec })
                        : __(':name is speaking (:sec s)', { name: activeSpeaker.first_name || activeSpeaker.name, sec: speakerRemainingSec }))
                    : relayLiveStatus === 'speaking'
                        ? __('Live 1-to-N · Speaking')
                        : relayLiveStatus === 'working'
                            ? __('Live 1-to-N · Updating stage')
                            : relayLiveStatus === 'connecting' || relayConnState === 'connecting'
                                ? __('Connecting shared live…')
                                : __('Live 1-to-N · Listening'))
        : (paused
            ? __('Paused')
            : liveState === 'error'
                ? __('Audio unavailable')
                : liveState === 'connecting'
                    ? __('Connecting…')
                    : muted
                        ? __('Microphone muted')
                        : liveState === 'speaking'
                            ? __('Speaking')
                            : liveState === 'working'
                                ? __('Thinking')
                                : isVoiceConnected
                                    ? __('Listening')
                                    : __('Text mode'));

    const voiceHairline = effectiveLiveState === 'error'
        ? 'from-[var(--ds-danger)]/75 via-[var(--ds-danger)] to-[var(--ds-danger)]/75'
        : (!isSharedWebinar && (muted || paused)) || !isVoiceConnected
            ? 'from-[var(--ds-border-strong)] via-[var(--ds-border-strong)] to-[var(--ds-border-strong)]'
            : activeSpeaker
                ? 'from-[var(--ds-yellow)] via-[var(--ds-brand-emphasized)] to-[var(--ds-brand)]'
                : effectiveLiveState === 'speaking'
                    ? 'from-[var(--ds-brand)] via-[var(--ds-brand-emphasized)] to-[var(--ds-yellow)]'
                    : effectiveLiveState === 'working'
                        ? 'from-[var(--ds-yellow)] via-[var(--ds-brand)] to-[var(--ds-brand-emphasized)]'
                        : 'from-[var(--ds-brand)]/80 via-[var(--ds-brand-emphasized)]/70 to-[var(--ds-yellow)]/75';

    const pendingQaCount = qaQuestions.filter((q) => q.status === 'pending').length;

    const railTabs = (
        <div className="flex items-center gap-1" role="tablist">
            {isWebinar && (
                <button
                    type="button"
                    role="tab"
                    aria-selected={railTab === 'qa'}
                    onClick={() => setRailTab('qa')}
                    data-testid="dock-tab-qa"
                    className={cn(
                        'inline-flex hit h-7 items-center gap-1.5 rounded-full px-3 text-xs font-medium transition-colors',
                        railTab === 'qa' ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                    )}
                >
                    <HelpCircle className="size-3.5" />
                    {__('Q&A')}
                    {qaQuestions.length > 0 && (
                        <span className="rounded-full bg-[var(--ds-brand)]/15 px-1.5 text-[12px] font-semibold tabular-nums text-[var(--ds-brand)]">
                            {qaQuestions.length}
                        </span>
                    )}
                </button>
            )}
            <button
                type="button"
                role="tab"
                aria-selected={railTab === 'chat'}
                onClick={() => setRailTab('chat')}
                data-testid="dock-tab-transcript"
                className={cn(
                    'inline-flex hit h-7 items-center gap-1.5 rounded-full px-3 text-xs font-medium transition-colors',
                    railTab === 'chat' ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                )}
            >
                <MessageSquare className="size-3.5" />
                {__('Conversation')}
            </button>
            <button
                type="button"
                role="tab"
                aria-selected={railTab === 'resources'}
                onClick={() => {
                    setRailTab('resources');
                    setUnreadLinks(false);
                }}
                data-testid="dock-tab-links"
                className={cn(
                    'relative inline-flex hit h-7 items-center gap-1.5 rounded-full px-3 text-xs font-medium transition-colors',
                    railTab === 'resources' ? 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                )}
            >
                <Link2 className="size-3.5" />
                {__('Links & info')}
                {unreadLinks ? (
                    <span className="size-2 rounded-full bg-[var(--ds-brand)]" />
                ) : allLinks.length > 0 ? (
                    <span className="rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] font-semibold tabular-nums text-[var(--ds-text-secondary)]">
                        {allLinks.length}
                    </span>
                ) : null}
            </button>
        </div>
    );

    return (
        <div
            className={cn(
                'flex min-h-0 flex-col overflow-hidden bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]',
                dryRun ? 'h-full flex-1' : 'h-dvh',
            )}
            data-testid="webinar-live-room"
        >
            {!dryRun && room.company?.accent && <style>{accentStyle(room.company.accent)}</style>}

            {/* Native Agent-Formation Top Bar (52px) */}
            <ChatHeader
                bordered
                left={(
                    <div className="flex min-w-0 items-center gap-2.5">
                        {dryRun && <UnfoldSidebar />}
                        {dryRun && (
                            <Button variant="ghost" size="sm" asChild className="px-2.5">
                                <Link to={`/app/webinars/${id}`}>
                                    <ArrowLeft className="size-4" />{__('Studio')}
                                </Link>
                            </Button>
                        )}
                        {rehearsalId && previousRun && previousRun !== rehearsalId && !search.get('resume') && (
                            <Button size="sm" variant="ghost" onClick={() => {
                                sessionStorage.setItem(rehearsalKey, previousRun);
                                window.location.assign(`${window.location.pathname}?resume=${previousRun}`);
                            }}>Reprendre les échanges précédents</Button>
                        )}
                        {room.company?.logo_url && !logoFailed ? (
                            <img
                                src={room.company.logo_url}
                                alt={room.company.name}
                                onError={() => setLogoFailed(true)}
                                className="h-7 w-auto max-w-28 rounded bg-[var(--ds-surface-2)] object-contain p-0.5"
                            />
                        ) : (
                            <span className="grid size-7 shrink-0 place-items-center rounded-lg bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                {isOnboarding ? <GraduationCap className="size-4" /> : isWebinar ? <Presentation className="size-4" /> : <Radio className="size-4" />}
                            </span>
                        )}
                        <div className="min-w-0">
                            <div className="flex items-center gap-2">
                                <h1 className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">{room.webinar.title}</h1>
                                <Badge variant={concluded ? 'outline' : (dryRun && !isHostLiveMode ? 'warning' : 'success')} className="shrink-0">
                                    <span className={cn(
                                        'mr-1 size-1.5 rounded-full',
                                        concluded
                                            ? 'bg-[var(--ds-text-muted)]'
                                            : (dryRun && !isHostLiveMode ? 'bg-[var(--ds-yellow)]' : 'bg-[var(--ds-green)] animate-pulse'),
                                    )} />
                                    {concluded
                                        ? __('Completed')
                                        : isHostLiveMode
                                            ? __('Host moderation')
                                            : dryRun
                                                ? __('Test mode')
                                                : isOnboarding
                                                    ? __('Guided onboarding')
                                                    : isWebinar
                                                        ? __('Live webinar')
                                                        : __('Live')}
                                </Badge>
                            </div>
                        </div>
                    </div>
                )}
                right={(
                    <div className="flex items-center gap-2">
                        {isWebinar && (
                            <>
                                <Badge variant="outline" className="h-7 gap-1.5 px-2.5 text-xs font-medium tabular-nums" data-testid="webinar-online-count">
                                    <Users className="size-3 text-[var(--ds-brand)]" />
                                    {__(':n online', { n: onlineCount })}
                                </Badge>
                                <Tooltip label={syncAudioEnabled ? __('Mute broadcast audio') : __('Unmute broadcast audio')} side="bottom">
                                    <IconButton
                                        size="sm"
                                        label={syncAudioEnabled ? __('Mute broadcast audio') : __('Unmute broadcast audio')}
                                        onClick={() => setSyncAudioEnabled((v) => !v)}
                                        data-testid="webinar-audio-toggle"
                                    >
                                        {syncAudioEnabled ? <Volume2 /> : <VolumeX />}
                                    </IconButton>
                                </Tooltip>
                            </>
                        )}
                        {!concluded && (
                            <span className="hidden items-center gap-1 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-2.5 py-1 text-xs text-[var(--ds-text-secondary)] tabular-nums sm:inline-flex">
                                <Clock className="size-3.5 text-[var(--ds-text-muted)]" />
                                {__(':time left', { time: formatMmSs(remainingSec) })}
                            </span>
                        )}
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={hangUp}
                            disabled={concluding || Boolean(concluded)}
                            data-testid="demo-hangup-btn"
                            className="gap-1.5 text-[var(--ds-danger)] hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)]"
                        >
                            <PhoneOff className="size-3.5" />
                            <span className="hidden sm:inline">{__('End call')}</span>
                        </Button>
                        {isEmbed && (
                            <IconButton label={__('Close')} onClick={closeEmbed}>
                                <X />
                            </IconButton>
                        )}
                    </div>
                )}
            />

            {/* Viewport-locked Split Pane: Stage (left) + Native Chat & Voice Rail (right) */}
            <div className="grid min-h-0 flex-1 grid-cols-1 overflow-hidden lg:grid-cols-[minmax(0,1fr)_400px] xl:grid-cols-[minmax(0,1fr)_430px]">
                {/* LEFT PANE: Live Piloted Software Demo Stage */}
                <section
                    className="flex min-h-0 flex-col bg-[var(--ds-surface-0)] p-3 sm:p-5"
                    data-testid="webinar-stage"
                >
                    <div className="relative flex min-h-0 flex-1 flex-col overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] shadow-[var(--ds-shadow-card-flat)]">
                        {/* Stage Chrome Bar: PDF Deck Title OR Live Browser URL + Hybrid Switcher */}
                        <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 px-4 py-2">
                            <div className="flex min-w-0 flex-1 items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                {activeStage === 'pdf_deck' ? (
                                    <>
                                        <span className={cn('size-2 shrink-0 rounded-full', room.webinar.deck_pdf_url ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-text-muted)]/72')} />
                                        <FileText className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                        <span className="truncate font-medium text-[var(--ds-text-primary)]" data-testid="live-deck-title">
                                            {currentSlideMeta?.title
                                                ? `${__('Slide :current / :total', { current: currentDeckPage, total: Math.max(1, deckPages.length) })} · ${currentSlideMeta.title}`
                                                : room.webinar.title}
                                        </span>
                                    </>
                                ) : (
                                    <>
                                        <span className={cn('size-2 shrink-0 rounded-full', browserSession ? 'bg-[var(--ds-green)] animate-pulse' : 'bg-[var(--ds-text-muted)]/72')} />
                                        <Globe className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                        <span className="truncate font-mono text-[var(--ds-text-primary)]" data-testid="live-browser-url">
                                            {browserOverlay.url || room.webinar.product_url || productHost}
                                        </span>
                                    </>
                                )}
                            </div>
                            <div className="flex shrink-0 items-center gap-2 text-xs text-[var(--ds-text-muted)]">
                                {isHybridStage && (
                                    <div className="inline-flex rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-0.5" role="tablist" data-testid="hybrid-stage-switcher">
                                        <button
                                            type="button"
                                            role="tab"
                                            aria-selected={activeStage === 'pdf_deck'}
                                            onClick={() => setActiveStage('pdf_deck')}
                                            className={cn(
                                                'rounded-md px-2 py-0.5 text-[12px] font-medium transition-colors',
                                                activeStage === 'pdf_deck' ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                            )}
                                        >
                                            {__('PDF Slides')}
                                        </button>
                                        <button
                                            type="button"
                                            role="tab"
                                            aria-selected={activeStage === 'live_app'}
                                            onClick={() => setActiveStage('live_app')}
                                            className={cn(
                                                'rounded-md px-2 py-0.5 text-[12px] font-medium transition-colors',
                                                activeStage === 'live_app' ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                            )}
                                        >
                                            {__('Live app')}
                                        </button>
                                    </div>
                                )}
                                {activeStage === 'live_app' && browserOverlay.action_label && (
                                    <Badge variant="outline" className="gap-1.5 border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/8 text-[var(--ds-brand)]" data-testid="live-browser-action-pill">
                                        <MousePointer2 className="size-3" />
                                        <span className="max-w-64 truncate sm:max-w-80">{browserOverlay.action_label}</span>
                                    </Badge>
                                )}
                            </div>
                        </div>

                        {/* Shared 1-to-N Autoplay Unlock Banner (shown only if browser blocked autoplay) */}
                        {isSharedWebinar && audioBlocked && syncAudioEnabled && !concluded && (
                            <div
                                className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/10 px-4 py-2"
                                data-testid="webinar-unlock-audio-banner"
                            >
                                <span className="flex items-center gap-2 text-xs font-medium text-[var(--ds-text-primary)]">
                                    <Volume2 className="size-4 text-[var(--ds-brand)]" />
                                    {__('Your browser paused live audio. Click to listen to :agent live.', { agent: agentName })}
                                </span>
                                <Button
                                    type="button"
                                    size="xs"
                                    onClick={() => relayRef.current?.unlockAudio()}
                                    data-testid="webinar-unlock-audio-btn"
                                >
                                    <Volume2 className="size-3.5" />{__('Enable live audio')}
                                </Button>
                            </div>
                        )}

                        {/* Shared 1-to-N Priority Active Speaker Banner */}
                        {isSharedWebinar && activeSpeaker && !concluded && (
                            <div
                                className={cn(
                                    'flex shrink-0 flex-wrap items-center justify-between gap-2 border-b px-4 py-2',
                                    myFloorStatus?.is_speaking
                                        ? 'border-[color-mix(in_srgb,var(--ds-green)_30%,transparent)] bg-[var(--ds-green-bg)]'
                                        : 'border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/8',
                                )}
                                data-testid="webinar-active-speaker-banner"
                            >
                                <div className="flex min-w-0 items-center gap-2 text-xs text-[var(--ds-text-primary)]">
                                    <span className="relative flex size-2.5 shrink-0">
                                        <span className="absolute inline-flex size-full animate-ping rounded-full bg-[var(--ds-green)] opacity-75" />
                                        <span className="relative inline-flex size-2.5 rounded-full bg-[var(--ds-green)]" />
                                    </span>
                                    <Mic className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                    <span className="truncate font-semibold">
                                        {myFloorStatus?.is_speaking
                                            ? __('You have the floor')
                                            : __(':name has the floor', { name: activeSpeaker.name })}
                                    </span>
                                    <Badge variant="outline" className="h-5 px-1.5 font-mono text-[12px] tabular-nums">
                                        {__(':sec s left', { sec: speakerRemainingSec })}
                                    </Badge>
                                </div>
                                <div className="flex shrink-0 items-center gap-1.5">
                                    {myFloorStatus?.is_speaking && (
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="outline"
                                            className="border-[var(--ds-danger)]/30 bg-[var(--ds-surface-1)] text-[var(--ds-danger)] hover:bg-[var(--ds-danger)]/10"
                                            onClick={() => relayRef.current?.releaseFloor()}
                                            data-testid="release-floor-btn"
                                        >
                                            <MicOff className="size-3.5" />{__('Release mic')}
                                        </Button>
                                    )}
                                    {isRelayHost && !myFloorStatus?.is_speaking && (
                                        <>
                                            <Button
                                                type="button"
                                                size="xs"
                                                variant="outline"
                                                className="px-2"
                                                onClick={() => relayRef.current?.cutSpeaker()}
                                                data-testid="host-cut-speaker-btn"
                                            >
                                                <MicOff className="size-3" />{__('Cut mic')}
                                            </Button>
                                            <Button
                                                type="button"
                                                size="xs"
                                                variant="outline"
                                                className="border-[var(--ds-danger)]/30 px-2 text-[var(--ds-danger)] hover:bg-[var(--ds-danger)]/10"
                                                onClick={() => relayRef.current?.revokeSpeaker(activeSpeaker.participant_id)}
                                                data-testid="host-revoke-speaker-btn"
                                            >
                                                <Ban className="size-3" />{__('Block mic')}
                                            </Button>
                                        </>
                                    )}
                                </div>
                            </div>
                        )}

                        {/* Onboarding Checklist Progress Strip */}
                        {isOnboarding && onboardingSteps.length > 0 && !concluded && (
                            <div
                                className="no-scrollbar flex shrink-0 items-center gap-2 overflow-x-auto border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2"
                                data-testid="onboarding-progress-strip"
                            >
                                <span className="shrink-0 text-[12px] font-semibold text-[var(--ds-text-muted)] tabular-nums">
                                    {doneStepsCount}/{onboardingSteps.length}
                                </span>
                                {onboardingSteps.map((st, idx) => {
                                    const stStatus = stepStatusMap.get(st.id);
                                    const isDone = stStatus === 'completed';
                                    const isWaiting = stStatus === 'waiting_user' || handoverStep?.step_id === st.id;
                                    return (
                                        <span
                                            key={st.id || idx}
                                            className={cn(
                                                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[12px] font-medium transition-colors',
                                                isDone
                                                    ? 'border-[var(--ds-green)]/30 bg-[var(--ds-green)]/10 text-[var(--ds-green)]'
                                                    : isWaiting
                                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]'
                                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 text-[var(--ds-text-secondary)]',
                                            )}
                                        >
                                            {isDone ? <Check className="size-3" /> : <span className="tabular-nums opacity-70">{idx + 1}.</span>}
                                            <span className="max-w-44 truncate">{st.title}</span>
                                        </span>
                                    );
                                })}
                            </div>
                        )}

                        {/* User Hand-over Banner ("À vous de jouer") */}
                        {isOnboarding && handoverStep && !concluded && (
                            <div
                                className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/8 px-4 py-2.5"
                                data-testid="onboarding-handover-banner"
                            >
                                <div className="flex min-w-0 items-center gap-2 text-xs text-[var(--ds-text-primary)]">
                                    <Hand className="size-4 shrink-0 text-[var(--ds-brand)]" />
                                    <span className="font-semibold">{__('Your turn:')}</span>
                                    <span className="truncate text-[var(--ds-text-secondary)]">{handoverStep.note || handoverStep.title}</span>
                                </div>
                                <Button
                                    type="button"
                                    size="xs"
                                    className="shrink-0"
                                    onClick={() => confirmUserStepDone(handoverStep)}
                                    data-testid="onboarding-step-done-btn"
                                >
                                    <Check className="size-3.5" />{__('Done, continue')}
                                </Button>
                            </div>
                        )}

                        {/* Stage Canvas Interior */}
                        <div className={cn(
                            'subtle-scroll relative flex min-h-0 flex-1 flex-col items-center justify-center overflow-hidden',
                            activeStage === 'pdf_deck' && !concluded
                                ? 'bg-[var(--ds-fill-ghost-hover)]/30 p-0'
                                : browserSession?.stream_url && !concluded
                                    ? 'bg-[var(--ds-fill-ghost-hover)]/40 p-2 sm:p-3'
                                    : 'overflow-y-auto overscroll-contain p-4 sm:p-6',
                        )}>
                            {concluded ? (
                                <div className="mx-auto grid max-w-md justify-items-center gap-4 text-center" data-testid="demo-concluded-card">
                                    <span className="grid size-14 place-items-center rounded-full bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                        <CheckCircle2 className="size-7" />
                                    </span>
                                    <h2 className="text-2xl font-semibold tracking-tight text-[var(--ds-text-primary)]">
                                        {isOnboarding
                                            ? __('Onboarding session completed!')
                                            : isWebinar
                                                ? __('Webinar completed!')
                                                : __('Thank you for joining!')}
                                    </h2>
                                    {concluded.lmsLessonCompleted && (
                                        <Badge variant="success" className="gap-1.5" data-testid="lms-lesson-completed-badge">
                                            <GraduationCap className="size-3.5" />
                                            {__('Lesson automatically completed in your course')}
                                        </Badge>
                                    )}
                                    <p className="text-sm leading-relaxed text-[var(--ds-text-secondary)]">{concluded.summary}</p>
                                    {allLinks.length > 0 && (
                                        <div className="mt-1 flex flex-wrap justify-center gap-2">
                                            {allLinks.slice(0, 3).map((lk) => (
                                                <Button key={lk.url} size="sm" onClick={() => openSmartLink(lk)}>
                                                    <ExternalLink className="size-3.5" />{lk.label}
                                                </Button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ) : activeStage === 'pdf_deck' ? (
                                /* PDF PRESENTATION DECK STAGE */
                                <div className="relative flex h-full min-h-0 w-full flex-col" data-testid="live-pdf-stage">
                                    {room.webinar.deck_pdf_url ? (
                                        <Suspense fallback={<div className="grid size-full place-items-center"><Loading rows={4} /></div>}>
                                            <LazyPdfViewer
                                                mode="presentation"
                                                src={room.webinar.deck_pdf_url}
                                                title={room.webinar.title}
                                                page={currentDeckPage}
                                                onPageChange={setCurrentDeckPage}
                                                highlightNote={deckHighlightNote}
                                                allowUserNavigation
                                            />
                                        </Suspense>
                                    ) : (
                                        <div className="grid size-full place-items-center p-6 text-center">
                                            <div className="grid max-w-sm justify-items-center gap-3">
                                                <span className="grid size-12 place-items-center rounded-2xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                                    <FileText className="size-6" />
                                                </span>
                                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('No PDF deck attached yet')}</p>
                                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                                    {__('Upload or pick a PDF presentation in Step 1 of the Webinar Studio so your AI host can present it slide by slide.')}
                                                </p>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            ) : (
                                /* REAL LIVE PILOTED SOFTWARE STAGE (MJPEG Stream + 60fps Animated AI Cursor + Spotlight) */
                                <div className="relative flex h-full w-full items-center justify-center" data-testid="live-browser-stage">
                                    {browserSession?.stream_url ? (
                                        <div className="relative aspect-video max-h-full w-full overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] shadow-[var(--ds-shadow-card-flat)]">
                                            <img
                                                src={browserSession.stream_url}
                                                alt={browserOverlay.title || room.webinar.title}
                                                className="size-full object-contain select-none"
                                                data-testid="live-browser-stream-img"
                                            />

                                            {/* AI Spotlight Highlight Box */}
                                            {browserOverlay.highlight && (
                                                <div
                                                    aria-hidden
                                                    className="pointer-events-none absolute z-10 rounded-lg border-2 border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 ring-4 ring-[var(--ds-brand)]/20 transition-all duration-300"
                                                    style={{
                                                        left: `${(browserOverlay.highlight.x / 1280) * 100}%`,
                                                        top: `${(browserOverlay.highlight.y / 720) * 100}%`,
                                                        width: `${Math.max(2, (browserOverlay.highlight.w / 1280) * 100)}%`,
                                                        height: `${Math.max(2, (browserOverlay.highlight.h / 720) * 100)}%`,
                                                    }}
                                                    data-testid="live-browser-highlight"
                                                >
                                                    {browserOverlay.highlight.label && (
                                                        <span className="absolute -top-7 left-0 whitespace-nowrap rounded-full bg-[var(--ds-brand)] px-2.5 py-0.5 text-[12px] font-semibold text-[var(--ds-on-brand)] shadow-[var(--ds-shadow-panel-sm)]">
                                                            {browserOverlay.highlight.label}
                                                        </span>
                                                    )}
                                                </div>
                                            )}

                                            {/* Smooth 60fps Animated AI Cursor */}
                                            {browserOverlay.cursor?.visible && (
                                                <div
                                                    aria-hidden
                                                    className="pointer-events-none absolute z-20 transition-[left,top] duration-300 ease-out"
                                                    style={{
                                                        left: `${(browserOverlay.cursor.x / 1280) * 100}%`,
                                                        top: `${(browserOverlay.cursor.y / 720) * 100}%`,
                                                    }}
                                                    data-testid="live-browser-cursor"
                                                >
                                                    {browserOverlay.cursor.clicking && (
                                                        <span className="absolute -top-3 -left-3 size-7 animate-ping rounded-full bg-[var(--ds-brand)]/50" />
                                                    )}
                                                    <svg width="22" height="22" viewBox="0 0 24 24" className="-translate-x-0.5 -translate-y-0.5">
                                                        <path d="M4 3l7.2 18 2.6-6.8L21 11.4 4 3z" fill="var(--ds-brand)" stroke="var(--ds-on-brand)" strokeWidth="1.8" strokeLinejoin="round" />
                                                    </svg>
                                                    <span className="ml-4 -mt-1 inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-[var(--ds-brand)] px-2 py-0.5 text-[12px] font-semibold text-[var(--ds-on-brand)]">
                                                        {agentName}{browserOverlay.cursor.label && !browserOverlay.highlight?.label ? ` · ${browserOverlay.cursor.label}` : ''}
                                                    </span>
                                                </div>
                                            )}
                                        </div>
                                    ) : browserStarting ? (
                                        <div className="grid aspect-video w-full place-items-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-8 text-center">
                                            <div className="grid justify-items-center gap-3">
                                                <Loader2 className="size-7 animate-spin text-[var(--ds-brand)]" />
                                                <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Launching live product environment…')}</p>
                                                <p className="text-xs text-[var(--ds-text-secondary)]">{room.webinar.product_url}</p>
                                            </div>
                                        </div>
                                    ) : (
                                        <div className="grid aspect-video w-full place-items-center rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/30 p-8 text-center">
                                            <div className="grid max-w-md justify-items-center gap-3">
                                                <span className="grid size-11 place-items-center rounded-2xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                                    <MonitorPlay className="size-5" />
                                                </span>
                                                <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">
                                                    {room.webinar.product_url ? __('Live product environment ready') : __('No application URL configured yet')}
                                                </h2>
                                                <p className="text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                                                    {browserError || (room.webinar.product_url
                                                        ? __('Click below to open the real product screen piloted by :agent.', { agent: agentName })
                                                        : __('Set your application URL in Step 1 of the studio so :agent can pilot it live.', { agent: agentName }))}
                                                </p>
                                                {room.webinar.product_url && (
                                                    <Button size="sm" onClick={startBrowser} data-testid="launch-live-browser-btn">
                                                        <MonitorPlay className="size-3.5" />{__('Start live product screen')}
                                                    </Button>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* End-of-demo / On-demand Closing CTA Card */}
                            {ctaOverlay && !concluded && cta?.label && cta?.url && (
                                <div className="mx-auto mt-4 flex w-full max-w-4xl flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/5 p-4">
                                    <div>
                                        <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{cta.label}</p>
                                        {cta.description && <p className="text-xs text-[var(--ds-text-secondary)]">{cta.description}</p>}
                                    </div>
                                    <Button size="sm" onClick={() => openSmartLink({ id: 'cta', label: cta.label, url: cta.url })}>
                                        <ExternalLink className="size-3.5" />{cta.label}
                                    </Button>
                                </div>
                            )}
                        </div>

                        {/* Floating Quick Live Poll Overlay pinned over the live stage */}
                        {activeLivePoll && !concluded && (
                            <LivePollOverlay
                                poll={activeLivePoll}
                                tally={polls[activeLivePoll.poll_key]}
                                onVote={(key, idx) => votePoll(key, idx)}
                                onDismiss={() => setActiveLivePoll(null)}
                            />
                        )}
                    </div>
                </section>

                {/* RIGHT PANE: Native Agent-Formation Conversational & Voice Rail */}
                <aside
                    className="flex min-h-0 flex-col overflow-hidden border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] lg:border-t-0 lg:border-l"
                    data-testid="demo-side-panel"
                >
                    <ChatHeader bordered compact left={railTabs} />

                    {/* Compact Fixed Live Voice Deck (reuses VoiceBars — never stretches vertically!) */}
                    <div className="shrink-0 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]" data-testid="demo-voice-deck">
                        <div className={cn('h-[2px] w-full bg-gradient-to-r transition-all duration-300', voiceHairline)} />
                        <div className="flex items-center gap-3 px-3.5 py-2.5">
                            <VoiceBars getLevels={getLevels} state={voiceStateForBars} muted={isSharedWebinar ? !syncAudioEnabled : (muted || paused)} compact />
                            <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-1.5">
                                    <span className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">{agentName}</span>
                                    <Badge variant="outline" className="h-5 px-1.5 text-[12px]">
                                        {isSharedWebinar ? __('Live 1-to-N') : 'IA'}
                                    </Badge>
                                </div>
                                <p className="truncate text-xs text-[var(--ds-text-secondary)]">{voiceStatusLabel}</p>
                            </div>
                            <div className="flex shrink-0 items-center gap-1.5">
                                {isSharedWebinar ? (
                                    !concluded && (
                                        myFloorStatus?.is_speaking ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="border-[var(--ds-danger)]/40 bg-[var(--ds-danger)]/10 px-3 text-xs text-[var(--ds-danger)] hover:bg-[var(--ds-danger)]/15"
                                                onClick={() => relayRef.current?.releaseFloor()}
                                                data-testid="raise-hand-btn"
                                            >
                                                <MicOff className="size-3.5" />{__('Release mic')}
                                            </Button>
                                        ) : myFloorStatus?.in_queue ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/10 px-3 text-xs text-[var(--ds-brand)]"
                                                onClick={() => relayRef.current?.lowerHand()}
                                                data-testid="raise-hand-btn"
                                            >
                                                <Hand className="size-3.5" />
                                                {__('Hand raised (#:n)', { n: myFloorStatus.queue_position || 1 })}
                                            </Button>
                                        ) : myFloorStatus?.revoked ? (
                                            <Badge variant="outline" className="h-7 gap-1 border-[var(--ds-danger)]/30 px-2.5 text-[12px] text-[var(--ds-danger)]" data-testid="hand-revoked-badge">
                                                <Ban className="size-3" />{__('Mic suspended')}
                                            </Badge>
                                        ) : (floorState?.locked && !isRelayHost) ? (
                                            <Badge variant="outline" className="h-7 gap-1 px-2.5 text-[12px] text-[var(--ds-text-muted)]" data-testid="hand-locked-badge">
                                                <Lock className="size-3" />{__('Mics locked')}
                                            </Badge>
                                        ) : effectiveFloorGuardrails.hand_raise_enabled !== false ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="default"
                                                className="px-3 text-xs"
                                                disabled={relayConnState !== 'connected'}
                                                onClick={() => relayRef.current?.raiseHand()}
                                                data-testid="raise-hand-btn"
                                            >
                                                <Hand className="size-3.5" />{__('Raise hand')}
                                            </Button>
                                        ) : null
                                    )
                                ) : !isVoiceConnected && !concluded ? (
                                    <Button size="sm" variant="outline" className="px-3 text-xs" onClick={() => startLive(0, { force: true })}>
                                        <Mic className="size-3.5" />{__('Connect voice')}
                                    </Button>
                                ) : (
                                    <>
                                        <Tooltip label={muted ? __('Unmute') : __('Mute')} side="bottom">
                                            <button
                                                type="button"
                                                onClick={() => setMuted((m) => !m)}
                                                aria-label={muted ? __('Unmute') : __('Mute')}
                                                aria-pressed={muted}
                                                disabled={Boolean(concluded)}
                                                className={cn(
                                                    'grid hit size-8 place-items-center rounded-full border transition-colors disabled:opacity-45',
                                                    muted
                                                        ? 'border-[var(--ds-danger)]/30 bg-[var(--ds-danger)]/10 text-[var(--ds-danger)] hover:bg-[var(--ds-danger)]/15'
                                                        : 'border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/60 text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-nav-active)]',
                                                )}
                                            >
                                                {muted ? <MicOff className="size-4" /> : <Mic className="size-4" />}
                                            </button>
                                        </Tooltip>
                                        <Tooltip label={paused ? __('Resume') : __('Pause')} side="bottom">
                                            <button
                                                type="button"
                                                onClick={() => setPaused((p) => !p)}
                                                aria-label={paused ? __('Resume') : __('Pause')}
                                                aria-pressed={paused}
                                                disabled={Boolean(concluded)}
                                                className={cn(
                                                    'grid hit size-8 place-items-center rounded-full border transition-colors disabled:opacity-45',
                                                    paused
                                                        ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]'
                                                        : 'border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/60 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-text-primary)]',
                                                )}
                                            >
                                                {paused ? <Play className="size-3.5" /> : <Pause className="size-3.5" />}
                                            </button>
                                        </Tooltip>
                                    </>
                                )}
                            </div>
                        </div>
                        {((isSharedWebinar ? relayError : liveError) && !isVoiceConnected) && (
                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 px-3.5 py-2 text-[12px] leading-snug text-[var(--ds-text-secondary)]">
                                <span className="min-w-0 flex-1 break-words">{isSharedWebinar ? relayError : liveError}</span>
                                {!isSharedWebinar && (voiceCreditsExhausted || room?.voice_credits_exhausted) && room?.viewer?.is_member && (
                                    room.viewer.can_recharge ? (
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="outline"
                                            asChild
                                            className="shrink-0 whitespace-nowrap px-2"
                                        >
                                            <a href="/app/billing" target="_blank" rel="noreferrer">{__('Recharge')}</a>
                                        </Button>
                                    ) : room.viewer.workspace_id ? (
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="outline"
                                            busy={askingCredits}
                                            className="shrink-0 whitespace-nowrap px-2"
                                            onClick={async () => {
                                                setAskingCredits(true);
                                                try {
                                                    await api('POST', `/api/workspaces/${room.viewer.workspace_id}/credits/request`, { cap: false });
                                                    toast.success(__('The owner of the company was asked to recharge.'));
                                                } catch (reqErr) {
                                                    if (reqErr.code === 'credits_request_sent') {
                                                        toast.success(__('The owner was already asked this hour.'));
                                                    } else {
                                                        toast.error(humanError(reqErr));
                                                    }
                                                } finally {
                                                    setAskingCredits(false);
                                                }
                                            }}
                                        >
                                            {__('Ask for a recharge')}
                                        </Button>
                                    ) : null
                                )}
                                {isSharedWebinar && isRelayHost && (
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        className="shrink-0 px-2"
                                        onClick={() => relayRef.current?.reconnectLive()}
                                    >
                                        <RefreshCw className="size-3" />{__('Retry')}
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Host Floor Moderation & Guardrails Strip (shown exclusively to workspace hosts) */}
                    {isSharedWebinar && isRelayHost && !concluded && (
                        <div className="shrink-0 border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3.5 py-2" data-testid="webinar-host-moderation-bar">
                            <div className="flex flex-wrap items-center justify-between gap-1.5">
                                <span className="flex items-center gap-1.5 text-[12px] font-semibold text-[var(--ds-text-primary)]">
                                    <ShieldCheck className="size-3.5 text-[var(--ds-brand)]" />
                                    {__('Host guardrails')}
                                </span>
                                <div className="flex items-center gap-1.5">
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant={floorState?.locked ? 'default' : 'outline'}
                                        className="px-2"
                                        onClick={() => relayRef.current?.toggleLock(!floorState?.locked)}
                                        data-testid="host-lock-btn"
                                    >
                                        {floorState?.locked ? <Unlock className="size-3" /> : <Lock className="size-3" />}
                                        {floorState?.locked ? __('Unlock mics') : __('Lock mics')}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant={floorState?.phase === 'qa' ? 'default' : 'outline'}
                                        className="px-2"
                                        onClick={() => relayRef.current?.setPhase(floorState?.phase === 'qa' ? 'presentation' : 'qa')}
                                        data-testid="host-qa-phase-btn"
                                    >
                                        <HelpCircle className="size-3" />
                                        {floorState?.phase === 'qa' ? __('Q&A open') : __('Open Q&A')}
                                    </Button>
                                </div>
                            </div>

                            {handQueue.length > 0 && (
                                <div className="mt-2 grid gap-1.5 border-t border-[var(--ds-border-divider)] pt-2" data-testid="host-hand-queue">
                                    <p className="text-[12px] font-medium text-[var(--ds-text-secondary)]">
                                        {__('Priority hand queue (:n)', { n: handQueue.length })}
                                    </p>
                                    {handQueue.slice(0, 4).map((item) => (
                                        <div key={item.participant_id} className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2.5 py-1.5 text-xs">
                                            <span className="flex min-w-0 items-center gap-1.5 truncate font-medium text-[var(--ds-text-primary)]">
                                                <Hand className="size-3 shrink-0 text-[var(--ds-brand)]" />
                                                <span className="truncate">{item.name}</span>
                                                <span className="text-[12px] text-[var(--ds-text-muted)]">#{item.position}</span>
                                            </span>
                                            <div className="flex shrink-0 items-center gap-1">
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    className="px-2"
                                                    onClick={() => relayRef.current?.approveSpeaker(item.participant_id)}
                                                    data-testid="host-approve-btn"
                                                >
                                                    {__('Give mic')}
                                                </Button>
                                                <IconButton
                                                    size="sm"
                                                    label={__('Dismiss hand')}
                                                    onClick={() => relayRef.current?.dismissHand(item.participant_id)}
                                                >
                                                    <X className="size-3" />
                                                </IconButton>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    {/* TAB 0 (WEBINAR MODE): LIVE UPVOTED Q&A WITH SPOKEN ANSWERS BY NAME */}
                    {isWebinar && railTab === 'qa' && (
                        <div className="flex min-h-0 flex-1 flex-col overflow-hidden" data-testid="webinar-qa-panel">
                            {pendingQaCount > 0 && (
                                <div className="flex shrink-0 items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-brand)]/[0.04] px-3.5 py-2">
                                    <span className="text-xs font-medium text-[var(--ds-text-secondary)]">
                                        {__(':n question(s) waiting', { n: pendingQaCount })}
                                    </span>
                                    {(dryRun || relayRole === 'host') && (
                                        <Button
                                            type="button"
                                            size="xs"
                                            busy={answeringQa}
                                            onClick={() => answerTopQaQuestion()}
                                            data-testid="qa-answer-next-btn"
                                        >
                                            <Sparkles className="size-3" />
                                            {__('Answer top question')}
                                        </Button>
                                    )}
                                </div>
                            )}

                            <div className="subtle-scroll flex-1 overflow-y-auto p-3.5">
                                {qaQuestions.length === 0 ? (
                                    <div className="my-8 grid justify-items-center gap-2 text-center">
                                        <span className="grid size-10 place-items-center rounded-full bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-muted)]">
                                            <HelpCircle className="size-4" />
                                        </span>
                                        <p className="max-w-[260px] text-xs leading-relaxed text-[var(--ds-text-muted)]">
                                            {__('Ask your question below or upvote others. :agent answers the most popular questions out loud by name.', { agent: agentName })}
                                        </p>
                                    </div>
                                ) : (
                                    <div className="grid gap-2.5">
                                        {qaQuestions.map((q) => {
                                            const isAnswered = q.status === 'answered';
                                            return (
                                                <div
                                                    key={q.id}
                                                    className={cn(
                                                        'grid gap-2 rounded-xl border p-3 text-xs transition-colors',
                                                        isAnswered ? 'border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/[0.03]' : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]',
                                                    )}
                                                    data-testid="qa-question-card"
                                                >
                                                    <div className="flex items-start gap-2.5">
                                                        <button
                                                            type="button"
                                                            onClick={() => upvoteQaQuestion(q.id)}
                                                            aria-pressed={Boolean(q.my_vote)}
                                                            data-testid="qa-upvote-btn"
                                                            className={cn(
                                                                'flex shrink-0 flex-col items-center justify-center rounded-lg border px-2 py-1 text-[12px] font-semibold tabular-nums transition-colors',
                                                                q.my_vote
                                                                    ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]'
                                                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                                            )}
                                                        >
                                                            <ThumbsUp className="mb-0.5 size-3" />
                                                            {q.upvotes}
                                                        </button>
                                                        <div className="min-w-0 flex-1">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className="font-semibold text-[var(--ds-text-primary)]">{q.author_name}</span>
                                                                {isAnswered && <Badge variant="success" className="h-4 px-1.5 text-[12px]">{__('Written reply')}</Badge>}
                                                                {q.merged_count > 0 && (
                                                                    <span className="text-[12px] text-[var(--ds-text-muted)]">
                                                                        · {__('+:n similar', { n: q.merged_count })}
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <p className="mt-1 leading-relaxed text-[var(--ds-text-primary)]">{q.question}</p>
                                                        </div>
                                                    </div>

                                                    {q.answer_text && (
                                                        <div className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-2 text-xs text-[var(--ds-text-secondary)]" data-testid="qa-answer-box">
                                                            <div className="mb-1 flex items-center justify-between gap-2">
                                                                <span className="font-semibold text-[var(--ds-brand)]">{agentName}</span>
                                                            </div>
                                                            <p className="leading-relaxed">{q.answer_text}</p>
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>

                            <form onSubmit={submitQaQuestion} className="shrink-0 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3">
                                <div className="flex items-center gap-2">
                                    <Input
                                        type="text"
                                        value={qaDraft}
                                        onChange={(e) => setQaDraft(e.target.value)}
                                        placeholder={__('Ask a question to :agent…', { agent: agentName })}
                                        maxLength={500}
                                        disabled={Boolean(concluded) || submittingQa}
                                        data-testid="qa-question-input"
                                        className="h-9 min-w-0 flex-1 text-xs"
                                    />
                                    <Button
                                        type="submit"
                                        className="shrink-0 px-3"
                                        busy={submittingQa}
                                        disabled={qaDraft.trim().length < 4 || Boolean(concluded)}
                                        data-testid="qa-submit-btn"
                                    >
                                        <Send className="size-3.5" />
                                    </Button>
                                </div>
                            </form>
                        </div>
                    )}

                    {/* TAB 1: NATIVE CONVERSATION THREAD (ChatThreadViewport + ChatUserBubble + ChatAssistantTurn + ChatComposer) */}
                    {railTab === 'chat' && (
                        <ChatThreadViewport
                            compact
                            viewportRef={viewportRef}
                            testId="demo-panel-transcript"
                            scrollKey={`${chatTurns.length}-${streamingTurn?.text?.length || 0}`}
                            footerHint={!dryRun ? __('Powered by :name', { name: boot.site_name }) : null}
                            composer={(
                                <ChatComposer
                                    compact
                                    autoFocus={false}
                                    text={chatText}
                                    setText={setChatText}
                                    onSend={sendWrittenQuestion}
                                    sending={sendingChat}
                                    disabled={Boolean(concluded)}
                                    placeholder={__('Type to ask…')}
                                    ariaLabel={__('Type to ask…')}
                                />
                            )}
                        >
                            {chatTurns.length === 0 && !streamingTurn ? (
                                <div className="my-8 grid justify-items-center gap-2 text-center">
                                    <span className="grid size-10 place-items-center rounded-full bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-muted)]">
                                        <Sparkles className="size-4" />
                                    </span>
                                    <p className="max-w-[260px] text-xs leading-relaxed text-[var(--ds-text-muted)]">
                                        {__('Speak naturally or type a question below. Every exchange appears here in real time.')}
                                    </p>
                                </div>
                            ) : (
                                <div className="grid gap-4">
                                    {chatTurns.map((t, idx) => {
                                        if (t.kind === 'link_shared' && t.link) {
                                            return (
                                                <button
                                                    key={t.id}
                                                    type="button"
                                                    onClick={() => openSmartLink(t.link)}
                                                    className="motion-message flex w-full items-center justify-between gap-2 rounded-xl border border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/5 px-3.5 py-2.5 text-left text-xs transition-colors hover:bg-[var(--ds-brand)]/10"
                                                >
                                                    <div className="flex min-w-0 items-center gap-2">
                                                        <Link2 className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                                        <span className="truncate font-medium text-[var(--ds-text-primary)]">{t.link.label}</span>
                                                    </div>
                                                    <ExternalLink className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                                </button>
                                            );
                                        }
                                        if (t.kind === 'participant_q') {
                                            return (
                                                <ChatUserBubble
                                                    key={t.id}
                                                    compact
                                                    text={t.content}
                                                />
                                            );
                                        }
                                        const timeStr = formatTime(t.created_at);
                                        return (
                                            <ChatAssistantTurn
                                                key={t.id}
                                                compact
                                                scope={t.id}
                                                text={t.content}
                                                leading={(
                                                    <p className="mb-1 text-[12px] font-medium text-[var(--ds-text-muted)]">
                                                        {t.author_name || agentName}
                                                    </p>
                                                )}
                                                actions={(
                                                    <ChatMessageActions
                                                        text={t.content}
                                                        last={idx === chatTurns.length - 1 && !streamingTurn}
                                                        meta={timeStr}
                                                    />
                                                )}
                                            />
                                        );
                                    })}

                                    {/* Live in-progress spoken turn right inside the scrollable thread */}
                                    {streamingTurn?.text && (
                                        streamingTurn.role === 'user' ? (
                                            <ChatUserBubble
                                                compact
                                                text={streamingTurn.text}
                                                className="opacity-80"
                                            />
                                        ) : (
                                            <ChatAssistantTurn
                                                compact
                                                scope="live-stream"
                                                text={streamingTurn.text}
                                                streaming
                                                leading={(
                                                    <p className="mb-1 flex items-center gap-1.5 text-[12px] font-medium text-[var(--ds-brand)]">
                                                        <span className="size-1.5 rounded-full bg-[var(--ds-brand)] animate-pulse" />
                                                        {agentName}
                                                    </p>
                                                )}
                                            />
                                        )
                                    )}

                                    {(liveState === 'working' || awaitingTextReply) && !streamingTurn && (
                                        <div className="flex items-center gap-2 text-xs text-[var(--ds-text-muted)]">
                                            <span className="focus-shimmer font-medium">{agentName}</span>
                                            <ChatStreamingDots label={__('Thinking')} />
                                        </div>
                                    )}
                                </div>
                            )}
                        </ChatThreadViewport>
                    )}

                    {/* TAB 2: SMART LINKS & PARTICIPANTS */}
                    {railTab === 'resources' && (
                        <div className="subtle-scroll flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto overscroll-contain p-4" data-testid="demo-panel-links">
                            <div className="grid gap-2.5">
                                <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Smart links')}</p>
                                {allLinks.length === 0 ? (
                                    <p className="rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5 text-xs leading-relaxed text-[var(--ds-text-muted)]">
                                        {__('Resources and next-step links shared by :agent during the demo will appear here.', { agent: agentName })}
                                    </p>
                                ) : (
                                    allLinks.map((lk) => (
                                        <button
                                            key={lk.url}
                                            type="button"
                                            onClick={() => openSmartLink(lk)}
                                            className="group flex items-start justify-between gap-3 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-3.5 text-left transition-colors hover:border-[var(--ds-border-strong)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                        >
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-2">
                                                    <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{lk.label}</p>
                                                    {lk.isShared && <Badge variant="success">{__('Link shared')}</Badge>}
                                                </div>
                                                {lk.description && <p className="mt-0.5 line-clamp-2 text-xs text-[var(--ds-text-secondary)]">{lk.description}</p>}
                                                <p className="mt-1 truncate font-mono text-[12px] text-[var(--ds-text-muted)]">{lk.url}</p>
                                            </div>
                                            <ExternalLink className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)] transition-colors group-hover:text-[var(--ds-text-primary)]" />
                                        </button>
                                    ))
                                )}
                            </div>

                            <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4" data-testid="demo-panel-people">
                                <p className="flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)]">
                                    <Users className="size-3.5" />{__('Call participants')} (2)
                                </p>
                                <div className="grid gap-2">
                                    <div className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3.5 py-2.5">
                                        <div className="flex items-center gap-2.5">
                                            <span className="grid size-8 place-items-center rounded-full bg-[var(--ds-brand)]/12 text-xs font-semibold text-[var(--ds-brand)]">
                                                {agentName.charAt(0).toUpperCase()}
                                            </span>
                                            <div>
                                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{agentName}</p>
                                                <p className="text-[12px] text-[var(--ds-text-muted)]">{voiceStatusLabel}</p>
                                            </div>
                                        </div>
                                        <Badge variant="outline">IA</Badge>
                                    </div>
                                    <div className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3.5 py-2.5">
                                        <div className="flex items-center gap-2.5">
                                            <span className="grid size-8 place-items-center rounded-full bg-[var(--ds-fill-nav-active)] text-xs font-semibold text-[var(--ds-text-primary)]">
                                                {participantInitial}
                                            </span>
                                            <div>
                                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                                    {participantName} <span className="font-normal text-[var(--ds-text-muted)]">({__('you')})</span>
                                                </p>
                                                <p className="text-[12px] text-[var(--ds-text-muted)]">
                                                    {muted || !isVoiceConnected ? __('Microphone muted') : __('Microphone active')}
                                                </p>
                                            </div>
                                        </div>
                                        {muted || !isVoiceConnected ? <MicOff className="size-4 text-[var(--ds-text-muted)]" /> : <Mic className="size-4 text-[var(--ds-brand)]" />}
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}
                </aside>
            </div>
        </div>
    );
}
