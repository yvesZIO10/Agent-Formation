<?php

declare(strict_types=1);

namespace Ai\Application\Voice;

use InvalidArgumentException;

/** A spoken text, as WAV, how long it lasts, and what it cost when the provider says so. */
final readonly class Speech
{
    private function __construct(public string $wav, public int $durationMs, public ?int $costMicroUsd = null)
    {
    }

    /** The same sound, with what the provider reported it cost (millionths of a dollar). */
    public function withCost(int $microUsd): self
    {
        return new self($this->wav, $this->durationMs, $microUsd);
    }

    /** A WAV file: its length comes from its own header. */
    public static function fromWav(string $wav): self
    {
        if (strlen($wav) < 44 || !str_starts_with($wav, 'RIFF') || substr($wav, 8, 4) !== 'WAVE') {
            throw new InvalidArgumentException('Not a WAV file.');
        }
        $byteRate = 0;
        $data = null;
        for ($at = 12; $at + 8 <= strlen($wav);) {
            $id = substr($wav, $at, 4);
            $size = unpack('V', substr($wav, $at + 4, 4))[1];
            if ($id === 'fmt ') {
                $byteRate = unpack('V', substr($wav, $at + 16, 4))[1];
            } elseif ($id === 'data') {
                // A streamed WAV may say 0 or more than it holds: what is there counts.
                $data = min($size === 0 || $size === 0xFFFFFFFF ? PHP_INT_MAX : $size, strlen($wav) - $at - 8);
                break;
            }
            $at += 8 + $size + ($size % 2);
        }
        if ($byteRate < 1 || $data === null) {
            throw new InvalidArgumentException('A WAV file without its format or its data.');
        }

        return new self($wav, (int) round($data * 1000 / $byteRate));
    }

    /** Raw signed 16-bit little-endian PCM, made into a WAV. */
    public static function fromPcm(string $pcm, int $rate, int $channels = 1): self
    {
        $byteRate = $rate * $channels * 2;
        $header = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, $channels, $rate, $byteRate, $channels * 2, 16)
            . 'data' . pack('V', strlen($pcm));

        return self::fromWav($header . $pcm);
    }
}
