<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\MessageResource;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MessageResourceToolPartsTest extends TestCase
{
    public function testOpenToolTagIsParsedAsPendingToolCall(): void
    {
        $parts = $this->parse(
            '<think>The user wants a PDF.</think>'
            . '<tool name="generate_pdf" params=\'{"content":"Hello","title":"Demo"}\'>'
        );

        self::assertSame('reasoning', $parts[0]['type']);
        self::assertSame('The user wants a PDF.', $parts[0]['text']);
        self::assertSame('tool', $parts[1]['type']);
        self::assertSame('generate_pdf', $parts[1]['name']);
        self::assertSame(['content' => 'Hello', 'title' => 'Demo'], $parts[1]['params']);
        self::assertNull($parts[1]['result']);

        $visibleText = implode('', array_map(
            static fn(array $part): string => (string) ($part['text'] ?? $part['content'] ?? ''),
            array_filter($parts, static fn(array $part): bool => $part['type'] === 'text')
        ));

        self::assertStringNotContainsString('<tool', $visibleText);
        self::assertStringNotContainsString('generate_pdf', $visibleText);
    }

    public function testClosedToolTagStillKeepsResult(): void
    {
        $parts = $this->parse(
            '<tool name="web_scrap" params=\'{"url":"https:\/\/example.com"}\'>Example Domain</tool>'
        );

        self::assertSame('tool', $parts[0]['type']);
        self::assertSame('web_scrap', $parts[0]['name']);
        self::assertSame(['url' => 'https://example.com'], $parts[0]['params']);
        self::assertSame('Example Domain', $parts[0]['result']);
    }

    public function testOpenToolTagsAreParsedForAllToolFamilies(): void
    {
        foreach (
            [
            'generate_pdf' => ['title' => 'Demo PDF'],
            'generate_image' => ['prompt' => 'A tiny UI test'],
            'google_search' => ['query' => 'actualité IA'],
            'embedding_search' => ['query' => 'résumé'],
            'knowledge_base' => ['query' => 'source assistant'],
            'work_folder_context' => ['work_folder_id' => '019ee687-c7a8-7197-9f25-bae6fc31d6ef'],
            'editor_document_context' => ['document_id' => '019ee687-c7a8-7197-9f25-bae6fc31d6ef'],
            ] as $toolName => $params
        ) {
            $parts = $this->parse(sprintf(
                '<tool name="%s" params=\'%s\'>',
                $toolName,
                json_encode($params, JSON_THROW_ON_ERROR)
            ));

            self::assertSame('tool', $parts[0]['type']);
            self::assertSame($toolName, $parts[0]['name']);
            self::assertSame($params, $parts[0]['params']);
            self::assertNull($parts[0]['result']);
        }
    }

    public function testAttachedImageLibraryItemIsHiddenWhenOutputFileIsAlreadyAttached(): void
    {
        $resource = new MessageResource($this->createMock(MessageEntity::class));
        $method = new ReflectionMethod(MessageResource::class, 'isAttachedImageItem');
        $method->setAccessible(true);

        $file = $this->createImageFile();
        $image = new ImageEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('openai/gpt-image-2')
        );
        $image->setOutputFile($file);

        self::assertTrue($method->invoke($resource, $image, [(string) $file->getId()]));
        self::assertFalse($method->invoke($resource, $image, []));
    }

    public function testResourceFallsBackToLegacyContentWhenPartsAreEmpty(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage(
            $conversation,
            $user,
            '<think>Checking the request.</think>Final answer'
        );

        $parts = new ReflectionProperty(MessageEntity::class, 'parts');
        $parts->setValue($message, new Parts());

        $data = (new MessageResource($message))->jsonSerialize();

        self::assertSame('reasoning', $data['parts'][0]['type']);
        self::assertSame('Final answer', $data['parts'][1]['text']);
        self::assertSame('Final answer', $data['content']);
    }

    public function testLegacyReasoningSummaryIsPlainButReasoningTextIsPreserved(): void
    {
        $raw = "**Refining the French Phrase** I'm currently focusing on a smoother draft.";
        $parts = $this->parse('<think>' . $raw . '</think>Final answer');

        self::assertSame('reasoning', $parts[0]['type']);
        self::assertSame('Refining the French Phrase', $parts[0]['sections'][0]['title']);
        self::assertSame($raw, $parts[0]['text']);
        self::assertSame('Final answer', $parts[1]['text']);
    }

    public function testAssistantWithOnlyGeneratedFileGetsCompatibleNarrative(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parent = Fixtures::userMessage($conversation, $user, 'Create a PDF');
        $message = Fixtures::assistantMessage($conversation, $parent);
        $message->addFile(new FileEntity(
            new Storage('local'),
            new ObjectKey('documents/report.pdf'),
            new Url('https://example.test/report.pdf'),
            new Size(100)
        ));

        $data = (new MessageResource($message))->jsonSerialize();

        self::assertSame('text', $data['parts'][0]['type']);
        self::assertStringContainsString('PDF is ready', $data['parts'][0]['text']);
        self::assertSame($data['parts'][0]['text'], $data['content']);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function parse(string $content): array
    {
        $resource = new MessageResource($this->createMock(MessageEntity::class));
        $method = new ReflectionMethod(MessageResource::class, 'parseContentParts');
        $method->setAccessible(true);

        return $method->invoke($resource, new Content($content));
    }

    private function createImageFile(): ImageFileEntity
    {
        return new ImageFileEntity(
            new Storage('external'),
            new ObjectKey('images/test.png'),
            new Url('https://example.com/images/test.png'),
            new Size(1024),
            new Width(1024),
            new Height(768),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj')
        );
    }
}
