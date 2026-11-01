<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use DomainException;
use PHPUnit\Framework\TestCase;
use Rag\Application\Contracts\RagRetrievalScope;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\ValueObjects\RagCircuitState;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagProvider;
use Rag\Infrastructure\Pinecone\PersistentPineconeCircuitBreaker;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use ReflectionClass;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class RagWorkspaceConnectionTest extends TestCase
{
    public function testConnectionIsWorkspaceScopedAndCircuitBreakerIsDurable(): void
    {
        $workspace = $this->workspace('Workspace A');
        $connection = new RagWorkspaceConnectionEntity($workspace);

        self::assertTrue($connection->getWorkspace()->getId()->equals($workspace->getId()));
        self::assertSame('eu', $connection->getRegion());
        self::assertFalse($connection->isEnabled());

        $connection->configure(true, ['context_api' => true]);
        self::assertSame(RagConnectionStatus::CONFIGURED, $connection->getStatus());
        $connection->recordFailure('PINECONE_TIMEOUT', 1);
        self::assertSame(RagCircuitState::OPEN, $connection->getCircuitState());
        self::assertNotNull($connection->getCircuitOpenedAt());

        $connection->requestVerification();
        self::assertSame(RagConnectionStatus::CONFIGURED, $connection->getStatus());
        self::assertSame(RagCircuitState::CLOSED, $connection->getCircuitState());
        self::assertSame(0, $connection->getCircuitFailures());
    }

    public function testRetrievalWithoutWorkspaceOrDocumentsCannotBeConstructed(): void
    {
        $this->expectException(DomainException::class);
        new RagRetrievalScope('', [], [], [], 1);
    }

    public function testEmergencyRevocationAndPersistentCircuitFailClosed(): void
    {
        $workspace = $this->workspace('Workspace circuit');
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true, ['context_api' => true]);
        $repository = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $repository->method('findForWorkspace')->with(
            $workspace->getId(),
            RagProvider::PINECONE,
        )->willReturn($connection);
        $circuit = new PersistentPineconeCircuitBreaker($repository);
        for ($failure = 0; $failure < 5; $failure++) {
            $circuit->recordFailure($workspace->getId(), 'PINECONE_TIMEOUT');
        }

        self::assertSame(RagCircuitState::OPEN, $connection->getCircuitState());
        try {
            $circuit->assertClosed($workspace->getId());
            self::fail('An open circuit must reject provider access.');
        } catch (PineconeClientException $error) {
            self::assertSame('PINECONE_CIRCUIT_OPEN', $error->safeCode);
        }

        $connection->revoke();
        self::assertSame(RagConnectionStatus::REVOKED, $connection->getStatus());
        self::assertFalse($connection->isEnabled());
    }

    private function workspace(string $name): WorkspaceEntity
    {
        /** @var UserEntity $owner */
        $owner = (new ReflectionClass(UserEntity::class))->newInstanceWithoutConstructor();

        return new WorkspaceEntity($owner, new Name($name));
    }
}
