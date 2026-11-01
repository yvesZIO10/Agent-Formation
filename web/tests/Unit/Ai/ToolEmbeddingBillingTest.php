<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Infrastructure\Services\Tools\EmbeddingSearch;
use Ai\Infrastructure\Services\Tools\KnowledgeBase;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class ToolEmbeddingBillingTest extends TestCase
{
    public function testToolEmbeddingsAreBilledAsSeparateOperations(): void
    {
        $user = new UserEntity(
            new Email('tool-billing@example.test'),
            new FirstName('Tool'),
            new LastName('Billing')
        );
        $workspace = $user->getCurrentWorkspace();
        $workspace->setCreditCount(new CreditCount(1000));
        $conversation = new ConversationEntity($workspace, $user);
        $response = new EmbeddingResponse(
            new Embedding(new EmbeddingMap('query', [0.1, 0.2])),
            new CreditCount(2.5)
        );

        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding
            ->expects(self::exactly(2))
            ->method('generateEmbedding')
            ->willReturn($response);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::exactly(2))
            ->method('create')
            ->with(EmbeddingServiceInterface::class)
            ->willReturn($embedding);

        $store = $this->createMock(VectorStoreInterface::class);
        $store
            ->expects(self::exactly(2))
            ->method('search')
            ->willReturn([['content' => 'Relevant context', 'similarity' => 0.9]]);

        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::exactly(2))->method('assertCanConsume');
        $billing
            ->expects(self::exactly(2))
            ->method('consume')
            ->with(
                $workspace,
                self::callback(
                    static fn(CreditCount $cost): bool => (float) $cost->value === 2.5
                )
            );

        $fileSearch = new EmbeddingSearch(
            $factory,
            $store,
            $billing,
            embeddingModel: 'embedding-model'
        );
        $knowledgeBase = new KnowledgeBase(
            $factory,
            $store,
            $billing,
            embeddingModel: 'embedding-model'
        );

        $fileResult = $fileSearch->call(
            $conversation,
            $workspace,
            $user,
            params: ['query' => 'file query']
        );
        $knowledgeResult = $knowledgeBase->call(
            $conversation,
            $workspace,
            $user,
            $this->createMock(VectorSearchContextInterface::class),
            ['query' => 'assistant query']
        );

        self::assertSame(0.0, (float) $fileResult->cost->value);
        self::assertSame(0.0, (float) $knowledgeResult->cost->value);
        self::assertStringContainsString('Relevant context', $fileResult->content);
        self::assertStringContainsString('Relevant context', $knowledgeResult->content);
    }
}
