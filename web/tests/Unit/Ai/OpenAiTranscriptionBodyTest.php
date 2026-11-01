<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\OpenAi\TranscriptionService;
use PHPUnit\Framework\TestCase;

/** 27/10 : la demande au fournisseur, inchangée depuis que les morceaux partent ensemble. */
final class OpenAiTranscriptionBodyTest extends TestCase
{
    public function testMeetingAndSubtitleRequestsKeepTheirFields(): void
    {
        $service = (new \ReflectionClass(TranscriptionService::class))->newInstanceWithoutConstructor();
        $body = new \ReflectionMethod(TranscriptionService::class, 'body');

        $meeting = $body->invoke($service, new Model(TranscriptionService::DIARIZE), 'audio',
            ['filename' => 'p.webm', 'mime_type' => 'audio/webm', 'known_speakers' => ['speaker_A' => 'data:a']]);
        self::assertSame(['resource' => 'audio', 'filename' => 'p.webm', 'headers' => ['Content-Type' => 'audio/webm']], $meeting['file']);
        self::assertSame(['diarized_json', 'auto', ['speaker_A'], ['data:a']], [$meeting['response_format'],
            $meeting['chunking_strategy'], $meeting['known_speaker_names[]'], $meeting['known_speaker_references[]']]);

        $subtitles = $body->invoke($service, new Model('whisper-1'), 'audio', ['words' => true, 'prompt' => ' Portia ']);
        self::assertSame('recording.wav', $subtitles['file']['filename']);
        self::assertSame(['verbose_json', ['word', 'segment'], 'Portia'], [$subtitles['response_format'],
            $subtitles['timestamp_granularities[]'], $subtitles['prompt']]);
        self::assertArrayNotHasKey('known_speaker_names[]', $subtitles);
    }
}
