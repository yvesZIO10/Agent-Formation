/**
 * The voice in direct with Gemini Live (the founder, 06/12): a WebSocket opened with the one-use token the platform
 * made, the microphone sent as 16 kHz PCM, the answer played as 24 kHz PCM. No WebRTC: the browser does the audio.
 * The caller gets events: transcripts, tool calls, interruptions, the end of a turn, and the handle to resume with.
 */

// A worklet that turns the microphone into 16 kHz 16-bit PCM, in chunks of 100 ms: a file of its own, never inlined,
// since the security policy refuses a module from a blob: or data: address.
import captureWorklet from './capture-worklet.js?url&no-inline';
import { heldNotes } from './held-notes';

const toBase64 = (buffer) => {
    const bytes = new Uint8Array(buffer);
    let text = '';
    for (let i = 0; i < bytes.length; i += 0x8000) text += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    return btoa(text);
};

const fromBase64 = (data) => {
    const text = atob(data);
    const bytes = new Uint8Array(text.length);
    for (let i = 0; i < text.length; i++) bytes[i] = text.charCodeAt(i);
    return bytes.buffer;
};

/**
 * @param {{socket:string, token:string, model:string, handle?:string|null, mic:MediaStream, context:AudioContext, onEvent:(type:string, data?:any)=>void}} options
 */
