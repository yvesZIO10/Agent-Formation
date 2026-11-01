<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMembership, MissionToolRegistryInterface, OperationGateway, MissionRunner, MissionArtifacts, MissionBillingInterface};
use AgentWork\Infrastructure\OpenAi\{AgentsClient, SessionConfiguration};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
final class AgentMemoriesTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $owner;
    private WorkspaceEntity $workspace;
    private \AgentWork\Application\AgentMemories $memories;
    private array $calls = [];
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace(); $this->owner = $owner; $this->workspace = $workspace;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($this->store, $em, $membership));

        $client = new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient(new MockHttpClient(function ($method, $url) {
            $this->calls[] = [$method, $url];
            if ($method === 'POST') return new MockResponse('{"id":"memory_store_1"}');
            if ($method === 'DELETE') return new MockResponse('', ['http_code' => 204]);
            return new MockResponse('{"data":[],"has_more":false}');
        }), 'test');
        $this->memories = new \AgentWork\Application\AgentMemories($this->store, $access, $client);
    }
    private function createMemory(): array
    {
        return $this->memories->create($this->workspace, $this->owner, ['name' => 'Preferences', 'scope' => 'user', 'retention_days' => 90], 'memory-1');
    }
    public function testCreateReplayAndDeleteReplayRemainIdempotent(): void
    {
        $first = $this->createMemory(); self::assertSame($first, $this->createMemory());
        self::assertCount(1, $this->calls);
        $this->memories->change($first['id'], $this->workspace, $this->owner, ['action' => 'delete_store'], 'delete-1');
        $this->memories->change($first['id'], $this->workspace, $this->owner, ['action' => 'delete_store'], 'delete-1');
        self::assertCount(2, $this->calls);
        self::assertSame([], $this->memories->visible($this->workspace, $this->owner));
    }
    public function testAnotherWorkspaceCannotReadMemoryOrTriggerProviderRequest(): void
    {
        $memory = $this->createMemory(); [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        try { $this->memories->read($memory['id'], $otherWorkspace, $otherUser, 'contents'); self::fail(); }
        catch (\AgentWork\Domain\MissionException $e) { self::assertGreaterThanOrEqual(400, $e->httpStatus); }
        self::assertCount(1, $this->calls);
    }
    public function testSharedMountsAreReadOnlyAndLearningRequiresOptIn(): void
    {
        $memory = $this->createMemory();
        $mission = ['workspace_id' => (string) $this->workspace->getId(), 'owner_id' => (string) $this->owner->getId(), 'payload' => ['collaborators' => [], 'configuration' => ['profile' => ['anthropic' => ['memory_refs' => [['id' => $memory['id']]]]]]]];
        self::assertSame('read_only', $this->memories->mounts($mission)[0]['access']);
        $mission['payload']['configuration']['profile']['anthropic']['memory_refs'][0]['access'] = 'read_write';
        $this->expectExceptionMessage('persistent_learning_not_enabled'); $this->memories->mounts($mission);
    }
    public function testExpiredMemoryCannotBeMountedButCanBeExported(): void
    {
        $memory = $this->createMemory(); $row = $this->store->get($memory['id']); $row['payload']['expires_at'] = time() - 1; $this->store->save($row);
        self::assertSame(['data' => []], $this->memories->read($memory['id'], $this->workspace, $this->owner, 'export'));
        $mission = ['workspace_id' => (string) $this->workspace->getId(), 'owner_id' => (string) $this->owner->getId(), 'payload' => ['configuration' => ['profile' => ['anthropic' => ['memory_refs' => [['id' => $memory['id']]]]]]]];
        $this->expectExceptionMessage('memory_review_or_renewal_required'); $this->memories->mounts($mission);
    }
}
