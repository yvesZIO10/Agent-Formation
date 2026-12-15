<?php

declare(strict_types=1);

namespace Ai\Infrastructure\VideoVision;

use Easy\Container\Attributes\Inject;
use RuntimeException;

/**
 * Shell-free ffmpeg/ffprobe inspector for the Video Vision Engine:
 * - Instant metadata probing (`probeQuick`, < 200ms) when a creator drops a video in chat
 * - Full scene-cut measurement (`measure`)
 * - Targeted high-FPS frame extraction (`extractFrames`) for OpenAI client-side `video_read`
 *   and 2-pass temporal zoom on OpenRouter/Anthropic drivers
 * - Targeted audio slice extraction (`extractAudioSegment`)
 * - Lightened MP4 transcoding (`transcodeLight`) for base64 fallback drivers
 */
class FfmpegVideoInspector
{
    private const MAX_CUTS = 200;
    private const DEFAULT_TIMEOUT = 300;

    public function __construct(
        #[Inject('option.whisper.ffmpeg')]
        private ?string $ffmpeg = null,
    ) {
    }

    /**
     * Fast metadata probe (< 200ms) using ffprobe — never blocks the chat turn.
     *
     * @return array{duration:?float,size:?string,fps:?float,has_audio:bool,cuts:list<float>}
     */
    public function probeQuick(string $path): array
    {
        $ffprobe = $this->ffprobe();
        if (is_executable($ffprobe)) {
            try {
                $out = $this->runStdout([
                    $ffprobe, '-v', 'error',
                    '-print_format', 'json',
                    '-show_format', '-show_streams',
                    $path,
                ], 20);
                $data = json_decode($out, true);
                if (is_array($data)) {
                    return self::parseProbeJson($data);
                }
            } catch (RuntimeException) {
                // Fall back to ffmpeg header probe below.
            }
        }

        // Fallback: inspect streams via ffmpeg (exits non-zero without output file, writes metadata to stderr).
        $log = $this->runStderr([$this->ffmpeg(), '-nostdin', '-hide_banner', '-i', $path], 20, allowNonZero: true);
        $parsed = self::parseFfmpegLog($log);

        return [
            'duration' => $parsed['duration'],
            'size' => $parsed['size'],
            'fps' => $parsed['fps'],
            'has_audio' => $parsed['has_audio'],
            'cuts' => [],
        ];
    }

    /**
     * Measures exact duration, resolution, fps, audio presence, and scene cuts.
     *
     * @return array{duration:?float,size:?string,fps:?float,has_audio:bool,cuts:list<float>}
     */
    public function measure(string $path): array
    {
        $quick = $this->probeQuick($path);
        // On very long videos (> 45 min), keep cut detection fast by sampling scene changes on a downscaled proxy.
        $vf = ($quick['duration'] ?? 0.0) > 1800
            ? "fps=2,scale=320:-2,select='gt(scene,0.3)',showinfo"
            : "select='gt(scene,0.3)',showinfo";

        try {
            $log = $this->runStderr([
                $this->ffmpeg(), '-nostdin', '-hide_banner', '-i', $path,
                '-vf', $vf, '-an', '-f', 'null', '-',
            ], self::DEFAULT_TIMEOUT);
            $parsed = self::parseFfmpegLog($log);

            return [
                'duration' => $quick['duration'] ?? $parsed['duration'],
                'size' => $quick['size'] ?? $parsed['size'],
                'fps' => $quick['fps'] ?? $parsed['fps'],
                'has_audio' => $quick['has_audio'] || $parsed['has_audio'],
                'cuts' => $parsed['cuts'],
            ];
        } catch (RuntimeException) {
            return $quick;
        }
    }

