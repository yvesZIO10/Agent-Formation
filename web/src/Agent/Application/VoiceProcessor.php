<?php

declare(strict_types=1);

namespace Agent\Application;

/**
 * Pure-PHP WAV PCM processor + local whisper-cli per-segment word aligner:
 *   1) Trims pauses > 280 ms down to 200 ms with smooth 12 ms cosine crossfades.
 *   2) Brings each spoken phrase 85% of the way toward the median RMS level, ramping gain ONLY in pauses.
 *   3) Splits at pauses >= 100 ms, runs /usr/local/bin/whisper-cli on each segment separately,
 *      and aligns each segment's first word directly to its measured acoustic onset.
 */
class VoiceProcessor
{
    public const WHISPER_BIN = '/usr/local/bin/whisper-cli';
    public const WHISPER_MODEL = '/opt/whisper/ggml-small.bin';

    /**
     * @return array{sr:int,samples:list<float>}|null
     */
    public function decodeWavMono(string $bytes): ?array
    {
        if (strlen($bytes) < 44 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WAVE') {
            return null;
        }
        $pos = 12;
        $len = strlen($bytes);
        $sr = 24000;
        $channels = 1;
        $bits = 16;
        $data = null;
        while ($pos + 8 <= $len) {
            $id = substr($bytes, $pos, 4);
            $sz = unpack('V', substr($bytes, $pos + 4, 4))[1];
            $pos += 8;
            if ($id === 'fmt ' && $sz >= 16 && $pos + $sz <= $len) {
                $fmt = unpack('vaudioFormat/vchannels/VsampleRate/VbyteRate/vblockAlign/vbits', substr($bytes, $pos, 16));
                if (($fmt['audioFormat'] ?? 0) !== 1) {
                    return null;
                }
                $channels = max(1, (int) $fmt['channels']);
                $sr = max(8000, (int) $fmt['sampleRate']);
                $bits = (int) $fmt['bits'];
            } elseif ($id === 'data') {
                $data = substr($bytes, $pos, min($sz, $len - $pos));
                break;
            }
            $pos += $sz + ($sz % 2);
        }
        if ($data === null || $bits !== 16 || strlen($data) < 2) {
            return null;
        }
        $ints = unpack('s*', $data);
        if (!is_array($ints) || $ints === []) {
            return null;
        }
        $raw = array_values($ints);
        $samples = [];
        if ($channels === 1) {
            foreach ($raw as $v) {
                $samples[] = $v / 32768.0;
            }
        } else {
            $count = intdiv(count($raw), $channels);
            for ($i = 0; $i < $count; $i++) {
                $sum = 0.0;
                for ($c = 0; $c < $channels; $c++) {
                    $sum += $raw[$i * $channels + $c];
                }
                $samples[] = ($sum / $channels) / 32768.0;
            }
        }

        return ['sr' => $sr, 'samples' => $samples];
    }

    /** @param list<float> $samples */
    public function encodeWavMono(int $sr, array $samples): string
    {
        $n = count($samples);
        $dataSize = $n * 2;
        $header = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $sr, $sr * 2, 2, 16)
            . 'data' . pack('V', $dataSize);
        $pcm = '';
        $chunk = [];
        foreach ($samples as $v) {
            $clamped = max(-0.999, min(0.999, $v));
            $chunk[] = (int) round($clamped * 32767.0);
            if (count($chunk) >= 8192) {
                $pcm .= pack('s*', ...$chunk);
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            $pcm .= pack('s*', ...$chunk);
        }

        return $header . $pcm;
    }

