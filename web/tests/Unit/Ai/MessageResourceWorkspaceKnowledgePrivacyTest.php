<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Parts;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\MessageResource;
use ReflectionProperty;
use Tests\Support\Fixtures;

final class MessageResourceWorkspaceKnowledgePrivacyTest extends TestCase
{
    private const TOOL = 'search_workspace_knowledge';
    private const PRIVATE_PASSAGE = 'SYNTHETIC_PRIVATE_PASSAGE_NOT_FOR_BROWSER';
    private const PROVIDER_REFERENCE = 'pinecone_internal_provider_file_9f5d';

    public function testStoredInternalPayloadIsRedactedWithoutChangingAnswerCitationCardsOrOtherTools(): void
    {
        $message = $this->message();
        $internal = json_encode(['status' => 'ok', 'passages' => [['text' => self::PRIVATE_PASSAGE]],
            'provider_file_id' => self::PROVIDER_REFERENCE], JSON_THROW_ON_ERROR);
        $source = new SourcePart('https://tenant.sharepoint.com/sites/team/report.txt', 'Rapport approuvé', null, 'S1');
        $otherTool = new ToolPart('public-call', 'web_read', ['url' => 'https://example.test'], 'result', 'Public result');
        $message->setParts(new PartCollection([
            new ToolPart('knowledge-call', self::TOOL, ['query' => 'private-query-' . self::PRIVATE_PASSAGE], 'result', $internal),
            $source, new TextPart('Réponse validée et sourcée. [S1]'), $otherTool,
        ]));

        $resource = new MessageResource($message);
        $data = $resource->jsonSerialize();
        $json = json_encode($resource, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::PRIVATE_PASSAGE, $json);
        self::assertStringNotContainsString(self::PROVIDER_REFERENCE, $json);
        self::assertSame([
            'type' => 'tool', 'id' => 'knowledge-call', 'name' => self::TOOL,
            'params' => [], 'state' => 'result', 'result' => null,
        ], $data['parts'][0]);
        self::assertSame($source->toArray(), $data['parts'][1]);
        self::assertSame('Réponse validée et sourcée. [S1]', $data['content']);
        self::assertSame($otherTool->toArray(), $data['parts'][3]);
        self::assertSame($internal, $message->getParts()->findToolById('knowledge-call')->result,
            'Presentation must not mutate persisted tool evidence used by the model or guard.');
    }

    public function testLegacyMixedContentRetainsItsVisibleAnswerButNotPrivateToolArgumentsOrResult(): void
    {
        $message = $this->legacyMessage(
            '<tool name="search_workspace_knowledge" params=\'{"query":"' . self::PRIVATE_PASSAGE . '"}\'>'
            . '{"provider_file_id":"' . self::PROVIDER_REFERENCE . '","passages":["' . self::PRIVATE_PASSAGE . '"]}</tool>'
            . 'Réponse validée. [S1]'
            . '<tool name="web_read" params=\'{"url":"https://example.test"}\'>Public content</tool>'
        );
        $resource = new MessageResource($message);
        $data = $resource->jsonSerialize();
        $json = json_encode($resource, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::PRIVATE_PASSAGE, $json);
        self::assertStringNotContainsString(self::PROVIDER_REFERENCE, $json);
        self::assertSame([], $data['parts'][0]['params']);
        self::assertNull($data['parts'][0]['result']);
        self::assertSame('Réponse validée. [S1]', $data['content']);
        self::assertSame(['url' => 'https://example.test'], $data['parts'][2]['params']);
        self::assertSame('Public content', $data['parts'][2]['result']);
    }

    /** @dataProvider toolOnlyStates */
    public function testToolOnlyLegacyContentNeverReturnsTheRawFallback(bool $closed): void
    {
        $raw = '<tool name="search_workspace_knowledge" params=\'{"query":"' . self::PRIVATE_PASSAGE . '"}\'>'
            . self::PROVIDER_REFERENCE . ($closed ? '</tool>' : '');
        $resource = new MessageResource($this->legacyMessage($raw));
        $data = $resource->jsonSerialize();
        $json = json_encode($resource, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::PRIVATE_PASSAGE, $json);
        self::assertStringNotContainsString(self::PROVIDER_REFERENCE, $json);
        self::assertNull($data['content']);
        self::assertSame($closed ? 'result' : 'call', $data['parts'][0]['state']);
        self::assertSame(self::TOOL, $data['parts'][0]['name']);
        self::assertSame([], $data['parts'][0]['params']);
        self::assertNull($data['parts'][0]['result']);
    }

    public static function toolOnlyStates(): array
    {
        return ['completed historical tool' => [true], 'interrupted historical tool' => [false]];
    }

    public function testStructuredToolOnlyMessageCannotReintroduceHistoricalRawContent(): void
    {
        $message = $this->message();
        $message->setParts(new PartCollection([
            new ToolPart('knowledge-call', self::TOOL, [], 'result', self::PRIVATE_PASSAGE),
        ]));
        $message->setContent(new Content('<tool name="search_workspace_knowledge">' . self::PROVIDER_REFERENCE . '</tool>'));
        $resource = new MessageResource($message);
        self::assertNull($resource->jsonSerialize()['content']);
        self::assertStringNotContainsString(self::PROVIDER_REFERENCE, json_encode($resource, JSON_THROW_ON_ERROR));
    }

    private function message(): MessageEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        return Fixtures::assistantMessage($conversation, Fixtures::userMessage($conversation, $user, 'Question de test.'));
    }

    private function legacyMessage(string $content): MessageEntity
    {
        $message = $this->message();
        $message->setContent(new Content($content));
        (new ReflectionProperty(MessageEntity::class, 'parts'))->setValue($message, new Parts());
        return $message;
    }
}
