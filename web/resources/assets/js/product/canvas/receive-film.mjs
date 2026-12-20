// Authenticate every range on our own origin. Discard a short response and retry that range only.
export async function receiveFilm(url, size, {
    onProgress = () => {}, signal, write, fetchPart = fetch, chunkBytes = 4 * 1024 * 1024,
} = {}) {
    if (!Number.isSafeInteger(size) || size < 1 || !Number.isSafeInteger(chunkBytes) || chunkBytes < 1) {
        throw new TypeError('Invalid film size');
    }
    const parts = [];
    for (let start = 0; start < size; start += chunkBytes) {
        const end = Math.min(start + chunkBytes, size) - 1;
        const range = start + '-' + end;
        let chunk;
        for (let attempt = 0; attempt < 3; attempt++) {
            signal?.throwIfAborted();
            try {
                const requestSignal = AbortSignal.any([AbortSignal.timeout(90000), ...(signal ? [signal] : [])]);
                const response = await fetchPart(url, {
                    headers: { Range: 'bytes=' + range }, signal: requestSignal,
                    credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                });
                const partial = response.status === 206 && response.headers.get('Content-Range') === 'bytes ' + range + '/' + size;
                const whole = start === 0 && end + 1 === size && response.status === 200;
                if ((!partial && !whole) || response.headers.get('Content-Type')?.split(';')[0] !== 'video/webm') {
                    await response.body?.cancel();
                    if (response.status < 500 && ![408, 429].includes(response.status)) break;
                    throw new Error('Range unavailable');
                }
                const blob = await response.blob();
                if (blob.size !== end - start + 1) throw new Error('Short range');
                chunk = blob;
                break;
            } catch (error) {
                if (attempt === 2 || signal?.aborted) throw error;
                await new Promise(resolve => setTimeout(resolve, 250 * 2 ** attempt));
            }
        }
        if (!chunk) throw new Error('Invalid range');
        if (write) await write(chunk);
        else parts.push(chunk);
        onProgress(end + 1);
    }
    return write ? null : new Blob(parts, { type: 'video/webm' });
}
