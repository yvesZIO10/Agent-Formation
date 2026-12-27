import crypto from 'node:crypto';
import { followDeck, SpokenAnswers, hostAudible } from './presentation.mjs';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';
import { WebSocket, WebSocketServer } from 'ws';
import { checkTranscriptGuardrail, DEFAULT_GUARDRAILS, sanitizeGuardrails } from './guardrails.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const HOST_BRIDGE_HTML = fs.readFileSync(path.join(__dirname, 'host-bridge.html'), 'utf8');

const PORT = Number(process.env.PORT || 3200);
const CHROMIUM_PATH = process.env.CHROMIUM_PATH || '/usr/bin/chromium';
// A secret of its own: the relay never falls back to the session key of the platform (JWT_TOKEN).
const RELAY_SECRET = (process.env.WEBINAR_RELAY_SECRET || '').trim();
const PLATFORM_URL = (process.env.PLATFORM_URL || 'http://app:8080').replace(/\/+$/, '');
const MAX_ROOMS = Math.max(1, Number(process.env.WEBINAR_RELAY_MAX_ROOMS || 20));
const EMPTY_ROOM_GRACE_MS = Math.max(5_000, Number(process.env.WEBINAR_RELAY_EMPTY_GRACE_MS || 60_000));
const MAX_RECONNECTS = 5;
const MAX_QUEUE_SIZE = 20;
const BACKPRESSURE_BYTES = 256 * 1024;

function timingEqual(a, b) {
    const ba = Buffer.from(String(a || ''), 'utf8');
    const bb = Buffer.from(String(b || ''), 'utf8');
    if (ba.length === 0 || ba.length !== bb.length) return false;
    return crypto.timingSafeEqual(ba, bb);
}

function base64UrlDecode(str) {
    const pad = (4 - (str.length % 4)) % 4;
    const b64 = str.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat(pad);
    return Buffer.from(b64, 'base64').toString('utf8');
}

