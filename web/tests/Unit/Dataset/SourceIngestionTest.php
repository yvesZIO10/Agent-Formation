<?php

declare(strict_types=1);

namespace Tests\Unit\Dataset;

use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Application\CommandHandlers\CreateDataUnitCommandHandler;
use Dataset\Application\Commands\CreateDataUnitCommand;
use Dataset\Application\Services\DataUnitIndexer;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Traversable;

/**
 * Un document entre dans la base de connaissances même quand le fournisseur
 * d'embeddings refuse. L'index sémantique est un confort de recherche ; la
 * lecture d'une source, elle, ouvre le fichier stocké.
 */
class SourceIngestionTest extends TestCase
{
    public function testAStoredDocumentSurvivesAnEmbeddingProviderFailure(): void
    {
        $store = $this->vectorStore();
        $unit = $this->ingest($this->embeddings(new ApiException('Clé refusée.')), $store);

        self::assertInstanceOf(FileUnitEntity::class, $unit);
        self::assertSame('Note De Service', (string) $unit->getTitle()->value);
        self::assertSame(0.0, (float) $unit->getCost()->value);
        self::assertSame([], $store->written);
        // Et le document le dit : l'indexation est à refaire.
        self::assertFalse($unit->isIndexed());
    }

    public function testAWorkingProviderStillIndexesTheDocument(): void
    {
        $store = $this->vectorStore();
        $unit = $this->ingest($this->embeddings(null), $store);

        self::assertSame([(string) $unit->getId()], $store->written);
        self::assertTrue($unit->isIndexed());
    }

    private function ingest(
        AiServiceFactoryInterface $factory,
        VectorStoreInterface $store,
    ): AbstractDataUnitEntity {
        $storage = $this->createMock(PrivateStorageInterface::class);
        // Le fichier est écrit une fois, et n'est pas repris à l'échec de
        // l'index : c'est tout l'objet de la correction.
        $storage->expects(self::once())->method('write');
        $storage->expects(self::never())->method('delete');

        $reader = $this->createMock(DocumentReader::class);
        $reader->method('read')->willReturn('Une note de service.');

        $handler = new CreateDataUnitCommandHandler(
            $this->createMock(DataUnitRepositoryInterface::class),
            $storage,
            new UploadPolicy(),
            $reader,
            $this->createMock(BillingService::class),
            new DataUnitIndexer($factory, $store, 'text-embedding-3-small'),
            'text-embedding-3-small',
            false,
        );

        $stream = new Stream('php://temp', 'wb+');
        $stream->write('Une note de service.');
        $stream->rewind();

        return $handler->handle(new CreateDataUnitCommand(new UploadedFile(
            $stream,
            $stream->getSize(),
            UPLOAD_ERR_OK,
            'note-de-service.txt',
            'text/plain'
        )));
    }

    private function embeddings(?ApiException $failure): AiServiceFactoryInterface
    {
        $service = new class ($failure) implements EmbeddingServiceInterface {
            public function __construct(private ?ApiException $failure)
            {
            }

            public function supportsModel(Model $model): bool
            {
                return true;
            }

            public function getSupportedModels(): Traversable
            {
                yield new Model('text-embedding-3-small');
            }

            public function generateEmbedding(
                Model $model,
                string $text
            ): EmbeddingResponse {
                if ($this->failure) {
                    throw $this->failure;
                }

                return new EmbeddingResponse(new Embedding(), new CreditCount(0));
            }
        };

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        return $factory;
    }

    private function vectorStore(): VectorStoreInterface
    {
        return new class implements VectorStoreInterface {
            /** @var list<string> */
            public array $written = [];

            public function isEnabled(): bool
            {
                return true;
            }

            public function getName(): string
            {
                return 'test';
            }

            public function upsert(Id $id, Embedding $embedding): void
            {
                $this->written[] = (string) $id;
            }

            public function exists(Id $id): bool
            {
                return in_array((string) $id, $this->written, true);
            }

            public function retrieve(Id $id): Embedding
            {
                return new Embedding();
            }

            public function remove(Id $id): void
            {
            }

            public function search(
                array $vector,
                VectorSearchContextInterface $context,
                int $limit = 5
            ): array {
                return [];
            }
        };
    }
}
