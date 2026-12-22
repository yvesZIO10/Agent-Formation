// node atlas-rgb.mjs film.webm '#2563eb' '#0f172a' '#ea580c' '#f8fafc'
// Count the pixels of the delivered file independently of the film studio and of the browser player.
import { spawn, execFileSync } from 'node:child_process';
import { once } from 'node:events';
import assert from 'node:assert/strict';
const [file, ...palette] = process.argv.slice(2);
assert.ok(file && palette.length && palette.every(color => /^#[0-9a-f]{6}$/i.test(color)));
const targets = palette.map(c => parseInt(c.slice(1), 16));
const probe = JSON.parse(execFileSync('ffprobe', ['-v','error','-show_entries',
    'stream=width,height,codec_type,codec_name,pix_fmt,avg_frame_rate:format=duration,size','-of','json',file], { encoding:'utf8' }));
const { width, height, avg_frame_rate } = probe.streams.find(stream => stream.codec_type === 'video');
const [num,den] = avg_frame_rate.split('/').map(Number);
const counts = targets.map(() => 0);
const coverage = targets.map(() => 0);
const samples = {};
const positions = [0.1,0.5,0.9].map(p => Math.floor(p * Number(probe.format.duration) * num/den));
const decoder = spawn('ffmpeg', ['-nostdin','-xerror','-v','error','-i',file,'-map','0:v:0','-fps_mode','passthrough',
    '-pix_fmt','rgb24','-f','rawvideo','pipe:1'],{stdio:['ignore','pipe','inherit']});
const done = once(decoder,'close');
const frame = Buffer.alloc(width * height * 3);
let n = 0, offset = 0;
for await (const data of decoder.stdout) {
    for (let start = 0; start < data.length; ) {
        const length = data.copy(frame,offset,start);
        start += length;
        offset += length;
        if (offset !== frame.length) continue;
        const local = targets.map(() => 0);
        for (let i=0; i<frame.length; i+=3) {
            const rgb = (frame[i]<<16) | (frame[i+1]<<8) | frame[i+2];
            const index = targets.indexOf(rgb);
            if (index >= 0) local[index]++;
        }
        for (let i=0; i<targets.length; i++) {
            counts[i] += local[i];
            if (local[i]) coverage[i]++;
        }
        if (positions.includes(n)) samples[n] = local;
        n++;
        offset = 0;
    }
}
assert.equal((await done)[0],0);
assert.equal(offset,0);
assert.ok(n > 0);
console.log(JSON.stringify({probe, frames:n, palette, exactPixels:counts, framesWithColor:coverage, samples}));