function verifyJoinTicket(ticket, expectedRoomKey) {
    if (!RELAY_SECRET || typeof ticket !== 'string') return null;
    const dot = ticket.lastIndexOf('.');
    if (dot <= 0) return null;
    const payloadB64 = ticket.slice(0, dot);
    const sigHex = ticket.slice(dot + 1);
    const expectedHex = crypto.createHmac('sha256', RELAY_SECRET).update(payloadB64).digest('hex');
    if (!timingEqual(sigHex, expectedHex)) return null;

    let payload;
    try {
        payload = JSON.parse(base64UrlDecode(payloadB64));
    } catch {
        return null;
    }
    if (!payload || typeof payload !== 'object') return null;
    const nowSec = Math.floor(Date.now() / 1000);
    if (typeof payload.exp !== 'number' || payload.exp < nowSec) return null;
    if (String(payload.room_key || '') !== expectedRoomKey) return null;
    if (!payload.webinar_id || !payload.participant_id) return null;

    return {
        roomKey: String(payload.room_key),
        webinarId: String(payload.webinar_id),
        participantId: String(payload.participant_id),
        name: String(payload.name || 'Participant').slice(0, 120),
        // Spoken by the model inside its instructions: letters only, never words for it to obey.
        firstName: String(payload.first_name || payload.name || '').split(/\s+/)[0].replace(/[^\p{L}\p{M}'’.-]/gu, '').slice(0, 40) || 'Participant',
        role: payload.role === 'host' ? 'host' : 'attendee',
        isDryRun: Boolean(payload.is_dry_run),
    };
}

let sharedBrowser = null;
let browserLaunching = null;

async function getBrowser() {
    if (sharedBrowser && sharedBrowser.isConnected()) {
        return sharedBrowser;
    }
    if (!browserLaunching) {
        browserLaunching = chromium.launch({
            executablePath: CHROMIUM_PATH,
            headless: true,
            args: [
                '--no-sandbox',
                '--disable-dev-shm-usage',
                '--disable-gpu',
                '--disable-extensions',
                '--disable-background-timer-throttling',
                '--disable-backgrounding-occluded-windows',
                '--disable-renderer-backgrounding',
                '--autoplay-policy=no-user-gesture-required',
                '--use-fake-device-for-media-stream',
            ],
        }).then((b) => {
            sharedBrowser = b;
            b.on('disconnected', () => {
                if (sharedBrowser === b) sharedBrowser = null;
            });
            return b;
        }).finally(() => {
            browserLaunching = null;
        });
    }
    return browserLaunching;
}

async function callPlatform(method, apiPath, body = null, timeoutMs = 25_000) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
        const res = await fetch(`${PLATFORM_URL}${apiPath}`, {
            method,
            headers: {
                Accept: 'application/json',
                'X-Webinar-Relay-Secret': RELAY_SECRET,
                ...(body !== null ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body !== null ? JSON.stringify(body) : undefined,
            signal: controller.signal,
        });
        const text = await res.text();
        let data = {};
        try { data = text ? JSON.parse(text) : {}; } catch { data = { raw: text }; }
        if (!res.ok) {
            const msg = typeof data?.error === 'string'
                ? data.error
                : (typeof data?.message === 'string' ? data.message : `Platform HTTP ${res.status}`);
            throw Object.assign(new Error(msg), { status: res.status, data });
        }
        return data;
    } finally {
        clearTimeout(timer);
    }
}

/** @type {Map<string, any>} */
const rooms = new Map();

function createRoom(roomKey, webinarId, isDryRun) {
    return {
        roomKey,
        webinarId,
        isDryRun,
        createdAt: Date.now(),
        clients: new Map(), // clientId -> ClientEntry
        hostPage: null,
        hostContext: null,
        hostWs: null,
        hostBooting: false,
        hostSessionId: null,
        hostSessionCount: 0,
        liveStatus: 'connecting', // 'connecting' | 'live' | 'speaking' | 'working' | 'error'
        liveError: null,
        reconnectAttempts: 0,
        reconnectTimer: null,
        emptyTimer: null,
        aiSpeaking: false,
        voiceReady: false,
        answers: new SpokenAnswers(),
        followPage: null,
        aiQuietTimer: null,
        pendingCalls: [],
        queuedToolCalls: [],
        runningTools: false,
        hostTeardownPromise: null,
        saidAssistant: '',
        saidAssistantTimer: null,
        saidSpeaker: '',
        saidSpeakerTimer: null,
        lastSpeakerMeta: null,
        recentTurns: [],
        stage: {
            currentPage: 1,
            activeStage: 'pdf_deck',
            highlightNote: '',
            browser: null,
            activePoll: null,
            sharedLinks: [],
            ctaVisible: false,
            concluded: null,
        },
        phase: 'presentation', // 'presentation' | 'qa'
        locked: false,
        guardrails: { ...DEFAULT_GUARDRAILS },
        handQueue: [], // [{ participantId, clientId, name, firstName, role, raisedAt }]
        activeSpeaker: null, // { participantId, clientId, name, firstName, role, startedAt, expiresAt, lastVoiceAt, hasSpoken, levelSentAt }
        postTurnHoldUntil: 0,
        participantStats: new Map(), // participantId -> { turnsUsed, cooldownUntil, revoked, revokeReason }
        moderationLog: [],
        roomMeta: {
            agentName: 'Clara',
            webinarTitle: '',
            deckPagesCount: 0,
            hasDeck: false,
            hasLiveApp: false,
        },
    };
}

function getParticipantStats(room, participantId) {
    let st = room.participantStats.get(participantId);
    if (!st) {
        st = { turnsUsed: 0, cooldownUntil: 0, revoked: false, revokeReason: null };
        room.participantStats.set(participantId, st);
    }
    return st;
}

function sendJson(ws, obj) {
    if (ws && ws.readyState === WebSocket.OPEN) {
        try { ws.send(JSON.stringify(obj)); } catch {}
    }
}

function broadcastJson(room, obj, excludeClientId = null) {
    const str = JSON.stringify(obj);
    for (const c of room.clients.values()) {
        if (excludeClientId && c.id === excludeClientId) continue;
        if (c.ws.readyState === WebSocket.OPEN && c.ws.bufferedAmount < BACKPRESSURE_BYTES) {
            try { c.ws.send(str); } catch {}
        }
    }
}

function broadcastBinary(room, buf, excludeClientId = null) {
    for (const c of room.clients.values()) {
        if (excludeClientId && c.id === excludeClientId) continue;
        if (c.ws.readyState === WebSocket.OPEN && c.ws.bufferedAmount < BACKPRESSURE_BYTES) {
            try { c.ws.send(buf, { binary: true }); } catch {}
        }
    }
}

function buildFloorState(room, forParticipantId = null) {
    const now = Date.now();
    const myStats = forParticipantId ? getParticipantStats(room, forParticipantId) : null;
    const queuePos = forParticipantId
        ? room.handQueue.findIndex((q) => q.participantId === forParticipantId)
        : -1;

    return {
        phase: room.phase,
        locked: room.locked,
        guardrails: room.guardrails,
        active_speaker: room.activeSpeaker ? {
            participant_id: room.activeSpeaker.participantId,
            name: room.activeSpeaker.name,
            first_name: room.activeSpeaker.firstName,
            role: room.activeSpeaker.role,
            started_at: room.activeSpeaker.startedAt,
            expires_at: room.activeSpeaker.expiresAt,
            remaining_sec: Math.max(0, Math.ceil((room.activeSpeaker.expiresAt - now) / 1000)),
            has_spoken: room.activeSpeaker.hasSpoken,
        } : null,
        queue: room.handQueue.map((q, idx) => ({
            position: idx + 1,
            participant_id: q.participantId,
            name: q.name,
            first_name: q.firstName,
            role: q.role,
            raised_at: q.raisedAt,
        })),
        moderation_count: room.moderationLog.length,
        recent_moderation: room.moderationLog.slice(-5),
        ...(myStats ? {
            my_status: {
                is_speaking: room.activeSpeaker?.participantId === forParticipantId,
                in_queue: queuePos >= 0,
                queue_position: queuePos >= 0 ? queuePos + 1 : null,
                turns_used: myStats.turnsUsed,
                max_turns: room.guardrails.max_turns_per_attendee,
                cooldown_remaining_sec: Math.max(0, Math.ceil((myStats.cooldownUntil - now) / 1000)),
                revoked: myStats.revoked,
                revoke_reason: myStats.revokeReason,
            },
        } : {}),
    };
}

function broadcastFloorState(room) {
    const onlineCount = room.clients.size;
    let sharedSerialized = null;
    for (const c of room.clients.values()) {
        if (!c.ws || c.ws.readyState !== WebSocket.OPEN) continue;
        const hasPersonal = Boolean(c.participantId && room.participantStats?.has(c.participantId));
        if (!hasPersonal) {
            if (sharedSerialized === null) {
                sharedSerialized = JSON.stringify({
                    type: 'floor_state',
                    online_count: onlineCount,
                    floor: buildFloorState(room, null),
                });
            }
            try { c.ws.send(sharedSerialized); } catch { /* ignore closed socket */ }
        } else {
            sendJson(c.ws, {
                type: 'floor_state',
                online_count: onlineCount,
                floor: buildFloorState(room, c.participantId),
            });
        }
    }
}

function sendRoomSnapshot(room, client) {
    sendJson(client.ws, {
        type: 'room_snapshot',
        room_key: room.roomKey,
        role: client.role,
        participant_id: client.participantId,
        online_count: room.clients.size,
        live_status: room.liveStatus,
        live_error: room.liveError,
        host_session_count: room.hostSessionCount,
        stage: room.stage,
        floor: buildFloorState(room, client.participantId),
        recent_turns: room.recentTurns.slice(-30),
    });
}

function sendDcToHost(room, payload) {
    if (!room.hostWs || room.hostWs.readyState !== WebSocket.OPEN) return false;
    sendJson(room.hostWs, { type: 'dc_send', payload });
    return true;
}

function clearHostInjectBuffer(room) {
    if (room.hostWs && room.hostWs.readyState === WebSocket.OPEN) {
        sendJson(room.hostWs, { type: 'clear_inject' });
    }
}

function commitTranscript(room, kind, authorName, content, participantId = null) {
    const clean = String(content || '').trim().replace(/^[.,;:!?…]+\s*/, '');
    if (!clean) return;
    const turn = {
        id: `live-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
        kind,
        slide_position: room.stage.currentPage || 1,
        author_name: authorName,
        content: clean,
        created_at: Math.floor(Date.now() / 1000),
    };
    room.recentTurns.push(turn);
    if (room.recentTurns.length > 40) {
        room.recentTurns.splice(0, room.recentTurns.length - 40);
    }
    broadcastJson(room, { type: 'transcript_turn', turn });

    // Best-effort async persistence to PHP MySQL (`webinar_live_turn`).
    callPlatform('POST', '/api/internal/webinar-relay/turn', {
        webinar_id: room.webinarId,
        room_key: room.roomKey,
        is_dry_run: room.isDryRun,
        kind,
        author_name: authorName,
        content: clean,
        slide_position: room.stage.currentPage || 1,
        participant_id: participantId,
    }, 10_000).catch(() => {});
}

function flushAssistantTranscript(room) {
    clearTimeout(room.saidAssistantTimer);
    room.saidAssistantTimer = null;
    if (room.saidAssistant.trim()) {
        const text = room.saidAssistant;
        room.saidAssistant = '';
        commitTranscript(room, 'presenter_a', room.roomMeta.agentName || 'Clara', text);
        broadcastJson(room, { type: 'transcript_clear', role: 'assistant' });
    }
}

function flushSpeakerTranscript(room) {
    clearTimeout(room.saidSpeakerTimer);
    room.saidSpeakerTimer = null;
    if (room.saidSpeaker.trim()) {
        const text = room.saidSpeaker;
        room.saidSpeaker = '';
        const meta = room.activeSpeaker || room.lastSpeakerMeta;
        const author = meta?.name || 'Participant';
        const pid = meta?.participantId || null;
        commitTranscript(room, 'participant_q', author, text, pid);
        broadcastJson(room, { type: 'transcript_clear', role: 'user' });

        // Secondary async OpenAI moderation check on completed utterances when AI moderation is enabled.
        if (room.guardrails.ai_moderation_enabled && meta && meta.role !== 'host' && text.trim().length >= 16) {
            callPlatform('POST', '/api/internal/webinar-relay/moderate', {
                webinar_id: room.webinarId,
                text: text.trim().slice(0, 1200),
            }, 8_000).then((res) => {
                if (res?.flagged) {
                    const reason = res.reason || 'Intervention bloquée par la modération IA automatique.';
                    revokeParticipant(room, meta.participantId, meta.name, reason, res.category || 'ai_moderation');
                }
            }).catch(() => {});
        }
    }
}

function applyStageCommand(room, cmd) {
    if (!cmd || !cmd.action) return;
    if (cmd.action === 'go_to_page') {
        if (typeof cmd.page === 'number' && cmd.page >= 1) {
            room.stage.currentPage = cmd.page;
        }
        room.stage.highlightNote = String(cmd.highlight_note || '');
        room.stage.activeStage = 'pdf_deck';
        room.stage.ctaVisible = false;
    } else if (cmd.action === 'switch_stage_mode') {
        room.stage.activeStage = cmd.mode === 'live_app' ? 'live_app' : 'pdf_deck';
        room.stage.ctaVisible = false;
    } else if (cmd.action === 'browser_ready' && cmd.browser?.browser_session_id) {
        room.stage.browser = cmd.browser;
        room.stage.ctaVisible = false;
    } else if (cmd.action === 'switch_stage' && cmd.url && room.stage.browser) {
        room.stage.browser = {
            ...room.stage.browser,
            observation: { ...(room.stage.browser.observation || {}), url: cmd.url },
        };
    } else if (cmd.action === 'launch_live_poll' && cmd.poll) {
        room.stage.activePoll = cmd.poll;
    } else if (cmd.action === 'share_link' && cmd.link) {
        if (!room.stage.sharedLinks.some((l) => l.url === cmd.link.url)) {
            room.stage.sharedLinks.push(cmd.link);
        }
    } else if (cmd.action === 'show_cta') {
        room.stage.ctaVisible = true;
    } else if (cmd.action === 'conclude') {
        room.stage.concluded = {
            summary: cmd.summary || 'Merci pour votre participation !',
        };
    }
    broadcastJson(room, { type: 'stage_command', command: cmd, stage: room.stage });
}

async function runHostToolCalls(room, calls) {
    if (!calls.length) return;
    if (room.runningTools) {
        room.queuedToolCalls.push(...calls);
        return;
    }
    room.runningTools = true;
    room.liveStatus = 'working';
    broadcastJson(room, { type: 'room_status', live_status: 'working', live_error: null });

    try {
        let batch = [...calls];
        while (batch.length > 0) {
            for (const call of batch) {
                let outputStr;
                try {
                    const speakerMeta = room.activeSpeaker || room.lastSpeakerMeta;
                    const res = await callPlatform('POST', '/api/internal/webinar-relay/tools', {
                        webinar_id: room.webinarId,
                        room_key: room.roomKey,
                        is_dry_run: room.isDryRun,
                        participant_id: speakerMeta?.participantId || null,
                        name: call.name,
                        arguments: call.arguments || '{}',
                    }, 25_000);
                    if (res?.data?.stage_command) {
                        applyStageCommand(room, res.data.stage_command);
                    }
                    outputStr = typeof res?.output === 'string'
                        ? res.output
                        : JSON.stringify(res?.data?.output ?? { ok: true });
                } catch (err) {
                    outputStr = JSON.stringify({ error: String(err?.message || 'Tool execution failed') });
                }
                sendDcToHost(room, {
                    type: 'response.item.create',
                    item: { type: 'function_call_output', call_id: call.call_id, output: outputStr },
                });
            }
            batch = room.queuedToolCalls.splice(0);
        }
    } finally {
        room.runningTools = false;
        room.liveStatus = 'live';
        broadcastJson(room, { type: 'room_status', live_status: 'live', live_error: null });
        sendDcToHost(room, { type: 'response.create' });
    }
}

function revokeParticipant(room, participantId, name, reason, category = 'moderation') {
    const stats = getParticipantStats(room, participantId);
    const alreadyRevoked = stats.revoked;
    stats.revoked = true;
    stats.revokeReason = reason;

    // Remove from queue if waiting.
    room.handQueue = room.handQueue.filter((q) => q.participantId !== participantId);

    // Cut immediately if currently speaking.
    const wasActive = room.activeSpeaker?.participantId === participantId;
    if (wasActive) {
        clearHostInjectBuffer(room);
        room.lastSpeakerMeta = { ...room.activeSpeaker };
        room.activeSpeaker = null;
        room.postTurnHoldUntil = Date.now() + 4000;
    }

    if (!alreadyRevoked || wasActive) {
        room.moderationLog.push({
            at: Date.now(),
            participant_id: participantId,
            name: name || 'Participant',
            category,
            reason,
        });
        if (room.moderationLog.length > 30) room.moderationLog.shift();

        // Notify that specific participant.
        for (const c of room.clients.values()) {
            if (c.participantId === participantId) {
                sendJson(c.ws, { type: 'floor_revoked', reason, category });
            }
        }
        broadcastJson(room, {
            type: 'moderation_event',
            participant_id: participantId,
            name: name || 'Participant',
            category,
            reason,
        });

        if (wasActive) {
            sendDcToHost(room, {
                type: 'session.commentary.append',
                delegation_id: null,
                content: '[Modération automatique] Le micro du participant vient d’être coupé par le garde-fou. Ne répète jamais ses propos, garde un ton calme et professionnel, et reprends immédiatement le fil du webinaire.',
            });
        }
        broadcastFloorState(room);
    }
}

function endActiveSpeaker(room, reason = 'released', noticeMessage = null) {
    const sp = room.activeSpeaker;
    if (!sp) return;
    clearHostInjectBuffer(room);
    room.lastSpeakerMeta = { ...sp };
    room.activeSpeaker = null;
    room.postTurnHoldUntil = Date.now() + 3500;

    if (sp.role !== 'host' && room.guardrails.cooldown_sec > 0) {
        const stats = getParticipantStats(room, sp.participantId);
        stats.cooldownUntil = Date.now() + room.guardrails.cooldown_sec * 1000;
    }

    const client = room.clients.get(sp.clientId);
    if (client) {
        sendJson(client.ws, {
            type: 'floor_ended',
            reason,
            message: noticeMessage || (
                reason === 'timeout'
                    ? `Temps de parole écoulé (${room.guardrails.max_turn_sec}s). ${room.roomMeta.agentName} vous répond maintenant.`
                    : reason === 'silence'
                        ? 'Micro libéré automatiquement (aucun son détecté).'
                        : reason === 'host_cut'
                            ? 'L’hôte a repris le micro.'
                            : 'Micro libéré.'
            ),
        });
    }

    if (reason === 'timeout' || reason === 'released') {
        sendDcToHost(room, {
            type: 'session.commentary.append',
            delegation_id: null,
            content: reason === 'timeout'
                ? `[Fin de prise de parole] Le temps de micro de ${sp.firstName} est écoulé. Réponds brièvement à sa question puis reprends la présentation.`
                : `[Fin de prise de parole] ${sp.firstName} a rendu le micro. Si tu n’as pas encore répondu à sa question, réponds-lui brièvement par son prénom puis reprends la présentation.`,
        });
    } else if (reason === 'host_cut') {
        sendDcToHost(room, {
            type: 'session.commentary.append',
            delegation_id: null,
            content: '[Modération hôte] L’hôte a coupé le micro du participant. Reprends naturellement la présentation du webinaire.',
        });
    }

    broadcastFloorState(room);
}

function grantFloorToEntry(room, entry) {
    const client = room.clients.get(entry.clientId);
    if (!client || client.ws.readyState !== WebSocket.OPEN) {
        return false;
    }
    const now = Date.now();
    const maxSec = entry.role === 'host' ? Math.max(120, room.guardrails.max_turn_sec) : room.guardrails.max_turn_sec;

    if (entry.role !== 'host') {
        const stats = getParticipantStats(room, entry.participantId);
        stats.turnsUsed += 1;
    }

    room.activeSpeaker = {
        participantId: entry.participantId,
        clientId: entry.clientId,
        name: entry.name,
        firstName: entry.firstName,
        role: entry.role,
        startedAt: now,
        expiresAt: now + maxSec * 1000,
        lastVoiceAt: now,
        hasSpoken: false,
        levelSentAt: 0,
    };

    // Explicit barge-in: gpt-live-1.1 does not accept legacy Realtime 'response.cancel'.
    // Mute outgoing AI audio relay while the human speaker holds the floor and instruct the model to yield immediately.
    room.aiSpeaking = false;
    clearTimeout(room.aiQuietTimer);
    if (room.liveStatus === 'speaking') {
        room.liveStatus = 'live';
        broadcastJson(room, { type: 'room_status', live_status: 'live', live_error: null });
    }

    sendJson(client.ws, {
        type: 'floor_granted',
        max_turn_sec: maxSec,
        expires_at: room.activeSpeaker.expiresAt,
    });

    sendDcToHost(room, {
        type: 'session.commentary.append',
        delegation_id: null,
        content: entry.role === 'host'
            ? `[Interruption prioritaire de l’hôte] Arrête immédiatement ta phrase en cours : ${entry.firstName} (l’organisateur) prend la parole en direct. Écoute ses consignes sans lui couper la parole puis réponds brièvement.`
            : `[Interruption prioritaire] Arrête immédiatement ta phrase en cours : ${entry.firstName} vient de lever la main et a le micro en direct (max ${maxSec}s). Écoute sa question sans lui couper la parole, réponds avec précision depuis la base de connaissances (appelle search_knowledge si nécessaire), puis reprends le webinaire.`,
    });

    broadcastFloorState(room);
    return true;
}

function maybeGrantNextSpeaker(room) {
    if (room.activeSpeaker !== null) return;
    if (room.handQueue.length === 0) return;
    if (Date.now() < room.postTurnHoldUntil) return;

    // Clean stale/disconnected entries from queue.
    room.handQueue = room.handQueue.filter((q) => {
        const c = room.clients.get(q.clientId);
        return c && c.ws.readyState === WebSocket.OPEN;
    });
    if (room.handQueue.length === 0) {
        broadcastFloorState(room);
        return;
    }

    const head = room.handQueue[0];
    const isHost = head.role === 'host';
    if (!isHost) {
        if (room.locked || !room.guardrails.hand_raise_enabled) return;
        if (room.guardrails.approval_mode === 'host_approval') return;
        if (room.guardrails.approval_mode === 'qa_only' && room.phase !== 'qa') return;
    }

    room.handQueue.shift();
    grantFloorToEntry(room, head);
}

function handleRaiseHand(room, client) {
    const now = Date.now();
    const isHost = client.role === 'host';

    if (room.activeSpeaker?.participantId === client.participantId) {
        sendJson(client.ws, { type: 'guardrail_notice', code: 'already_speaking', message: 'Vous avez déjà la parole.' });
        return;
    }
    if (room.handQueue.some((q) => q.participantId === client.participantId)) {
        broadcastFloorState(room);
        return;
    }

    if (!isHost) {
        if (!room.guardrails.hand_raise_enabled) {
            sendJson(client.ws, {
                type: 'guardrail_notice',
                code: 'disabled',
                message: 'La prise de parole micro est désactivée sur ce webinaire. Posez votre question dans le Q&A écrit.',
            });
            return;
        }
        if (room.locked) {
            sendJson(client.ws, {
                type: 'guardrail_notice',
                code: 'locked',
                message: 'L’hôte a temporairement verrouillé les prises de parole micro.',
            });
            return;
        }
        const stats = getParticipantStats(room, client.participantId);
        if (stats.revoked) {
            sendJson(client.ws, {
                type: 'guardrail_notice',
                code: 'revoked',
                message: stats.revokeReason || 'Votre accès au micro a été suspendu pour cette session.',
            });
            return;
        }
        if (stats.turnsUsed >= room.guardrails.max_turns_per_attendee) {
            sendJson(client.ws, {
                type: 'guardrail_notice',
                code: 'quota_reached',
                message: `Vous avez atteint le maximum de ${room.guardrails.max_turns_per_attendee} prises de parole orales. Utilisez le Q&A écrit pour vos autres questions.`,
            });
            return;
        }
        if (now < stats.cooldownUntil) {
            const waitSec = Math.ceil((stats.cooldownUntil - now) / 1000);
            sendJson(client.ws, {
                type: 'guardrail_notice',
                code: 'cooldown',
                retry_after_sec: waitSec,
                message: `Patientez encore ${waitSec}s avant de demander à nouveau le micro.`,
            });
            return;
        }
        if (room.handQueue.length >= MAX_QUEUE_SIZE) {
            sendJson(client.ws, {
                type: 'guardrail_notice',
                code: 'queue_full',
                message: 'La file de parole est temporairement complète. Réessayez dans un instant ou utilisez le Q&A écrit.',
            });
            return;
        }
    }

    const entry = {
        participantId: client.participantId,
        clientId: client.id,
        name: client.name,
        firstName: client.firstName,
        role: client.role,
        raisedAt: now,
    };

    // Host jumps to front of priority queue.
    if (isHost) {
        room.handQueue.unshift(entry);
    } else {
        room.handQueue.push(entry);
    }

    broadcastFloorState(room);
    maybeGrantNextSpeaker(room);
}

function handleHostDcEvent(room, rawData) {
    let evt;
    try { evt = JSON.parse(rawData); } catch { return; }

    switch (evt.type) {
        case 'session.started': {
            room.voiceReady = true;
            room.liveStatus = 'live';
            room.liveError = null;
            room.reconnectAttempts = 0;
            broadcastJson(room, { type: 'room_status', live_status: 'live', live_error: null, host_session_count: room.hostSessionCount });

            const isReconnect = room.hostSessionCount > 1 && room.recentTurns.length > 0;
            const deckInfo = room.roomMeta.hasDeck
                ? `Un support PDF de ${room.roomMeta.deckPagesCount} slide(s) est chargé (slide active : ${room.stage.currentPage}).`
                : 'Aucune slide PDF n’est chargée : pilote la démonstration logiciel ou présente le plan configuré.';
            const historySummary = isReconnect
                ? room.recentTurns
                    .slice(-8)
                    .map((t) => `${t.author_name || t.role || 'Intervenant'} : ${String(t.content || '').replace(/\s+/g, ' ').slice(0, 260)}`)
                    .join(' | ')
                    .slice(0, 2000)
                : '';
            const intro = isReconnect
                ? `[Reconnexion technique] La liaison audio du webinaire vient d’être rétablie (slide active : ${room.stage.currentPage}). Tu conserves toute la mémoire des échanges précédents ci-dessous. Reprends naturellement en 1 phrase sans recommencer depuis le début.\nHistorique récent de la session : ${historySummary}`
                : `[Début du webinaire en direct 1-vers-N] La salle est ouverte (${room.clients.size} participant(s) connecté(s)). ${deckInfo} Souhaite chaleureusement la bienvenue à tous les participants, rappelle en 1 phrase qu’ils peuvent lever la main ou poser leurs questions dans le Q&A, puis lance la présentation (appelle go_to_page(1) si un PDF est chargé) et déroule les slides de manière fluide et vivante.`;

            sendDcToHost(room, {
                type: 'session.commentary.append',
                delegation_id: null,
                content: intro,
            });
            break;
        }
        case 'session.output_transcript.delta': {
            const delta = String(evt.delta || '');
            if (!delta) break;
            room.saidAssistant += delta;
            room.answers.hear(delta);
            if (room.stage.activeStage === 'pdf_deck' && !room.stage.concluded && !room.stage.ctaVisible) {
                const page = room.followPage?.(delta, room.stage.currentPage);
                if (page) {
                    applyStageCommand(room, { action: 'go_to_page', page, total_pages: room.roomMeta.deckPagesCount });
                    callPlatform('POST', '/api/internal/webinar-relay/turn', {
                        webinar_id: room.webinarId, room_key: room.roomKey, is_dry_run: room.isDryRun,
                        kind: 'slide_change', content: 'Page ' + page, slide_position: page,
                    }, 8000).catch(() => {});
                }
            }
            const liveText = room.saidAssistant.trim().replace(/^[.,;:!?…]+\s*/, '');
            if (liveText) {
                broadcastJson(room, { type: 'transcript_delta', role: 'assistant', author_name: room.roomMeta.agentName || 'Clara', text: liveText });
            }
            room.liveStatus = 'speaking';
            room.aiSpeaking = true;
            clearTimeout(room.aiQuietTimer);
            room.aiQuietTimer = setTimeout(() => {
                room.aiSpeaking = false;
                if (room.liveStatus === 'speaking') {
                    room.liveStatus = 'live';
                    broadcastJson(room, { type: 'room_status', live_status: 'live', live_error: null });
                }
                maybeGrantNextSpeaker(room);
            }, 1400);
            clearTimeout(room.saidAssistantTimer);
            room.saidAssistantTimer = setTimeout(() => flushAssistantTranscript(room), 2200);
            break;
        }
        case 'session.output_transcript.done': {
            clearTimeout(room.saidAssistantTimer);
            room.saidAssistantTimer = setTimeout(() => flushAssistantTranscript(room), 350);
            break;
        }
        case 'session.input_transcript.delta': {
            const delta = String(evt.delta || '');
            if (!delta) break;
            const sp = room.activeSpeaker || room.lastSpeakerMeta;
            if (!sp) break;
            room.saidSpeaker += delta;
            const liveText = room.saidSpeaker.trim().replace(/^[.,;:!?…]+\s*/, '');
            if (liveText) {
                // Real-time sub-millisecond deterministic guardrail check on live speech!
                if (room.guardrails.ai_moderation_enabled && sp.role !== 'host') {
                    const check = checkTranscriptGuardrail(liveText);
                    if (check.flagged) {
                        room.saidSpeaker = '';
                        clearTimeout(room.saidSpeakerTimer);
                        broadcastJson(room, { type: 'transcript_clear', role: 'user' });
                        revokeParticipant(room, sp.participantId, sp.name, check.reason, check.category);
                        break;
                    }
                }
                broadcastJson(room, { type: 'transcript_delta', role: 'user', author_name: sp.name, text: liveText });
            }
            clearTimeout(room.saidSpeakerTimer);
            room.saidSpeakerTimer = setTimeout(() => flushSpeakerTranscript(room), 1800);
            break;
        }
        case 'session.input_transcript.done': {
            const sp = room.activeSpeaker || room.lastSpeakerMeta;
            if (sp && room.guardrails.ai_moderation_enabled && sp.role !== 'host' && room.saidSpeaker.trim()) {
                const check = checkTranscriptGuardrail(room.saidSpeaker);
                if (check.flagged) {
                    room.saidSpeaker = '';
                    clearTimeout(room.saidSpeakerTimer);
                    broadcastJson(room, { type: 'transcript_clear', role: 'user' });
                    revokeParticipant(room, sp.participantId, sp.name, check.reason, check.category);
                    break;
                }
            }
            clearTimeout(room.saidSpeakerTimer);
            room.saidSpeakerTimer = setTimeout(() => flushSpeakerTranscript(room), 400);
            break;
        }
        case 'response.event': {
            const inner = evt.event || {};
            if (inner.type === 'response.output_item.done' && inner.item?.type === 'function_call') {
                room.pendingCalls.push(inner.item);
            } else if (inner.type === 'response.completed' || inner.type === 'response.incomplete' || inner.type === 'response.failed') {
                const calls = room.pendingCalls;
                room.pendingCalls = [];
                if (calls.length > 0) {
                    runHostToolCalls(room, calls);
                } else if (inner.type === 'response.failed' && inner.response?.status_details?.error?.message) {
                    room.liveError = String(inner.response.status_details.error.message);
                    broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
                }
            }
            break;
        }
        case 'session.closed':
        case 'session.ended':
        case 'session.expired': {
            scheduleHostReconnect(room, 'Session GPT-Live expirée — reconnexion automatique…');
            break;
        }
        case 'error': {
            room.liveError = String(evt.error?.message || 'Erreur vocale GPT-Live.');
            broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
            break;
        }
        default:
    }
}

/**
 * Crédit unifié: the company pays the shared voice by the minute. The relay signals each minute and at the end;
 * a refusal (402, credit used up) stops the voice and tells the room.
 */
function startVoiceMeter(room, voiceId) {
    stopVoiceMeter(room);
    if (!voiceId) return;
    room.voiceId = String(voiceId);
    room.voiceTimer = setInterval(() => {
        callPlatform('POST', `/api/voice/${room.voiceId}`, {}).catch((err) => {
            if (err.status !== 402) return;
            stopVoiceMeter(room);
            room.reconnectAttempts = MAX_RECONNECTS;
            room.liveStatus = 'error';
            room.liveError = 'La voix en direct n’est plus disponible. Continuez par écrit.';
            broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
            teardownHost(room);
        });
    }, 60_000);
}

function stopVoiceMeter(room) {
    clearInterval(room.voiceTimer);
    room.voiceTimer = null;
    if (room.voiceId) {
        callPlatform('POST', `/api/voice/${room.voiceId}`, { end: true }).catch(() => {});
        room.voiceId = null;
    }
}

async function teardownHost(room) {
    if (room.hostTeardownPromise) {
        return room.hostTeardownPromise;
    }
    room.hostTeardownPromise = (async () => {
        room.voiceReady = false;
        stopVoiceMeter(room);
        clearTimeout(room.reconnectTimer);
        room.reconnectTimer = null;
        if (room.hostWs) {
            try { sendJson(room.hostWs, { type: 'shutdown' }); } catch {}
            try { room.hostWs.close(); } catch {}
            room.hostWs = null;
        }
        if (room.hostPage) {
            const p = room.hostPage;
            room.hostPage = null;
            try { await p.close(); } catch {}
        }
        if (room.hostContext) {
            const c = room.hostContext;
            room.hostContext = null;
            try { await c.close(); } catch {}
        }
        room.hostBooting = false;
    })().finally(() => {
        room.hostTeardownPromise = null;
    });
    return room.hostTeardownPromise;
}

function scheduleHostReconnect(room, reason) {
    if (room.clients.size === 0 || room.reconnectTimer) return;
    if (room.reconnectAttempts >= MAX_RECONNECTS) {
        room.liveStatus = 'error';
        room.liveError = reason || 'Connexion GPT-Live interrompue.';
        broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
        return;
    }
    room.reconnectAttempts += 1;
    room.liveStatus = 'connecting';
    room.liveError = reason || 'Reconnexion du présentateur IA en cours…';
    broadcastJson(room, { type: 'room_status', live_status: 'connecting', live_error: room.liveError });

    room.reconnectTimer = setTimeout(async () => {
        room.reconnectTimer = null;
        if (room.clients.size === 0) return;
        await teardownHost(room);
        ensureHostStarted(room);
    }, 1800);
}

async function ensureHostStarted(room) {
    if (room.hostTeardownPromise) {
        await room.hostTeardownPromise;
    }
    if (room.hostBooting || room.hostPage) return;
    room.hostBooting = true;
    room.liveStatus = 'connecting';
    room.liveError = null;
    broadcastJson(room, { type: 'room_status', live_status: 'connecting', live_error: null });

    try {
        const browser = await getBrowser();
        const context = await browser.newContext({ ignoreHTTPSErrors: true });
        const page = await context.newPage();
        room.hostContext = context;
        room.hostPage = page;

        page.on('pageerror', (err) => {
            console.error(`[webinar-relay] host pageerror (${room.roomKey}):`, err?.message || err);
        });
        page.on('close', () => {
            if (room.hostPage === page) {
                room.hostPage = null;
                room.hostBooting = false;
                if (room.clients.size > 0 && rooms.has(room.roomKey)) {
                    scheduleHostReconnect(room, 'Moteur audio redémarré automatiquement…');
                }
            }
        });

        const url = `http://127.0.0.1:${PORT}/internal/host-page?room=${encodeURIComponent(room.roomKey)}&secret=${encodeURIComponent(RELAY_SECRET)}`;
        await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 15_000 });
    } catch (err) {
        room.hostBooting = false;
        room.liveStatus = 'error';
        room.liveError = String(err?.message || 'Impossible de démarrer le moteur GPT-Live partagé.');
        broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
        await teardownHost(room);
    }
}

