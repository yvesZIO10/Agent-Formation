/**
 * 1-to-N Shared GPT-Live Webinar WebSocket Client + Web Audio Playback / Priority Mic Capture.
 *
 * Protocol:
 * - Binary frame `[0x01, ...Int16LE 24kHz mono PCM]` -> AI host voice (downstream)
 * - Binary frame `[0x02, ...Int16LE 24kHz mono PCM]` -> Active raised-hand speaker voice (upstream & downstream)
 * - JSON text frames -> room snapshots, synchronized stage commands, live transcripts,
 *   priority Raise-Hand floor control, guardrails notices, and host moderation events.
 */

const TARGET_RATE = 24000;
const CHUNK_SAMPLES = 480; // 20ms @ 24kHz

function resampleTo24kInt16(floatSamples, inputRate) {
    if (!floatSamples || floatSamples.length === 0) return new Int16Array(0);
    if (inputRate === TARGET_RATE) {
        const out = new Int16Array(floatSamples.length);
        for (let i = 0; i < floatSamples.length; i++) {
            const s = Math.max(-1, Math.min(1, floatSamples[i]));
            out[i] = s < 0 ? s * 0x8000 : s * 0x7fff;
        }
        return out;
    }
    const ratio = inputRate / TARGET_RATE;
    const outLen = Math.max(1, Math.floor(floatSamples.length / ratio));
    const out = new Int16Array(outLen);
    for (let i = 0; i < outLen; i++) {
        const srcPos = i * ratio;
        const idx = Math.floor(srcPos);
        const frac = srcPos - idx;
        const s0 = floatSamples[idx] ?? 0;
        const s1 = floatSamples[idx + 1] ?? s0;
        const s = Math.max(-1, Math.min(1, s0 + (s1 - s0) * frac));
        out[i] = s < 0 ? s * 0x8000 : s * 0x7fff;
    }
    return out;
}

export class WebinarRelayClient {
    constructor(wsPath, handlers = {}) {
        this.wsPath = wsPath;
        this.handlers = handlers;
        this.ws = null;
        this.disposed = false;
        this.reconnectAttempts = 0;
        this.reconnectTimer = null;
        this.pingTimer = null;

        // Web Audio playback state
        this.audioCtx = null;
        this.gainNode = null;
        this.analyser = null;
        this.audioEnabled = true;
        this.audioBlocked = false;
        this.nextPlayTime = 0;

        // Mic capture state (ONLY active when server grants floor)
        this.micStream = null;
        this.micSource = null;
        this.micProcessor = null;
        this.micGain = null;
        this.micActive = false;
        this.micPending = [];
    }

    ensureAudioContext() {
        if (this.audioCtx) return this.audioCtx;
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return null;
        try {
            const ctx = new AudioCtx();
            const gain = ctx.createGain();
            gain.gain.value = this.audioEnabled ? 1 : 0;
            const analyser = ctx.createAnalyser();
            analyser.fftSize = 256;
            gain.connect(analyser);
            analyser.connect(ctx.destination);
            this.audioCtx = ctx;
            this.gainNode = gain;
            this.analyser = analyser;

            if (ctx.state === 'suspended') {
                ctx.resume().then(() => {
                    this.setAudioBlocked(ctx.state === 'suspended');
                }).catch(() => {
                    this.setAudioBlocked(true);
                });
            }
            return ctx;
        } catch {
            return null;
        }
    }

    setAudioBlocked(blocked) {
        if (this.audioBlocked !== blocked) {
            this.audioBlocked = blocked;
            this.handlers.onAudioBlocked?.(blocked);
        }
    }

    async unlockAudio() {
        const ctx = this.ensureAudioContext();
        if (!ctx) return false;
        try {
            if (ctx.state === 'suspended') {
                await ctx.resume();
            }
            const ok = ctx.state === 'running';
            this.setAudioBlocked(!ok);
            return ok;
        } catch {
            this.setAudioBlocked(true);
            return false;
        }
    }

    setAudioEnabled(enabled) {
        this.audioEnabled = Boolean(enabled);
        if (this.gainNode && this.audioCtx) {
            this.gainNode.gain.setValueAtTime(this.audioEnabled ? 1 : 0, this.audioCtx.currentTime);
        }
    }

    getVoiceLevels(speakerLevel = 0) {
        if (!this.analyser || !this.audioEnabled) {
            return { user: speakerLevel, assistant: 0 };
        }
        const buf = new Uint8Array(this.analyser.fftSize);
        this.analyser.getByteTimeDomainData(buf);
        let sum = 0;
        for (let i = 0; i < buf.length; i++) {
            const v = (buf[i] - 128) / 128;
            sum += v * v;
        }
        const assistant = Math.min(1, Math.sqrt(sum / buf.length) * 4.5);
        return { user: speakerLevel, assistant };
    }

