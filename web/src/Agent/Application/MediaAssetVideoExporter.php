<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Easy\Container\Attributes\Inject;
use RuntimeException;
use Throwable;

/**
 * Materializes any rendered MediaAssetEntity (2D HyperFrames lesson, Studio film,
 * encrypted HLS filmed OpenScreen tutorial, or raw capture source) into a local
 * temporary MP4 file so the Video Vision Engine can watch and listen to the exact
 * final output on demand.
 */
class MediaAssetVideoExporter
{
    private const REMUX_TIMEOUT_SECONDS = 120;
    private const STREAM_CHUNK_BYTES = 1048576;

    public function __construct(
        private MediaStore $store,
        private MediaPlayback $playback,
        #[Inject('option.whisper.ffmpeg')]
        private ?string $ffmpeg = null,
    ) {
    }

    /**
     * Exports the best playable MP4 representation of `$asset` into a temporary file.
     * Caller owns the returned path and MUST unlink it once consumed.
     */
    public function exportToTempMp4(MediaAssetEntity $asset): string
    {
        if (!$this->store->isConfigured()) {
            throw new RuntimeException('Le stockage vidéo n’est pas configuré sur cette instance.');
        }

        $output = $asset->getOutput();
        $hlsPrefix = $asset->prefix() . 'hls/';

        // 1. Direct rendered MP4 (2D HyperFrames lessons, Studio films, downloadable exports).
        $mp4Name = is_string($output['mp4'] ?? null) ? trim($output['mp4']) : '';
        if ($mp4Name !== '' && preg_match(MediaJobs::FILE_NAME, $mp4Name) === 1) {
            $tmp = $this->tempMp4Path();
            if ($this->streamKeyToFile($hlsPrefix . $mp4Name, $tmp)) {
                return $tmp;
            }
            @unlink($tmp);
        }

        // 2. Lossless HLS -> MP4 remux (all filmed OpenScreen tutorials with voice-over,
        //    intro/outro cartons, zooms, and burned subtitles).
        $renditions = is_array($output['renditions'] ?? null) ? $output['renditions'] : [];
        $chosen = self::selectRendition($renditions);
        if ($chosen !== null) {
            try {
                return $this->remuxHlsToMp4($asset, $chosen['playlist']);
            } catch (Throwable) {
                // Fall back to source video below if HLS remux fails.
            }
        }

        // 3. Fallback to the raw uploaded/captured source video.
        $sourceKey = trim($asset->sourceKey());
        if ($sourceKey !== '') {
            $tmp = $this->tempMp4Path();
            if ($this->streamKeyToFile($sourceKey, $tmp)) {
                return $tmp;
            }
            @unlink($tmp);
        }

        throw new RuntimeException('Aucune piste vidéo lisible n’est disponible pour cet élément.');
    }

    /**
     * Selects the best HLS rendition for QA: prefers >= 720p closest to 720p
     * (sharp UI legibility with fast upload), falling back to highest available.
     *
     * @param array<mixed> $renditions
     * @return array{playlist:string,height:int,bandwidth:int}|null
     */
    public static function selectRendition(array $renditions): ?array
    {
        $valid = [];
        foreach ($renditions as $row) {
            if (!is_array($row)) {
                continue;
            }
            $playlist = is_string($row['playlist'] ?? null) ? trim($row['playlist']) : '';
            if ($playlist === '' || preg_match(MediaJobs::FILE_NAME, $playlist) !== 1) {
                continue;
            }
            $valid[] = [
                'playlist' => $playlist,
                'height' => max(0, (int) ($row['height'] ?? 0)),
                'bandwidth' => max(0, (int) ($row['bandwidth'] ?? 0)),
            ];
        }

        if ($valid === []) {
            return null;
        }

        $hd = array_values(array_filter($valid, static fn(array $r): bool => $r['height'] >= 720));
        if ($hd !== []) {
            usort($hd, static fn(array $a, array $b): int => ($a['height'] <=> $b['height']) ?: ($b['bandwidth'] <=> $a['bandwidth']));

            return $hd[0];
        }

        usort($valid, static fn(array $a, array $b): int => ($b['height'] <=> $a['height']) ?: ($b['bandwidth'] <=> $a['bandwidth']));

        return $valid[0];
    }

    /**
     * Rewrites an HLS rendition playlist so its AES-128 key points to a local file
     * and collects every safe segment filename referenced by the playlist.
     *
     * @return array{playlist:string,segments:list<string>,encrypted:bool}
     */
    public static function rewriteLocalPlaylist(string $rawPlaylist, string $keyFile = 'key.bin'): array
    {
        $lines = [];
        $segments = [];
        $seen = [];
        $encrypted = false;

        foreach (preg_split('/\R/', $rawPlaylist) ?: [] as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#EXT-X-KEY')) {
                $encrypted = true;
                $line = (string) preg_replace('/URI="[^"]*"/', 'URI="' . $keyFile . '"', $line);
                $lines[] = $line;
                continue;
            }
            if (str_starts_with($line, '#')) {
                $lines[] = $line;
                continue;
            }
            if (preg_match(MediaJobs::FILE_NAME, $line) !== 1) {
                continue;
            }
            $lines[] = $line;
            if (!isset($seen[$line])) {
                $seen[$line] = true;
                $segments[] = $line;
            }
        }

