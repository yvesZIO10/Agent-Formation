<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/', method: RequestMethod::POST)]
class CreateImageRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private LibraryItemRepositoryInterface $repo,
        private EntityManagerInterface $em,
        private CdnInterface $cdn,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $type = $request->getAttribute('type');

        if ($type === 'videos') {
            return $this->handleVideoUpload($request);
        }

        if ($type !== 'images') {
            throw new ValidationException(
                'Uploads are only supported for image and video library items.',
                'type'
            );
        }

        $this->validateRequest($request);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UploadedFileInterface $upload */
        $upload = $request->getUploadedFiles()['file'];
        $filename = (string) ($upload->getClientFilename() ?: 'uploaded-image');
        $extension = $this->getExtension($upload);
        $stream = $upload->getStream();
        $stream->rewind();
        $contents = (string) $stream->getContents();

        $gdImage = @imagecreatefromstring($contents);
        if ($gdImage === false) {
            throw new UnprocessableEntityException('The uploaded file is not a valid image.');
        }

        $width = imagesx($gdImage);
        $height = imagesy($gdImage);
        $objectKey = $this->cdn->generatePath($extension, $workspace, $user);
        $this->cdn->write($objectKey, $contents);

        $file = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($objectKey),
            new Url($this->cdn->getUrl($objectKey)),
            new Size($upload->getSize() ?: strlen($contents)),
            new Width($width),
            new Height($height),
            $this->generateBlurHash($gdImage, $width, $height),
        );
        imagedestroy($gdImage);

        $payload = (array) $request->getParsedBody();
        $title = trim((string) ($payload['title'] ?? pathinfo($filename, PATHINFO_FILENAME)));
        if ($title === '') {
            $title = 'Uploaded image';
        }

        $image = new ImageEntity(
            $workspace,
            $user,
            new Model(),
            RequestParams::fromArray([
                'source' => 'upload',
                'filename' => $filename,
            ])
        );
        $image->setTitle(new Title($title));
        $image->setOutputFile($file);
        $image->setState(State::COMPLETED);
        $image->addMeta('source', 'visual_studio_upload');

        $this->repo->add($image);
        $this->em->flush();

        return new JsonResponse(
            new ImageResource($image),
            StatusCode::CREATED
        );
    }

    private function handleVideoUpload(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateVideoRequest($request);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UploadedFileInterface $upload */
        $upload = $request->getUploadedFiles()['file'];
        $filename = (string) ($upload->getClientFilename() ?: 'uploaded-video');
        $extension = $this->getVideoExtension($upload);
        $stream = $upload->getStream();
        $stream->rewind();
        $contents = (string) $stream->getContents();

        $objectKey = $this->cdn->generatePath($extension, $workspace, $user);
        $this->cdn->write($objectKey, $contents);

        $file = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($objectKey),
            new Url($this->cdn->getUrl($objectKey)),
            new Size($upload->getSize() ?: strlen($contents)),
        );

        $payload = (array) $request->getParsedBody();
        $title = trim((string) ($payload['title'] ?? pathinfo($filename, PATHINFO_FILENAME)));
        if ($title === '') {
            $title = 'Uploaded video';
        }

        $video = new VideoEntity(
            $workspace,
            $user,
            new Model(),
            RequestParams::fromArray([
                'source' => 'upload',
                'filename' => $filename,
            ])
        );
        $video->setTitle(new Title($title));
        $video->setOutputFile($file);
        $video->setState(State::COMPLETED);
        $video->addMeta('source', 'visual_studio_upload');

        $this->repo->add($video);
        $this->em->flush();

        return new JsonResponse(
            new VideoResource($video),
            StatusCode::CREATED
        );
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        $this->validator->validateRequest($request, [
            'file' => 'required|uploaded_file|mimes:jpg,jpeg,png,webp,gif',
            'title' => 'nullable|string|max:255',
        ]);
    }

    private function validateVideoRequest(ServerRequestInterface $request): void
    {
        $this->validator->validateRequest($request, [
            'file' => 'required|uploaded_file|mimes:mp4,mov,webm,m4v,avi,mkv',
            'title' => 'nullable|string|max:255',
        ]);
    }

    private function getExtension(UploadedFileInterface $upload): string
    {
        $extension = strtolower(pathinfo((string) $upload->getClientFilename(), PATHINFO_EXTENSION));
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return $extension === 'jpeg' ? 'jpg' : $extension;
        }

        return match (strtolower((string) $upload->getClientMediaType())) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'png',
        };
    }

    private function getVideoExtension(UploadedFileInterface $upload): string
    {
        $extension = strtolower(pathinfo((string) $upload->getClientFilename(), PATHINFO_EXTENSION));
        if (in_array($extension, ['mp4', 'mov', 'webm', 'm4v', 'avi', 'mkv'], true)) {
            return $extension;
        }

        return match (strtolower((string) $upload->getClientMediaType())) {
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'video/x-m4v' => 'm4v',
            'video/x-msvideo' => 'avi',
            'video/x-matroska' => 'mkv',
            default => 'mp4',
        };
    }

    private function generateBlurHash(\GdImage $image, int $width, int $height): BlurHash
    {
        try {
            return BlurhashGenerator::generateBlurHash($image, $width, $height);
        } catch (Throwable) {
            return new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj');
        }
    }
}
