<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Instructions;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class AssistantInstructionsInjectionTest extends TestCase
{
    public function testBuilderIncludesAssistantInstructions(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $assistant = (new AssistantEntity(new Name('Instruction test')))
            ->setInstructions(new Instructions('Follow the private assistant playbook.'));
        $message = MessageEntity::userMessage(
            $conversation,
            new Content('Hello'),
            $user,
            new Model('test-chat-model'),
            new CreditCount(0),
            assistant: $assistant
        );

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getToolsForMessage')
            ->with($message)
            ->willReturn(new \ArrayIterator());

        // g02: the platform's content rules always follow the assistant's own instructions.
        self::assertSame(
            "Follow the private assistant playbook.\n\n" . PersonalizationBuilder::CONTENT_RULES,
            (new InstructionsBuilder($tools, new PersonalizationBuilder()))->build($message)
        );
    }

    public function testOpenAiAndXAiSendTheBuiltInstructions(): void
    {
        $root = dirname(__DIR__, 3);

        foreach ([
            'src/Ai/Infrastructure/Services/OpenAi/MessageService.php',
            'src/Ai/Infrastructure/Services/xAi/MessageService.php',
        ] as $relativePath) {
            $source = file_get_contents($root . '/' . $relativePath) ?: '';

            self::assertStringContainsString(
                '$instructions = $this->instructions->build($message, $model);',
                $source,
                $relativePath
            );
            self::assertStringContainsString(
                '$body[\'instructions\'] = $instructions;',
                $source,
                $relativePath
            );
        }
    }
}
