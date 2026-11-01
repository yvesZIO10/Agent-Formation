<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Plugins;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Plugin\Application\Commands\InstallPluginCommand;
use Plugin\Domain\Services\PluginValidationService;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Admin\Api\PluginResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use User\Domain\Entities\UserEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class InstallPluginRequestHandler extends PluginsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PluginValidationService $service,
        #[Inject('config.dirs.artifacts')]
        private string $artifactsDir,
        private SafeFileRemover $files,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $files = $request->getUploadedFiles();

        /** @var UploadedFileInterface|null $file */
        $file = array_values($files)[0] ?? null;

        if (!$file) {
            throw new UnprocessableEntityException('Upload failed');
        }

        // Check if the extension is .zip
        $filename = $file->getClientFilename();
        if (pathinfo($filename, PATHINFO_EXTENSION) !== 'zip') {
            throw new UnprocessableEntityException('Please upload a zip file');
        }

        $baseDir = $this->artifactsDir;

        try {
            if (!file_exists($baseDir)) {
                mkdir($baseDir, 0777, true);
            }

            $filename = uniqid() . '.zip';
            $file->moveTo($baseDir . '/' . $filename);
        } catch (Throwable $th) {
            throw new UnprocessableEntityException(
                'Failed to upload plugin archive.',
                previous: $th
            );
        }

        try {
            $context = $this->service->validateZipFile(
                $baseDir . '/' . $filename
            );
        } catch (Throwable $th) {
            $this->files->removeFile($baseDir . '/' . $filename, FileRemovalPurpose::UPLOAD_ARTIFACT, $this->actorId($request));

            throw new UnprocessableEntityException(
                'Invalid plugin archive.',
                previous: $th
            );
        }

        try {
            $cmd = new InstallPluginCommand(
                $context->name,
                $context->version->value
            );
            $this->dispatcher->dispatch($cmd);
        } finally {
            $this->files->removeFile($baseDir . '/' . $filename, FileRemovalPurpose::UPLOAD_ARTIFACT, $this->actorId($request));
        }

        return new JsonResponse(new PluginResource($context));
    }

    /** The administrator who uploaded the archive, for the deletion log (C2-15). */
    private function actorId(ServerRequestInterface $request): ?string
    {
        $user = $request->getAttribute(UserEntity::class);

        return $user instanceof UserEntity ? (string) $user->getId()->getValue() : null;
    }
}
