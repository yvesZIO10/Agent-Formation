'use strict';

import Alpine from 'alpinejs';
import { __ } from '../base/translate';

/**
 * The prompt a studio hands to the next one when the head bar's studio menu
 * moves between Image, Vidéo and Musique. Kept for one page load only.
 */
const KEY = 'studio.handoff';

export function giveStudioPrompt(prompt) {
    try {
        if (prompt && String(prompt).trim()) {
            sessionStorage.setItem(KEY, String(prompt));
        } else {
            sessionStorage.removeItem(KEY);
        }
    } catch {
        // Private mode: the next studio simply starts empty.
    }
}

export function takeStudioPrompt() {
    try {
        const prompt = sessionStorage.getItem(KEY);
        sessionStorage.removeItem(KEY);

        return prompt || null;
    } catch {
        return null;
    }
}

/**
 * Points placed on an image (a client's, e26) handed to the Image studio opened on it, for one page
 * load: it opens the retouch with them.
 */
const NOTES_KEY = 'studio.annotations';

export function giveStudioAnnotations(imageId, notes) {
    try {
        sessionStorage.setItem(NOTES_KEY, JSON.stringify({ id: String(imageId), notes }));
    } catch {
        // Private mode: the studio opens on the image without the points.
    }
}

/** The points handed for this image, taken once; null for another image or none. */
export function takeStudioAnnotations(imageId) {
    try {
        const handed = JSON.parse(sessionStorage.getItem(NOTES_KEY) || 'null');
        sessionStorage.removeItem(NOTES_KEY);

        return handed && handed.id === String(imageId) && Array.isArray(handed.notes) ? handed.notes : null;
    } catch {
        return null;
    }
}

/**
 * The annotation in a Studio box (e26): the remarks, numbered with where
 * they are, as the request; on an image, a round of the brush's mask around
 * each point, so only there is retouched. The box is in its Edit already.
 */
export function applyStudioAnnotations(island, notes, kind) {
    const place = ({ x, y }) => [
        [__('top left'), __('top'), __('top right')],
        [__('left'), __('centre'), __('right')],
        [__('bottom left'), __('bottom'), __('bottom right')],
    ][y < 1 / 3 ? 0 : y > 2 / 3 ? 2 : 1][x < 1 / 3 ? 0 : x > 2 / 3 ? 2 : 1];
    const remarks = notes.map((note, i) => `${i + 1}. (${place(note)}) ${note.text}`).join('\n');

    if (kind !== 'image') {
        island.prompt = [island.prompt, `${__('Changes to make:')}\n${remarks}`].filter(Boolean).join('\n\n');
        return;
    }

    island.prompt = remarks;
    if (typeof island.openTargetEdit !== 'function') return;
    island.openTargetEdit();
    // The canvas takes the image's size once the image is in: painted before, the
    // rounds would be stretched with the default 300×150 canvas.
    const paint = (tries = 0) => {
        const canvas = island.$refs?.targetEditMaskCanvas;
        const source = island.editSource?.();
        const image = island.$refs?.targetEditSourceImage;
        const width = Number(source?.width || image?.naturalWidth || 0);
        const height = Number(source?.height || image?.naturalHeight || 0);
        // The brush's view is drawn anew when it opens: its canvas, on screen, at the image's size.
        if (!(canvas?.isConnected && canvas.offsetWidth > 0 && width > 0 && canvas.width === width && canvas.height === height)) {
            // Resizing redraws what the canvas held a moment later: paint after that.
            island.syncTargetEditCanvas?.();
            if (tries < 50) setTimeout(() => paint(tries + 1), 300);
            return;
        }
        const ctx = canvas.getContext('2d');
        const radius = Math.max(24, Math.min(canvas.width, canvas.height) * 0.09);
        ctx.fillStyle = 'rgba(59, 130, 246, 0.72)';
        notes.forEach(({ x, y }) => {
            ctx.beginPath();
            ctx.arc(x * canvas.width, y * canvas.height, radius, 0, Math.PI * 2);
            ctx.fill();
        });
        island.updateTargetEditSelectionState?.();
        island.pushTargetEditHistory?.();
    };
    setTimeout(paint, 300);
}

/** `$studioHandoff.give(prompt)` for the head bar's studio menu. */
export function initStudioHandoff() {
    Alpine.magic('studioHandoff', () => ({ give: giveStudioPrompt }));
}
