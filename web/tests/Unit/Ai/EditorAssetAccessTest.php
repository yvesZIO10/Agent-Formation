<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Services\EditorAssetAccess;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * The media of a document follow the rights on their Library item, then the
 * workspace: who cannot read the item sees its place only, and cannot change
 * it, remove it by stealth or put such an item in.
 */
final class EditorAssetAccessTest extends TestCase
{
    public function testEachReaderSeesOnlyTheMediaTheirRightsAllowAndCannotChangeTheOthers(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Mia'), new LastName('Member'));
        $workspace->addUser($member);
        $member->setCurrentWorkspace($workspace);

        $private = $this->image($workspace, $owner, 'Brouillon privé', Visibility::PRIVATE);
        $shared = $this->image($workspace, $owner, 'Visuel partagé', Visibility::WORKSPACE);
        $binned = $this->image($workspace, $owner, 'À la corbeille', Visibility::WORKSPACE);
        $binned->trash($owner);
        [$otherOwner, $otherWorkspace] = Fixtures::userAndWorkspace();
        $foreign = $this->image($otherWorkspace, $otherOwner, 'Public ailleurs', Visibility::PUBLIC);

        $repository = (new InMemoryLibraryItemRepository())->add($private)->add($shared)->add($binned)->add($foreign);
        $assets = new EditorAssetAccess($repository, new LibraryItemAccessControl($this->createMock(Dispatcher::class)));

        $document = Fixtures::document($workspace, $owner, 'Brief');
        $value = ['blocks' => [
            ['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Pistes']],
            $this->block('a', $private),
            $this->block('b', $shared),
            $this->block('c', $binned),
            $this->block('d', $foreign),
            ['id' => 'e', 'type' => 'avataworkAsset', 'data' => ['asset_id' => 'link:1', 'asset_type' => 'file', 'title' => 'Lien du dossier']],
        ]];
        $document->setEditorValue($value);

        // The owner: their own private item and the shared one, not the bin nor another workspace.
        [$seen, $hidden] = $assets->forViewer($value, $owner, $document);
        self::assertTrue($hidden);
        self::assertSame(['p', 'a', 'b', 'c', 'd', 'e'], array_column($seen['blocks'], 'id'));
        self::assertSame('Brouillon privé', $seen['blocks'][1]['data']['title']);
        self::assertSame(['asset_id' => EditorAssetAccess::RESTRICTED], $seen['blocks'][3]['data']);
        self::assertSame(['asset_id' => EditorAssetAccess::RESTRICTED], $seen['blocks'][4]['data']);
        self::assertSame('Lien du dossier', $seen['blocks'][5]['data']['title']);

        // A member: the owner's private draft keeps its place and nothing else, title and link included.
        [$seen] = $assets->forViewer($value, $member, $document);
        self::assertSame(['asset_id' => EditorAssetAccess::RESTRICTED], $seen['blocks'][1]['data']);
        self::assertSame('Visuel partagé', $seen['blocks'][2]['data']['title']);
        self::assertStringNotContainsString('Brouillon privé', $assets->contentFor($document, $member));
        self::assertStringContainsString('Visuel partagé', $assets->contentFor($document, $member));

        // The member's save: the held-back block comes back as stored, their own changes stay,
        // and an item they cannot read is not put in.
        $sent = $seen;
        $sent['blocks'][1]['data'] = ['asset_id' => 'library:forged', 'title' => 'Écrasé', 'preview_url' => 'https://evil.example/x.png'];
        $sent['blocks'][2]['data']['caption'] = 'Légende du membre';
        $sent['blocks'][] = $this->block('f', $private);
        [$kept, $changed] = $assets->keepHidden($sent, $value, $member, $document);
        self::assertTrue($changed);
        self::assertSame(['p', 'a', 'b', 'c', 'd', 'e'], array_column($kept['blocks'], 'id'));
        self::assertSame($value['blocks'][1], $kept['blocks'][1]);
        self::assertSame('Légende du membre', $kept['blocks'][2]['data']['caption']);

        // Removing the block is an edit of the page, which the member may make.
        $without = ['blocks' => array_values(array_filter($seen['blocks'], fn (array $block) => $block['id'] !== 'a'))];
        self::assertSame(['p', 'b', 'c', 'd', 'e'], array_column($assets->keepHidden($without, $value, $member, $document)[0]['blocks'], 'id'));

        // Inserting: the account's rights, then the document's workspace.
        self::assertTrue($assets->canRead((string) $private->getId(), $owner, $document));
        self::assertFalse($assets->canRead((string) $private->getId(), $member, $document));
        self::assertTrue($assets->canRead((string) $shared->getId(), $member, $document));
        self::assertFalse($assets->canRead((string) $foreign->getId(), $owner, $document));
        self::assertFalse($assets->canRead('01a0f48e-d43c-7323-aa53-000000000000', $owner, $document));
    }

    public function testALinkToAPageIsNamedAsThePageIsNowAndOnlyForWhoMayReadIt(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(new Email('reader@example.test'), new FirstName('Rui'), new LastName('Reader'));
        $workspace->addUser($member);
        $member->setCurrentWorkspace($workspace);

        $page = Fixtures::document($workspace, $owner, 'Note de cadrage v2');
        $page->setVisibility(Visibility::PRIVATE);
        $assets = new EditorAssetAccess(
            (new InMemoryLibraryItemRepository())->add($page),
            new LibraryItemAccessControl($this->createMock(Dispatcher::class))
        );
        $document = Fixtures::document($workspace, $owner, 'Brief');
        $value = ['blocks' => [['id' => 'l', 'type' => 'avataworkAsset', 'data' => [
            'asset_id' => 'library:' . $page->getId(),
            'library_item_id' => (string) $page->getId(),
            'asset_type' => 'document',
            'presentation_mode' => 'attachment',
            'title' => 'Note de cadrage',
        ]]]];

        [$seen, $hidden] = $assets->forViewer($value, $owner, $document);
        self::assertFalse($hidden);
        self::assertSame('Note de cadrage v2', $seen['blocks'][0]['data']['title']);

        // Not shared with the member: neither the old title nor the new one.
        [$seen] = $assets->forViewer($value, $member, $document);
        self::assertSame(['asset_id' => EditorAssetAccess::RESTRICTED], $seen['blocks'][0]['data']);
    }

    private function image($workspace, UserEntity $owner, string $title, Visibility $visibility): ImageEntity
    {
        $image = Fixtures::image($workspace, $owner, $title);
        $image->setVisibility($visibility);

        return $image;
    }

    private function block(string $id, ImageEntity $image): array
    {
        return ['id' => $id, 'type' => 'avataworkAsset', 'data' => [
            'asset_id' => 'library:' . $image->getId(),
            'library_item_id' => (string) $image->getId(),
            'asset_type' => 'image',
            'presentation_mode' => 'media',
            'title' => $image->getTitle()->value,
            'preview_url' => 'https://cdn.example/' . $image->getId() . '.png',
        ]];
    }
}
