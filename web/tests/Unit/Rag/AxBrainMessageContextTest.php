<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Avatawork\AxBrain\SearchWorkspaceKnowledge;
use Billing\Domain\ValueObjects\CreditCount;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\WorkspaceKnowledgeAvailabilityService;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use Rag\Application\Services\WorkspaceKnowledgeRetrievalService;
use Tests\Support\Fixtures;
use Workspace\Domain\ValueObjects\Name;

require_once dirname(__DIR__, 3) . '/packages/avatawork/ax-brain/src/SearchWorkspaceKnowledge.php';

final class AxBrainMessageContextTest extends TestCase
{
    private array $environment;

    protected function setUp(): void
    {
        $this->environment = $_ENV;
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = 'approved-model';
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
    }

    public function testApprovedExecutionModelReachesRetrievalEvenWithDifferentMessageModelAndNullConversationModel(): void
    {
        $message = $this->message('old-unapproved-model');
        self::assertNull($message->getConversation()->getModel()->value);
        $tool = $this->tool();
        $retrieval = (new \ReflectionClass(WorkspaceKnowledgeRetrievalService::class))->newInstanceWithoutConstructor();
        // The real retrieval policy is the next boundary after model approval.
        // Stop there intentionally: no provider can be called by this test.
        (new \ReflectionProperty($retrieval, 'policy'))->setValue($retrieval,
            new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService(false)));
        (new \ReflectionProperty($tool, 'retrieval'))->setValue($tool, $retrieval);
        $response = $tool->callForMessage($message, new Model('approved-model'), params: ['query' => 'Lagon Aurora?']);
        self::assertSame('KNOWLEDGE_DISABLED', json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)['reason']);
    }

    public function testOneAnswerSearchesAtMostThreeTimesThenIsToldToAnswer(): void
    {
        $message = $this->message('approved-model');
        $tool = $this->tool();
        $retrieval = (new \ReflectionClass(WorkspaceKnowledgeRetrievalService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($retrieval, 'policy'))->setValue($retrieval,
            new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService(false)));
        (new \ReflectionProperty($tool, 'retrieval'))->setValue($tool, $retrieval);
        $reasons = [];
        for ($i = 0; $i < SearchWorkspaceKnowledge::MAX_SEARCHES_PER_ANSWER + 1; $i++) {
            $response = $tool->callForMessage($message, new Model('approved-model'), params: ['query' => "Lagon Aurora $i?"]);
            $reasons[] = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)['reason'];
        }
        self::assertSame(['KNOWLEDGE_DISABLED', 'KNOWLEDGE_DISABLED', 'KNOWLEDGE_DISABLED', 'SEARCH_LIMIT_REACHED'], $reasons);
        // Another answer starts its own count.
        $other = $tool->callForMessage($this->message('approved-model'), new Model('approved-model'), params: ['query' => 'Lagon Aurora?']);
        self::assertSame('KNOWLEDGE_DISABLED', json_decode($other->content, true, flags: JSON_THROW_ON_ERROR)['reason']);
    }

    public function testUnapprovedEffectiveModelCannotUseApprovedOriginalMessageOrForgedModelArgument(): void
    {
        $response = $this->tool()->callForMessage($this->message('approved-model'), new Model('unapproved-model'), params: [
            'query' => 'Lagon Aurora?', 'model' => 'approved-model',
        ]);
        self::assertSame('KNOWLEDGE_MODEL_NOT_APPROVED', json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)['reason']);
    }

    public function testLegacyInvocationFailsClosedWithoutTrustedExecutionContext(): void
    {
        $message = $this->message('approved-model');
        $conversation = $message->getConversation();
        $response = $this->tool()->call($conversation, $conversation->getWorkspace(), $message->getUser(), params: [
            'query' => 'Lagon Aurora?', 'model' => 'approved-model',
        ]);
        self::assertSame('KNOWLEDGE_MODEL_NOT_APPROVED', json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)['reason']);
    }

    public function testAvailabilityUsesTheMessageModelBeforeCheckingWorkspaceReadiness(): void
    {
        $tool = $this->tool();
        $availability = (new \ReflectionClass(WorkspaceKnowledgeAvailabilityService::class))->newInstanceWithoutConstructor();
        $sources = $this->createMock(SharePointSourceScopeRepositoryInterface::class);
        $sources->expects(self::exactly(2))->method('listForWorkspace')->willReturn([]);
        $connections = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('listForWorkspace')->willReturn([]);
        foreach ([
            'sources' => $sources,
            'microsoftConnections' => $connections,
            'policy' => new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService(false)),
        ] as $property => $value) {
            (new \ReflectionProperty($availability, $property))->setValue($availability, $value);
        }
        (new \ReflectionProperty($tool, 'availability'))->setValue($tool, $availability);
        // The approved message reaches readiness, which is deliberately disabled.
        self::assertFalse($tool->isAvailableFor($this->message('approved-model')));
        // The unapproved message never queries the workspace readiness dependencies.
        self::assertFalse($tool->isAvailableFor($this->message('unapproved-model')));
        // Regeneration approves the new effective model despite the old message model.
        self::assertFalse($tool->isAvailableForModel($this->message('unapproved-model'), new Model('approved-model')));
        // Switching away from an approved model must not query readiness.
        self::assertFalse($tool->isAvailableForModel($this->message('approved-model'), new Model('unapproved-model')));
    }

    private function message(string $model): MessageEntity
    {
        [$user] = Fixtures::userAndWorkspace();
        $workspace = $user->createWorkspace(new Name('Enterprise model test'));
        return MessageEntity::userMessage(new ConversationEntity($workspace, $user), new Content('Lagon Aurora?'),
            $user, new Model($model), new CreditCount(0));
    }

    private function tool(): SearchWorkspaceKnowledge
    {
        $tool = (new \ReflectionClass(SearchWorkspaceKnowledge::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($tool, 'models'))->setValue($tool, new ApprovedKnowledgeModelPolicy());
        return $tool;
    }
}
