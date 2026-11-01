<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateTranscriptionCommandHandler;
use Ai\Application\Commands\GenerateTranscriptionCommand;
use Ai\Application\Services\AudioTranscriptionService;
use Ai\Application\Services\StoredTranscription;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Application\Services\Titler;
use Ai\Domain\Completion\TextCompletionResponse;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Transcription;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Traversable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * L'application Réunions n'écrit plus l'audio ni ne le facture elle-même :
 * elle demande une transcription, puis y ajoute ce qui lui appartient — un
 * titre et une entité. Ce qu'elle ajoute, si cela échoue, ne laisse pas
 * l'audio derrière.
 */
class TranscriptionHandlerTest extends TestCase
{
    private bool $discarded = false;

    public function testItAddsATitleAndKeepsBothCostsOnTheEntity(): void
    {
        $entity = $this->handler()->handle($this->command());

        self::assertInstanceOf(TranscriptionEntity::class, $entity);
        self::assertSame('Compte rendu', (string) $entity->getTitle()->value);
        // Ce que la transcription a coûté, plus ce que le titre a coûté.
        self::assertSame(7.0, (float) $entity->getCost()->value);
        self::assertFalse($this->discarded);
    }

    public function testAFailedTitleDiscardsTheAudioItWasStoredFor(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->handler(new RuntimeException('titler down'))->handle($this->command());
        } finally {
            self::assertTrue($this->discarded);
        }
    }

    private function handler(?RuntimeException $titleFailure = null): GenerateTranscriptionCommandHandler
    {
        $titler = new class ($titleFailure) implements TextCompletionServiceInterface {
            public function __construct(private ?RuntimeException $failure)
            {
            }

            public function supportsModel(Model $model): bool
            {
                return true;
            }

            public function getSupportedModels(): Traversable
            {
                yield new Model('gpt-4.1-mini');
            }

            public function complete(
                Model $model,
                string $instructions,
                string $input,
                int $maxTokens = 512,
            ): TextCompletionResponse {
                if ($this->failure) {
                    throw $this->failure;
                }

                return new TextCompletionResponse('Compte rendu', new CreditCount(2));
            }
        };

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($titler);

        $audio = $this->createMock(AudioTranscriptionService::class);
        $audio->method('transcribe')->willReturn(new StoredTranscription(
            new Transcription('Le point sur le dossier.', 'fr', 2.0),
            new CreditCount(5),
            new FileEntity(
                new Storage('private'),
                new ObjectKey('transcriptions/reunion.wav'),
                new Url(),
                new Size(64)
            ),
            function (): void {
                $this->discarded = true;
            }
        ));

        return new GenerateTranscriptionCommandHandler(
            new Titler($factory, 'gpt-4.1-mini'),
            $factory,
            $this->createMock(WorkspaceRepositoryInterface::class),
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(BillingService::class),
            $audio
        );
    }

    private function command(): GenerateTranscriptionCommand
    {
        $user = new UserEntity(
            new Email('reunion@example.test'),
            new FirstName('Reunion'),
            new LastName('Validation')
        );

        $stream = new Stream('php://temp', 'wb+');
        $stream->write('des octets audio');
        $stream->rewind();

        return new GenerateTranscriptionCommand(
            $user->getCurrentWorkspace(),
            $user,
            new UploadedFile($stream, $stream->getSize(), UPLOAD_ERR_OK, 'reunion.wav', 'audio/wav'),
            'whisper-1'
        );
    }
}
