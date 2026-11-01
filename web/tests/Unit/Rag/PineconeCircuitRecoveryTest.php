<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use PHPUnit\Framework\TestCase;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagCircuitState;
use Rag\Infrastructure\Pinecone\PersistentPineconeCircuitBreaker;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class PineconeCircuitRecoveryTest extends TestCase
{
    public function testTransientCircuitAllowsProbeAfterCooldownAndClosesOnlyOnSuccess(): void
    {
        $owner = new UserEntity(new Email('circuit@example.test'), new FirstName('Circuit'), new LastName('Test'));
        $workspace = $owner->createWorkspace(new Name('Circuit'));
        $connection = new RagWorkspaceConnectionEntity($workspace);
        $connection->configure(true);
        for ($i = 0; $i < 5; $i++) { $connection->recordFailure('PINECONE_TIMEOUT'); }
        $repo = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $repo->method('findForWorkspace')->willReturn($connection);
        $circuit = new PersistentPineconeCircuitBreaker($repo);
        try {
            $circuit->assertClosed($workspace->getId());
            self::fail('Recent circuit must remain open.');
        } catch (PineconeClientException $error) {
            self::assertSame('PINECONE_CIRCUIT_OPEN', $error->safeCode);
        }
        (new \ReflectionProperty($connection, 'circuitOpenedAt'))->setValue($connection, new \DateTimeImmutable('-2 minutes'));
        $circuit->assertClosed($workspace->getId());
        self::assertSame(RagCircuitState::HALF_OPEN, $connection->getCircuitState());
        $circuit->recordFailure($workspace->getId(), 'PINECONE_TIMEOUT');
        self::assertSame(RagCircuitState::OPEN, $connection->getCircuitState());
        (new \ReflectionProperty($connection, 'circuitOpenedAt'))->setValue($connection, new \DateTimeImmutable('-2 minutes'));
        $circuit->assertClosed($workspace->getId());
        $circuit->recordSuccess($workspace->getId());
        self::assertSame(RagCircuitState::CLOSED, $connection->getCircuitState());
        self::assertSame(0, $connection->getCircuitFailures());
        $connection->revoke();
        (new \ReflectionProperty($connection, 'circuitOpenedAt'))->setValue($connection, new \DateTimeImmutable('-2 minutes'));
        $this->expectException(PineconeClientException::class);
        $circuit->assertClosed($workspace->getId());
    }
}
