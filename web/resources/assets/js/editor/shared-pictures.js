/** The pictures of a shared document as JPEG on white: the one format every reader opens (Word, PDF, a page), and a light one. */
import { renderVisualSvgString } from './visuals/visual-svg.js';
import { parseVisualJson } from './visuals/visual-spec.js';

async function jpeg(address, { max, scale = 1, quality = 0.9 }) {
    const img = new Image();
    img.src = address;
    await img.decode();
    const ratio = Math.min(scale, max / Math.max(img.naturalWidth, img.naturalHeight));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(img.naturalWidth * ratio));
    canvas.height = Math.max(1, Math.round(img.naturalHeight * ratio));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    return new Promise((resolve, reject) => { canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('jpeg'))), 'image/jpeg', quality); });
}

/** A picture chosen by a person. */
export async function pictureToJpeg(file, max = 2000) {
    const address = URL.createObjectURL(file);
    try {
        return await jpeg(address, { max });
    } finally {
        URL.revokeObjectURL(address);
    }
}

/** A picture placed in a drawing, which carries it: small. */
export async function pictureInDrawing(file) {
    const address = URL.createObjectURL(file);
    try {
        const blob = await jpeg(address, { max: 700, quality: 0.8 });
        return await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(String(reader.result));
            reader.onerror = () => reject(reader.error);
            reader.readAsDataURL(blob);
        });
    } finally {
        URL.revokeObjectURL(address);
    }
}

/** A drawing, from its JSON (`spec` of the node `visual`). */
export const drawingToJpeg = (json) => jpeg(
    `data:image/svg+xml;charset=utf-8,${encodeURIComponent(renderVisualSvgString(parseVisualJson(json), { fitContent: true }))}`,
    { max: 2400, scale: 2 },
);
