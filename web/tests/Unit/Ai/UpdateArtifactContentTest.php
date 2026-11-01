<?php

declare(strict_types=1);
namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\UpdateLibraryItemCommandHandler;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\{ArtifactFormat, Content, Model, Title};
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class UpdateArtifactContentTest extends TestCase
{
    public function testManualEditsPreserveMarkdownAndRevisionHistory(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $artifact = new ArtifactEntity($workspace, $user, new Model('test'), 'draft', new Title('Draft'), ArtifactFormat::MARKDOWN, new Content('Original'));
        $handler = new UpdateLibraryItemCommandHandler($this->createMock(LibraryItemRepositoryInterface::class));
        $text = "# Title\n\n**Bold** and *italic*\n\n- One\n- Two";
        $command = new UpdateLibraryItemCommand($artifact);
        $command->setContent($text);
        $handler->handle($command);
        self::assertSame($text, $artifact->getContent()->value);
        self::assertSame(2, $artifact->getVersion());
        self::assertCount(2, iterator_to_array($artifact->getVersions()));
        $handler->handle($command);
        self::assertSame(2, $artifact->getVersion());
        $command->setContent('');
        $handler->handle($command);
        self::assertSame('', $artifact->getContent()->value);
        self::assertSame(3, $artifact->getVersion());
    }
}
