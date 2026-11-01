import { toast } from '../base/toast';
import { __ } from '../base/translate';

/** Clipboard image support is consistently PNG, even when a model emits WebP/JPEG. */
export async function copyGeneratedImage(file) {
    if (!file?.url) return false;
    try {
        if (!navigator.clipboard?.write || typeof ClipboardItem === 'undefined') {
            throw new Error('Clipboard unavailable');
        }
        // Start the write in the click handler (required by Safari's user activation).
        const png = (async () => {
            const response = await fetch(file.url);
            if (!response.ok) throw new Error('Image download failed');
            const blob = await response.blob();
            if (blob.type === 'image/png') return blob;
            const bitmap = await createImageBitmap(blob);
            try {
                const canvas = document.createElement('canvas');
                canvas.width = bitmap.width;
                canvas.height = bitmap.height;
                canvas.getContext('2d').drawImage(bitmap, 0, 0);
                return await new Promise((resolve, reject) => canvas.toBlob(
                    value => value ? resolve(value) : reject(new Error('Image conversion failed')), 'image/png',
                ));
            } finally {
                bitmap.close();
            }
        })();
        png.catch(() => {});
        // Both operations can fail; consume the image promise even if writing is denied.
        await Promise.all([navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]), png]);
        toast.success(__('Image copied to clipboard!'));
        return true;
    } catch {
        toast.error(__('Couldn’t copy this image. You can download it instead.'));
        return false;
    }
}
