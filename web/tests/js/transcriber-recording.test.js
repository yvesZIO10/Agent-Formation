import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const source = readFileSync(
    new URL('../../resources/assets/js/app/transcriber.js', import.meta.url),
    'utf8',
);

describe('transcriber recording lifecycle', () => {
    it('waits for MediaRecorder onstop before releasing capture tracks', () => {
        expect(source).toContain('this.mediaRecorder.start(1000);');
        expect(source).toMatch(
            /this\.mediaRecorder\.onstop = \(\) => \{\s*this\.finalizeRecording\(\);\s*this\.cleanupRecording\(\);\s*\}/,
        );
        expect(source).toMatch(
            /this\.mediaRecorder\.stop\(\);\s*return;/,
        );
    });

    it('keeps the display track alive while tab audio is being recorded', () => {
        expect(source).not.toContain(
            'displayStream.getVideoTracks().forEach((track) => track.stop())',
        );
    });
});