        return [
            'playlist' => implode("\n", $lines) . "\n",
            'segments' => $segments,
            'encrypted' => $encrypted,
        ];
    }

    private function remuxHlsToMp4(MediaAssetEntity $asset, string $playlistName): string
    {
        $hlsPrefix = $asset->prefix() . 'hls/';
        $rawPlaylist = $this->store->read($hlsPrefix . $playlistName);
        if (trim($rawPlaylist) === '') {
            throw new RuntimeException('La playlist HLS est vide.');
        }

        $parsed = self::rewriteLocalPlaylist($rawPlaylist, 'key.bin');
        if ($parsed['segments'] === []) {
            throw new RuntimeException('La playlist HLS ne contient aucun segment vidéo.');
        }

        $workDir = sys_get_temp_dir() . '/demobox-hls-qa-' . bin2hex(random_bytes(8));
        if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            throw new RuntimeException('Impossible de créer le dossier temporaire de lecture HLS.');
        }

        $outMp4 = $this->tempMp4Path();
        try {
            if ($parsed['encrypted']) {
                $keyBytes = $this->playback->key($asset);
                if (strlen($keyBytes) !== 16) {
                    throw new RuntimeException('La clé de déchiffrement HLS est invalide.');
                }
                if (file_put_contents($workDir . '/key.bin', $keyBytes) === false) {
                    throw new RuntimeException('Impossible d’écrire la clé HLS temporaire.');
                }
            }

            foreach ($parsed['segments'] as $segment) {
                $segPath = $workDir . '/' . $segment;
                if (!$this->streamKeyToFile($hlsPrefix . $segment, $segPath)) {
                    throw new RuntimeException("Segment HLS introuvable : {$segment}");
                }
            }

            $localPlaylist = $workDir . '/playlist.m3u8';
            if (file_put_contents($localPlaylist, $parsed['playlist']) === false) {
                throw new RuntimeException('Impossible d’écrire la playlist HLS locale.');
            }

            $cmd = [
                $this->ffmpegBin(),
                '-nostdin',
                '-hide_banner',
                '-loglevel', 'error',
                '-y',
                '-allowed_extensions', 'ALL',
                '-protocol_whitelist', 'file,crypto,data',
                '-i', 'playlist.m3u8',
                '-c', 'copy',
                '-movflags', '+faststart',
                $outMp4,
            ];

            $this->runFfmpeg($cmd, $workDir);

            if (!is_file($outMp4) || (int) @filesize($outMp4) <= 0) {
                throw new RuntimeException('Le remuxage MP4 a produit un fichier vide.');
            }

            return $outMp4;
        } catch (Throwable $e) {
            @unlink($outMp4);
            throw $e;
        } finally {
            self::removeDir($workDir);
        }
    }

    private function streamKeyToFile(string $key, string $destination): bool
    {
        $streamed = $this->store->stream($key);
        if ($streamed === null) {
            return false;
        }
        $out = fopen($destination, 'wb');
        if ($out === false) {
            return false;
        }
        $written = 0;
        try {
            $body = $streamed['body'];
            while (!$body->eof()) {
                $chunk = $body->read(self::STREAM_CHUNK_BYTES);
                if ($chunk === '') {
                    break;
                }
                $bytes = fwrite($out, $chunk);
                if ($bytes === false) {
                    return false;
                }
                $written += $bytes;
            }
        } finally {
            fclose($out);
        }

        return $written > 0;
    }

    /** @param list<string> $command */
    private function runFfmpeg(array $command, string $cwd): void
    {
        $outFile = $cwd . '/ffmpeg.out';
        $errFile = $cwd . '/ffmpeg.err';
        $process = proc_open(
            $command,
            [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            $cwd,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Impossible de démarrer ffmpeg pour le contrôle qualité.');
        }

        $deadline = microtime(true) + self::REMUX_TIMEOUT_SECONDS;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('La préparation MP4 de la vidéo a dépassé le délai prévu.');
            }
            usleep(50_000);
        }
        proc_close($process);

        if ($status['exitcode'] !== 0) {
            $err = trim((string) @file_get_contents($errFile));
            throw new RuntimeException('Échec du remuxage MP4 pour le contrôle qualité' . ($err !== '' ? ' : ' . mb_substr($err, 0, 220) : '.'));
        }
    }

    private function ffmpegBin(): string
    {
        return $this->ffmpeg ?: '/usr/bin/ffmpeg';
    }

    private function tempMp4Path(): string
    {
        return sys_get_temp_dir() . '/demobox-qa-' . bin2hex(random_bytes(8)) . '.mp4';
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = @scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_dir($path)) {
                    self::removeDir($path);
                } else {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }
}
