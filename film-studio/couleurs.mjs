// Copie RVB du film. Le MP4 de diffusion et les originaux du créateur restent inchangés.
import fs from 'node:fs';
import { execFileSync, spawn } from 'node:child_process';
import { pipeline } from 'node:stream/promises';
import { Transform } from 'node:stream';
import { pathToFileURL } from 'node:url';

export function paletteMapper(hexes) {
    const targets = [...new Set(hexes.filter(c => /^#[0-9a-f]{6}$/i.test(c)).map(c => c.toLowerCase()))].slice(0,16);
    if (!targets.length) throw new Error('Palette vide');
    // One byte per sRGB triplet. Only correct the small shifts introduced by RGB -> YUV -> RGB.
    const lookup = new Uint8Array(1 << 24);
    const colors = targets.map(hex => Buffer.from(hex.slice(1),'hex'));
    const distance = (r,g,b,c) => Math.max(Math.abs(c[0]-r),Math.abs(c[1]-g),Math.abs(c[2]-b));
    colors.forEach(([red,green,blue], index) => {
        for (let r=Math.max(0,red-6); r<=Math.min(255,red+6); r++)
            for (let g=Math.max(0,green-6); g<=Math.min(255,green+6); g++)
                for (let b=Math.max(0,blue-6); b<=Math.min(255,blue+6); b++) {
                    const key = (r<<16) | (g<<8) | b;
                    const prev = lookup[key]-1;
                    if (prev < 0 || distance(r,g,b,colors[index]) < distance(r,g,b,colors[prev])) lookup[key]=index+1;
                }
    });
    const counts = new Float64Array(colors.length);
    function map(buf) {
        if (buf.length%3) throw new Error('Triplet RVB incomplet');
        for (let i=0; i<buf.length; i+=3) {
            const idx = lookup[(buf[i]<<16) | (buf[i+1]<<8) | buf[i+2]]-1;
            if (idx < 0) continue;
            const color = colors[idx];
            buf[i]=color[0]; buf[i+1]=color[1]; buf[i+2]=color[2];
            counts[idx]++;
        }
    }
    return { map, totals: () => Object.fromEntries(targets.map((c,i)=>[c,counts[i]])) };
}

function probe(file) {
    return JSON.parse(execFileSync('ffprobe', [
        '-v','error','-protocol_whitelist','file,pipe','-show_entries',
        'stream=width,height,codec_type,pix_fmt,avg_frame_rate:format=duration','-of','json',file,
    ], { encoding:'utf8', timeout:15000 }));
}

function run(command) {
    const child = spawn('ffmpeg', ['-nostdin','-v','error','-xerror',...command], {stdio:['pipe','pipe','inherit']});
    const done = new Promise((resolve,reject) => {
        child.once('error',reject);
        child.once('close',code => code === 0 ? resolve() : reject(new Error('Conversion vidéo interrompue')));
    });
    return {child,done};
}

export async function rgbFilm(input, output, palette) {
    const src = probe(input);
    const video = src.streams.find(s=>s.codec_type==='video');
    const {width,height,avg_frame_rate:rate} = video;
    const [num,den] = rate.split('/').map(Number);
    if (!(num/den>0 && num/den<=120 && width*height>0 && width*height<=3840*2160)) throw new Error('Format vidéo incompatible');
    const {map,totals} = paletteMapper(palette);
    const frameBytes = width * height * 3;
    let frameRemaining = frameBytes;
    let frames = 0;
    let together = 0;
    let previous = totals();
    let tail = Buffer.alloc(0);
    const restore = new Transform({
        transform(chunk, _, next) {
            const data = tail.length ? Buffer.concat([tail,chunk]) : chunk;
            const end = data.length - data.length%3;
            tail = Buffer.from(data.subarray(end));
            const pixels = data.subarray(0,end);
            // The pipe does not preserve frame boundaries. Track complete images, including frame zero.
            for (let pos=0; pos<pixels.length;) {
                const size = Math.min(frameRemaining,pixels.length-pos);
                map(pixels.subarray(pos,pos+size));
                frameRemaining -= size;
                pos += size;
                if (!frameRemaining) {
                    const current = totals();
                    frames++;
                    if (Object.keys(current).every(key => current[key] > previous[key])) together++;
                    previous = current;
                    frameRemaining = frameBytes;
                }
            }
            next(null,pixels);
        },
    });
    const source = ['-protocol_whitelist','file,pipe','-i',input];
    const reader = run([...source,'-map','0:v:0','-r',rate,'-pix_fmt','rgb24','-f','rawvideo','pipe:1']);
    const writer = run([
        '-n','-f','rawvideo','-pix_fmt','rgb24','-s',width+'x'+height,'-framerate',rate,'-i','pipe:0',
        ...source,'-map','0:v','-map','1:a:0?','-c:v','libvpx-vp9','-pix_fmt','gbrp','-lossless','1',
        '-colorspace','rgb','-color_range','pc','-row-mt','1','-deadline','realtime','-speed','8','-threads','3','-lag-in-frames','0',
        '-c:a','libvorbis','-q:a','6','-fs','2G','-f','webm',output,
    ]);
    try {
        await Promise.all([reader.done,writer.done,pipeline(reader.child.stdout,restore,writer.child.stdin)]);
    } finally {
        for (const proc of [reader,writer]) if (proc.child.exitCode===null) proc.child.kill();
    }
    const dst = probe(output);
    const rgb = dst.streams.find(s=>s.codec_type==='video');
    const sound = data => data.streams.some(s=>s.codec_type==='audio');
    if (tail.length || !frames || frameRemaining !== frameBytes || rgb?.pix_fmt!=='gbrp' || rgb.width!==width || rgb.height!==height
        || sound(src)!==sound(dst) || !(Math.abs(Number(src.format.duration)-Number(dst.format.duration))<0.12)) {
        throw new Error('Copie RVB incomplète');
    }
    return {bytes:fs.statSync(output).size, pixels:totals(), frames, together};
}

if (process.argv[1] && import.meta.url===pathToFileURL(process.argv[1]).href) {
    const [input,output,...palette] = process.argv.slice(2);
    console.log(JSON.stringify(await rgbFilm(input,output,palette)));
}
