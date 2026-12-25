<?php

declare(strict_types=1);

namespace Agent\Application;

use RuntimeException;

/**
 * Measures real musical metadata from any generated MP3/WAV track:
 *   - exact duration_s
 *   - tempo (BPM) via onset-strength autocorrelation (75..165 BPM with harmonic reinforcement)
 *   - exact drop timestamp (`drop_s`) via sustained post-buildup RMS + bass surge contrast,
 *     snapped to the sharpest local transient
 *   - 1-second normalized energy curve (`0.0..1.0`) so Claude can see the musical arc
 *
 * Decodes MP3/OGG/FLAC via local `/usr/bin/ffmpeg` to 16 kHz mono PCM in < 0.3s, and supports
 * pure-PHP WAV decoding directly (so unit tests run cleanly without ffmpeg).
 */
class MusicAnalyzer
{
    private const ANALYSIS_SR = 16000;
    private const FFMPEG_BIN = '/usr/bin/ffmpeg';

    /**
     * @return array{
     *   duration_s:float,
     *   bpm:float,
     *   beat_s:float,
     *   sixteenth_s:float,
     *   drop_s:float,
     *   drop_strength:float,
     *   energy_curve:list<float>
     * }
     */
    public function analyzeBytes(string $audioBytes, string $ext = 'mp3'): array
    {
        $sr = self::ANALYSIS_SR;
        $samples = null;

        if ($ext === 'wav' && str_starts_with($audioBytes, 'RIFF')) {
            $decoded = self::decodeWavMono($audioBytes);
            if ($decoded !== null) {
                $samples = self::downsample($decoded['samples'], $decoded['sr'], self::ANALYSIS_SR);
            }
        }
        if ($samples === null) {
            $samples = $this->decodeViaFfmpeg($audioBytes, $ext);
        }
        if ($samples === null || count($samples) < 1600) {
            throw new RuntimeException('Impossible de décoder la piste musicale pour mesurer son BPM et son drop.');
        }

        return $this->analyzePcm($samples, $sr);
    }

    /**
     * Pure-PHP onset autocorrelation BPM & musical drop detector on normalized mono float PCM (`[-1, 1]`).
     *
     * @param list<float> $samples
     * @return array{
     *   duration_s:float,
     *   bpm:float,
     *   beat_s:float,
     *   sixteenth_s:float,
     *   drop_s:float,
     *   drop_strength:float,
     *   energy_curve:list<float>
     * }
     */
    public function analyzePcm(array $samples, int $sr = self::ANALYSIS_SR): array
    {
        $n = count($samples);
        $durationS = $n / max(1, $sr);
        $hop = max(1, (int) round($sr * 0.010)); // 10 ms hop -> 100 Hz control rate
        $win = max($hop, (int) round($sr * 0.020));
        $ctrlRate = $sr / $hop;
        $nFrames = (int) floor(max(0, $n - $win) / $hop) + 1;

        if ($nFrames < 20) {
            return [
                'duration_s' => round($durationS, 3),
                'bpm' => 120.0,
                'beat_s' => 0.5,
                'sixteenth_s' => 0.125,
                'drop_s' => round($durationS * 0.25, 3),
                'drop_strength' => 0.0,
                'energy_curve' => [],
            ];
        }

        // Single-pole 180 Hz low-pass filter to isolate kick & sub-bass energy cleanly.
        $alpha = (2.0 * M_PI * 180.0) / (2.0 * M_PI * 180.0 + $sr);
        $rms = [];
        $lowRms = [];
        $lp = 0.0;
        $sampleIdx = 0;

        for ($f = 0; $f < $nFrames; $f++) {
            $start = $f * $hop;
            $end = min($n, $start + $win);
            // Advance low-pass state smoothly up to start of frame if needed
            while ($sampleIdx < $start) {
                $lp += $alpha * ($samples[$sampleIdx] - $lp);
                $sampleIdx++;
            }
            $sumSq = 0.0;
            $lowSq = 0.0;
            $lpLocal = $lp;
            for ($k = $start; $k < $end; $k++) {
                $v = $samples[$k];
                $lpLocal += $alpha * ($v - $lpLocal);
                $sumSq += $v * $v;
                $lowSq += $lpLocal * $lpLocal;
                if ($k < $start + $hop) {
                    $lp = $lpLocal;
                    $sampleIdx = $k + 1;
                }
            }
            $cnt = max(1, $end - $start);
            $rms[] = sqrt($sumSq / $cnt);
            $lowRms[] = sqrt($lowSq / $cnt);
        }

        // Half-wave rectified energy + bass onset strength envelope
        $onset = [0.0];
        $onsetMean = 0.0;
        for ($i = 1; $i < $nFrames; $i++) {
            $dFull = max(0.0, $rms[$i] - $rms[$i - 1]);
            $dLow = max(0.0, $lowRms[$i] - $lowRms[$i - 1]);
            $o = $dFull + 1.6 * $dLow;
            $onset[] = $o;
            $onsetMean += $o;
        }
        $onsetMean /= max(1, $nFrames);
        $centered = [];
        for ($i = 0; $i < $nFrames; $i++) {
            $centered[] = max(0.0, $onset[$i] - $onsetMean * 0.5);
        }

        // Autocorrelation over musical tempo lags [75..165] BPM
        $minLag = max(10, (int) floor($ctrlRate * 60.0 / 165.0)); // ~36 frames
        $maxLag = min((int) floor($nFrames / 3), (int) ceil($ctrlRate * 60.0 / 75.0)); // ~80 frames
        $ac = [];
        for ($lag = $minLag; $lag <= $maxLag * 2 && $lag < $nFrames - 10; $lag++) {
            if ($lag > $maxLag && $lag < $minLag * 2) {
                continue;
            }
            $sum = 0.0;
            $lim = $nFrames - $lag;
            for ($i = 0; $i < $lim; $i++) {
                $sum += $centered[$i] * $centered[$i + $lag];
            }
            $ac[$lag] = $sum / max(1, $lim);
        }

        $bestLag = (int) round($ctrlRate * 60.0 / 120.0);
        $bestScore = -1.0;
        for ($lag = $minLag; $lag <= $maxLag; $lag++) {
            $base = $ac[$lag] ?? 0.0;
            $harm2 = $ac[$lag * 2] ?? 0.0;
            $bpmCand = ($ctrlRate * 60.0) / $lag;
            // Mild Gaussian prior centered on 120 BPM (sigma 35 BPM) to resolve half/double octave ties
            $prior = exp(-0.5 * (($bpmCand - 120.0) / 35.0) ** 2);
            $score = ($base + 0.40 * $harm2) * (0.72 + 0.28 * $prior);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestLag = $lag;
            }
        }

