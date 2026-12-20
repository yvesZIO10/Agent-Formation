import test from 'node:test';
import assert from 'node:assert/strict';
import { receiveFilm } from './receive-film.mjs';

const part = (content, range) => new Response(content, {
    status: 206,
    headers: { 'Content-Type': 'video/webm', 'Content-Range': 'bytes ' + range + '/8' },
});

test('the only repeated part is the interrupted one, including the last partial chunk', async () => {
    const ranges = [];
    const progress = [];
    const file = await receiveFilm('/export',8,{
        chunkBytes:3,
        onProgress: n => progress.push(n),
        fetchPart: async (_url, options) => {
            const range = options.headers.Range.slice(6);
            ranges.push(range);
            return part({ '0-2':'abc', '3-5':ranges.length === 2 ? 'd':'def', '6-7':'gh' }[range], range);
        },
    });
    assert.deepEqual(ranges,['0-2','3-5','3-5','6-7']);
    assert.deepEqual(progress,[3,6,8]);
    assert.equal(await file.text(),'abcdefgh');
});

test('a wrong offset, an unexpected total and access denial never produce a downloaded file', async () => {
    for (const response of [part('abcd','1-4'), part('abcd','0-3'), new Response('no',{status:403})]) {
        await assert.rejects(receiveFilm('/export',9,{chunkBytes:4, fetchPart: async () => response, onProgress: () => assert.fail()}));
    }
});

test('large exports can be written without keeping the file in memory, cancel stops the next range', async () => {
    const controller = new AbortController();
    let written = '';
    await assert.rejects(receiveFilm('/export',8,{
        chunkBytes:4,
        signal:controller.signal,
        fetchPart: async () => part('abcd','0-3'),
        write: async blob => { written += await blob.text(); controller.abort(); },
    }),{ name:'AbortError' });
    assert.equal(written,'abcd');
});