    getLevels(bars = 16) {
        if (!this.analyser || !this.audioEnabled) {
            return new Array(bars).fill(0.06);
        }
        const data = new Uint8Array(this.analyser.frequencyBinCount);
        this.analyser.getByteFrequencyData(data);
        const step = Math.max(1, Math.floor(data.length / bars));
        const levels = [];
        for (let i = 0; i < bars; i++) {
            let sum = 0;
            for (let j = 0; j < step; j++) {
                sum += data[i * step + j] || 0;
            }
            levels.push(Math.max(0.06, Math.min(1, (sum / step) / 180)));
        }
        return levels;
    }

    playPcmChunk(arrayBuffer) {
        if (this.disposed || !this.audioEnabled) return;
        const byteLen = arrayBuffer.byteLength - 1;
        if (byteLen < 2) return;

        const ctx = this.ensureAudioContext();
        if (!ctx || !this.gainNode) return;
        if (ctx.state === 'suspended') {
            this.setAudioBlocked(true);
            return;
        }
        this.setAudioBlocked(false);

        const sampleCount = Math.floor(byteLen / 2);
        const view = new DataView(arrayBuffer, 1, sampleCount * 2);
        const audioBuf = ctx.createBuffer(1, sampleCount, TARGET_RATE);
        const ch = audioBuf.getChannelData(0);
        for (let i = 0; i < sampleCount; i++) {
            ch[i] = view.getInt16(i * 2, true) / 32768;
        }

        const now = ctx.currentTime;
        // Maintain a smooth ~70ms jitter cushion; snap back if drift exceeds 380ms.
        if (this.nextPlayTime < now + 0.01 || this.nextPlayTime > now + 0.38) {
            this.nextPlayTime = now + 0.07;
        }
        const src = ctx.createBufferSource();
        src.buffer = audioBuf;
        src.connect(this.gainNode);
        src.start(this.nextPlayTime);
        this.nextPlayTime += audioBuf.duration;
    }

    async startMic() {
        if (this.micActive || this.disposed) return true;
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error('Microphone indisponible dans ce navigateur.');
        }

        const ctx = this.ensureAudioContext();
        if (ctx && ctx.state === 'suspended') {
            await ctx.resume().catch(() => {});
        }
        const stream = await navigator.mediaDevices.getUserMedia({
            audio: {
                echoCancellation: true,
                noiseSuppression: true,
                autoGainControl: true,
                channelCount: 1,
            },
        });
        if (this.disposed) {
            stream.getTracks().forEach((t) => t.stop());
            return false;
        }

        this.micStream = stream;
        this.micActive = true;
        this.micPending = [];

