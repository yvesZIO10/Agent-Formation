<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationPhase;
use PHPUnit\Framework\TestCase;
use Presentation\EventStream\Streamer;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Ai\Domain\ValueObjects\Stream\FinishPart;
use RuntimeException;

final class GenerationPhaseStreamTest extends TestCase
{
    public function testChunkSerializesGenerationPhase(): void
    {
        $chunk = (new Chunk(new GenerationPhase('model', 'Connexion au modèle...')))
            ->withAttribute('message_id', 'message-1');

        self::assertSame([
            'data' => [
                'phase' => 'model',
                'label' => 'Connexion au modèle...',
            ],
            'attributes' => [
                'message_id' => 'message-1',
            ],
        ], $chunk->jsonSerialize());
    }

    public function testStreamerMapsGenerationPhaseToPhaseEvent(): void
    {
        $streamer = new Streamer();
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->phaseStream());
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('event: phase', $output);
        self::assertStringContainsString('"phase":"model"', $output);
        self::assertStringContainsString('"message_id":"message-1"', $output);
    }

    public function testFinishPartCarriesDurableTerminalMetadata(): void
    {
        $part = new FinishPart(
            'completed',
            'run-1',
            'conversation-1',
            'message-1',
            true
        );

        self::assertSame([
            'type' => 'finish',
            'status' => 'completed',
            'run_id' => 'run-1',
            'conversation_id' => 'conversation-1',
            'message_id' => 'message-1',
            'persisted' => true,
            'attributes' => [],
        ], $part->jsonSerialize());
    }

    public function testStreamerMasksUnexpectedExceptionsAndTerminates(): void
    {
        $loggedCorrelationId = null;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Unexpected chat event-stream failure.',
                self::callback(
                    static function (array $context) use (
                        &$loggedCorrelationId
                    ): bool {
                        $loggedCorrelationId = $context['correlation_id'] ?? null;

                        return $context['exception'] instanceof RuntimeException
                            && is_string($loggedCorrelationId);
                    }
                ),
            );
        $streamer = new Streamer($logger);
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->failingStream());
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('provider-secret', $output);
        // An unrecognised cause stays generic; the layer that caught it is no
        // longer part of the code, since the reference already locates it.
        self::assertStringContainsString('"code":"generation_failed"', $output);
        self::assertStringContainsString('event: finish', $output);
        self::assertStringContainsString('"status":"failed"', $output);
        self::assertStringContainsString('"run_id":null', $output);
        self::assertStringContainsString('"conversation_id":null', $output);
        self::assertStringContainsString('"message_id":null', $output);
        self::assertSame(1, preg_match(
            '/"correlation_id":"([a-f0-9]{32})"/',
            $output,
            $matches,
        ));
        self::assertSame($loggedCorrelationId, $matches[1]);
        self::assertFalse($opened->getValue($streamer));
    }

    public function testStreamerNamesAnInfrastructureFaultRatherThanTheModel(): void
    {
        // A generation with no durable run rethrows instead of classifying, so
        // this layer is the last chance to say the provider is not at fault.
        $streamer = new Streamer();
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->infrastructureFailureStream());
        $output = (string) ob_get_clean();

        self::assertStringContainsString('"code":"platform_error"', $output);
        self::assertStringNotContainsString('expiry_policy', $output);
        self::assertSame(1, preg_match(
            '/"reference":"([a-f0-9]{32})"/',
            $output,
            $matches,
        ));
        self::assertStringContainsString(
            '"correlation_id":"' . $matches[1] . '"',
            $output
        );
    }

    public function testStreamerNeverEmitsASecondFinishAfterTerminalPart(): void
    {
        $streamer = new Streamer();
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->finishThenFailStream());
        $output = (string) ob_get_clean();

        self::assertSame(1, substr_count($output, 'event: finish'));
        self::assertStringNotContainsString('stream_failed', $output);
    }

    public function testStreamerSubstitutesInvalidUtf8AndKeepsValidSseLines(): void
    {
        $streamer = new Streamer();

        ob_start();
        $streamer->sendEvent(
            "message\ninjected",
            ['text' => "first line\ninvalid:\xB1"]
        );
        $output = (string) ob_get_clean();

        self::assertStringContainsString('event: messageinjected', $output);
        self::assertStringNotContainsString("\nevent: injected", $output);

        $dataLines = array_values(array_filter(
            preg_split('/\R/', $output) ?: [],
            static fn(string $line): bool => str_starts_with($line, 'data: ')
        ));
        self::assertNotEmpty($dataLines);
        foreach ($dataLines as $line) {
            $decoded = json_decode(substr($line, 6), true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('invalid:', $decoded['text']);
        }
    }

    public function testStreamerKeepsUnicodeNextLineInsideSingleJsonDataLine(): void
    {
        $streamer = new Streamer();
        $delta = "before\u{0085}after";

        ob_start();
        $streamer->sendEvent('text-delta', ['delta' => $delta]);
        $output = (string) ob_get_clean();

        $dataLines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', $output) ?: [],
            static fn(string $line): bool => str_starts_with($line, 'data: ')
        ));

        self::assertCount(1, $dataLines);
        $decoded = json_decode(substr($dataLines[0], 6), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($delta, $decoded['delta']);
    }

    /**
     * @return \Generator<int,Chunk>
     */
    private function phaseStream(): \Generator
    {
        yield (new Chunk(new GenerationPhase('model')))
            ->withAttribute('message_id', 'message-1');
    }

    private function failingStream(): \Generator
    {
        if (false) {
            yield null;
        }

        throw new RuntimeException('provider-secret');
    }

    private function infrastructureFailureStream(): \Generator
    {
        if (false) {
            yield null;
        }

        throw new \Doctrine\DBAL\Exception\InvalidFieldNameException(
            \Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException(
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column"
                . " 'expiry_policy' in 'field list'"
            )),
            new \Doctrine\DBAL\Query('INSERT INTO credit_reservation', [], [])
        );
    }

    private function finishThenFailStream(): \Generator
    {
        yield new FinishPart(
            'completed',
            'run-1',
            'conversation-1',
            'message-1',
            true
        );

        throw new RuntimeException('late-cleanup-error');
    }
}
