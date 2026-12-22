// Sample the reference poster, never draw it into the moving scene. Keep all computation local.
export function posterPalette(pixels, fallback) {
    const bins = new Map();
    for (let i = 0; i + 3 < pixels.length; i += 4) {
        if (pixels[i + 3] < 160) continue;
        const r = pixels[i], g = pixels[i + 1], b = pixels[i + 2];
        const key = (r >> 4) * 256 + (g >> 4) * 16 + (b >> 4);
        const bin = bins.get(key) || { count: 0, r: 0, g: 0, b: 0 };
        bin.count++;
        bin.r += r;
        bin.g += g;
        bin.b += b;
        bins.set(key, bin);
    }
    if (bins.size < 2) return fallback;
    const colors = Array.from(bins.values(), bin => {
        const rgb = [bin.r, bin.g, bin.b].map(x => Math.round(x / bin.count));
        return {
            rgb, weight: Math.log1p(bin.count), css: 'rgb(' + rgb.join(' ') + ')',
            light: rgb[0] * 0.213 + rgb[1] * 0.715 + rgb[2] * 0.072,
            chroma: Math.max(...rgb) - Math.min(...rgb),
        };
    });
    const best = score => colors.reduce((a, b) => score(b) > score(a) ? b : a);
    const dominant = best(c => c.weight);
    const light = best(c => c.light + 6 * c.weight);
    const dark = best(c => 255 - c.light + 6 * c.weight);
    if (light.light - dark.light < 78) return fallback;
    const [paper, ink] = dominant.light > 121 ? [light, dark] : [dark, light];
    const contrast = c => Math.min(1, Math.abs(paper.light - c.light) / 80);
    const accent = best(c => c.chroma * c.weight * contrast(c));
    const distance = c => Math.hypot(...c.rgb.map((v, i) => v - accent.rgb[i]));
    const second = best(c => c.chroma * c.weight * distance(c) * contrast(c));
    return {
        paper: paper.css, ink: ink.css,
        accent: accent.chroma < 20 || contrast(accent) < 0.35 ? ink.css : accent.css,
        second: distance(second) < 68 || contrast(second) < 0.35 ? ink.css : second.css,
    };
}

export function themePalette(element) {
    const style = getComputedStyle(element);
    const token = name => style.getPropertyValue('--ds-' + name).trim();
    return { paper: token('surface-1'), ink: token('text-primary'), accent: token('brand'), second: token('blue-dot') };
}

export async function samplePoster(url, fallback) {
    if (!url) return fallback;
    const image = new Image();
    image.crossOrigin = 'anonymous';
    image.src = url;
    try {
        await image.decode();
        const tray = document.createElement('canvas');
        tray.width = 96;
        tray.height = 54;
        const brush = tray.getContext('2d');
        brush.drawImage(image, 0, 0, tray.width, tray.height);
        return posterPalette(brush.getImageData(0, 0, tray.width, tray.height).data, fallback);
    } catch {
        // Missing/expired company posters and stores without CORS cannot block the preview.
        return fallback;
    }
}