async function destroyRoom(roomKey) {
    const room = rooms.get(roomKey);
    if (!room) return;
    rooms.delete(roomKey);
    clearTimeout(room.emptyTimer);
    clearTimeout(room.reconnectTimer);
    clearTimeout(room.aiQuietTimer);
    clearTimeout(room.saidAssistantTimer);
    clearTimeout(room.saidSpeakerTimer);
    await teardownHost(room);
    for (const c of room.clients.values()) {
        try { c.ws.close(1000, 'Room closed'); } catch {}
    }
    room.clients.clear();
}

function scheduleEmptyCleanup(room) {
    clearTimeout(room.emptyTimer);
    if (room.clients.size > 0) return;
    room.emptyTimer = setTimeout(() => {
        if (room.clients.size === 0) {
            destroyRoom(room.roomKey).catch(() => {});
        }
    }, EMPTY_ROOM_GRACE_MS);
}

// Watchdog every 1s: hard speaker max-turn cutoff, silence cutoff, post-turn queue handoff.
setInterval(() => {
    const now = Date.now();
    for (const room of rooms.values()) {
        const sp = room.activeSpeaker;
        const canSpeak = room.voiceReady && room.clients.size > 0 && !room.stage.concluded
            && !sp && !room.handQueue.length && now >= room.postTurnHoldUntil && !room.runningTools;
        room.answers.tick(now, canSpeak,
            content => sendDcToHost(room, { type: 'session.commentary.append', delegation_id: null, content }),
            (q, spoken) => broadcastJson(room, {
                type: 'qa_answering_live', question_id: q.id, author_name: q.author, spoken,
            }));
        if (sp) {
            if (now >= sp.expiresAt) {
                endActiveSpeaker(room, 'timeout');
            } else if (
                sp.role !== 'host'
                && !sp.hasSpoken
                && (now - sp.startedAt) >= room.guardrails.silence_cutoff_sec * 1000
            ) {
                endActiveSpeaker(room, 'silence');
            }
        } else if (room.handQueue.length > 0 && now >= room.postTurnHoldUntil && !room.aiSpeaking) {
            maybeGrantNextSpeaker(room);
        }
    }
}, 1000);

