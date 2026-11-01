<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationRenderer;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class ClientPresentationPublicAccessTest extends TestCase
{
    public function testPublicResourceRewritesAssetsAndRemovesPrivateFields(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity(
            $workspace,
            $user,
            $folder,
            'Client deck',
            [
                'time' => 1,
                'version' => '2.0.0',
                'blocks' => [
                    [
                        'id' => 'intro-block',
                        'type' => 'header',
                        'data' => ['text' => 'Intro', 'level' => 1],
                    ],
                    [
                        'id' => 'asset-block',
                        'type' => 'avataworkAsset',
                        'data' => [
                            'block_id' => 'asset-block',
                            'asset_id' => 'library:123',
                            'asset_type' => 'image',
                            'title' => 'Hero image',
                            'preview_url' => 'http://avatawork.localhost/uploads/private.png',
                            'thumbnail_url' => 'https://localhost/private.png',
                            'download_url' => '/app/library/private',
                            'file_id' => 'file-123',
                            'cover_file_id' => 'cover-123',
                            'snapshot' => [
                                'metadata' => [
                                    'preview_url' => 'http://avatawork.localhost/uploads/private.png',
                                    'thumbnail_url' => 'https://localhost/private.png',
                                    'download_url' => '/app/library/private',
                                    'href' => '/app/work-folders/private',
                                ],
                            ],
                        ],
                    ],
                ],
            ]
        );
        $presentation->setMetadata([
            'share' => ['password_hash' => 'secret'],
            'analytics' => ['link_opens' => 12],
        ]);
        $presentation->publish();

        $service = new ClientPresentationPublicAccess();
        $resource = $service->resource($presentation, [[
            'id' => 'comment-1',
            'author_name' => 'Client',
            'author_email' => 'client@example.test',
            'message' => 'Looks good.',
        ]]);

        self::assertArrayNotHasKey('metadata', $resource);
        self::assertArrayNotHasKey('analytics', $resource);
        self::assertArrayNotHasKey('recipients', $resource);
        self::assertArrayNotHasKey('workspace_id', $resource);
        self::assertArrayNotHasKey('user_id', $resource);
        self::assertArrayNotHasKey('folder', $resource);
        self::assertArrayNotHasKey('author_email', $resource['comments'][0]);

        $asset = $resource['content']['blocks'][1]['data'];
        self::assertStringStartsWith('/p/' . $presentation->getPublicToken() . '/assets/asset-block/preview?e=', $asset['preview_url']);
        self::assertStringStartsWith('/p/' . $presentation->getPublicToken() . '/assets/asset-block/thumbnail?e=', $asset['thumbnail_url']);
        self::assertStringStartsWith('/p/' . $presentation->getPublicToken() . '/assets/asset-block/download?e=', $asset['download_url']);

        $encoded = json_encode($resource, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('localhost', $encoded);
        self::assertStringNotContainsString('/app/work-folders/private', $encoded);
        self::assertStringNotContainsString('file-123', $encoded);
        self::assertStringNotContainsString('library:123', $encoded);
        self::assertStringNotContainsString('password_hash', $encoded);

        $html = (new ClientPresentationRenderer())->exportHtml(
            $presentation->getTitle(),
            $resource['content'],
            ['branding_title' => 'Client preview']
        );

        self::assertStringContainsString('/p/' . $presentation->getPublicToken() . '/assets/asset-block/preview?e=', $html);
        self::assertStringNotContainsString('localhost', $html);
        self::assertStringNotContainsString('/app/library/private', $html);
    }

    /** Audit Infosoluces C2-33 : un lien de fichier valait pour toujours, sans le mot de passe. */
    public function testAFileLinkExpiresAndDiesWhenThePasswordChanges(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck', ['blocks' => []]);
        $presentation->setMetadata(['share' => ['password_hash' => password_hash('first', PASSWORD_DEFAULT)]]);
        $presentation->publish();
        $service = new ClientPresentationPublicAccess();
        $expires = time() + 3600;
        $signature = $service->signature($presentation, 'block', 'preview', 'file-1', $expires);

        self::assertTrue($service->signatureMatches($presentation, 'block', 'preview', 'file-1', $signature, $expires));
        self::assertFalse($service->signatureMatches($presentation, 'block', 'preview', 'file-1', $signature, $expires + 1));

        $past = time() - 1;
        self::assertFalse($service->signatureMatches($presentation, 'block', 'preview', 'file-1', $service->signature($presentation, 'block', 'preview', 'file-1', $past), $past));

        $presentation->setMetadata(['share' => ['password_hash' => password_hash('second', PASSWORD_DEFAULT)]]);
        self::assertFalse($service->signatureMatches($presentation, 'block', 'preview', 'file-1', $signature, $expires));
    }

    public function testCommentTargetsMustMatchExistingAssetBlocks(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity(
            $workspace,
            $user,
            $folder,
            'Client deck',
            [
                'blocks' => [[
                    'id' => 'asset-block',
                    'type' => 'avataworkAsset',
                    'data' => [
                        'block_id' => 'asset-block',
                        'asset_id' => 'library:123',
                        'asset_type' => 'video',
                    ],
                ]],
            ]
        );

        $service = new ClientPresentationPublicAccess();

        self::assertSame(
            ['asset-block', 'video', 'library:123'],
            $service->validateCommentTarget($presentation, 'asset-block', 'library:123', 'video')
        );
        self::assertSame(
            [null, null, null],
            $service->validateCommentTarget($presentation, 'asset-block', 'library:999', 'video')
        );
        self::assertSame(
            [null, null, null],
            $service->validateCommentTarget($presentation, 'missing-block', 'library:123', 'video')
        );
    }
}