    /**
     * Shortens pauses > 280 ms to 200 ms and levels phrases 85% toward median RMS inside pauses.
     *
     * @return array{wav:string,duration_ms:int,trimmed_pauses:int,segments:list<array{start_ms:int,end_ms:int,onset_ms:int}>}
     */
    public function processWav(string $wavBytes, bool $trimPauses = true, bool $levelPhrases = true): array
    {
        $decoded = $this->decodeWavMono($wavBytes);
        if ($decoded === null || $decoded['samples'] === []) {
            return ['wav' => $wavBytes, 'duration_ms' => 0, 'trimmed_pauses' => 0, 'segments' => []];
        }
        $sr = $decoded['sr'];
        $x = $decoded['samples'];
        $trimmedCount = 0;

        if ($trimPauses) {
            [$x, $trimmedCount] = $this->trimLongPauses($x, $sr, 0.28, 0.20);
        }
        $phrases = $this->detectPhrases($x, $sr, 0.10);
        if ($levelPhrases && count($phrases) >= 2) {
            $x = $this->levelPhrasesInPauses($x, $phrases);
        }

        $segments = [];
        foreach ($phrases as [$ps, $pe]) {
            $relOnset = $this->measureOnset($x, $ps, $pe, $sr);
            $segments[] = [
                'start_ms' => (int) round(($ps / $sr) * 1000),
                'end_ms' => (int) round(($pe / $sr) * 1000),
                'onset_ms' => (int) round((($ps + $relOnset) / $sr) * 1000),
            ];
        }

        return [
            'wav' => $this->encodeWavMono($sr, $x),
            'duration_ms' => (int) round((count($x) / $sr) * 1000),
            'trimmed_pauses' => $trimmedCount,
            'segments' => $segments,
        ];
    }

