<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\AudioTranscriptionService;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Transcription\GenerateTranscriptionResponse;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Infrastructure\Services\AudioPreparation;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Traversable;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Un audio est rangé une fois, réservé une fois, payé une fois, et ne survit
 * pas à un échec. La dictée du chat, celle du mode agent et l'application
 * Réunions passent toutes par ici.
 */
class AudioTranscriptionServiceTest extends TestCase
{
    private ?Connection $connection = null;

    /** @var array<string,string> */
    private array $stored = [];

    public function testARecordingIsStoredTranscribedAndBilledOnce(): void
    {
        $reservations = $this->reservations();
        $storage = $this->storage();

        $result = $this->service($reservations, $storage)->dictate(
            $this->recording(),
            $this->workspace(),
            null,
            'run-1'
        );

        self::assertSame('Fais le point sur ce dossier.', (string) $result['content']->value);
        self::assertSame(2.0, (float) $result['cost']->value);
        // Une seule réservation pour la dictée, réglée : pas deux, pas une
        // laissée ouverte.
        self::assertSame([['operation' => 'dictation', 'status' => 'settled']], $this->reservationRows());
        self::assertCount(1, $this->stored);
        self::assertSame(
            array_key_first($this->stored),
            $result['file']->getObjectKey()->value
        );
    }

    public function testAFailedTranscriptionReleasesTheCreditsAndRemovesTheAudio(): void
    {
        $reservations = $this->reservations();
        $storage = $this->storage();

        $this->expectException(RuntimeException::class);

        try {
            $this->service($reservations, $storage, new RuntimeException('provider down'))
                ->dictate($this->recording(), $this->workspace(), null, 'run-2');
        } finally {
            self::assertSame([['operation' => 'dictation', 'status' => 'released']], $this->reservationRows());
            self::assertSame([], $this->stored);
        }
    }

    public function testAnAskedTranscriptionKeepsItsOwnFolderAndItsCallersModel(): void
    {
        $stored = $this->service($this->reservations(), $this->storage())->transcribe(
            $this->recording(),
            $this->workspace(),
            new Model('whisper-1'),
            'transcription',
            'transcriptions',
            'correlation-1'
        );

        self::assertSame('Fais le point sur ce dossier.', $stored->transcription->text);
        self::assertStringStartsWith('transcriptions/', array_key_first($this->stored));
        // L'opération porte le nom de son appelant, pas celui de la dictée.
        self::assertSame(
            [['operation' => 'transcription', 'status' => 'settled']],
            $this->reservationRows()
        );
    }

    public function testTheCallerDiscardsTheAudioWhenItsOwnWorkFails(): void
    {
        $stored = $this->service($this->reservations(), $this->storage())->transcribe(
            $this->recording(),
            $this->workspace(),
            new Model('whisper-1'),
            'transcription',
            'transcriptions',
            'correlation-2'
        );

        self::assertCount(1, $this->stored);

        // Le titre ou l'entité n'aboutit pas : l'audio rangé pour eux s'en va.
        $stored->discard();

        self::assertSame([], $this->stored);
    }

    private function service(
        object $reservations,
        object $storage,
        ?RuntimeException $failure = null,
    ): AudioTranscriptionService {
        $transcriber = new class ($failure) implements TranscriptionServiceInterface {
            public function __construct(private ?RuntimeException $failure)
            {
            }

            public function supportsModel(Model $model): bool
            {
                return true;
            }

            public function getSupportedModels(): Traversable
            {
                yield new Model('whisper-1');
            }

            public function generateTranscription(
                Model $model,
                \Psr\Http\Message\StreamInterface $file,
                array $params = []
            ): GenerateTranscriptionResponse {
                if ($this->failure) {
                    throw $this->failure;
                }

                return new GenerateTranscriptionResponse(
                    new CreditCount(2),
                    new Transcription('Fais le point sur ce dossier.', 'fr', 1.5)
                );
            }
        };

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($transcriber);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn(new CreditCount(3));

        return new AudioTranscriptionService(
            $factory,
            new StreamFactory(),
            $this->createMock(CdnInterface::class),
            $storage,
            null,
            $reservations,
            $calculator
        );
    }

