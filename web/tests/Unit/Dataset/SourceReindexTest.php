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
use Dataset\Application\CommandHandlers\IndexDataUnitCommandHandler;
use Dataset\Application\Commands\IndexDataUnitCommand;
use Dataset\Application\Services\DataUnitIndexer;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Traversable;

/**
 * Une source entrée sans vecteur peut être indexée plus tard, sans être
 * téléversée à nouveau : c'est le fichier déjà stocké qui est relu.
 */
class SourceReindexTest extends TestCase
{
    public function testASourceLeftWithoutAnIndexIsIndexedOnDemand(): void
    {
        $unit = $this->unit();
        $store = $this->vectorStore();

        self::assertFalse($unit->isIndexed());

        $this->handler($store, null)->handle(new IndexDataUnitCommand($unit));

        self::assertTrue($unit->isIndexed());
        self::assertSame([(string) $unit->getId()], $store->written);
        // Ce que la source a coûté en tout, la reprise comprise.
        self::assertSame(7.0, (float) $unit->getCost()->value);
    }

    public function testASourceAlreadyIndexedIsNotSentAgain(): void
    {
        $unit = $this->unit();
        $unit->markIndexed();
        $store = $this->vectorStore();

        $this->handler($store, null)->handle(new IndexDataUnitCommand($unit));

        self::assertSame([], $store->written);
        self::assertSame(5.0, (float) $unit->getCost()->value);
    }

    public function testARefusedProviderLeavesTheSourceUnindexedAndSaysSo(): void
    {
        $unit = $this->unit();
        $store = $this->vectorStore();

        $this->expectException(ApiException::class);

        try {
            $this->handler($store, new ApiException('Clé refusée.'))
                ->handle(new IndexDataUnitCommand($unit));
        } finally {
            self::assertFalse($unit->isIndexed());
            self::assertSame([], $store->written);
        }
    }

    private function unit(): FileUnitEntity
    {
        $unit = new FileUnitEntity(new FileEntity(
            new Storage('private'),
            new ObjectKey('sources/note.txt'),
            new Url(),
            new Size(24)
        ));
        // Ce que la source avait déjà coûté avant la reprise.
        $unit->setCost(new CreditCount(5));

        return $unit;
    }

    private function handler(
        VectorStoreInterface $store,
        ?ApiException $failure,
    ): IndexDataUnitCommandHandler {
        $files = $this->createMock(FileService::class);
        $files->method('getFileContents')->willReturn('Une note de service.');

        $reader = $this->createMock(DocumentReader::class);
        $reader->method('read')->willReturn('Une note de service.');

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

                return new EmbeddingResponse(new Embedding(), new CreditCount(2));
            }
        };

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        return new IndexDataUnitCommandHandler(
            $this->createMock(DataUnitRepositoryInterface::class),
            $files,
            $reader,
            $this->createMock(BillingService::class),
            new DataUnitIndexer($factory, $store, 'text-embedding-3-small'),
            'text-embedding-3-small',
            false,
        );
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