function readJsonBody(req) {
    return new Promise((resolve, reject) => {
        const chunks = [];
        let total = 0;
        req.on('data', (c) => {
            total += c.length;
            if (total > 2 * 1024 * 1024) {
                reject(Object.assign(new Error('Body too large'), { status: 413 }));
                req.destroy();
                return;
            }
            chunks.push(c);
        });
        req.on('end', () => {
            if (!chunks.length) return resolve({});
            try { resolve(JSON.parse(Buffer.concat(chunks).toString('utf8'))); } catch { resolve({}); }
        });
        req.on('error', reject);
    });
}

function writeJson(res, status, obj) {
    const body = JSON.stringify(obj);
    res.writeHead(status, {
        'Content-Type': 'application/json; charset=utf-8',
        'Content-Length': Buffer.byteLength(body),
        'Cache-Control': 'no-store',
    });
    res.end(body);
}

const server = http.createServer(async (req, res) => {
    const parsedUrl = new URL(req.url || '/', `http://127.0.0.1:${PORT}`);
    const pathname = parsedUrl.pathname;

    if (req.method === 'GET' && pathname === '/health') {
        return writeJson(res, 200, {
            ok: true,
            active_rooms: rooms.size,
            total_listeners: Array.from(rooms.values()).reduce((sum, r) => sum + r.clients.size, 0),
        });
    }

    if (req.method === 'GET' && pathname === '/internal/host-page') {
        const secret = parsedUrl.searchParams.get('secret') || '';
        if (!timingEqual(secret, RELAY_SECRET)) {
            return writeJson(res, 403, { error: 'Forbidden' });
        }
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' });
        res.end(HOST_BRIDGE_HTML);
        return;
    }

    // All other HTTP endpoints require X-Webinar-Relay-Secret.
    const hdrSecret = req.headers['x-webinar-relay-secret'];
    if (!timingEqual(hdrSecret, RELAY_SECRET)) {
        return writeJson(res, 403, { error: 'Unauthorized relay control request.' });
    }

    if (req.method === 'GET' && pathname === '/internal/rooms') {
        const list = Array.from(rooms.values()).map((r) => ({
            room_key: r.roomKey,
            webinar_id: r.webinarId,
            is_dry_run: r.isDryRun,
            online_count: r.clients.size,
            live_status: r.liveStatus,
            host_session_id: r.hostSessionId,
            host_session_count: r.hostSessionCount,
            current_page: r.stage.currentPage,
            active_speaker: r.activeSpeaker ? r.activeSpeaker.name : null,
            hand_queue_size: r.handQueue.length,
            locked: r.locked,
        }));
        return writeJson(res, 200, { rooms: list });
    }

    const injectMatch = pathname.match(/^\/internal\/rooms\/([^/]+)\/inject-qa$/);
    if (req.method === 'POST' && injectMatch) {
        const roomKey = decodeURIComponent(injectMatch[1]);
        const room = rooms.get(roomKey);
        if (!room) {
            return writeJson(res, 404, { error: 'Aucune salle en direct active pour ce webinaire.' });
        }
        const body = await readJsonBody(req);
        const force = Boolean(body.force);
        if (!force && (room.activeSpeaker !== null || room.handQueue.length > 0)) {
            return writeJson(res, 409, {
                error: 'Une prise de parole orale (main levée) est prioritaire en ce moment.',
                code: 'hand_raise_priority',
            });
        }
        const qId = String(body.question_id || '');
        const author = String(body.author_name || 'un participant').trim();
        const question = String(body.question || '').trim();
        const answer = String(body.answer || '').trim();
        if (!question || !qId || !answer) {
            return writeJson(res, 422, { error: 'Question ou réponse manquante.' });
        }
        const sent = room.clients.size > 0 && !room.stage.concluded && room.answers.add(qId, author, answer);
        return writeJson(res, 200, { injected: sent, online_count: room.clients.size });
    }

    return writeJson(res, 404, { error: 'Not found' });
});

