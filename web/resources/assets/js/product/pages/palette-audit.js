// Compare actual rendered pixels. A near match can result from compression or anti-aliasing.
export function measureColors(pixels, palette) {
    const colors = palette.filter(c => /^#[a-f0-9]{6}$/i.test(c.hex)).map(c => ({
        hex: c.hex, rgb: c.hex.slice(1).match(/../g).map(v => parseInt(v, 16)),
        nearest: null, delta: Infinity, exact: 0,
    }));
    for (let i = 0; i < pixels.length; i += 4) {
        if (pixels[i + 3] < 250) continue;
        for (const c of colors) {
            const d = Math.max(Math.abs(c.rgb[0] - pixels[i]), Math.abs(c.rgb[1] - pixels[i + 1]), Math.abs(c.rgb[2] - pixels[i + 2]));
            if (!d) c.exact++;
            if (d < c.delta) {
                c.delta = d;
                c.nearest = '#' + [pixels[i], pixels[i + 1], pixels[i + 2]].map(v => v.toString(16).padStart(2, '0')).join('');
            }
        }
    }
    return colors.map(({ hex, nearest, exact, delta }) => ({ hex, nearest, exact, delta }));
}

export async function samplePalette(file, palette) {
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    const frames = [];
    const capture = (label) => frames.push({
        label, colors: measureColors(ctx.getImageData(0, 0, canvas.width, canvas.height).data, palette),
    });
    if (file.type === 'application/pdf') {
        const { PDFWorker, getDocument } = await import('pdfjs-dist/legacy/build/pdf.mjs');
        const { default: Worker } = await import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker');
        const port = new Worker();
        const worker = new PDFWorker({ port });
        let task;
        try {
            task = getDocument({ data: new Uint8Array(await file.arrayBuffer()), worker, isEvalSupported: false });
            const pdf = await task.promise;
            for (let n = 1; n <= Math.min(10, pdf.numPages); n++) {
                const page = await pdf.getPage(n);
                const base = page.getViewport({ scale: 1 });
                const viewport = page.getViewport({ scale: Math.min(2, 1280 / Math.max(base.width, base.height)) });
                canvas.width = Math.ceil(viewport.width);
                canvas.height = Math.ceil(viewport.height);
                await page.render({ canvasContext: ctx, viewport }).promise;
                capture(`Page ${n} sur ${pdf.numPages}`);
                page.cleanup();
            }
        } finally {
            try { await task?.destroy(); }
            finally { worker.destroy(); port.terminate(); }
        }
    } else {
        const video = file.type.startsWith('video/');
        const el = document.createElement(video ? 'video' : 'img');
        const url = URL.createObjectURL(file);
        const wait = (event) => new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(new Error('Timeout')), 15000);
            el['on' + event] = () => { clearTimeout(timer); resolve(); };
            el.onerror = () => { clearTimeout(timer); reject(new Error('Decode')); };
        });
        try {
            const ready = wait(video ? 'loadeddata' : 'load');
            el.src = url;
            await ready;
            const w = el.videoWidth || el.naturalWidth, h = el.videoHeight || el.naturalHeight;
            const scale = Math.min(1, 1920 / Math.max(w, h));
            canvas.width = Math.round(w * scale);
            canvas.height = Math.round(h * scale);
            for (const ratio of video ? [0.1, 0.5, 0.9] : [0]) {
                if (video) {
                    const seek = wait('seeked');
                    el.currentTime = el.duration * ratio;
                    await seek;
                }
                ctx.drawImage(el, 0, 0, canvas.width, canvas.height);
                capture(video ? `Image à ${el.currentTime.toFixed(1)} s` : 'Image');
            }
        } finally { URL.revokeObjectURL(url); }
    }
    return frames;
}
