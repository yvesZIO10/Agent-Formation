<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Easy\Container\Attributes\Inject;
use RuntimeException;

/**
 * Speech to text on our own server: ffmpeg cleans & normalizes microphone audio into
 * 16 kHz mono 16-bit PCM WAV, then whisper-cli transcribes it locally using greedy
 * multi-threaded decoding in the target language (default French) with anti-hallucination
 * filtering. Nothing leaves the platform. Built into the image (Dockerfile, whisper-builder).
 */
class Whisper
{
    private const SECONDS = 120;

    /** Known Whisper phantom outputs emitted on silence / pure microphone noise. */
    private const HALLUCINATION_PATTERNS = [
        '/^\s*[\[\(].*[\]\)]\s*$/u',
        '/^[\s.…,;:!?…\-_–—]+$/u',
        '/^(sous-?titres?\s+(r[eé]alis[eé]s?|fait[es]?)|merci\s+d[\'’]avoir\s+regard[eé]|amara\.org)/iu',
    ];

    public function __construct(
        #[Inject('option.whisper.binary')]
        private ?string $binary = null,
        #[Inject('option.whisper.model')]
        private ?string $model = null,
        #[Inject('option.whisper.ffmpeg')]
        private ?string $ffmpeg = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return is_executable($this->binary()) && is_file($this->model()) && is_executable($this->ffmpeg());
    }

    /**
     * Transcribes an audio or video file locally.
     *
     * @param string $language ISO-639-1 2-letter code (defaults to 'fr' to prevent auto-detect CJK hallucinations on short clips) or 'auto'.
     */
    public function transcribe(string $path, string $language = 'fr'): string
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException("La transcription n'est pas disponible sur ce serveur.");
        }
        $lang = self::normalizeLanguage($language);
        $base = tempnam(sys_get_temp_dir(), 'whisper');
        $wav = $base . '.wav';
        try {
            // Condition mic/audio input: strip sub-80 Hz rumble & hiss, gently level quiet voices
            // without over-amplifying room noise (max gain 5x), convert to 16 kHz mono PCM WAV.
            $this->run([
                $this->ffmpeg(),
                '-nostdin',
                '-loglevel', 'error',
                '-y',
                '-i', $path,
                '-vn',
                '-af', 'highpass=f=80,lowpass=f=7600,dynaudnorm=f=150:g=15:m=5',
                '-acodec', 'pcm_s16le',
                '-ar', '16000',
                '-ac', '1',
                '-f', 'wav',
                $wav,
            ]);

            $cmd = [
                $this->binary(),
                '-m', $this->model(),
                '-f', $wav,
                '-l', $lang,
                '-t', (string) self::threads(),
                '-bo', '1',
                '-bs', '1',
                '-mc', '0',
                '-nth', '0.65',
                '-nf',
                '-sns',
                '-nt',
                '-np',
                '-otxt',
                '-of', $base,
            ];
            $audioCtx = self::audioContextForBytes((int) @filesize($wav));
            if ($audioCtx !== null) {
                $cmd[] = '-ac';
                $cmd[] = (string) $audioCtx;
            }
            $this->run($cmd);

            return self::clean((string) @file_get_contents($base . '.txt'));
        } finally {
            @unlink($base);
            @unlink($wav);
            @unlink($base . '.txt');
        }
    }

    /** Validates ISO-2 language code or 'auto', falling back safely to 'fr'. */
    public static function normalizeLanguage(?string $language): string
    {
        $code = strtolower(trim((string) $language));
        if ($code === 'auto') {
            return 'auto';
        }
        if (preg_match('/\A[a-z]{2}\z/', $code) === 1) {
            return $code;
        }
        if (preg_match('/\A([a-z]{2})[-_]/', $code, $m) === 1) {
            return $m[1];
        }

        return 'fr';
    }

    /** Removes empty/bracketed non-speech markers and known silence hallucinations. */
    public static function clean(string $raw): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $raw));
        // Strip inline [BLANK_AUDIO], (Musique), [Bruit], etc.
        $text = trim((string) preg_replace('/\s*[\[\(]\s*(?:BLANK_AUDIO|SILENCE|MUSIC|MUSIQUE|BRUIT|APPLAUDISSEMENTS|NOISE|INAUDIBLE)\s*[\]\)]\s*/iu', ' ', $text));
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return '';
        }
        foreach (self::HALLUCINATION_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return '';
            }
        }

        return $text;
    }

    /**
     * Tightens Whisper's encoder window for short dictation clips (< 22 s) instead of padding
     * every 3-second utterance to a full 30-second (1500-frame) context (~4-5x faster on CPU
     * with identical accuracy). Longer clips omit -ac to use standard multi-window decoding.
     */
    public static function audioContextForBytes(int $wavBytes): ?int
    {
        if ($wavBytes <= 44) {
            return null;
        }
        // 16 kHz * 16-bit (2 bytes) * mono = 32,000 bytes/sec.
        $seconds = ($wavBytes - 44) / 32000.0;
        if ($seconds < 0.25 || $seconds >= 22.0) {
            return null;
        }
        // 50 Whisper frames/sec + 3.5 s trailing headroom, rounded up to a 64-frame multiple.
        $frames = (int) (ceil((($seconds + 3.5) * 50.0) / 64.0) * 64);

        return max(256, min(1472, $frames));
    }

    private static function threads(): int
    {
        $cores = 4;
        if (is_readable('/proc/cpuinfo')) {
            $count = substr_count((string) @file_get_contents('/proc/cpuinfo'), 'processor');
            if ($count > 0) {
                $cores = $count;
            }
        }

        return max(4, min(8, $cores));
    }

    /** @param list<string> $command Run without a shell: no argument is ever interpreted. */
    private function run(array $command): void
    {
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException("La transcription n'a pas pu démarrer.");
        }
        $end = microtime(true) + self::SECONDS;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $end) {
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('La transcription a pris trop de temps.');
            }
            usleep(50_000);
        }
        proc_close($process);
        if ($status['exitcode'] !== 0) {
            throw new RuntimeException("Le fichier audio ou vidéo n'a pas pu être lu.");
        }
    }

    private function binary(): string
    {
        return $this->binary ?: '/usr/local/bin/whisper-cli';
    }

    private function model(): string
    {
        return $this->model ?: '/opt/whisper/ggml-small.bin';
    }

    private function ffmpeg(): string
    {
        return $this->ffmpeg ?: '/usr/bin/ffmpeg';
    }
}
