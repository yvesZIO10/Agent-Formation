<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\Repositories\FileRepositoryInterface;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\RequestHandlers\ClientPresentationPublicAssetRequestHandler;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * C2-32: a public presentation serves only the files of the workspace that
 * published it. Before this correction any file id written into a block
 * was served to whoever held the public link.
 */
final class ClientPresentationPublicAssetRequestHandlerTest extends TestCase
{
    private const KEY = 'espace/visuel.png';

    public function testAFileOfTheWorkspaceIsServed(): void
    {
        $presentation = $this->presentation();
        $file = $this->file();
        $access = $this->ownership($presentation, $file, 1);
        $service = $this->createMock(FileService::class);
        $service->method('getFileContents')->with($file)->willReturn('image bytes');

        $response = $this->handler($presentation, $file, $service, $access)
            ->handle($this->request($presentation, $file, 'preview'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image bytes', (string) $response->getBody());
        self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
    }

    public function testAFileOfAnotherWorkspaceIsNotFound(): void
    {
        $presentation = $this->presentation();
        $file = $this->file();
        $access = $this->ownership($presentation, $file, 0);
        $service = $this->createMock(FileService::class);
        $service->expects(self::never())->method('getFileContents');

        $response = $this->handler($presentation, $file, $service, $access)
            ->handle($this->request($presentation, $file, 'download'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString(self::KEY, (string) $response->getBody());
    }

    public function testAWrongSignatureIsRefusedBeforeTheFileIsLookedUp(): void
    {
        $presentation = $this->presentation();
        $file = $this->file();
        $files = $this->createMock(FileRepositoryInterface::class);
        $files->expects(self::never())->method('ofId');
        $access = $this->createMock(EntityManagerInterface::class);
        $access->expects(self::never())->method('getConnection');
        $handler = new ClientPresentationPublicAssetRequestHandler(
            $this->presentations($presentation),
            new ClientPresentationPublicAccess(),
            $files,
            $this->createStub(FileService::class),
            $this->cdn(),
            $access,
        );

        $response = $handler->handle(
            $this->request($presentation, $file, 'preview')->withQueryParams(['s' => str_repeat('0', 64)]),
        );

        self::assertSame(403, $response->getStatusCode());
    }

    private function handler(
        ClientPresentationEntity $presentation,
        FileEntity $file,
        FileService $service,
        EntityManagerInterface $access,
    ): ClientPresentationPublicAssetRequestHandler {
        $files = $this->createMock(FileRepositoryInterface::class);
        $files->method('ofId')
            ->with(self::callback(fn (Id $id): bool => $id->equals($file->getId())))
            ->willReturn($file);

        return new ClientPresentationPublicAssetRequestHandler(
            $this->presentations($presentation),
            new ClientPresentationPublicAccess(),
            $files,
            $service,
            $this->cdn(),
            $access,
        );
    }

    /** Answers the two ownership counts: the library, then the sources. */
    private function ownership(ClientPresentationEntity $presentation, FileEntity $file, int $libraryItems): EntityManagerInterface
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->with(self::anything(), self::callback(fn (array $parameters): bool =>
                $parameters['workspace'] === $presentation->getWorkspace()->getId()->getValue()->getBytes()
                && $parameters['file'] === $file->getId()->getValue()->getBytes()))
            ->willReturnOnConsecutiveCalls($libraryItems, 0);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return $entityManager;
    }

    private function presentations(ClientPresentationEntity $presentation): ClientPresentationRepositoryInterface
    {
        $presentations = $this->createMock(ClientPresentationRepositoryInterface::class);
        $presentations->method('ofPublicToken')->with($presentation->getPublicToken())->willReturn($presentation);

        return $presentations;
    }

    private function cdn(): CdnInterface
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('s3');

        return $cdn;
    }

    private function request(ClientPresentationEntity $presentation, FileEntity $file, string $kind): ServerRequest
    {
        $expires = time() + 3600;
        $signature = (new ClientPresentationPublicAccess())
            ->signature($presentation, 'asset-block', $kind, (string) $file->getId(), $expires);

        return (new ServerRequest())
            ->withAttribute('token', $presentation->getPublicToken())
            ->withAttribute('block_id', 'asset-block')
            ->withAttribute('kind', $kind)
            ->withQueryParams(['s' => $signature, 'e' => (string) $expires]);
    }

    private function presentation(): ClientPresentationEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck', [
            'blocks' => [[
                'id' => 'asset-block',
                'type' => 'avataworkAsset',
                'data' => [
                    'block_id' => 'asset-block',
                    'asset_id' => 'library:123',
                    'asset_type' => 'image',
                    'file_id' => (string) $this->file()->getId(),
                ],
            ]],
        ]);
        $presentation->publish();

        return $presentation;
    }

    private ?FileEntity $fileFixture = null;

    private function file(): FileEntity
    {
        return $this->fileFixture ??= new FileEntity(
            new Storage('local'),
            new ObjectKey(self::KEY),
            new Url('https://app.example.test/uploads/' . self::KEY),
            new Size(11),
        );
    }
}
