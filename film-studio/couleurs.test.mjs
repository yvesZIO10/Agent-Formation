import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { paletteMapper, rgbFilm } from './couleurs.mjs';

test('Seuil inclusif par composante et départage des cibles sans altérer les couleurs plus éloignées', () => {
    const { map, totals } = paletteMapper(['#000000', '#080808', '#FFFFFF', '#ffffff', 'bleu']);
    const bytes = Buffer.from([0,0,0, 4,4,4, 5,5,5, 8,8,8, 249,255,250, 248,255,255, 15,8,8, 0,128,255]);
    map(bytes);
    assert.deepEqual([...bytes], [0,0,0, 0,0,0, 8,8,8, 8,8,8, 255,255,255, 248,255,255, 15,8,8, 0,128,255]);
    assert.deepEqual(totals(), { '#000000':2, '#080808':2, '#ffffff':1 });
    assert.throws(() => map(Buffer.from([0,1])));
    assert.throws(() => paletteMapper(['#123']));
});

for (const audio of [true, false]) {
    test('Le décodage de toutes les images confirme le compteur exact, ' + (audio ? 'avec voix' : 'sans piste son'), async t => {
        const dir = mkdtempSync(join(tmpdir(), 'demobox-rgb-'));
        t.after(() => rmSync(dir, { recursive: true, force: true }));
        const input = join(dir, 'source.mp4');
        const output = join(dir, 'copie.webm');
        const run = args => execFileSync('ffmpeg', ['-xerror','-v','error', ...args]);
        run(['-f','lavfi','-i','color=c=0x2563EB:size=160x96:rate=24:duration=0.5',
            ...(audio ? ['-f','lavfi','-i','sine=frequency=440:duration=0.5','-c:a','aac'] : []),
            '-c:v','libx264','-pix_fmt','yuv420p',input]);
        const original = readFileSync(input);
        const result = await rgbFilm(input, output, ['#2563eb','#ffffff']);
        assert.deepEqual(original, readFileSync(input));
        const pixels = run(['-i',output,'-map','0:v:0','-pix_fmt','rgb24','-f','rawvideo','pipe:1']);
        assert.equal(pixels.length, 160*96*3*12);
        assert.equal(result.frames, 12);
        assert.equal(result.together, 0, 'white is missing');
        assert.equal(result.bytes, readFileSync(output).length);
        assert.deepEqual(result.pixels, { '#2563eb':160*96*12, '#ffffff':0 });
        assert.deepEqual(pixels, Buffer.alloc(pixels.length, Buffer.from('2563eb','hex')));
        if (audio) assert.ok(run(['-i',output,'-map','0:a:0','-f','s16le','pipe:1']).length > 40000);
    });
}
