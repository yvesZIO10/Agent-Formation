<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagContextQuery;
use Rag\Application\Contracts\RagContextResult;
use Rag\Application\Contracts\RagFileUpsert;
use Rag\Application\Contracts\RagProviderOperation;
use Shared\Domain\ValueObjects\Id;

final class FakeManagedRagProvider implements ManagedRagProviderInterface
{
    /** @var list<RagContextResult> */
    private array $contextResults = [];
    /** @var list<RagProviderOperation> */
    private array $operations = [];
    private ?RagAssistantReference $assistant = null;
    private ?RagFileUpsert $lastFile = null;
    private ?RagContextQuery $lastContextQuery = null;
    private int $contextCalls = 0;
    private int $assistantDeleteCalls = 0;

    public function __construct(private readonly string $expectedWorkspaceId)
    {
    }

    public function expectAssistant(RagAssistantReference $assistant): void
    {
        $this->assistant = $assistant;
    }

    public function queueContext(RagContextResult $result): void
    {
        $this->contextResults[] = $result;
    }

    public function queueOperation(RagProviderOperation $operation): void
    {
        $this->operations[] = $operation;
    }

    public function ensureAssistant(Id $workspaceId, string $opaqueName, string $region): RagAssistantReference
    {
        $this->assertWorkspace($workspaceId);

        return $this->assistant ?? throw new LogicException('Unexpected fake Pinecone assistant call.');
    }

    public function upsertFile(
        Id $workspaceId,
        RagAssistantReference $assistant,
        RagFileUpsert $file,
    ): RagProviderOperation {
        $this->assertWorkspace($workspaceId);
        $this->assertAssistant($assistant);
        $this->lastFile = $file;

        return array_shift($this->operations) ?? throw new LogicException('Unexpected fake Pinecone upsert.');
    }

    public function deleteFile(
        Id $workspaceId,
        RagAssistantReference $assistant,
        string $providerFileId,
    ): RagProviderOperation {
        $this->assertWorkspace($workspaceId);
        $this->assertAssistant($assistant);

        return array_shift($this->operations) ?? throw new LogicException('Unexpected fake Pinecone delete.');
    }

    public function deleteAssistant(Id $workspaceId, RagAssistantReference $assistant): void
    {
        $this->assertWorkspace($workspaceId);
        $this->assertAssistant($assistant);
        $this->assistantDeleteCalls++;
    }

    public function describeOperation(
        Id $workspaceId,
        RagAssistantReference $assistant,
        string $operationId,
    ): RagProviderOperation {
        $this->assertWorkspace($workspaceId);
        $this->assertAssistant($assistant);

        return array_shift($this->operations) ?? throw new LogicException('Unexpected fake Pinecone operation.');
    }

    public function listOperations(
        Id $workspaceId,
        RagAssistantReference $assistant,
        ?string $status = null,
        int $maxPages = 3,
        int $maxItems = 100,
    ): array {
        $this->assertWorkspace($workspaceId);
        $this->assertAssistant($assistant);
        $operations = $this->operations;
        $this->operations = [];

        return $operations;
    }

    public function retrieveContext(
        Id $workspaceId,
        RagAssistantReference $assistant,
        RagContextQuery $query,
    ): RagContextResult {
        $this->assertWorkspace($workspaceId);
        $this->assertAssistant($assistant);
        if ($query->scope->workspaceRef === '' || $query->scope->documentRefs === []) {
            throw new LogicException('Fake Pinecone refuses an unscoped context query.');
        }
        $this->lastContextQuery = $query;
        $this->contextCalls++;

        return array_shift($this->contextResults) ?? throw new LogicException('Unexpected fake Pinecone context call.');
    }

    public function assertExhausted(): void
    {
        if ($this->contextResults !== [] || $this->operations !== []) {
            throw new LogicException('Fake Pinecone expectations were not exhausted.');
        }
    }

    public function getLastFile(): ?RagFileUpsert
    {
        return $this->lastFile;
    }

    public function getLastContextQuery(): ?RagContextQuery
    {
        return $this->lastContextQuery;
    }

    public function getContextCalls(): int
    {
        return $this->contextCalls;
    }

    public function getAssistantDeleteCalls(): int
    {
        return $this->assistantDeleteCalls;
    }

    private function assertWorkspace(Id $workspaceId): void
    {
        if ((string) $workspaceId !== $this->expectedWorkspaceId) {
            throw new LogicException('Fake Pinecone workspace mismatch.');
        }
    }

    private function assertAssistant(RagAssistantReference $assistant): void
    {
        if ($this->assistant === null || $assistant->remoteId !== $this->assistant->remoteId) {
            throw new LogicException('Fake Pinecone assistant mismatch.');
        }
    }
}
