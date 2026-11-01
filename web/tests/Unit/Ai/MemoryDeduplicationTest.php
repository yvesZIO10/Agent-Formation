<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\MemoryCandidateStore;
use Ai\Application\Services\Memory\MemoryIndexService;
use Ai\Application\Services\Memory\MemorySaveResult;
use Ai\Application\Services\Memory\MemoryVectorIndexService;
use Ai\Application\Services\Memory\MemoryWriteIndexingService;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Memory\MemoryText;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MemoryDeduplicationTest extends TestCase
{
    public function testTheSameSentenceTwiceIsStoredOnce(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $first = $service->save($user, $workspace, 'Je travaille dans le conseil.');
        $second = $service->save($user, $workspace, 'Je travaille dans le conseil.');

        self::assertSame(MemorySaveResult::CREATED, $first->status);
        self::assertSame(MemorySaveResult::DUPLICATE, $second->status);
        self::assertSame(1, $this->countMemories($repo));
    }

    /**
     * Une empreinte est calculee sur le texte normalise : la ponctuation, la
     * casse et les accents ne doivent pas creer un second souvenir.
     */
    public function testPunctuationAndCaseDoNotCreateASecondMemory(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $service->save($user, $workspace, 'Je travaille dans le conseil.');
        $again = $service->save($user, $workspace, '  je travaille dans le CONSEIL !  ');

        self::assertSame(MemorySaveResult::DUPLICATE, $again->status);
        self::assertSame(1, $this->countMemories($repo));
    }

    /**
     * Une reformulation est le meme fait : on met a jour sur place, en gardant
     * l'identifiant, plutot que d'empiler.
     */
    public function testARestatementUpdatesInPlaceAndKeepsTheSameId(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $first = $service->save(
            $user,
            $workspace,
            'Utilisateur travaille comme directeur artistique dans une agence.'
        );
        $originalId = (string) $first->memory->getId()->getValue();

        $second = $service->save(
            $user,
            $workspace,
            'Utilisateur travaille comme directeur artistique dans une agence parisienne.'
        );

        self::assertSame(MemorySaveResult::UPDATED, $second->status);
        self::assertSame($originalId, (string) $second->memory->getId()->getValue());
        self::assertSame(
            'Utilisateur travaille comme directeur artistique dans une agence parisienne.',
            $second->memory->getContent()->value
        );
        self::assertSame(1, $this->countMemories($repo));
    }

    /**
     * Une contradiction n'est PAS detectable par similarite : « Lyon » et
     * « Paris » sont aussi proches que « cafe » et « the ». C'est le modele qui
     * la declare, via replaces.
     */
    public function testAContradictionIsResolvedByReplacesNotBySimilarity(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $lyon = $service->save($user, $workspace, 'Habite a Lyon.');
        $lyonId = (string) $lyon->memory->getId()->getValue();

        $paris = $service->save($user, $workspace, 'Habite a Paris.', [$lyonId]);

        self::assertSame(MemorySaveResult::CREATED, $paris->status);
        self::assertSame([$lyonId], $paris->replaced);
        self::assertSame(1, $this->countMemories($repo));
        self::assertSame('Habite a Paris.', $this->onlyMemory($repo)->getContent()->value);
    }

    public function testWithoutReplacesTwoContradictoryFactsBothSurvive(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $service->save($user, $workspace, 'Habite a Lyon.');
        $service->save($user, $workspace, 'Habite a Paris.');

        // C'est volontaire : fusionner ces deux-la detruirait « j'aime le cafe »
        // / « j'aime le the », qui ont exactement la meme proximite.
        self::assertSame(2, $this->countMemories($repo));
    }

    public function testReplacesCannotDeleteAnotherUsersMemory(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();
        [$intruder, $otherWorkspace] = Fixtures::userAndWorkspace();

        $victim = new MemoryEntity(
            $workspace,
            $user,
            new Content('Secret de l\'utilisateur A.')
        );
        $repo->add($victim);
        $victimId = (string) $victim->getId()->getValue();

        $result = $service->save(
            $intruder,
            $otherWorkspace,
            'Fait de l\'intrus.',
            [$victimId]
        );

        self::assertSame([], $result->replaced, 'Aucune suppression ne doit avoir eu lieu.');
        self::assertSame(
            'Secret de l\'utilisateur A.',
            $repo->ofId($victim->getId())->getContent()->value,
            'Le souvenir de l\'autre utilisateur doit etre intact.'
        );
    }

    public function testUnrelatedFactsAreBothKept(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $service->save($user, $workspace, 'Allergique aux arachides.');
        $service->save($user, $workspace, 'Prefere les reunions le matin.');

        self::assertSame(2, $this->countMemories($repo));
    }

    public function testEmptyContentIsRejectedWithoutWriting(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();

        $result = $service->save($user, $workspace, '  ');

        self::assertSame(MemorySaveResult::REJECTED, $result->status);
        self::assertSame(0, $this->countMemories($repo));
    }

    /**
     * Sans exécuteur de réservation, une écriture reste à indexer et ne doit
     * jamais contourner la facturation par un appel fournisseur direct.
     */
    public function testMissingBillingExecutorNeverEmbedsMemory(): void
    {
        $calls = 0;
        [$user, $workspace, , $service] = $this->harness($calls);

        $service->save($user, $workspace, 'Allergique aux arachides.');
        self::assertSame(0, $calls);

        $service->save($user, $workspace, 'Allergique aux arachides.');
        self::assertSame(
            0,
            $calls,
            'Un doublon ne doit pas contourner la réservation.',
        );
    }

    /**
     * Un fournisseur d'embeddings en panne degrade le rappel, il ne doit jamais
     * faire perdre le souvenir.
     */
    public function testAFailingEmbeddingProviderStillSavesTheMemory(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness(
            $ignored,
            static fn() => throw new \RuntimeException('provider down')
        );

        $result = $service->save($user, $workspace, 'Allergique aux arachides.');

        self::assertSame(MemorySaveResult::CREATED, $result->status);
        self::assertSame(1, $this->countMemories($repo));
        self::assertTrue(
            $result->memory->needsIndexing(),
            'Le souvenir doit rester a indexer pour etre repris au tour suivant.'
        );
    }

    public function testForgetRemovesTheMemoryAndItsVector(): void
    {
        $removed = [];
        [$user, $workspace, $repo, $service] = $this->harness(
            $ignored,
            null,
            $removed
        );

        $saved = $service->save($user, $workspace, 'Allergique aux arachides.');
        $id = $saved->memory->getId();

        self::assertTrue($service->forget($user, $workspace, $id));
        self::assertSame(0, $this->countMemories($repo));
        self::assertSame([(string) $id->getValue()], $removed);
    }

    public function testForgetRefusesAnotherUsersMemory(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness();
        [$intruder, $otherWorkspace] = Fixtures::userAndWorkspace();

        $saved = $service->save($user, $workspace, 'Allergique aux arachides.');

        self::assertFalse(
            $service->forget($intruder, $otherWorkspace, $saved->memory->getId())
        );
        self::assertSame(1, $this->countMemories($repo));
    }

    // -- harnais ----------------------------------------------------------

    /**
     * @return array{
     *     0: UserEntity,
     *     1: WorkspaceEntity,
     *     2: InMemoryLibraryItemRepository,
     *     3: MemoryWriteService
     * }
     */
    private function harness(
        ?int &$embeddingCalls = null,
        ?callable $onEmbed = null,
        ?array &$removedVectors = null,
    ): array {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = new InMemoryLibraryItemRepository();

        $embeddingCalls ??= 0;
        $removedVectors ??= [];

        $embeddings = new class ($embeddingCalls, $onEmbed) implements EmbeddingServiceInterface {
            public function __construct(
                private int &$calls,
                private $onEmbed,
            ) {
            }

            public function generateEmbedding(Model $model, string $text): EmbeddingResponse
            {
                $this->calls++;

                if ($this->onEmbed !== null) {
                    ($this->onEmbed)($text);
                }

                return new EmbeddingResponse(
                    new Embedding(new EmbeddingMap($text, [0.1, 0.2, 0.3])),
                    new CreditCount(1)
                );
            }

            public function getSupportedModels(): \Traversable
            {
                return new \ArrayIterator([]);
            }

            public function supportsModel(Model $model): bool
            {
                return true;
            }
        };

        $factory = new class ($embeddings) implements AiServiceFactoryInterface {
            public function __construct(private EmbeddingServiceInterface $embeddings)
            {
            }

            public function create(string $name, Model $model): \Ai\Domain\Services\AiServiceInterface
            {
                return $this->embeddings;
            }

            public function list(string $name): \Traversable
            {
                return new \ArrayIterator([$this->embeddings]);
            }
        };

        $store = new class ($removedVectors) implements VectorStoreInterface {
            /** @var array<string,Embedding> */
            private array $vectors = [];

            public function __construct(private array &$removed)
            {
            }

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
                $this->vectors[(string) $id->getValue()] = $embedding;
            }

            public function exists(Id $id): bool
            {
                return isset($this->vectors[(string) $id->getValue()]);
            }

            public function retrieve(Id $id): Embedding
            {
                return $this->vectors[(string) $id->getValue()] ?? new Embedding();
            }

            public function remove(Id $id): void
            {
                $key = (string) $id->getValue();
                unset($this->vectors[$key]);
                $this->removed[] = $key;
            }

            public function search(array $vector, $context, int $limit = 5): array
            {
                return [];
            }
        };

        $index = new MemoryIndexService(
            new MemoryCandidateStore($repo),
            new MemoryVectorIndexService($factory, $store),
        );

        return [
            $user,
            $workspace,
            $repo,
            new MemoryWriteService(
                $repo,
                new MemoryWriteIndexingService($index),
            ),
        ];
    }

    private function countMemories(InMemoryLibraryItemRepository $repo): int
    {
        $count = 0;
        foreach ($repo as $item) {
            if ($item instanceof MemoryEntity) {
                $count++;
            }
        }

        return $count;
    }

    private function onlyMemory(InMemoryLibraryItemRepository $repo): MemoryEntity
    {
        foreach ($repo as $item) {
            if ($item instanceof MemoryEntity) {
                return $item;
            }
        }

        self::fail('Aucun souvenir en depot.');
    }
}