    /**
     * Splits WAV at pauses >= 100 ms, runs whisper-cli per segment, and aligns first word to measured onset.
     *
     * @return list<array{word:string,start_ms:int,end_ms:int,start:float,end:float}>
     */
    public function alignWords(string $wavBytes, string $language = 'en', int $offsetMs = 0, ?string $fallbackText = null): array
    {
        $decoded = $this->decodeWavMono($wavBytes);
        if ($decoded === null || $decoded['samples'] === []) {
            return [];
        }
        $sr = $decoded['sr'];
        $x = $decoded['samples'];
        $phrases = $this->detectPhrases($x, $sr, 0.10);
        if ($phrases === []) {
            $phrases = [[0, count($x)]];
        }

        $hasWhisper = is_executable(self::WHISPER_BIN) && is_file(self::WHISPER_MODEL);
        if (!$hasWhisper) {
            return $this->linearFallbackWords($fallbackText, $phrases, $sr, $offsetMs);
        }

        $tmpDir = sys_get_temp_dir() . '/whisper_align_' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true)) {
            return $this->linearFallbackWords($fallbackText, $phrases, $sr, $offsetMs);
        }

        $lang = preg_match('/\A[a-z]{2}\z/', $language) === 1 ? $language : 'auto';
        $words = [];
        try {
            foreach ($phrases as $idx => [$ps, $pe]) {
                $segLen = $pe - $ps;
                if ($segLen < (int) ($sr * 0.04)) {
                    continue;
                }
                $relOnset = $this->measureOnset($x, $ps, $pe, $sr);
                $onsetS = ($ps + $relOnset) / $sr;
                $segStartS = $ps / $sr;
                $segEndS = $pe / $sr;

                // Slice segment with 80ms silence padding and resample cleanly to 16 kHz mono for whisper-cli
                $padN = (int) round(0.08 * $sr);
                $segSamples = array_merge(
                    array_fill(0, $padN, 0.0),
                    array_slice($x, $ps, $segLen),
                    array_fill(0, $padN, 0.0),
                );
                $seg16k = $this->resampleMono($segSamples, $sr, 16000);
                $wavPath = "{$tmpDir}/seg_{$idx}.wav";
                file_put_contents($wavPath, $this->encodeWavMono(16000, $seg16k));

                $cmd = sprintf(
                    '%s -m %s -l %s -ojf -ml 1 -of %s %s >/dev/null 2>&1',
                    escapeshellarg(self::WHISPER_BIN),
                    escapeshellarg(self::WHISPER_MODEL),
                    escapeshellarg($lang),
                    escapeshellarg($wavPath),
                    escapeshellarg($wavPath),
                );
                exec($cmd, $outLines, $exitCode);
                $jsonPath = $wavPath . '.json';
                if ($exitCode !== 0 || !is_file($jsonPath)) {
                    continue;
                }
                $parsed = json_decode((string) file_get_contents($jsonPath), true);
                if (!is_array($parsed)) {
                    continue;
                }
                $segWords = $this->extractSegmentWords($parsed);
                if ($segWords === []) {
                    continue;
                }
                $shift = $onsetS - $segWords[0]['t0'];
                foreach ($segWords as $sw) {
                    $ws = max($segStartS, $sw['t0'] + $shift);
                    if ($ws > $segEndS + 0.03) {
                        continue; // Ignore post-segment Whisper hallucinations
                    }
                    $we = min($segEndS + 0.04, max($ws + 0.05, $sw['t1'] + $shift));
                    $display = rtrim($sw['word'], '.');
                    if ($display === '') {
                        continue;
                    }
                    $ms0 = $offsetMs + (int) round($ws * 1000);
                    $ms1 = $offsetMs + (int) round($we * 1000);
                    $words[] = [
                        'word' => $display,
                        'start_ms' => $ms0,
                        'end_ms' => max($ms0 + 40, $ms1),
                        'start' => round($ms0 / 1000.0, 4),
                        'end' => round(max($ms0 + 40, $ms1) / 1000.0, 4),
                    ];
                }
            }
        } finally {
            foreach (glob("{$tmpDir}/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        if ($words === [] && $fallbackText !== null) {
            return $this->linearFallbackWords($fallbackText, $phrases, $sr, $offsetMs);
        }

        return $words;
    }

    /** @param array<string,mixed> $parsed @return list<array{word:string,t0:float,t1:float}> */
    private function extractSegmentWords(array $parsed): array
    {
        $raw = [];
        foreach (is_array($parsed['transcription'] ?? null) ? $parsed['transcription'] : [] as $item) {
            $cur = '';
            $t0 = null;
            $t1 = null;
            foreach (is_array($item['tokens'] ?? null) ? $item['tokens'] : [] as $tok) {
                $txt = (string) ($tok['text'] ?? '');
                if ($txt === '' || (str_starts_with($txt, '[_') && str_ends_with($txt, ']'))) {
                    continue;
                }
                $from = ((int) ($tok['offsets']['from'] ?? 0)) / 1000.0;
                $to = ((int) ($tok['offsets']['to'] ?? 0)) / 1000.0;
                if (str_starts_with($txt, ' ') && trim($cur) !== '') {
                    $raw[] = ['word' => trim($cur), 't0' => $t0 ?? $from, 't1' => max($t1 ?? $to, ($t0 ?? $from) + 0.05)];
                    $cur = $txt;
                    $t0 = $from;
                    $t1 = $to;
                } else {
                    if ($t0 === null) {
                        $t0 = $from;
                    }
                    $cur .= $txt;
                    $t1 = max($t1 ?? $to, $to);
                }
            }
            if (trim($cur) !== '') {
                $raw[] = ['word' => trim($cur), 't0' => $t0 ?? 0.0, 't1' => max($t1 ?? 0.05, ($t0 ?? 0.0) + 0.05)];
            }
        }
        $clean = [];
        foreach ($raw as $r) {
            $upper = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $r['word']) ?? '');
            if ($upper === '' || $upper === 'BLANKAUDIO') {
                continue;
            }
            $clean[] = $r;
        }

        return $clean;
    }

    /** @param list<float> $x @return list<array{0:int,1:int}> */
    private function detectSilenceRuns(array $x, int $sr, float $threshDb = -38.0): array
    {
        $n = count($x);
        $hop = max(1, (int) round($sr * 0.010));
        $win = max(1, (int) round($sr * 0.020));
        $threshSq = pow(10.0, $threshDb / 10.0);
        $runs = [];
        $inRun = false;
        $start = 0;
        for ($i = 0; $i + $win <= $n; $i += $hop) {
            $sum = 0.0;
            for ($k = 0; $k < $win; $k++) {
                $v = $x[$i + $k];
                $sum += $v * $v;
            }
            $silent = ($sum / $win) < $threshSq;
            if ($silent && !$inRun) {
                $inRun = true;
                $start = $i;
            } elseif (!$silent && $inRun) {
                $inRun = false;
                $runs[] = [$start, min($n, $i + intdiv($win, 2))];
            }
        }
        if ($inRun) {
            $runs[] = [$start, $n];
        }

        return $runs;
    }

    /** @param list<float> $x @return array{0:list<float>,1:int} */
    private function trimLongPauses(array $x, int $sr, float $maxPauseS, float $targetPauseS): array
    {
        $n = count($x);
        $runs = $this->detectSilenceRuns($x, $sr);
        $leadEnd = 0;
        if ($runs !== [] && $runs[0][0] === 0) {
            $leadEnd = max(0, $runs[0][1] - (int) round(0.05 * $sr));
        }
        $tailStart = $n;
        if ($runs !== [] && $runs[count($runs) - 1][1] >= $n - (int) round(0.02 * $sr)) {
            $tailStart = min($n, $runs[count($runs) - 1][0] + (int) round(0.08 * $sr));
        }
        if ($tailStart > $leadEnd) {
            $x = array_slice($x, $leadEnd, $tailStart - $leadEnd);
        }

        $runs = $this->detectSilenceRuns($x, $sr);
        $n = count($x);
        $maxN = (int) round($maxPauseS * $sr);
        $targetN = (int) round($targetPauseS * $sr);
        $xfade = (int) round(0.012 * $sr);
        $out = [];
        $pos = 0;
        $trimmed = 0;
        foreach ($runs as [$s, $e]) {
            if ($s <= (int) round(0.03 * $sr) || $e >= $n - (int) round(0.03 * $sr)) {
                continue;
            }
            if (($e - $s) > $maxN) {
                $keepL = intdiv($targetN, 2);
                $keepR = $targetN - $keepL;
                $leftEnd = $s + $keepL;
                $rightStart = $e - $keepR;
                for ($i = $pos; $i < $leftEnd; $i++) {
                    $out[] = $x[$i];
                }
                if ($xfade > 0 && count($out) >= $xfade && $rightStart + $xfade < $n) {
                    $base = count($out) - $xfade;
                    for ($k = 0; $k < $xfade; $k++) {
                        $u = 0.5 * (1.0 - cos(M_PI * $k / $xfade));
                        $out[$base + $k] = $out[$base + $k] * (1.0 - $u) + $x[$rightStart + $k] * $u;
                    }
                    $pos = $rightStart + $xfade;
                } else {
                    $pos = $rightStart;
                }
                $trimmed++;
            }
        }
        for ($i = $pos; $i < $n; $i++) {
            $out[] = $x[$i];
        }

        return [$out, $trimmed];
    }

    /** @param list<float> $x @return list<array{0:int,1:int}> */
    private function detectPhrases(array $x, int $sr, float $minPauseS): array
    {
        $n = count($x);
        $minN = (int) round($minPauseS * $sr);
        $runs = $this->detectSilenceRuns($x, $sr);
        $phrases = [];
        $cur = 0;
        foreach ($runs as [$s, $e]) {
            if (($e - $s) >= $minN && $s > (int) round(0.02 * $sr) && $e < $n - (int) round(0.02 * $sr)) {
                if ($s > $cur + (int) round(0.04 * $sr)) {
                    $phrases[] = [$cur, $s];
                }
                $cur = $e;
            }
        }
        if ($n > $cur + (int) round(0.04 * $sr)) {
            $phrases[] = [$cur, $n];
        }

        return $phrases;
    }

    /** @param list<float> $x @param list<array{0:int,1:int}> $phrases @return list<float> */
    private function levelPhrasesInPauses(array $x, array $phrases): array
    {
        $rmsList = [];
        foreach ($phrases as [$ps, $pe]) {
            $sum = 0.0;
            $cnt = 0;
            for ($i = $ps; $i < $pe; $i++) {
                if (abs($x[$i]) > 0.012) {
                    $sum += $x[$i] * $x[$i];
                    $cnt++;
                }
            }
            $rmsList[] = $cnt > 50 ? sqrt($sum / $cnt) : 0.05;
        }
        $sorted = $rmsList;
        sort($sorted);
        $mid = intdiv(count($sorted), 2);
        $median = $sorted[$mid] ?? 0.08;
        $gains = [];
        foreach ($rmsList as $r) {
            $target = $r + 0.85 * ($median - $r);
            $gains[] = max(0.5, min(2.0, $target / max($r, 1e-5)));
        }

        $n = count($x);
        $y = $x;
        $pCount = count($phrases);
        for ($p = 0; $p < $pCount; $p++) {
            [$ps, $pe] = $phrases[$p];
            $g = $gains[$p];
            if ($p === 0 && $ps > 0) {
                for ($i = 0; $i < $ps; $i++) {
                    $y[$i] *= $g;
                }
            }
            for ($i = $ps; $i < $pe; $i++) {
                $y[$i] *= $g;
            }
            if ($p < $pCount - 1) {
                $nextPs = $phrases[$p + 1][0];
                $nextG = $gains[$p + 1];
                $span = max(1, $nextPs - $pe);
                for ($i = $pe; $i < $nextPs; $i++) {
                    $u = ($i - $pe) / $span;
                    $y[$i] *= $g + ($nextG - $g) * $u;
                }
            } elseif ($pe < $n) {
                for ($i = $pe; $i < $n; $i++) {
                    $y[$i] *= $g;
                }
            }
        }

        $pk = 1e-6;
        foreach ($y as $v) {
            $a = abs($v);
            if ($a > $pk) {
                $pk = $a;
            }
        }
        if ($pk > 0.88) {
            $sc = 0.88 / $pk;
            foreach ($y as $i => $v) {
                $y[$i] = $v * $sc;
            }
        }

        return $y;
    }

    /** @param list<float> $x */
    private function measureOnset(array $x, int $ps, int $pe, int $sr): int
    {
        $hop = max(1, (int) round(0.005 * $sr));
        $win = max(1, (int) round(0.010 * $sr));
        for ($i = $ps; $i + $win <= $pe; $i += $hop) {
            $sum = 0.0;
            for ($k = 0; $k < $win; $k++) {
                $v = $x[$i + $k];
                $sum += $v * $v;
            }
            if (sqrt($sum / $win) >= 0.015) {
                return $i - $ps;
            }
        }

        return 0;
    }

    /** @param list<float> $samples @return list<float> */
    private function resampleMono(array $samples, int $fromSr, int $toSr): array
    {
        if ($fromSr === $toSr || $samples === []) {
            return $samples;
        }
        $nIn = count($samples);
        $nOut = max(1, (int) round($nIn * ($toSr / $fromSr)));
        $ratio = ($nIn - 1) / max(1, $nOut - 1);
        $out = [];
        for ($i = 0; $i < $nOut; $i++) {
            $pos = $i * $ratio;
            $idx = (int) floor($pos);
            $frac = $pos - $idx;
            $a = $samples[$idx];
            $b = $samples[min($nIn - 1, $idx + 1)];
            $out[] = $a + ($b - $a) * $frac;
        }

        return $out;
    }

    /**
     * @param list<array{0:int,1:int}> $phrases
     * @return list<array{word:string,start_ms:int,end_ms:int,start:float,end:float}>
     */
    private function linearFallbackWords(?string $text, array $phrases, int $sr, int $offsetMs): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }
        $tokens = array_values(array_filter(preg_split('/\s+/u', trim($text)) ?: [], static fn(string $w): bool => rtrim($w, '.') !== ''));
        if ($tokens === []) {
            return [];
        }
        $startS = $phrases[0][0] / $sr;
        $endS = $phrases[count($phrases) - 1][1] / $sr;
        $totalDur = max(0.2, $endS - $startS);
        $totalChars = max(1, array_sum(array_map('mb_strlen', $tokens)));
        $cursor = $startS;
        $out = [];
        foreach ($tokens as $tok) {
            $d = $totalDur * (mb_strlen($tok) / $totalChars);
            $ms0 = $offsetMs + (int) round($cursor * 1000);
            $ms1 = $offsetMs + (int) round(($cursor + $d) * 1000);
            $out[] = [
                'word' => rtrim($tok, '.'),
                'start_ms' => $ms0,
                'end_ms' => max($ms0 + 40, $ms1),
                'start' => round($ms0 / 1000.0, 4),
                'end' => round(max($ms0 + 40, $ms1) / 1000.0, 4),
            ];
            $cursor += $d;
        }

        return $out;
    }
}
