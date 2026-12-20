// The microphone, downsampled to 16 kHz PCM for the live voice. Its own file, served by the site itself: the security
// policy refuses a module made on the fly from a blob: address.
class Capture extends AudioWorkletProcessor {
    constructor() { super(); this.ratio = sampleRate / 16000; this.acc = 0; this.out = []; }
    process(inputs) {
        const ch = inputs[0] && inputs[0][0];
        if (ch) {
            for (let i = 0; i < ch.length; i++) {
                this.acc += 1;
                if (this.acc >= this.ratio) { this.acc -= this.ratio; this.out.push(Math.max(-1, Math.min(1, ch[i]))); }
            }
            if (this.out.length >= 1600) {
                const pcm = new Int16Array(this.out.length);
                for (let i = 0; i < this.out.length; i++) pcm[i] = this.out[i] * 0x7fff;
                this.port.postMessage(pcm.buffer, [pcm.buffer]);
                this.out = [];
            }
        }
        return true;
    }
}
registerProcessor('google-capture', Capture);
