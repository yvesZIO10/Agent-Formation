<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\CanvasDocuments;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;

/** 02/10 : un document du Canvas se modifie sur sa page de la Bibliothèque, qui suit ses versions. */
final class CanvasDocumentsTest extends TestCase
{
    public function testThePageFollowsTheDocumentAndGivesUpWhatWasNotSaved(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $content = "# Guide\n\nUn paragraphe.";
        $version = 1;
        $artifact = $this->createMock(ArtifactEntity::class);
        $artifact->method('getId')->willReturn(new Id('018f2c11-3333-7000-8000-000000000000'));
        $artifact->method('getTitle')->willReturn(new Title('guide.md'));
        $artifact->method('getModel')->willReturn(new Model('gpt-test'));
        $artifact->method('getConversation')->willReturn(null);
        $artifact->method('getContent')->willReturnCallback(function () use (&$content) { return new Content($content); });
        $artifact->method('getVersion')->willReturnCallback(function () use (&$version) { return $version; });

        $stored = null;
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('add')->willReturnCallback(function (AbstractLibraryItemEntity $item) use (&$stored, $repository) { $stored = $item; return $repository; });
        $repository->method('ofExternalId')->willReturnCallback(function ($externalId) use (&$stored) {
            return $stored ?? throw new LibraryItemNotFoundException($externalId);
        });
        $pages = new CanvasDocuments($repository, $this->createMock(EntityManagerInterface::class));

        $page = $pages->page($artifact, $workspace, $user);
        self::assertSame(['header', 'paragraph'], array_column($page->getEditorValue()['blocks'], 'type'));
        self::assertSame('018f2c11-3333-7000-8000-000000000000', $page->getMeta('canvas_artifact_id'));
        self::assertSame($page, $pages->page($artifact, $workspace, $user), 'one page per document');

        // Written on the page, then given up: the page as it was saved.
        $saved = $page->getEditorValue();
        $page->setEditorValue(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Brouillon']]]]);
        $pages->discard($page, $artifact);
        self::assertSame($saved, $page->getEditorValue());

        // Saved as version 2: kept as it is the next time.
        $page->setEditorValue(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Retouché']]]]);
        self::assertSame('Retouché', $pages->markdown($page));
        $version = 2;
        $pages->saved($page, $artifact);
        self::assertSame('Retouché', $pages->page($artifact, $workspace, $user)->getEditorValue()['blocks'][0]['data']['text']);

        // The assistant writes version 3: the page holds it when it opens again.
        $content = "Écrit par l'assistant.";
        $version = 3;
        self::assertSame("Écrit par l'assistant.", $pages->markdown($pages->page($artifact, $workspace, $user)));
    }
}
