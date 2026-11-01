<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Exception;
use JsonException;
use Presentation\Commands\UpdateCommand;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Presentation\Response\EmptyResponse;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;
use ZipArchive;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use User\Domain\Entities\UserEntity;

#[Route(path: '/update', method: RequestMethod::POST)]
class UpdateApi extends AdminApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ContainerInterface $container,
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

        $filename = uniqid() . '.zip';
        $filepath = $this->files->temporaryDirectory() . '/' . $filename;

        try {
            $file->moveTo($filepath);
        } catch (Throwable $th) {
            throw new UnprocessableEntityException(
                'Failed to upload update archive.',
                previous: $th
            );
        }

        try {
            $this->validateZipFile($filepath);
        } catch (Throwable $th) {
            $this->files->removeFile($filepath, FileRemovalPurpose::UPLOAD_ARTIFACT, $this->actorId($request));

            throw new UnprocessableEntityException(
                'Invalid update archive.',
                previous: $th
            );
        }

        try {
            $in = new ArrayInput([
                'file' => $filepath,
            ]);
            $in->setInteractive(false);
            $out = new BufferedOutput();

            /** @var UpdateCommand */
            $cmd = $this->container->get(UpdateCommand::class);
            $resp = $cmd->run($in, $out);

            if ($resp !== Command::SUCCESS) {
                throw new Exception('Failed to update');
            }
        } finally {
            $this->files->removeFile($filepath, FileRemovalPurpose::UPLOAD_ARTIFACT, $this->actorId($request));
        }

        return new EmptyResponse();
    }

    /** The administrator who uploaded the archive, for the deletion log (C2-15). */
    private function actorId(ServerRequestInterface $request): ?string
    {
        $user = $request->getAttribute(UserEntity::class);

        return $user instanceof UserEntity ? (string) $user->getId()->getValue() : null;
    }

    public function validateZipFile(string $path): void
    {
        $zip = new ZipArchive();
        $openResp = $zip->open($path, ZipArchive::RDONLY);

        if ($openResp !== true) {
            throw new Exception(
                "Failed open zip archive with following code: " . $openResp
            );
        }

        $jsonFileContent = $zip->getFromName('composer.json');
        if ($jsonFileContent === false) {
            throw new Exception('Composer file not found');
        }

        try {
            $json = json_decode(
                $jsonFileContent,
                null,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new Exception(
                message: 'Invalid composer.json metadata.',
                previous: $e
            );
        }

        if (!isset($json->name)) {
            throw new Exception(
                "Invalid composer.json file: <name> is not set."
            );
        }

        if ($json->name !== 'avatawork/avatawork') {
            throw new Exception('Invalid update file');
        }
    }
}
