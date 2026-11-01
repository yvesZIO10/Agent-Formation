import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import {
    buildTranscriptionExport,
    transcriptionToSrt,
    transcriptionToText,
    transcriptionToVtt,
} from '../../resources/assets/js/app/transcription-export.js';

const transcription = {
    title: 'Client call',
    content: {
        text: 'First line. Second line.',
        segments: [
            { start: 0, end: 1.25, text: ' First line. ' },
            { start: 90_061.5, end: 90_062.75, text: 'Second\r\nline.' },
        ],
    },
};

describe('transcription exports', () => {
    it('builds plain text without treating unknown formats as text', () => {
        expect(buildTranscriptionExport(transcription, 'text')).toEqual({
            content: 'First line. Second line.',
            extension: 'txt',
            mimeType: 'text/plain',
        });
        expect(() => buildTranscriptionExport(transcription, 'word')).toThrow(
            'Unsupported transcription export format',
        );
    });

    it('builds valid WebVTT timestamps including durations over 24 hours', () => {
        expect(transcriptionToVtt(transcription)).toBe([
            'WEBVTT',
            '',
            '1',
            '00:00:00.000 --> 00:00:01.250',
            'First line.',
            '',
            '2',
            '25:01:01.500 --> 25:01:02.750',
            'Second\nline.',
            '',
        ].join('\n'));
    });

    it('builds SRT timestamps with comma millisecond separators', () => {
        expect(transcriptionToSrt(transcription)).toContain(
            '00:00:00,000 --> 00:00:01,250',
        );
        expect(transcriptionToSrt(transcription)).toContain(
            '25:01:01,500 --> 25:01:02,750',
        );
        expect(buildTranscriptionExport(transcription, 'srt').mimeType)
            .toBe('application/x-subrip');
    });

    it('gracefully exports a transcription without segments', () => {
        expect(transcriptionToVtt({ content: {} })).toBe('WEBVTT\n\n');
        expect(transcriptionToSrt({ content: {} })).toBe('');
    });

    it('does not trigger a second text download from the audio link', () => {
        // V5 moved the download menu into the head bar's "…" menu, where the
        // open transcription is `item`.
        const template = readFileSync(
            new URL('../../resources/views/snippets/head/transcriber.twig', import.meta.url),
            'utf8',
        );

        expect(template).not.toContain("download(item, 'word')");
        expect(template).toMatch(
            /:href="item\.input_file\.url"[^>]*\bdownload\b[^>]*class="menu-item"/,
        );
    });
    it('names the speakers given on the page, else keeps their letter (t05)', () => {
        const transcription = { meta: { speakers: { A: 'Awa' } }, content: { segments: [
            { text: 'Bonjour.', start: 0, end: 1, speaker: 'A' },
            { text: 'Merci.', start: 1, end: 2, speaker: 'B' },
        ] } };
        const srt = transcriptionToSrt(transcription);
        expect(srt).toContain('Awa: Bonjour.');
        expect(srt).toContain('B: Merci.');
    });
    it('writes a meeting as text with the time and who speaks', () => {
        const meeting = { meta: { speakers: { A: 'Awa' } }, content: { text: 'Bonjour. Merci.', segments: [
            { text: ' Bonjour. ', start: 5, end: 6, speaker: 'A' },
            { text: 'Merci.', start: 3725, end: 3726, speaker: 'B' },
        ] } };
        expect(transcriptionToText(meeting)).toBe('[00:05] Awa: Bonjour.\n[01:02:05] B: Merci.\n');
        expect(buildTranscriptionExport(meeting, 'text').content).toBe(transcriptionToText(meeting));
    });
});
