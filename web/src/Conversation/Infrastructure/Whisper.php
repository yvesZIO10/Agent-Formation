<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Easy\Container\Attributes\Inject;
use RuntimeException;

/**
 * Speech to text on our own server: ffmpeg turns any audio or video into the
 * 16 kHz mono WAV that whisper.cpp reads, then whisper-cli writes the text.
 * Nothing is sent anywhere. Built into the image (Dockerfile, whisper-builder).
 *
 * ponytail: one transcription at a time per PHP worker, on the CPU. A queue
 * and a dedicated worker when long videos arrive in numbers.
 */
class Whisper
{
    private const SECONDS = 290;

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

    /** The words of an audio or video file, in the language spoken. */
    public function transcribe(string $path): string
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException("La transcription n'est pas disponible sur ce serveur.");
        }
        $base = tempnam(sys_get_temp_dir(), 'whisper');
        $wav = $base . '.wav';
        try {
            $this->run([$this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y', '-i', $path, '-ar', '16000', '-ac', '1', '-f', 'wav', $wav]);
            $this->run([$this->binary(), '-m', $this->model(), '-f', $wav, '-l', 'auto', '-nt', '-otxt', '-of', $base]);

            return trim((string) @file_get_contents($base . '.txt'));
        } finally {
            @unlink($base);
            @unlink($wav);
            @unlink($base . '.txt');
        }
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
            usleep(100_000);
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
