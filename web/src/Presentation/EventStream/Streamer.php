<?php

declare(strict_types=1);

namespace Presentation\EventStream;

use Ai\Application\Services\GenerationFailureClassifier;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\ValueObjects\Call;
use Ai\Domain\ValueObjects\CallResult;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationPhase;
use Ai\Domain\ValueObjects\ReasoningToken;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Billing\Domain\Exceptions\UsageLimitException;
use Generator;
use JsonSerializable;
use Presentation\Resources\Api\MessageResource;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

class Streamer
{
    /** @var list<string> */
    private const STREAMABLE_TYPES = [
        'text-delta',
        'reasoning-delta',
        'reasoning-section-start',
        'tool-start',
        'tool-args',
        'tool-call',
        'tool-result',
        'source',
        'library-item',
        'error',
        'usage',
        'finish',
    ];

    private bool $isOpened = false;

    public function __construct(
        private ?LoggerInterface $logger = null,
        private GenerationFailureClassifier $failures = new GenerationFailureClassifier(),
    ) {
    }

    public function open(): void
    {
        if ($this->isOpened) {
            return;
        }

        $this->isOpened = true;

        // Without this, PHP kills the script on the first flush() after the
        // client hangs up, so connection_aborted() below is never reached and
        // the generator's finally blocks never run: the run stays `running`
        // (409 on the conversation for 5 minutes) and its credit reservation
        // stays open until the cron sweeps it.
        ignore_user_abort(true);

        while (ob_get_level() > 0) {
            if (!@ob_end_flush()) {
                break;
            }
        }
    }

    public function sendEvent(
        string $event,
        null|string|Stringable|array|JsonSerializable $data = null,
        ?string $id = null,
    ): void {
        $payload = match (true) {
            $data instanceof Stringable => (string) $data,
            default => $data,
        };
        $encoded = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_THROW_ON_ERROR
        );

        // json_encode escapes U+0000–U+001F, but not the three separators JSON
        // considers ordinary characters. JSON_UNESCAPED_UNICODE emits those raw,
        // and a raw one would end the `data:` field mid-string — the browser
        // rejoins the pieces with a real newline and JSON.parse rejects it.
        $encoded = str_replace(
            ["\u{0085}", "\u{2028}", "\u{2029}"],
            ['\u0085', '\u2028', '\u2029'],
            $encoded
        );

        echo 'event: ' . str_replace(["\r", "\n"], '', $event) . PHP_EOL;
        // Nothing above can leave a line break in $encoded, so the frame is
        // written whole: one event is always one `data:` line.
        echo 'data: ' . $encoded . PHP_EOL;

        echo "id: " . ($id ?: (string) microtime(true)) . PHP_EOL . PHP_EOL;
        flush();
    }

    public function close(): void
    {
        if (!$this->isOpened) {
            return;
        }

        $this->isOpened = false;
    }

    /**
     * @param Generator<int,Chunk|StreamPartInterface|MessageEntity> $generator
     */
    public function stream(Generator $generator): void
    {
        $this->open();
        $terminalSent = false;

        try {
            foreach ($generator as $item) {
                if (connection_aborted()) {
                    try {
                        $generator->throw(new GenerationCancelledException());
                        while ($generator->valid()) {
                            $generator->next();
                        }
                    } catch (Throwable) {
                        // The client is gone; the generation handler still cleaned up.
                    }
                    break;
                }

                if ($item instanceof MessageEntity) {
                    $message = new MessageResource($item, ['conversation']);
                    $this->sendEvent('message', $message);
                    continue;
                }

                if ($item instanceof StreamPartInterface) {
                    if (in_array($item->getType(), self::STREAMABLE_TYPES, true)) {
                        $this->sendEvent($item->getType(), $item);
                        $terminalSent = $terminalSent || $item->getType() === 'finish';
                    }

                    continue;
                }

                $event = match (true) {
                    $item->data instanceof Token => 'token',
                    $item->data instanceof Call => 'call',
                    $item->data instanceof CallResult => 'call-result',
                    $item->data instanceof ReasoningToken => 'reasoning-token',
                    $item->data instanceof GenerationPhase => 'phase',
                    default => 'ping',
                };

                $this->sendEvent($event, $item);
            }
        } catch (InsufficientCreditsException | UsageLimitException $th) {
            $this->logger?->notice('Chat generation was rejected by billing.', [
                'exception' => $th,
            ]);
            if (!$terminalSent) {
                $failure = $this->failures->classify($th);
                $this->sendEvent('error', [
                    'type' => 'error',
                    'code' => $failure->code,
                    'message' => $failure->message,
                    'retryable' => $failure->retryable,
                ]);
                $this->sendFallbackFinish();
            }
        } catch (Throwable $th) {
            // Reached when the generation had no durable run to fail against,
            // so the handler rethrew instead of classifying. The reader gets
            // the same category either way; only the reference differs, since
            // there is no run id to point at here.
            $correlationId = bin2hex(random_bytes(16));
            $failure = $this->failures->classify($th, $correlationId);
            $this->logger?->error('Unexpected chat event-stream failure.', [
                'exception' => $th,
                'correlation_id' => $correlationId,
                'failure_code' => $failure->code,
            ]);
            if (!$terminalSent) {
                $this->sendEvent('error', [
                    'type' => 'error',
                    'code' => $failure->code,
                    'message' => $failure->message,
                    'retryable' => $failure->retryable,
                    'reference' => $failure->reference,
                    'correlation_id' => $correlationId,
                ]);
                $this->sendFallbackFinish();
            }
        } finally {
            $this->close();
        }
    }

    private function sendFallbackFinish(): void
    {
        $this->sendEvent('finish', [
            'type' => 'finish',
            'status' => 'failed',
            'run_id' => null,
            'conversation_id' => null,
            'message_id' => null,
            'persisted' => false,
        ]);
    }
}