export async function openGoogleLive({
    socket,
    token,
    model = null,
    handshake = null,
    handle = null,
    protocol = null,
    instructions = null,
    voiceOverride = null,
    mic,
    context,
    onEvent,
}) {
    const isConvAi = protocol === 'convai';
    const playing = new Set();
    let playAt = 0;
    let closed = false;
    let convAiOutputRate = 16000;

    // What is said goes through an analyser, for the bars of the console.
    const output = context.createGain();
    output.gain.value = 1;
    const analyser = context.createAnalyser();
    analyser.fftSize = 512;
    output.connect(analyser);
    analyser.connect(context.destination);

    await context.audioWorklet.addModule(captureWorklet);
    // Only now: from here to its handlers nothing waits, so the opening of the line is never missed.
    const ws = new WebSocket(isConvAi ? socket : `${socket}?access_token=${encodeURIComponent(token)}`);
    const source = context.createMediaStreamSource(mic);
    const capture = new AudioWorkletNode(context, 'google-capture');
    source.connect(capture);
    let ready = false;
    capture.port.onmessage = (e) => {
        if (ws.readyState === WebSocket.OPEN && ready) {
            if (isConvAi) {
                ws.send(JSON.stringify({ user_audio_chunk: toBase64(e.data) }));
            } else {
                ws.send(JSON.stringify({ realtimeInput: { audio: { mimeType: 'audio/pcm;rate=16000', data: toBase64(e.data) } } }));
            }
        }
    };

    const play = (data, mimeType) => {
        try {
            if (context.state === 'suspended') {
                context.resume().catch(() => {});
            }
            const raw = fromBase64(data);
            const usable = raw.byteLength - (raw.byteLength % 2);
            if (usable <= 0) return;
            const rate = Number(/rate=(\d+)/.exec(mimeType || '')?.[1]) || 24000;
            const pcm = new Int16Array(raw, 0, usable / 2);
            const buffer = context.createBuffer(1, pcm.length, rate);
            const channel = buffer.getChannelData(0);
            for (let i = 0; i < pcm.length; i++) channel[i] = pcm[i] / 0x8000;
            const node = context.createBufferSource();
            node.buffer = buffer;
            node.connect(output);
            const now = context.currentTime;
            if (playAt < now || playAt - now > 6) {
                playAt = now + 0.03;
            }
            node.start(playAt);
            playAt += buffer.duration;
            playing.add(node);
            node.onended = () => playing.delete(node);
        } catch {
            // Keep WebSocket alive if a single audio chunk is malformed.
        }
    };
    // Interrupted by the creator: what was going to be said is dropped.
    const silence = () => {
        playing.forEach((node) => { try { node.stop(); } catch { /* already over */ } });
        playing.clear();
        playAt = context.currentTime;
    };

    ws.onopen = () => {
        if (isConvAi) {
            const override = {};
            if (instructions) {
                override.agent = { prompt: { prompt: instructions } };
            }
            if (voiceOverride) {
                override.tts = { voice_id: voiceOverride };
            }
            ws.send(JSON.stringify({
                type: 'conversation_initiation_client_data',
                ...(Object.keys(override).length ? { conversation_config_override: override } : {}),
            }));
            ready = true;
            onEvent('ready');
            return;
        }
        // The setup is the one locked in the token; the handle, if any, resumes the conversation where it was.
        const targetModel = handshake ? atob(handshake) : (model ? `models/${model}` : '');
        ws.send(JSON.stringify({ setup: { model: targetModel, ...(handle ? { sessionResumption: { handle } } : {}) } }));
    };
    ws.onmessage = async (event) => {
        const raw = typeof event.data === 'string' ? event.data : await event.data.text();
        let m;
        try { m = JSON.parse(raw); } catch { return; }
        if (isConvAi) {
            if (m.type === 'conversation_initiation_metadata') {
                const fmt = m.conversation_initiation_metadata_event?.agent_output_audio_format || '';
                const parsedRate = Number(/pcm_(\d+)/.exec(fmt)?.[1]);
                if (parsedRate > 0) convAiOutputRate = parsedRate;
                return;
            }
            if (m.type === 'ping') {
                if (ws.readyState === WebSocket.OPEN) {
                    ws.send(JSON.stringify({ type: 'pong', event_id: m.ping_event?.event_id }));
                }
                return;
            }
            if (m.type === 'audio' && m.audio_event?.audio_base_64) {
                play(m.audio_event.audio_base_64, `audio/pcm;rate=${convAiOutputRate}`);
                onEvent('speaking');
                return;
            }
            if (m.type === 'interruption') {
                silence();
                onEvent('interrupted');
                return;
            }
            if (m.type === 'user_transcript' && m.user_transcription_event?.user_transcript) {
                onEvent('heard', m.user_transcription_event.user_transcript);
                return;
            }
            if (m.type === 'agent_response' && m.agent_response_event?.agent_response) {
                onEvent('said', m.agent_response_event.agent_response);
                onEvent('turn');
                return;
            }
            if (m.type === 'client_tool_call' && m.client_tool_call) {
                const c = m.client_tool_call;
                onEvent('tools', [{ id: c.tool_call_id, name: c.tool_name, args: c.parameters || {} }]);
            }
            return;
        }
        if (m.setupComplete) {
            ready = true;
            onEvent('ready');
        }
        const content = m.serverContent;
        if (content) {
            if (content.interrupted) {
                silence();
                notes.interrupted();
                onEvent('interrupted');
            }
            for (const part of content.modelTurn?.parts || []) {
                if (part.inlineData?.data) {
                    play(part.inlineData.data, part.inlineData.mimeType);
                    notes.speaks();
                    onEvent('speaking');
                }
            }
            if (content.inputTranscription?.text) {
                notes.speaks();
                onEvent('heard', content.inputTranscription.text);
            }
            if (content.outputTranscription?.text) onEvent('said', content.outputTranscription.text);
            if (content.turnComplete) {
                // Still thinking: more of its answer may follow.
                if (content.interactionStatus !== 'IN_PROGRESS') notes.ends();
                onEvent('turn');
            }
        }
        if (m.toolCall?.functionCalls?.length) {
            notes.quiet();
            onEvent('tools', m.toolCall.functionCalls);
        }
        if (m.toolCallCancellation?.ids?.length) onEvent('cancelled', m.toolCallCancellation.ids);
        if (m.sessionResumptionUpdate?.resumable && m.sessionResumptionUpdate.newHandle) onEvent('handle', m.sessionResumptionUpdate.newHandle);
        if (m.goAway) onEvent('away', m.goAway.timeLeft);
        if (m.usageMetadata) onEvent('usage', m.usageMetadata);
    };
    ws.onclose = (event) => {
        if (!closed) onEvent('closed', event.reason || String(event.code));
    };
    ws.onerror = () => onEvent('error');

    const send = (message) => {
        if (ws.readyState !== WebSocket.OPEN) return false;
        ws.send(JSON.stringify(message));
        return true;
    };
    const notes = heldNotes((said) => send({ clientContent: {
        turns: [{ role: 'user', parts: said.map(({ text }) => ({ text })) }],
        turnComplete: said.some(({ answered }) => answered),
    } }));

    return {
        analyser,
        /** A note for the model: silent (the screen changed, a tool still runs), or answered (a card clicked), at once when it was typed. */
        note: (text, answered = false, typed = false) => (isConvAi
            ? send({ type: answered ? 'user_message' : 'contextual_update', text })
            : notes.note(text, answered, typed)),
        /** What a tool gave back. */
        answer: (id, name, output) => {
            if (isConvAi) {
                const result = typeof output === 'string' ? output : JSON.stringify(output);
                return send({ type: 'client_tool_result', tool_call_id: id, result, is_error: false });
            }
            let response;
            try { response = typeof output === 'string' ? JSON.parse(output) : output; } catch { response = { output }; }
            if (!response || typeof response !== 'object' || Array.isArray(response)) response = { output: response };
            notes.speaks(); // It answers with it.
            return send({ toolResponse: { functionResponses: [{ id, name, response }] } });
        },
        close: () => {
            closed = true;
            notes.stop();
            silence();
            try { capture.port.onmessage = null; source.disconnect(); capture.disconnect(); } catch { /* gone */ }
            try { ws.close(); } catch { /* gone */ }
        },
    };
}
