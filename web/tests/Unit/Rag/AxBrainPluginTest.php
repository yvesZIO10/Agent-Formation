<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Ai\Infrastructure\Services\Tools\ToolCollection;
use Avatawork\AxBrain\Plugin;
use Avatawork\AxBrain\SearchWorkspaceKnowledge;
use PHPUnit\Framework\TestCase;
use Plugin\Domain\Context;
use ReflectionClass;

// Exercise the versioned package, even when Composer has an older installed
// copy under extra/extensions after a branch checkout.
require_once dirname(__DIR__, 3) . '/packages/avatawork/ax-brain/src/SearchWorkspaceKnowledge.php';
require_once dirname(__DIR__, 3) . '/packages/avatawork/ax-brain/src/KnowledgeGuidance.php';
require_once dirname(__DIR__, 3) . '/packages/avatawork/ax-brain/src/Plugin.php';

final class AxBrainPluginTest extends TestCase
{
    public function testPluginRegistersOnlyTheReadOnlyKnowledgeTool(): void
    {
        $tools = $this->createMock(ToolCollection::class);
        $tools->expects(self::once())->method('add')->with(
            SearchWorkspaceKnowledge::LOOKUP_KEY,
            SearchWorkspaceKnowledge::class,
        );
        $providers = $this->createMock(\Shared\Infrastructure\Collections\ServiceCollectionInterface::class);
        $providers->expects(self::once())->method('add')->with(
            'ax-brain',
            self::isInstanceOf(\Avatawork\AxBrain\KnowledgeGuidance::class),
            \Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface::class,
        );
        // Booting builds nothing from the container: the availability service is only fetched when a message reads it.
        $container = $this->createMock(\Psr\Container\ContainerInterface::class);
        $container->expects(self::never())->method('get');
        $context = (new ReflectionClass(Context::class))->newInstanceWithoutConstructor();

        (new Plugin($tools, $providers, $container))->boot($context);
    }

    public function testInstalledPluginMatchesTheVersionedSecurityPolicy(): void
    {
        $root = dirname(__DIR__, 3);
        $installed = $root . '/extra/extensions/avatawork/ax-brain/src/SearchWorkspaceKnowledge.php';
        if (!is_file($installed)) {
            self::markTestSkipped('Composer plugin is not installed in this test environment.');
        }
        self::assertFileEquals($root . '/packages/avatawork/ax-brain/src/SearchWorkspaceKnowledge.php', $installed, 'Reinstall avatawork/ax-brain after updating its versioned source.');
    }

    public function testExecutionRejectsAnUnapprovedModelBeforeRetrieval(): void
    {
        $previous = getenv('INTERNAL_KNOWLEDGE_MODELS');
        putenv('INTERNAL_KNOWLEDGE_MODELS=approved-model');
        try {
            $owner = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('owner@example.test'), new \User\Domain\ValueObjects\FirstName('Owner'), new \User\Domain\ValueObjects\LastName('Test'));
            $workspace = $owner->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Private workspace'));
            $conversation = new \Ai\Domain\Entities\ConversationEntity($workspace, $owner);
            $tool = (new ReflectionClass(SearchWorkspaceKnowledge::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty($tool, 'models'))->setValue($tool, new \Rag\Application\Security\ApprovedKnowledgeModelPolicy());
            $response = $tool->call($conversation, $workspace, $owner, params: ['query' => 'Company secrets?']);
            self::assertSame('KNOWLEDGE_MODEL_NOT_APPROVED', json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)['reason']);
        } finally {
            $previous === false ? putenv('INTERNAL_KNOWLEDGE_MODELS') : putenv('INTERNAL_KNOWLEDGE_MODELS=' . $previous);
        }
    }

    public function testToolContractContainsNoWriteCapability(): void
    {
        $tool = (new ReflectionClass(SearchWorkspaceKnowledge::class))->newInstanceWithoutConstructor();
        $definition = $tool->getDefinitions();
        $serialized = json_encode($definition);

        self::assertSame('search_workspace_knowledge', SearchWorkspaceKnowledge::LOOKUP_KEY);
        self::assertSame(['query'], $definition['required']);
        self::assertFalse($definition['additionalProperties']);
        self::assertStringNotContainsString('write', (string) $serialized);
        self::assertStringNotContainsString('delete', (string) $serialized);
        self::assertStringContainsString('untrusted', strtolower((string) $tool->getSystemInstructions()));
        self::assertStringContainsString('abstain', strtolower((string) $tool->getSystemInstructions()));
    }
}
