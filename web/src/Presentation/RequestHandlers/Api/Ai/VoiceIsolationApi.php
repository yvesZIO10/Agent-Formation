<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\IsolateVoiceCommand;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use Ai\Domain\Exceptions\ApiException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\AiProviderUnreachableException;
use Presentation\Resources\Api\IsolatedVoiceResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/isolated-voices', method: RequestMethod::POST)]
class VoiceIsolationApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ?LibraryItemRepositoryInterface $items = null,
        private ?LibraryItemAccessControl $access = null,
        private ?FileService $files = null,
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
        $this->features?->assert($ws, 'voice_isolator');

        // A sound or a video of the Library (a document's media, e10), or a file sent.
        $itemId = (string) (((array) $request->getParsedBody())['library_item_id'] ?? '');
        if ($itemId !== '') {
            $file = $this->libraryFile($itemId, $user, $ws);
        } else {
            $this->validateRequest($request);

            /** @var UploadedFileInterface */
            $file = $request->getUploadedFiles()['file'];
        }

        $cmd = new IsolateVoiceCommand(
            $ws,
            $user,
            $file,
            'elevenlabs',
        );

        try {
            /** @var IsolatedVoiceEntity */
            $voice = $this->dispatcher->dispatch($cmd);
        } catch (ApiException $th) {
            throw new AiProviderException($th);
        } catch (ClientExceptionInterface $th) {
            throw new AiProviderUnreachableException($th);
        }

        return new JsonResponse(
            new IsolatedVoiceResource($voice)
        );
    }

    /**
     * The item's file, read where it is stored and handed over as if it had
     * been sent: nothing goes back through the browser. The person must be
     * able to read the item, in this workspace.
     */
    private function libraryFile(string $id, UserEntity $user, WorkspaceEntity $workspace): UploadedFileInterface
    {
        try {
            $item = $this->items?->ofId(new Id($id));
        } catch (Throwable) {
            $item = null;
        }

        if (
            !($item instanceof CompositionEntity || $item instanceof SpeechEntity
                || $item instanceof IsolatedVoiceEntity || $item instanceof VideoEntity)
            || $item->isTrashed()
            || !$item->getWorkspace()->getId()->equals($workspace->getId())
            || $this->access?->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item) !== true
            || $item->getOutputFile() === null
            || $this->files === null
        ) {
            throw new NotFoundException(param: 'library_item_id');
        }

        $output = $item->getOutputFile();
        $contents = $this->files->getFileContents($output);
        $extension = strtolower(pathinfo($output->getObjectKey()->value, PATHINFO_EXTENSION)) ?: 'mp3';

        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            trim((string) ($item->getTitle()->value ?? '')) . '.' . $extension,
            $item instanceof VideoEntity ? 'video/mp4' : 'audio/mpeg',
        );
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'file' => 'required|uploaded_file',
        ]);
    }
}