const wss = new WebSocketServer({ noServer: true, maxPayload: 1024 * 1024 });

server.on('upgrade', (req, socket, head) => {
    const parsedUrl = new URL(req.url || '/', `http://127.0.0.1:${PORT}`);
    const pathname = parsedUrl.pathname;

    // 1) Internal loopback WebSocket from headless Chromium host bridge.
    if (pathname === '/internal/host-ws') {
        const roomKey = parsedUrl.searchParams.get('room') || '';
        const secret = parsedUrl.searchParams.get('secret') || '';
        const room = rooms.get(roomKey);
        if (!room || !timingEqual(secret, RELAY_SECRET)) {
            socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
            socket.destroy();
            return;
        }
        wss.handleUpgrade(req, socket, head, (ws) => attachHostWs(room, ws));
        return;
    }

    // 2) Public/host attendee WebSocket proxied from Nginx (`/live-webinar/ws/{roomKey}?ticket=...`).
    const wsMatch = pathname.match(/^\/ws\/([a-zA-Z0-9:_-]+)$/);
    if (wsMatch) {
        const roomKey = wsMatch[1];
        const ticket = parsedUrl.searchParams.get('ticket') || '';
        const claims = verifyJoinTicket(ticket, roomKey);
        if (!claims) {
            socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n');
            socket.destroy();
            return;
        }
        if (!rooms.has(roomKey) && rooms.size >= MAX_ROOMS) {
            socket.write('HTTP/1.1 503 Service Unavailable\r\n\r\n');
            socket.destroy();
            return;
        }
        wss.handleUpgrade(req, socket, head, (ws) => attachClientWs(claims, ws));
        return;
    }

    socket.write('HTTP/1.1 404 Not Found\r\n\r\n');
    socket.destroy();
});