        if (ctx) {
            const source = ctx.createMediaStreamSource(stream);
            const proc = ctx.createScriptProcessor(2048, 1, 1);
            const silent = ctx.createGain();
            silent.gain.value = 0;

            proc.onaudioprocess = (ev) => {
                if (!this.micActive || !this.ws || this.ws.readyState !== WebSocket.OPEN) return;
                const input = ev.inputBuffer.getChannelData(0);
                const int16 = resampleTo24kInt16(input, ctx.sampleRate);
                for (let i = 0; i < int16.length; i++) {
                    this.micPending.push(int16[i]);
                }
                while (this.micPending.length >= CHUNK_SAMPLES) {
                    const chunk = this.micPending.splice(0, CHUNK_SAMPLES);
                    const buf = new ArrayBuffer(1 + CHUNK_SAMPLES * 2);
                    const u8 = new Uint8Array(buf);
                    u8[0] = 0x02; // opcode 0x02 = active speaker mic audio
                    const dv = new DataView(buf, 1);
                    for (let j = 0; j < CHUNK_SAMPLES; j++) {
                        dv.setInt16(j * 2, chunk[j], true);
                    }
                    try { this.ws.send(buf); } catch {}
                }
            };

            source.connect(proc);
            proc.connect(silent);
            silent.connect(ctx.destination);
            this.micSource = source;
            this.micProcessor = proc;
            this.micGain = silent;
        }
        return true;
    }

    stopMic() {
        this.micActive = false;
        this.micPending = [];
        try { this.micProcessor?.disconnect(); } catch {}
        try { this.micSource?.disconnect(); } catch {}
        try { this.micGain?.disconnect(); } catch {}
        this.micProcessor = null;
        this.micSource = null;
        this.micGain = null;
        if (this.micStream) {
            this.micStream.getTracks().forEach((t) => {
                try { t.stop(); } catch {}
            });
            this.micStream = null;
        }
    }

    connect() {
        if (this.disposed) return;
        const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
        const url = `${proto}//${window.location.host}${this.wsPath}`;

        this.handlers.onConnectionState?.('connecting');
        const ws = new WebSocket(url);
        ws.binaryType = 'arraybuffer';
        this.ws = ws;

        ws.onopen = () => {
            if (this.disposed || this.ws !== ws) return;
            this.reconnectAttempts = 0;
            this.handlers.onConnectionState?.('connected');
            clearInterval(this.pingTimer);
            this.pingTimer = setInterval(() => this.send({ type: 'ping' }), 25_000);
        };

        ws.onmessage = (ev) => {
            if (this.disposed || this.ws !== ws) return;
            if (ev.data instanceof ArrayBuffer) {
                const view = new Uint8Array(ev.data);
                if (view.byteLength > 1 && (view[0] === 0x01 || view[0] === 0x02)) {
                    this.playPcmChunk(ev.data);
                }
                return;
            }
            let msg;
            try { msg = JSON.parse(String(ev.data || '{}')); } catch { return; }
            this.handleMessage(msg);
        };

        ws.onclose = () => {
            clearInterval(this.pingTimer);
            this.stopMic();
            if (this.disposed || this.ws !== ws) return;
            if (this.reconnectAttempts < 5) {
                this.reconnectAttempts += 1;
                this.handlers.onConnectionState?.('reconnecting');
                this.reconnectTimer = setTimeout(() => this.connect(), Math.min(6000, 1000 * this.reconnectAttempts));
            } else {
                this.handlers.onConnectionState?.('disconnected');
            }
        };

        ws.onerror = () => {
            // onclose will handle reconnect cleanly.
        };
    }

    handleMessage(msg) {
        switch (msg.type) {
            case 'room_snapshot':
                this.handlers.onSnapshot?.(msg);
                break;
            case 'presence':
                this.handlers.onPresence?.(msg.online_count);
                break;
            case 'room_status':
                this.handlers.onRoomStatus?.(msg);
                break;
            case 'stage_command':
                this.handlers.onStageCommand?.(msg.command, msg.stage);
                break;
            case 'transcript_delta':
                this.handlers.onTranscriptDelta?.(msg);
                break;
            case 'transcript_turn':
                this.handlers.onTranscriptTurn?.(msg.turn);
                break;
            case 'transcript_clear':
                this.handlers.onTranscriptClear?.(msg.role);
                break;
            case 'floor_state':
                this.handlers.onFloorState?.(msg.floor, msg.online_count);
                break;
            case 'floor_granted':
                this.handlers.onFloorGranted?.(msg);
                break;
            case 'floor_ended':
                this.stopMic();
                this.handlers.onFloorEnded?.(msg);
                break;
            case 'floor_revoked':
                this.stopMic();
                this.handlers.onFloorRevoked?.(msg);
                break;
            case 'guardrail_notice':
                this.handlers.onGuardrailNotice?.(msg);
                break;
            case 'moderation_event':
                this.handlers.onModerationEvent?.(msg);
                break;
            case 'speaker_level':
                this.handlers.onSpeakerLevel?.(msg);
                break;
            case 'qa_answering_live':
                this.handlers.onQaAnsweringLive?.(msg);
                break;
            case 'qa_refresh':
                this.handlers.onQaRefresh?.();
                break;
            default:
        }
    }

    send(obj) {
        if (this.ws && this.ws.readyState === WebSocket.OPEN) {
            try { this.ws.send(JSON.stringify(obj)); } catch {}
        }
    }

    raiseHand() { this.send({ type: 'hand_raise' }); }
    lowerHand() { this.send({ type: 'hand_lower' }); }
    releaseFloor() {
        this.stopMic();
        this.send({ type: 'floor_release' });
    }
    notifyQaUpdated() { this.send({ type: 'qa_notify_updated' }); }

    // Host moderation controls (strictly verified on server via signed role='host' ticket)
    approveSpeaker(participantId) { this.send({ type: 'host_approve_speaker', participant_id: participantId }); }
    dismissHand(participantId) { this.send({ type: 'host_dismiss_hand', participant_id: participantId }); }
    cutSpeaker() { this.send({ type: 'host_cut_speaker' }); }
    revokeSpeaker(participantId) { this.send({ type: 'host_revoke_speaker', participant_id: participantId }); }
    unrevokeSpeaker(participantId) { this.send({ type: 'host_unrevoke_speaker', participant_id: participantId }); }
    toggleLock(locked) { this.send({ type: 'host_toggle_lock', locked }); }
    setPhase(phase) { this.send({ type: 'host_set_phase', phase }); }
    nudgeSlide(page) { this.send({ type: 'host_nudge_slide', page }); }
    reconnectLive() { this.send({ type: 'host_reconnect_live' }); }

    disconnect() {
        this.disposed = true;
        clearTimeout(this.reconnectTimer);
        clearInterval(this.pingTimer);
        this.stopMic();
        try { this.ws?.close(1000, 'Leaving room'); } catch {}
        this.ws = null;
        try { this.audioCtx?.close(); } catch {}
        this.audioCtx = null;
        this.gainNode = null;
        this.analyser = null;
    }
}
