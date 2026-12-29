<?php

declare(strict_types=1);

namespace Assistant\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use ZipArchive;

/**
 * The text of a file of a course, for the assistant (lot 7, PR 4): a PDF page by page (pdftotext), a Word file
 * paragraph by paragraph (its XML, read from the archive), and the words of a video or a sound with their times
 * (its audio taken out by ffmpeg, then transcribed by OpenAI, the founder's choice). Each command runs without a
 * shell, within a time limit.
 */
final class FileTexts
{
    /** The only one that gives the time of each sentence. */
    public const TRANSCRIPTION_MODEL = 'whisper-1';
    /** OpenAI takes 25 MB at most: at 32 kb/s in mono, a little more than an hour and a half. */
    public const MAX_AUDIO_BYTES = 25 * 1024 * 1024;
    /** whisper-1: 0.006 USD a minute, 100 micro-dollars a second. */
    public const MICRO_USD_PER_SECOND = 100;
    private const SECONDS = 600;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openai.api_key')]
        private ?string $apiKey = null,
        #[Inject('option.whisper.ffmpeg')]
        private ?string $ffmpeg = null,
        private string $pdftotext = '/usr/bin/pdftotext',
        private string $baseUrl = 'https://api.openai.com',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function canTranscribe(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    /**
     * @return list<array{page: int, text: string}> the pages that hold some text
     */
    public function pdf(string $path): array
    {
        $out = tempnam(sys_get_temp_dir(), 'pdf');
        try {
            $this->run([$this->pdftotext, '-enc', 'UTF-8', '-q', $path, $out]);
            $pages = [];
            foreach (explode("\f", (string) file_get_contents($out)) as $n => $text) {
                $text = self::clean($text);
                if ($text !== '') {
                    $pages[] = ['page' => $n + 1, 'text' => $text];
                }
            }

            return $pages;
        } finally {
            @unlink($out);
        }
    }

    /** Every page counts, those that are only a picture too. 0: it could not be read. */
    public static function pageCount(string $path): int
    {
        $process = @proc_open(['/usr/bin/pdfinfo', $path], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return 0;
        }
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return preg_match('/^Pages:\s+(\d+)/m', $said, $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * @return list<array{page: null, text: string}> the whole text, one paragraph a line
     */
    public function docx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('This Word file cannot be opened.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if (!is_string($xml)) {
            throw new RuntimeException('This Word file holds no text.');
        }
        // A paragraph, a line; a tab or a break, a space; the rest of the markup dropped.
        $xml = (string) preg_replace(['#</w:p>#', '#<w:(tab|br)\b[^>]*/>#'], ["\n", ' '], $xml);
        $text = self::clean(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));

        return $text === '' ? [] : [['page' => null, 'text' => $text]];
    }

    /**
     * The words said in a video or a sound, by segment, with their times.
     *
     * @return array{segments: list<array{start_ms: int, end_ms: int, text: string}>, language: ?string, seconds: float}
     */
    public function transcribe(string $path): array
    {
        if (!$this->canTranscribe()) {
            throw new RuntimeException('No OpenAI key: nothing can be transcribed.');
        }
        $audio = tempnam(sys_get_temp_dir(), 'audio') . '.mp3';
        try {
            $this->run([$this->ffmpeg ?: '/usr/bin/ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-i', $path, '-vn', '-ac', '1', '-ar', '16000', '-b:a', '32k', $audio]);
            $bytes = (string) file_get_contents($audio);
            if (strlen($bytes) > self::MAX_AUDIO_BYTES) {
                throw new RuntimeException('Too long to be transcribed (more than about 100 minutes).');
            }
            $boundary = bin2hex(random_bytes(12));
            $part = static fn(string $name, string $value): string => "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
            $body = $part('model', self::TRANSCRIPTION_MODEL) . $part('response_format', 'verbose_json') . $part('timestamp_granularities[]', 'segment')
                . "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"audio.mp3\"\r\nContent-Type: audio/mpeg\r\n\r\n$bytes\r\n--$boundary--\r\n";
            $request = $this->requests->createRequest('POST', rtrim($this->baseUrl, '/') . '/v1/audio/transcriptions')
                ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
                ->withHeader('Content-Type', "multipart/form-data; boundary=$boundary")
                ->withBody($this->streams->createStream($body));
            $response = $this->http->withHttpsOnly()->withMaxDuration(300)->sendRequest($request);
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException("OpenAI answered {$response->getStatusCode()} to the transcription.");
            }
            $answer = json_decode((string) $response->getBody(), true);
            if (!is_array($answer) || !is_array($answer['segments'] ?? null)) {
                throw new RuntimeException('OpenAI answered the transcription without its segments.');
            }
            // Crédit unifié: Whisper is priced by the minute heard.
            $this->meter?->charge('files', ['openai/whisper-1:minute' => is_numeric($answer['duration'] ?? null) ? $answer['duration'] / 60 : null], 'whisper-1');
            $segments = [];
            foreach ($answer['segments'] as $s) {
                $text = trim((string) ($s['text'] ?? ''));
                if ($text !== '') {
                    $segments[] = ['start_ms' => (int) round(1000 * (float) ($s['start'] ?? 0)), 'end_ms' => (int) round(1000 * (float) ($s['end'] ?? 0)), 'text' => $text];
                }
            }

            return ['segments' => $segments, 'language' => is_string($answer['language'] ?? null) ? $answer['language'] : null, 'seconds' => (float) ($answer['duration'] ?? 0)];
        } finally {
            @unlink($audio);
            @unlink(substr($audio, 0, -4));
        }
    }

    private static function clean(string $text): string
    {
        $lines = array_map(static fn(string $l): string => trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), explode("\n", $text));

        return implode("\n", array_filter($lines, static fn(string $l): bool => $l !== ''));
    }

    /** @param list<string> $command Run without a shell: no argument is ever interpreted. */
    private function run(array $command): void
    {
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('The file could not be read.');
        }
        $end = microtime(true) + self::SECONDS;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $end) {
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('Reading the file took too long.');
            }
            usleep(100_000);
        }
        proc_close($process);
        if ($status['exitcode'] !== 0) {
            throw new RuntimeException('The file could not be read.');
        }
    }
}