function attachHostWs(room, ws) {
    room.hostWs = ws;

    ws.on('message', async (data, isBinary) => {
        if (isBinary) {
            const buf = Buffer.isBuffer(data) ? data : Buffer.from(data);
            if (buf.length > 1 && buf[0] === 0x01) {
                // No stale AI speech over a human question (clean zero-overlap barge-in); its answer is heard.
                if (hostAudible(room.activeSpeaker, Date.now())) {
                    broadcastBinary(room, buf);
                }
            }
            return;
        }

        let msg;
        try { msg = JSON.parse(data.toString('utf8')); } catch { return; }

        if (msg.type === 'host_ready') {
            sendJson(ws, { type: 'start_rtc' });
        } else if (msg.type === 'sdp_offer' && typeof msg.sdp === 'string') {
            try {
                const resp = await callPlatform('POST', '/api/internal/webinar-relay/session', {
                    webinar_id: room.webinarId,
                    room_key: room.roomKey,
                    is_dry_run: room.isDryRun,
                    sdp: msg.sdp,
                }, 25_000);

                room.hostSessionId = String(resp.session_id || '');
                startVoiceMeter(room, resp.voice_id);
                room.hostSessionCount += 1;
                console.log(`[webinar-relay] single GPT-Live session #${room.hostSessionCount} opened (room=${room.roomKey}, session=${room.hostSessionId || 'n/a'}, listeners=${room.clients.size})`);
                if (resp.room_config) {
                    room.followPage = followDeck(resp.room_config.printed_pages || []);
                    room.guardrails = sanitizeGuardrails(resp.room_config.floor_guardrails);
                    room.roomMeta = {
                        agentName: String(resp.room_config.agent_name || 'Clara'),
                        webinarTitle: String(resp.room_config.webinar_title || ''),
                        deckPagesCount: Number(resp.room_config.deck_pages_count || 0),
                        hasDeck: Boolean(resp.room_config.has_deck),
                        hasLiveApp: Boolean(resp.room_config.has_live_app),
                    };
                    if (resp.room_config.initial_stage) {
                        room.stage.activeStage = resp.room_config.initial_stage;
                    }
                    if (resp.room_config.browser) {
                        room.stage.browser = resp.room_config.browser;
                    }
                }
                room.hostBooting = false;
                broadcastFloorState(room);
                sendJson(ws, { type: 'sdp_answer', sdp: resp.sdp });
            } catch (err) {
                room.hostBooting = false;
                room.liveStatus = 'error';
                room.liveError = String(err?.message || 'Impossible d’ouvrir la session GPT-Live.');
                console.error(`[webinar-relay] GPT-Live session failed (room=${room.roomKey}): ${room.liveError}`);
                if (err?.data?.room_config) {
                    room.guardrails = sanitizeGuardrails(err.data.room_config.floor_guardrails);
                }
                broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
                broadcastFloorState(room);
            }
        } else if (msg.type === 'dc_message' && typeof msg.data === 'string') {
            handleHostDcEvent(room, msg.data);
        } else if (msg.type === 'rtc_state' && (msg.state === 'failed' || msg.state === 'disconnected')) {
            scheduleHostReconnect(room, 'Liaison audio GPT-Live interrompue — reconnexion…');
        } else if (msg.type === 'host_error') {
            room.liveStatus = 'error';
            room.liveError = String(msg.message || 'Erreur du pont WebRTC.');
            broadcastJson(room, { type: 'room_status', live_status: 'error', live_error: room.liveError });
        }
    });

    ws.on('close', () => {
        if (room.hostWs === ws) {
            room.hostWs = null;
            room.voiceReady = false;
        }
    });
}