        // Parabolic interpolation around best lag for sub-frame BPM accuracy
        $refinedLag = (float) $bestLag;
        if (isset($ac[$bestLag - 1], $ac[$bestLag], $ac[$bestLag + 1])) {
            $y1 = $ac[$bestLag - 1];
            $y2 = $ac[$bestLag];
            $y3 = $ac[$bestLag + 1];
            $den = ($y1 - 2.0 * $y2 + $y3);
            if (abs($den) > 1e-12) {
                $delta = 0.5 * ($y1 - $y3) / $den;
                $refinedLag += max(-0.5, min(0.5, $delta));
            }
        }
        $bpm = $bestScore > 1e-8 ? round(max(72.0, min(170.0, ($ctrlRate * 60.0) / $refinedLag)), 2) : 120.0;
        $beatS = round(60.0 / $bpm, 4);
        $sixteenthS = round(15.0 / $bpm, 4);

        // Musical drop detection: strongest sustained post-buildup energy + bass jump
        $maxRms = max(1e-6, max($rms));
        $maxLow = max(1e-6, max($lowRms));
        $minDropF = (int) round(min(2.0, $durationS * 0.12) * $ctrlRate);
        $maxDropF = (int) round(max($minDropF + 10, ($durationS - 3.0) * $ctrlRate));
        $maxDropF = min($nFrames - 50, $maxDropF);

        $preWin = (int) round(2.0 * $ctrlRate);
        $postWin = (int) round(2.4 * $ctrlRate);
        $stepF = max(1, (int) round(0.10 * $ctrlRate));

        // Prefix sums for O(1) window means
        $prefRms = [0.0];
        $prefLow = [0.0];
        for ($i = 0; $i < $nFrames; $i++) {
            $prefRms[] = $prefRms[$i] + $rms[$i];
            $prefLow[] = $prefLow[$i] + $lowRms[$i];
        }

        $bestDropF = min($nFrames - 1, max($minDropF, (int) round(min(4.0, $durationS * 0.25) * $ctrlRate)));
        $bestDropScore = -1.0;

