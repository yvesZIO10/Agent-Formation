<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\FileEntity;
use File\Infrastructure\FileService;
use finfo;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\AiProviderUnreachableException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Exceptions\InputRequirementException;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Throwable;

#[Route(path: '/videos', method: RequestMethod::POST)]
class VideoApi extends AiServicesApi implements
    RequestHandlerInterface
{
    private const MAX_PROVIDER_FRAME_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $library,
        private CdnInterface $cdn,
        private LibraryItemAccessControl $libraryAccess,
        private FileService $files,
        private StreamFactoryInterface $streams,
        private UploadedFileFactoryInterface $uploadedFiles,
        private PresetAccessControl $presets,
        private PresetRequestComposer $composer,
        private ?\Presentation\Services\StudioFeatureGate $features = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        // Closed by the plan, closed here too, not only on its page (r01).
        $this->features?->assert($ws, 'video');

        $this->validateRequest($request);

        $payload = (object) $request->getParsedBody();
        $frameUrls = $payload->frame_urls ?? ($payload->{'frame_urls[]'} ?? null);
        if ($frameUrls) {
            throw new UnprocessableEntityException(
                'Frame capability URLs are not accepted. Use authorized library item IDs.',
                'frame_urls',
            );
        }

        $cmd = new GenerateVideoCommand(
            $ws,
            $user,
            (string) ($payload->model ?? ''),
        );

        foreach ($payload as $key => $value) {
            // `images` and `frames` are uploads, and arrive through
            // getUploadedFiles() below. A client echoing a stored value back
            // would otherwise land a string where a list of files is expected.
            if (in_array($key, ['images', 'frames', 'preset'], true)) {
                continue;
            }

            $cmd->param($key, $value);
        }

        $this->resolveSourceVideo($cmd, $payload, $ws, $user);
        $this->resolveSourceAudio($cmd, $payload, $ws, $user);

        $frameResponseUrls = $payload->frame_response_urls ?? ($payload->{'frame_response_urls[]'} ?? null);
        if ($frameResponseUrls) {
            throw new UnprocessableEntityException(
                'Provider response URLs are not accepted. Use authorized library item IDs.',
                'frame_response_urls',
            );
        }

        $libraryFrames = $this->resolveFrameLibraryItems($payload, $ws, $user);
        $uploadedFrames = array_values($request->getUploadedFiles()['frames'] ?? []);

        foreach ($this->orderFrames($libraryFrames, $uploadedFrames, $payload) as $frame) {
            $cmd->frame($frame);
        }

        foreach ($request->getUploadedFiles() as $key => $files) {
            if ($key === 'frames') {
                continue;
            }

            $cmd->param($key, is_array($files) ? array_values($files) : [$files]);
        }

        if (!empty($payload->preset)) {
            // Resolved and gated before composing: a preset the workspace may
            // not use must not get as far as contributing a prompt.
            $cmd->preset = $this->presets->denyUnlessPlanGrants(
                (string) $payload->preset,
                $ws,
                Type::VIDEO_GENERATION
            );

            try {
                ['model' => $model, 'params' => $cmd->params, 'recorded' => $cmd->recordedParams] =
                    $this->composer->compose($cmd->preset, $cmd->params, (string) $cmd->model->value);
            } catch (InputRequirementException $th) {
                throw new UnprocessableEntityException(
                    $th->describe(),
                    param: 'frames',
                    previous: $th
                );
            }

            $cmd->model = new Model($model);
        }

        try {
            /** @var VideoEntity */
            $video = $this->dispatcher->dispatch($cmd);
        } catch (ApiException | DomainException $th) {
            throw new AiProviderException($th);
        } catch (ClientExceptionInterface $th) {
            throw new AiProviderUnreachableException($th);
        }

        return new JsonResponse(new VideoResource($video));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            // A locked template supplies its own model, so the client need
            // not -- and must not be trusted to -- name one.
            'model' => 'required_without:preset|string',
            'preset' => 'nullable|uuid',
            'source_video_id' => 'sometimes|uuid',
            'source_audio_id' => 'sometimes|uuid',
        ]);
    }

    private function resolveSourceVideo(
        GenerateVideoCommand $cmd,
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceVideoId = trim((string) ($payload->source_video_id ?? ''));
        if ($sourceVideoId === '') {
            return;
        }

        try {
            $source = $this->library->ofId(new Id($sourceVideoId));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'source_video_id');
        }

        if (!$source instanceof VideoEntity) {
            throw new NotFoundException(param: 'source_video_id');
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $source
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'source_video_id');
        }

        if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'source_video_id');
        }

        $file = $source->getOutputFile();
        if (!$file instanceof FileEntity) {
            throw new UnprocessableEntityException(
                'Source video does not have an editable output file.',
                'source_video_id'
            );
        }

        $url = $file->getUrl()->value;
        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = $this->cdn->getUrl($file->getObjectKey()->value);
            $cmd->param('source_video_object_key', $file->getObjectKey()->value);
            $cmd->param('source_video_filename', basename($file->getObjectKey()->value));
            $cmd->param('source_video_content_type', $this->videoContentType($file->getExtension()));
        }

        if (!$url) {
            throw new UnprocessableEntityException(
                'Source video URL could not be resolved.',
                'source_video_id'
            );
        }

        $cmd->param('source_video_url', $url);
        $cmd->param(
            'source_video_target',
            trim((string) ($payload->source_video_target ?? 'media:video')) ?: 'media:video'
        );
    }

    private function resolveSourceAudio(
        GenerateVideoCommand $cmd,
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceAudioId = trim((string) ($payload->source_audio_id ?? ''));
        if ($sourceAudioId === '') {
            return;
        }

        try {
            $source = $this->library->ofId(new Id($sourceAudioId));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        if (!$source instanceof CompositionEntity) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $source
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'source_audio_id');
        }

        $file = $source->getOutputFile();
        if (!$file instanceof FileEntity) {
            throw new UnprocessableEntityException(
                'Source audio does not have an output file.',
                'source_audio_id'
            );
        }

        $url = $file->getUrl()->value;
        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = $this->cdn->getUrl($file->getObjectKey()->value);
            $cmd->param('source_audio_object_key', $file->getObjectKey()->value);
            $cmd->param('source_audio_filename', basename($file->getObjectKey()->value));
            $cmd->param('source_audio_content_type', $this->audioContentType($file->getExtension()));
        }

        if (!$url) {
            throw new UnprocessableEntityException(
                'Source audio URL could not be resolved.',
                'source_audio_id'
            );
        }

        $cmd->param('source_audio_url', $url);
        $cmd->param(
            'source_audio_target',
            trim((string) ($payload->source_audio_target ?? 'media:audio')) ?: 'media:audio'
        );
    }

    /**
     * The frames picked from the library, in the order the ids were sent.
     *
     * @return list<UploadedFileInterface>
     */
    private function resolveFrameLibraryItems(
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        $frames = [];
        $value = $payload->frame_library_item_ids
            ?? ($payload->{'frame_library_item_ids[]'} ?? null);
        if ($value === null || $value === '') {
            return $frames;
        }

        $ids = is_array($value) ? array_values($value) : [$value];
        if ($ids === [] || count($ids) > 16) {
            throw new UnprocessableEntityException(
                'Between one and sixteen library frames are allowed.',
                'frame_library_item_ids',
            );
        }

        foreach ($ids as $id) {
            $id = is_scalar($id) ? trim((string) $id) : '';
            if ($id === '') {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            try {
                $libraryId = new Id($id);
            } catch (InvalidUuidStringException) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            try {
                $source = $this->library->ofId($libraryId);
            } catch (LibraryItemNotFoundException) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            if (!$source instanceof ImageEntity) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            try {
                $this->libraryAccess->denyUnlessGranted(
                    Permission::LIBRARY_ITEM_READ,
                    $user,
                    $source,
                );
            } catch (NotFoundException) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new NotFoundException(param: 'frame_library_item_ids');
            }

            $file = $source->getOutputFile();
            if (!$file instanceof FileEntity) {
                throw new UnprocessableEntityException(
                    'A selected library frame does not have an output file.',
                    'frame_library_item_ids',
                );
            }

            $frames[] = $this->providerFrame($file);
        }

        return $frames;
    }

    /**
     * Interleave library frames and uploads into the order the studio showed.
     *
     * Frame order is not cosmetic: for the eleven two-frame models it decides
     * which image is the start and which is the end, and the models that expose
     * `@image1 … @imageN` are addressed by index from the prompt. Library frames
     * used to be assembled before every upload, so a user could not put an
     * uploaded start image ahead of a library end image.
     *
     * `frame_library_item_positions` carries the 0-based slot each library frame
     * occupies in the final list. Omitted or malformed, the previous behaviour
     * stands — library frames first — so older clients keep working.
     *
     * @param list<UploadedFileInterface> $libraryFrames
     * @param list<UploadedFileInterface> $uploadedFrames
     * @return list<UploadedFileInterface>
     */
    private function orderFrames(
        array $libraryFrames,
        array $uploadedFrames,
        object $payload,
    ): array {
        if ($libraryFrames === [] || $uploadedFrames === []) {
            return array_merge($libraryFrames, $uploadedFrames);
        }

        $raw = $payload->frame_library_item_positions
            ?? ($payload->{'frame_library_item_positions[]'} ?? null);

        if ($raw === null || $raw === '') {
            return array_merge($libraryFrames, $uploadedFrames);
        }

        $positions = is_array($raw) ? array_values($raw) : [$raw];
        $total = count($libraryFrames) + count($uploadedFrames);

        if (count($positions) !== count($libraryFrames)) {
            throw new UnprocessableEntityException(
                'Frame positions must describe every library frame.',
                'frame_library_item_positions',
            );
        }

        $slots = [];
        foreach ($positions as $position) {
            if (!is_numeric($position)) {
                throw new UnprocessableEntityException(
                    'Frame positions must be whole numbers.',
                    'frame_library_item_positions',
                );
            }

            $slot = (int) $position;
            if ($slot < 0 || $slot >= $total || isset($slots[$slot])) {
                throw new UnprocessableEntityException(
                    'Frame positions must be unique and within the frame count.',
                    'frame_library_item_positions',
                );
            }

            $slots[$slot] = true;
        }

        $ordered = [];
        foreach ($positions as $index => $position) {
            $ordered[(int) $position] = $libraryFrames[$index];
        }

        // Uploads fill the slots the library frames did not claim, in the order
        // they arrived.
        $uploads = $uploadedFrames;
        for ($slot = 0; $slot < $total; $slot++) {
            if (!isset($ordered[$slot])) {
                $ordered[$slot] = array_shift($uploads);
            }
        }

        ksort($ordered);

        return array_values($ordered);
    }

    private function providerFrame(FileEntity $file): UploadedFileInterface
    {
        $declaredSize = $file->getSize()->value;
        if (
            $declaredSize < 1
            || $declaredSize > self::MAX_PROVIDER_FRAME_BYTES
        ) {
            throw new UnprocessableEntityException(
                'A selected library frame is empty or too large.',
                'frame_library_item_ids',
            );
        }

        try {
            $contents = $this->files->getFileContents($file);
        } catch (Throwable $error) {
            throw new UnprocessableEntityException(
                'A selected library frame could not be read.',
                'frame_library_item_ids',
                $error,
            );
        }

        $size = strlen($contents);
        if ($size < 1 || $size > self::MAX_PROVIDER_FRAME_BYTES) {
            throw new UnprocessableEntityException(
                'A selected library frame is empty or too large.',
                'frame_library_item_ids',
            );
        }

        $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))
            ->buffer($contents));
        $extension = match ($mime) {
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new UnprocessableEntityException(
                'A selected library frame is not a supported image.',
                'frame_library_item_ids',
            ),
        };

        return $this->uploadedFiles->createUploadedFile(
            $this->streams->createStream($contents),
            $size,
            UPLOAD_ERR_OK,
            'provider-library-frame.' . $extension,
            $mime,
        );
    }

    private function videoContentType(string $extension): string
    {
        return match (strtolower($extension)) {
            'mov', 'qt' => 'video/quicktime',
            'webm' => 'video/webm',
            'm4v' => 'video/x-m4v',
            'gif' => 'image/gif',
            default => 'video/mp4',
        };
    }

    private function audioContentType(string $extension): string
    {
        return match (strtolower($extension)) {
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'ogg' => 'audio/ogg',
            'webm' => 'audio/webm',
            default => 'audio/mpeg',
        };
    }
}
