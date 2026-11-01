<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ProviderFrameAuthorizationTest extends TestCase
{
    public function testCapabilityResponseUrlsAreRejectedBeforeDispatch(): void
    {
        $user = $this->user('frame-owner@example.test');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::never())->method('ofId');

        $handler = $this->handler(
            $dispatcher,
            $repository,
            $this->createMock(CdnInterface::class),
        );

        try {
            $handler->handle($this->request($user, [
                'model' => 'fal-ai/video',
                'frame_response_urls' => [
                    'https://queue.fal.run/provider/request-secret',
                ],
            ]));
            self::fail('Provider capability URLs must not be accepted.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_response_urls', $error->param);
        }
    }

    public function testClientFrameUrlsAreRejectedBeforeLookupOrDispatch(): void
    {
        $user = $this->user('frame-url-rejected@example.test');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::never())->method('ofId');

        try {
            $this->handler(
                $dispatcher,
                $repository,
                $this->createMock(CdnInterface::class),
            )->handle($this->request($user, [
                'model' => 'fal-ai/video',
                'frame_urls' => ['https://attacker.example/frame.png'],
                'frame_library_item_ids' => ['ignored-after-rejection'],
            ]));
            self::fail('Client frame capability URLs must not be accepted.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_urls', $error->param);
        }
    }

    public function testAuthorizedLibraryFrameIsUploadedServerSide(): void
    {
        $user = $this->user('authorized-frame@example.test');
        $workspace = $user->getCurrentWorkspace();
        $contents = $this->png();
        $image = new ImageEntity(
            $workspace,
            $user,
            new Model('fal-ai/image'),
        );
        $image->setOutputFile(new ImageFileEntity(
            new Storage('local'),
            new ObjectKey('private/authorized-frame.png'),
            new Url('https://stale.invalid/authorized-frame.png'),
            new Size(strlen($contents)),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));

        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::once())->method('ofId')->willReturn($image);

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getUrl');

        $files = $this->createMock(FileService::class);
        $files->expects(self::once())
            ->method('getFileContents')
            ->with($image->getOutputFile())
            ->willReturn($contents);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (GenerateVideoCommand $command) use ($contents): bool {
                $frames = $command->params['frames'] ?? null;
                if (
                    isset($command->params['frame_urls'])
                    || !is_array($frames)
                    || count($frames) !== 1
                    || !$frames[0] instanceof UploadedFileInterface
                ) {
                    return false;
                }

                $frame = $frames[0];
                return $frame->getClientMediaType() === 'image/png'
                    && $frame->getClientFilename() === 'provider-library-frame.png'
                    && (string) $frame->getStream() === $contents;
            }))
            ->willReturn(new VideoEntity(
                $workspace,
                $user,
                new Model('fal-ai/video'),
            ));

        $response = $this->handler($dispatcher, $repository, $cdn, $files)->handle(
            $this->request($user, [
                'model' => 'fal-ai/video',
                'frame_library_item_ids' => [(string) $image->getId()],
            ]),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUnreadableLibraryFrameIsRejectedBeforeDispatch(): void
    {
        $user = $this->user('unreadable-frame@example.test');
        $workspace = $user->getCurrentWorkspace();
        $image = new ImageEntity(
            $workspace,
            $user,
            new Model('fal-ai/image'),
        );
        $image->setOutputFile(new ImageFileEntity(
            new Storage('local'),
            new ObjectKey('missing/frame.png'),
            new Url('https://stale.invalid/missing-frame.png'),
            new Size(1024),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));

        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::once())->method('ofId')->willReturn($image);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getUrl');
        $files = $this->createMock(FileService::class);
        $files->expects(self::once())
            ->method('getFileContents')
            ->willThrowException(new \RuntimeException('storage unavailable'));

        try {
            $this->handler($dispatcher, $repository, $cdn, $files)->handle(
                $this->request($user, [
                    'model' => 'fal-ai/video',
                    'frame_library_item_ids' => [(string) $image->getId()],
                ]),
            );
            self::fail('An unreadable library frame must not reach the provider.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_library_item_ids', $error->param);
            self::assertSame(
                'A selected library frame could not be read.',
                $error->getMessage(),
            );
        }
    }

    public function testPrivateColleagueFrameIsUniformlyHidden(): void
    {
        $owner = $this->user('private-frame-owner@example.test');
        $workspace = $owner->getCurrentWorkspace();
        $colleague = $this->user('private-frame-colleague@example.test');
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $image = new ImageEntity(
            $workspace,
            $owner,
            new Model('fal-ai/image'),
            visibility: Visibility::PRIVATE,
        );
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::once())->method('ofId')->willReturn($image);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getUrl');
        $files = $this->createMock(FileService::class);
        $files->expects(self::never())->method('getFileContents');

        try {
            $this->handler($dispatcher, $repository, $cdn, $files)->handle(
                $this->request($colleague, [
                    'model' => 'fal-ai/video',
                    'frame_library_item_ids' => [(string) $image->getId()],
                ]),
            );
            self::fail('A private colleague frame must be hidden.');
        } catch (NotFoundException $error) {
            self::assertSame('frame_library_item_ids', $error->param);
            self::assertSame('resource_not_found', $error->errorCode);
        }
    }

    private function handler(
        Dispatcher $dispatcher,
        LibraryItemRepositoryInterface $repository,
        CdnInterface $cdn,
        ?FileService $files = null,
    ): VideoApi {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return new VideoApi(
            $validator,
            $dispatcher,
            $repository,
            $cdn,
            new LibraryItemAccessControl(
                $this->createStub(Dispatcher::class),
                new LibraryItemReadPolicy(),
            ),
            $files ?? $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );
    }

    private function request(UserEntity $user, array $payload): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $user->getCurrentWorkspace())
            ->withParsedBody($payload);
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Frame'),
            new LastName('Tester'),
        );
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(1, 1);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        if (!is_string($contents)) {
            throw new \RuntimeException('Could not create PNG fixture.');
        }

        return $contents;
    }
}