        for ($f = $minDropF; $f <= $maxDropF; $f += $stepF) {
            $preA = max(0, $f - $preWin);
            $preB = max($preA + 1, $f - (int) round(0.12 * $ctrlRate));
            $postA = $f;
            $postB = min($nFrames, $f + $postWin);
            $preMean = ($prefRms[$preB] - $prefRms[$preA]) / max(1, $preB - $preA) / $maxRms;
            $postMean = ($prefRms[$postB] - $prefRms[$postA]) / max(1, $postB - $postA) / $maxRms;
            $preLowMean = ($prefLow[$preB] - $prefLow[$preA]) / max(1, $preB - $preA) / $maxLow;
            $postLowMean = ($prefLow[$postB] - $prefLow[$postA]) / max(1, $postB - $postA) / $maxLow;

            $jumpFull = max(0.0, $postMean - $preMean);
            $jumpLow = max(0.0, $postLowMean - $preLowMean);
            // Weight sustained loudness after drop + contrast vs pre-drop buildup
            $score = ($jumpFull + 1.35 * $jumpLow) * (0.45 + 0.55 * $postMean);
            if ($score > $bestDropScore) {
                $bestDropScore = $score;
                $bestDropF = $f;
            }
        }

        // Snap coarse drop frame (+/- 0.25s) onto sharpest transient onset
        $snapRad = (int) round(0.25 * $ctrlRate);
        $snapA = max(1, $bestDropF - $snapRad);
        $snapB = min($nFrames - 1, $bestDropF + $snapRad);
        $snappedF = $bestDropF;
        $peakOnset = -1.0;
        for ($i = $snapA; $i <= $snapB; $i++) {
            if ($onset[$i] > $peakOnset) {
                $peakOnset = $onset[$i];
                $snappedF = $i;
            }
        }
        $dropS = round($snappedF / $ctrlRate, 3);

        // Compact 1-second energy curve (0.0..1.0) so Claude sees intro/buildup/drop/outro clearly
        $secCount = max(1, (int) ceil($durationS));
        $energyCurve = [];
        for ($s = 0; $s < min(90, $secCount); $s++) {
            $a = (int) round($s * $ctrlRate);
            $b = min($nFrames, (int) round(($s + 1) * $ctrlRate));
            if ($b <= $a) {
                break;
            }
            $m = ($prefRms[$b] - $prefRms[$a]) / ($b - $a) / $maxRms;
            $energyCurve[] = round(min(1.0, max(0.0, $m)), 2);
        }

        return [
            'duration_s' => round($durationS, 3),
            'bpm' => $bpm,
            'beat_s' => $beatS,
            'sixteenth_s' => $sixteenthS,
            'drop_s' => $dropS,
            'drop_strength' => round(max(0.0, $bestDropScore), 3),
            'energy_curve' => $energyCurve,
        ];
    }

    /**
     * @param list<float> $samples
     * @return list<float>
     */
    private static function downsample(array $samples, int $srcSr, int $dstSr): array
    {
        if ($srcSr <= $dstSr || $samples === []) {
            return $samples;
        }
        $ratio = $srcSr / $dstSr;
        $outLen = (int) floor(count($samples) / $ratio);
        $out = [];
        for ($i = 0; $i < $outLen; $i++) {
            $idx = (int) floor($i * $ratio);
            $out[] = $samples[$idx];
        }

        return $out;
    }

    /** @return list<float>|null */
    private function decodeViaFfmpeg(string $audioBytes, string $ext): ?array
    {
        if (!is_executable(self::FFMPEG_BIN)) {
            return null;
        }
        $safeExt = preg_match('/\A[a-z0-9]{2,5}\z/', $ext) === 1 ? $ext : 'mp3';
        $tmp = tempnam(sys_get_temp_dir(), 'lyria_ana_');
        if ($tmp === false) {
            return null;
        }
        $inPath = $tmp . '.' . $safeExt;
        @unlink($tmp);
        file_put_contents($inPath, $audioBytes);
        try {
            $cmd = [
                self::FFMPEG_BIN,
                '-hide_banner',
                '-loglevel', 'error',
                '-i', $inPath,
                '-ac', '1',
                '-ar', (string) self::ANALYSIS_SR,
                '-f', 's16le',
                'pipe:1',
            ];
            $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                return null;
            }
            fclose($pipes[0]);
            $pcm = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0 || !is_string($pcm) || strlen($pcm) < 3200) {
                return null;
            }
            $ints = unpack('s*', $pcm);
            if (!is_array($ints) || $ints === []) {
                return null;
            }
            $out = [];
            foreach ($ints as $s) {
                $out[] = $s / 32768.0;
            }

            return $out;
        } finally {
            @unlink($inPath);
        }
    }

    /**
     * @return array{sr:int,samples:list<float>}|null
     */
    private static function decodeWavMono(string $bytes): ?array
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
}
