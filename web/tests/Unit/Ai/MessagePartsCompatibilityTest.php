<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\StreamPartAssembler;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Parts;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ReasoningPart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\LibraryItemPart;
use Ai\Domain\ValueObjects\Parts\FilePart;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\LegacyContentParser;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\Fixtures;

final class MessagePartsCompatibilityTest extends TestCase
{
    public function testAssemblerBuildsTextReasoningAndToolParts(): void
    {
        $assembler = new StreamPartAssembler();
        $parts = new PartCollection();

        $parts = $assembler->fold($parts, new TextDeltaPart('Hello '));
        $parts = $assembler->fold($parts, new TextDeltaPart('world'));
        $parts = $assembler->fold($parts, new ReasoningDeltaPart('Checking facts'));
        $parts = $assembler->fold($parts, new ToolCallPart('call-1', 'search', ['q' => 'Avatawork']));
        $parts = $assembler->fold($parts, new ToolResultPart('call-1', 'search', ['q' => 'Avatawork'], 'Found'));

        self::assertCount(3, $parts->all());
        self::assertSame('Hello world', $parts->toPlainText());
        self::assertInstanceOf(TextPart::class, $parts->all()[0]);
        self::assertInstanceOf(ReasoningPart::class, $parts->all()[1]);
        self::assertInstanceOf(ToolPart::class, $parts->all()[2]);
        self::assertSame('Found', $parts->all()[2]->result);
    }

    public function testLegacyMigrationKeepsContentAndAddsStructuredParts(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $legacy = 'Answer <think>Checking facts.</think><tool name="search" params=\'{"q":"Avatawork"}\'>Found</tool>';
        $message = Fixtures::userMessage($conversation, $user, $legacy);

        $property = new ReflectionProperty($message, 'parts');
        $property->setValue($message, new Parts());

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        (new LegacyContentMigrator(new LegacyContentParser(), $em))
            ->migrateConversation($conversation);

        self::assertSame($legacy, $message->getContent()->value);
        self::assertFalse($message->getParts()->isEmpty());
        self::assertSame('Answer ', $message->getText());
    }

    public function testGeneratedDocumentBecomesADocumentFilePart(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model('test-model'),
            new Title('Generated document')
        );
        $stream = new LibraryItemPart($document);

        $parts = (new StreamPartAssembler())->fold(new PartCollection(), $stream);

        self::assertInstanceOf(FilePart::class, $parts->all()[0]);
        self::assertSame('document', $parts->all()[0]->object);
        self::assertSame('document', $stream->jsonSerialize()['object']);
    }

    public function testLegacyContentRemainsAvailableWhenPartsAreAdded(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'legacy content');

        $message->setParts(new PartCollection([new TextPart('structured content')]));

        self::assertSame('structured content', $message->getContent()->value);
        self::assertSame('structured content', $message->getText());
    }

    public function testLegacyReasoningKeepsRawTextButUsesAPlainSummary(): void
    {
        $raw = "**Refining the French Phrase** I'm currently focusing on a smoother draft.";
        $parts = (new LegacyContentParser())->parseRaw('<think>' . $raw . '</think>');

        self::assertCount(1, $parts->all());
        self::assertInstanceOf(ReasoningPart::class, $parts->all()[0]);
        self::assertSame('Refining the French Phrase', $parts->all()[0]->latestSectionTitle());
        self::assertSame($raw, $parts->all()[0]->text);
    }
}