function attachClientWs(claims, ws) {
    let room = rooms.get(claims.roomKey);
    if (!room) {
        room = createRoom(claims.roomKey, claims.webinarId, claims.isDryRun);
        rooms.set(claims.roomKey, room);
        // Prime room config (guardrails + meta) immediately even before WebRTC connects.
        callPlatform('POST', '/api/internal/webinar-relay/room-config', {
            webinar_id: room.webinarId,
            room_key: room.roomKey,
            is_dry_run: room.isDryRun,
        }, 8_000).then((cfg) => {
            if (cfg?.floor_guardrails) {
                room.guardrails = sanitizeGuardrails(cfg.floor_guardrails);
            }
            if (cfg?.agent_name) room.roomMeta.agentName = String(cfg.agent_name);
            if (cfg?.webinar_title) room.roomMeta.webinarTitle = String(cfg.webinar_title);
            if (typeof cfg?.deck_pages_count === 'number') room.roomMeta.deckPagesCount = cfg.deck_pages_count;
            if (typeof cfg?.has_deck === 'boolean') room.roomMeta.hasDeck = cfg.has_deck;
            if (typeof cfg?.has_live_app === 'boolean') room.roomMeta.hasLiveApp = cfg.has_live_app;
            if (cfg?.initial_stage) room.stage.activeStage = cfg.initial_stage;
            broadcastFloorState(room);
        }).catch(() => {});
    }
    clearTimeout(room.emptyTimer);
    room.emptyTimer = null;

    const clientId = crypto.randomUUID();
    const client = {
        id: clientId,
        ws,
        participantId: claims.participantId,
        name: claims.name,
        firstName: claims.firstName,
        role: claims.role,
        joinedAt: Date.now(),
    };
    room.clients.set(clientId, client);

    sendRoomSnapshot(room, client);
    broadcastJson(room, { type: 'presence', online_count: room.clients.size }, clientId);

    // Boot the SINGLE shared GPT-Live session on first attendee join!
    if (!room.hostPage && !room.hostBooting) {
        ensureHostStarted(room);
    }

    ws.on('message', (data, isBinary) => {
        if (isBinary) {
            const buf = Buffer.isBuffer(data) ? data : Buffer.from(data);
            if (buf.length <= 1 || buf[0] !== 0x02) return;
            // STRICT SERVER-SIDE EXCLUSIVE AUDIO GATE: only the active speaker's frames pass.
            const sp = room.activeSpeaker;
            if (!sp || sp.clientId !== clientId) return;

            // Measure Int16 PCM RMS for silence watchdog & live speaker bars.
            const sampleCount = Math.floor((buf.length - 1) / 2);
            if (sampleCount > 0) {
                let sumSq = 0;
                for (let i = 0; i < sampleCount; i++) {
                    const s = buf.readInt16LE(1 + i * 2) / 32768;
                    sumSq += s * s;
                }
                const rms = Math.sqrt(sumSq / sampleCount);
                const now = Date.now();
                if (rms > 0.014) {
                    sp.hasSpoken = true;
                    sp.lastVoiceAt = now;
                }
                if (now - sp.levelSentAt >= 130) {
                    sp.levelSentAt = now;
                    broadcastJson(room, {
                        type: 'speaker_level',
                        participant_id: sp.participantId,
                        level: Math.min(1, Number((rms * 4.5).toFixed(3))),
                    });
                }
            }

            // Route active speaker PCM to the single OpenAI GPT-Live host session.
            if (room.hostWs && room.hostWs.readyState === WebSocket.OPEN) {
                try { room.hostWs.send(buf, { binary: true }); } catch {}
            }
            // Optionally broadcast active speaker voice to all other N-1 attendees so everyone hears the question!
            if (room.guardrails.broadcast_speaker_audio) {
                broadcastBinary(room, buf, clientId);
            }
            return;
        }

        let msg;
        try { msg = JSON.parse(data.toString('utf8')); } catch { return; }

        switch (msg.type) {
            case 'ping':
                sendJson(ws, { type: 'pong', ts: Date.now() });
                break;
            case 'hand_raise':
                handleRaiseHand(room, client);
                break;
            case 'hand_lower':
                room.handQueue = room.handQueue.filter((q) => q.participantId !== client.participantId);
                broadcastFloorState(room);
                break;
            case 'floor_release':
                if (room.activeSpeaker?.clientId === clientId) {
                    endActiveSpeaker(room, 'released');
                }
                break;
            case 'qa_notify_updated':
                // Let all clients refresh their shared Q&A list immediately without waiting for polling.
                broadcastJson(room, { type: 'qa_refresh' }, clientId);
                break;
            case 'host_approve_speaker': {
                if (client.role !== 'host') break;
                const pid = String(msg.participant_id || '');
                const idx = room.handQueue.findIndex((q) => q.participantId === pid);
                if (idx >= 0) {
                    if (room.activeSpeaker) {
                        endActiveSpeaker(room, 'host_cut');
                    }
                    const [entry] = room.handQueue.splice(idx, 1);
                    grantFloorToEntry(room, entry);
                }
                break;
            }
            case 'host_dismiss_hand': {
                if (client.role !== 'host') break;
                const pid = String(msg.participant_id || '');
                room.handQueue = room.handQueue.filter((q) => q.participantId !== pid);
                broadcastFloorState(room);
                break;
            }
            case 'host_cut_speaker': {
                if (client.role !== 'host') break;
                if (room.activeSpeaker) {
                    endActiveSpeaker(room, 'host_cut');
                }
                break;
            }
            case 'host_revoke_speaker': {
                if (client.role !== 'host') break;
                const pid = String(msg.participant_id || room.activeSpeaker?.participantId || '');
                if (!pid) break;
                const targetName = room.activeSpeaker?.participantId === pid
                    ? room.activeSpeaker.name
                    : (room.handQueue.find((q) => q.participantId === pid)?.name || 'Participant');
                revokeParticipant(room, pid, targetName, 'Accès micro bloqué par l’hôte pour cette session.', 'host_revoke');
                break;
            }
            case 'host_unrevoke_speaker': {
                if (client.role !== 'host') break;
                const pid = String(msg.participant_id || '');
                if (!pid) break;
                const st = getParticipantStats(room, pid);
                st.revoked = false;
                st.revokeReason = null;
                broadcastFloorState(room);
                break;
            }
            case 'host_toggle_lock': {
                if (client.role !== 'host') break;
                room.locked = typeof msg.locked === 'boolean' ? msg.locked : !room.locked;
                if (room.locked && room.activeSpeaker && room.activeSpeaker.role !== 'host') {
                    endActiveSpeaker(room, 'host_cut', 'L’hôte a verrouillé les micros.');
                }
                broadcastFloorState(room);
                break;
            }
            case 'host_set_phase': {
                if (client.role !== 'host') break;
                room.phase = msg.phase === 'qa' ? 'qa' : 'presentation';
                broadcastFloorState(room);
                if (room.phase === 'qa') {
                    sendDcToHost(room, {
                        type: 'session.commentary.append',
                        delegation_id: null,
                        content: '[Phase Q&A ouverte] L’hôte vient d’ouvrir la séance de questions-réponses en direct. Invite brièvement les participants à lever la main ou à voter pour leurs questions préférées.',
                    });
                    maybeGrantNextSpeaker(room);
                }
                break;
            }
            case 'host_nudge_slide': {
                if (client.role !== 'host') break;
                const page = Math.max(1, Math.min(60, Number(msg.page || 1)));
                applyStageCommand(room, { action: 'go_to_page', page, highlight_note: '' });
                sendDcToHost(room, {
                    type: 'session.commentary.append',
                    delegation_id: null,
                    content: `[Navigation hôte] L’hôte vient d’afficher la slide ${page}. Enchaîne directement sur le contenu de la slide ${page}.`,
                });
                break;
            }
            case 'host_reconnect_live': {
                if (client.role !== 'host') break;
                room.reconnectAttempts = 0;
                teardownHost(room).then(() => ensureHostStarted(room));
                break;
            }
            default:
        }
    });

    ws.on('close', () => {
        room.clients.delete(clientId);
        room.handQueue = room.handQueue.filter((q) => q.clientId !== clientId);
        if (room.activeSpeaker?.clientId === clientId) {
            endActiveSpeaker(room, 'disconnected');
        } else {
            broadcastFloorState(room);
        }
        broadcastJson(room, { type: 'presence', online_count: room.clients.size });
        if (room.clients.size === 0) {
            scheduleEmptyCleanup(room);
        }
    });
}

server.listen(PORT, '0.0.0.0', () => {
    console.log(`[webinar-relay] listening on :${PORT} (platform=${PLATFORM_URL}, maxRooms=${MAX_ROOMS})`);
});

process.on('SIGTERM', async () => {
    for (const key of Array.from(rooms.keys())) {
        await destroyRoom(key).catch(() => {});
    }
    try { await sharedBrowser?.close(); } catch {}
    server.close(() => process.exit(0));
});
