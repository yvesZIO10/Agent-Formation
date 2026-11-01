'use strict';

function subtitleTimestamp(seconds, decimalSeparator) {
    const numericSeconds = Number(seconds);
    const milliseconds = Math.max(
        0,
        Math.round((Number.isFinite(numericSeconds) ? numericSeconds : 0) * 1000),
    );
    const hours = Math.floor(milliseconds / 3_600_000);
    const minutes = Math.floor((milliseconds % 3_600_000) / 60_000);
    const wholeSeconds = Math.floor((milliseconds % 60_000) / 1000);
    const remainder = milliseconds % 1000;

    return [
        String(hours).padStart(2, '0'),
        String(minutes).padStart(2, '0'),
        String(wholeSeconds).padStart(2, '0'),
    ].join(':') + decimalSeparator + String(remainder).padStart(3, '0');
}

function segments(transcription) {
    return Array.isArray(transcription?.content?.segments)
        ? transcription.content.segments
        : [];
}

/** The name given to a speaker on the page, else its letter (t05). */
export function speakerName(transcription, speaker) {
    return String(transcription?.meta?.speakers?.[speaker] || '').trim() || speaker;
}

function cueText(segment, transcription) {
    const text = String(segment?.text ?? '')
        .replace(/\r\n?/g, '\n')
        .trim();
    // Subtitles keep who speaks when the voices were told apart (t05).
    return segment?.speaker ? `${speakerName(transcription, segment.speaker)}: ${text}` : text;
}

export function transcriptionToVtt(transcription) {
    const cues = segments(transcription).map((segment, index) => [
        String(index + 1),
        `${subtitleTimestamp(segment?.start, '.')} --> ${subtitleTimestamp(segment?.end, '.')}`,
        cueText(segment, transcription),
    ].join('\n'));

    return `WEBVTT\n\n${cues.join('\n\n')}${cues.length ? '\n' : ''}`;
}

export function transcriptionToSrt(transcription) {
    const cues = segments(transcription).map((segment, index) => [
        String(index + 1),
        `${subtitleTimestamp(segment?.start, ',')} --> ${subtitleTimestamp(segment?.end, ',')}`,
        cueText(segment, transcription),
    ].join('\n'));

    return `${cues.join('\n\n')}${cues.length ? '\n' : ''}`;
}

function clock(seconds) {
    const total = Math.max(0, Math.floor(Number(seconds) || 0));
    const parts = [Math.floor(total / 3600), Math.floor((total % 3600) / 60), total % 60];
    return (parts[0] ? parts : parts.slice(1)).map((part) => String(part).padStart(2, '0')).join(':');
}

/** A meeting reads as who said what and when; a single voice stays plain text (27/10). */
export function transcriptionToText(transcription) {
    const lines = segments(transcription);
    if (!lines.some((segment) => segment?.speaker)) return String(transcription?.content?.text ?? '');

    return lines
        .map((segment) => `[${clock(segment?.start)}] ${cueText(segment, transcription)}`)
        .join('\n') + (lines.length ? '\n' : '');
}

export function buildTranscriptionExport(transcription, format) {
    switch (format) {
        case 'vtt':
            return {
                content: transcriptionToVtt(transcription),
                extension: 'vtt',
                mimeType: 'text/vtt',
            };

        case 'srt':
            return {
                content: transcriptionToSrt(transcription),
                extension: 'srt',
                mimeType: 'application/x-subrip',
            };

        case 'text':
            return {
                content: transcriptionToText(transcription),
                extension: 'txt',
                mimeType: 'text/plain',
            };

        default:
            throw new RangeError(`Unsupported transcription export format: ${format}`);
    }
}