    private function recording(): UploadedFile
    {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write('des octets audio');
        $stream->rewind();

        return new UploadedFile($stream, $stream->getSize(), UPLOAD_ERR_OK, 'dictation.webm', 'audio/webm');
    }

    private function workspace(): WorkspaceEntity
    {
        return (new UserEntity(
            new Email('dictation@example.test'),
            new FirstName('Dictation'),
            new LastName('Validation')
        ))->getCurrentWorkspace();
    }

    private function reservations(): CreditReservationService
    {
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->connection->executeStatement(<<<'SQL'
CREATE TABLE credit_reservation (
 id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL,
 correlation_id VARCHAR(64) NOT NULL, operation VARCHAR(128) NOT NULL,
 model VARCHAR(255) NOT NULL,
 estimated_credit_count NUMERIC(23,11) NOT NULL,
 actual_credit_count NUMERIC(23,11) NULL, status VARCHAR(16) NOT NULL,
 expiry_policy VARCHAR(32) NOT NULL DEFAULT 'release',
 request_fingerprint VARCHAR(64) NOT NULL, provider_result TEXT NULL,
 created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
 settled_at DATETIME NULL,
 UNIQUE (workspace_id, correlation_id, operation)
)
SQL);

        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->connection);

        return new CreditReservationService($em, $billing);
    }

    /** @return list<array{operation:string,status:string}> */
    private function reservationRows(): array
    {
        return array_map(
            static fn (array $row): array => [
                'operation' => (string) $row['operation'],
                'status' => (string) $row['status'],
            ],
            $this->connection->fetchAllAssociative(
                'SELECT operation, status FROM credit_reservation'
            )
        );
    }

    /** Un stockage privé en mémoire : ce qui compte est ce qu'il reste dedans. */
    private function storage(): PrivateStorageInterface
    {
        $storage = $this->createMock(PrivateStorageInterface::class);
        $storage->method('write')->willReturnCallback(
            function (string $location, string $contents): void {
                $this->stored[$location] = $contents;
            }
        );
        $storage->method('fileExists')->willReturnCallback(
            fn (string $location): bool => array_key_exists($location, $this->stored)
        );
        $storage->method('delete')->willReturnCallback(
            function (string $location): void {
                unset($this->stored[$location]);
            }
        );

        return $storage;
    }

    /** t05 (28/09) : les tranches d'une longue réunion gardent leurs intervenants. */
    public function testLongMeetingPartsKeepTheirSpeakersAndTimes(): void
    {
        $part = fn (array $segments, float $cost) => new GenerateTranscriptionResponse(new CreditCount($cost), new Transcription('texte', 'fr', 3600.0, $segments));
        $merge = new \ReflectionMethod(AudioTranscriptionService::class, 'merge');
        [$merged, $cost] = $merge->invoke(null, [
            [0.0, $part([['text' => 'Bonjour.', 'start' => 1.0, 'end' => 2.0, 'speaker' => 'A']], 10)],
            [(float) AudioPreparation::PART_SECONDS, $part([['text' => 'Je reprends.', 'start' => 5.0, 'end' => 7.0, 'speaker' => 'speaker_A'],
                ['text' => 'Nouvelle voix.', 'start' => 8.0, 'end' => 9.0, 'speaker' => 'A']], 5)],
        ]);
        self::assertSame(['A', 'A', '2·A'], array_column($merged->segments, 'speaker'), 'a reference voice keeps its letter; a new one is marked with its part');
        $at = AudioPreparation::PART_SECONDS;
        self::assertSame([1.0, $at + 5.0, $at + 8.0], array_column($merged->segments, 'start'));
        self::assertSame('15', $cost->value);
    }
}
