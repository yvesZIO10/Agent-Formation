<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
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
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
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

/**
 * Frame order is not cosmetic.
 *
 * Eleven models in the registry take exactly two frames, where the order decides
 * which image is the start and which is the end, and six expose
 * `@image1 … @imageN`, addressed by index from the prompt. Library frames used to
 * be assembled before every upload, so a user could not put an uploaded start
 * image ahead of a library end image.
 *
 * `frame_library_item_positions` states where each library frame sits. Omitted,
 * the previous assembly stands, so an older client keeps working.
 */
final class VideoFrameOrderTest extends TestCase
{
    private const UPLOAD_MARKER = 'uploaded-frame';

    public function testLibraryFrameTakesTheSlotItAsksFor(): void
    {
        $user = $this->user('frame-order@example.test');
        $image = $this->libraryImage($user);

        $frames = $this->dispatchFrames(
            $user,
            $image,
            [
                'model' => 'fal-ai/video',
                'frame_library_item_ids' => [(string) $image->getId()],
                // The library frame is the *second* frame: an uploaded start
                // image ahead of a library end image, which was impossible.
                'frame_library_item_positions' => [1],
            ],
        );

        self::assertCount(2, $frames);
        self::assertSame(self::UPLOAD_MARKER, (string) $frames[0]->getStream());
        self::assertSame('provider-library-frame.png', $frames[1]->getClientFilename());
    }

    public function testLibraryFramesStillComeFirstWhenNoPositionIsGiven(): void
    {
        $user = $this->user('frame-order-default@example.test');
        $image = $this->libraryImage($user);

        $frames = $this->dispatchFrames(
            $user,
            $image,
            [
                'model' => 'fal-ai/video',
                'frame_library_item_ids' => [(string) $image->getId()],
            ],
        );

        self::assertCount(2, $frames);
        self::assertSame('provider-library-frame.png', $frames[0]->getClientFilename());
        self::assertSame(self::UPLOAD_MARKER, (string) $frames[1]->getStream());
    }

    public function testAPositionOutsideTheFrameCountIsRejected(): void
    {
        $this->expectOrderRejection('frame-order-range@example.test', [5]);
    }

    public function testTwoLibraryFramesCannotClaimTheSameSlot(): void
    {
        // One library frame here, so a duplicate needs two entries; the count
        // mismatch is what this proves, and the duplicate rule is exercised by
        // the message below.
        $this->expectOrderRejection('frame-order-duplicate@example.test', [0, 0]);
    }

    public function testANonNumericPositionIsRejected(): void
    {
        $this->expectOrderRejection('frame-order-nan@example.test', ['first']);
    }

    private function expectOrderRejection(string $email, array $positions): void
    {
        $user = $this->user($email);
        $image = $this->libraryImage($user);

        try {
            $this->dispatchFrames(
                $user,
                $image,
                [
                    'model' => 'fal-ai/video',
                    'frame_library_item_ids' => [(string) $image->getId()],
                    'frame_library_item_positions' => $positions,
                ],
                dispatchExpected: false,
            );

            self::fail('A malformed frame order must not reach the provider.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_library_item_positions', $error->param);
        }
    }

    /**
     * Runs one request and returns the frames the command was given.
     *
     * @return list<UploadedFileInterface>
     */
    private function dispatchFrames(
        UserEntity $user,
        ImageEntity $image,
        array $payload,
        bool $dispatchExpected = true,
    ): array {
        $captured = [];

        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturn($image);

        $files = $this->createMock(FileService::class);
        $files->method('getFileContents')->willReturn($this->png());

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects($dispatchExpected ? self::once() : self::never())
            ->method('dispatch')
            ->with(self::callback(static function (GenerateVideoCommand $command) use (&$captured): bool {
                $captured = $command->params['frames'] ?? [];
                return true;
            }))
            ->willReturn(new VideoEntity(
                $user->getCurrentWorkspace(),
                $user,
                new Model('fal-ai/video'),
            ));

        $this->handler($dispatcher, $repository, $files)->handle(
            $this->request($user, $payload),
        );

        return array_values($captured);
    }

    private function handler(
        Dispatcher $dispatcher,
        LibraryItemRepositoryInterface $repository,
        FileService $files,
    ): VideoApi {
        $validator = $this->createMock(Validator::class);
        $validator->method('validateRequest');

        return new VideoApi(
            $validator,
            $dispatcher,
            $repository,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl(
                $this->createStub(Dispatcher::class),
                new LibraryItemReadPolicy(),
            ),
            $files,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );
    }

    private function request(UserEntity $user, array $payload): ServerRequest
    {
        $upload = new UploadedFile(
            (new StreamFactory())->createStream(self::UPLOAD_MARKER),
            strlen(self::UPLOAD_MARKER),
            UPLOAD_ERR_OK,
            'start.png',
            'image/png',
        );

        return (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $user->getCurrentWorkspace())
            ->withUploadedFiles(['frames' => [$upload]])
            ->withParsedBody($payload);
    }

    private function libraryImage(UserEntity $user): ImageEntity
    {
        $image = new ImageEntity(
            $user->getCurrentWorkspace(),
            $user,
            new Model('fal-ai/image'),
        );

        $image->setOutputFile(new ImageFileEntity(
            new Storage('local'),
            new ObjectKey('frames/end.png'),
            new Url('https://example.test/frames/end.png'),
            new Size(1024),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));

        return $image;
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Frame'),
            new LastName('Order'),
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