    /**
     * Extracts JPEG frames over `[startSec, endSec]` at the requested FPS (capped at `$maxFrames`).
     * Used for OpenAI `video_read` client execution AND 2-pass temporal zoom on OpenRouter/Claude.
     *
     * @return list<array{at_ms:int,mime:string,base64:string}>
     */
    public function extractFrames(
        string $path,
        float $startSec,
        float $endSec,
        float $fps = 2.0,
        int $maxFrames = 12,
        int $maxWidth = 1024,
    ): array {
        $startSec = max(0.0, $startSec);
        $duration = max(0.25, $endSec - $startSec);
        $maxFrames = max(1, min(32, $maxFrames));
        $fps = max(0.2, min(15.0, $fps));
        // If duration * fps exceeds maxFrames, spread frames evenly across the window.
        $effectiveFps = ($duration * $fps > $maxFrames) ? ($maxFrames / $duration) : $fps;

        $dir = sys_get_temp_dir() . '/vv_frames_' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700, true)) {
            throw new RuntimeException('Impossible de créer le dossier temporaire pour les images.');
        }
        try {
            $pattern = $dir . '/frame_%04d.jpg';
            $this->runStderr([
                $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y',
                '-ss', number_format($startSec, 3, '.', ''),
                '-t', number_format($duration, 3, '.', ''),
                '-i', $path,
                '-vf', sprintf("fps=%.4f,scale='min(%d,iw)':-2", $effectiveFps, max(320, min(1920, $maxWidth))),
                '-frames:v', (string) $maxFrames,
                '-q:v', '4',
                $pattern,
            ], 120);

            $files = glob($dir . '/frame_*.jpg') ?: [];
            sort($files);
            $frames = [];
            $count = count($files);
            foreach ($files as $idx => $file) {
                $bytes = @file_get_contents($file);
                if (!is_string($bytes) || $bytes === '') {
                    continue;
                }
                $offsetSec = $count > 1 ? ($duration * ($idx / ($count - 1))) : ($duration / 2.0);
                $frames[] = [
                    'at_ms' => (int) round(($startSec + $offsetSec) * 1000.0),
                    'mime' => 'image/jpeg',
                    'base64' => base64_encode($bytes),
                ];
            }

            if ($frames === []) {
                // Short slices near EOF or low fps can make ffmpeg's `fps` filter emit 0 frames; always return at least 1 frame.
                $fallbackBytes = $this->extractSingleFrame($path, (int) round($startSec * 1000.0), $maxWidth);
                if ($fallbackBytes !== null) {
                    $frames[] = [
                        'at_ms' => (int) round(($startSec + ($duration / 2.0)) * 1000.0),
                        'mime' => 'image/jpeg',
                        'base64' => base64_encode($fallbackBytes),
                    ];
                }
            }

            return $frames;
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    /**
     * Extracts a single full-resolution keyframe at `$atMs` (also reused in Step 2 for MediaAsset captures).
     */
    public function extractSingleFrame(string $path, int $atMs, int $maxWidth = 1920): ?string
    {
        $sec = max(0.0, $atMs / 1000.0);
        $out = tempnam(sys_get_temp_dir(), 'vv_key_') . '.jpg';
        try {
            $this->runStderr([
                $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y',
                '-ss', number_format($sec, 3, '.', ''),
                '-i', $path,
                '-vf', sprintf("scale='min(%d,iw)':-2", max(320, $maxWidth)),
                '-frames:v', '1',
                '-q:v', '2',
                $out,
            ], 60);
            $bytes = @file_get_contents($out);
            if (!is_string($bytes) || $bytes === '') {
                // If `$atMs` landed at/after EOF, grab the final decodable frame instead of returning nothing.
                $this->runStderr([
                    $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y',
                    '-sseof', '-0.2',
                    '-i', $path,
                    '-vf', sprintf("scale='min(%d,iw)':-2", max(320, $maxWidth)),
                    '-frames:v', '1',
                    '-q:v', '2',
                    $out,
                ], 60);
                $bytes = @file_get_contents($out);
            }

            return is_string($bytes) && $bytes !== '' ? $bytes : null;
        } catch (RuntimeException) {
            return null;
        } finally {
            @unlink($out);
            @unlink(substr($out, 0, -4));
        }
    }

    /**
     * Extracts an audio segment over `[startSec, endSec]` strictly trimmed to the requested interval
     * for client-side `video_read` (OpenAI enforces <= 100 ms tolerance and accepts WAV or M4A/AAC).
     * Uses sample-exact 16kHz mono WAV for short slices (<= 20s, zero codec priming) and M4A/AAC for longer slices.
     *
     * @return array{mime:string,format:string,base64:string,start_ms:int,end_ms:int}|null
     */
    public function extractAudioSegment(string $path, float $startSec, float $endSec): ?array
    {
        $startSec = max(0.0, $startSec);
        $rawDuration = $endSec - $startSec;
        if ($rawDuration <= 0.02) {
            return null;
        }
        $duration = min(300.0, $rawDuration);
        $useWav = $duration <= 20.0;
        $ext = $useWav ? '.wav' : '.m4a';
        $out = tempnam(sys_get_temp_dir(), 'vv_aud_') . $ext;
        try {
            $args = [
                $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y',
                '-ss', number_format($startSec, 3, '.', ''),
                '-i', $path,
                '-t', number_format($duration, 3, '.', ''),
                '-vn', '-ac', '1', '-ar', '16000',
            ];
            if ($useWav) {
                $args[] = '-c:a';
                $args[] = 'pcm_s16le';
            } else {
                $args[] = '-c:a';
                $args[] = 'aac';
                $args[] = '-b:a';
                $args[] = '48k';
                $args[] = '-movflags';
                $args[] = '+faststart';
            }
            $args[] = $out;

            $this->runStderr($args, 90);
            $bytes = @file_get_contents($out);
            if (!is_string($bytes) || $bytes === '') {
                return null;
            }

            return [
                'mime' => $useWav ? 'audio/wav' : 'audio/mp4',
                'format' => $useWav ? 'wav' : 'm4a',
                'base64' => base64_encode($bytes),
                'start_ms' => (int) round($startSec * 1000.0),
                'end_ms' => (int) round(($startSec + $duration) * 1000.0),
            ];
        } catch (RuntimeException) {
            return null;
        } finally {
            @unlink($out);
            @unlink(substr($out, 0, -4));
        }
    }

    /**
     * Transcodes a lightened MP4 for OpenRouter base64 fallback (caller must unlink returned path).
     */
    public function transcodeLight(string $path, int $maxHeight = 720, int $fps = 5, int $maxBytes = 45 * 1024 * 1024): string
    {
        $light = tempnam(sys_get_temp_dir(), 'vv_light_') . '.mp4';
        try {
            $this->runStderr([
                $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y', '-i', $path,
                '-vf', sprintf("scale=-2:'min(%d,ih)'", $maxHeight),
                '-r', (string) max(1, min(15, $fps)),
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '30',
                '-c:a', 'aac', '-b:a', '64k', '-ac', '1', '-movflags', '+faststart',
                $light,
            ], 420);
            $size = (int) @filesize($light);
            if ($size <= 0) {
                throw new RuntimeException('La vidéo n’a pas pu être préparée.');
            }
            if ($size > $maxBytes) {
                // Retry at lower height & fps for long videos before giving up.
                $this->runStderr([
                    $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y', '-i', $path,
                    '-vf', "scale=-2:'min(480,ih)'",
                    '-r', '2',
                    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '34',
                    '-c:a', 'aac', '-b:a', '48k', '-ac', '1', '-movflags', '+faststart',
                    $light,
                ], 420);
                $size = (int) @filesize($light);
                if ($size <= 0 || $size > $maxBytes) {
                    throw new RuntimeException('La vidéo dépasse la limite de ce fournisseur ; activez le moteur OpenAI natif pour les vidéos longues.');
                }
            }
            @unlink(substr($light, 0, -4));

            return $light;
        } catch (\Throwable $e) {
            @unlink($light);
            @unlink(substr($light, 0, -4));
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array{duration:?float,size:?string,fps:?float,has_audio:bool,cuts:list<float>}
     */
    public static function parseProbeJson(array $data): array
    {
        $duration = isset($data['format']['duration']) && is_numeric($data['format']['duration'])
            ? (float) $data['format']['duration']
            : null;
        $size = null;
        $fps = null;
        $hasAudio = false;
        foreach ((array) ($data['streams'] ?? []) as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = (string) ($stream['codec_type'] ?? '');
            if ($type === 'video' && $size === null) {
                $w = (int) ($stream['width'] ?? 0);
                $h = (int) ($stream['height'] ?? 0);
                if ($w > 0 && $h > 0) {
                    $size = "{$w}x{$h}";
                }
                $rate = (string) ($stream['avg_frame_rate'] ?? $stream['r_frame_rate'] ?? '');
                if (preg_match('/^(\d+)\/(\d+)$/', $rate, $m) === 1 && (int) $m[2] > 0) {
                    $calc = (float) $m[1] / (float) $m[2];
                    if ($calc > 0 && $calc <= 240) {
                        $fps = round($calc, 2);
                    }
                }
            } elseif ($type === 'audio') {
                $hasAudio = true;
            }
        }

        return [
            'duration' => $duration,
            'size' => $size,
            'fps' => $fps,
            'has_audio' => $hasAudio,
            'cuts' => [],
        ];
    }

    /**
     * @return array{duration:?float,size:?string,fps:?float,has_audio:bool,cuts:list<float>}
     */
    public static function parseFfmpegLog(string $log): array
    {
        $duration = preg_match('/Duration: (\d+):(\d\d):(\d\d(?:\.\d+)?)/', $log, $d) === 1
            ? (int) $d[1] * 3600 + (int) $d[2] * 60 + (float) $d[3]
            : null;
        $size = preg_match('/Stream #\S+.*Video:.*?(\d{2,5}x\d{2,5})/', $log, $s) === 1 ? $s[1] : null;
        $fps = preg_match('/Stream #\S+.*Video:.*?(\d+(?:\.\d+)?)\s+fps/', $log, $f) === 1 ? (float) $f[1] : null;
        $hasAudio = preg_match('/Stream #\S+.*Audio:/', $log) === 1;
        preg_match_all('/\[Parsed_showinfo[^\]]*\].*?pts_time:\s*([\d.]+)/', $log, $c);
        $cuts = array_slice(
            array_values(array_unique(array_map(static fn(string $t): float => round((float) $t, 1), $c[1]))),
            0,
            self::MAX_CUTS,
        );

        return [
            'duration' => $duration,
            'size' => $size,
            'fps' => $fps,
            'has_audio' => $hasAudio,
            'cuts' => $cuts,
        ];
    }

    /** @param list<string> $command */
    private function runStdout(array $command, int $timeout): string
    {
        $out = (string) tempnam(sys_get_temp_dir(), 'ffout_');
        try {
            $exit = $this->exec($command, $out, '/dev/null', $timeout);
            if ($exit !== 0) {
                throw new RuntimeException('Erreur d’inspection vidéo.');
            }

            return (string) file_get_contents($out);
        } finally {
            @unlink($out);
        }
    }

    /** @param list<string> $command */
    private function runStderr(array $command, int $timeout, bool $allowNonZero = false): string
    {
        $err = (string) tempnam(sys_get_temp_dir(), 'fferr_');
        try {
            $exit = $this->exec($command, '/dev/null', $err, $timeout);
            if (!$allowNonZero && $exit !== 0) {
                throw new RuntimeException('La vidéo n’a pas pu être lue (format non reconnu ?).');
            }

            return (string) file_get_contents($err);
        } finally {
            @unlink($err);
        }
    }

    /** @param list<string> $command */
    private function exec(array $command, string $stdoutFile, string $stderrFile, int $timeout): int
    {
        $process = proc_open($command, [1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Impossible de lancer ffmpeg.');
        }
        $end = microtime(true) + $timeout;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $end) {
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('Le traitement vidéo local a dépassé le délai prévu.');
            }
            usleep(50_000);
        }
        proc_close($process);

        return (int) ($status['exitcode'] ?? 1);
    }

    private function ffmpeg(): string
    {
        return $this->ffmpeg ?: '/usr/bin/ffmpeg';
    }

    private function ffprobe(): string
    {
        $bin = $this->ffmpeg();

        return preg_replace('/ffmpeg$/', 'ffprobe', $bin) ?: '/usr/bin/ffprobe';
    }
}
