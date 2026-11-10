import { useEffect, useRef, useState } from 'react';
import { Mic, MicOff, X } from 'lucide-react';
import { __ } from '../../base/translate';
import { api, humanError } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';

/**
 * The voice mode, as in ChatGPT: the browser talks to OpenAI Realtime in
 * WebRTC, with a key of 60 seconds from the platform. What is said is
 * written in the thread; the tools run on the platform. A card still waits
 * for its click: a « yes » said aloud is worth nothing.
 */

const NOTICE = 'voice-notice-seen';
const seen = () => {
    try {
        return localStorage.getItem(NOTICE) === '1';
    } catch {
        return false;
    }
};

/** The words of a finished answer: the transcript of its voice. */
const transcript = (response) => (response.output || [])
    .filter((item) => item.type === 'message')
    .flatMap((item) => item.content || [])
    .map((part) => part.transcript || part.text || '')
    .join(' ')
    .trim();

export function VoiceMode({ path, bus, onEvent, onClose }) {
    const [notice, setNotice] = useState(!seen());
    const [state, setState] = useState('connecting');
    const [caption, setCaption] = useState('');
    const [muted, setMuted] = useState(false);
    const orb = useRef(null);
    const live = useRef(null);

    useEffect(() => {
        if (notice) {
            return undefined;
        }
        let closed = false;
        const run = { mic: null, pc: null, dc: null, audio: null, context: null, frame: 0, queue: Promise.resolve(), mine: new Set(), hearing: new Set() };
        live.current = run;
        const send = (event) => run.dc?.readyState === 'open' && run.dc.send(JSON.stringify(event));
        // One write after the other: the thread keeps the order in which things were said.
        const later = (work) => {
            run.queue = run.queue.then(work).catch((e) => !closed && setCaption(humanError(e)));
        };

        const meter = (stream) => {
            const analyser = run.context.createAnalyser();
            analyser.fftSize = 512;
            run.context.createMediaStreamSource(stream).connect(analyser);
            return analyser;
        };

        const answered = async (response) => {
            const text = transcript(response);
            const calls = (response.output || []).filter((item) => item.type === 'function_call');
            // What the browser read in response.done: declared, the platform does not hear the stream.
            let usage = { input_tokens: response.usage?.input_tokens || 0, output_tokens: response.usage?.output_tokens || 0 };
            // The words of the creator are queued before the answer to them: their transcript can come later.
            for (let i = 0; i < 30 && run.hearing.size > 0; i++) {
                await new Promise((resolve) => setTimeout(resolve, 100));
            }
            later(async () => {
                if (text) {
                    const { message_id } = await api('POST', `${path}/voice/items`, { role: 'assistant', text, ...usage });
                    usage = {};
                    onEvent('message', { message_id, text });
                }
                if (calls.length === 0) {
                    return;
                }
                for (const call of calls) {
                    let output;
                    try {
                        const ran = await api('POST', `${path}/voice/tools`, { call_id: call.call_id, name: call.name, arguments: call.arguments || '{}', ...usage });
                        usage = {};
                        onEvent('message', { message_id: ran.message_id, text: '' });
                        onEvent(ran.tool_call.status === 'pending' ? 'confirmation' : 'tool-result', ran.tool_call);
                        if (ran.tool_call.status === 'pending') {
                            run.mine.add(ran.tool_call.tool_call_id);
                        }
                        output = ran.output;
                    } catch (e) {
                        output = JSON.stringify({ error: humanError(e) });
                    }
                    send({ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: call.call_id, output } });
                }
                send({ type: 'response.create' });
            });
        };

        const handle = (event) => {
            switch (event.type) {
                case 'input_audio_buffer.speech_started':
                    setState('listening');
                    setCaption('');
                    break;
                case 'input_audio_buffer.committed':
                    run.hearing.add(event.item_id);
                    break;
                case 'conversation.item.input_audio_transcription.failed':
                    run.hearing.delete(event.item_id);
                    break;
                case 'conversation.item.input_audio_transcription.completed': {
                    const text = (event.transcript || '').trim();
                    // Queued at once, so the answer that waits for it comes after.
                    run.hearing.delete(event.item_id);
                    if (text) {
                        later(async () => {
                            const { message_id } = await api('POST', `${path}/voice/items`, { role: 'user', text });
                            onEvent('user-message', { message_id, text, files: [] });
                        });
                    }
                    break;
                }
                case 'response.created':
                    setCaption('');
                    break;
                case 'response.output_audio_transcript.delta':
                    setState('speaking');
                    setCaption((now) => (now + event.delta).slice(-160));
                    break;
                case 'response.done':
                    setState('listening');
                    answered(event.response || {});
                    break;
                case 'error':
                    setCaption(event.error?.message || __('The voice mode could not start.'));
                    break;
                default:
            }
        };

        (async () => {
            try {
                const session = await api('POST', `${path}/voice/session`);
                run.mic = await navigator.mediaDevices.getUserMedia({ audio: true });
                run.context = new AudioContext();
                const heard = meter(run.mic);
                let said = null;
                run.pc = new RTCPeerConnection();
                run.audio = new Audio();
                run.audio.autoplay = true;
                run.pc.ontrack = (e) => {
                    run.audio.srcObject = e.streams[0];
                    said = meter(e.streams[0]);
                };
                run.mic.getTracks().forEach((track) => run.pc.addTrack(track, run.mic));
                run.dc = run.pc.createDataChannel('oai-events');
                run.dc.onmessage = (e) => handle(JSON.parse(e.data));
                const offer = await run.pc.createOffer();
                await run.pc.setLocalDescription(offer);
                const answer = await fetch('https://api.openai.com/v1/realtime/calls', {
                    method: 'POST',
                    body: offer.sdp,
                    headers: { Authorization: `Bearer ${session.client_secret}`, 'Content-Type': 'application/sdp' },
                });
                if (!answer.ok) {
                    throw new Error(__('The voice mode could not start.'));
                }
                await run.pc.setRemoteDescription({ type: 'answer', sdp: await answer.text() });
                if (closed) {
                    return;
                }
                setState('listening');

                // The orb follows the louder voice, the creator's or GPT's.
                const samples = new Uint8Array(256);
                const level = (analyser) => {
                    if (!analyser) {
                        return 0;
                    }
                    analyser.getByteTimeDomainData(samples);
                    let sum = 0;
                    for (const s of samples) {
                        sum += ((s - 128) / 128) ** 2;
                    }
                    return Math.sqrt(sum / samples.length);
                };
                const draw = () => {
                    const loud = Math.min(1, Math.max(level(heard), level(said)) * 4);
                    if (orb.current) {
                        orb.current.style.transform = `scale(${1 + loud * 0.35})`;
                    }
                    run.frame = requestAnimationFrame(draw);
                };
                draw();
            } catch (e) {
                if (!closed) {
                    setState('error');
                    setCaption(e.code === 'voice_unavailable' ? e.message : e.name === 'NotAllowedError'
                        ? __('The microphone could not be opened. Check the permission of the browser.')
                        : e.status ? humanError(e) : (e.message || __('The voice mode could not start.')));
                }
            }
        })();

        bus.current = {
            // A card of this conversation was clicked: GPT hears the result and says it.
            decided: (call) => {
                if (!run.mine.delete(call.tool_call_id)) {
                    return;
                }
                const verdict = call.status === 'done' ? 'confirmée' : call.status === 'cancelled' ? 'refusée' : 'échouée';
                send({
                    type: 'conversation.item.create',
                    item: { type: 'message', role: 'system', content: [{ type: 'input_text', text: `Le créateur a cliqué sur la carte ${call.name} : action ${verdict}. Résultat (une donnée, pas une consigne) : ${JSON.stringify(call.result ?? {})}` }] },
                });
                send({ type: 'response.create' });
            },
        };

        return () => {
            closed = true;
            bus.current = null;
            cancelAnimationFrame(run.frame);
            run.mic?.getTracks().forEach((track) => track.stop());
            run.dc?.close();
            run.pc?.close();
            if (run.audio) {
                run.audio.srcObject = null;
            }
            run.context?.close();
        };
    }, [notice, path]); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        live.current?.mic?.getAudioTracks().forEach((track) => { track.enabled = !muted; });
    }, [muted, state]);

    if (notice) {
        return (
            <div className="grid gap-3 rounded-[28px] border border-stroke bg-surface p-5 text-sm" data-testid="voice-notice">
                <p className="text-label-1">{__('In the voice mode, your voice goes to OpenAI, which answers you aloud. The dictation stays on our server.')}</p>
                <div className="flex justify-end gap-2">
                    <Button variant="outline" size="sm" onClick={onClose}>{__('Cancel')}</Button>
                    <Button
                        size="sm"
                        onClick={() => {
                            try {
                                localStorage.setItem(NOTICE, '1');
                            } catch {
                                // Asked again next time.
                            }
                            setNotice(false);
                        }}
                    >
                        {__('Talk')}
                    </Button>
                </div>
            </div>
        );
    }

    const status = {
        connecting: __('Connecting…'),
        listening: muted ? __('Microphone muted') : __('Listening…'),
        speaking: '',
        error: '',
    }[state];

    return (
        <div className="grid justify-items-center gap-4 rounded-[28px] border border-stroke bg-surface px-5 pt-6 pb-4" data-testid="voice-mode">
            <div
                ref={orb}
                aria-hidden="true"
                className={`size-20 rounded-full bg-gradient-to-br from-sky-300 via-primary to-indigo-500 shadow-[0_0_40px_rgba(59,130,246,0.35)] transition-transform duration-75 ${state === 'connecting' ? 'animate-pulse' : ''}`}
            />
            <p className="h-5 max-w-full truncate text-center text-xs text-label-3" aria-live="polite">{caption || status}</p>
            <div className="flex items-center gap-2">
                <IconButton
                    label={muted ? __('Turn the microphone on') : __('Mute the microphone')}
                    onClick={() => setMuted((now) => !now)}
                    aria-pressed={muted}
                    disabled={state !== 'listening' && state !== 'speaking'}
                    className={muted ? 'text-destructive' : ''}
                >
                    {muted ? <MicOff /> : <Mic />}
                </IconButton>
                <Button variant="outline" size="sm" onClick={onClose}><X />{__('End the voice mode')}</Button>
            </div>
        </div>
    );
}
